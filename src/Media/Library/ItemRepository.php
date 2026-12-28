<?php

/**
 * Phlix media server component: Library.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Media\Library;

use Phlix\Collections\SmartRuleVocabulary;
use Phlix\Common\Http\PageLimit;
use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Common\Util\RowMap;
use Phlix\Common\Uuid;
use Phlix\Media\MediaAsset\MediaAssetArtifactPruner;
use Phlix\Server\Http\RequestContext;
use Phlix\Shared\Database\MysqlError;
use Phlix\Stats\StatsCollector;
use Throwable;
use Workerman\MySQL\Connection;

/**
 * ItemRepository provides data access for media items in the database.
 *
 * This repository handles all CRUD operations for media_items and media_streams
 * tables, including querying, searching, filtering by content ratings and genres,
 * and stream management.
 *
 * @author Phlix Development Team
 * @version 1.0.0
 * @description Data access layer for media items with content filtering support
 * @see LibraryManager For library-level operations
 */
class ItemRepository
{
    /**
     * The full `media_items.type` vocabulary — the 13-member ENUM exactly as
     * established by migrations 001 + 011 (track) + 034 (audiobook), mirrored
     * one-for-one by the `MediaType` union in `@phlix/contracts`
     * (dist/media.d.ts). The SPA browse boundary
     * ({@see \Phlix\Server\WebPortal\WebPortalRouter::extractMediaQueryParams()})
     * parses `?types[]=` against this list so an unknown member can never reach
     * an ENUM comparison as noise (review xrepo__server-ui M2).
     */
    public const TYPES = [
        'movie', 'series', 'season', 'episode', 'track', 'music', 'album',
        'artist', 'video', 'audio', 'book', 'photo', 'audiobook',
    ];

    /**
     * Absolute row ceiling for a single listing query (S99 hardening).
     *
     * A last-resort backstop against an unclamped caller-supplied `?limit=`
     * reaching a `LIMIT ?` in a resident Workerman worker. This is NOT the API
     * page-size policy — that is {@see PageLimit::MAX} (100), applied at every
     * request boundary. This ceiling only has to sit *below* "OOM the worker"
     * while staying *above* the largest legitimate internal page
     * ({@see \Phlix\Server\Http\Controllers\PhotoController} asks for 10,000
     * photos for the slideshow), so lowering it to PageLimit::MAX would silently
     * truncate those callers.
     */
    private const ABSOLUTE_ROW_CEILING = 10000;

    /**
     * Deepest row a supplied offset may skip (M16, dba2 major M1).
     *
     * Ten full pages-worth of the largest legitimate internal caller, so no
     * real browse hits it while an abusive `?offset=999999999` can no longer
     * buy an O(offset) scan-and-discard on MySQL's largest table.
     */
    private const MAX_PAGEABLE_OFFSET = 100000;

    /**
     * Largest value set a single {@see findManyByMetadataField()} statement
     * may bind (S-anilist-036).
     *
     * The plugin callers hand this seam at most a walk page (50 ids) or the
     * fixed status vocabulary, so one chunk answers them; the cap exists for
     * any future caller, bounding the statement size and the row set a
     * resident Workerman worker materialises per query — the same bounded-
     * batch discipline as `DuplicateFinder::DEFAULT_BATCH_SIZE`.
     */
    private const METADATA_SET_BATCH_SIZE = 500;

    /** @var Connection Database connection */
    private Connection $db;

    /**
     * Optional stats collector. When wired, item adds/removes are recorded into
     * stats_library_changes, which feeds the admin dashboard activity feed.
     * Null in unit tests / legacy callers (recording no-ops).
     *
     * @var StatsCollector|null
     */
    private ?StatsCollector $statsCollector;

    /**
     * Optional derived-asset pruner (finding phlix-server-library-018). When
     * wired, an item delete also removes its chapters/<id> and trickplay/<id>
     * subtrees from the transcode tree. Null in unit tests / legacy callers
     * (files stay, the DB is still correct).
     *
     * @var MediaAssetArtifactPruner|null
     */
    private ?MediaAssetArtifactPruner $mediaArtifacts;

    /**
     * In-worker TTL cache of the DISTINCT genre facet set, keyed by scope.
     *
     * {@see distinctGenres()} reads the `media_item_genres` join table
     * (migration 051) joined back to `media_items` — a query run fresh on every
     * genre-filter-UI load, even though the genre set changes only when items
     * are scanned or edited. This memoises the computed facet list per scope so
     * repeat loads within the TTL are served from memory without touching the
     * DB.
     *
     * Contract:
     *  - Keyed by library UUID; the unscoped (all-libraries) set uses
     *    {@see GENRE_FACET_GLOBAL_KEY}.
     *  - Each entry carries a monotonic expiry ({@see monotonicMs()} +
     *    {@see GENRE_FACET_CACHE_TTL_MS}); a stale entry is recomputed on the next
     *    read. The TTL is the ONLY cross-worker / cross-process coherence bound —
     *    a scan running in another worker cannot reach this per-worker map, so its
     *    genre changes surface here after at most one TTL window.
     *  - Same-worker writes that can change the genre set ({@see create()},
     *    {@see update()}, {@see delete()}, {@see deleteByLibrary()}) invalidate
     *    eagerly via {@see invalidateGenreFacets()} so a reader in this worker
     *    never observes its own stale write.
     *  - Bounded by {@see GENRE_FACET_CACHE_MAX} with oldest-first eviction via
     *    `array_key_first()`. This is a SECURITY control, not just a size limit:
     *    the scope key includes a caller-supplied, unvalidated `libraryId` query
     *    param (see `WebPortalRouter::getMediaFacets()`), so this map is
     *    attacker-influenced and must stay bounded in a resident Workerman worker,
     *    or an authenticated caller could grow it unbounded by cycling fabricated
     *    library ids.
     *  - Eviction is genuinely LRU (least-recently-*read*), not FIFO
     *    (least-recently-*written*): both the cache-hit path in
     *    {@see distinctGenres()} and its stale-entry recompute path `unset()` the
     *    key immediately before reassigning it, which moves it to the END of the
     *    PHP array — the position `array_key_first()` eviction never touches.
     *    Without that `unset()`, a plain value reassignment of an *existing* key
     *    leaves it in its original position, and a hot/just-refreshed scope could
     *    be evicted ahead of a genuinely cold one.
     *
     * @var array<string, array{genres: list<string>, expires_at: int}>
     */
    private array $genreFacetCache = [];

    /** @var int Genre-facet cache TTL in milliseconds (5 minutes). Genres change rarely. */
    private const GENRE_FACET_CACHE_TTL_MS = 300_000;

    /** @var int Max distinct scopes retained in the in-worker facet LRU before eviction. */
    private const GENRE_FACET_CACHE_MAX = 256;

    /**
     * Cache key standing in for the unscoped (all-libraries) genre facet set. The
     * leading NUL byte cannot collide with any real library UUID key.
     */
    private const GENRE_FACET_GLOBAL_KEY = "\0all-libraries";

    /**
     * In-process memo for {@see self::valueBuckets()} browse-bucket aggregates
     * (S-server-http-09, finding http-012).
     *
     * The letter/year/rating index rails run valueBuckets() on every page
     * request, and each run is a GROUP BY across the whole filtered set. The
     * buckets only shift when items are added, removed or edited, so a
     * short-TTL memo absorbs the read flood at the price of bounded staleness
     * — the posture {@see RatingGate} established with its filter memo: 30 s,
     * NO in-process invalidation hook. After a library change the rails may
     * still show pre-change counts for up to one TTL window; the item list
     * itself is NOT memoized, only the bucket aggregate.
     *
     * Notes:
     *  - The key is a hash over the full SQL plus its bindings, so keys are
     *    caller-influenced (library, filters, field, order) but bounded to 32
     *    hex chars. The LRU cap keeps a churn of distinct callers from growing
     *    the map without limit.
     *  - LRU recency follows the {@see self::$genreFacetCache} convention:
     *    both the hit touch and the store `unset()` the key before
     *    reassigning it so eviction always drops a genuinely cold entry.
     *  - The freshness deadline is FIXED at compute time: a cache hit does not
     *    extend it, so a hot key is recomputed once its TTL elapses instead of
     *    staying stale as long as traffic continues.
     *
     * @var array<string, array{buckets: list<array{value: string|int, count: int}>, expires_at: int}>
     */
    private array $valueBucketsCache = [];

    /** @var int Browse-bucket memo TTL in milliseconds (30 seconds), per the RatingGate posture. */
    private const VALUE_BUCKETS_CACHE_TTL_MS = 30_000;

    /** @var int Max distinct bucket queries retained in-worker before LRU eviction. */
    private const VALUE_BUCKETS_CACHE_MAX = 256;

    /**
     * Consecutive FULLTEXT leg failures that trip the worker-local search
     * breaker (finding library-023). While the breaker is open, search() and
     * searchCount() go straight to their LIKE-shaped statements instead of
     * re-issuing a failing `MATCH … AGAINST` on every request.
     */
    private const FULLTEXT_BREAKER_THRESHOLD = 5;

    /** @var int How long (ms) a tripped breaker stays fully open before one half-open probe is allowed. */
    private const FULLTEXT_BREAKER_COOLDOWN_MS = 60_000;

    /**
     * Rows deleted per statement by {@see deleteByLibrary()} (finding
     * library-026). Each batch is its own autocommit transaction, so clearing a
     * huge library no longer holds one unbounded DELETE — and its
     * `media_streams`/`media_item_genres` cascade — open for the whole sweep.
     */
    private const LIBRARY_CLEAR_BATCH_SIZE = 500;

    /**
     * TOTAL INSERT attempts {@see addExternalSubtitleStream()} makes before
     * giving up (finding library-025): the first derive-and-insert plus two
     * re-derivations of `MAX(stream_index) + 1` after losing the race to a
     * concurrent insert. Migration 136's `UNIQUE (media_item_id,
     * stream_index)` is what makes the collision detectable; this bound keeps a
     * pathologically contended item from spinning forever.
     */
    private const EXTERNAL_SUBTITLE_INDEX_ATTEMPTS = 3;

    /**
     * The writable-column allowlist for {@see update()} (finding library-024).
     *
     * Every generated/identity/machinery column is deliberately absent:
     * `id`/`library_id` (identity — re-pointing an item is a different
     * operation), `created_at`/`updated_at` (maintained by MySQL defaults),
     * `path_hash` and `year_sort` (GENERATED — writing them is error 3105),
     * and `parent_id`-less structural keys are simply not here. The list is the
     * union of the physical columns migrations gave `media_items`
     * (001/003/024/031/043/050/054/067/071) minus the rows above; a caller key
     * outside it is DROPPED, never interpolated into the SET list.
     *
     * The `title` client vocabulary is translated to `name` at the loop head
     * (it was never a column — the column is `name`, migration 001).
     *
     * @var list<string>
     */
    private const UPDATABLE_COLUMNS = [
        'parent_id',
        'name',
        'type',
        'path',
        'metadata_json',
        'intro_start_seconds',
        'intro_end_seconds',
        'outro_start_seconds',
        'outro_end_seconds',
        'chapters_json',
        'intro_confidence',
        'outro_confidence',
        'metadata_refreshed_at',
        'canonical_key',
        'sort_title',
        'content_rating',
        'trickplay_sprite_path',
        'trickplay_timeline_path',
        'rating_score',
        'rating_votes',
        'streams_probed_at',
    ];

    /**
     * Streak of consecutive FULLTEXT-leg failures observed by THIS worker
     * (finding library-023). Reset by any fulltext success; a reset never has
     * to be cross-process accurate — the breaker is a per-process circuit
     * breaker, matching the per-worker posture of every other cache here.
     *
     * @var int
     */
    private int $fulltextFailureStreak = 0;

    /**
     * Monotonic-ms instant until which the search breaker stays fully open
     * (0 = closed). After it passes, the next search issues exactly one
     * half-open probe: success closes the breaker, failure re-opens it for
     * another cooldown.
     *
     * @var int
     */
    private int $fulltextBreakerOpenUntilMs = 0;

    /**
     * Constructor for ItemRepository.
     *
     * @param Connection $db Database connection for media item persistence
     * @param StatsCollector|null $statsCollector Optional collector; records
     *        item add/remove changes for the admin dashboard when supplied.
     * @param MediaAssetArtifactPruner|null $mediaArtifacts Optional pruner;
     *        removes the item's derived-asset subtrees on delete (finding
     *        phlix-server-library-018, S-server-library-15).
     */
    public function __construct(
        Connection $db,
        ?StatsCollector $statsCollector = null,
        ?MediaAssetArtifactPruner $mediaArtifacts = null
    ) {
        $this->db = $db;
        $this->statsCollector = $statsCollector;
        $this->mediaArtifacts = $mediaArtifacts;
    }

    /**
     * Record a library-change stat for the admin dashboard.
     *
     * No-ops when no {@see StatsCollector} is wired. Any failure is swallowed
     * so statistics collection can never break a library scan or delete.
     *
     * @param string      $changeType   'item_added', 'item_removed', or 'library_cleared'.
     * @param string|null $mediaItemId  Affected media item UUID, if applicable.
     * @param string|null $libraryId    Owning library UUID, if known.
     */
    private function recordChange(string $changeType, ?string $mediaItemId, ?string $libraryId): void
    {
        if ($this->statsCollector === null) {
            return;
        }
        try {
            $this->statsCollector->recordLibraryChange($changeType, $mediaItemId, $libraryId);
        } catch (Throwable) {
            // Stats recording must never break library operations.
        }
    }

    /**
     * Finds a media item by its unique identifier.
     *
     * @param string $id The media item's unique identifier
     * @return array<string, mixed>|null The hydrated media item array or null if not found
     */
    public function findById(string $id): ?array
    {
        $result = $this->db->query(
            "SELECT * FROM media_items WHERE id = ?",
            [$id]
        );

        $row = $this->firstRow($result);
        if ($row === null) {
            return null;
        }

        $item = $this->hydrateItem($row);

        // P5-S2: apply profile tag restrictions — if the item is blocked by
        // the current profile's tags, treat it as not found (return null).
        $filtered = $this->filterItemsByTags([$item]);
        return $filtered[0] ?? null;
    }

