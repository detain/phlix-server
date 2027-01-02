<?php

/**
 * Phlix media server component: Playlists.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Playlists;

use Phlix\Collections\CollectionManager;
use Phlix\Collections\CollectionRepository;
use Phlix\Common\Events\ListenerRegistry;

/**
 * Refreshes the smart COLLECTIONS of a library when its content changes.
 *
 * For every smart playlist in the affected library this refreshes the
 * collections linked to that playlist, so their stored membership matches the
 * library again.
 *
 * ⚠ A smart PLAYLIST itself has nothing to refresh, so this class does not
 * touch one. `smart_playlists` (`migrations/004_smart_playlists.sql`) stores
 * rules only — there is no materialised-results table. The live places a
 * smart playlist's rules are ever evaluated are this scan-time path and the
 * on-demand `POST /api/v1/collections/{id}/refresh` (via
 * {@see \Phlix\Collections\CollectionManager::refreshSmartCollection()});
 * there is NO HTTP preview surface —
 * {@see \Phlix\Playlists\SmartPlaylistController::preview()} is an unrouted
 * handler whose `Router::smartPlaylists()` registration helper was deleted by
 * S-http-036 as a dead ungated registrar. A smart COLLECTION is different: its membership IS
 * persisted, in `collection_items`, so it goes stale after a scan until
 * something re-evaluates it. That is the whole job of this class.
 *
 * @since 0.14.0
 */
final class SmartPlaylistRefreshHandler
{
    /**
     * Bound for the fingerprint map: one entry per smart playlist id ever
     * seen by this resident worker instance. Overflow clears the map — the
     * cost of a clear is one full re-evaluation round (fail-open for
     * correctness, fail-closed for memory), mirroring the subscriber's
     * bounded pending set.
     */
    private const MAX_TRACKED_PLAYLISTS = 10_000;

    /**
     * Bound for the per-library revision map (distinct libraries per worker);
     * overflow clears BOTH maps so no stale revision can strand a fingerprint
     * comparison.
     */
    private const MAX_TRACKED_LIBRARIES = 1_024;

    /**
     * Last-evaluated change fingerprint per smart playlist id.
     *
     * @var array<string, array{fp: string, rev: int}>
     */
    private array $playlistStates = [];

    /**
     * Content-change revision per library id, bumped by
     * {@see self::invalidateLibrary()} — the counter that makes "nothing
     * changed since the last refresh" decidable without any DB read.
     *
     * @var array<string, int>
     */
    private array $libraryRevisions = [];

    /**
     * ⚠ Takes NO {@see SmartPlaylistEngine}, deliberately. Evaluating the rules
     * here would be a discarded full-library walk per playlist — see
     * {@see self::refreshLibrary()}; the evaluation that matters happens inside
     * {@see \Phlix\Collections\CollectionManager::refreshSmartCollection()}.
     *
     * @param SmartPlaylistRepository  $repo              Reads the library's smart playlists.
     * @param ListenerRegistry         $listeners         Registry used by {@see self::register()}.
     * @param CollectionManager|null   $collectionManager Performs the collection refresh; when null,
     *     the refresh is a silent no-op, so the container binds it explicitly.
     * @param CollectionRepository|null $collectionRepo   Finds the collections linked to a playlist.
     */
    public function __construct(
        private readonly SmartPlaylistRepository $repo,
        private readonly ListenerRegistry $listeners,
        private readonly ?CollectionManager $collectionManager = null,
        private readonly ?CollectionRepository $collectionRepo = null,
    ) {
    }

    /**
     * Handle library updated event.
     *
     * @param LibraryUpdated $event Event with library_id
     * @return void
     *
     * @since 0.14.0
     */
    public function onLibraryUpdated(LibraryUpdated $event): void
    {
        // A folder-watch update IS a content change: bump the revision so the
        // fingerprint gate below never silences this refresh.
        $this->invalidateLibrary($event->libraryId);
        $this->refreshLibrary($event->libraryId);
    }

    /**
     * Record that a library's content changed: bump its revision so linked
     * collections are re-evaluated on the next refresh even when every smart
     * playlist row (rules, limit, sort) is byte-identical.
     *
     * Pure in-memory bookkeeping — safe on the event dispatch stack.
     *
     * @param string $libraryId Library whose content changed.
     * @return void
     */
    public function invalidateLibrary(string $libraryId): void
    {
        if (
            !array_key_exists($libraryId, $this->libraryRevisions)
            && count($this->libraryRevisions) >= self::MAX_TRACKED_LIBRARIES
        ) {
            $this->libraryRevisions = [];
            $this->playlistStates = [];
        }

        $this->libraryRevisions[$libraryId] = ($this->libraryRevisions[$libraryId] ?? 0) + 1;
    }

