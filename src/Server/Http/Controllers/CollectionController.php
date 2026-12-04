<?php

/**
 * Phlix media server component: Controllers.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Server\Http\Controllers;

use Phlix\Auth\UserRepository;
use Phlix\Collections\Collection;
use Phlix\Collections\CollectionManager;
use Phlix\Common\Uuid;
use Phlix\Media\Library\ItemRepository;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\Response;

/**
 * REST API controller for collections.
 *
 * Provides endpoints for managing collections (manual + rule-based)
 * and their items.
 *
 * Routes:
 *   GET    /api/v1/collections                    - list all
 *   POST   /api/v1/collections                    - create
 *   GET    /api/v1/collections/{id}                - get one with items
 *   PUT    /api/v1/collections/{id}                - update
 *   DELETE /api/v1/collections/{id}               - delete
 *   POST   /api/v1/collections/{id}/items/{mediaItemId}  - add item
 *   DELETE /api/v1/collections/{id}/items/{mediaItemId}  - remove item
 *   POST   /api/v1/collections/{id}/bulk-add           - bulk-add from search
 *   POST   /api/v1/collections/{id}/refresh            - re-evaluate smart collection
 *   GET    /api/v1/libraries/{libraryId}/collections   - collections for library
 *   POST   /api/v1/playlists/{id}/export               - export membership as M3U or JSON
 *   POST   /api/v1/playlists/import                    - create a playlist from an exported M3U/JSON payload
 *
 * OWNERSHIP MODEL (migration 112, Option A — supersedes the interim
 * admin-only gate of c53b1490; mirrors the syncplay room-visibility
 * precedent of 1ef503b7):
 *   * every handler first resolves the actor from $request->userId; a missing
 *     or empty identity fails closed with the same 401 {error:Unauthorized,
 *     code:auth.required} envelope AuthMiddleware itself emits (belt and
 *     suspenders: the routes are already [AuthMiddleware]-gated).
 *   * LIST reads are SQL-scoped: members get findAllVisibleTo/
 *     getCollectionsForLibraryVisibleTo (own rows + NULL-owner legacy rows);
 *     ACTIVE admins get the raw findAll/getCollectionsForLibrary sets.
 *   * SINGLE reads are visible when the row is the actor's own, when it is
 *     legacy-NULL-owned (shared-legacy policy), or when the actor is an
 *     active admin.
 *   * WRITES (create-stamp, update, delete, addItem, removeItem, bulkAdd,
 *     refresh) require the actor to be the row's owner — or an active admin
 *     for foreign and legacy-NULL rows. create() stamps created_by = actor.
 *   * Every ownership miss returns the byte-identical
 *     404 {error:"Collection not found"} a genuinely absent id produces: the
 *     refusal must be indistinguishable from absence (no 403 oracle).
 *   * The admin predicate is UserRepository::findAdminById — is_admin = 1
 *     AND status = 'active', NEVER the soft is_admin flag — and is consulted
 *     lazily: the owner-hit fast path never queries the users table at all,
 *     and an unwired $adminUsers repository fails closed (non-admin).
 *
 * @since 0.14.0
 */
final class CollectionController
{
    /**
     * @param CollectionManager $manager Collection operations orchestrator
     * @param UserRepository|null $adminUsers Active-admin predicate source;
     *                                        null (unwired) fails closed to non-admin
     * @param ItemRepository|null $items Media-item lookup backing playlist import
     *                                   resolution; null (unwired) fails closed —
     *                                   no entry can be proven to exist, so every
     *                                   entry is skipped and reported honestly
     */
    public function __construct(
        private readonly CollectionManager $manager,
        private readonly ?UserRepository $adminUsers = null,
        private readonly ?ItemRepository $items = null,
    ) {
    }

    /**
     * List collections visible to the actor.
     *
     * Members receive their own rows plus the legacy NULL-owner rows (the
     * predicate lives in SQL — findAllVisibleTo); active admins receive the
     * unscoped set.
     *
     * @param Request $request Current request
     * @param array<string, string> $params Path parameters
     * @return Response JSON response with collections list
     *
     * @since 0.14.0
     */
    public function index(Request $request, array $params): Response
    {
        $actor = $this->actorUserId($request);
        if ($actor === null) {
            return $this->unauthorized();
        }

        $collections = $this->isAdminUser($actor)
            ? $this->manager->findAll()
            : $this->manager->findAllVisibleTo($actor);

        return (new Response())->json([
            'collections' => array_map(fn(Collection $c) => $c->toArray(), $collections),
        ]);
    }