    /**
     * Finds multiple media items by their unique identifiers.
     *
     * `$applyProfileTagFilter = false` is for callers that resolve ONE logical
     * page in several batched calls (see {@see \Phlix\Dlna\LibraryBridge}): the
     * profile tag filter costs two `profile_tags` queries per call, so running
     * it per batch repeats those queries for no change in the returned rows.
     * Such a caller MUST apply {@see self::filterItemsByTags()} itself, once,
     * to the concatenated result — the filter is a per-item predicate that
     * preserves relative order, so filtering once over the whole list yields
     * exactly the rows and order that filtering each batch would have.
     *
     * @param array<int, string> $ids Array of media item UUIDs
     * @param bool $applyProfileTagFilter Whether to apply the current profile's
     *                                    tag restrictions before returning.
     * @return list<array<string, mixed>> Hydrated media items (preserves order of input IDs)
     */
    public function findByIds(array $ids, bool $applyProfileTagFilter = true): array
    {
        if ($ids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $results = $this->db->query(
            "SELECT * FROM media_items WHERE id IN ({$placeholders})",
            $ids
        );

        $rows = $this->hydrateRows($results);

        // Preserve order of input IDs
        $indexed = [];
        foreach ($rows as $row) {
            $id = $row['id'] ?? '';
            if (!is_string($id)) {
                continue;
            }
            $indexed[$id] = $row;
        }

        $ordered = [];
        foreach ($ids as $id) {
            if (isset($indexed[$id])) {
                $ordered[] = $indexed[$id];
            }
        }

        // P5-S2: apply profile tag restrictions — filter out any items blocked
        // by the current profile's tags. Items that pass the filter keep their
        // original relative order.
        return $applyProfileTagFilter ? $this->filterItemsByTags($ordered) : $ordered;
    }

    /**
     * Finds a media item by its filesystem path.
     *
     * Two passes so the lookup is correct for EVERY type while staying indexed
     * for the common case:
     *  1. Fast, indexed `path_hash = SHA1(path)` lookup through the
     *     `(library_id, path_hash)` unique index (migrations 072 + 087). This
     *     resolves the SIX COVERED types — `episode, movie, audio, book, track,
     *     audiobook` — whose generated path_hash is non-NULL, with the raw
     *     `path = ?` guarding a SHA1 collision.
     *  2. If Pass 1 misses, a raw `path = ?` fallback. The SEVEN UNCOVERED types
     *     (`series, season, album, artist, music, video, photo`) have a NULL
     *     path_hash, and `NULL = <hash>` is never true in SQL, so Pass 1 can never
     *     see them —
     *     without this fallback find-or-create would create an endless stream of
     *     duplicate rows for those types on every rescan. When `$libraryId` is
     *     supplied the fallback is anchored to it (an index range on the composite
     *     index's leading column); callers without one incur an unindexed scan, so
     *     every in-tree scanner/manager caller passes its libraryId.
     *
     * @param string      $path     The absolute filesystem path to the media file
     * @param string|null $libraryId Optional library scope. When provided, the fast
     *                               pass uses the composite index and the fallback
     *                               stays an index range on library_id.
     * @return array<string, mixed>|null The hydrated media item array or null if not found
     */
    public function findByPath(string $path, ?string $libraryId = null): ?array
    {
        $hash = sha1($path);

        // Pass 1 — the fast, indexed lookup. `path_hash` (migrations 072 + 087) is
        // the STORED SHA1 of the path but ONLY for the six covered types
        // (episode/movie/audio/book/track/audiobook); the other seven
        // (series/season/album/artist/music/video/photo) hash to NULL. So this pass
        // resolves the covered types through the `(library_id, path_hash)` unique
        // index as a point lookup, with the raw `path = ?` guarding an
        // (astronomically rare) SHA1 collision so a foreign path can never win.
        // ⚠ The covered set is the ENUM member list in migration 087's generating
        // expression — READ IT, never guess it. `track` and `audiobook` were added
        // by 087 and earlier comments in this file called them uncovered.
        if ($libraryId !== null) {
            $result = $this->db->query(
                "SELECT * FROM media_items WHERE library_id = ? AND path_hash = ? AND path = ?",
                [$libraryId, $hash, $path]
            );
        } else {
            $result = $this->db->query(
                "SELECT * FROM media_items WHERE path_hash = ? AND path = ?",
                [$hash, $path]
            );
        }

        $row = $this->firstRow($result);
        if ($row !== null) {
            return $this->hydrateItem($row);
        }

        // Pass 2 — raw-path fallback for the UNCOVERED types. Their generated
        // `path_hash` is NULL, and in SQL `NULL = <hash>` is never true, so Pass 1
        // silently misses them EVERY time. Without this fallback the scanner's
        // find-or-create degrades to always-create for those types (series/season
        // containers, photos, and the music `album`/`artist` containers), forking a
        // fresh DUPLICATE row on every rescan — and no unique constraint catches it,
        // because a NULL `path_hash` never collides with another NULL in a unique
        // index. `path_hash` is therefore an ACCELERATOR for the covered types,
        // never the sole predicate. Anchoring to `library_id` keeps this an index
        // range on the composite index's leading column, not a full-table scan.
        // (Callers without a libraryId fall through to an unindexed `path = ?` scan;
        // every in-tree scanner/manager caller passes its libraryId, so that branch
        // is a rarely-hit last resort.)
        //
        // ⚠ S151 DELIBERATELY DID NOT CONVERT THIS PASS. Its whole purpose is the
        // types for which `path_hash` is NULL, and `type` is not constrained by the
        // statement at all, so adding `path_hash = ?` here would make the fallback
        // match NOTHING — a fast wrong answer replacing a slow right one. That is
        // the opposite of the fix; leave it raw.
        if ($libraryId !== null) {
            $result = $this->db->query(
                "SELECT * FROM media_items WHERE library_id = ? AND path = ?",
                [$libraryId, $path]
            );
        } else {
            $result = $this->db->query(
                "SELECT * FROM media_items WHERE path = ?",
                [$path]
            );
        }

        $row = $this->firstRow($result);
        if ($row === null) {
            return null;
        }

        return $this->hydrateItem($row);
    }

    /**
     * Finds the first media item whose `metadata_json` blob carries a given
     * value at a given key.
     *
     * Host hook (Wave 2) for plugin reverse-lookups: the anilist plugin stores
     * a MyAnimeList id at the TOP LEVEL of the blob (`buildMetadataFromEntry()`
     * writes `metadata_json.$.mal_id`, persisted through
     * `update($id, ['metadata_json' => …])`) and needs to map that external id
     * back to the local row for watchlist write-back. Before this method the
     * plugin had only a null-returning `resolveMediaItemIdByMalId()` seam.
     *
     * `$field` names the JSON key, resolved against `metadata_json`:
     *  - a bare key (e.g. `mal_id`) → the TOP-LEVEL key `$.mal_id`. This is
     *    exactly where anilist (and every plugin doing a flat enrichment write)
     *    lands its ids.
     *  - a dotted key (e.g. `external_ids.imdb`) → the nested path
     *    `$.external_ids.imdb`. This is where the host's own metadata resolver
     *    stamps canonical ids (see {@see \Phlix\Media\Metadata\Resolution\FieldMappers}
     *    → `external_ids.<source>`).
     *
     * The JSON path is derived from a strictly-validated `$field`
     * (`[A-Za-z0-9_]` segments joined by single dots — see
     * {@see self::metadataJsonPath()}); anything else returns null without
     * touching the DB. Both the path and the searched `$value` are bound as
     * query parameters — nothing is interpolated into the SQL text, so no
     * caller-supplied value can inject. The match is on the UNQUOTED scalar, so
     * a JSON number (`mal_id`) and a JSON string (an imdb id) both compare
     * equal to a scalar `$value`. `LIMIT 1` bounds the read.
     *
     * Returns the FIRST matching hydrated item (same plain-array shape as
     * {@see findById()}/{@see findByPath()}), or null when the field name is
     * invalid, `$value` is null/non-scalar, or no row matches. Like
     * {@see findByPath()} — and unlike the user-facing {@see findById()} — it
     * does NOT apply profile tag restrictions: this is a mechanical identity
     * lookup for background write-back, which has no request profile.
     *
     * @param string $field Top-level or dotted `metadata_json` key.
     * @param mixed  $value Scalar value to match (compared as a string).
     * @return array<string, mixed>|null Hydrated item, or null.
     */
    public function findByMetadataField(string $field, mixed $value): ?array
    {
        if ($value === null || !is_scalar($value)) {
            return null;
        }

        $path = self::metadataJsonPath($field);
        if ($path === null) {
            return null;
        }

        $result = $this->db->query(
            'SELECT * FROM media_items'
            . ' WHERE JSON_UNQUOTE(JSON_EXTRACT(metadata_json, ?)) = ?'
            . ' LIMIT 1',
            [$path, (string) $value]
        );

        $row = $this->firstRow($result);
        if ($row === null) {
            return null;
        }

        return $this->hydrateItem($row);
    }

    /**
     * Builds a safe MySQL JSON path (`$.a.b`) from a caller-supplied
     * `metadata_json` key for {@see findByMetadataField()}.
     *
     * Only accepts `[A-Za-z0-9_]` segments joined by single dots; anything else
     * (empty, leading/trailing/double dots, wildcards, quotes, brackets)
     * returns null. The resulting path is still bound as a query parameter — so
     * this validation is defence-in-depth against a malformed key rather than
     * the sole injection guard.
     *
     * @return string|null e.g. `mal_id` → `$.mal_id`,
     *                      `external_ids.imdb` → `$.external_ids.imdb`,
     *                      invalid → null.
     */
    private static function metadataJsonPath(string $field): ?string
    {
        if ($field === '' || preg_match('/^[A-Za-z0-9_]+(?:\.[A-Za-z0-9_]+)*$/', $field) !== 1) {
            return null;
        }

        return '$.' . $field;
    }

    /**
     * Finds every media item whose `metadata_json` blob carries ANY of the
     * given values at a given key — the set form of
     * {@see findByMetadataField()}.
     *
     * Host reverse-lookup seam REQUESTED by the anilist plugin
     * (S-anilist-036 / finding anilist-006): its watchlist walk probes
     * `method_exists($itemRepository, 'findManyByMetadataField')` and, once
     * this exists, answers a whole walk page (up to SYNC_PAGE_SIZE=50
     * distinct `mal_id`s) — and the removal-convergence sweep enumerates all
     * `anilist_status` stamps — in one query per chunk instead of one
     * unindexed `JSON_EXTRACT` full-table scan per value. On hosts without
     * the seam the plugin keeps its capped per-id fallback untouched.
     *
     * Same field grammar and binding law as the single-value form:
     * `$field` is validated by {@see self::metadataJsonPath()} and the
     * derived path is BOUND, never interpolated; every value is bound as a
     * string parameter, so a JSON number (`mal_id`) and a JSON string (an
     * imdb id) both compare equal exactly as in
     * {@see findByMetadataField()}. Non-scalar values are dropped, repeated
     * values collapse, and the IN list is chunked at
     * {@see self::METADATA_SET_BATCH_SIZE} so no caller can mint an
     * unbounded statement. Empty input (or an invalid field, or a set with
     * no scalar left) short-circuits to `[]` without touching the DB — a
     * malformed `IN ()` would otherwise reach MySQL.
     *
     * Like {@see findByMetadataField()} this is a mechanical identity
     * lookup for background write-back, not a user-facing read: no profile
     * tag filter, and no `LIMIT` — the convergence sweep's contract is the
     * COMPLETE stamped-row set; truncating it would retract membership
     * claims the walk never saw. Rows come back hydrated (the decoded blob
     * in `metadata`, same plain-array shape as {@see findById()}).
     *
     * @param string $field Top-level or dotted `metadata_json` key.
     * @param array<array-key, mixed> $values Scalar values to match; each is
     *                                        compared as a string.
     * @return list<array<string, mixed>> Hydrated matching items, in DB
     *                                    order (a row matches at most one
     *                                    value of a scalar key, and chunks
     *                                    are disjoint, so no repeats).
     */
    public function findManyByMetadataField(string $field, array $values): array
    {
        if ($values === []) {
            return [];
        }

        $path = self::metadataJsonPath($field);
        if ($path === null) {
            return [];
        }

        // Normalise into the single-value form's comparison domain: scalars
        // cast to string (the bound parameter MySQL compares against
        // JSON_UNQUOTE), non-scalars dropped, repeats collapsed.
        $bound = [];
        foreach ($values as $value) {
            if ($value === null || !is_scalar($value)) {
                continue;
            }
            $bound[] = (string) $value;
        }
        $bound = array_values(array_unique($bound));
        if ($bound === []) {
            return [];
        }

        $rows = [];
        foreach (array_chunk($bound, self::METADATA_SET_BATCH_SIZE) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $results = $this->db->query(
                'SELECT * FROM media_items'
                . ' WHERE JSON_UNQUOTE(JSON_EXTRACT(metadata_json, ?)) IN (' . $placeholders . ')',
                array_merge([$path], $chunk)
            );
            foreach ($this->hydrateRows($results) as $row) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * Find an existing media item by path, or create it — race-safe.
     *
     * Resolves the duplicate-row race that exists when multiple scanner workers
     * try to create the same media item concurrently: the naive find-then-create
     * pattern inserts two rows when the second worker passes the existence check
     * before the first worker's INSERT commits.
     *
     * Logic:
     *  1. Look the item up by path. If it already exists, return its ID —
     *     no write, no side effects.
     *  2. Otherwise delegate to {@see create()}, which performs the INSERT *and*
     *     all of its side effects (media_item_genres sync, stats change record,
     *     genre-facet cache invalidation, UTF-8 path/name scrubbing, sort_title,
     *     canonical_key). We deliberately reuse create() rather than duplicating
     *     that logic so an upsert-created row is byte-for-byte identical to a
     *     create()-created one.
     *  3. If create()'s INSERT fails because a concurrent worker inserted the
     *     same path first (MySQL 1062 against the `(library_id, path_hash)`
     *     unique index from migration 072), swallow the error and return the
     *     row that now exists. Any other failure is re-thrown unchanged —
     *     narrowly, by driver error, not by "did a row for this path happen to
     *     exist afterwards" (the old loose test made a half-failed create read
     *     back as a silent success).
     *
     * NB: the 1062 branch can only fire once migration 072's unique index is in
     * place; before that there is no path constraint to violate, so step 1 is the
     * only guard. That is intentional — the index is the durable guarantee and
     * this method is forward-compatible with it.
     *
     * @param array<string, mixed> $data Media item data (same shape as {@see create()}).
     *                                   Required keys: library_id, name, type, path.
     * @param bool $callerConfirmedAbsent When the caller has ALREADY established
     *        (via its own {@see findByPath()}) that no row exists for this path,
     *        pass true to skip the redundant pre-check and go straight to the
     *        race-safe create. The scanner's per-file path does exactly this.
     *        Leave false (default) for callers that have not looked the path up —
     *        e.g. container creation, whose rows are exempt from the
     *        `(library_id, path_hash)` unique index and therefore cannot rely on
     *        the 1062 catch below for de-duplication.
     * @return string The ID of the existing or newly created media item.
     * @throws Throwable When create() fails for any reason other than a losing
     *                   concurrent insert on the same path.
     */
    public function upsertByPath(array $data, bool $callerConfirmedAbsent = false): string
    {
        $path = isset($data['path']) && is_string($data['path']) ? $data['path'] : '';
        $libraryId = isset($data['library_id']) && is_string($data['library_id']) ? $data['library_id'] : null;

        if (!$callerConfirmedAbsent) {
            $existing = $this->findByPath($path, $libraryId);
            if (is_array($existing) && isset($existing['id']) && is_string($existing['id'])) {
                return $existing['id'];
            }
        }

        try {
            return $this->create($data);
        } catch (Throwable $e) {
            // Only a duplicate-key violation is a lost race. Anything else —
            // a broken connection, an FK rejection, a value error — surfaces
            // EVEN when a row for this path happens to exist: the old
            // catch-anything-and-re-check turned half-failed creates into
            // silent successes (a row inserted by leg one of a multi-leg
            // failure read back as "the race winner").
            if (!self::isDuplicateKeyError($e)) {
                throw $e;
            }
            // A concurrent worker inserted the same path between our existence
            // check and the INSERT (unique-index violation). Reuse their row.
            $raced = $this->findByPath($path, $libraryId);
            if (is_array($raced) && isset($raced['id']) && is_string($raced['id'])) {
                return $raced['id'];
            }
            // A duplicate on some OTHER key (e.g. a generated id colliding
            // with PRIMARY) and no row for this path: not our race — surface.
            throw $e;
        }
    }

    /**
     * Is this failure the database's duplicate-key error (MySQL 1062)?
     *
     * `Workerman\MySQL\Connection::execute()` raises two shapes of it: the raw
     * `PDOException` (the retry-after-disconnect path, driver code intact in
     * `errorInfo[1]`) and a re-wrapped one ("SQL:<sql> <message>", SQLSTATE in
     * getCode(), errorInfo lost). Both are recognised. SQLSTATE siblings are
     * not: 1451/1452 FK rejections share 23000, so the duplicate is told apart
     * by the driver message text once the vendor re-wrap has dropped the code.
     */
    private static function isDuplicateKeyError(Throwable $e): bool
    {
        if (!$e instanceof \PDOException) {
            return false;
        }

        // Raw shape: errorInfo = [SQLSTATE, driver-code, driver-message].
        $code = MysqlError::driverCode($e->errorInfo);
        if ($code !== null && MysqlError::isDuplicateKey($code)) {
            return true;
        }

        // Vendor re-wrap: errorInfo dropped, code is SQLSTATE 23000.
        return (string) $e->getCode() === MysqlError::SQLSTATE_INTEGRITY
            && str_contains($e->getMessage(), MysqlError::DUPLICATE_ENTRY_PHRASE);
    }

    /**
     * Whether a Throwable is the connections' nested-BEGIN refusal — an outer
     * transaction is already open on this connection and the scope we asked for
     * is not ours to open. Both connection classes surface the vendor PDOException
     * carrying this message (PhlixMySQLConnection delegates bare on the
     * same-coroutine holder branch); message-matching is the only signal, as
     * PDO throws it client-side with no SQLSTATE/driver code of its own.
     * {@see syncGenreRows()} only meets it in the racy arm between its
     * pre-probe and its BEGIN — the healthy join path never asks.
     */
    private static function isNestedTransactionError(Throwable $e): bool
    {
        return str_contains($e->getMessage(), 'already an active transaction');
    }

    /**
     * Batch lookup of media items by filesystem path — a single
     * `WHERE library_id = ? AND path_hash IN (SHA1(?), ...)` query rather than
     * one {@see findByPath()} call per candidate.
     *
     * When `$libraryId` is supplied the predicate leads with `library_id = ?`
     * so the `(library_id, path_hash)` unique index from migration 072 is used
     * left-prefix-first (an index scan, not a table scan). Omitting the
     * `library_id` — the pre-fix behaviour — left the composite index's leading
     * column unbound, so MySQL could not use it and the hot batch path
     * full-scanned `media_items` on every scan/rescan. The scanner always scans
     * one library at a time and passes its id (see {@see MediaScanner::processScanBatch()}).
     * The optional fallback (no `$libraryId`) mirrors {@see findByPath()} and is
     * retained for callers without library context.
     *
     * The indexed `path_hash` column is the STORED SHA1 of the path. Each
     * returned row's *raw* path is verified for exact membership in the input
     * list, so a hypothetical SHA1 collision (a different path hashing to the
     * same value) can never leak a foreign row into the map.
     *
     * TWO PASSES for correctness: `path_hash` is non-NULL ONLY for the six types
     * migration 087's generating expression covers (episode/movie/audio/book/
     * track/audiobook); the other seven (series/season/album/artist/music/video/
     * photo) hash to NULL and `NULL IN (...)` is never true, so
     * Pass 1 can never see them. A second `WHERE library_id = ? AND path IN (...)`
     * pass — over only the paths NOT resolved by Pass 1, so bounded by the batch
     * size and scoped to the library — resolves the NULL-hash rows by exact path.
     * Without it the scanner would create a full duplicate set for those types on
     * every rescan. Pass 2 is skipped entirely when Pass 1 resolves everything
     * (the deduped-type rescan hot path stays a single query).
     *
     * Used by {@see MediaScanner::scanFlat()} (S8) to determine, for a whole
     * batch of scan candidates at once, which ones are already indexed
     * (rescan → backfill only) versus brand new (probe + create), avoiding an
     * N+1 query pattern on every scan/rescan.
     *
     * @param array<int, string> $paths Absolute filesystem paths to look up.
     *                                  Duplicates are harmless (the map is
     *                                  keyed by path, so a repeat collapses).
     * @param string|null $libraryId Optional library scope. When provided,
     *                               enables use of the `(library_id, path_hash)`
     *                               index and scopes the result to that library
     *                               (a path that also exists in a *different*
     *                               library is correctly excluded).
     * @return array<string, array<string, mixed>> Hydrated media item rows
     *         keyed by their `path` column. Paths with no matching row are
     *         simply absent from the map (never a null entry). Empty input
     *         short-circuits to `[]` without querying (a malformed
     *         `IN ()` would otherwise be sent to MySQL).
     */
    public function findPathsMap(array $paths, ?string $libraryId = null): array
    {
        if ($paths === []) {
            return [];
        }

        // Set of requested raw paths for O(1) exact-membership verification —
        // the true raw-path tiebreak against an astronomically rare SHA1
        // collision (a foreign path that hashed into our IN-set), and the scope
        // for the raw-path fallback pass below.
        $pathSet = array_flip($paths);

        // Pass 1 — the fast, indexed batch lookup over path_hash. Resolves the SIX
        // COVERED types (episode/movie/audio/book/track/audiobook — migration 087)
        // whose STORED path_hash is
        // non-NULL, through the `(library_id, path_hash)` index (leading with
        // library_id when supplied so the composite index is used left-prefix
        // first, an index scan rather than a full table scan).
        $hashes = array_map('sha1', $paths);
        $placeholders = implode(',', array_fill(0, count($hashes), '?'));

        if ($libraryId !== null) {
            $results = $this->db->query(
                "SELECT * FROM media_items WHERE library_id = ? AND path_hash IN ({$placeholders})",
                array_merge([$libraryId], $hashes)
            );
        } else {
            $results = $this->db->query(
                "SELECT * FROM media_items WHERE path_hash IN ({$placeholders})",
                $hashes
            );
        }

        $map = [];
        foreach ($this->hydrateRows($results) as $row) {
            $path = $row['path'] ?? null;
            if (is_string($path) && $path !== '' && isset($pathSet[$path])) {
                $map[$path] = $row;
            }
        }

        // Pass 2 — raw-path fallback for the UNCOVERED types whose path_hash is
        // NULL (series/season/album/artist/music/video/photo). `NULL IN (...)` is
        // never true, so Pass 1 cannot see them and every such row would be reported
        // "absent" → the scanner would create a FULL DUPLICATE item set on every
        // rescan (no unique constraint catches a NULL-hash path). Only the input
        // paths NOT already resolved by Pass 1 are re-probed, so this is bounded
        // by the batch size and scoped to `library_id` (an index range on the
        // composite index's leading column) — never a full-library scan per path.
        // On a deduped-type rescan (the hot path) every path resolves in Pass 1,
        // so `$unresolved` is empty and Pass 2 never runs — the single-query fast
        // path is preserved.
        //
        // ⚠ S151 DELIBERATELY DID NOT CONVERT THIS PASS either. It exists precisely
        // for the rows whose `path_hash` IS NULL, and the statement puts no
        // constraint on `type`, so adding a hash predicate would make it match
        // nothing. It is unindexed on `path` by necessity, but it is bounded (only
        // the batch's Pass-1 misses) and scoped to `library_id`.
        $unresolved = [];
        foreach ($paths as $path) {
            if (!isset($map[$path])) {
                $unresolved[$path] = true;
            }
        }

        if ($unresolved !== []) {
            $unresolvedPaths = array_keys($unresolved);
            $rawPlaceholders = implode(',', array_fill(0, count($unresolvedPaths), '?'));

            if ($libraryId !== null) {
                $rawResults = $this->db->query(
                    "SELECT * FROM media_items WHERE library_id = ? AND path IN ({$rawPlaceholders})",
                    array_merge([$libraryId], $unresolvedPaths)
                );
            } else {
                $rawResults = $this->db->query(
                    "SELECT * FROM media_items WHERE path IN ({$rawPlaceholders})",
                    $unresolvedPaths
                );
            }

            foreach ($this->hydrateRows($rawResults) as $row) {
                $path = $row['path'] ?? null;
                // Accept only a requested-and-still-unresolved raw path (the hash
                // pass wins on any overlap; the fallback never clobbers it).
                if (is_string($path) && $path !== '' && isset($unresolved[$path]) && !isset($map[$path])) {
                    $map[$path] = $row;
                }
            }
        }

        return $map;
    }

    /**
     * Finds a TOP-LEVEL (parent-less) media item whose stored canonical dedup
     * key matches, scoped to one library and type.
     *
     * This is the canonical-key fallback for {@see MediaScanner} when an exact
     * synthetic-path / file-path lookup misses: two rows whose titles slug
     * differently (separators, year bleed, a parse failure, a flat→per-directory
     * re-scan) but resolve to the SAME {@see CanonicalKey::forItem()} are in fact
     * the same show/film, so the scanner reuses the existing container instead of
     * creating a second top-level row.
     *
     * Since migration 043 the key is a first-class, INDEXED `canonical_key`
     * column (the source of truth, kept in lockstep with the
     * `metadata_json.canonical_key` blob by {@see create()}/{@see update()}). The
     * match reads that column directly so the index
     * `(library_id, type, canonical_key)` is used — a `JSON_EXTRACT` predicate
     * could never be index-covered. The value is bound with a positional
     * placeholder (colon-free, parameterised — no SQL injection). Restricting to
     * `parent_id IS NULL` keeps the match to true containers (series/movie),
     * never a season/episode.
     *
     * @param string $libraryId    Owning library UUID — scope the match to one library.
     * @param string $type         Container type ('series' or 'movie').
     * @param string $canonicalKey The {@see CanonicalKey::forItem()} value to match.
     * @return array<string, mixed>|null The first hydrated matching top-level item,
     *         or null when no match / an empty key is given.
     */
    public function findTopLevelByCanonical(string $libraryId, string $type, string $canonicalKey): ?array
    {
        // An empty key is never a meaningful match (a title with nothing
        // alphanumeric and no year/external id) — short-circuit so we never
        // collapse unrelated unkeyable rows together.
        if ($canonicalKey === '') {
            return null;
        }

        $result = $this->db->query(
            "SELECT * FROM media_items
             WHERE library_id = ?
               AND type = ?
               AND parent_id IS NULL
               AND canonical_key = ?
             LIMIT 1",
            [$libraryId, $type, $canonicalKey]
        );

        $row = $this->firstRow($result);
        if ($row === null) {
            return null;
        }

        return $this->hydrateItem($row);
    }

    /**
     * Pages the TOP-LEVEL (parent-less) items of one library in a FIXED batch.
     *
     * This is the paging primitive {@see DuplicateFinder} streams a library
     * through to find merge candidates: it returns one bounded batch of
     * containers/movies (`parent_id IS NULL`) ordered by a stable key (`id`) so
     * successive `offset` pages neither skip nor repeat a row, and the whole
     * library never materialises in memory at once (resident-memory safe in the
     * long-lived worker). Ordering by `id` (not the article-stripped title) is
     * deliberate — paging only needs a stable, total order, and `id` is the
     * primary key, so it is the cheapest non-skewing cursor.
     *
     * @param string $libraryId Owning library UUID.
     * @param int    $limit     Maximum rows in this batch, clamped to
     *                          `[1, self::ABSOLUTE_ROW_CEILING]` (S99 backstop,
     *                          same idiom as {@see getAllByType()}).
     * @param int    $offset    Rows to skip (page * limit; negative offsets
     *                          normalize to 0).
     * @return array<int, array<string, mixed>> Hydrated top-level rows (may be
     *         fewer than $limit on the final page; empty past the end).
     */
    public function getTopLevelByLibrary(string $libraryId, int $limit = 500, int $offset = 0): array
    {
        // ORDER BY id ASC is already TOTAL (the primary key is the sort key —
        // see the docblock law above), so only the S99 ceiling + offset
        // normalisation were missing for this paging method.
        $results = $this->db->query(
            "SELECT * FROM media_items
             WHERE library_id = ? AND parent_id IS NULL
             ORDER BY id ASC
             LIMIT ? OFFSET ?",
            [$libraryId, min(max(1, $limit), self::ABSOLUTE_ROW_CEILING), $this->normalizeOffset($offset)]
        );

        return $this->hydrateRows($results);
    }

    /**
     * Counts ALL descendants of a media item — its direct children plus every
     * deeper level (so a series counts its seasons AND every episode).
     *
     * Used by {@see DuplicateFinder} to designate the "primary" of a duplicate
     * group as the richest container (the 100-episode show beats the 1-episode
     * shell). A single recursive walk over `parent_id` returns the full subtree
     * size in ONE query per item (no per-level N+1); the tree is shallow
     * (series → season → episode), so the recursion is bounded.
     *
     * @param string $itemId The media item whose descendants to count.
     * @return int Total number of descendant rows (0 for a leaf/movie).
     */
    public function countDescendants(string $itemId): int
    {
        // The statement MUST start with `SELECT`: the workerman/mysql driver
        // (`PhlixMySQLConnection`/base `Connection::query()`) decides whether to
        // FETCH a result set by inspecting the leading keyword. A statement that
        // begins with `WITH` is NOT recognised as row-returning, so `query()`
        // silently returns NULL instead of the count rows → `extractCount()`
        // yields 0 for every item (live-DB outage; CI missed it because the 1.3
        // tests drove an in-memory double, never the real SQL). Wrapping the
        // recursive CTE in an outer `SELECT COUNT(*) FROM (... ) AS t` keeps the
        // arbitrary-depth recursion while making the driver fetch the rows.
        $result = $this->db->query(
            "SELECT COUNT(*) AS count FROM (
                 WITH RECURSIVE descendants AS (
                     SELECT id FROM media_items WHERE parent_id = ?
                     UNION ALL
                     SELECT mi.id
                     FROM media_items mi
                     JOIN descendants d ON mi.parent_id = d.id
                 )
                 SELECT id FROM descendants
             ) AS t",
            [$itemId]
        );

        return $this->extractCount($result);
    }

    /**
     * Finds all child items of a parent media item.
     *
     * @param string $parentId The parent media item's unique identifier
     * @return array<int, array<string, mixed>> Array of hydrated child media items ordered by name
     */
    public function findByParent(string $parentId): array
    {
        // Children are a season/episode drill-down, not an alphabetical browse
        // listing — they keep raw-name ordering (the UI re-sorts episodes by
        // season/episode number), so the article-stripping rule is intentionally
        // NOT applied here. It is reserved for the top-level listings + A-Z rail.
        $results = $this->db->query(
            "SELECT * FROM media_items WHERE parent_id = ? ORDER BY name",
            [$parentId]
        );

        return $this->hydrateRows($results);
    }

    /**
     * One page of a parent's children, in a TOTAL order so paging is stable.
     *
     * {@see findByParent()} is deliberately left unbounded — a dozen callers
     * (metadata matching, marker detection, series merging) want every child and
     * two test doubles override its signature. This is the paging twin used by
     * the DLNA `BrowseDirectChildren` path, which must answer a `StartingIndex`
     * from SQL rather than by truncating in PHP.
     *
     * ⚠ The `id` tiebreak is load-bearing, not cosmetic. `findByParent()` orders
     * by `name` alone; two children sharing a name (two "Episode 1" rows under
     * different seasons of a merged series, say) have NO defined relative order,
     * and MySQL is free to return them differently on two executions of the same
     * statement with different `OFFSET`s. That is exactly how an offset-paged
     * walk drops one row and repeats another. `id` is the PRIMARY KEY, so
     * `(name, id)` is unique and the order is total.
     *
     * @param string $parentId The parent media item's unique identifier.
     * @param int $limit Page size, clamped to `[1, self::ABSOLUTE_ROW_CEILING]`.
     * @param int $offset Rows to skip (negative offsets normalize to 0).
     * @return array<int, array<string, mixed>> Hydrated children, `name` then `id`.
     */
    public function findByParentPage(string $parentId, int $limit, int $offset = 0): array
    {
        $results = $this->db->query(
            "SELECT * FROM media_items WHERE parent_id = ? ORDER BY name, id LIMIT ? OFFSET ?",
            [
                $parentId,
                min(max(1, $limit), self::ABSOLUTE_ROW_CEILING),
                $this->normalizeOffset($offset),
            ]
        );

        return $this->hydrateRows($results);
    }

    /**
     * Counts a parent's direct children.
     *
     * Pairs with {@see findByParentPage()}: the DLNA `TotalMatches` a renderer is
     * promised must be the TRUE total, not the size of the page it was handed,
     * or it cannot know to ask for a second page.
     *
     * @param string $parentId The parent media item's unique identifier.
     * @return int Number of direct children.
     */
    public function countByParent(string $parentId): int
    {
        $result = $this->db->query(
            "SELECT COUNT(*) as count FROM media_items WHERE parent_id = ?",
            [$parentId]
        );

        return $this->extractCount($result);
    }

    /**
     * Finds all child items for multiple parent media items in a single query.
     *
     * @param array<int, string> $parentIds Array of parent media item UUIDs
     * @return array<string, array<int, array<string, mixed>>> Map of parent_id => children array
     */
    public function findByParents(array $parentIds): array
    {
        if ($parentIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($parentIds), '?'));
        $results = $this->db->query(
            "SELECT * FROM media_items WHERE parent_id IN ({$placeholders}) ORDER BY parent_id, name",
            $parentIds
        );

        if (!is_array($results)) {
            return [];
        }

        $children = [];
        foreach ($results as $row) {
            $normalized = $this->normalizeRow($row);
            if ($normalized !== null) {
                $hydrated = $this->hydrateItem($normalized);
                $parentIdRaw = $hydrated['parent_id'] ?? null;
                if (!is_string($parentIdRaw)) {
                    continue;
                }
                $parentId = $parentIdRaw;
                if (!isset($children[$parentId])) {
                    $children[$parentId] = [];
                }
                $children[$parentId][] = $hydrated;
            }
        }

        return $children;
    }

    /**
     * Gets media items by type within a library with pagination.
     *
     * @param string $libraryId The library's unique identifier
     * @param string $type The media type filter (e.g., 'movie', 'series', 'audio')
     * @param int $limit Maximum number of items to return
     * @param int $offset Number of items to skip for pagination
     * @param array<int|string, mixed>|null $allowedRatings Optional parental cap:
     *        when non-null, restrict to items whose `content_rating` is in this
     *        allow-list (same semantics as {@see getByAllowedRatings()}). Null
     *        (the default) applies no cap — the permissive behaviour callers
     *        without an active capped profile keep.
     * @param bool $allowUnrated When a cap is applied, whether genuinely-unrated
     *        (`content_rating IS NULL`) items are included. Ignored when
     *        `$allowedRatings` is null.
     * @return array<int, array<string, mixed>> Array of hydrated media items
     */
    public function getByType(
        string $libraryId,
        string $type,
        int $limit = 100,
        int $offset = 0,
        ?array $allowedRatings = null,
        bool $allowUnrated = true
    ): array {
        $where = 'library_id = ? AND type = ?';
        $bindings = [$libraryId, $type];

        if ($allowedRatings !== null) {
            $cap = $this->ratingCapClause($allowedRatings, $allowUnrated);
            if ($cap['sql'] !== '') {
                $where .= ' AND ' . $cap['sql'];
                $bindings = array_merge($bindings, $cap['bindings']);
            }
        }

        // SECURITY (S99): backstop the row cap in the repository, not just at the
        // endpoints. Every request-driven caller already clamps to
        // PageLimit::MAX ({@see \Phlix\Server\Http\Controllers\MediaItemController::index()},
        // {@see \Phlix\Server\WebPortal\WebPortalRouter::getLibraryItems()}), but an
        // unclamped `?limit=` reaching this `LIMIT ?` can OOM the resident
        // Workerman worker serving every other user — and the hub relay's
        // browse-scope gate never inspects the query string, so the blast radius is
        // now internet-facing. The ceiling is deliberately NOT PageLimit::MAX:
        // PhotoController::getSlideshow() and PhotoLibraryManager legitimately ask
        // for 10,000 rows, and silently truncating them to 100 would break the
        // slideshow. This only rejects the absurd.
        $bindings[] = min(max(1, $limit), self::ABSOLUTE_ROW_CEILING);
        $bindings[] = $this->normalizeOffset($offset);

        // Trailing `id` makes the OFFSET walk TOTAL — see the law in
        // {@see getAllByType()}; the ceiling above already carried the S99 half.
        $results = $this->db->query(
            "SELECT * FROM media_items WHERE {$where} ORDER BY " . self::titleOrder() .
                ", id ASC LIMIT ? OFFSET ?",
            $bindings
        );

        return $this->hydrateRows($results);
    }

    /**
     * Gets all media items of a specific type across all libraries.
     *
     * @param string $type A `media_items.type` ENUM member: movie, series,
     *        season, episode, track, music, album, artist, video, audio, book,
     *        photo or audiobook. NOT `image` — that is a scanner-side label for
     *        the extension set; the column calls the same concept `photo`.
     * @param int $limit Maximum number of items to return
     * @param int $offset Number of items to skip for pagination
     * @return array<int, array<string, mixed>> Array of hydrated media items
     *
     * @since 0.12.0
     */
    public function getAllByType(string $type, int $limit = 100, int $offset = 0): array
    {
        // ⚠ The trailing `id` is what makes OFFSET paging safe here, and it is
        // NOT redundant with titleOrder()'s `sort_title, name`. Two rows can
        // share BOTH (a remake and its original are both "Dune" with the same
        // sort key), and their relative order is then undefined — MySQL may
        // legitimately return them in one order for `LIMIT 100 OFFSET 0` and the
        // other for `LIMIT 100 OFFSET 100`, which drops one row from the paged
        // walk and repeats the other. `id` is the PRIMARY KEY, so appending it
        // makes the order TOTAL and every page boundary reproducible.
        //
        // Plan terms (review minor 58): migration 124 added
        // `idx_media_items_type_sort (type, sort_title, name)` — with `type`
        // pinned by the equality the index supplies the `sort_title, name`
        // order outright, and InnoDB's implicit PK suffix covers the trailing
        // `id`, so this rail filesorts no more. Before it, `WHERE type = ?`
        // resolved through `idx_type` and the whole partition sorted per call
        // (migration 050's composite leads with `library_id` and cannot serve
        // an unscoped browse).
        $results = $this->db->query(
            "SELECT * FROM media_items WHERE type = ? ORDER BY " . self::titleOrder() . ", id ASC LIMIT ? OFFSET ?",
            [$type, min(max(1, $limit), self::ABSOLUTE_ROW_CEILING), $this->normalizeOffset($offset)]
        );

        return $this->hydrateRows($results);
    }

    /**
     * Counts all media items of a specific type across all libraries.
     *
     * @param string $type The media type to count
     * @return int Number of items of the given type
     *
     * @since 0.12.0
     */
    public function countAllByType(string $type): int
    {
        $result = $this->db->query(
            "SELECT COUNT(*) as count FROM media_items WHERE type = ?",
            [$type]
        );

        return $this->extractCount($result);
    }

    /**
     * Gets all media items within a library with pagination.
     *
     * @param string $libraryId The library's unique identifier
     * @param int    $limit     Page size, clamped to `[1, self::ABSOLUTE_ROW_CEILING]`.
     * @param int    $offset    Rows to skip (negative offsets normalize to 0).
     * @return array<int, array<string, mixed>> Array of hydrated media items
     */
    public function getByLibrary(string $libraryId, int $limit = 100, int $offset = 0): array
    {
        // Paging laws restored here (M-SERVER-08), copying {@see getAllByType()}:
        // the trailing `id` makes the OFFSET walk TOTAL (titleOrder()'s
        // `sort_title, name` still ties on identical titles — the remake/original
        // "Dune" case its docblock narrates — and page boundaries otherwise drop
        // and repeat rows), and the S99 ceiling backstops an unclamped caller
        // `LIMIT` against OOMing the resident Workerman worker. This is THE most
        // paged query in the estate (browsers, SmartPlaylistEngine's batch walk,
        // backfill), so both laws matter most here.
        $results = $this->db->query(
            "SELECT * FROM media_items WHERE library_id = ? ORDER BY " . self::titleOrder() .
                ", id ASC LIMIT ? OFFSET ?",
            [$libraryId, min(max(1, $limit), self::ABSOLUTE_ROW_CEILING), $this->normalizeOffset($offset)]
        );

        return $this->hydrateRows($results);
    }

