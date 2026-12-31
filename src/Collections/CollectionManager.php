<?php

/**
 * Phlix media server component: Collections.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Collections;

use Phlix\Media\Library\ItemRepository;
use Phlix\Playlists\RuleNode;
use Phlix\Playlists\SmartPlaylistEngine;
use Phlix\Playlists\SmartPlaylistRepository;
use Throwable;
use Workerman\MySQL\Connection;

/**
 * Orchestrator for collection operations.
 *
 * Handles create/update/delete of collections and their items,
 * including smart collection refresh which re-evaluates the
 * underlying smart playlist rules and syncs items via diff.
 *
 * delete() runs its two legs inside ONE transaction on the shared
 * Connection: the container hands this manager and both collection repos the
 * SAME cached Workerman\MySQL\Connection instance, and the Application
 * fallback mints one $db for all — identity law (minors M-SERVER-19).
 *
 * Domain: USER COLLECTIONS — the `src/Collections/` orchestrator for
 * user-created and smart collections keyed by a UUID. Consumers:
 * `CollectionController` (the `/api/v1/collections` routes, resolved from the
 * container by `Application::getCollectionController()`) and
 * `Phlix\Playlists\SmartPlaylistRefreshHandler` (bound in
 * `MediaServicesProvider`).
 *
 * ## Naming twin — read before importing
 *
 * The other "collections" service in this repo is
 * `Phlix\Media\CollectionService` (`src/Media/CollectionService.php`): TMDB
 * box-set sync keyed by an int TMDB id, writing `media_collections` /
 * `media_collection_members` while this domain owns `collections` /
 * `collection_items`. The two share no interface, so a wrong import is not a
 * static error and surfaces only at runtime. Renames are the owner-elected
 * follow-up wave; this header is the stopgap (phlix-server-library-047).
 *
 * @since 0.14.0
 */
class CollectionManager
{
    public function __construct(
        private readonly CollectionRepository $repo,
        private readonly CollectionItemRepository $itemRepo,
        private readonly SmartPlaylistEngine $engine,
        private readonly SmartPlaylistRepository $playlistRepo,
        private readonly ItemRepository $items,
        private readonly Connection $db,
    ) {
    }

    /**
     * Create a new collection.
     *
     * @param Collection $collection Collection to create
     * @return void
     *
     * @since 0.14.0
     */
    public function create(Collection $collection): void
    {
        $this->repo->insert($collection);
    }

    /**
     * Update an existing collection.
     *
     * @param Collection $collection Collection to update
     * @return void
     *
     * @since 0.14.0
     */
    public function update(Collection $collection): void
    {
        $this->repo->update($collection);
    }

    /**
     * Delete a collection and all its items — atomically.
     *
     * @param string $id Collection ID to delete
     * @return void
     *
     * @since 0.14.0
     */
    public function delete(string $id): void
    {
        // minors M-SERVER-19 (W-min108): the two legs are ONE transaction —
        // a crash between them used to leave an item-stripped collection row
        // (or, order-reversed thinking, an orphaned pair). Migration 122's FK
        // CASCADE (landed @9af73642) makes the ORDER forgiving and backstops
        // pre-FK restores; the explicit ordered deletes stay for determinism.
        // The transaction is what makes ATOMICITY. rollBackTrans mirrors the
        // vendor's own pre-reaise rollback (ItemRepository::create note).
        $this->db->beginTrans();

        try {
            $this->itemRepo->deleteAllForCollection($id);
            $this->repo->delete($id);
            $this->db->commitTrans();
        } catch (Throwable $e) {
            $this->db->rollBackTrans();

            throw $e;
        }
    }

    /**
     * Add a media item to a collection — IDEMPOTENT.
     *
     * A duplicate add (double-click / retry / concurrent tab) is a no-op:
     * {@see CollectionItemRepository::insert()} rides the estate's
     * ON DUPLICATE KEY UPDATE idiom, so the existing row keeps its position
     * and added_at and nothing is re-ordered. The max+1 candidate computed
     * here therefore applies to fresh adds only. No existence pre-check: the
     * check-then-act shape is the TOCTOU race WatchHistory::record() narrates;
     * the atomic write is the guard. (M-SERVER-07 — the plain INSERT used to
     * make the second add throw MySQL 1062, surfacing as an HTTP 500.)
     *
     * @param string $collectionId Collection UUID
     * @param string $mediaItemId Media item UUID
     * @return void
     *
     * @since 0.14.0
     */
    public function addItem(string $collectionId, string $mediaItemId): void
    {
        // Get the next sort order position
        $maxSortOrder = $this->itemRepo->getMaxSortOrder($collectionId);
        $this->itemRepo->insert($collectionId, $mediaItemId, $maxSortOrder + 1);
    }