    /**
     * Create a new collection owned by the actor.
     *
     * @param Request $request Current request with JSON body
     * @param array<string, string> $params Path parameters
     * @return Response JSON response with created collection
     *
     * @since 0.14.0
     */
    public function create(Request $request, array $params): Response
    {
        $actor = $this->actorUserId($request);
        if ($actor === null) {
            return $this->unauthorized();
        }

        $body = $request->body;

        $name = $body['name'] ?? null;
        if (!is_string($name) || trim($name) === '') {
            return (new Response())->status(400)->json(['error' => 'Name is required']);
        }

        $libraryId = $body['library_id'] ?? null;
        if (!is_string($libraryId) || trim($libraryId) === '') {
            return (new Response())->status(400)->json(['error' => 'Library ID is required']);
        }

        $smartPlaylistId = null;
        if (isset($body['smart_playlist_id']) && is_string($body['smart_playlist_id'])) {
            $smartPlaylistId = $body['smart_playlist_id'];
        }

        // SRV-M19: a body-supplied smart_playlist_id must name an existing
        // smart_playlists row — the FK edge is deliberately constraint-free
        // (migrations/122), so the request boundary is the admission point.
        // Storing garbage used to leave the collection pointing at a phantom
        // and its refresh answering 200 while doing nothing.
        if ($smartPlaylistId !== null && !$this->manager->smartPlaylistExists($smartPlaylistId)) {
            return (new Response())->status(400)->json([
                'error' => 'Smart playlist ID (smart_playlist_id) does not reference an existing smart playlist',
            ]);
        }

        $parentId = null;
        if (isset($body['parent_id']) && is_string($body['parent_id'])) {
            $parentId = $body['parent_id'];
        }

        $sortOrder = 0;
        if (isset($body['sort_order']) && is_numeric($body['sort_order'])) {
            $sortOrder = (int)$body['sort_order'];
        }

        $now = new \DateTimeImmutable();
        $collection = new Collection(
            id: $this->generateUuid(),
            name: trim($name),
            libraryId: trim($libraryId),
            smartPlaylistId: $smartPlaylistId,
            parentId: $parentId,
            sortOrder: $sortOrder,
            createdAt: $now,
            updatedAt: $now,
            createdBy: $actor,
        );

        $this->manager->create($collection);

        return (new Response())->status(201)->json(['collection' => $collection->toArray()]);
    }

    /**
     * Get a visible collection with its items.
     *
     * @param Request $request Current request
     * @param array<string, string> $params Path parameters with 'id'
     * @return Response JSON response with collection and items
     *
     * @since 0.14.0
     */
    public function show(Request $request, array $params): Response
    {
        $actor = $this->actorUserId($request);
        if ($actor === null) {
            return $this->unauthorized();
        }

        $id = $params['id'] ?? null;
        if ($id === null) {
            return (new Response())->status(400)->json(['error' => 'ID is required']);
        }

        $collectionWithItems = $this->manager->getCollectionWithItems($id);
        if ($collectionWithItems === null) {
            return $this->collectionNotFound();
        }

        if (!$this->actorSees($collectionWithItems->collection, $actor)) {
            return $this->collectionNotFound();
        }

        return (new Response())->json($collectionWithItems->toArray());
    }