    /**
     * Sanitizes a user search query for MySQL FULLTEXT boolean mode.
     *
     * FULLTEXT boolean mode treats `+ - > < ( ) ~ * " @` as special operators.
     * Queries like "C++" cause syntax errors because "++" is interpreted as
     * increment operator. Similarly, email addresses or random strings with
     * many operators cause errors.
     *
     * This method strips problematic operators that are unlikely to be
     * intentional search modifiers when they appear in user queries, while
     * preserving legitimate +word (must contain) syntax.
     *
     * @param string $query Raw user search input
     * @return string Sanitized query safe for FULLTEXT AGAINST(? IN BOOLEAN MODE)
     */
    private function sanitizeFulltextQuery(string $query): string
    {
        if ($query === '') {
            return '';
        }

        // Use a separate variable to avoid PHPStan type inference issues
        // with preg_replace return type tracking through reassignment
        $sanitized = $query;

        // Strip consecutive + signs that are unlikely to be intentional "must contain"
        // operators (e.g., "C++" → "C+", "C+++" → "C++")
        // But keep single + at start of words (word+ means "must contain word")
        $result = preg_replace('/\+\++/', '+', $sanitized);
        $sanitized = is_string($result) ? $result : $sanitized;

        // Remove leading + signs that aren't followed by a word character
        // (these are almost certainly accidental, like "++foobar" or just "++")
        $result = preg_replace('/^\+\s*/', '', $sanitized);
        $sanitized = is_string($result) ? $result : $sanitized;

        // Remove standalone + or - operators that aren't preceded by a word
        // (e.g., "+ +" → "+" keeps one, " - " at start → removed)
        $result = preg_replace('/(?<!\w)[+\-]+(?!\w)/', ' ', $sanitized);
        $sanitized = is_string($result) ? $result : $sanitized;

        // Remove other problematic operators: < > ( ) ~ * " @
        // These are rarely used intentionally in simple search queries
        $sanitized = str_replace(['<', '>', '(', ')', '~', '*', '"', '@'], ' ', $sanitized);

        // Collapse multiple spaces
        $result = preg_replace('/\s+/', ' ', $sanitized);
        $sanitized = is_string($result) ? $result : $sanitized;

        return trim($sanitized);
    }

    /**
     * Performs full-text search on media item names.
     *
     * Raw user input is passed to a FULLTEXT … AGAINST(… IN BOOLEAN MODE)
     * match after sanitization to handle problematic characters like `C++`
     * which would otherwise cause a syntax error. Boolean mode treats
     * `+ - > < ( ) ~ * " @` as operators, so an unbalanced or operator-only
     * query (e.g. an email address) makes MySQL raise a "syntax error in
     * fulltext search expression". The query is sanitized to remove/replace
     * these operators before the query, falling back to LIKE only when
     * the sanitized query is empty.
     *
     * ⚠ **Artists and albums are matched on `music_*`, not on `media_items.name`
     * (S97).** See {@see searchMusicContainers()} for why the mirror column is not
     * the right thing to match, and for the measurement that corrects the claim
     * that music names were not searchable at all.
     *
     * @param string $query The search query for full-text matching
     * @param int $limit Maximum number of results to return
     * @return array<int, array<string, mixed>> Array of hydrated media items matching the query
     */
    public function search(string $query, int $limit = 50): array
    {
        // Sanitize the query to handle C++, email addresses, etc.
        $sanitizedQuery = $this->sanitizeFulltextQuery($query);

        // If sanitization removed everything, fall back to LIKE immediately.
        // finding phlix-server-library-023: while the fulltext breaker is open
        // (repeated MATCH failures on this worker — a missing/broken index or a
        // overloaded FT engine), every search rides the LIKE path instead of
        // throwing at MATCH and paying the try/catch on each request; the
        // breaker closes itself after the cooldown and the next call probes.
        if ($sanitizedQuery === '' || !$this->fulltextBreakerAllows()) {
            return $this->searchFuzzy($query, $limit);
        }

        try {
            $results = $this->db->query(
                "SELECT * FROM media_items
                  WHERE type NOT IN ('artist', 'album')
                    AND MATCH(name) AGAINST(? IN BOOLEAN MODE)
                  LIMIT ?",
                // S99 row ceiling (M-SERVER-08): `LIMIT ?` here is fed straight
                // from caller-supplied `?limit=` surfaces; an unclamped value
                // hydrates unbounded rows in the resident worker. Top-N without
                // OFFSET, so the id-tiebreak law is not engaged — only the ceiling.
                [$sanitizedQuery, min(max(1, $limit), self::ABSOLUTE_ROW_CEILING)]
            );

            $this->noteFulltextSuccess();

            return $this->mergeSearchResults(
                $this->hydrateRows($results),
                $this->searchMusicContainers($query, $limit),
                $limit
            );
        } catch (\Throwable $e) {
            $this->noteFulltextFailure($e);

            return $this->searchFuzzy($query, $limit);
        }
    }

    /**
     * Performs fuzzy/partial string matching on media item names.
     *
     * ⚠ Artists and albums are matched on `music_*` — see {@see search()} and
     * {@see searchMusicContainers()}.
     *
     * @param string $query The partial string to search for
     * @param int $limit Maximum number of results to return
     * @return array<int, array<string, mixed>> Array of hydrated media items matching the query
     */
    public function searchFuzzy(string $query, int $limit = 50): array
    {
        $escapedQuery = '%' . addcslashes($query, '%_') . '%';
        $results = $this->db->query(
            "SELECT * FROM media_items
              WHERE type NOT IN ('artist', 'album') AND name LIKE ?
              LIMIT ?",
            // S99 row ceiling, as in {@see search()} (M-SERVER-08).
            [$escapedQuery, min(max(1, $limit), self::ABSOLUTE_ROW_CEILING)]
        );

        return $this->mergeSearchResults(
            $this->hydrateRows($results),
            $this->searchMusicContainers($query, $limit),
            $limit
        );
    }