    /**
     * Remove a media item from a collection.
     *
     * @param string $collectionId Collection UUID
     * @param string $mediaItemId Media item UUID
     * @return void
     *
     * @since 0.14.0
     */
    public function removeItem(string $collectionId, string $mediaItemId): void
    {
        $this->itemRepo->delete($collectionId, $mediaItemId);
    }

    /**
     * Bulk add media items from search results.
     *
     * Accepts an array of pre-resolved media item IDs because the
     * search UI already resolved them before calling the API.
     *
     * @param string $collectionId Collection UUID
     * @param array<int, string> $mediaItemIds Array of media item UUIDs to add
     * @return void
     *
     * @since 0.14.0
     */
    public function bulkAddFromSearch(string $collectionId, array $mediaItemIds): void
    {
        if ($mediaItemIds === []) {
            return;
        }

        $maxSortOrder = $this->itemRepo->getMaxSortOrder($collectionId);
        $sortOrder = $maxSortOrder + 1;

        // Batch check which items already exist in collection (single query)
        $existing = $this->itemRepo->findExistingInCollection($collectionId, $mediaItemIds);

        // Build list of items to insert
        $toInsert = [];
        foreach ($mediaItemIds as $mediaItemId) {
            if (!isset($existing[$mediaItemId])) {
                $toInsert[] = ['mediaItemId' => $mediaItemId, 'sortOrder' => $sortOrder];
                $sortOrder++;
            }
        }

        // Batch insert remaining items (single query). The pre-check above is
        // an optimization, not the guard: batchInsert's ODKU no-op arm absorbs
        // any row a concurrent add raced in between (former M-SERVER-07 1062).
        if ($toInsert !== []) {
            $this->itemRepo->batchInsert($collectionId, $toInsert);
        }
    }

    /**
     * Get a collection with its items hydrated — deliberately UNSCOPED (no
     * owner clause, mirroring CollectionRepository::findById). The HTTP layer
     * resolves the row, then runs the ownership predicate in-handler; the
     * identity-free smart-refresh consumers share this surface and must keep
     * seeing every row.
     *
     * @param string $id Collection UUID
     * @return CollectionWithItems|null Collection with items or null if not found
     *
     * @since 0.14.0
     */
    public function getCollectionWithItems(string $id): ?CollectionWithItems
    {
        $collection = $this->repo->findById($id);
        if ($collection === null) {
            return null;
        }

        // Fetch one past the ceiling so truncation is detected without a COUNT.
        $mediaItemIds = $this->itemRepo->findMediaItemIdsForCollection(
            $id,
            CollectionItemRepository::DETAIL_ROW_CEILING + 1
        );
        $truncated = count($mediaItemIds) > CollectionItemRepository::DETAIL_ROW_CEILING;
        if ($truncated) {
            $mediaItemIds = array_slice($mediaItemIds, 0, CollectionItemRepository::DETAIL_ROW_CEILING);
        }

        // Chunked IN() hydration (bounded statement size); order preserved by concatenation.
        $items = [];
        foreach (array_chunk($mediaItemIds, CollectionItemRepository::HYDRATE_CHUNK) as $chunk) {
            foreach ($this->items->findByIds($chunk) as $row) {
                $items[] = $row;
            }
        }

        // When truncated, `total` is the honest membership count, not the capped page.
        $total = $truncated ? $this->itemRepo->countForCollection($id) : count($items);

        return new CollectionWithItems(
            collection: $collection,
            items: $items,
            total: $total,
            truncated: $truncated,
        );
    }

    /**
     * Get all collections for a library.
     *
     * @param string $libraryId Library UUID
     * @return array<int, Collection> Array of collections
     *
     * @since 0.14.0
     */
    public function getCollectionsForLibrary(string $libraryId): array
    {
        return $this->repo->findByLibraryId($libraryId);
    }

    /**
     * Is a smart playlist row with this id present?
     *
     * The single existence oracle the HTTP layer validates
     * `smart_playlist_id` writes against (SRV-M19). The FK edge stays
     * deliberately constraint-free (migrations/122_collections_foreign_keys
     * .sql), so admission control lives HERE, at the request boundary.
     *
     * @param string $smartPlaylistId Candidate playlist id (may be empty —
     *        an empty string can never name a row and answers false)
     * @return bool True only when the row exists
     *
     * @since 0.16.0
     */
    public function smartPlaylistExists(string $smartPlaylistId): bool
    {
        return $this->playlistRepo->findById($smartPlaylistId) !== null;
    }