    /**
     * Update a collection the actor manages.
     *
     * @param Request $request Current request with JSON body
     * @param array<string, string> $params Path parameters with 'id'
     * @return Response JSON response with updated collection
     *
     * @since 0.14.0
     */
    public function update(Request $request, array $params): Response
    {
        $actor = $this->actorUserId($request);
        if ($actor === null) {
            return $this->unauthorized();
        }

        $id = $params['id'] ?? null;
        if ($id === null) {
            return (new Response())->status(400)->json(['error' => 'ID is required']);
        }

        $existing = $this->manager->findById($id);
        if ($existing === null) {
            return $this->collectionNotFound();
        }

        if (!$this->actorManages($existing, $actor)) {
            return $this->collectionNotFound();
        }

        $body = $request->body;

        $name = $existing->name;
        if (isset($body['name']) && is_string($body['name']) && trim($body['name']) !== '') {
            $name = trim($body['name']);
        }

        $libraryId = $existing->libraryId;
        if (isset($body['library_id']) && is_string($body['library_id']) && trim($body['library_id']) !== '') {
            $libraryId = trim($body['library_id']);
        }

        $smartPlaylistId = $existing->smartPlaylistId;
        if (array_key_exists('smart_playlist_id', $body)) {
            $smartPlaylistId = is_string($body['smart_playlist_id']) ? $body['smart_playlist_id'] : null;
            // SRV-M19 write-time law, same as create(): a body-supplied
            // string must name an existing row; an explicit null clears the
            // edge (no lookup — clearing is always lawful) and a body that
            // leaves the key untouched never re-validates a legacy dangling
            // value (a rename must keep working; refresh answers 409 for
            // that edge instead).
            if ($smartPlaylistId !== null && !$this->manager->smartPlaylistExists($smartPlaylistId)) {
                return (new Response())->status(400)->json([
                    'error' => 'Smart playlist ID (smart_playlist_id) does not reference an existing smart playlist',
                ]);
            }
        }

        $parentId = $existing->parentId;
        if (array_key_exists('parent_id', $body)) {
            $parentId = is_string($body['parent_id']) ? $body['parent_id'] : null;
        }

        $sortOrder = $existing->sortOrder;
        if (isset($body['sort_order']) && is_numeric($body['sort_order'])) {
            $sortOrder = (int)$body['sort_order'];
        }

        $updated = new Collection(
            id: $existing->id,
            name: $name,
            libraryId: $libraryId,
            smartPlaylistId: $smartPlaylistId,
            parentId: $parentId,
            sortOrder: $sortOrder,
            createdAt: $existing->createdAt,
            updatedAt: new \DateTimeImmutable(),
            // Ownership is immutable: a rename never re-stamps the anchor.
            createdBy: $existing->createdBy,
        );

        $this->manager->update($updated);

        return (new Response())->json(['collection' => $updated->toArray()]);
    }

    /**
     * Delete a collection the actor manages.
     *
     * @param Request $request Current request
     * @param array<string, string> $params Path parameters with 'id'
     * @return Response JSON response on success
     *
     * @since 0.14.0
     */
    public function delete(Request $request, array $params): Response
    {
        $actor = $this->actorUserId($request);
        if ($actor === null) {
            return $this->unauthorized();
        }

        $id = $params['id'] ?? null;
        if ($id === null) {
            return (new Response())->status(400)->json(['error' => 'ID is required']);
        }

        $existing = $this->manager->findById($id);
        if ($existing === null) {
            return $this->collectionNotFound();
        }

        if (!$this->actorManages($existing, $actor)) {
            return $this->collectionNotFound();
        }

        $this->manager->delete($id);

        return (new Response())->json(['message' => 'Collection deleted successfully.']);
    }

    /**
     * Add an item to a collection the actor manages.
     *
     * @param Request $request Current request
     * @param array<string, string> $params Path parameters with 'id' and 'mediaItemId'
     * @return Response JSON response on success
     *
     * @since 0.14.0
     */
    public function addItem(Request $request, array $params): Response
    {
        $actor = $this->actorUserId($request);
        if ($actor === null) {
            return $this->unauthorized();
        }

        $collectionId = $params['id'] ?? null;
        $mediaItemId = $params['mediaItemId'] ?? null;

        if ($collectionId === null) {
            return (new Response())->status(400)->json(['error' => 'Collection ID is required']);
        }
        if ($mediaItemId === null) {
            return (new Response())->status(400)->json(['error' => 'Media item ID is required']);
        }

        $collection = $this->manager->findById($collectionId);
        if ($collection === null) {
            return $this->collectionNotFound();
        }

        if (!$this->actorManages($collection, $actor)) {
            return $this->collectionNotFound();
        }

        $this->manager->addItem($collectionId, $mediaItemId);

        return (new Response())->json(['message' => 'Item added to collection.']);
    }