    /**
     * Finds `artist` / `album` media items by matching the AUTHORITATIVE music
     * names — `music_artists.name` and `music_albums.title` — instead of the
     * `media_items.name` mirror (S97).
     *
     * ⚠ **CORRECTION TO A CLAIM THIS CHANGE WAS BRIEFED ON, measured read-only on
     * production 2026-07-27.** The brief said artist and album names were not
     * searchable at all and only track filenames were. That is false in both
     * halves: {@see \Phlix\Media\Music\MusicLibraryScanner::createMediaItem()}
     * stamps the artist name / album title straight into `media_items.name`, and a
     * track's name is its tag title (the filename is only a fallback). Measured
     * against the live library, `… WHERE MATCH(name) AGAINST('Eminem')` returned
     * **135 `artist` + 74 `album` + 37 `track`** rows and the `LIKE` form returned
     * the same three counts. Music WAS findable.
     *
     * What was actually wrong is subtler, and is what this method fixes:
     *
     *  1. **The match ran against a mirror.** `media_items.name` is a copy written
     *     once at mint time; `music_artists.name` (UNIQUE, indexed) and
     *     `music_albums.title` (indexed) are the columns the music read path, every
     *     `/api/v1/music/*` endpoint and every client actually use. Two columns
     *     holding "the same" value is exactly the second source of truth S97 exists
     *     to remove — and the mirror is the one nothing keeps in step.
     *  2. **Orphaned mirror rows were served as results.** An `artist`/`album`
     *     `media_items` row that no `music_*` row points at is unreachable by every
     *     music surface, yet it matched by name and came back as a search hit that
     *     leads nowhere. Those rows are the adoption residue
     *     {@see \Phlix\Media\Music\MusicLibraryScanner::findAdoptableAlbumMediaItemId()}
     *     reclaims; an inner join drops them from search until it does.
     *
     * The join is on `media_item_id`, which is `UNIQUE` on both music tables
     * (migration 065), so a `media_items` row can be produced at most once and no
     * de-duplication is needed inside this query.
     *
     * Failure is swallowed to `[]` on purpose: search must degrade to "no music
     * hits" on a database without the `music_*` tables, never to a 500.
     *
     * @param string $query Raw user query (LIKE-escaped here).
     * @param int $limit Maximum number of music container rows to return.
     * @return array<int, array<string, mixed>> Hydrated `artist`/`album` rows.
     */
    private function searchMusicContainers(string $query, int $limit): array
    {
        $escapedQuery = '%' . addcslashes($query, '%_') . '%';

        try {
            $results = $this->db->query(
                "SELECT mi.* FROM media_items mi
                   JOIN music_artists ar ON ar.media_item_id = mi.id
                  WHERE ar.name LIKE ?
                  LIMIT ?",
                // S99 row ceiling on every caller-LIMIT `LIMIT ?` (M-SERVER-08).
                [$escapedQuery, min(max(1, $limit), self::ABSOLUTE_ROW_CEILING)]
            );
            $artists = $this->hydrateRows($results);

            $results = $this->db->query(
                "SELECT mi.* FROM media_items mi
                   JOIN music_albums al ON al.media_item_id = mi.id
                  WHERE al.title LIKE ?
                  LIMIT ?",
                [$escapedQuery, min(max(1, $limit), self::ABSOLUTE_ROW_CEILING)]
            );

            return $this->mergeSearchResults($artists, $this->hydrateRows($results), $limit);
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Counts the FULL library match set for a search query (SH-023).
     *
     * `media/search` used to answer `total` with the page length, which made
     * the endpoint lie about every popular query (a library of 400 'dune'
     * hits reported 50) and left the SPA's "showing X of Y" cap notice dead
     * code by construction. This is the count leg that replaces the lie.
     *
     * It mirrors {@see search()} statement-for-statement ON PURPOSE — the
     * same three indexed legs, the same mode decision, the same failure
     * ladder — so the union it counts is exactly the union the page merges:
     *
     *  1. the primary leg (FULLTEXT over non-music rows, or the LIKE variant
     *     wherever search()/searchFuzzy() use it);
     *  2. the artist-container leg, minus every row the primary predicate
     *     already matches — `mergeSearchResults()` dedupes by id, and a
     *     `NOT(<primary predicate>)` subtracts the same set;
     *  3. the album-container leg, minus primary AND minus artist hits (the
     *     inner `mergeSearchResults(artists, albums)` dedup).
     *
     * Failure behavior is leg-for-leg parity too: fulltext throwing downgrades
     * ALL legs to their LIKE shapes (that is what the page's fallback does);
     * a container statement throwing contributes 0 (the page swallows that
     * failure to `[]`); the direct-fuzzy primary throwing PROPAGATES, because
     * searchFuzzy() does not wrap it either. No count statement carries a
     * LIMIT — the number is deliberately about the set beyond the page, and
     * COUNT(*) over an indexed predicate never hydrates rows, so the S99
     * row-ceiling that protects the page legs has no work to do here.
     *
     * @param string $query Raw user search input (sanitized/escaped exactly as on the page path).
     *
     * @return int Total number of library items matching the query.
     */
    public function searchCount(string $query): int
    {
        $sanitized = $this->sanitizeFulltextQuery($query);

        // finding phlix-server-library-023: same breaker as search() — an open
        // breaker sends the count straight to the LIKE shape instead of paying a
        // throwing MATCH leg on every page. The sanitized string computed ONCE
        // here is what the container exclusion receives too (it used to
        // re-sanitize internally), so primary and exclusion legs always share
        // one sanitized value exactly as the page's two legs do.
        if ($sanitized !== '' && $this->fulltextBreakerAllows()) {
            try {
                $count = $this->countPrimaryFulltext($sanitized) + $this->countMusicContainers($query, $sanitized);

                $this->noteFulltextSuccess();

                return $count;
            } catch (\Throwable $e) {
                // Container legs swallow internally, so only a primary-leg
                // throw can land here — exactly the page's fallback trigger.
                $this->noteFulltextFailure($e);
            }
        }

        return $this->countPrimaryLike($query) + $this->countMusicContainers($query, null);
    }

    /**
     * Count of non-music rows matching the boolean-mode FULLTEXT predicate.
     */
    private function countPrimaryFulltext(string $sanitized): int
    {
        return $this->extractCount($this->db->query(
            "SELECT COUNT(*) AS count FROM media_items
              WHERE type NOT IN ('artist', 'album')
                AND MATCH(name) AGAINST(? IN BOOLEAN MODE)",
            [$sanitized]
        ));
    }

    /**
     * Count of non-music rows matching the LIKE predicate — the primary leg
     * searchFuzzy() runs, minus its LIMIT.
     */
    private function countPrimaryLike(string $query): int
    {
        $escapedQuery = '%' . addcslashes($query, '%_') . '%';

        return $this->extractCount($this->db->query(
            "SELECT COUNT(*) AS count FROM media_items
              WHERE type NOT IN ('artist', 'album') AND name LIKE ?",
            [$escapedQuery]
        ));
    }

    /**
     * Count of artist + album container rows the page's second half would
     * contribute, with the primary leg's id-set subtracted so the sum equals
     * the merged union size instead of double-counting mirror matches.
     *
     * `$sanitizedPrimary` selects the exclusion SHAPE and carries its VALUE:
     * non-null means the page (or the count) ran the FULLTEXT primary leg and
     * the string is the SAME sanitized query that leg bound — passed in rather
     * than re-derived here (finding phlix-server-library-023: the recompute was
     * a second sanitize of the same input for no gain and a drift hazard
     * waiting to happen). Null means the primary leg is the LIKE shape, so the
     * exclusion must mirror LIKE — excluding a FULLTEXT set that never ran
     * would undercount.
     */
    private function countMusicContainers(string $query, ?string $sanitizedPrimary): int
    {
        $escapedQuery = '%' . addcslashes($query, '%_') . '%';

        if ($sanitizedPrimary !== null) {
            $exclusion = "NOT (mi.type NOT IN ('artist', 'album') AND MATCH(mi.name) AGAINST(? IN BOOLEAN MODE))";
            $exclusionArgs = [$sanitizedPrimary];
        } else {
            $exclusion = "NOT (mi.type NOT IN ('artist', 'album') AND mi.name LIKE ?)";
            $exclusionArgs = [$escapedQuery];
        }

        try {
            $artists = $this->extractCount($this->db->query(
                "SELECT COUNT(*) AS count FROM media_items mi
                   JOIN music_artists ar ON ar.media_item_id = mi.id
                  WHERE ar.name LIKE ?
                    AND {$exclusion}",
                array_merge([$escapedQuery], $exclusionArgs)
            ));

            $albums = $this->extractCount($this->db->query(
                "SELECT COUNT(*) AS count FROM media_items mi
                   JOIN music_albums al ON al.media_item_id = mi.id
                  WHERE al.title LIKE ?
                    AND {$exclusion}
                    AND NOT EXISTS (
                        SELECT 1 FROM music_artists ar2
                         WHERE ar2.media_item_id = mi.id AND ar2.name LIKE ?
                    )",
                array_merge([$escapedQuery], $exclusionArgs, [$escapedQuery])
            ));

            return $artists + $albums;
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Merges two result sets, dropping repeats by `id` and applying the caller's
     * limit to the combined list — while RESERVING a share of the page for the
     * second half.
     *
     * The two halves are issued as separate indexed statements rather than one
     * `OR`-ed query deliberately: an `OR` across a `MATCH … AGAINST` and a
     * `LEFT JOIN`ed `LIKE` cannot use the FULLTEXT index for the first branch, so
     * it would turn every search into a full scan of `media_items` to fix music.
     *
     * ⚠ **Why this is not a plain concatenation.** It used to be, and that
     * starved music: `$secondary` was appended after `$primary` and the combined
     * list was then cut at `$limit`, so any query whose non-music half already
     * filled the page (the default is 50, `WebPortalRouter.php`) returned ZERO
     * artists and ZERO albums no matter how well they matched. A single `MATCH`
     * over `media_items` — what this replaced — could at least surface an artist
     * row in that case, so the concatenating version was a regression for exactly
     * the searches music matters most for. The second half therefore gets a
     * guaranteed slice of up to half the page, and the first half keeps whatever
     * the second does not use, so nothing is lost when there are no music hits.
     *
     * Order is head-of-primary, then secondary, then the rest of primary: the
     * best non-music hits still lead, the music hits are reachable, and both
     * halves keep their own relative ranking.
     *
     * @param array<int, array<string, mixed>> $primary Ranked first half.
     * @param array<int, array<string, mixed>> $secondary Half that must not be
     *        starved by a full `$primary`.
     * @param int $limit Maximum size of the combined list, clamped to
     *        `[1, self::ABSOLUTE_ROW_CEILING]` (S99 backstop, M-SERVER-08
     *        minor-2) — the SQL halves are already capped at the ceiling, and
     *        slicing the merge at the raw caller limit would let an oversized
     *        request walk back more than one page's worth of hydrated rows.
     * @return array<int, array<string, mixed>>
     */
    private function mergeSearchResults(array $primary, array $secondary, int $limit): array
    {
        if ($limit <= 0) {
            return [];
        }

        $limit = min($limit, self::ABSOLUTE_ROW_CEILING);

        if ($secondary === []) {
            return array_slice($primary, 0, $limit);
        }

        $seen = [];
        $primaryRows = $this->takeUnseenRows($primary, $seen, $limit);
        $secondaryRows = $this->takeUnseenRows($secondary, $seen, $limit);

        if ($secondaryRows === []) {
            return $primaryRows;
        }

        // Half the page, at most, and never more than there are music hits to
        // put in it — a reservation is a floor for the second half, not a tax on
        // the first.
        $reserved = min(count($secondaryRows), intdiv($limit, 2));

        $head = array_slice($primaryRows, 0, max(0, $limit - $reserved));
        $merged = array_merge($head, array_slice($secondaryRows, 0, $limit - count($head)));

        if (count($merged) < $limit) {
            $merged = array_merge(
                $merged,
                array_slice($primaryRows, count($head), $limit - count($merged))
            );
        }

        return $merged;
    }

    /**
     * Copies at most `$limit` rows out of `$rows`, skipping ids already recorded
     * in `$seen` and recording the ones it keeps.
     *
     * Rows without a usable string `id` are passed through untouched: they cannot
     * participate in de-duplication either way, and silently dropping them would
     * hide malformed data instead of surfacing it.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, true> $seen Mutated in place.
     * @param int $limit
     * @return array<int, array<string, mixed>>
     */
    private function takeUnseenRows(array $rows, array &$seen, int $limit): array
    {
        $taken = [];

        foreach ($rows as $row) {
            if (count($taken) >= $limit) {
                break;
            }

            $id = $row['id'] ?? null;
            if (is_string($id) && $id !== '') {
                if (isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
            }

            $taken[] = $row;
        }

        return $taken;
    }

    /**
     * Creates a new media item in the database.
     *
     * The `media_items` INSERT and the `media_item_genres` population run as
     * ONE transaction (the house `beginTrans`/`commitTrans`/`rollBackTrans`
     * template of {@see replaceStreams()}): a failure on the second leg rolls
     * the first back, so a half-created item — a row whose genre set silently
     * never landed — cannot exist. Side effects that must observe the write
     * (the stats record and the genre-facet cache invalidation) run only
     * AFTER the commit; the stats call deliberately stays outside the
     * transaction because it swallows every failure of its own, and
     * `Workerman\MySQL\Connection::execute()` rolls the active transaction
     * back before it even raises — inside the txn a stats write error would
     * silently undo the item row while create() still reported success.
     *
     * Not re-entrant: like {@see replaceStreams()}, a call made while a
     * transaction is already open on this connection throws
     * `PDOException: There is already an active transaction` BEFORE the
     * INSERT. No caller nests today ({@see batchCreate()} loops this method
     * with no outer transaction; the scanner and registrar flows are all
     * autocommit), but keep new call sites transaction-free.
     *
     * Also invalidates the affected library's cached genre facet set (and the
     * all-libraries scope) via {@see invalidateGenreFacets()}, since the new
     * item's `metadata_json.$.genres` may introduce a genre not previously
     * seen. {@see batchCreate()} inherits this since it calls this method.
     *
     * @param array<string, mixed> $data Media item data including library_id, name, type, path, and optionally
     * metadata_json
     * @return string The unique identifier of the created media item
     * @throws \InvalidArgumentException If required fields are missing
     * @throws Throwable From any leg of the write; the transaction is rolled
     *         back first, so no partial row survives.
     */
    public function create(array $data): string
    {
        $idCandidate = $data['id'] ?? null;
        $id = is_string($idCandidate) ? $idCandidate : $this->generateUuid();
        $metadataJson = isset($data['metadata_json'])
            ? (is_array($data['metadata_json']) ? json_encode($data['metadata_json']) : $data['metadata_json'])
            : '{}';

        // The indexed `canonical_key` column (migration 043) is the source of
        // truth for findTopLevelByCanonical(). Mirror the value the Step 1.2
        // scanner already stamps into `metadata_json.canonical_key` so the
        // column stays in lockstep with the blob without changing any scanner
        // call site. NULL when absent/blank (an unkeyable row).
        $canonicalKey = self::extractCanonicalKey($data['metadata_json'] ?? null);

        // Materialize the article-stripped sort key (migration 050) so listings
        // can ORDER BY the indexed `sort_title` column instead of the per-row
        // SortTitle::sqlExpression() CASE that forced a filesort. Derived from the
        // SAME scrubbed name the row stores via SortTitle::from(), whose output is
        // branch-for-branch identical to that SQL expression, so the materialized
        // order matches the historical one exactly. NULL for a non-string name.
        $scrubbedName = self::toValidUtf8($data['name'] ?? null);
        $sortTitle = is_string($scrubbedName) ? SortTitle::from($scrubbedName) : null;

        // Materialize the content rating (migration 050) so rating filters/sorts
        // hit the indexed `content_rating` column instead of a JSON extraction.
        $contentRating = self::extractContentRating($data['metadata_json'] ?? null);

        $this->db->beginTrans();
        try {
            // S-once-36 (finding phlix-server-once-034): join an existing
            // version group when this row duplicates a same-(library, type,
            // canonical_key) title. Runs INSIDE the transaction so a twin that
            // was mid-create-rollback is never adopted. The adoption protocol is
            // locked (S-server-once-36e): the twin probe is a SELECT ... FOR
            // UPDATE locking read and the mint stamp is a compare-and-set, so
            // concurrent creators of one ungrouped twin serialize on the twin's
            // row lock instead of double-minting. The 1062 rollback cover still
            // exists only for a same-id PK collision — the canonical-key index
            // is deliberately non-unique (migration 043) — the protocol detail
            // lives at {@see self::resolveVersionGroupForInsert()}. The locked
            // probe is not lock-free: concurrent creates of one brand-new key
            // can surface a transient, retryable 1213 deadlock (and a probe
            // queued behind a long writer on an existing twin a 1205
            // lock-wait) — the loser rolls back with no partial row; see the
            // LOCK-WAIT CONTRACT in {@see self::resolveVersionGroupForInsert()}.
            $versionGroup = $this->resolveVersionGroupForInsert(
                $canonicalKey,
                is_string($data['library_id'] ?? null) ? $data['library_id'] : null,
                is_string($data['type'] ?? null) ? $data['type'] : null,
                $id
            );

            $this->db->query(
                "INSERT INTO media_items
                 (id, library_id, parent_id, name, type, path,
                  canonical_key, version_group, sort_title, content_rating, metadata_json)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [
                    $id,
                    $data['library_id'],
                    $data['parent_id'] ?? null,
                    $scrubbedName,
                    $data['type'],
                    self::toValidUtf8($data['path'] ?? null),
                    $canonicalKey,
                    $versionGroup,
                    $sortTitle,
                    $contentRating,
                    $metadataJson,
                ]
            );

            // Populate the `media_item_genres` join table (migration 051) with the
            // metadata_json.$.genres this row was just created with. Uses
            // insertGenreRows() (no preceding DELETE) rather than syncGenreRows() —
            // a freshly-created item can never have pre-existing join-table rows,
            // so the DELETE syncGenreRows() always issues would be a guaranteed
            // no-op here (see insertGenreRows()'s docblock).
            $this->insertGenreRows($id, self::extractGenres($data['metadata_json'] ?? null));

            // Populate the derived media_item_people cast index (migration
            // 141) with the metadata_json.$.cast this row was just created
            // with — same insert-not-sync rationale as the genre line above
            // (S-server-once-34).
            $this->insertCastRows($id, self::extractCastPeople($data['metadata_json'] ?? null));

            $this->db->commitTrans();
        } catch (Throwable $e) {
            // rollBackTrans() is idempotent even though the vendor's execute()
            // already rolls the txn back before re-raising (see replaceStreams()).
            $this->db->rollBackTrans();
            throw $e;
        }

        // Post-commit observability only — see the docblock: never move these
        // legs inside the transaction.
        $libraryId = isset($data['library_id']) && is_string($data['library_id'])
            ? $data['library_id']
            : null;
        $this->recordChange('item_added', $id, $libraryId);

        // A new item may introduce a genre not previously present — drop the
        // affected library's facet cache (and the all-libraries scope). A null
        // library flushes all scopes to stay correct.
        $this->invalidateGenreFacets($libraryId);

        return $id;
    }

    /**
     * S-once-36 (finding phlix-server-once-034): resolve the version group a
     * newly-created row belongs to.
     *
     * The grouping rule is a duplicate-title match: same `library_id`, same
     * `type`, same materialized `canonical_key`, different `id`. Outcomes:
     *
     *  - no canonical key (unkeyable row) or no twin  →  NULL. The first copy
     *    of a title stays ungrouped — byte-identical to pre-140 behaviour —
     *    until a sibling arrives.
     *  - twin already grouped  →  the twin's group (the whole group extends to
     *    this row automatically, since membership IS the shared value).
     *  - twin exists but ungrouped  →  mint a fresh group UUID and stamp it
     *    onto the twin with a compare-and-set (a write that only lands while
     *    the twin is still group-less), then return it so the caller's INSERT
     *    carries the same value. By design a group numbers at least two
     *    members; a lone row is never grouped.
     *
     * LOCKED ADOPTION (S-server-once-36e) — closes the RACE BOUNDARY raised
     * by the S-server-once-36 r1 review: the twin probe and the twin stamp are now a
     * locking protocol, not a consistent-read/blind-UPDATE pair. The probe
     * is a SELECT ... FOR UPDATE locking read and the mint stamp is a
     * compare-and-set re-checking `version_group IS NULL`. Two concurrent
     * creates of one ungrouped twin serialize on the twin's row lock: the
     * winner stamps and commits; the loser's locking probe then returns the
     * committed group as an ordinary adoption, so no second mint becomes
     * visible and no single-member group is stranded. The compare-and-set
     * predicate additionally guarantees this file never overwrites a group
     * value committed outside the protocol, and the locked re-read after a
     * zero-row stamp adopts whatever the database actually committed — or,
     * if the twin vanished mid-create, inserts the new row ungrouped and
     * lets the next duplicate mint the pair. The (library_id, type,
     * canonical_key) lookup index stays deliberately NON-unique (migration
     * 043): the serialization lives in this locking read, not in a
     * constraint.
     *
     * LOCK-WAIT CONTRACT (S-server-once-36e r1 review): the locking read is
     * not lock-free, and interleavings that were benign before 36e now
     * surface as transient lock errors. Two concurrent creates of the SAME
     * brand-new canonical_key find no committed twin, each take a compatible
     * gap lock on the empty probe range, then block on each other's
     * insert-intention lock: InnoDB breaks the cycle by rolling one
     * transaction back with error 1213 (deadlock), which create() rethrows
     * after its clean rollback. Symmetrically, a probe that must wait behind
     * a long writer on an EXISTING twin can stall up to
     * innodb_lock_wait_timeout and surface error 1205. Neither error
     * corrupts state — the loser leaves no partial row and the group
     * invariant survives — but callers that run create() (directly, or via
     * upsertByPath()/batchCreate(), which both delegate here per row)
     * concurrently must treat 1205/1213 as retryable. No bounded retry is
     * added inside create() by choice: retry policy belongs to whoever
     * schedules concurrent creates (r1 review option (a) — prose over code,
     * minimal blast radius).
     *
     * The probe seeds on ORDER BY id, so when more than one legacy ungrouped
     * twin exists the same one is picked on every run — deterministic seed
     * choice, not a wire change.
     *
     * `upsertByPath()` and `batchCreate()` both delegate here through
     * {@see self::create()} and therefore inherit the hook per row:
     * batchCreate() is a per-item create() loop, not a bulk insert, so
     * batched duplicate twins join a single group exactly like
     * sequentially created ones — and batchCreate() callers are bound by the
     * LOCK-WAIT CONTRACT above just like upsertByPath() callers. (The earlier
     * revision of this note claimed batchCreate() was 'left unhooked'; that
     * prose never matched the code — corrected by S-server-once-36bb.)
     *
     * @param string|null $canonicalKey The materialized canonical key of the new row.
     * @param string|null $libraryId    The new row's library id.
     * @param string|null $type         The new row's media type.
     * @param string      $newId        The id about to be inserted (excluded from the twin probe).
     *
     * @return string|null The group UUID to insert, or null when ungrouped.
     */
    private function resolveVersionGroupForInsert(
        ?string $canonicalKey,
        ?string $libraryId,
        ?string $type,
        string $newId
    ): ?string {
        if ($canonicalKey === null || $libraryId === null || $type === null) {
            return null;
        }

        $twinRows = $this->db->query(
            "SELECT id, version_group FROM media_items
             WHERE library_id = ? AND type = ? AND canonical_key = ? AND id <> ?
             ORDER BY id
             LIMIT 1
             FOR UPDATE",
            [$libraryId, $type, $canonicalKey, $newId]
        );
        if (!is_array($twinRows) || $twinRows === []) {
            return null;
        }

        $twin = reset($twinRows);
        if (!is_array($twin)) {
            return null;
        }

        $twinGroup = $twin['version_group'] ?? null;
        if (is_string($twinGroup) && $twinGroup !== '') {
            return $twinGroup;
        }

        $twinId = is_string($twin['id'] ?? null) ? $twin['id'] : null;
        if ($twinId === null) {
            return null;
        }

        $group = $this->generateUuid();
        $stamped = $this->db->query(
            "UPDATE media_items SET version_group = ? WHERE id = ? AND version_group IS NULL",
            [$group, $twinId]
        );
        if (is_int($stamped) && $stamped === 1) {
            return $group;
        }

        // Compare-and-set miss: the twin's group changed under us (a writer
        // outside this protocol committed one, or the twin row vanished
        // mid-create). Re-read it under the lock and adopt only what the
        // database actually holds; with nothing to adopt, stay honest and
        // insert ungrouped — a mint the twin never received must not become
        // a stranded single-member group on the new row alone.
        $currentRows = $this->db->query(
            "SELECT version_group FROM media_items WHERE id = ? FOR UPDATE",
            [$twinId]
        );
        $current = is_array($currentRows) && $currentRows !== [] ? reset($currentRows) : null;
        $committed = is_array($current) ? ($current['version_group'] ?? null) : null;

        return is_string($committed) && $committed !== '' ? $committed : null;
    }

    /**
     * List every member of a version group (S-once-36).
     *
     * Members are hydrated items in listing order (title, then id) — the same
     * ORDER BY the library listings use — so a client rendering `sources[]`
     * sees a stable sequence across requests. The result always includes the
     * row the caller resolved the group from (membership IS the shared value);
     * an unknown/removed group yields the empty list.
     *
     * @param string $versionGroupId The group UUID ({@see self::resolveVersionGroupForInsert()}).
     *
     * @return list<array<string, mixed>>
     */
    public function findByVersionGroup(string $versionGroupId): array
    {
        if ($versionGroupId === '') {
            return [];
        }

        $result = $this->db->query(
            "SELECT * FROM media_items WHERE version_group = ?
             ORDER BY " . self::titleOrder() . ", id ASC
             LIMIT " . self::ABSOLUTE_ROW_CEILING,
            [$versionGroupId]
        );

        return $this->hydrateRows(is_array($result) ? $result : []);
    }

    /**
     * Guarantee a value is valid UTF-8 before it reaches a utf8mb4 column.
     *
     * The `media_items.name`/`path` columns are utf8mb4; a value that is not
     * valid UTF-8 (a genuinely non-UTF-8 / Windows-1252 filesystem name, or a
     * multibyte sequence broken by upstream byte-wise string handling) fails
     * to insert with MySQL error 1366 ("Incorrect string value"). Valid UTF-8
     * — the overwhelming majority — is returned untouched; otherwise invalid
     * byte sequences are dropped so the write cannot fail. Non-strings pass
     * through unchanged.
     *
     * @param mixed $value
     * @return mixed
     */
    private static function toValidUtf8(mixed $value): mixed
    {
        if (!is_string($value) || $value === '' || mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }
        $scrubbed = @iconv('UTF-8', 'UTF-8//IGNORE', $value);
        return is_string($scrubbed) ? $scrubbed : $value;
    }

    /**
     * Extract the `canonical_key` value from a `metadata_json` payload for the
     * indexed `canonical_key` column (migration 043).
     *
     * Accepts the same shapes `create()`/`update()` accept for `metadata_json`:
     * an already-decoded `array<string, mixed>` (the scanner path) or a raw JSON
     * string. Returns the trimmed string key when present and non-blank, else
     * `null` so the column stays NULL for unkeyable rows (a title with nothing
     * alphanumeric and no year/external id). The blob itself is never mutated —
     * the key is only COPIED into the column.
     *
     * @param mixed $metadataJson Array, JSON string, or anything else (→ null).
     */
    private static function extractCanonicalKey(mixed $metadataJson): ?string
    {
        if (is_string($metadataJson)) {
            $decoded = json_decode($metadataJson, true);
            $metadataJson = is_array($decoded) ? $decoded : null;
        }

        if (!is_array($metadataJson)) {
            return null;
        }

        $key = $metadataJson['canonical_key'] ?? null;
        if (!is_string($key)) {
            return null;
        }

        $key = trim($key);

        return $key === '' ? null : $key;
    }

    /**
     * Extract the content rating from a `metadata_json` payload for the
     * materialized, indexed `content_rating` column (migration 050).
     *
     * Reads the resolver's `$.official_rating` (falling back to the legacy
     * `$.rating`) and passes it through
     * {@see \Phlix\Media\Library\ContentRating::normalizeOrRestrict()}: a
     * genuinely absent/empty/non-string cert stays NULL, a recognized cert is
     * normalized to its canonical value, and a PRESENT-but-unrecognized cert is
     * stored as the most-restrictive `UNRATED` (never NULL) so it cannot leak to
     * restricted profiles via the NULL-inclusive rating filter. Accepts the same
     * shapes `create()`/`update()` accept for `metadata_json` — an
     * already-decoded `array<string, mixed>` (the scanner path) or a raw JSON
     * string. The blob itself is never mutated — the rating is only COPIED into
     * the column. Also used by scripts/backfill-sort-metadata.php so the offline
     * and live paths derive the column identically.
     *
     * @param mixed $metadataJson Array, JSON string, or anything else (→ null).
     */
    public static function extractContentRating(mixed $metadataJson): ?string
    {
        if (is_string($metadataJson)) {
            $decoded = json_decode($metadataJson, true);
            $metadataJson = is_array($decoded) ? $decoded : null;
        }

        if (!is_array($metadataJson)) {
            return null;
        }

        // Prefer the resolver's canonical `official_rating` (movie release-date
        // certs + TV content_ratings), falling back to the legacy `rating` key.
        //
        // Use normalizeOrRestrict (NOT normalize) so we distinguish "no rating"
        // from an "unrecognized rating": a genuinely absent/empty cert stays
        // NULL, but a PRESENT-but-unrecognized cert (old MPAA `M`/`GP`, foreign
        // `FSK 16`, …) is stored as the most-restrictive `UNRATED` rather than
        // NULL — a NULL here would (via the NULL-inclusive rating filter) leak
        // the item to every profile, including kids.
        $rating = $metadataJson['official_rating'] ?? ($metadataJson['rating'] ?? null);

        return ContentRating::normalizeOrRestrict($rating);
    }

    /**
     * Extract the genre list from a `metadata_json` payload for the
     * `media_item_genres` join table (migration 051).
     *
     * Mirrors {@see extractContentRating()}'s shape-handling: accepts the same
     * shapes `create()`/`update()` accept for `metadata_json` — an
     * already-decoded `array<string, mixed>` (the scanner path) or a raw JSON
     * string. Reads `$.genres`; anything other than an array yields `[]`.
     * Non-empty-string elements only survive the filter (matching
     * {@see distinctGenres()}'s existing non-empty-string assumption) and the
     * result is re-indexed (`array_values`) so it is always a plain `list`.
     *
     * @param mixed $metadataJson Array, JSON string, or anything else (→ []).
     * @return list<string>
     */
    private static function extractGenres(mixed $metadataJson): array
    {
        if (is_string($metadataJson)) {
            $decoded = json_decode($metadataJson, true);
            $metadataJson = is_array($decoded) ? $decoded : null;
        }

        if (!is_array($metadataJson)) {
            return [];
        }

        $raw = $metadataJson['genres'] ?? [];
        if (!is_array($raw)) {
            return [];
        }

        return array_values(array_filter(
            $raw,
            static fn (mixed $g): bool => is_string($g) && $g !== ''
        ));
    }

    /**
     * Derives the (person_key, name) pairs of an item's cast from its
     * metadata_json blob (S-server-once-34, derived media_item_people index).
     *
     * Same shape-tolerant posture as extractGenres(): accepts the metadata as
     * an array or a JSON string, returns [] for anything else. Entries mirror
     * LibraryMetadataMatcher::peopleList()'s narrowing (arrays only, non-empty
     * string name required after trimming; first occurrence wins) plus the
     * artwork-key law of personArtworkKey(): a TMDB person id of at most 12
     * digits becomes the key verbatim (the only form GET
     * /api/v1/people/{personId}/photo serves today); otherwise the sha1 of the
     * raw profile_path (matching the flat artwork cache key), and failing that
     * a salted sha1 of the name so pathless entries still aggregate. Digit
     * keys (<= 12 chars) and hex keys (40 chars) are disjoint by length.
     *
     * The crew block stays per-item JSON (documented scope of the finding).
     *
     * @return list<array{key: string, name: string}>
     */
    private static function extractCastPeople(mixed $metadataJson): array
    {
        if (is_string($metadataJson)) {
            $decoded = json_decode($metadataJson, true);
            $metadataJson = is_array($decoded) ? $decoded : null;
        }

        if (!is_array($metadataJson)) {
            return [];
        }

        $raw = $metadataJson['cast'] ?? [];
        if (!is_array($raw)) {
            return [];
        }

        $people = [];
        $seen = [];
        foreach ($raw as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $name = isset($entry['name']) && is_string($entry['name']) ? trim($entry['name']) : '';
            if ($name === '') {
                continue;
            }

            $personId = null;
            if (isset($entry['id'])) {
                if (is_string($entry['id']) && $entry['id'] !== '') {
                    $personId = $entry['id'];
                } elseif (is_int($entry['id']) || is_float($entry['id'])) {
                    $personId = (string) $entry['id'];
                }
            }

            if ($personId !== null && preg_match('/^[0-9]{1,12}$/', $personId) === 1) {
                $key = $personId;
            } else {
                $profilePath = isset($entry['profile_path']) && is_string($entry['profile_path'])
                    && $entry['profile_path'] !== ''
                    ? $entry['profile_path']
                    : null;
                $key = $profilePath !== null ? sha1($profilePath) : sha1('name:' . $name);
            }

            // First occurrence wins, exactly like peopleList(); the join
            // table's PK would silently collapse later spellings anyway.
            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $people[] = ['key' => $key, 'name' => $name];
        }

        return $people;
    }

    /**
     * Keep the `media_item_genres` join table (migration 051) in lockstep with
     * an item's `metadata_json.$.genres` array whenever the blob is (re)written
     * on an EXISTING item.
     *
     * `metadata_json.$.genres` remains the canonical source of truth (API
     * responses, {@see \Phlix\Media\Library\MediaItemShaper} etc. all read it
     * directly, unchanged by this method) — this table is purely a DERIVED
     * secondary index used by {@see buildFilters()}, {@see getByAllowedGenres()},
     * and {@see distinctGenres()} to avoid the multi-valued functional index
     * migration 051 replaces (see that migration's comment header for the full
     * InnoDB-purge-thread rationale).
     *
     * Always deletes the item's existing rows first, then delegates to
     * {@see insertGenreRows()} to re-insert the current genre set. Used by
     * {@see update()} only — an existing item may already hold rows from a
     * PRIOR write that the new genre set must replace. {@see create()} calls
     * {@see insertGenreRows()} directly instead: a freshly-created item (either
     * a newly generated UUID, or a caller-supplied one that by definition must
     * not already exist as a live row, since the INSERT would otherwise fail on
     * the primary key) can never have pre-existing `media_item_genres` rows —
     * cascade delete already guarantees no orphans survive a prior life of that
     * id — so the DELETE this method always issues would be a guaranteed no-op
     * there, one extra query per created item for no effect (Reviewer
     * finding, S7b fix round).
     *
     * Wrapped in a transaction (finding phlix-server-library-049): the DELETE
     * and the re-INSERT commit as one unit, so a crash between them can never
     * strand the item with an empty join-table slice while its metadata blob
     * still lists genres. The in-file precedents are this class's own create()
     * and replaceStreams() — the older note here claiming `src/Media/` had no
     * transaction precedent went stale the day those landed. Unlike
     * replaceStreams()' strict MUST-NOT-nest contract, this scope JOINS an
     * already-open caller transaction instead of demanding its own (SeriesMerger
     * runs update() inside its merge transaction). Transactions do not nest on
     * either connection class, so joining is decided BEFORE the BEGIN: with a
     * scope already open on the handle, a nested beginTrans() would THROW the
     * vendor PDOException "There is already an active transaction" (that
     * fail-fast is estate-pinned in PhlixMySQLConnectionTest) — but provoking
     * it is not merely dramatic: on the plain vendor connection the refusal is
     * raised through an unchecked reconnect probe that dereferences a null
     * `PDOException::$errorInfo` and logs a PHP warning first, which this
     * repo's PHPUnit failOnWarning posture escalates in CI. We therefore read
     * the handle's own transaction state via
     * {@see connectionHasActiveTransaction()} and join without ever asking
     * BEGIN; the commit/rollback stay with the scope owner (committing here
     * would end the caller's transaction mid-loop). A FALSE beginTrans return
     * — the pool mutex's cancelled-wait posture, where no scope of ours was
     * opened — proceeds not-owning exactly as create()/replaceStreams() do
     * after a refused BEGIN, with INSERT IGNORE still the cross-path belt.
     * Same-item concurrent syncs are serialised by the DELETE's primary-key
     * range locks inside the transaction, so the cross-INSERT interleaving the
     * INSERT IGNORE below still belts against is limited to create()-vs-
     * syncGenreRows races on one id and legacy rows — both harmless with IGNORE
     * in place.
     *
     * Cache coherence note (finding phlix-server-library-050): the genre facet
     * cache this invalidates is per-worker (in-process array, TTL is the only
     * cross-worker coherence mechanism — Redis is deliberately not in this
     * estate); other workers can serve stale facets until their TTL lapses,
     * which is an accepted read-model tradeoff, not row corruption.
     *
     * @param string        $itemId The media item whose genre rows to sync.
     * @param list<string>  $genres The item's current genre set (may be empty).
     */
    private function syncGenreRows(string $itemId, array $genres): void
    {
        // Joining is decided BEFORE the BEGIN (docblock): asking a connection
        // that already sits in a transaction to BEGIN again would throw — and
        // on the plain vendor connection that throw is routed through an
        // unchecked `$e->errorInfo[1]` probe on a NULL errorInfo, logging a
        // PHP warning CI's failOnWarning posture escalates. Read the handle's
        // state instead; a scope already open means we JOIN, writing under
        // the caller's umbrella while its owner keeps commit/rollback
        // authority (ending their transaction here would truncate the merge
        // loop mid-flight). Anything else the BEGIN can raise (a real connect
        // failure) rethrows untouched: no genre write may proceed un-txned
        // because BEGIN misbehaved. A FALSE return — the pool mutex's
        // cancelled-wait posture, where no scope of ours was opened — is
        // treated as not-owning, exactly as create()/replaceStreams() proceed
        // after a refused BEGIN, with INSERT IGNORE still the cross-path
        // belt. A TRUE begin means the scope is ours.
        $ownsTransaction = false;
        if (!$this->connectionHasActiveTransaction()) {
            try {
                $ownsTransaction = (bool) $this->db->beginTrans();
            } catch (Throwable $e) {
                // Only reachable if another coroutine opened a scope between
                // the probe and the BEGIN: join that scope instead of
                // crashing the caller. A different refusal rethrows.
                if (!self::isNestedTransactionError($e)) {
                    throw $e;
                }
            }
        }

        try {
            $this->db->query('DELETE FROM media_item_genres WHERE media_item_id = ?', [$itemId]);

            $this->insertGenreRows($itemId, $genres);

            if ($ownsTransaction) {
                $this->db->commitTrans();
            }
        } catch (Throwable $e) {
            if ($ownsTransaction) {
                $this->db->rollBackTrans();
            }

            throw $e;
        }
    }

    /**
     * Whether this connection's PDO handle already sits inside a transaction.
     *
     * The vendor Connection keeps `$pdo` protected and exposes no state
     * accessor, while its beginTrans() refusal path dereferences a null
     * `PDOException::$errorInfo` (workerman/mysql Connection.php:2000) on the
     * way to re-throwing — so JOINING must be decided by reading the handle's
     * own `PDO::inTransaction()` through this documented reflection seam
     * rather than by provoking the throw. Tests that fake a vendor Connection
     * with a mock/stub object without a `pdo` property answer "no open scope"
     * here and control ownership through the beginTrans stub itself.
     */
    private function connectionHasActiveTransaction(): bool
    {
        try {
            $property = new \ReflectionProperty($this->db, 'pdo');
            $pdo = $property->getValue($this->db);
        } catch (\ReflectionException) {
            return false;
        }

        return $pdo instanceof \PDO && $pdo->inTransaction();
    }

    /**
     * Insert an item's genre set into `media_item_genres` (migration 051) with
     * NO preceding DELETE — for {@see create()} only, where the item is
     * guaranteed to have no pre-existing rows (see {@see syncGenreRows()}'s
     * docblock). {@see update()} must use {@see syncGenreRows()} instead, since
     * an existing item's PRIOR genre rows need clearing first.
     *
     * A single batched INSERT — never one query per genre (see this repo's
     * "Batch Queries for N+1 Prevention" convention). De-duplicating up front
     * avoids a duplicate-key error against the table's `(media_item_id, genre)`
     * PRIMARY KEY should the metadata blob ever repeat a genre string. No-ops
     * (issues no query at all) when `$genres` is empty.
     *
     * @param string        $itemId The media item whose genre rows to insert.
     * @param list<string>  $genres The item's genre set (may be empty).
     */
    private function insertGenreRows(string $itemId, array $genres): void
    {
        // Trim + drop blanks and de-duplicate before building the batch. Trimming
        // matters because the PK `genre` (utf8mb4_bin, PAD SPACE) treats
        // "Animation" and "Animation " as the SAME key, which array_unique() —
        // comparing raw bytes — would not collapse, yielding a within-batch
        // duplicate-key error.
        $unique = [];
        $seen = [];
        foreach ($genres as $genre) {
            if (!is_string($genre)) {
                continue;
            }
            $genre = trim($genre);
            if ($genre === '' || isset($seen[$genre])) {
                continue;
            }
            $seen[$genre] = true;
            $unique[] = $genre;
        }
        if ($unique === []) {
            return;
        }

        $placeholders = implode(',', array_fill(0, count($unique), '(?, ?)'));
        $values = [];
        foreach ($unique as $genre) {
            $values[] = $itemId;
            $values[] = $genre;
        }

        // INSERT IGNORE (not a bare INSERT): belt against duplicate-key probes.
        // syncGenreRows() now runs DELETE+INSERT inside one transaction, so two
        // same-item syncs serialise on the DELETE's row locks and the historical
        // interleave window is closed; IGNORE still covers the create()-vs-
        // syncGenreRows cross-path on one id and legacy interleavings, where a
        // bare INSERT would 1062 and abort the whole item match. IGNORE makes the
        // re-insert a no-op instead; the join table stays idempotently re-synced.
        $this->db->query(
            "INSERT IGNORE INTO media_item_genres (media_item_id, genre) VALUES {$placeholders}",
            $values
        );
    }

    /**
     * Materialises the derived media_item_people index for one item from its
     * canonical metadata_json.$.cast blob (S-server-once-34).
     *
     * This is syncGenreRows()'s transaction discipline restated for the cast
     * leg — read that docblock for the full rationale; it applies unchanged:
     * the join-decision runs before begin, a foreign-owned transaction is
     * joined (never committed by us), and the flush owns its transaction
     * otherwise. DELETE-then-batch-insert mirrors the genre sync exactly.
     *
     * @param list<array{key:string,name:string}> $people
     */
    private function syncCastRows(string $itemId, array $people): void
    {
        // Same law as syncGenreRows(): decide transaction ownership BEFORE
        // beginning; a foreign-owned transaction is joined, never committed
        // by this flush.
        $ownsTransaction = false;

        if (!$this->connectionHasActiveTransaction()) {
            try {
                $ownsTransaction = (bool) $this->db->beginTrans();
            } catch (Throwable $e) {
                if (!self::isNestedTransactionError($e)) {
                    throw $e;
                }
            }
        }

        try {
            $this->db->query('DELETE FROM media_item_people WHERE media_item_id = ?', [$itemId]);
            $this->insertCastRows($itemId, $people);

            if ($ownsTransaction) {
                $this->db->commitTrans();
            }
        } catch (Throwable $e) {
            if ($ownsTransaction) {
                $this->db->rollBackTrans();
            }

            throw $e;
        }
    }

    /**
     * Batch-inserts derived cast rows for one media item
     * (media_item_id, person_key, name) — the write twin of the
     * 141_media_item_people_join_table.sql migration's JSON_TABLE backfill
     * (S-server-once-34).
     *
     * INSERT IGNORE mirrors the genre flush: the PK (media_item_id,
     * person_key) is the idempotency guard. person_key is utf8mb4_bin so two
     * spellings of one key never silently collapse; keys/names are trimmed and
     * re-deduped (first wins) here, so callers may hand raw derived lists.
     *
     * @param list<array{key:string,name:string}> $people
     */
    private function insertCastRows(string $itemId, array $people): void
    {
        $unique = [];
        $seen = [];
        foreach ($people as $person) {
            if (!is_array($person)) {
                continue;
            }

            $key = isset($person['key']) && is_string($person['key']) ? trim($person['key']) : '';
            $name = isset($person['name']) && is_string($person['name']) ? trim($person['name']) : '';
            if ($key === '' || $name === '') {
                continue;
            }

            // Membership map + LIST accumulation (not a key=>name map): a
            // numeric-string person_key like a TMDB id would be coerced to an
            // INT by PHP's array keys, binding int(228) where the column is
            // utf8mb4_bin VARCHAR — string-keyed dedupe keeps the binding type
            // stable while preserving first-wins order.
            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $unique[] = ['key' => $key, 'name' => $name];
        }

        if ($unique === []) {
            return;
        }

        $placeholders = implode(',', array_fill(0, count($unique), '(?,?,?)'));
        $values = [];
        foreach ($unique as $person) {
            $values[] = $itemId;
            $values[] = $person['key'];
            $values[] = $person['name'];
        }

        // INSERT IGNORE (not a bare INSERT): same belt as insertGenreRows() —
        // a re-insert on one (media_item_id, person_key) is a no-op, never a
        // 1062 that aborts the enclosing write.
        $this->db->query(
            "INSERT IGNORE INTO media_item_people (media_item_id, person_key, name) VALUES {$placeholders}",
            $values
        );
    }

    /**
     * Enumerates the distinct people in the derived cast index for the
     * GET /api/v1/people browse rail (S-server-once-34).
     *
     * The index is materialised from metadata_json.$.cast at write time (the
     * same law as media_item_genres); the canonical blob wins on any
     * disagreement. One person_key can carry several spellings across items —
     * MIN(name) keeps the page order stable, item_count is the filmography
     * size. ORDER BY (name, person_key) makes pagination a total order.
     *
     * Scoping is deliberately absent, identical to the genre facet reads: the
     * caller owns authentication (the route rides the auth group) and the
     * per-user parental filter is applied by the gate layer downstream,
     * exactly as getMedia does for item listings.
     *
     * @return array{items: list<array{id: string, name: string, item_count: int}>, total: int, limit: int, offset: int}
     */
    public function distinctPeople(int $limit = 50, int $offset = 0): array
    {
        $clampedLimit = min(max(1, $limit), self::ABSOLUTE_ROW_CEILING);
        $clampedOffset = $this->normalizeOffset($offset);

        $totalRows = $this->db->query(
            'SELECT COUNT(DISTINCT person_key) AS total FROM media_item_people'
        );
        $total = 0;
        if (is_array($totalRows)) {
            /** @var mixed $firstRow */
            $firstRow = $totalRows[0] ?? null;
            if (is_array($firstRow) && isset($firstRow['total'])) {
                /** @var mixed $totalValue */
                $totalValue = $firstRow['total'];
                $total = is_numeric($totalValue) ? (int) $totalValue : 0;
            }
        }

        $rows = $this->db->query(
            'SELECT person_key, MIN(name) AS name, COUNT(DISTINCT media_item_id) AS item_count
             FROM media_item_people
             GROUP BY person_key
             ORDER BY name ASC, person_key ASC
             LIMIT ? OFFSET ?',
            [$clampedLimit, $clampedOffset]
        );

        $items = [];
        if (is_array($rows)) {
            foreach ($rows as $row) {
                /** @var mixed $row */
                if (!is_array($row)) {
                    continue;
                }

                $personKey = $row['person_key'] ?? '';
                $name = $row['name'] ?? '';
                $itemCount = $row['item_count'] ?? 0;

                // Parse-don't-validate: narrow at the boundary instead of
                // casting (phpstan cast.string/cast.int bans on emulated-PDO
                // mixed rows, same posture as the getMediaShelfRows belt).
                $items[] = [
                    'id' => is_string($personKey) ? $personKey : '',
                    'name' => is_string($name) ? $name : '',
                    'item_count' => is_numeric($itemCount) ? (int) $itemCount : 0,
                ];
            }
        }

        return [
            'items' => $items,
            'total' => $total,
            'limit' => $clampedLimit,
            'offset' => $clampedOffset,
        ];
    }

    /**
     * Updates an existing media item's properties.
     *
     * Column allowlist (finding phlix-server-library-024): only keys listed in
     * {@see UPDATABLE_COLUMNS} are rendered into the SET clause; unknown keys are
     * dropped. `title` is aliased to `name` before the check for HTTP-layer
     * compatibility. The derived materialized columns (`canonical_key`,
     * `content_rating`, `sort_title`) are written automatically alongside the
     * blob/name rewrites they mirror, and an explicit caller-supplied value for
     * any of them wins over the derived leg.
     *
     * When `$data` includes `metadata_json` (the only field genres live under),
     * this flushes the entire cached genre facet set via
     * {@see invalidateGenreFacets(null)} — the owning library isn't part of
     * `$data`, so a full flush is the only way to stay correct without an extra
     * lookup query. Any other field update leaves the facet cache warm. Also
     * re-syncs the `media_item_genres` join table (migration 051) via
     * {@see syncGenreRows()} when `metadata_json` is present. The derived
     * media_item_people cast index (migration 141) is re-synced via
     * {@see syncCastRows()} on the same trigger (S-server-once-34).
     *
     * @param string $id The media item's unique identifier
     * @param array<string, mixed> $data Associative array of fields to update
     * @return void
     */
    public function update(string $id, array $data): void
    {
        $sets = [];
        $values = [];
        // Captured only when $data carries a `metadata_json` key; null means
        // "no metadata_json write in this call" so the join-table sync below is
        // skipped entirely (an empty array() is a legitimate "clear all genres").
        $genresToSync = null;
        // Same capture discipline for the derived cast index (S-server-once-34):
        // null = no metadata_json write; array() = legitimate "clear all cast".
        $castToSync = null;

        // Documented compatibility alias: `title` is the public metadata
        // vocabulary the HTTP layer receives; the storage column is `name`.
        // Aliased here (not at every caller) so the allowlist below never has to
        // carry a phantom `title` column — pre-finding-library-024 this key was
        // rendered straight into SQL and died as error 1054 on media_items.
        if (array_key_exists('title', $data) && !array_key_exists('name', $data)) {
            $data['name'] = $data['title'];
        }

        foreach ($data as $key => $value) {
            // finding phlix-server-library-024: render only known-writable
            // columns. An arbitrary caller key used to reach `"$key = ?"`
            // verbatim — SQL error 1054 at best, an injection-shaped surface at
            // worst. Same posture as updateMarkers(): unknown keys are skipped,
            // never silently trusted. (The derived canonical_key/content_rating/
            // sort_title legs below are themselves allowlist members.)
            if (!in_array($key, self::UPDATABLE_COLUMNS, true)) {
                continue;
            }

            if ($key === 'metadata_json') {
                $genresToSync = self::extractGenres($value);
                $castToSync = self::extractCastPeople($value);
            }


            // Keep the indexed `canonical_key` column (migration 043) in lockstep
            // with `metadata_json.canonical_key` whenever the metadata blob is
            // (re)written, so the column stays the source of truth for
            // findTopLevelByCanonical(). The caller may pass it explicitly too,
            // in which case its own `canonical_key` set wins (handled by the
            // normal loop below) — but a metadata_json update derives the column
            // unless the caller already set it.
            if (
                $key === 'metadata_json'
                && !array_key_exists('canonical_key', $data)
            ) {
                $sets[] = 'canonical_key = ?';
                $values[] = self::extractCanonicalKey($value);
            }

            // Keep the materialized `content_rating` column (migration 050) in
            // lockstep with metadata_json.$.rating whenever the blob is
            // (re)written, so rating filters/sorts never read a stale column. An
            // explicit `content_rating` in $data wins (handled by the normal loop).
            if (
                $key === 'metadata_json'
                && !array_key_exists('content_rating', $data)
            ) {
                $sets[] = 'content_rating = ?';
                $values[] = self::extractContentRating($value);
            }

            // Keep the materialized `sort_title` column (migration 050) in lockstep
            // with `name` whenever the display name changes, so listings ORDER BY
            // the indexed column. Derived from the scrubbed name via
            // SortTitle::from() to match what the row stores. An explicit
            // `sort_title` in $data wins (handled by the normal loop).
            if ($key === 'name' && !array_key_exists('sort_title', $data)) {
                $scrubbedName = self::toValidUtf8($value);
                $sets[] = 'sort_title = ?';
                $values[] = is_string($scrubbedName) ? SortTitle::from($scrubbedName) : null;
            }

            $sets[] = "$key = ?";
            if ($key === 'metadata_json' && is_array($value)) {
                $value = json_encode($value);
            } elseif ($key === 'name' || $key === 'path') {
                $value = self::toValidUtf8($value);
            }
            $values[] = $value;
        }

        if (empty($sets)) {
            return;
        }

        $values[] = $id;

        $this->db->query(
            "UPDATE media_items SET " . implode(', ', $sets) . " WHERE id = ?",
            $values
        );

        // Genres live in metadata_json.$.genres, so only a metadata_json rewrite
        // can change the facet set. The owning library isn't part of $data, so
        // flush every scope (null) to guarantee correctness.
        if (array_key_exists('metadata_json', $data)) {
            $this->invalidateGenreFacets(null);
        }

        // Re-sync the media_item_genres join table (migration 051) whenever
        // metadata_json was part of this update.
        if ($genresToSync !== null) {
            $this->syncGenreRows($id, $genresToSync);
        }

        // Re-sync the derived media_item_people cast index (migration 141) on
        // the same metadata_json trigger (S-server-once-34).
        if ($castToSync !== null) {
            $this->syncCastRows($id, $castToSync);
        }
    }

    /**
     * Deletes a media item by its identifier.
     *
     * Also invalidates the cached genre facet set via
     * {@see invalidateGenreFacets()} — scoped to the owning library when it
     * could be resolved (only when a {@see StatsCollector} is wired), else a
     * full flush (`null`), since a removed item may have held the last row
     * bearing some genre.
     *
     * @param string $id The media item's unique identifier
     * @return void
     */
    public function delete(string $id): void
    {
        // Capture the owning library before the row is gone so the change can
        // be attributed (cheap single-row lookup, only when a collector is wired).
        $libraryId = null;
        if ($this->statsCollector !== null) {
            $rows = $this->db->query("SELECT library_id FROM media_items WHERE id = ?", [$id]);
            $first = is_array($rows) && isset($rows[0]) && is_array($rows[0]) ? $rows[0] : null;
            $lib = $first['library_id'] ?? null;
            if (is_string($lib)) {
                $libraryId = $lib;
            }
        }

        $this->db->query("DELETE FROM media_items WHERE id = ?", [$id]);

        $this->recordChange('item_removed', $id, $libraryId);

        // Removing an item may drop the last row bearing some genre. Invalidate
        // the owning library when known (resolved above only if a StatsCollector
        // is wired); otherwise flush all scopes (null) to stay correct.
        $this->invalidateGenreFacets($libraryId);

        // [S-server-library-15] (finding library-018): the row is gone — drop
        // the item's derived-asset subtrees (chapters/<id>, trickplay/<id>) so
        // they cannot serve forever as orphans. Best-effort; never throws.
        $this->mediaArtifacts?->pruneItem($id);
    }

    /**
     * Deletes all media items belonging to a specific library.
     *
     * finding phlix-server-library-026: the clear is LIMIT-batched rather than
     * one unbounded DELETE. A single statement over a huge library holds row
     * locks (and FK cascade work) across the whole table slice for the duration
     * of one autocommit transaction — long enough to starve the scanner's
     * concurrent writes and inflate the undo log. Batching by primary key keeps
     * each statement's lock footprint bounded; FK cascades (media_streams etc.)
     * fire per batch exactly as they did in the monolithic form. A failure
     * mid-loop leaves the library PARTIALLY cleared — the same recoverable
     * shape as a crash mid-statement used to leave, and a re-run of the clear
     * finishes the job, so the trade is accepted and documented rather than
     * transaction-wrapped (one transaction over all batches would restore the
     * unbounded lock span the finding is about).
     *
     * Also invalidates that library's cached genre facet set and the
     * all-libraries scope (clearing a library shrinks the global genre set
     * too) via {@see invalidateGenreFacets()}.
     *
     * @param string $libraryId The library's unique identifier
     * @return void
     */
    public function deleteByLibrary(string $libraryId): void
    {
        // Each batch: read up to LIBRARY_CLEAR_BATCH_SIZE ids, delete exactly
        // those by primary key, repeat until the library reads empty. The
        // deletes shrink the candidate set every round, so no offset paging is
        // needed (and offset paging would be wrong under concurrent inserts).
        while (true) {
            $rows = $this->db->query(
                "SELECT id FROM media_items WHERE library_id = ? ORDER BY id LIMIT " . self::LIBRARY_CLEAR_BATCH_SIZE,
                [$libraryId]
            );

            $ids = [];
            if (is_array($rows)) {
                foreach ($rows as $row) {
                    if (!is_array($row)) {
                        continue;
                    }

                    $id = $row['id'] ?? null;
                    if (is_string($id) && $id !== '') {
                        $ids[] = $id;
                    }
                }
            }

            if ($ids === []) {
                break;
            }

            $placeholders = implode(', ', array_fill(0, count($ids), '?'));
            $this->db->query(
                "DELETE FROM media_items WHERE id IN ($placeholders)",
                $ids
            );

            // [S-server-library-15] (finding library-018): prune each batch's
            // derived-asset subtrees right after its rows are gone — bounded
            // per batch exactly like the deletes above, so the walk can never
            // hold on past a page size.
            if ($this->mediaArtifacts !== null) {
                foreach ($ids as $id) {
                    $this->mediaArtifacts->pruneItem($id);
                }
            }
        }

        // One aggregate change row rather than one per deleted item — bulk
        // library clears would otherwise flood stats_library_changes.
        $this->recordChange('library_cleared', null, $libraryId);

        // Clearing a library empties its genre set (and shrinks the
        // all-libraries set) — drop both scopes.
        $this->invalidateGenreFacets($libraryId);
    }

    /**
     * Counts media items of a specific type within a library.
     *
     * @param string $libraryId The library's unique identifier
     * @param string $type The media type to count
     * @return int The number of items matching the criteria
     */
    public function countByType(string $libraryId, string $type): int
    {
        $result = $this->db->query(
            "SELECT COUNT(*) as count FROM media_items WHERE library_id = ? AND type = ?",
            [$libraryId, $type]
        );

        return $this->extractCount($result);
    }

    /**
     * Counts media items per (library, type) for many libraries in ONE query.
     *
     * The batch sibling of {@see self::countByType()} (S-server-http-09,
     * finding http-023): the libraries list endpoints previously issued one
     * COUNT per library — a textbook N+1 the repo's Batch Queries convention
     * exists to prevent. A single GROUP BY library_id, type answers the whole
     * page. Libraries with no rows for a type carry no map entry; callers
     * default those to 0 exactly as the per-library loop rendered absent rows
     * before.
     *
     * @param list<string> $libraryIds Library ids to count; duplicates are
     *        collapsed. An empty list performs NO query (MySQL rejects the
     *        degenerate empty IN () and the answer is trivially the empty map).
     *
     * @return array<string, array<string, int>> library id => type => item count.
     */
    public function countByLibraryAndType(array $libraryIds): array
    {
        $ids = array_values(array_unique($libraryIds));
        if ($ids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $rows = $this->db->query(
            "SELECT library_id, type, COUNT(*) AS item_count"
                . " FROM media_items WHERE library_id IN ({$placeholders})"
                . ' GROUP BY library_id, type',
            $ids
        );

        $counts = [];
        if (is_array($rows)) {
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $row = RowMap::fromMixed($row);
                $libraryId = $row['library_id'];
                $type = $row['type'];
                if (!is_string($libraryId) || !is_string($type)) {
                    continue;
                }
                $counts[$libraryId][$type] = RowMap::intFromNumeric($row, 'item_count', 0);
            }
        }

        return $counts;
    }

    /**
     * Counts ALL media items in a library, of every type.
     *
     * The progress DENOMINATOR for library-wide passes that walk
     * {@see self::getByLibrary()} — S284's media-asset re-enqueue is the first
     * caller outside {@see LibraryManager}, which has carried its own private
     * copy of this query since the maintenance ops landed.
     *
     * ⚠ It counts every row, container rows (series/seasons/artists/albums)
     * included, so it is the denominator for "rows walked", not for "files
     * eligible for processing". A caller that reports a narrower numerator must
     * say so; {@see \Phlix\Media\MediaAsset\MediaAssetBackfillResult} splits the
     * difference into explicit buckets for exactly this reason.
     *
     * @param string $libraryId The library's unique identifier.
     *
     * @return int Number of `media_items` rows in the library.
     *
     * @since 0.36.0 (S284)
     */
    public function countByLibrary(string $libraryId): int
    {
        $result = $this->db->query(
            "SELECT COUNT(*) as count FROM media_items WHERE library_id = ?",
            [$libraryId]
        );

        return $this->extractCount($result);
    }

    /**
     * Counts the rows a paged library listing will walk, with the SAME WHERE
     * construction as the SELECT branches in
     * {@see \Phlix\Server\WebPortal\WebPortalRouter::getLibraryItems()} —
     * optional `type` equality plus the shared parental-cap fragment from
     * {@see self::ratingCapClause()} (the same clause {@see self::getByType()}
     * applies, so page and total cannot drift on the rating cap).
     *
     * This is the companion to {@see self::getByLibrary()},
     * {@see self::getByType()} and {@see self::getByAllowedRatings()}: a client
     * rendering pagination needs the row count of the FILTERED set, not of the
     * whole library, and {@see self::countByType()}/{@see self::countByLibrary()}
     * are rating-blind, so reusing them would over-count capped profiles and
     * ignore `?type=` entirely (review #73: the library drill-down could not
     * render a count or detect a past-end offset).
     *
     * @param string              $libraryId      The library's unique identifier.
     * @param string|null         $type           A `media_items.type` value to
     *        restrict the count to, or null for every type (the caller's
     *        no-`?type=` browse branch).
     * @param array<int|string, mixed>|null $allowedRatings Parental-cap allow-list,
     *        or null when the active profile carries no cap.
     * @param bool                $allowUnrated   Include NULL-rated rows (mirrors
     *        the SELECT branch exactly).
     *
     * @return int Number of `media_items` rows matching the listing's filters.
     */
    public function countInLibrary(
        string $libraryId,
        ?string $type = null,
        ?array $allowedRatings = null,
        bool $allowUnrated = true
    ): int {
        $where = 'library_id = ?';
        $bindings = [$libraryId];

        if ($type !== null) {
            $where .= ' AND type = ?';
            $bindings[] = $type;
        }

        if ($allowedRatings !== null) {
            $cap = $this->ratingCapClause($allowedRatings, $allowUnrated);
            if ($cap['sql'] !== '') {
                $where .= ' AND ' . $cap['sql'];
                $bindings = array_merge($bindings, $cap['bindings']);
            }
        }

        $result = $this->db->query(
            "SELECT COUNT(*) as count FROM media_items WHERE {$where}",
            $bindings
        );

        return $this->extractCount($result);
    }

    /**
     * Gets recently added media items from a library.
     *
     * @param string $libraryId The library's unique identifier
     * @param int $limit Maximum number of items to return
     * @return array<int, array<string, mixed>> Array of recently added hydrated media items
     */
    public function getRecentlyAdded(string $libraryId, int $limit = 20): array
    {
        $results = $this->db->query(
            "SELECT * FROM media_items WHERE library_id = ? ORDER BY created_at DESC LIMIT ?",
            // S99 row ceiling (M-SERVER-08): top-N without OFFSET, so the
            // id-tiebreak law is not engaged; the LIMIT is caller-fed.
            [$libraryId, min(max(1, $limit), self::ABSOLUTE_ROW_CEILING)]
        );

        return $this->hydrateRows($results);
    }

    /**
     * Gets all streams associated with a media item.
     *
     * @param string $itemId The media item's unique identifier
     * @return array<int, array<string, mixed>> Array of stream data arrays
     */
    public function getItemStreams(string $itemId): array
    {
        $result = $this->db->query(
            "SELECT * FROM media_streams WHERE media_item_id = ? ORDER BY stream_index",
            [$itemId]
        );

        if (!is_array($result)) {
            return [];
        }

        $rows = [];
        foreach ($result as $row) {
            if (is_array($row)) {
                // StreamTrackShaper reads the ffprobe-shaped `disposition` key
                // (a bare numeric default flag) — surface the stored is_default
                // column (migration 071) under that name so the shaper honours
                // the container's default track without a schema-coupled read.
                if (!array_key_exists('disposition', $row) && array_key_exists('is_default', $row)) {
                    $row['disposition'] = $row['is_default'];
                }
                $rows[] = $row;
            }
        }
        return $rows;
    }

    /**
     * Bulk-read the persisted stream rows for MANY items in one query,
     * grouped by media_item_id (S-once-36: the sources[] reader; the Batch
     * Queries law forbids one getItemStreams() per group member).
     *
     * Same row shape and same `disposition` surfacing as
     * {@see self::getItemStreams()}; groups are ordered by stream_index.
     * Items with no stream rows are simply absent from the result.
     *
     * @param list<string> $itemIds Media item UUIDs.
     *
     * @return array<string, list<array<string, mixed>>> Grouped stream rows.
     */
    public function streamsForItems(array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($itemIds), '?'));
        $result = $this->db->query(
            "SELECT * FROM media_streams WHERE media_item_id IN ({$placeholders})
             ORDER BY media_item_id, stream_index",
            array_values($itemIds)
        );

        $grouped = [];
        foreach (is_array($result) ? $result : [] as $row) {
            if (!is_array($row)) {
                continue;
            }

            // Mirror getItemStreams(): surface is_default under the
            // ffprobe-shaped `disposition` key the track readers expect.
            if (!array_key_exists('disposition', $row) && array_key_exists('is_default', $row)) {
                $row['disposition'] = $row['is_default'];
            }

            $itemId = is_string($row['media_item_id'] ?? null) ? $row['media_item_id'] : '';
            if ($itemId === '') {
                continue;
            }

            $grouped[$itemId][] = $row;
        }

        return $grouped;
    }

    /**
     * Returns the persisted VIDEO-stream color metadata for a media item, shaped
     * to match {@see \Phlix\Media\Transcoding\FfmpegRunner::extractColorMetadata()}.
     *
     * SV-1.1(a): migration 073 added `color_space`/`color_transfer`/
     * `color_primaries`/`max_luminance`/`avg_luminance` to `media_streams` and the
     * scanner WRITES them for video streams ({@see \Phlix\Media\Library\MediaScanner}
     * → {@see self::addStream()}). This is the READ that makes them load-bearing:
     * {@see \Phlix\Media\Transcoding\TranscodeManager::computeHlsParams()} sources
     * the HDR tone-map decision from these columns instead of the live ffprobe, so
     * a scanned item's decision contributes ZERO probes (it does NOT remove the
     * single subtitle/audio probe at job creation — that is a separate follow-up).
     *
     * The returned array is a drop-in for `extractColorMetadata()`'s output: the
     * SAME keys, and the SAME per-field defaults `extractColorMetadata()` applies
     * when a value is absent (`bt2020nc`/`bt709`/`bt2020`/`1000.0`/`200.0`), so the
     * HDR decision and the resolved tone-map filter are byte-identical to the
     * probe-derived path for the same file.
     *
     * Returns null — signalling the caller to fall back to a live probe — when the
     * item has no video stream row OR the row's color columns are all unpopulated
     * (a pre-073 / un-rescanned row, or a scan where ffprobe reported no color
     * information). The first video stream (lowest `stream_index`) is chosen, which
     * matches `extractColorMetadata()`'s first-video-stream selection.
     *
     * @param string $mediaItemId The media item's unique identifier
     *
     * @return array{
     *     color_space: string,
     *     color_transfer: string,
     *     color_primaries: string,
     *     max_luminance: float,
     *     avg_luminance: float
     * }|null Color metadata drop-in, or null when unpopulated (fall back to probe).
     */
    public function getVideoStreamColorMetadata(string $mediaItemId): ?array
    {
        $result = $this->db->query(
            "SELECT color_space, color_transfer, color_primaries, max_luminance, avg_luminance
             FROM media_streams
             WHERE media_item_id = ? AND stream_type = 'video'
             ORDER BY stream_index
             LIMIT 1",
            [$mediaItemId]
        );

        if (!is_array($result) || $result === []) {
            return null;
        }
        $row = $result[0] ?? null;
        if (!is_array($row)) {
            return null;
        }
        $row = RowMap::fromMixed($row);

        // E-09 cohort 5a: RowMap fold of the pre-fold strict-guard ternaries
        // (fallbacks transcribed); byte-identity pinned by the legacy-oracle
        // vectors in tests/Unit/Media/Library/ItemRepositoryTest.php.
        $colorSpace = RowMap::nullableNonEmptyStr($row, 'color_space');
        $colorTransfer = RowMap::nullableNonEmptyStr($row, 'color_transfer');
        $colorPrimaries = RowMap::nullableNonEmptyStr($row, 'color_primaries');

        // Pre-073 / un-rescanned / ffprobe reported no color info: NONE of the
        // color columns are populated → the HDR decision cannot be sourced here,
        // so signal a live-probe fallback rather than returning misleading
        // defaults (which would look SDR and wash out genuine HDR content).
        if ($colorSpace === null && $colorTransfer === null && $colorPrimaries === null) {
            return null;
        }

        // Mirror extractColorMetadata()'s per-field defaults so a populated row
        // with an individually-missing column yields the identical decision/filter.
        return [
            'color_space' => $colorSpace ?? 'bt2020nc',
            'color_transfer' => $colorTransfer ?? 'bt709',
            'color_primaries' => $colorPrimaries ?? 'bt2020',
            'max_luminance' => RowMap::floatFromNumeric($row, 'max_luminance', 1000.0),
            'avg_luminance' => RowMap::floatFromNumeric($row, 'avg_luminance', 200.0),
        ];
    }

    /**
     * Adds a stream to a media item.
     *
     * @param string $itemId The media item's unique identifier
     * @param array<string, mixed> $streamData Stream data including stream_index, stream_type, codec, etc.
     * @return string The unique identifier of the created stream
     */
    public function addStream(string $itemId, array $streamData): string
    {
        $idCandidate = $streamData['id'] ?? null;
        $id = is_string($idCandidate) ? $idCandidate : $this->generateUuid();
        $isDefaultRaw = $streamData['is_default'] ?? 0;
        $isDefault = is_numeric($isDefaultRaw) ? (int) $isDefaultRaw : 0;

        $this->db->query(
            "INSERT INTO media_streams
                (id, media_item_id, stream_index, stream_type, codec, language,
                 bitrate, channels, width, height, title, is_default,
                 color_space, color_transfer, color_primaries,
                 max_luminance, avg_luminance)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [
                $id,
                $itemId,
                $streamData['stream_index'],
                $streamData['stream_type'],
                $streamData['codec'] ?? null,
                $streamData['language'] ?? null,
                $streamData['bitrate'] ?? null,
                $streamData['channels'] ?? null,
                $streamData['width'] ?? null,
                $streamData['height'] ?? null,
                $streamData['title'] ?? null,
                $isDefault,
                $streamData['color_space'] ?? null,
                $streamData['color_transfer'] ?? null,
                $streamData['color_primaries'] ?? null,
                is_numeric($streamData['max_luminance'] ?? null)
                    ? (float) $streamData['max_luminance'] : null,
                is_numeric($streamData['avg_luminance'] ?? null)
                    ? (float) $streamData['avg_luminance'] : null,
            ]
        );

        return $id;
    }

    /**
     * Fetch a single media_streams row by its id, or null when unknown.
     *
     * Used by the external-subtitle serving endpoint to resolve a stored
     * downloaded subtitle back to its `storage_path` (and confirm it belongs to
     * the requested item) without loading every stream row.
     *
     * @param string $streamId The media_streams row id.
     *
     * @return array<string, mixed>|null The row, or null when not found.
     */
    public function getStreamById(string $streamId): ?array
    {
        $result = $this->db->query(
            "SELECT * FROM media_streams WHERE id = ?",
            [$streamId]
        );

        return $this->firstRow($result);
    }

    /**
     * Persist a DOWNLOADED external subtitle as a `media_streams` subtitle row.
     *
     * Unlike {@see addStream()} (embedded container streams from an ffprobe),
     * this attaches a subtitle that lives as a `.vtt` file on disk under the
     * subtitle storage root: the row carries `source` (the provider name),
     * `storage_path` (absolute path to the stored file) and `hearing_impaired`
     * (migration 088). {@see StreamTrackShaper::subtitleTracks()} recognises a
     * row with a non-empty `storage_path` as external and emits it with a signed
     * URL to the external-serving endpoint instead of the ffmpeg extraction one.
     *
     * The synthetic `stream_index` is placed AFTER any existing streams
     * (`MAX(stream_index) + 1`) so external rows never collide with the
     * container's `0:s:N` selector space.
     *
     * finding phlix-server-library-025: the SELECT-then-INSERT is a textbook
     * race — two concurrent attaches on one item used to compute the same index
     * and BOTH insert (the table had no unique key). Migration 136 adds
     * UNIQUE(media_item_id, stream_index), which converts the silent twin into a
     * duplicate-key error — and this method re-derives and re-issues the INSERT
     * on that error, up to EXTERNAL_SUBTITLE_INDEX_ATTEMPTS attempts in total.
     * Concurrent attaches converge on distinct indexes instead of 500-ing. A
     * non-duplicate failure propagates immediately; exhaustion rethrows the last
     * 1062 (the index space is only contended by genuinely concurrent writers,
     * so three bounded attempts cover the worst realistic burst and a persistent
     * loser is worth surfacing).
     *
     * @param string $itemId The media item's unique identifier.
     * @param array{
     *     language?: string|null,
     *     codec?: string|null,
     *     title?: string|null,
     *     source: string,
     *     storage_path: string,
     *     hearing_impaired?: bool
     * } $data External subtitle attributes.
     *
     * @return string The id of the created stream row.
     */
    public function addExternalSubtitleStream(string $itemId, array $data): string
    {
        $id = $this->generateUuid();

        $attempt = 0;
        while (true) {
            $maxRows = $this->db->query(
                "SELECT COALESCE(MAX(stream_index), -1) + 1 AS next_index
                 FROM media_streams WHERE media_item_id = ?",
                [$itemId]
            );
            $nextIndex = 0;
            if (is_array($maxRows) && is_array($maxRows[0] ?? null) && is_numeric($maxRows[0]['next_index'] ?? null)) {
                $nextIndex = (int) $maxRows[0]['next_index'];
            }

            try {
                $this->db->query(
                    "INSERT INTO media_streams
                        (id, media_item_id, stream_index, stream_type, codec, language,
                         title, is_default, source, storage_path, hearing_impaired)
                     VALUES (?, ?, ?, 'subtitle', ?, ?, ?, 0, ?, ?, ?)",
                    [
                        $id,
                        $itemId,
                        $nextIndex,
                        is_string($data['codec'] ?? null) ? $data['codec'] : 'webvtt',
                        $data['language'] ?? null,
                        $data['title'] ?? null,
                        $data['source'],
                        $data['storage_path'],
                        ($data['hearing_impaired'] ?? false) ? 1 : 0,
                    ]
                );

                return $id;
            } catch (Throwable $e) {
                $attempt++;
                if (!self::isDuplicateKeyError($e) || $attempt >= self::EXTERNAL_SUBTITLE_INDEX_ATTEMPTS) {
                    throw $e;
                }
            }
        }
    }

    /**
     * Deletes every media_streams row belonging to a media item.
     *
     * Lets the scanner make stream persistence idempotent: on rescan the item's
     * existing stream rows are cleared and re-inserted from a fresh probe rather
     * than duplicated. (The unique key on media_item_id + stream_index only
     * exists since migration 136, and delete-first stays correct regardless: a
     * fresh probe renumbers from 0 and can legitimately re-use indexes the old
     * container rows held, which an INSERT without DELETE would 1062 on.) No-op
     * when the item has no streams.
     *
     * @param string $itemId The media item's unique identifier
     * @return void
     */
    public function deleteStreamsByItem(string $itemId): void
    {
        $this->db->query("DELETE FROM media_streams WHERE media_item_id = ?", [$itemId]);
    }

    /**
     * ATOMICALLY replace a media item's `media_streams` rows with `$streams`.
     *
     * The delete-then-reinsert replacement is the only way to make stream
     * persistence idempotent for a re-probe — a probe renumbers from 0 and may
     * re-use indexes the previous container rows held, which migration 136's
     * unique key on `media_item_id + stream_index` would otherwise reject — but
     * issued as bare autocommit statements
     * — {@see deleteStreamsByItem()} followed by N {@see addStream()} calls — it
     * has two failure modes this method closes by wrapping the whole sequence in
     * ONE explicit transaction:
     *
     * 1. **Torn reads.** Concurrency here is real, not theoretical: `start.php`
     *    runs 14 HTTP worker processes with independent connections, and with
     *    `connections.mysql.pool_enabled` (the DEFAULT)
     *    {@see \Phlix\Common\Database\PooledMySQLConnection} leases a SEPARATE
     *    connection per coroutine, so writes are not even serialised inside one
     *    worker. Between the DELETE and the last INSERT a concurrent
     *    {@see getItemStreams()} could therefore observe an EMPTY or PARTIAL set
     *    — surfacing as `streams: []` on the media detail endpoint, or as empty
     *    audio/subtitle track menus in playback info. Inside a transaction the
     *    uncommitted rows are invisible to other connections, so a reader sees
     *    either the pre-delete set or the post-commit set (InnoDB snapshot).
     * 2. **Permanent partial state.** A write failure part-way through the
     *    INSERT loop used to leave the item with the deleted rows GONE and only
     *    some of the new ones present, with nothing to repair it (the scanner
     *    logs and moves on). The rollback restores the item's previous rows, so
     *    a failed replacement is a no-op rather than data loss.
     *
     * Uses the `beginTrans()`/`commitTrans()`/`rollBackTrans()` API declared on
     * the base {@see Connection} — NOT a raw `query('START TRANSACTION')`, which
     * would bypass {@see \Phlix\Common\Database\PhlixMySQLConnection}'s
     * whole-transaction coroutine mutex and the pool front's `txPending`
     * tracking. BOTH connection implementations Phlix wires honour it: the
     * single-socket {@see \Phlix\Common\Database\PhlixMySQLConnection} holds its
     * transaction mutex for the whole transaction so no other coroutine's query
     * interleaves, and {@see \Phlix\Common\Database\PooledMySQLConnection} leases
     * one connection per coroutine for that coroutine's lifetime, so the
     * statements stay affine to a single connection (and a leaked transaction is
     * rolled back when the lease is released).
     *
     * NO-OP (nothing queried, no transaction opened) for an empty `$itemId` or
     * an empty `$streams`: an empty probe result must never wipe an item's good
     * rows — that is exactly why both callers guarded the replacement before
     * this method existed. Use {@see deleteStreamsByItem()} to genuinely clear
     * an item.
     *
     * MUST NOT be called from inside another transaction. As
     * {@see \Phlix\Common\Database\PhlixMySQLConnection::beginTrans()}'s docblock
     * states, transactions do NOT nest: `workerman/mysql` implements
     * `beginTrans()` as a bare `PDO::beginTransaction()` and issues no SAVEPOINT
     * anywhere (that docblock claimed the opposite until 2026-07-28), so a
     * nested call throws `PDOException: There is already an active transaction`
     * (verified against MySQL 8.0 on BOTH connection classes). Neither caller
     * nests today — no code path reaching here opens a transaction — and the
     * failure mode is safe if one ever did (the throw happens BEFORE the DELETE,
     * so nothing is lost; the caller's catch degrades as usual) — but it would
     * silently stop persisting streams, so keep this call outside transactions.
     *
     * @param string                     $itemId  The media item's unique identifier.
     * @param list<array<string, mixed>> $streams Replacement rows, in insert order,
     *                                            each shaped for {@see addStream()}.
     * @return void
     *
     * @throws Throwable Re-thrown after the rollback, so the caller keeps its own
     *         error contract ({@see MediaScanner::persistStreams()} returns false,
     *         {@see StreamProbeBackfill} degrades to the stored rows).
     */
    public function replaceStreams(string $itemId, array $streams): void
    {
        if ($itemId === '' || $streams === []) {
            return;
        }

        $this->db->beginTrans();
        try {
            $this->deleteStreamsByItem($itemId);
            foreach ($streams as $stream) {
                $this->addStream($itemId, $stream);
            }
            $this->db->commitTrans();
        } catch (Throwable $e) {
            $this->db->rollBackTrans();
            throw $e;
        }
    }

    /**
     * Stamps a media item's streams_probed_at marker (migration 071), recording
     * that its FULL media_streams set was persisted from a real ffprobe.
     *
     * Guards the lazy playback-info backfill ({@see \Phlix\Media\Library\StreamProbeBackfill}):
     * an item whose rows legitimately hold one audio track and zero subtitles
     * would otherwise look "unprobed" and be re-probed on every playback-info
     * request. Called by the scanner after every successful stream replacement
     * and by the lazy backfill itself (including on probe failure, to prevent
     * retry loops).
     *
     * @param string $itemId The media item's unique identifier
     * @return void
     */
    public function markStreamsProbed(string $itemId): void
    {
        $this->db->query(
            "UPDATE media_items SET streams_probed_at = NOW() WHERE id = ?",
            [$itemId]
        );
    }

    /**
     * Gets the intro marker columns for a media item.
     *
     * @param string $itemId The media item's unique identifier
     * @return array{start_seconds: int|null, end_seconds: int|null, confidence: int|null}|null
     *
     * @since 0.12.0
     */
    public function getIntroMarker(string $itemId): ?array
    {
        $result = $this->db->query(
            "SELECT intro_start_seconds, intro_end_seconds, intro_confidence FROM media_items WHERE id = ?",
            [$itemId]
        );

        if (!is_array($result) || count($result) === 0) {
            return null;
        }

        $firstRow = $result[0];
        if (!is_array($firstRow)) {
            return null;
        }

        $introStart = $firstRow['intro_start_seconds'] ?? null;
        $introEnd = $firstRow['intro_end_seconds'] ?? null;
        $introConf = $firstRow['intro_confidence'] ?? null;

        return [
            'start_seconds' => is_int($introStart) || is_float($introStart) ? (int) $introStart : null,
            'end_seconds' => is_int($introEnd) || is_float($introEnd) ? (int) $introEnd : null,
            'confidence' => is_int($introConf) || is_float($introConf) ? (int) $introConf : null,
        ];
    }

    /**
     * Gets the outro marker columns for a media item.
     *
     * @param string $itemId The media item's unique identifier
     * @return array{start_seconds: int|null, end_seconds: int|null, confidence: int|null}|null
     *
     * @since 0.12.0
     */
    public function getOutroMarker(string $itemId): ?array
    {
        $result = $this->db->query(
            "SELECT outro_start_seconds, outro_end_seconds, outro_confidence FROM media_items WHERE id = ?",
            [$itemId]
        );

        if (!is_array($result) || count($result) === 0) {
            return null;
        }

        $firstRow = $result[0];
        if (!is_array($firstRow)) {
            return null;
        }

        $outroStart = $firstRow['outro_start_seconds'] ?? null;
        $outroEnd = $firstRow['outro_end_seconds'] ?? null;
        $outroConf = $firstRow['outro_confidence'] ?? null;

        return [
            'start_seconds' => is_int($outroStart) || is_float($outroStart) ? (int) $outroStart : null,
            'end_seconds' => is_int($outroEnd) || is_float($outroEnd) ? (int) $outroEnd : null,
            'confidence' => is_int($outroConf) || is_float($outroConf) ? (int) $outroConf : null,
        ];
    }

    /**
     * Gets the chapters JSON for a media item.
     *
     * @param string $itemId The media item's unique identifier
     * @return array<mixed, mixed>|null
     *
     * @since 0.12.0
     */
    public function getChapters(string $itemId): ?array
    {
        $result = $this->db->query(
            "SELECT chapters_json FROM media_items WHERE id = ?",
            [$itemId]
        );

        if (!is_array($result) || count($result) === 0) {
            return null;
        }

        $firstRow = $result[0];
        if (!is_array($firstRow)) {
            return null;
        }

        $chaptersJson = $firstRow['chapters_json'] ?? null;
        if ($chaptersJson === null) {
            return null;
        }

        if (is_string($chaptersJson)) {
            $chapters = json_decode($chaptersJson, true);
        } else {
            $chapters = $chaptersJson;
        }

        return is_array($chapters) ? $chapters : null;
    }

    /**
     * Updates the marker columns for a media item.
     *
     * @param string $itemId The media item's unique identifier
     * @param array<string, mixed> $markerData Marker data with optional keys:
     *   intro_start_seconds, intro_end_seconds, intro_confidence,
     *   outro_start_seconds, outro_end_seconds, outro_confidence,
     *   chapters_json
     *
     * @since 0.12.0
     */
    public function updateMarkers(string $itemId, array $markerData): void
    {
        $sets = [];
        $values = [];

        $markerColumns = [
            'intro_start_seconds',
            'intro_end_seconds',
            'intro_confidence',
            'outro_start_seconds',
            'outro_end_seconds',
            'outro_confidence',
        ];

        foreach ($markerColumns as $col) {
            if (array_key_exists($col, $markerData)) {
                $sets[] = "{$col} = ?";
                $values[] = $markerData[$col];
            }
        }

        if (isset($markerData['chapters_json'])) {
            $sets[] = "chapters_json = ?";
            $chapters = $markerData['chapters_json'];
            if (is_array($chapters)) {
                $chapters = json_encode($chapters);
            }
            $values[] = $chapters;
        }

        if (isset($markerData['trickplay_sprite_path'])) {
            $sets[] = "trickplay_sprite_path = ?";
            $values[] = $markerData['trickplay_sprite_path'];
        }
        if (isset($markerData['trickplay_timeline_path'])) {
            $sets[] = "trickplay_timeline_path = ?";
            $values[] = $markerData['trickplay_timeline_path'];
        }

        if (empty($sets)) {
            return;
        }

        $values[] = $itemId;

        $this->db->query(
            "UPDATE media_items SET " . implode(', ', $sets) . " WHERE id = ?",
            $values
        );
    }

    /**
     * Batch creates multiple media items.
     *
     * @param array<int, array<string, mixed>> $items Array of media item data arrays
     * @return array<string> Array of created media item identifiers
     */
    public function batchCreate(array $items): array
    {
        $ids = [];

        foreach ($items as $item) {
            $ids[] = $this->create($item);
        }

        return $ids;
    }

    /**
     * Content rating order mapping from least to most restrictive.
     *
     * Derived verbatim from {@see ContentRating::RANKS} — the single canonical
     * rank list — so the movie ratings and the interleaved TV ratings compare on
     * one scale and can never drift from the shaper / bucket / profile lists.
     *
     * @var array<string, int> Rating string to numeric order mapping
     */
    public const RATING_ORDER = ContentRating::RANKS;

    /**
     * Get items filtered by allowed content ratings.
     *
     * @param string $libraryId Library to filter
     * @param array<string> $allowedRatings Array of allowed rating strings (e.g., ['G', 'PG'])
     * @param int $limit Max items to return
     * @param int $offset Pagination offset
     * @param bool $allowUnrated When true (default), genuinely-unrated items
     *        (`content_rating IS NULL`) are also returned; when false they are
     *        excluded, honoring a profile's `allow_unrated = false` setting.
     * @return array<int, array<string, mixed>> Filtered media items ordered by rating restriction level
     */
    public function getByAllowedRatings(
        string $libraryId,
        array $allowedRatings,
        int $limit = 100,
        int $offset = 0,
        bool $allowUnrated = true
    ): array {
        // Build CASE expression for rating order comparison. Reads the indexed,
        // materialized `content_rating` column (migration 050) rather than a
        // per-row JSON extraction.
        $ratingCases = [];
        foreach (self::RATING_ORDER as $rating => $order) {
            $ratingCases[] = "WHEN content_rating = '{$rating}' THEN {$order}";
        }
        $ratingOrderSql = 'CASE ' . implode(' ', $ratingCases) . ' ELSE 999 END';

        // Build rating filter
        $ratingPlaceholders = implode(',', array_fill(0, count($allowedRatings), '?'));

        // Rating restriction first, then an article-insensitive alphabetical
        // tiebreak, then the PRIMARY-KEY tail that makes the OFFSET walk TOTAL
        // (identically-titled items still tie on CASE rank + sort_title + name —
        // the law in {@see getAllByType()}, M-SERVER-08).
        $orderBy = $ratingOrderSql . ', ' . self::titleOrder() . ', id ASC';

        // Filter on the indexed `content_rating` column. A NULL column means the
        // item carries NO rating (truly unrated); only include those when the
        // profile permits unrated content. Note unrecognized-but-present certs
        // are stored as 'UNRATED' (not NULL) by extractContentRating(), so NULL
        // here is unambiguously "no rating at all".
        $nullClause = $allowUnrated ? "\n                   OR content_rating IS NULL" : '';
        $results = $this->db->query(
            "SELECT * FROM media_items
             WHERE library_id = ?
               AND (
                   content_rating IN ({$ratingPlaceholders}){$nullClause}
               )
             ORDER BY {$orderBy}
             LIMIT ? OFFSET ?",
            // S99 ceiling + offset normalisation, the {@see getAllByType()} idiom.
            array_merge(
                [$libraryId],
                array_values($allowedRatings),
                [min(max(1, $limit), self::ABSOLUTE_ROW_CEILING), $this->normalizeOffset($offset)]
            )
        );

        return $this->hydrateRows($results);
    }

    /**
     * Build the parental content-rating cap WHERE fragment + its bindings,
     * shared by {@see buildFilters()} (the SPA browse/listing path) and
     * {@see getByType()} so they can never drift apart.
     *
     * Mirrors {@see getByAllowedRatings()}'s semantics exactly: filters the
     * indexed, materialized `content_rating` column against the allow-list, and
     * only includes genuinely-unrated rows (`content_rating IS NULL`) when
     * `$allowUnrated` is true. Non-string / empty entries in `$allowedRatings`
     * are dropped; an empty allow-list yields an empty clause (no filtering).
     *
     * @param array<int|string, mixed> $allowedRatings Allowed rating strings.
     * @param bool                     $allowUnrated   Include NULL-rated rows?
     *
     * @return array{sql: string, bindings: list<string>} Empty `sql` = no cap.
     */
    private function ratingCapClause(array $allowedRatings, bool $allowUnrated): array
    {
        $valid = array_values(array_filter(
            $allowedRatings,
            static fn (mixed $r): bool => is_string($r) && $r !== ''
        ));
        if ($valid === []) {
            return ['sql' => '', 'bindings' => []];
        }

        $placeholders = implode(',', array_fill(0, count($valid), '?'));
        $nullClause = $allowUnrated ? ' OR content_rating IS NULL' : '';

        return [
            'sql' => "(content_rating IN ({$placeholders}){$nullClause})",
            'bindings' => $valid,
        ];
    }

    /**
     * Maximum ancestor hops the effective-rating parent walk will follow before
     * giving up (returning null / "unrated").
     *
     * The real hierarchy is at most series → season → episode (2 hops), so 8 is
     * a generous ceiling that ALSO makes the walk immune to a corrupt
     * `parent_id` cycle: {@see effectiveContentRatingsForIds()} stops after this
     * many batch rounds no matter what, so a self-referential or looping chain
     * can never spin the worker.
     */
    private const MAX_RATING_INHERITANCE_DEPTH = 8;

    /**
     * Resolve a single media item's EFFECTIVE content rating: its own
     * `content_rating` when present, otherwise the nearest ancestor's rating
     * found by walking `parent_id` up the hierarchy (episode → season → series),
     * or null when nothing in the chain carries a rating ("genuinely unrated").
     *
     * Accepts either a hydrated row (SELECT * — carries `content_rating` +
     * `parent_id`, so the own-rating case costs ZERO queries) or a bare item id
     * (fetched first). The parent walk is bounded by
     * {@see self::MAX_RATING_INHERITANCE_DEPTH} so a corrupt `parent_id` cycle
     * can never loop.
     *
     * @param array<string, mixed>|string $item Hydrated row or item id.
     *
     * @return string|null The effective rating string (raw, as stored — already
     *                      canonical from the scan-time normalization) or null.
     */
    public function effectiveContentRating(array|string $item): ?string
    {
        if (is_string($item)) {
            return $this->effectiveContentRatingsForIds([$item])[$item] ?? null;
        }

        // Row provided: prefer its OWN rating (no query at all for movies /
        // rated series), else continue the walk from its parent.
        $own = self::ratingColumnOf($item);
        if ($own !== null) {
            return $own;
        }

        $parentId = self::parentIdOf($item);
        if ($parentId === null) {
            return null;
        }

        return $this->effectiveContentRatingsForIds([$parentId])[$parentId] ?? null;
    }

    /**
     * Batch-resolve the EFFECTIVE content rating (see
     * {@see effectiveContentRating()}) for many item ids at once, avoiding the
     * N+1 a per-item parent walk would cause across a list.
     *
     * Every requested id appears in the returned map; ids with no own rating and
     * no rated ancestor (or an id that does not exist) map to null. The walk runs
     * in batch ROUNDS — one `WHERE id IN (...)` query per hierarchy level — and
     * stops after {@see self::MAX_RATING_INHERITANCE_DEPTH} rounds so a corrupt
     * `parent_id` cycle is bounded.
     *
     * @param array<int, string> $ids Media item ids.
     *
     * @return array<string, string|null> id => effective rating (or null).
     */
    public function effectiveContentRatingsForIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(
            $ids,
            static fn (mixed $i): bool => is_string($i) && $i !== ''
        )));
        if ($ids === []) {
            return [];
        }

        /** @var array<string, string|null> $result */
        $result = [];
        // Map of itemId => the ancestor id whose row we still need to inspect.
        $pending = [];
        foreach ($ids as $id) {
            $pending[$id] = $id;
        }

        $depth = 0;
        while ($pending !== [] && $depth < self::MAX_RATING_INHERITANCE_DEPTH) {
            $lookupIds = array_values(array_unique(array_values($pending)));
            $rows = $this->fetchRatingRows($lookupIds);

            $next = [];
            foreach ($pending as $itemId => $lookupId) {
                $row = $rows[$lookupId] ?? null;
                if ($row === null) {
                    // Ancestor row missing (deleted / broken FK) → unrated.
                    $result[$itemId] = null;
                    continue;
                }

                $rating = self::ratingColumnOf($row);
                if ($rating !== null) {
                    $result[$itemId] = $rating;
                    continue;
                }

                $parentId = self::parentIdOf($row);
                if ($parentId === null) {
                    $result[$itemId] = null;
                    continue;
                }

                $next[$itemId] = $parentId;
            }

            $pending = $next;
            $depth++;
        }

        // Anything still unresolved after the depth cap (e.g. a cycle) → unrated.
        foreach (array_keys($pending) as $itemId) {
            $result[$itemId] = null;
        }

        return $result;
    }

    /**
     * Fetch the minimal rating-relevant columns for a set of item ids in ONE
     * query, keyed by id. Used by the batch effective-rating walk so each
     * hierarchy level costs a single indexed `IN (...)` lookup.
     *
     * @param array<int, string> $ids Item ids (already de-duplicated).
     *
     * @return array<string, array<string, mixed>> id => {id, content_rating, parent_id}.
     */
    private function fetchRatingRows(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $results = $this->db->query(
            "SELECT id, content_rating, parent_id FROM media_items WHERE id IN ({$placeholders})",
            array_values($ids)
        );

        $out = [];
        if (is_array($results)) {
            foreach ($results as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $row = RowMap::fromMixed($row);
                $id = RowMap::nullableStr($row, 'id');
                if ($id === null || $id === '') {
                    continue;
                }
                $out[$id] = $row;
            }
        }

        return $out;
    }

    /**
     * The present, non-empty `content_rating` of a row, or null when the column
     * is NULL/empty/non-string ("genuinely unrated").
     *
     * @param array<string, mixed> $row A media item row.
     */
    private static function ratingColumnOf(array $row): ?string
    {
        $rating = $row['content_rating'] ?? null;
        return (is_string($rating) && $rating !== '') ? $rating : null;
    }

    /**
     * The present, non-empty `parent_id` of a row, or null when it has no parent.
     *
     * @param array<string, mixed> $row A media item row.
     */
    private static function parentIdOf(array $row): ?string
    {
        $parentId = $row['parent_id'] ?? null;
        return (is_string($parentId) && $parentId !== '') ? $parentId : null;
    }

    /**
     * Get items filtered by a maximum content rating.
     *
     * @param string $libraryId Library to filter
     * @param string $maxRating Maximum allowed rating (e.g., 'R' excludes NC-17 and X)
     * @param int $limit Max items to return
     * @param int $offset Pagination offset
     * @param bool $allowUnrated When true (default), genuinely-unrated items
     *        (`content_rating IS NULL`) are also returned; when false they are
     *        excluded. Threaded through to {@see getByAllowedRatings()}.
     * @return array<int, array<string, mixed>> Filtered media items
     */
    public function getByMaxRating(
        string $libraryId,
        string $maxRating,
        int $limit = 100,
        int $offset = 0,
        bool $allowUnrated = true
    ): array {
        $maxOrder = self::RATING_ORDER[$maxRating] ?? 4;

        // Get all ratings up to and including maxRating
        $allowedRatings = [];
        foreach (self::RATING_ORDER as $rating => $order) {
            if ($order <= $maxOrder) {
                $allowedRatings[] = $rating;
            }
        }

        return $this->getByAllowedRatings($libraryId, $allowedRatings, $limit, $offset, $allowUnrated);
    }

    /**
     * Check if a media item's rating is within allowed ratings.
     *
     * @param string $itemId Media item ID to check
     * @param array<string> $allowedRatings Array of allowed rating strings
     * @return bool True if rating is allowed or item not found (safe default)
     */
    public function isRatingAllowed(string $itemId, array $allowedRatings): bool
    {
        $item = $this->findById($itemId);
        if (!$item) {
            return false;
        }

        $metadata = $item['metadata'] ?? null;
        $rating = is_array($metadata) && isset($metadata['rating'])
            ? $metadata['rating']
            : 'UNRATED';

        if ($rating === 'UNRATED') {
            return in_array('UNRATED', $allowedRatings);
        }

        return in_array($rating, $allowedRatings);
    }

    /**
     * Get items filtered by allowed genres.
     *
     * Reads the normalized `media_item_genres` join table (migration 051)
     * rather than a multi-valued functional index over `metadata_json.$.genres`
     * — that MVI reproducibly triggered real InnoDB purge-thread errors
     * (`[MY-012869]`) under sustained scan/rescan/re-match churn (confirmed via
     * a dedicated stress test; see migration 051's comment header), so it was
     * replaced with this ordinary, join-table-backed `EXISTS` test. The join
     * table is kept in sync by {@see insertGenreRows()}/{@see syncGenreRows()}
     * from `create()`/`update()` — `metadata_json.$.genres` remains the
     * canonical source of truth.
     *
     * `media_item_genres.genre` is `utf8mb4_bin` (case/accent-SENSITIVE), so
     * this `IN (...)` comparison is an exact-value match — the same semantics
     * the pre-051 `? MEMBER OF (metadata_json->'$.genres')` predicate had
     * (JSON string membership is exact-value). Do not add a query-time
     * `COLLATE` override here: it is unnecessary (the column already carries
     * the desired collation) and would defeat `idx_media_item_genres_genre`.
     *
     * @param string $libraryId Library to filter
     * @param array<string> $allowedGenres Array of allowed genre strings
     * @param int $limit Max items to return
     * @param int $offset Pagination offset
     * @return array<int, array<string, mixed>> Filtered media items
     */
    public function getByAllowedGenres(
        string $libraryId,
        array $allowedGenres,
        int $limit = 100,
        int $offset = 0
    ): array {
        if (empty($allowedGenres)) {
            return $this->getByLibrary($libraryId, $limit, $offset);
        }

        // Items with at least one genre in the allowed set, OR items that carry
        // no genres at all (preserves the previous
        // `JSON_EXTRACT(metadata_json, '$.genres') IS NULL` fallback semantics —
        // an ungenred item is never filtered out by a genre allow-list).
        $genrePlaceholders = implode(',', array_fill(0, count($allowedGenres), '?'));

        // Primary genre-allow-listed order, then the TOTAL-walk id tail
        // ({@see getAllByType()} law, M-SERVER-08).
        $orderBy = self::titleOrder() . ', id ASC';

        $results = $this->db->query(
            "SELECT * FROM media_items
             WHERE library_id = ?
               AND (
                   EXISTS (
                       SELECT 1 FROM media_item_genres mig
                        WHERE mig.media_item_id = media_items.id
                          AND mig.genre IN ({$genrePlaceholders})
                   )
                   OR NOT EXISTS (
                       SELECT 1 FROM media_item_genres mig2
                        WHERE mig2.media_item_id = media_items.id
                   )
               )
             ORDER BY {$orderBy}
             LIMIT ? OFFSET ?",
            // S99 ceiling + offset normalisation, the {@see getAllByType()} idiom.
            array_merge(
                [$libraryId],
                array_values($allowedGenres),
                [min(max(1, $limit), self::ABSOLUTE_ROW_CEILING), $this->normalizeOffset($offset)]
            )
        );

        return $this->hydrateRows($results);
    }

    /**
     * Hydrates a database row with decoded metadata.
     *
     * @param array<string, mixed> $row Database row with metadata_json field
     * @return array<string, mixed> Row with added 'metadata' key containing decoded JSON
     */
    private function hydrateItem(array $row): array
    {
        $row['metadata_json'] = $row['metadata_json'] ?? '{}';
        if (is_string($row['metadata_json'])) {
            $row['metadata'] = json_decode($row['metadata_json'], true) ?? [];
        } else {
            $row['metadata'] = $row['metadata_json'];
        }
        return $row;
    }

    /**
     * Hydrates a list of raw DB rows into media item arrays, filtering out any
     * non-array entries that the database driver might return as `mixed`.
     *
     * @param mixed $results Raw result set from {@see Connection::query()}.
     * @return list<array<string, mixed>> Hydrated rows.
     */
    private function hydrateRows(mixed $results): array
    {
        if (!is_array($results)) {
            return [];
        }
        $out = [];
        foreach ($results as $row) {
            $normalized = $this->normalizeRow($row);
            if ($normalized !== null) {
                $out[] = $this->hydrateItem($normalized);
            }
        }
        return $out;
    }

    /**
     * Returns the first row of a query result if present and array-typed.
     *
     * @param mixed $results Raw result set from {@see Connection::query()}.
     * @return array<string, mixed>|null First row or null.
     */
    private function firstRow(mixed $results): ?array
    {
        if (!is_array($results) || count($results) === 0) {
            return null;
        }
        return $this->normalizeRow($results[0] ?? null);
    }

    /**
     * Coerces a single raw query row into a string-keyed associative array.
     *
     * @param mixed $row Raw row value.
     * @return array<string, mixed>|null
     */
    private function normalizeRow(mixed $row): ?array
    {
        if (!is_array($row)) {
            return null;
        }
        $out = [];
        foreach ($row as $key => $value) {
            if (is_string($key)) {
                $out[$key] = $value;
            }
        }
        return $out;
    }

    /**
     * Finds series that have episodes without intro markers.
     *
     * An episode is considered "unfingerprinted" when intro_start_seconds is NULL.
     * Only returns shows that have at least one episode needing fingerprinting.
     *
     * @param int $limit Maximum number of show IDs to return (default 20)
     *
     * @return array<string> Array of show/series media item IDs with unfingerprinted episodes
     *
     * @since 0.12.0
     */
    public function findShowsWithUnfingerprintedEpisodes(int $limit = 20): array
    {
        $result = $this->db->query(
            "SELECT DISTINCT parent_id as show_id
             FROM media_items
             WHERE type IN ('episode', '_episode')
               AND parent_id IS NOT NULL
               AND intro_start_seconds IS NULL
             LIMIT ?",
            [$limit]
        );

        if (!is_array($result)) {
            return [];
        }

        $showIds = [];
        foreach ($result as $row) {
            if (is_array($row) && isset($row['show_id']) && is_string($row['show_id'])) {
                $showIds[] = $row['show_id'];
            }
        }

        return $showIds;
    }

    /**
     * Queries media items with flexible filtering, sorting, and pagination.
     *
     * Honors the library-query schema params over metadata_json, building on the
     * existing getByAllowedGenres() (an `EXISTS` test against the
     * `media_item_genres` join table, migration 051) and search() (FULLTEXT/LIKE)
     * patterns. All filter conditions are AND-combined; array-valued filters
     * (genres, ratings, actors) use OR logic within the array.
     *
     * @param array<string, mixed> $params Query parameters:
     *   - search (string|null): Full-text or fuzzy name search
     *   - genres (string[]|null): Filter to items with any of these genres
     *   - yearFrom (int|null): Minimum release year (inclusive)
     *   - yearTo (int|null): Maximum release year (inclusive)
     *   - ratings (string[]|null): Filter to items with any of these ratings
     *   - actors (string[]|null): Filter to items featuring any of these actors
     *   - sort (string): Sort field — name|year|rating|date_added|runtime (default: name)
     *   - order (string): Sort direction — asc|desc (default: asc)
     *   - limit (int): Max items to return 1-100 (default: 50)
     *   - offset (int): Items to skip for pagination (default: 0)
     *   - parentId (string|null): Scope to the direct children of one item (its
     *     seasons/episodes) — drives the series detail drill-down
     *   - topLevel (bool): Return only parent-less items (movies + series),
     *     excluding seasons/episodes — drives Browse rails/library grids. Ignored
     *     when `search` is set (so search still spans the whole library). Mutually
     *     exclusive with `parentId` (parentId wins).
     * @param string|null $libraryId Optional library ID to scope results to one library
     *
     * @return array{items: list<array<string, mixed>>, total: int, limit: int, offset: int}
     *
     * @since 0.13.0
     */
    public function query(array $params, ?string $libraryId = null): array
    {
        $filters = $this->buildFilters($params, $libraryId);
        $wheres = $filters['wheres'];
        $bindings = $filters['bindings'];
        $ratingJoin = $filters['ratingJoin'];
        $minRating = $filters['minRating'];
        $maxRating = $filters['maxRating'];

        $sortRaw = isset($params['sort']) && is_scalar($params['sort']) ? (string) $params['sort'] : 'name';
        $orderRaw = isset($params['order']) && is_scalar($params['order']) ? (string) $params['order'] : 'asc';
        $sort = $this->normalizeSortField($sortRaw);
        $order = $this->normalizeSortOrder($orderRaw);
        $limit = $this->normalizeLimit($params['limit'] ?? 50);
        $offset = $this->normalizeOffset($params['offset'] ?? 0);

        // P1-S2: When sort=rating, use the indexed rating_score column directly
        // instead of the costly LEFT JOIN + AVG() + GROUP BY approach. The
        // rating_score column on media_items is kept in sync by RatingService
        // and indexed for efficient ORDER BY / WHERE queries.
        $sortIsRating = $sort === 'rating_sort';

        $baseWhere = implode(' AND ', $wheres);
        $orderClause = $this->buildOrderClause($sort, $order);

        // P1-S2: Rating sort uses the denormalized rating_score column (indexed).
        // Items with no rating (rating_score IS NULL) sort to the end.
        if ($sortIsRating) {
            $orderClause = 'rating_score DESC, ' . self::titleOrder('desc');
        }

        // P1-S2: Rating filter uses the denormalized rating_score column (indexed).
        // Items with no rating (rating_score IS NULL) are excluded by the WHERE clause.
        if ($minRating !== null) {
            $wheres[] = 'rating_score >= ?';
            $bindings[] = $minRating;
            $baseWhere = implode(' AND ', $wheres);
        }

        // Numeric rating cap (e.g. ?maxRating=8.5) — the upper arm of the SPA
        // FilterBar rating-range slider (review xrepo__server-ui M2). Same
        // indexed rating_score column as the floor, ASYMMETRIC NULL semantics by
        // design: an unrated item can never PROVE it clears a floor (minRating
        // excludes NULL above), but it can never EXCEED a ceiling either — so
        // the cap keeps unrated rows and only rows scoring above the cap drop.
        if ($maxRating !== null) {
            $wheres[] = '(rating_score IS NULL OR rating_score <= ?)';
            $bindings[] = $maxRating;
            $baseWhere = implode(' AND ', $wheres);
        }

        // Note: $ratingJoin from buildFilters() is no longer used for rating
        // sort/filter; we use the indexed media_items.rating_score instead.
        // The buildFilters() method no longer sets $ratingJoin for minRating.

        $countSql = 'SELECT COUNT(*) as count FROM media_items WHERE ' . $baseWhere;
        $countResult = $this->db->query($countSql, $bindings);
        $total = $this->extractCount($countResult);

        // The `id ASC` tail makes the OFFSET walk TOTAL for every
        // buildOrderClause() arm AND the rating-score override above —
        // sort_title/name/rating_score all tie on real data and page boundaries
        // otherwise drop/repeat rows ({@see getAllByType()} law, M-SERVER-08).
        // FROM is single-table, so the bare column is unambiguous.
        $selectSql = 'SELECT * FROM media_items WHERE ' . $baseWhere
            . " ORDER BY {$orderClause}, id ASC LIMIT ? OFFSET ?";
        $fetchBindings = array_merge($bindings, [$limit, $offset]);
        $results = $this->db->query($selectSql, $fetchBindings);

        /** @var list<array<string, mixed>> $items */
        $items = $this->hydrateRows($results);

        // P5-S2: filter items by profile tag restrictions (blocked/allowed tags).
        // $total must stay the COUNT(*) of the whole result set, only reduced by
        // what the tag filter removed from THIS page — overwriting it with
        // count($items) (== the page size) made the sparse library grid size its
        // virtual list at one page and truncate the library view.
        $pageCount = count($items);
        $items = $this->doFilterItemsByTags($items);
        $total = max(0, $total - ($pageCount - count($items)));

        return [
            'items' => $items,
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
        ];
    }

    /**
     * Returns distinct value + count pairs for a given field, suitable for
     * passing to {@see IndexBuckets::build()} to produce the media index rail.
     *
     * The same expression is used in both GROUP BY and ORDER BY (via the shared
     * private helper methods), so they can never drift apart. The result is
     * sorted by bucket value {asc|desc} and bounded at 200 rows.
     *
     * @param string              $field     One of: name|year|rating|runtime|date_added.
     *                                       Unknown fields default to 'name'.
     * @param array<string, mixed> $params   Same media-query params as {@see self::query()}.
     * @param string|null         $libraryId Optional library UUID to scope results.
     *
     * @return list<array{value: string|int, count: int}> Bucket values with counts,
     *                sorted by value {asc|desc} as specified. The caller applies
     *                {@see IndexBuckets::build()} to produce cumulative offsets.
     */
    public function valueBuckets(string $field, array $params, ?string $libraryId = null): array
    {
        $order = isset($params['order']) && is_scalar($params['order'])
            ? strtolower((string) $params['order'])
            : 'asc';
        $desc = $order === 'desc';

        $bucketExpr = match ($field) {
            'name' => self::letterExpression(),
            // Release year = the materialized indexed column (migration 121);
            // NULL year rows bucket under NULL exactly as the old per-row
            // CAST(JSON…) expression did.
            'year' => 'year_sort',
            'rating' => self::ratingValueExpression(),
            'runtime' => self::runtimeValueExpression(),
            'date_added' => 'DATE(created_at)',
            'genre' => self::genrePrimaryExpression(),
            'artist' => self::artistValueExpression(),
            default => self::letterExpression(),
        };

        // The ORDER BY expression uses the private helper (includes ASC/DESC).
        // The GROUP BY uses the bare bucket expression.  They share the same
        // underlying column/expression so can never drift apart.
        $orderByExpr = match ($field) {
            'name' => self::letterExpression() . ($desc ? ' DESC' : ' ASC'),
            'year' => 'year_sort' . ($desc ? ' DESC' : ' ASC'),
            'rating' => $this->ratingSortExpression($desc),
            'runtime' => $this->runtimeSortExpression($desc),
            'date_added' => $this->createdAtSortExpression($desc),
            'genre' => self::genrePrimaryExpression() . ($desc ? ' DESC' : ' ASC'),
            'artist' => $this->artistSortExpression($desc),
            default => self::letterExpression() . ($desc ? ' DESC' : ' ASC'),
        };

        ['wheres' => $wheres, 'bindings' => $bindings] = $this->buildFilters($params, $libraryId);

        $sql = "SELECT {$bucketExpr} AS bucket_value, COUNT(*) AS item_count"
            . ' FROM media_items'
            . ' WHERE ' . implode(' AND ', $wheres)
            . " GROUP BY {$bucketExpr}"
            . " ORDER BY {$orderByExpr}"
            . ' LIMIT 200';

        // Memo lookup (http-012): the aggregate depends on nothing but this SQL
        // and its bindings, so the pair is the exact cache key.
        $memoKey = hash('xxh128', $sql . "\0" . serialize($bindings));
        $now = $this->monotonicMs();
        $cached = $this->valueBucketsCache[$memoKey] ?? null;
        if ($cached !== null && $cached['expires_at'] > $now) {
            // LRU touch: unset-before-reassign moves the key to the end, the
            // position array_key_first() eviction never touches (genre-facet
            // convention). expires_at is carried over unchanged — the
            // freshness deadline stays fixed at compute time.
            unset($this->valueBucketsCache[$memoKey]);
            $this->valueBucketsCache[$memoKey] = $cached;

            return $cached['buckets'];
        }

        $rows = $this->db->query($sql, $bindings);

        $out = [];
        if (is_array($rows)) {
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $row = RowMap::fromMixed($row);
                $rawValue = $row['bucket_value'];
                // Normalise to int|string (mysql YEAR() → int; others → string).  A
                // NULL from a buggy row is cast to '' so the return shape is always
                // int|string per the docblock and never mixed.
                $value = is_int($rawValue) ? $rawValue : (is_string($rawValue) ? $rawValue : '');
                $count = RowMap::intFromNumeric($row, 'item_count', 0);
                $out[] = ['value' => $value, 'count' => $count];
            }
        }

        // Store with the fixed compute-time deadline (posture note on the
        // property). unset-before-assign keeps the genre-facet LRU convention:
        // a recompute of an expired key refreshes its recency position too.
        unset($this->valueBucketsCache[$memoKey]);
        $this->valueBucketsCache[$memoKey] = [
            'buckets' => $out,
            'expires_at' => $now + self::VALUE_BUCKETS_CACHE_TTL_MS,
        ];
        if (count($this->valueBucketsCache) > self::VALUE_BUCKETS_CACHE_MAX) {
            unset($this->valueBucketsCache[array_key_first($this->valueBucketsCache)]);
        }

        return $out;
    }