    /**
     * Refresh a smart collection by re-evaluating its rules.
     *
     * Loads the collection's smartPlaylistId, fetches the SmartPlaylist,
     * evaluates the rules against the library, then diffs the result
     * against current items. Adds new matches, removes non-matches.
     * Does NOT wipe and rebuild to preserve curator sort orders.
     *
     * SRV-M19: returns the applied diff so a silent no-op can never
     * masquerade as success at the HTTP layer. `null` means NOTHING was
     * refreshed — the row is absent, not smart, or its playlist edge is
     * dangling (row deleted out-of-band or written directly; the FK is
     * intentionally constraint-free, migrations/122).
     *
     * @param string $id Collection UUID
     * @return array{items_added:int, items_removed:int}|null Diff counts on a
     *         real refresh, null when no refresh happened
     *
     * @since 0.14.0 (return shape honest since 0.16.0, SRV-M19)
     */
    public function refreshSmartCollection(string $id): ?array
    {
        $collection = $this->repo->findById($id);
        if ($collection === null || $collection->smartPlaylistId === null) {
            return null;
        }

        $playlist = $this->playlistRepo->findById($collection->smartPlaylistId);
        if ($playlist === null) {
            return null;
        }

        // Evaluate the rules against the library
        /** @var array<array<string, mixed>|RuleNode> $rules */
        $rules = $playlist->getRules();
        $matchedItems = $this->engine->evaluateOnScan(
            $rules,
            $playlist->libraryId,
            $playlist->limit,
            $playlist->sortBy,
            $playlist->sortDesc
        );

        // Get current item IDs in the collection
        $currentIds = $this->itemRepo->findMediaItemIdsForCollection($id);
        $newIds = array_column($matchedItems, 'id');

        // Compute diff: items to add (in new but not in current)
        $newIdsStrings = [];
        foreach ($newIds as $idValue) {
            if (is_string($idValue)) {
                $newIdsStrings[] = $idValue;
            } elseif (is_int($idValue) || is_float($idValue)) {
                $newIdsStrings[] = (string) $idValue;
            }
        }
        $currentIdsStrings = [];
        foreach ($currentIds as $idValue) {
            $currentIdsStrings[] = (string) $idValue;
        }
        $toAdd = array_diff($newIdsStrings, $currentIdsStrings);

        // Compute diff: items to remove (in current but not in new)
        $toRemove = array_diff($currentIdsStrings, $newIdsStrings);

        // Apply the whole diff as ONE atomic unit (L5): a failure part-way
        // through used to persist a half-rebuilt membership set. Sort order is
        // computed once up front; the repository batches the diff into chunked
        // multi-row statements inside that single transaction.
        $maxSortOrder = $this->itemRepo->getMaxSortOrder($id);
        $this->itemRepo->applyMemberDiff(
            $id,
            array_values(array_map('strval', $toAdd)),
            array_values(array_map('strval', $toRemove)),
            $maxSortOrder + 1
        );

        return [
            'items_added' => count($toAdd),
            'items_removed' => count($toRemove),
        ];
    }

    /**
     * Find a collection by ID.
     *
     * @param string $id Collection UUID
     * @return Collection|null Found collection or null
     *
     * @since 0.14.0
     */
    public function findById(string $id): ?Collection
    {
        return $this->repo->findById($id);
    }

    /**
     * Get all collections with pagination.
     *
     * @param int $limit Maximum number of collections to return (default: 1000)
     * @param int $offset Number of collections to skip (default: 0)
     *
     * @return array<int, Collection> Array of all collections
     *
     * @since 0.14.0
     */
    public function findAll(int $limit = 1000, int $offset = 0): array
    {
        return $this->repo->findAll($limit, $offset);
    }

    /**
     * Owner-scoped collections for a member: own rows + NULL-owner legacy
     * rows (migration 112 policy). Active admins never call this — the
     * controller hands them the raw findAll() set.
     *
     * @param string $userId Actor user id (non-empty — the controller guards)
     * @param int $limit Maximum number of collections to return (default: 1000)
     * @param int $offset Number of collections to skip (default: 0)
     * @return array<int, Collection> Array of visible collections
     *
     * @since 0.15.0 (collections ownership, Option A)
     */
    public function findAllVisibleTo(string $userId, int $limit = 1000, int $offset = 0): array
    {
        return $this->repo->findAllVisibleTo($userId, $limit, $offset);
    }

    /**
     * Owner-scoped collections for a member within one library: own rows +
     * NULL-owner legacy rows (mirrors findAllVisibleTo). Active admins never
     * call this — the controller hands them the raw getCollectionsForLibrary()
     * set.
     *
     * @param string $libraryId Library UUID
     * @param string $userId Actor user id (non-empty — the controller guards)
     * @return array<int, Collection> Array of visible collections
     *
     * @since 0.15.0 (collections ownership, Option A)
     */
    public function getCollectionsForLibraryVisibleTo(string $libraryId, string $userId): array
    {
        return $this->repo->findVisibleByLibraryId($libraryId, $userId);
    }
}