    /**
     * Remove an item from a collection the actor manages.
     *
     * @param Request $request Current request
     * @param array<string, string> $params Path parameters with 'id' and 'mediaItemId'
     * @return Response JSON response on success
     *
     * @since 0.14.0
     */
    public function removeItem(Request $request, array $params): Response
    {
        $actor = $this->actorUserId($request);
        if ($actor === null) {
            return $this->unauthorized();
        }

        $collectionId = $params['id'] ?? null;
        $mediaItemId = $params['mediaItemId'] ?? null;

        if ($collectionId === null) {
            return (new Response())->status(400)->json(['error' => 'Collection ID is required']);
        }
        if ($mediaItemId === null) {
            return (new Response())->status(400)->json(['error' => 'Media item ID is required']);
        }

        $collection = $this->manager->findById($collectionId);
        if ($collection === null) {
            return $this->collectionNotFound();
        }

        if (!$this->actorManages($collection, $actor)) {
            return $this->collectionNotFound();
        }

        $this->manager->removeItem($collectionId, $mediaItemId);

        return (new Response())->json(['message' => 'Item removed from collection.']);
    }

    /**
     * Bulk add items from search to a collection the actor manages.
     *
     * @param Request $request Current request with JSON body containing 'media_item_ids'
     * @param array<string, string> $params Path parameters with 'id'
     * @return Response JSON response on success
     *
     * @since 0.14.0
     */
    public function bulkAdd(Request $request, array $params): Response
    {
        $actor = $this->actorUserId($request);
        if ($actor === null) {
            return $this->unauthorized();
        }

        $collectionId = $params['id'] ?? null;
        if ($collectionId === null) {
            return (new Response())->status(400)->json(['error' => 'Collection ID is required']);
        }

        $collection = $this->manager->findById($collectionId);
        if ($collection === null) {
            return $this->collectionNotFound();
        }

        if (!$this->actorManages($collection, $actor)) {
            return $this->collectionNotFound();
        }

        $body = $request->body;
        $mediaItemIds = $body['media_item_ids'] ?? null;

        if (!is_array($mediaItemIds) || empty($mediaItemIds)) {
            return (new Response())->status(400)->json(['error' => 'Media item IDs array is required']);
        }

        $validIds = [];
        foreach ($mediaItemIds as $id) {
            if (is_string($id) && trim($id) !== '') {
                $validIds[] = trim($id);
            }
        }

        if (empty($validIds)) {
            return (new Response())->status(400)->json([
                'error' => 'Media item IDs must contain at least one valid ID',
            ]);
        }

        $this->manager->bulkAddFromSearch($collectionId, $validIds);

        return (new Response())->json([
            'message' => 'Items added to collection.',
            'added_count' => count($validIds),
        ]);
    }

    /**
     * Refresh a smart collection the actor manages.
     *
     * Re-evaluates the underlying smart playlist rules and syncs items.
     * A 200 carries the applied diff (`items_added`/`items_removed`); a
     * dangling `smart_playlist_id` edge answers 409 instead of faking
     * success (SRV-M19).
     *
     * @param Request $request Current request
     * @param array<string, string> $params Path parameters with 'id'
     * @return Response JSON response — 200 with diff counts, 409 dangling edge
     *
     * @since 0.14.0
     */
    public function refresh(Request $request, array $params): Response
    {
        $actor = $this->actorUserId($request);
        if ($actor === null) {
            return $this->unauthorized();
        }

        $id = $params['id'] ?? null;
        if ($id === null) {
            return (new Response())->status(400)->json(['error' => 'Collection ID is required']);
        }

        $collection = $this->manager->findById($id);
        if ($collection === null) {
            return $this->collectionNotFound();
        }

        if (!$this->actorManages($collection, $actor)) {
            return $this->collectionNotFound();
        }

        if (!$collection->isSmart()) {
            return (new Response())->status(400)->json(['error' => 'Collection is not a smart collection']);
        }

        $diff = $this->manager->refreshSmartCollection($id);
        // SRV-M19: the manager answers null when NOTHING was refreshed —
        // here that means the smart_playlist_id edge dangles (its row was
        // never reachable over HTTP CRUD, and is deleted out-of-band or by
        // direct write). The old code ignored the result and still promised
        // "Smart collection refreshed" — a success lie over a no-op.
        if ($diff === null) {
            return (new Response())->status(409)->json([
                'error' => 'Smart collection references a smart playlist that does not exist',
            ]);
        }

        return (new Response())->json([
            'message' => 'Smart collection refreshed.',
            'items_added' => $diff['items_added'],
            'items_removed' => $diff['items_removed'],
        ]);
    }