    /** Content-rating string (G/PG/…) — the materialized, indexed column (migration 050). */
    private static function ratingValueExpression(): string
    {
        return 'content_rating';
    }
    /** Runtime minutes from metadata. */
    private static function runtimeValueExpression(): string
    {
        return "CAST(JSON_UNQUOTE(JSON_EXTRACT(metadata_json, '\$.runtime')) AS SIGNED)";
    }
    /** Primary artist name from metadata (music libraries). */
    private static function artistValueExpression(): string
    {
        return "JSON_UNQUOTE(JSON_EXTRACT(metadata_json, '\$.artist'))";
    }

    /** Rating ORDER BY fragment (`rating_sort` was never a real column). */
    private function ratingSortExpression(bool $desc): string
    {
        return self::ratingValueExpression() . ($desc ? ' DESC' : ' ASC');
    }

    /** Runtime ORDER BY fragment (`runtime_sort` was never a real column). */
    private function runtimeSortExpression(bool $desc): string
    {
        return self::runtimeValueExpression() . ($desc ? ' DESC' : ' ASC');
    }

    /** Artist ORDER BY fragment (music libraries). */
    private function artistSortExpression(bool $desc): string
    {
        return self::artistValueExpression() . ($desc ? ' DESC' : ' ASC');
    }