    /**
     * Refresh the collections linked to a library's smart playlists.
     *
     * ⚠ **Expensive and fully blocking — per LINKED COLLECTION.** Each
     * {@see \Phlix\Collections\CollectionManager::refreshSmartCollection()}
     * re-evaluates its playlist's rules by walking the WHOLE library in 500-row
     * batches ({@see SmartPlaylistEngine::evaluateOnScan()} →
     * `iterateItemsForLibrary()`) and then writes the membership diff into
     * `collection_items`. Cost is O(library size × linked collections) +
     * O(playlists) blocking DB round-trips: the heavy per-collection walk above,
     * plus one cheap `SELECT` for the library's playlists and one MORE per
     * playlist, because {@see self::refreshCollectionsForPlaylist()} has to query
     * `collections` before it can discover that a playlist has no link at all.
     * So the floor for a library whose smart playlists have no linked collection
     * is `1 + N` cheap `SELECT`s for N playlists, NOT one — measured, 5
     * playlists with zero links issue 6 queries (and one playlist with one link
     * issues 2, the count `tests/Integration/Playlists/SmartPlaylistRefreshTest`
     * pins). Never call this on a PSR-14 dispatch stack or from an HTTP handler
     * — it is driven off a timer by {@see SmartPlaylistRefreshSubscriber}, in
     * the library-scan worker only.
     *
     * The listing and the per-playlist lookups are now gated (phlix-server-
     * library-034): a playlist whose definition fingerprint and whose
     * library's content revision both match the last evaluation is skipped
     * outright, so a re-drain of an unchanged library costs only the one
     * `smart_playlists` `SELECT` — no per-playlist `collections` lookup, no
     * collection walk. The FIRST evaluation of a playlist is always cold, so
     * the `1 + N` floor above still prices the first drain after any change.
     *
     * @param string $libraryId Library UUID whose smart collections are stale.
     * @return void
     *
     * @since 0.14.0
     */
    public function refreshLibrary(string $libraryId): void
    {
        $revision = $this->libraryRevisions[$libraryId] ?? 0;
        $playlists = $this->repo->findByLibraryId($libraryId);

        foreach ($playlists as $playlist) {
            // The playlist itself is deliberately NOT re-evaluated here. It has
            // no stored results to refresh (see the class docblock), and
            // refreshSmartCollection() re-evaluates the same rules itself
            // (CollectionManager:218) before writing the membership diff — so an
            // evaluation here would be a discarded full-library walk per
            // playlist, on the library-scan worker's event loop.
            $fingerprint = sha1(
                $playlist->rulesJson . '|' . $playlist->limit . '|'
                . $playlist->sortBy . '|' . ($playlist->sortDesc ? '1' : '0') . '|'
                . $playlist->updatedAt->format('c')
            );
            $state = $this->playlistStates[$playlist->id] ?? null;
            if ($state !== null && $state['fp'] === $fingerprint && $state['rev'] === $revision) {
                continue;
            }

            $this->refreshCollectionsForPlaylist($playlist->id);

            if (
                !array_key_exists($playlist->id, $this->playlistStates)
                && count($this->playlistStates) >= self::MAX_TRACKED_PLAYLISTS
            ) {
                $this->playlistStates = [];
            }
            $this->playlistStates[$playlist->id] = ['fp' => $fingerprint, 'rev' => $revision];
        }
    }

    /**
     * Refresh all collections that reference a smart playlist.
     *
     * @param string $smartPlaylistId Smart playlist UUID
     * @return void
     *
     * @since 0.14.0
     */
    private function refreshCollectionsForPlaylist(string $smartPlaylistId): void
    {
        if ($this->collectionManager === null || $this->collectionRepo === null) {
            return;
        }

        $collections = $this->collectionRepo->findBySmartPlaylistId($smartPlaylistId);
        foreach ($collections as $collection) {
            $this->collectionManager->refreshSmartCollection($collection->id);
        }
    }

    /**
     * Register this handler to listen for LibraryUpdated events.
     *
     * ⚠ Subscribes {@see self::onLibraryUpdated()} DIRECTLY, so the whole
     * collection refresh (expensive, blocking — see {@see self::refreshLibrary()})
     * runs INLINE on the dispatcher's call stack. Production wiring must not use
     * this: {@see SmartPlaylistRefreshSubscriber} is the registered subscriber,
     * and it only enqueues on the event and drains off a timer. Kept because it
     * is this class's documented API and is exercised by its tests.
     *
     * @return string Listener ID from the registry
     *
     * @since 0.14.0
     */
    public function register(): string
    {
        return $this->listeners->subscribe(
            LibraryUpdated::class,
            [$this, 'onLibraryUpdated']
        );
    }
}