    /**
     * Get collections visible to the actor within one library.
     *
     * Members receive their own rows plus the legacy NULL-owner rows (the
     * predicate lives in SQL — findVisibleByLibraryId); active admins
     * receive the unscoped set.
     *
     * @param Request $request Current request
     * @param array<string, string> $params Path parameters with 'libraryId'
     * @return Response JSON response with collections list
     *
     * @since 0.14.0
     */
    public function forLibrary(Request $request, array $params): Response
    {
        $actor = $this->actorUserId($request);
        if ($actor === null) {
            return $this->unauthorized();
        }

        $libraryId = $params['libraryId'] ?? null;
        if ($libraryId === null) {
            return (new Response())->status(400)->json(['error' => 'Library ID is required']);
        }

        $collections = $this->isAdminUser($actor)
            ? $this->manager->getCollectionsForLibrary($libraryId)
            : $this->manager->getCollectionsForLibraryVisibleTo($libraryId, $actor);

        return (new Response())->json([
            'collections' => array_map(fn(Collection $c) => $c->toArray(), $collections),
        ]);
    }

    /**
     * Export a playlist's membership as M3U or JSON.
     *
     * Read surface: the same visibility predicate as show() — the actor's
     * own rows, legacy NULL-owner rows, and (for active admins) everything.
     * A foreign playlist replays the byte-identical 404 every other miss
     * produces (no 403 oracle). Body carries an optional `format` of
     * 'json' (default) or 'm3u'.
     *
     * M3U shape: '#EXTM3U' first line, an optional '#PLAYLIST:' name
     * comment, then per item '#EXTINF:<seconds>,<name>' followed by the
     * bare media item id as the URI line. The bare id is deliberate: media
     * content URLs on this server are signed (401 unsigned), so an
     * embeddable HTTP URL would be a lie; the id round-trips through
     * import() on any server that knows the item.
     *
     * JSON shape: {playlist: {id, name, library_id, total, truncated},
     * items: [{media_item_id, name, duration_seconds}]} — accepted back
     * verbatim by import().
     *
     * @param Request $request Current request (optional JSON body with 'format')
     * @param array<string, string> $params Path parameters with 'id'
     * @return Response M3U text or JSON export payload
     *
     * @since 0.14.0
     */
    public function export(Request $request, array $params): Response
    {
        $actor = $this->actorUserId($request);
        if ($actor === null) {
            return $this->unauthorized();
        }

        $id = $params['id'] ?? null;
        if ($id === null) {
            return (new Response())->status(400)->json(['error' => 'ID is required']);
        }

        $format = $this->exportFormat($request);
        if ($format instanceof Response) {
            return $format;
        }

        $collectionWithItems = $this->manager->getCollectionWithItems($id);
        if ($collectionWithItems === null) {
            return $this->collectionNotFound();
        }

        if (!$this->actorSees($collectionWithItems->collection, $actor)) {
            return $this->collectionNotFound();
        }

        $entries = $this->exportEntries($collectionWithItems->items);

        if ($format === 'm3u') {
            $m3u = $this->renderM3u(
                $collectionWithItems->collection->name,
                $entries,
                $collectionWithItems->truncated,
                $collectionWithItems->total,
            );

            return (new Response())
                ->status(200)
                ->text($m3u)
                ->header('Content-Type', 'audio/x-mpegurl; charset=utf-8')
                ->header('Cache-Control', 'no-store')
                ->header(
                    'Content-Disposition',
                    'attachment; filename="' . $this->attachmentFilename($collectionWithItems->collection->name) . '"'
                );
        }

        return (new Response())->json([
            'playlist' => [
                'id' => $collectionWithItems->collection->id,
                'name' => $collectionWithItems->collection->name,
                'library_id' => $collectionWithItems->collection->libraryId,
                'total' => $collectionWithItems->total,
                'truncated' => $collectionWithItems->truncated,
            ],
            'items' => $entries,
        ]);
    }