    /**
     * created_at expression fragment — shared by GROUP BY and ORDER BY
     * so they can never drift apart.
     *
     * @param bool $desc Sort descending?
     * @return string SQL expression fragment, e.g. "created_at DESC"
     */
    private function createdAtSortExpression(bool $desc): string
    {
        $dir = $desc ? 'DESC' : 'ASC';

        return "created_at {$dir}";
    }

    /**
     * Build the WHERE clause + bindings shared by {@see self::query()} and
     * {@see self::letterCounts()} from the public media-query params. Sorting and
     * paging are NOT included (callers add those).
     *
     * @param array<string, mixed> $params
     *
     * @return array{wheres: list<string>, bindings: list<mixed>, ratingJoin: string,
     *               minRating: float|null, maxRating: float|null}
     */
    private function buildFilters(array $params, ?string $libraryId): array
    {
        $wheres = ['1=1'];
        $bindings = [];
        $ratingJoin = '';
        $minRating = null;
        $maxRating = null;

        if ($libraryId !== null) {
            $wheres[] = 'library_id = ?';
            $bindings[] = $libraryId;
        }

        $search = isset($params['search']) && is_string($params['search']) ? $params['search'] : null;
        $genres = isset($params['genres']) && is_array($params['genres']) ? $params['genres'] : null;
        $yearFrom = isset($params['yearFrom']) && is_numeric($params['yearFrom']) ? (int) $params['yearFrom'] : null;
        $yearTo = isset($params['yearTo']) && is_numeric($params['yearTo']) ? (int) $params['yearTo'] : null;
        $ratings = isset($params['ratings']) && is_array($params['ratings']) ? $params['ratings'] : null;
        $actors = isset($params['actors']) && is_array($params['actors']) ? $params['actors'] : null;
        $companies = isset($params['companies']) && is_array($params['companies']) ? $params['companies'] : null;
        $match = isset($params['match']) && is_string($params['match']) ? $params['match'] : null;
        // Media-type facet (`?types[]=`), already parsed against
        // {@see self::TYPES} by the browse boundary. The repository guards its
        // own input shape too (same law as `genres`/`ratings`): non-strings and
        // empty strings never reach the bindings.
        $types = isset($params['types']) && is_array($params['types']) ? $params['types'] : null;

        $parentId = isset($params['parentId']) && is_string($params['parentId']) && $params['parentId'] !== ''
            ? $params['parentId']
            : null;
        $topLevel = ($params['topLevel'] ?? false) === true;

        // Hierarchy scope. `parentId` (a series detail drill-down → its
        // seasons/episodes) wins over `topLevel`. `topLevel` restricts to
        // parent-less items (movies + series) so a series library shows shows,
        // not a flat dump of every episode — but it yields to an active search
        // so a title search still spans the whole library, episodes included.
        if ($parentId !== null) {
            $wheres[] = 'parent_id = ?';
            $bindings[] = $parentId;
        } elseif ($topLevel && ($search === null || $search === '')) {
            $wheres[] = 'parent_id IS NULL';
        }

        if ($search !== null && $search !== '') {
            $searchBindings = $this->buildSearchBindings($search);
            $wheres[] = $searchBindings['where'];
            $bindings = array_merge($bindings, $searchBindings['params']);
        }

        if ($genres !== null && count($genres) > 0) {
            $validGenres = array_values(array_filter(
                $genres,
                static fn (mixed $g): bool => is_string($g) && $g !== ''
            ));
            if (count($validGenres) > 0) {
                // Membership test against the `media_item_genres` join table
                // (migration 051), which replaced the migration 050 multi-valued
                // functional index over metadata_json.$.genres — that MVI
                // reproducibly triggered real InnoDB purge-thread errors under
                // sustained create/delete churn (see migration 051's comment
                // header). This EXISTS correlated subquery uses the join table's
                // plain PRIMARY KEY / idx_media_item_genres_genre B-tree index
                // instead. metadata_json.$.genres remains the canonical source
                // of truth; the join table is kept in sync by
                // insertGenreRows()/syncGenreRows() from create()/update().
                // `media_item_genres.genre` is
                // `utf8mb4_bin` (case/accent-SENSITIVE), so this `IN (...)`
                // reproduces the pre-051 `? MEMBER OF (...)` exact-match
                // semantics — do not add a query-time COLLATE override (the
                // column already carries it, and an override would defeat the
                // index).
                $genrePlaceholders = implode(',', array_fill(0, count($validGenres), '?'));
                $wheres[] = "EXISTS (
                    SELECT 1 FROM media_item_genres mig
                     WHERE mig.media_item_id = media_items.id
                       AND mig.genre IN ({$genrePlaceholders})
                )";
                $bindings = array_merge($bindings, $validGenres);
            }
        }