    /**
     * Create a new playlist (collection) from an exported M3U or JSON payload.
     *
     * Body: name + library_id (validated exactly like create()), `format`
     * of 'json' (default) or 'm3u', and `data` — the exported JSON payload
     * (object, or its encoded string) or the M3U text. The new playlist is
     * owned by the acting member and stamped like every create() row.
     *
     * Entries are resolved against media_items before insertion (an
     * unwired item repository fails closed: nothing is provably present,
     * so nothing is imported). Unmatched entries are skipped and reported
     * honestly via skipped_count rather than failing the whole import.
     *
     * @param Request $request Current request with JSON body
     * @param array<string, string> $params Path parameters (unused)
     * @return Response 201 with the created collection and import counts
     *
     * @since 0.14.0
     */
    public function import(Request $request, array $params): Response
    {
        $actor = $this->actorUserId($request);
        if ($actor === null) {
            return $this->unauthorized();
        }

        $body = $request->body;

        $name = $body['name'] ?? null;
        if (!is_string($name) || trim($name) === '') {
            return (new Response())->status(400)->json(['error' => 'Name is required']);
        }

        $libraryId = $body['library_id'] ?? null;
        if (!is_string($libraryId) || trim($libraryId) === '') {
            return (new Response())->status(400)->json(['error' => 'Library ID is required']);
        }

        $format = $this->exportFormat($request);
        if ($format instanceof Response) {
            return $format;
        }

        $candidates = $this->importCandidates($request);
        if ($candidates instanceof Response) {
            return $candidates;
        }

        $resolved = [];
        $skipped = 0;
        if ($this->items === null) {
            // Fail closed: without the item lookup nothing can be proven to
            // exist (and an unverifiable id would hit the FK edge migration
            // 122 enforces), so every candidate is skipped and counted.
            $skipped = count($candidates);
        } elseif ($candidates !== []) {
            $known = [];
            foreach ($this->items->findByIds($candidates, applyProfileTagFilter: false) as $row) {
                $rowId = $row['id'] ?? null;
                if (is_string($rowId)) {
                    $known[$rowId] = true;
                }
            }

            foreach ($candidates as $candidate) {
                if (isset($known[$candidate])) {
                    $resolved[] = $candidate;
                } else {
                    $skipped++;
                }
            }
        }

        $now = new \DateTimeImmutable();
        $collection = new Collection(
            id: $this->generateUuid(),
            name: trim($name),
            libraryId: trim($libraryId),
            smartPlaylistId: null,
            parentId: null,
            sortOrder: 0,
            createdAt: $now,
            updatedAt: $now,
            createdBy: $actor,
        );

        $this->manager->create($collection);
        if ($resolved !== []) {
            $this->manager->bulkAddFromSearch($collection->id, $resolved);
        }

        return (new Response())->status(201)->json([
            'collection' => $collection->toArray(),
            'imported_count' => count($resolved),
            'skipped_count' => $skipped,
        ]);
    }

    /**
     * Resolve the optional 'format' body knob shared by export() and
     * import(): string 'json'/'m3u' or default 'json'; anything else is a
     * 400 refusal envelope (returned as a Response for the instanceof
     * discriminated-union idiom used at the call sites).
     */
    private function exportFormat(Request $request): string|Response
    {
        $body = $request->body;
        $format = $body['format'] ?? 'json';
        if (is_string($format) && in_array($format, ['json', 'm3u'], true)) {
            return $format;
        }

        return (new Response())->status(400)->json(['error' => "format must be 'json' or 'm3u'"]);
    }

    /**
     * Extract ordered, de-duplicated media item id candidates from an
     * import body for the resolved format (json: exported payload or bare
     * id list; m3u: URI lines under a required #EXTM3U header).
     *
     * @return list<string>|Response 400 refusal envelope on malformed input
     */
    private function importCandidates(Request $request): array|Response
    {
        $body = $request->body;
        $format = $this->exportFormat($request);
        if ($format instanceof Response) {
            return $format;
        }

        $data = $body['data'] ?? null;
        if ($data === null || (!is_string($data) && !is_array($data))) {
            return (new Response())->status(400)->json(['error' => 'data is required (the exported playlist payload)']);
        }

        $raw = $format === 'm3u'
            ? $this->m3uCandidates(is_string($data) ? $data : '')
            : $this->jsonCandidates($data);
        if ($raw instanceof Response) {
            return $raw;
        }

        return array_values(array_unique($raw));
    }

    /**
     * Candidates from a JSON import payload: the exported {items:[...]}
     * object, a bare list of ids, or a list of {media_item_id} rows.
     *
     * @param string|array<array-key, mixed> $data
     * @return list<string>|Response 400 refusal envelope on malformed input
     */
    private function jsonCandidates(string|array $data): array|Response
    {
        if (is_string($data)) {
            $decoded = json_decode($data, true);
            if (!is_array($decoded)) {
                return (new Response())->status(400)->json(['error' => 'data is not valid JSON']);
            }

            $data = $decoded;
        }

        if (isset($data['items']) && is_array($data['items'])) {
            $data = $data['items'];
        }

        $candidates = [];
        foreach ($data as $entry) {
            if (is_string($entry)) {
                $entry = trim($entry);
                if ($entry !== '') {
                    $candidates[] = $entry;
                }

                continue;
            }

            if (is_array($entry)) {
                $mediaItemId = $entry['media_item_id'] ?? null;
                if (is_string($mediaItemId) && trim($mediaItemId) !== '') {
                    $candidates[] = trim($mediaItemId);
                }
            }
        }

        return $candidates;
    }

    /**
     * Candidates from an M3U playlist: every URI line (non-empty, non-'#')
     * with the #EXTM3U header enforced and each entry normalised to its
     * last path segment minus any query string.
     *
     * @return list<string>|Response 400 refusal envelope on malformed input
     */
    private function m3uCandidates(string $data): array|Response
    {
        $candidates = [];
        $headerSeen = false;
        foreach (preg_split('/\r\n|\r|\n/', $data) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            if (!$headerSeen) {
                if ($line !== '#EXTM3U') {
                    return $this->m3uHeaderRejected();
                }

                $headerSeen = true;
                continue;
            }

            if (str_starts_with($line, '#')) {
                continue;
            }

            $path = strstr($line, '?', true);
            $path = $path === false ? $line : $path;
            $segments = array_values(array_filter(
                explode('/', $path),
                static fn (string $segment): bool => $segment !== ''
            ));
            if ($segments === []) {
                continue;
            }

            // Media ids are UUIDs: prefer the rightmost UUID-shaped segment so
            // both bare-id lines and '/api/v1/media/{id}/stream' style URLs
            // resolve; fall back to the last segment for non-URL references.
            $candidate = end($segments);
            foreach (array_reverse($segments) as $segment) {
                if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $segment) === 1) {
                    $candidate = $segment;
                    break;
                }
            }