        // Person leg for the GET /api/v1/people/{id}/items filmography rail
        // (S-server-once-34): membership test against the derived
        // media_item_people join table (migration 141) via its
        // idx_media_item_people_person_key B-tree index. `person_key` is
        // utf8mb4_bin (exact match) — no COLLATE override, same law as the
        // genre leg above. metadata_json.$.cast remains canonical; the table
        // is reconciled by insertCastRows()/syncCastRows().
        if (isset($params['person']) && is_string($params['person']) && $params['person'] !== '') {
            $wheres[] = 'EXISTS (
                SELECT 1 FROM media_item_people mip
                 WHERE mip.media_item_id = media_items.id
                   AND mip.person_key = ?
            )';
            $bindings[] = $params['person'];
        }

        // Year filters run on the indexed, materialized `year_sort` column
        // (migration 121) instead of a per-row JSON extraction (finding
        // library-022). The value contract is deliberately identical: NULL when
        // `$.year` is absent/null, 0 for non-numeric years (what CAST of a
        // non-numeric string produced), clamped to the SMALLINT range. This is
        // the same column buildOrderClause() sorts on and valueBuckets() groups
        // on, so filter, sort and bucket can never disagree about an item's year.
        if ($yearFrom !== null) {
            $wheres[] = 'year_sort >= ?';
            $bindings[] = $yearFrom;
        }

        if ($yearTo !== null) {
            $wheres[] = 'year_sort <= ?';
            $bindings[] = $yearTo;
        }

        if ($ratings !== null && count($ratings) > 0) {
            $ratingPlaceholders = implode(',', array_fill(0, count($ratings), '?'));
            // Filter on the indexed, materialized `content_rating` column
            // (migration 050) instead of a per-row JSON extraction.
            $wheres[] = "content_rating IN ({$ratingPlaceholders})";
            $bindings = array_merge($bindings, $ratings);
        }

        if ($types !== null && count($types) > 0) {
            $validTypes = array_values(array_filter(
                $types,
                static fn (mixed $t): bool => is_string($t) && $t !== ''
            ));
            if (count($validTypes) > 0) {
                // `media_items.type` is a real ENUM column (13 members —
                // {@see self::TYPES}); a plain indexed `IN (...)` is the exact
                // facet the SPA FilterBar type chips send (review
                // xrepo__server-ui M2 — before this leg the chips were parsed
                // nowhere and every type filter was silently inert).
                $typePlaceholders = implode(',', array_fill(0, count($validTypes), '?'));
                $wheres[] = "type IN ({$typePlaceholders})";
                $bindings = array_merge($bindings, $validTypes);
            }
        }

        // Parental content-rating cap. Threaded in by the browse/listing read
        // path (see WebPortalRouter) from the ACTIVE profile's cap — never a
        // user-facing facet. AND-combined with the `ratings` facet above so a
        // profile's cap always narrows (never widens) what the user chose. Uses
        // the SAME indexed `content_rating` column + NULL semantics as
        // {@see getByAllowedRatings()}: a NULL column means "truly unrated" and
        // is only included when the profile permits it. Absent/empty → no cap
        // (the permissive default — the account owner and no-profile requests
        // never set these params).
        $allowedRatings = isset($params['allowedRatings']) && is_array($params['allowedRatings'])
            ? $params['allowedRatings']
            : null;
        if ($allowedRatings !== null) {
            $allowUnrated = ($params['allowUnrated'] ?? true) === true;
            $cap = $this->ratingCapClause($allowedRatings, $allowUnrated);
            if ($cap['sql'] !== '') {
                $wheres[] = $cap['sql'];
                $bindings = array_merge($bindings, $cap['bindings']);
            }
        }

        if ($actors !== null && count($actors) > 0) {
            $actorWheres = [];
            foreach ($actors as $actor) {
                if (is_string($actor) && $actor !== '') {
                    $escapedActor = addcslashes($actor, '%_');
                    // Match each actor array element independently (JSON_SEARCH over
                    // '$.actors[*]') so the LIKE can't span the serialized "," boundary
                    // between two names the way a flat JSON_EXTRACT+LIKE could. Cover
                    // BOTH stored shapes: the flat ["Name", …] list ('$.actors[*]')
                    // and the legacy TMDB [{name, …}, …] objects ('$.actors[*].name'),
                    // so the filter works before AND after a metadata re-match.
                    $actorWheres[] = "(JSON_SEARCH(metadata_json, 'one', ?, NULL, '\$.actors[*]') IS NOT NULL"
                        . " OR JSON_SEARCH(metadata_json, 'one', ?, NULL, '\$.actors[*].name') IS NOT NULL)";
                    $bindings[] = '%' . $escapedActor . '%';
                    $bindings[] = '%' . $escapedActor . '%';
                }
            }
            if (count($actorWheres) > 0) {
                $wheres[] = '(' . implode(' OR ', $actorWheres) . ')';
            }
        }

        if ($companies !== null && count($companies) > 0) {
            $companyWheres = [];
            foreach ($companies as $company) {
                if (is_string($company) && $company !== '') {
                    $escapedCompany = addcslashes($company, '%_');
                    // Match each production_companies array element by name via
                    // JSON_SEARCH over '$.production_companies[*].name' (the rich
                    // shape this feature adds), OR the legacy single '$.studio'
                    // string (exact match), so the filter works before AND after
                    // a metadata re-match. Multiple companies combine as OR (any).
                    $companyWheres[] = "(JSON_SEARCH(metadata_json, 'one', ?, NULL,"
                        . " '\$.production_companies[*].name') IS NOT NULL"
                        . " OR JSON_UNQUOTE(JSON_EXTRACT(metadata_json, '\$.studio')) = ?)";
                    $bindings[] = '%' . $escapedCompany . '%';
                    $bindings[] = $company;
                }
            }
            if (count($companyWheres) > 0) {
                $wheres[] = '(' . implode(' OR ', $companyWheres) . ')';
            }
        }

        // Match status. `metadata_refreshed_at` (migration 031) is the single
        // freshness ledger: stamped on the item's last metadata enrichment —
        // either a LibraryMetadataMatcher persist or a MetadataManager provider
        // refresh; NULL means it has never been matched/enriched. Lets the UI
        // surface "unmatched" items that still need a metadata pass (or
        // "matched" ones to review).
        if ($match === 'matched') {
            $wheres[] = 'metadata_refreshed_at IS NOT NULL';
        } elseif ($match === 'unmatched') {
            $wheres[] = 'metadata_refreshed_at IS NULL';
        }

        // Minimum numeric rating filter (e.g. ?minRating=7.5). Uses the
        // metadata_ratings table (migration 052) which holds TMDB/IMDb/user
        // scores. Items with no rating row get COALESCE(avg_rating, 0) = 0,
        // so they are excluded when minRating > 0.
        $minRatingRaw = isset($params['minRating']) && is_numeric($params['minRating'])
            ? (float) $params['minRating']
            : null;

        if ($minRatingRaw !== null) {
            $minRating = $minRatingRaw;
            // ratingJoin is built here but used in query() which adds GROUP BY.
            // We build it eagerly so callers that don't need GROUP BY can ignore it.
            $ratingJoin = 'LEFT JOIN metadata_ratings r ON r.media_item_id = media_items.id';
        }

        // Maximum numeric rating cap (e.g. ?maxRating=8.5) — the upper arm of
        // the SPA FilterBar's rating-range slider, which before this leg was
        // parsed nowhere (review xrepo__server-ui M2). Consumed by query()
        // against the same denormalized `rating_score` column as minRating.
        $maxRatingRaw = isset($params['maxRating']) && is_numeric($params['maxRating'])
            ? (float) $params['maxRating']
            : null;

        if ($maxRatingRaw !== null) {
            $maxRating = $maxRatingRaw;
        }

        // array_values keeps `bindings` a positional list after the array_merge
        // calls above (they can widen the inferred key type).
        return [
            'wheres' => $wheres,
            'bindings' => array_values($bindings),
            'ratingJoin' => $ratingJoin,
            'minRating' => $minRating,
            'maxRating' => $maxRating,
        ];
    }

    /**
     * Per-first-letter counts for the current query — drives the A-Z jump rail.
     * Honors the SAME filters as {@see self::query()} (via {@see self::buildFilters()}),
     * grouping by the uppercased first character of the article-stripped sort key
     * (so "The Plot" counts under P, mirroring the ORDER BY in {@see self::query()}).
     * Letters are returned unordered; the caller assigns cumulative offsets in the
     * list's sort order.
     *
     * @param array<string, mixed> $params Same media-query params as query().
     *
     * @return list<array{letter: string, count: int}>
     */
    public function letterCounts(array $params, ?string $libraryId = null): array
    {
        ['wheres' => $wheres, 'bindings' => $bindings] = $this->buildFilters($params, $libraryId);

        // Bucket by the first letter of the article-stripped sort key (so
        // "The Plot" counts under P), matching the ORDER BY in self::query()
        // so the cumulative letter offsets line up with the grid.
        $letterExpr = self::letterExpression();
        $sql = "SELECT {$letterExpr} AS letter, COUNT(*) AS n FROM media_items WHERE "
            . implode(' AND ', $wheres) . ' GROUP BY letter';
        $rows = $this->db->query($sql, $bindings);

        $out = [];
        if (is_array($rows)) {
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $row = RowMap::fromMixed($row);
                $rawLetter = $row['letter'] ?? null;
                // An empty sort key (a name that is only an article like "The ",
                // or all whitespace) yields LEFT('',1)='' — bucket it under '#'
                // (where the empty key also sorts, first) instead of dropping it,
                // so the rail's cumulative offsets stay aligned with the grid.
                // The router (getLetterIndex) likewise folds every non-A-Z letter
                // into '#'. NOTE: an accented/non-Latin INITIAL letter (after
                // stripping, e.g. "Élan" or a Cyrillic title) is returned as-is
                // and folded to '#' by the router, yet sorts in its unicode_ci
                // position in the grid — a pre-existing rail/grid skew for
                // multilingual libraries, out of scope for the article rule.
                $letter = is_string($rawLetter) && $rawLetter !== '' ? $rawLetter : '#';
                $count = RowMap::intFromNumeric($row, 'n', 0);
                $out[] = ['letter' => $letter, 'count' => $count];
            }
        }

        return $out;
    }

    /**
     * The DISTINCT, sorted set of genres present across media items — the
     * authoritative genre facet list for the media-filter UI.
     *
     * Reads the normalized `media_item_genres` join table (migration 051)
     * rather than unnesting `metadata_json.$.genres` set-side via `JSON_TABLE`
     * on every call (the pre-051 approach, and the original P1 finding this
     * was written to fix — an unbounded `SELECT *` scan). The join table is
     * kept in sync with `metadata_json.$.genres` — still the canonical source
     * of truth — by {@see insertGenreRows()}/{@see syncGenreRows()} from
     * `create()`/`update()`, so this DISTINCT read is now a plain indexed join
     * instead of a per-row JSON
     * unnest. `media_item_genres.genre` only ever holds non-empty strings (see
     * {@see extractGenres()}'s filter on the write path), so — unlike the old
     * JSON_TABLE query — this SELECT needs no `genre IS NOT NULL`/`genre <> ''`
     * guard; there is nothing else to filter out.
     *
     * DELIBERATE COLLATION CHOICE (S7b fix round): `media_item_genres.genre`
     * is declared `utf8mb4_bin` (case/accent-SENSITIVE) so the genre
     * *filtering* predicates ({@see getByAllowedGenres()}, {@see
     * buildFilters()}'s genre block) exactly reproduce the pre-051
     * `? MEMBER OF (metadata_json->'$.genres')` exact-match semantics — see
     * migration 051's comment header. Left unchecked, that same `_bin` column
     * would ALSO make this facet-list DISTINCT case/accent-sensitive (two
     * differently-cased spellings of the same genre would list as two facets)
     * — a NEW behavior change this method never had (its pre-051 `JSON_TABLE`
     * read used the connection's default case-insensitive collation, and this
     * facet list is user/UI-facing, not a filter predicate). The query below
     * explicitly re-asserts `COLLATE utf8mb4_unicode_ci` on the selected/
     * ordered `genre` value so the facet list's DISTINCT/ORDER BY stay
     * case-insensitive exactly as before, independent of the now
     * case-sensitive storage/index collation used for filtering.
     *
     * Scoped to one library when `$libraryId` is given (bound, never
     * interpolated); otherwise it spans every library — the caller is
     * responsible for the auth gate that decides which libraries the request
     * may see (mirrors {@see self::query()}, which is likewise unscoped by
     * default and gated at the route).
     *
     * @param string|null $libraryId Optional library UUID to scope the facet
     *                                set to one library.
     *
     * @return list<string> Distinct genre names, ascending, de-duplicated,
     *                       non-empty. Empty when no items / no genres.
     */
    public function distinctGenres(?string $libraryId = null): array
    {
        // Served from the in-worker TTL cache when a fresh entry exists so the
        // media_item_genres join query below runs at most once per scope per TTL
        // window (see $genreFacetCache). Cache misses/stale entries fall through
        // and recompute.
        $cacheKey = $libraryId ?? self::GENRE_FACET_GLOBAL_KEY;
        $now = $this->monotonicMs();

        $cached = $this->genreFacetCache[$cacheKey] ?? null;
        if ($cached !== null && $cached['expires_at'] > $now) {
            // LRU touch: move to the MRU position so hot scopes outlive eviction.
            unset($this->genreFacetCache[$cacheKey]);
            $this->genreFacetCache[$cacheKey] = $cached;
            return $cached['genres'];
        }

        // Read the join table + its owning media_items row (needed only to scope
        // by library_id) and let DISTINCT + ORDER BY run set-side, exactly as the
        // JSON_TABLE version did, but now over the indexed `media_item_genres`
        // table instead of unnesting metadata_json per row.
        $wheres = [];
        $bindings = [];

        if ($libraryId !== null) {
            $wheres[] = 'mi.library_id = ?';
            $bindings[] = $libraryId;
        }

        $whereSql = $wheres === [] ? '1=1' : implode(' AND ', $wheres);

        // `COLLATE utf8mb4_unicode_ci` re-asserted here (NOT relying on the
        // column's own now-`utf8mb4_bin` collation, adopted for the exact-match
        // filter predicates) so this facet list's DISTINCT/ORDER BY stay
        // case-insensitive exactly as the pre-051 JSON_TABLE read was — see this
        // method's docblock for why the storage collation and the facet-list
        // collation are deliberately allowed to differ.
        $sql = "SELECT DISTINCT mig.genre COLLATE utf8mb4_unicode_ci AS genre
                FROM media_item_genres mig
                JOIN media_items mi ON mi.id = mig.media_item_id
                WHERE {$whereSql}
                ORDER BY genre ASC";

        $rows = $this->db->query($sql, $bindings);

        $genres = [];
        if (is_array($rows)) {
            foreach ($rows as $row) {
                if (is_array($row) && isset($row['genre']) && is_string($row['genre']) && $row['genre'] !== '') {
                    $genres[] = $row['genre'];
                }
            }
        }

        // Populate the in-worker cache and bound its size with oldest-first
        // eviction — the scope key can carry a caller-supplied libraryId, so the
        // map must never grow unbounded in a resident worker. unset() first: a
        // plain value-only reassignment of an EXISTING key (the stale-entry
        // recompute path) leaves that key in its ORIGINAL array position in PHP,
        // NOT the end — without the unset(), array_key_first() below could evict
        // a genuinely-stale scope while a just-recomputed (freshest) entry stays
        // stuck near the front and gets dropped first on a subsequent overflow.
        unset($this->genreFacetCache[$cacheKey]);
        $this->genreFacetCache[$cacheKey] = [
            'genres' => $genres,
            'expires_at' => $now + self::GENRE_FACET_CACHE_TTL_MS,
        ];
        if (count($this->genreFacetCache) > self::GENRE_FACET_CACHE_MAX) {
            $oldest = array_key_first($this->genreFacetCache);
            if ($oldest !== null) {
                unset($this->genreFacetCache[$oldest]);
            }
        }

        return $genres;
    }

    /**
     * Invalidate cached genre facets so the next {@see distinctGenres()} call
     * recomputes from the DB.
     *
     * Call after any write that can change the genre set. Pass the owning library
     * to drop just that scope plus the all-libraries scope (which spans it); pass
     * null to flush every scope when the affected library is unknown (e.g. an
     * {@see update()} that rewrites `metadata_json`, or a single-item
     * {@see delete()} whose owning library was not resolved).
     *
     * In-worker only: this clears the calling worker's map. Cross-worker /
     * cross-process readers (a scan runs in its own worker) re-converge via the
     * cache TTL — see the {@see $genreFacetCache} contract.
     *
     * @param string|null $libraryId Owning library UUID, or null to flush all scopes.
     */
    public function invalidateGenreFacets(?string $libraryId = null): void
    {
        if ($libraryId === null) {
            $this->genreFacetCache = [];
            return;
        }

        // A library-scoped write also changes the all-libraries facet set, so drop
        // both the library's own scope and the global scope.
        unset(
            $this->genreFacetCache[$libraryId],
            $this->genreFacetCache[self::GENRE_FACET_GLOBAL_KEY]
        );
    }

    /**
     * Monotonic millisecond clock — immune to wall-clock jumps (NTP / DST), per
     * the repo's `hrtime(true)` convention. Used by the genre-facet cache TTL
     * and the fulltext breaker cooldown.
     */
    private function monotonicMs(): int
    {
        return (int) (hrtime(true) / 1_000_000);
    }

    /**
     * Fulltext breaker — is the MATCH leg allowed to be attempted?
     *
     * finding phlix-server-library-023 (worker-local half of the fuzzy-fallback
     * note): after FULLTEXT_BREAKER_THRESHOLD consecutive primary-leg failures
     * this worker stops attempting MATCH for FULLTEXT_BREAKER_COOLDOWN_MS and
     * rides the LIKE path, so a persistently broken fulltext surface (missing
     * FT index after a partial restore, overloaded FT engine) degrades to
     * substring search instead of paying a throw per request. Deliberately
     * worker-local like every other in-process cache in this class (Redis is
     * not in this estate): 14 HTTP workers each converge on their own verdict,
     * and the LIKE fallback is always correct — just slower/wider.
     */
    private function fulltextBreakerAllows(): bool
    {
        return $this->monotonicMs() >= $this->fulltextBreakerOpenUntilMs;
    }

    /**
     * Record a primary fulltext failure; open the breaker (once — logged) when
     * the streak crosses the threshold.
     */
    private function noteFulltextFailure(Throwable $error): void
    {
        if (!$this->fulltextBreakerAllows()) {
            // A failure during an open window (an in-flight leg that started
            // before the cooldown): the window already governs, no re-count.
            return;
        }

        if ($this->fulltextBreakerOpenUntilMs !== 0) {
            // Half-open probe: the cooldown had expired and this request was the
            // single allowed probe. Its failure re-opens the breaker IMMEDIATELY
            // for another cooldown (matching the property contract above) rather
            // than making five more paying requests rediscover the outage.
            $this->armFulltextBreaker($error, 're-opened after failed half-open probe');
            return;
        }

        $this->fulltextFailureStreak++;

        if ($this->fulltextFailureStreak >= self::FULLTEXT_BREAKER_THRESHOLD) {
            $this->armFulltextBreaker(
                $error,
                sprintf('opened after %d consecutive failures', self::FULLTEXT_BREAKER_THRESHOLD)
            );
        }
    }

    /**
     * Arm the breaker for a fresh cooldown window and clear the streak. Logs
     * only here — i.e. only on an OPEN transition, via the MEDIA channel logger
     * (once per arm, never per request); a per-request warning would flood the
     * log exactly while the database is least able to take the extra write.
     */
    private function armFulltextBreaker(Throwable $error, string $reason): void
    {
        $this->fulltextBreakerOpenUntilMs = $this->monotonicMs() + self::FULLTEXT_BREAKER_COOLDOWN_MS;
        $this->fulltextFailureStreak = 0;

        LoggerFactory::get(LogChannels::MEDIA)->warning(
            'fulltext search breaker ' . $reason . ' for ' . self::FULLTEXT_BREAKER_COOLDOWN_MS . ' ms: '
            . $error->getMessage(),
        );
    }

    /**
     * A successful MATCH leg proves the surface is alive: clear the streak and
     * disarm the breaker completely (openUntilMs back to 0), so isolated old
     * failures can never accumulate into an open breaker AND a later fresh
     * outage is measured by the full streak, not the half-open single strike.
     */
    private function noteFulltextSuccess(): void
    {
        $this->fulltextFailureStreak = 0;
        $this->fulltextBreakerOpenUntilMs = 0;
    }

    /**
     * Normalizes the sort field to a safe column name (or materialized sort key
     * consumed by {@see buildOrderClause()}).
     *
     * @param string $sort Raw sort field from query param
     * @return string Safe column name (always one of: name, year_sort,
     *                 rating_sort, created_at, runtime_sort, genre_sort,
     *                 artist_sort)
     */
    private function normalizeSortField(string $sort): string
    {
        return match ($sort) {
            'year' => 'year_sort',
            'rating' => 'rating_sort',
            'date_added' => 'created_at',
            'runtime' => 'runtime_sort',
            'genre' => 'genre_sort',
            'artist' => 'artist_sort',
            default => 'name',
        };
    }

    /**
     * SQL expression for an item's PRIMARY (first) genre — shared by the genre
     * sort ORDER BY and the genre index buckets so they file items identically.
     *
     * Intentionally UNCHANGED by migrations 050/051: this reads
     * `metadata_json.$.genres[0]` directly via `JSON_EXTRACT` — a plain
     * per-row value extraction for sort/bucket display, never a membership
     * filter — so it never touched the multi-valued functional index 051
     * removed and has no join-table equivalent to migrate to.
     */
    private static function genrePrimaryExpression(): string
    {
        return "JSON_UNQUOTE(JSON_EXTRACT(metadata_json, '\$.genres[0]'))";
    }

    /**
     * Normalizes the sort order to 'asc' or 'desc'.
     *
     * @param string $order Raw order param
     * @return string Normalized order
     */
    private function normalizeSortOrder(string $order): string
    {
        return strtolower($order) === 'desc' ? 'desc' : 'asc';
    }

    /**
     * Normalizes the limit to an integer between
     * {@see \Phlix\Common\Http\PageLimit::MIN} and
     * {@see \Phlix\Common\Http\PageLimit::MAX}.
     *
     * This method's bounds were the codebase's only correct page-size clamp;
     * they now live in {@see PageLimit} so the HTTP boundary
     * ({@see \Phlix\Server\Http\Request::queryPageSize()}) and this repository
     * share ONE policy instead of two that can drift. Behaviour is unchanged.
     *
     * @param mixed $limit Raw limit value
     * @return int Normalized limit
     */
    private function normalizeLimit(mixed $limit): int
    {
        return PageLimit::clamp($limit, PageLimit::DEFAULT);
    }

    /**
     * Normalizes the offset to a non-negative integer inside the pageable
     * ceiling.
     *
     * M16 (dba2 major M1): a deep OFFSET forces MySQL to scan-and-discard
     * O(offset) rows on the largest table; LIMIT always had its cap
     * ({@see ABSOLUTE_ROW_CEILING}) while OFFSET was unbounded. Requests past
     * {@see MAX_PAGEABLE_OFFSET} clamp silently — the same tolerance law an
     * out-of-range limit gets — because at that depth the honest remedy is a
     * filter, a search, or keyset pagination, never page ten-thousand-and-one.
     *
     * @param mixed $offset Raw offset value
     * @return int Normalized offset
     */
    private function normalizeOffset(mixed $offset): int
    {
        $o = is_numeric($offset) ? (int) $offset : 0;
        if ($o < 0) {
            return 0;
        }

        return min($o, self::MAX_PAGEABLE_OFFSET);
    }

    /**
     * Builds the WHERE clause and bindings for a search parameter.
     *
     * Uses MySQL FULLTEXT search with boolean mode — but the MATCH operand is
     * the SAME sanitized form {@see search()} uses (finding library-006), never
     * raw user input. Boolean mode treats `+ - > < ( ) ~ * " @` as operators, so
     * a raw query like `C++` made this browse leg raise "syntax error in
     * fulltext search expression" and 500 the whole listing — the OR-ed LIKE
     * leg cannot rescue it because the error aborts statement preparation. When
     * sanitization removes everything (operator-only input), the clause degrades
     * to the LIKE scan alone instead of issuing a doomed MATCH.
     *
     * @param string $search Search query
     * @return array{where: string, params: array<string>}
     */
    private function buildSearchBindings(string $search): array
    {
        $escapedSearch = addcslashes($search, '%_');
        $sanitized = $this->sanitizeFulltextQuery($search);

        if ($sanitized === '') {
            return [
                'where' => '(name LIKE ?)',
                'params' => ['%' . $escapedSearch . '%'],
            ];
        }

        return [
            'where' => '(MATCH(name) AGAINST(? IN BOOLEAN MODE) OR name LIKE ?)',
            'params' => [$sanitized, '%' . $escapedSearch . '%'],
        ];
    }

    /**
     * Builds the ORDER BY clause from a normalized sort field and order.
     *
     * Uses CASE expressions to map string ratings to numeric sort order, matching
     * the existing RATING_ORDER mapping used by getByAllowedRatings().
     *
     * @param string $sort Normalized sort field
     * @param string $order Sort direction
     * @return string Safe ORDER BY clause
     */
    private function buildOrderClause(string $sort, string $order): string
    {
        $direction = $order === 'desc' ? 'DESC' : 'ASC';

        // Secondary alphabetical tiebreak ignores a leading article too (so two
        // items with the same year/rating/runtime still file "The Plot" under P).
        $titleTie = self::titleOrder($direction);

        if ($sort === 'year_sort') {
            // The materialized release year (migration 121) — the same value
            // the old per-row CAST(JSON_EXTRACT(metadata_json,'$.year'))
            // computed, as an indexed column the planner resolves with an
            // ordered range scan. RELEASE year, NOT the row's created date.
            return "year_sort {$direction}, {$titleTie}";
        }

        if ($sort === 'rating_sort') {
            $ratingCases = [];
            foreach (self::RATING_ORDER as $rating => $orderVal) {
                // Map the materialized `content_rating` column (migration 050) to
                // its restriction rank rather than extracting from the JSON blob.
                $ratingCases[] = "WHEN content_rating = '{$rating}' THEN {$orderVal}";
            }
            $ratingOrderSql = 'CASE ' . implode(' ', $ratingCases) . ' ELSE 999 END';
            return "{$ratingOrderSql} {$direction}, {$titleTie}";
        }

        if ($sort === 'runtime_sort') {
            return "CAST(JSON_UNQUOTE(JSON_EXTRACT(metadata_json, '$.runtime')) AS SIGNED) {$direction}, {$titleTie}";
        }

        if ($sort === 'genre_sort') {
            // File each item under its primary (first) genre, alphabetically.
            return self::genrePrimaryExpression() . " {$direction}, {$titleTie}";
        }

        if ($sort === 'artist_sort') {
            return self::artistValueExpression() . " {$direction}, {$titleTie}";
        }

        // Default name sort files "The Plot" under P. `date_added` (→ created_at)
        // and any other safe column keep their natural ordering.
        if ($sort === 'name') {
            return $titleTie;
        }

        return "{$sort} {$direction}";
    }

    /**
     * `ORDER BY` fragment for an article-insensitive alphabetical listing: the
     * article-stripped sort key first (so "The Plot" files under P), then the raw
     * `name` as a stable tiebreaker for distinct titles that share a sort key.
     *
     * @param string $direction 'asc'/'desc' (any case); anything else → ASC.
     * @return string e.g. "TRIM(CASE … END) ASC, name ASC".
     */
    private static function titleOrder(string $direction = 'ASC'): string
    {
        $dir = strtoupper($direction) === 'DESC' ? 'DESC' : 'ASC';

        // Order by the materialized, indexed `sort_title` column (migration 050)
        // — value-identical to the old SortTitle::sqlExpression() runtime CASE, so
        // the order is unchanged, but now index-satisfiable (no per-row function).
        // The `name` tiebreak keeps distinct titles that share a sort key stably
        // paged; it is the trailing key of idx_media_items_library_type_sort_title
        // so the listing sorts with no filesort.
        return "sort_title {$dir}, name {$dir}";
    }

    /**
     * SQL expression for the uppercased first letter of an item's sort key — the
     * A-Z jump-rail bucket. Reads the materialized `sort_title` column
     * (migration 050) instead of recomputing SortTitle::letterSqlExpression()'s
     * CASE per row, so the grid ORDER BY and the letter buckets share the same
     * indexed column and can never drift.
     */
    private static function letterExpression(): string
    {
        return 'UPPER(LEFT(sort_title, 1))';
    }

    /**
     * Extracts a `count` aggregate from a `SELECT COUNT(*) as count` result set.
     *
     * @param mixed $results Raw result set from {@see Connection::query()}.
     */
    private function extractCount(mixed $results): int
    {
        $row = $this->firstRow($results);
        if ($row === null) {
            return 0;
        }
        $count = $row['count'] ?? 0;
        if (is_int($count)) {
            return $count;
        }
        if (is_string($count) && is_numeric($count)) {
            return (int) $count;
        }
        if (is_float($count)) {
            return (int) $count;
        }
        return 0;
    }

    /**
     * Query media items by smart-collection rules.
     *
     * Applies one or more rule descriptors (type + value) against the media_items
     * table using the SQL clause builders in {@see SmartRuleVocabulary}.
     * Combines all rules with AND logic. Optionally scoped to a single library.
     *
     * @param array<array{type: string, value: mixed}> $rules     List of rule descriptors
     * @param array<string, mixed>                    $params    Optional params (sort, order, limit, offset)
     * @param string|null                             $libraryId Optional library UUID scope
     *
     * @return array{items: list<array<string, mixed>>, total: int, limit: int, offset: int}
     */
    public function queryWithSmartRules(array $rules, array $params = [], ?string $libraryId = null): array
    {
        if ($rules === []) {
            return ['items' => [], 'total' => 0, 'limit' => 50, 'offset' => 0];
        }

        $wheres = ['1=1'];
        $bindings = [];
        // Aggregate predicates (rating_range) may not join the WHERE list —
        // MySQL rejects aggregates there (error 1111). They travel under
        // their own keys and are appended after GROUP BY (R-SERVER-19).
        $havings = [];
        $havingBindings = [];
        $needsRatingJoin = false;

        foreach ($rules as $rule) {
            $type = isset($rule['type']) && is_string($rule['type']) ? $rule['type'] : '';
            if ($type === '') {
                continue;
            }

            if (!isset(SmartRuleVocabulary::RULES[$type])) {
                continue;
            }

            $ruleParams = ['value' => $rule['value'] ?? null];
            $result = (SmartRuleVocabulary::RULES[$type])($ruleParams);

            foreach ($result['wheres'] as $where) {
                $wheres[] = $where;
            }
            foreach ($result['bindings'] as $binding) {
                $bindings[] = $binding;
            }
            foreach ($result['havings'] ?? [] as $having) {
                $havings[] = $having;
            }
            foreach ($result['havingBindings'] ?? [] as $havingBinding) {
                $havingBindings[] = $havingBinding;
            }

            if (isset($result['needsRatingJoin']) && $result['needsRatingJoin'] === true) {
                $needsRatingJoin = true;
            }
        }

        if ($libraryId !== null) {
            $wheres[] = 'library_id = ?';
            $bindings[] = $libraryId;
        }

        $baseWhere = implode(' AND ', $wheres);

        $sortRaw = isset($params['sort']) && is_scalar($params['sort']) ? (string) $params['sort'] : 'name';
        $orderRaw = isset($params['order']) && is_scalar($params['order']) ? (string) $params['order'] : 'asc';
        $sort = $this->normalizeSortField($sortRaw);
        $order = $this->normalizeSortOrder($orderRaw);
        $limit = $this->normalizeLimit($params['limit'] ?? 50);
        $offset = $this->normalizeOffset($params['offset'] ?? 0);
        $orderClause = $this->buildOrderClause($sort, $order);

        if ($needsRatingJoin) {
            $ratingJoin = 'LEFT JOIN metadata_ratings r ON r.media_item_id = media_items.id';
            $havingClause = $havings === [] ? '' : ' HAVING ' . implode(' AND ', $havings);

            if ($havingClause === '') {
                $countSql = "SELECT COUNT(DISTINCT media_items.id) as count"
                    . " FROM media_items {$ratingJoin} WHERE {$baseWhere}";
                $countResult = $this->db->query($countSql, $bindings);
            } else {
                // The aggregate predicate collapses the joined rows per item —
                // the honest count is the number of GROUP BY survivors, so it
                // runs over the same grouped shape the select does (COUNT over
                // a derived table; COUNT(DISTINCT) could not carry a HAVING).
                $countSql = "SELECT COUNT(*) as count FROM (SELECT media_items.id"
                    . " FROM media_items {$ratingJoin} WHERE {$baseWhere}"
                    . " GROUP BY media_items.id{$havingClause}) AS rating_matched";
                $countResult = $this->db->query($countSql, array_merge($bindings, $havingBindings));
            }
            $total = $this->extractCount($countResult);

            // Rating sort: ORDER BY average numeric score from metadata_ratings.
            if ($sort === 'rating_sort') {
                $orderClause = 'avg_rating DESC, ' . self::titleOrder('desc');
            }

            // `media_items.id ASC` — QUALIFIED, not the bare `id` of the
            // single-table exemplar: this arm joins metadata_ratings r, whose own
            // `id` PK would make a bare reference ambiguous (MySQL 1052). The
            // GROUP BY already collapses to one row per media_items.id, so the
            // tail is a legal TOTAL-order key ({@see getAllByType()} law,
            // M-SERVER-08).
            // HAVING rides immediately after GROUP BY, its bindings after the
            // WHERE bindings and before the paging pair (SQL clause order is
            // the binding order — R-SERVER-19).
            $selectSql = "SELECT media_items.*, AVG(r.score) AS avg_rating"
                . " FROM media_items {$ratingJoin} WHERE {$baseWhere}"
                . " GROUP BY media_items.id" . $havingClause
                . " ORDER BY {$orderClause}, media_items.id ASC LIMIT ? OFFSET ?";
            $fetchBindings = array_merge($bindings, $havingBindings, [$limit, $offset]);
            $results = $this->db->query($selectSql, $fetchBindings);
        } else {
            $countSql = 'SELECT COUNT(*) as count FROM media_items WHERE ' . $baseWhere;
            $countResult = $this->db->query($countSql, $bindings);
            $total = $this->extractCount($countResult);

            // Same TOTAL-walk tail as {@see query()}; single-table FROM here.
            $selectSql = 'SELECT * FROM media_items WHERE ' . $baseWhere
                . " ORDER BY {$orderClause}, id ASC LIMIT ? OFFSET ?";
            $fetchBindings = array_merge($bindings, [$limit, $offset]);
            $results = $this->db->query($selectSql, $fetchBindings);
        }

        return [
            'items' => $this->hydrateRows($results),
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
        ];
    }

    /**
     * Generates a v4 UUID for media item and stream identifiers.
     *
     * @return string A formatted UUID string (xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx)
     */
    private function generateUuid(): string
    {
        return Uuid::v4();
    }

    /**
     * Filter items by profile tag restrictions (P5-S2).
     *
     * Checks the current profile's tag restrictions from profile_tags table:
     * - Blocked tags: items containing any blocked tag are excluded
     * - Allowed tags: if an allow-list exists, only items with at least one
     *   allowed tag are included (after blocked tag filtering)
     *
     * Tags are read from the item's tags_json column (JSON array of strings).
     *
     * @param list<array<string, mixed>> $items Hydrated media items to filter.
     *
     * @return list<array<string, mixed>> Filtered items.
     */
    private function doFilterItemsByTags(array $items): array
    {
        $profileId = RequestContext::getProfileId();
        if ($profileId === null) {
            return $items;
        }

        // Get blocked and allowed tags for this profile
        /** @var array<array<string, mixed>> $blockedRows */
        $blockedRows = $this->db->query(
            'SELECT tag FROM profile_tags WHERE profile_id = ? AND tag_type = ?',
            [$profileId, 'blocked'],
        );

        /** @var array<array<string, mixed>> $allowedRows */
        $allowedRows = $this->db->query(
            'SELECT tag FROM profile_tags WHERE profile_id = ? AND tag_type = ?',
            [$profileId, 'allowed'],
        );

        // Build tag arrays
        $blockedTags = [];
        if (is_array($blockedRows)) {
            foreach ($blockedRows as $row) {
                if (is_array($row) && isset($row['tag']) && is_string($row['tag'])) {
                    $blockedTags[] = $row['tag'];
                }
            }
        }

        $allowedTags = [];
        if (is_array($allowedRows)) {
            foreach ($allowedRows as $row) {
                if (is_array($row) && isset($row['tag']) && is_string($row['tag'])) {
                    $allowedTags[] = $row['tag'];
                }
            }
        }

        // No restrictions at all
        if ($blockedTags === [] && $allowedTags === []) {
            return $items;
        }

        // Filter items
        $filtered = [];
        foreach ($items as $item) {
            if (!$this->itemMatchesTagRestrictions($item, $blockedTags, $allowedTags)) {
                continue;
            }
            $filtered[] = $item;
        }

        /** @var list<array<string, mixed>> */
        return $filtered;
    }

    /**
     * Filter a list of items by the current profile's tag restrictions (P5-S2).
     *
     * Public wrapper around {@see self::filterItemsByTags()} so callers
     * (controllers, other services) can apply tag filtering to arbitrary
     * item sets without duplicating the restriction logic.
     *
     * @param list<array<string, mixed>> $items Hydrated media items to filter.
     *
     * @return list<array<string, mixed>> Filtered items.
     */
    public function filterItemsByTags(array $items): array
    {
        return $this->doFilterItemsByTags($items);
    }

    /**
     * Check if a single item matches the tag restrictions.
     *
     * @param array<string, mixed> $item         Media item to check.
     * @param list<string>          $blockedTags  Blocked tags for the profile.
     * @param list<string>          $allowedTags  Allowed tags for the profile.
     *
     * @return bool True if the item passes tag restrictions.
     */
    private function itemMatchesTagRestrictions(array $item, array $blockedTags, array $allowedTags): bool
    {
        // Get tags from the item's metadata_json['tags']
        $metadata = $item['metadata'] ?? null;
        $itemTags = [];

        if (is_array($metadata) && isset($metadata['tags']) && is_array($metadata['tags'])) {
            foreach ($metadata['tags'] as $tag) {
                if (is_string($tag) && $tag !== '') {
                    $itemTags[] = $tag;
                }
            }
        }

        // Check blocked tags first - if item has any blocked tag, it's excluded
        if ($blockedTags !== []) {
            foreach ($itemTags as $itemTag) {
                if (in_array($itemTag, $blockedTags, true)) {
                    return false;
                }
            }
        }

        // If there's an allowed list, item must have at least one allowed tag
        if ($allowedTags !== []) {
            foreach ($itemTags as $itemTag) {
                if (in_array($itemTag, $allowedTags, true)) {
                    return true;
                }
            }
            return false; // Item has no allowed tag
        }

        return true;
    }
}