            $candidates[] = $candidate;
        }

        if (!$headerSeen) {
            return $this->m3uHeaderRejected();
        }

        return $candidates;
    }

    /**
     * The refusal envelope for M3U data that lacks the required #EXTM3U header.
     */
    private function m3uHeaderRejected(): Response
    {
        return (new Response())->status(400)->json([
            'error' => 'Not a valid M3U playlist (missing #EXTM3U header)',
        ]);
    }

    /**
     * Normalise hydrated media rows into export entries.
     *
     * @param array<int, array<string, mixed>> $items
     * @return list<array{media_item_id: string, name: string, duration_seconds: int}>
     */
    private function exportEntries(array $items): array
    {
        $entries = [];
        foreach ($items as $row) {
            $mediaItemId = $row['id'] ?? null;
            if (!is_string($mediaItemId) || $mediaItemId === '') {
                continue;
            }

            $name = is_string($row['name'] ?? null) ? $row['name'] : '';
            $duration = 0;
            $metadata = $row['metadata'] ?? null;
            $durationSeconds = is_array($metadata) ? ($metadata['duration_seconds'] ?? null) : null;
            if (is_numeric($durationSeconds)) {
                $duration = max(0, (int)$durationSeconds);
            }

            $entries[] = [
                'media_item_id' => $mediaItemId,
                'name' => $name,
                'duration_seconds' => $duration,
            ];
        }

        return $entries;
    }

    /**
     * Render the M3U body: header, name comment, per-item EXTINF + URI.
     * Truncated exports disclose the cap as a trailing comment so no
     * consumer mistakes a partial export for the whole membership.
     *
     * @param list<array{media_item_id: string, name: string, duration_seconds: int}> $entries
     */
    private function renderM3u(string $playlistName, array $entries, bool $truncated, int $total): string
    {
        $lines = ['#EXTM3U'];
        $lines[] = '#PLAYLIST:' . $this->oneLine($playlistName);
        foreach ($entries as $entry) {
            $lines[] = sprintf('#EXTINF:%d,%s', $entry['duration_seconds'], $this->oneLine($entry['name']));
            $lines[] = $entry['media_item_id'];
        }

        if ($truncated) {
            $lines[] = '#PHLIX-TRUNCATED:' . count($entries) . ' of ' . $total;
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * Strip line breaks so a name can never forge extra M3U records.
     */
    private function oneLine(string $text): string
    {
        return preg_replace('/[\r\n]+/', ' ', $text) ?? '';
    }

    /**
     * Safe attachment filename for the M3U download: names are user data
     * and Response::header() refuses CR/LF/NUL outright, so everything
     * outside [A-Za-z0-9._-] collapses to '-'.
     */
    private function attachmentFilename(string $playlistName): string
    {
        $slug = preg_replace('/[^A-Za-z0-9._-]+/', '-', $this->oneLine($playlistName)) ?? '';
        $slug = trim($slug, '-.');
        if ($slug === '') {
            $slug = 'playlist';
        }

        return $slug . '.m3u';
    }

    /**
     * Resolve the acting user id, failing closed on absent/empty identity.
     *
     * The routes already run under AuthMiddleware; this is the in-handler
     * second lock so the controller can never be re-wired onto an
     * unauthenticated group without silently losing its authz predicate.
     */
    private function actorUserId(Request $request): ?string
    {
        $userId = $request->userId;

        return $userId === null || $userId === '' ? null : $userId;
    }

    /**
     * Active-admin predicate (is_admin = 1 AND status = 'active' via
     * UserRepository::findAdminById — never the soft flag). An unwired
     * repository fails closed to non-admin, mirroring
     * SyncPlayController::isAdminUser.
     */
    private function isAdminUser(string $userId): bool
    {
        if ($userId === '' || $this->adminUsers === null) {
            return false;
        }

        return $this->adminUsers->findAdminById($userId) !== null;
    }

    /**
     * Read predicate: own rows, legacy NULL-owner rows, and (for active
     * admins) everything. The owner/legacy hit is an early return so the
     * common member path never queries the users table.
     */
    private function actorSees(Collection $collection, string $actor): bool
    {
        if ($collection->createdBy === $actor || $collection->createdBy === null) {
            return true;
        }

        return $this->isAdminUser($actor);
    }

    /**
     * Write predicate: the owner manages their row; foreign and legacy-NULL
     * rows are admin-only (the interim-gate policy survives exactly for the
     * degenerate unowned case). The owner hit short-circuits before the
     * admin lookup — laziness is pinned in CollectionsOwnerGateTest.
     */
    private function actorManages(Collection $collection, string $actor): bool
    {
        if ($collection->createdBy === $actor) {
            return true;
        }

        return $this->isAdminUser($actor);
    }

    /**
     * The refusal shape every miss shares with genuine absence (no 403 oracle).
     */
    private function collectionNotFound(): Response
    {
        return (new Response())->status(404)->json(['error' => 'Collection not found']);
    }

    /**
     * Same 401 envelope AuthMiddleware emits ({error:Unauthorized,
     * code:auth.required}) — the in-handler fail-closed lock.
     */
    private function unauthorized(): Response
    {
        return (new Response())->status(401)->json([
            'error' => ControllerCopy::UNAUTHENTICATED_LABEL,
            'code' => 'auth.required',
        ]);
    }

    /**
     * Generate a v4 UUID.
     *
     * @return string A formatted UUID string
     */
    private function generateUuid(): string
    {
        return Uuid::v4();
    }
}
