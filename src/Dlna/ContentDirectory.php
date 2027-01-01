<?php

/**
 * Phlix media server component: Dlna.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Dlna;

use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Media\Library\ItemRepository;

/**
 * Content Directory Service for DLNA/UPnP Media Servers.
 *
 * Implements the UPnP ContentDirectory:1 service specification for browsing
 * and searching media content. Handles Browse and Search actions, generates
 * DIDL-Lite XML responses, and manages object hierarchy (containers and items).
 *
 * The Content Directory service exposes media items organized in a tree structure
 * rooted at object ID "0". Items can be containers (albums, folders) or individual
 * media items (songs, videos, images). All content is returned in DIDL-Lite format.
 *
 * @since 0.12.0 Replaced stub library data with LibraryBridge integration
 * @see UPnP ContentDirectory:1 Service Specification
 * @see DIDL-Lite Format For metadata XML structure
 */
class ContentDirectory
{
    /** Upper bound on pages (of LibraryBridge::MAX_PAGE_ROWS) a Search will scan. */
    private const SEARCH_MAX_PAGES = 50;

    /**
     * The page a `RequestedCount` of 0 is answered with (devices-013).
     *
     * UPnP reads 0 as "as many as you can", which is NOT "every row you own".
     * The SQL path already answered it with one {@see LibraryBridge::MAX_PAGE_ROWS}
     * page and the docblocks here said so, but the in-PHP windowing sites
     * translated 0 into `array_slice()`'s NULL length — no limit at all — so a
     * single Browse over a container larger than a page, or a Search whose
     * matches fill the 50-page scan bound, forced the worker to build the whole
     * set as one DIDL-LITE string in memory. One amplification vector, and it
     * was renderer-controlled.
     *
     * A client that wants the rest walks `StartingIndex`; `TotalMatches` keeps
     * reporting the container's real size so it can tell the difference.
     */
    private const BROWSE_PAGE_CAP = LibraryBridge::MAX_PAGE_ROWS;

    /** Root object ID for the content directory hierarchy */
    public const OBJECT_ID_ROOT = '0';

    /** Music library container ID */
    public const OBJECT_ID_MUSIC = '1';

    /** Artists container ID */
    public const OBJECT_ID_ARTISTS = '2';

    /** Albums container ID */
    public const OBJECT_ID_ALBUMS = '3';

    /** Tracks container ID */
    public const OBJECT_ID_TRACKS = '4';

    /** Result format constant for XML output */
    public const RESULT_FORMAT_XML = 'xml';

    /** Result format constant for object/array output */
    public const RESULT_FORMAT_OBJECT = 'object';

    /** Sort criteria for alphabetical sorting */
    public const SORT_CRITIERIA_ALPHABETICAL = '*';

    /** Sort criteria for date-based sorting */
    public const SORT_CRITIERIA_DATE = 'dc:date';

    /** Sort criteria for title sorting */
    public const SORT_CRITIERIA_TITLE = 'dc:title';

    /** @var LibraryBridge Bridge to media library for real data */
    private ?LibraryBridge $libraryBridge = null;

    /** @var ItemRepository Item repository for media item data access (fallback) */
    private ItemRepository $itemRepository;

    /** @var StructuredLogger Logger instance for debugging and diagnostics */
    private StructuredLogger $logger;

    /**
     * Hard bound of the resolved-object cache (devices-031).
     *
     * The cache used to be write-only-growing: every `resolveObjectId()` miss
     * appended and NOTHING ever removed an entry, so a long-lived Browse
     * session over a large library retained one hydrated row per object seen,
     * unbounded, for the lifetime of the worker. 512 rows is comfortably more
     * than one DIDL page (MAX_PAGE_ROWS-class browsing) re-resolves in quick
     * succession, so the bound costs no fetched rows in practice while ending
     * the unbounded growth.
     */
    public const OBJECT_CACHE_MAX = 512;

    /** @var array<string, array<string, mixed>> LRU cache of resolved object IDs to items (bounded by OBJECT_CACHE_MAX) */
    private array $objectCache = [];

    /** @var int Number of entries evicted from the object cache to honor its bound — observable per devices-031 */
    private int $objectCacheEvictions = 0;

    /** @var int Current browse flag (0=BrowseMetadata, 1=BrowseDirectChildren) */
    private int $browseFlag = 1;

    /** @var int Total number of matching items for current browse/search */
    private int $totalMatches = 0;

    /** @var int System update ID - increments when content changes */
    private int $systemUpdateId = 1;

    /**
     * @param ItemRepository $itemRepository Item repository for fallback access
     * @param StructuredLogger|null $logger Optional logger
     *
     * @since 0.12.0 Item repository is now secondary to LibraryBridge
     */
    public function __construct(ItemRepository $itemRepository, ?StructuredLogger $logger = null)
    {
        $this->itemRepository = $itemRepository;
        $this->logger = $logger ?? $this->createDefaultLogger();
    }

    /**
     * Set the LibraryBridge for real library data access.
     *
     * When a LibraryBridge is set, the ContentDirectory will use it to fetch
     * real media items instead of the stub data.
     *
     * @param LibraryBridge $bridge The library bridge instance
     * @return void
     *
     * @since 0.12.0
     */
    public function setLibraryBridge(LibraryBridge $bridge): void
    {
        $this->libraryBridge = $bridge;
    }

    /**
     * Check if LibraryBridge is available.
     *
     * @return bool True if LibraryBridge is set
     *
     * @since 0.12.0
     */
    public function hasLibraryBridge(): bool
    {
        return $this->libraryBridge !== null;
    }

    /**
     * The shared DLNA-channel logger — not a private one in a temp directory.
     *
     * The old body `mkdir()`ed a `sys_get_temp_dir()/phlix_dlna_<uniqid>`
     * directory on every construction and pointed a private `StructuredLogger`
     * at a log file inside it — a per-instance leak that survived for the life
     * of the worker. `LoggerFactory::get()` returns one cached instance per
     * channel, so the whole family shares a single logger.
     *
     * @return StructuredLogger The shared DLNA channel logger, routed by
     *         `config/logger.php` to `.logs/app.log` and `.logs/error.log` —
     *         an install-dir destination that creates no directory.
     */
    private function createDefaultLogger(): StructuredLogger
    {
        return LoggerFactory::get(LogChannels::DLNA);
    }

    /**
     * Handle Browse request.
     *
     * @param string $objectId The object ID to browse
     * @param string $browseFlag BrowseMetadata or BrowseDirectChildren
     * @param string $filter Comma-separated list of properties to return
     * @param int $startingIndex Starting index for results
     * @param int $requestedCount Number of results to return; 0 ("as many as
     *        you can") is answered with one page of {@see self::BROWSE_PAGE_CAP},
     *        never the whole container (devices-013).
     * @param string $sortCriteria Sort order
     * @return array<string, mixed> Result containing Result, NumberReturned, TotalMatches, UpdateID
     */
    public function browse(
        string $objectId,
        string $browseFlag = 'BrowseDirectChildren',
        string $filter = '*',
        int $startingIndex = 0,
        int $requestedCount = 0,
        string $sortCriteria = ''
    ): array {
        $this->logger->debug('Browse request', [
            'object_id' => $objectId,
            'browse_flag' => $browseFlag,
            'starting_index' => $startingIndex,
            'requested_count' => $requestedCount,
        ]);

        $this->browseFlag = $browseFlag === 'BrowseMetadata' ? 0 : 1;

        if ($objectId === self::OBJECT_ID_ROOT || $objectId === '') {
            $objectId = self::OBJECT_ID_ROOT;
            return $this->browseRoot($filter, $startingIndex, $requestedCount, $sortCriteria);
        }

        // Check if it's a container or item
        $item = $this->resolveObjectId($objectId);

        if ($item === null) {
            return $this->createErrorResult(701, 'No such object');
        }

        if ($this->browseFlag === 0) {
            // Browse Metadata
            return $this->browseMetadata($objectId, $item, $filter);
        }

        // Browse Direct Children
        return $this->browseChildren($objectId, $filter, $startingIndex, $requestedCount, $sortCriteria);
    }

    /**
     * Handle Search request.
     *
     * @param string $containerId The container to search in (0 for root)
     * @param string $searchCriteria The search criteria (UPnP Search syntax)
     * @param string $filter Properties to return
     * @param int $startingIndex Starting index
     * @param int $requestedCount Number of results
     * @param string $sortCriteria Sort order
     * @return array<string, mixed> Search result
     */
    public function search(
        string $containerId,
        string $searchCriteria,
        string $filter = '*',
        int $startingIndex = 0,
        int $requestedCount = 0,
        string $sortCriteria = ''
    ): array {
        $this->logger->debug('Search request', [
            'container_id' => $containerId,
            'search_criteria' => $searchCriteria,
            'starting_index' => $startingIndex,
        ]);

        // UPnP Search capabilities - simplified implementation
        // Real implementation would parse UPnP Search Expression syntax

        if (empty($searchCriteria) || $searchCriteria === '*') {
            // Return all items
            return $this->browse(
                $containerId,
                'BrowseDirectChildren',
                $filter,
                $startingIndex,
                $requestedCount,
                $sortCriteria
            );
        }

        // Parse simple search criteria
        $parsedSearch = $this->parseSearchCriteria($searchCriteria);

        if ($parsedSearch === null) {
            return $this->createErrorResult(800, 'Unsupported or invalid search criteria');
        }

        // Perform search based on parsed criteria
        $items = $this->performSearch($containerId, $parsedSearch);

        // Same window rules as browse: the matched set is fully in memory, so
        // the sort is global and applied BEFORE the window is taken.
        if ($sortCriteria !== '') {
            $items = $this->sortItems($items, $sortCriteria);
        }

        $this->totalMatches = count($items);

        // Apply pagination — a 0 request is one capped page, not the whole
        // matched set (devices-013): the haystack can be 50 pages deep.
        $resultItems = array_slice($items, $startingIndex, $this->pageLength($requestedCount));

        // Generate DIDL
        $didl = $this->generateDidl($resultItems);

        return [
            'Result' => $didl,
            'NumberReturned' => count($resultItems),
            'TotalMatches' => $this->totalMatches,
            'UpdateID' => $this->systemUpdateId,
        ];
    }

    /**
     * Browse the root container.
     *
     * @return array<string, mixed>
     */
    private function browseRoot(string $filter, int $startingIndex, int $requestedCount, string $sortCriteria): array
    {
        // Prefer the real library. `browseRoot()` used to IGNORE the
        // LibraryBridge entirely and always return the hardcoded music-only
        // list below — with child_count hardcoded to 0 — so
        // LibraryBridge::getRootContainers() had ZERO callers and a TV browsing
        // this server saw four permanently empty music folders. On production
        // that meant 10 719 movies and 434 series were invisible while
        // "Music/Artists/Albums/Tracks" showed nothing.
        if ($this->libraryBridge !== null) {
            $libraries = $this->libraryBridge->getRootContainers();

            $this->totalMatches = count($libraries);
            $resultItems = array_slice($libraries, $startingIndex, $this->pageLength($requestedCount));

            return [
                'Result' => $this->generateDidl($resultItems),
                'NumberReturned' => count($resultItems),
                'TotalMatches' => $this->totalMatches,
                'UpdateID' => $this->systemUpdateId,
            ];
        }

        // Fallback for a bridge-less ContentDirectory (tests, and any caller
        // that builds one directly). Kept so behaviour is unchanged there.
        $libraries = [
            [
                'id' => self::OBJECT_ID_MUSIC,
                'parent_id' => self::OBJECT_ID_ROOT,
                'name' => 'Music',
                'type' => 'container',
                'class' => 'object.container',
                'child_count' => 0,
            ],
            [
                'id' => self::OBJECT_ID_ARTISTS,
                'parent_id' => self::OBJECT_ID_ROOT,
                'name' => 'Artists',
                'type' => 'container',
                'class' => 'object.container',
                'child_count' => 0,
            ],
            [
                'id' => self::OBJECT_ID_ALBUMS,
                'parent_id' => self::OBJECT_ID_ROOT,
                'name' => 'Albums',
                'type' => 'container',
                'class' => 'object.container',
                'child_count' => 0,
            ],
            [
                'id' => self::OBJECT_ID_TRACKS,
                'parent_id' => self::OBJECT_ID_ROOT,
                'name' => 'Tracks',
                'type' => 'container',
                'class' => 'object.container',
                'child_count' => 0,
            ],
        ];

        $this->totalMatches = count($libraries);

        // Apply pagination
        $resultItems = array_slice($libraries, $startingIndex, $this->pageLength($requestedCount));

        $didl = $this->generateDidl($resultItems);

        return [
            'Result' => $didl,
            'NumberReturned' => count($resultItems),
            'TotalMatches' => $this->totalMatches,
            'UpdateID' => $this->systemUpdateId,
        ];
    }

    /**
     * Browse metadata for a specific object.
     *
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function browseMetadata(string $objectId, array $item, string $filter): array
    {
        $didl = $this->generateDidl([$item], true);

        return [
            'Result' => $didl,
            'NumberReturned' => 1,
            'TotalMatches' => 1,
            'UpdateID' => $this->systemUpdateId,
        ];
    }

    /**
     * Browse direct children of a container.
     *
     * ⚠ **`StartingIndex` is resolved in SQL, not by slicing here (S147).** This
     * method used to fetch the container's children, count THAT list into
     * `TotalMatches`, and `array_slice()` it — but the list it was slicing was
     * already truncated upstream (`getAllByType()`'s `LIMIT 100`, or the music
     * reader's row cap), so every `StartingIndex` past the truncation point
     * returned an empty page while `TotalMatches` still advertised the whole
     * container. `getChildren()` now asks for exactly the requested window and
     * `TotalMatches` comes from a separate COUNT that shares the listing's
     * predicate, so the two agree at every index.
     *
     * ## What `SortCriteria` is and is NOT guaranteed to do
     *
     * Measured, not assumed — an earlier revision of this docblock claimed the
     * sort behaviour was unchanged by S147 and that was **false for containers
     * smaller than the old truncation bound**. Master's order was sort → slice,
     * so for a container that fitted inside the pre-S147 fetch the WHOLE
     * container was sorted before the window was taken; the first revision of
     * S147 took the window first and sorted only that page, which on a 20-child
     * Video root with `RequestedCount 5` and `-dc:title` returned the five
     * alphabetically LOWEST titles reversed instead of the five highest.
     *
     * What holds now:
     *
     *  - **Container of at most {@see LibraryBridge::MAX_PAGE_ROWS} children:**
     *    the sort is GLOBAL. Every child is fetched, sorted, and only then
     *    windowed, so the criteria decides *which* rows the page contains. That
     *    is master's semantics restored, and it holds for a strictly wider set of
     *    containers than master ever managed — master sorted a list already cut
     *    at `getAllByType()`'s `LIMIT 100` **per type**, so a 150-movie root was
     *    sorted with 50 movies missing.
     *  - **Container larger than that:** the sort applies WITHIN the returned
     *    page only, and `StartingIndex` still selects the rows in the listing's
     *    own order. Making it global there means carrying the sort key into every
     *    listing's `ORDER BY` **and** merging across a category's
     *    {@see LibraryBridge::CATEGORY_TYPES} members, because a root is the
     *    CONCATENATION of its types — sorting each type's SQL and concatenating
     *    yields movies-desc-then-series-desc, which is not a globally sorted page.
     *    That is a distinct piece of work; it is not folded in here, and no
     *    renderer this server has been driven by sends a `SortCriteria` at all.
     *
     * ⚠ Cost, stated rather than hidden: a sorted browse of a container LARGER
     * than one page resolves the data layer twice — once to learn it does not
     * fit, once for the real window. Only that combination pays it; the unsorted
     * path (every browse this server has actually served) resolves once, which is
     * itself a halving of what it cost before this round.
     *
     * @return array<string, mixed>
     */
    private function browseChildren(
        string $objectId,
        string $filter,
        int $startingIndex,
        int $requestedCount,
        string $sortCriteria
    ): array {
        $startingIndex = max(0, $startingIndex);

        if ($sortCriteria === '') {
            // One window, one count, one categoryTypeCounts() — see childPage().
            $page = $this->childPage($objectId, $startingIndex, $requestedCount);

            return $this->childrenResult($page['items'], $page['total']);
        }

        // Sorted: take the whole container FIRST when it fits in one page, so the
        // criteria selects which rows the window contains rather than merely how
        // the window is arranged.
        $whole = $this->childPage($objectId, 0, LibraryBridge::MAX_PAGE_ROWS);
        if ($whole['total'] <= LibraryBridge::MAX_PAGE_ROWS) {
            $sorted = $this->sortItems($whole['items'], $sortCriteria);

            return $this->childrenResult(
                array_slice($sorted, $startingIndex, $this->pageLength($requestedCount)),
                $whole['total']
            );
        }

        // Past one page a global sort is not expressible here (see the docblock).
        // The container stays PAGEABLE, which matters more: sorting the page is a
        // residual wrong, returning empty pages past row 2,000 is the S97 defect.
        $page = $this->childPage($objectId, $startingIndex, $requestedCount);

        return $this->childrenResult($this->sortItems($page['items'], $sortCriteria), $page['total']);
    }

    /**
     * One page of a container together with the container's TOTAL, resolved in a
     * single pass over the data layer.
     *
     * @param string $objectId The container to page.
     * @param int $startingIndex DLNA `StartingIndex`.
     * @param int $requestedCount DLNA `RequestedCount`; 0 means "as many as you
     *        can", answered with {@see LibraryBridge::MAX_PAGE_ROWS}.
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    private function childPage(string $objectId, int $startingIndex, int $requestedCount): array
    {
        if ($this->libraryBridge !== null) {
            // The object's type is handed over rather than re-discovered:
            // `browse()` has ALREADY resolved and cached this row in order to
            // choose BrowseMetadata vs BrowseDirectChildren.
            $resolved = $this->resolveObjectId($objectId);
            $resolvedType = is_string($resolved['type'] ?? null) ? $resolved['type'] : null;

            return $this->libraryBridge->browsePage(
                $objectId,
                $resolvedType,
                max(0, $startingIndex),
                $requestedCount > 0 ? $requestedCount : LibraryBridge::MAX_PAGE_ROWS
            );
        }

        return [
            'items' => $this->getChildren($objectId, $startingIndex, $requestedCount),
            'total' => $this->bridgelessChildCount($objectId),
        ];
    }

    /**
     * The `Browse` envelope, so the two windowing branches above cannot drift
     * apart on what they report.
     *
     * @param array<int, array<string, mixed>> $items The page being returned.
     * @param int $total The container's total child count.
     * @return array<string, mixed>
     */
    private function childrenResult(array $items, int $total): array
    {
        $this->totalMatches = $total;

        return [
            'Result' => $this->generateDidl($items),
            'NumberReturned' => count($items),
            'TotalMatches' => $total,
            'UpdateID' => $this->systemUpdateId,
        ];
    }

    /**
     * Get children of a container.
     *
     * @param string $objectId The container to list.
     * @param int $startingIndex DLNA `StartingIndex`.
     * @param int $requestedCount DLNA `RequestedCount`; 0 means "as many as you
     *        can", which the bridge answers with {@see LibraryBridge::MAX_PAGE_ROWS}.
     * @return array<int, array<string, mixed>>
     */
    private function getChildren(string $objectId, int $startingIndex = 0, int $requestedCount = 0): array
    {
        // Use LibraryBridge if available for real data.
        //
        // The object's type is handed over rather than re-discovered. `browse()`
        // has ALREADY called resolveObjectId() for this same id before reaching
        // here (that is how it decides between BrowseMetadata and
        // BrowseDirectChildren) and cached the row, so this call is free — while
        // inside the bridge it saves a `findById()` on every single drill-down,
        // including the `series`/`season` ones that go on to use `parent_id`.
        if ($this->libraryBridge !== null) {
            $resolved = $this->resolveObjectId($objectId);
            $resolvedType = is_string($resolved['type'] ?? null) ? $resolved['type'] : null;

            return $this->libraryBridge->getContainerChildren(
                $objectId,
                $resolvedType,
                max(0, $startingIndex),
                $requestedCount > 0 ? $requestedCount : LibraryBridge::MAX_PAGE_ROWS
            );
        }

        // NOTE: two placeholder branches used to sit here, dispatching to
        // getLibraryItems()/getLibraryItemsById(). Both returned `[]`
        // unconditionally, their own comments saying they would be replaced
        // "when LibraryBridge is properly integrated" — which it now is (the
        // branch above). They are deleted rather than kept, because dead code
        // that LOOKS functional is exactly what makes this subsystem hard to
        // reason about: getLibraryItems() also carried a stale
        // `'images' => 'image'` mapping, against a media_items ENUM that has no
        // `image` member and calls it `photo`, and computed that value only to
        // discard it. Bridge-less callers now fall through to real container
        // resolution below.

        // Handle item-based containers. This is the BRIDGE-LESS path only —
        // tests and any caller that builds a ContentDirectory directly — and it
        // keeps the in-PHP window because there is no paging primitive behind it
        // and nothing here is production-scale. Behaviour is byte-identical to
        // what browseChildren() used to do for it.
        $children = $this->bridgelessChildren($objectId);

        return array_slice($children, max(0, $startingIndex), $this->pageLength($requestedCount));
    }

    /**
     * The slice length a `RequestedCount` answers with on an in-PHP window.
     *
     * 0 ("as many as you can") is one {@see self::BROWSE_PAGE_CAP} page — the
     * same answer the SQL path already gives (LibraryBridge clamps its own
     * limit to `[1, MAX_PAGE_ROWS]`), so Browse and Search now share one
     * bounded posture and no caller reaches the unbounded `array_slice()`
     * NULL length (devices-013). A positive request is capped identically:
     * a renderer asking for a million rows gets one page and walks
     * `StartingIndex` for the rest, exactly as the bridge path has always
     * answered it.
     */
    private function pageLength(int $requestedCount): int
    {
        return $requestedCount > 0
            ? min($requestedCount, self::BROWSE_PAGE_CAP)
            : self::BROWSE_PAGE_CAP;
    }

    /**
     * Children of a container when NO {@see LibraryBridge} is wired.
     *
     * @return array<int, array<string, mixed>>
     */
    private function bridgelessChildren(string $objectId): array
    {
        $parentId = $this->bridgelessParentId($objectId);

        return $parentId === null ? [] : $this->itemRepository->findByParent($parentId);
    }

    /**
     * `TotalMatches` for the bridge-less path — a COUNT, not the length of a
     * second copy of the list.
     *
     * This used to be `count($this->bridgelessChildren($objectId))`, which
     * materialised the whole (unbounded) child list a second time purely to
     * measure it, immediately after `getChildren()` had already built it. It
     * shares `bridgelessChildren()`'s predicate exactly — same container guard,
     * same `parent_id` — so the promise and the deliverable still agree.
     */
    private function bridgelessChildCount(string $objectId): int
    {
        $parentId = $this->bridgelessParentId($objectId);

        return $parentId === null ? 0 : $this->itemRepository->countByParent($parentId);
    }

    /**
     * The `parent_id` a bridge-less drill-down reads, or NULL when `$objectId` is
     * not a container at all.
     *
     * One definition so the listing and the count above cannot diverge.
     */
    private function bridgelessParentId(string $objectId): ?string
    {
        $item = $this->resolveObjectId($objectId);
        if ($item === null || ($item['type'] ?? '') !== 'container') {
            return null;
        }

        $parentId = $item['id'] ?? '';

        return is_string($parentId) ? $parentId : '';
    }

    /**
     * Resolve object ID to an item.
     *
     * @return array<string, mixed>|null
     */
    private function resolveObjectId(string $objectId): ?array
    {
        // Check cache first. A hit re-appends the entry so PHP's insertion
        // order tracks recency and array_key_first() is always the
        // least-recently-used key (devices-031 LRU).
        if (isset($this->objectCache[$objectId])) {
            $cached = $this->objectCache[$objectId];
            unset($this->objectCache[$objectId]);
            $this->objectCache[$objectId] = $cached;

            return $cached;
        }

        // Use LibraryBridge if available
        if ($this->libraryBridge !== null) {
            $item = $this->libraryBridge->getMediaObject($objectId);
            if ($item !== null) {
                $this->cacheObject($objectId, $item);
            }
            return $item;
        }

        // Handle special container IDs
        if (strpos($objectId, 'library-') === 0) {
            return [
                'id' => $objectId,
                'parent_id' => '0',
                'name' => ucfirst(substr($objectId, 8)),
                'type' => 'container',
                'class' => 'object.container',
            ];
        }

        // Try to find in database
        $item = $this->itemRepository->findById($objectId);

        if ($item !== null) {
            $this->cacheObject($objectId, $item);
        }

        return $item;
    }

    /**
     * Store one resolved object, enforcing the LRU bound.
     *
     * Re-appends so the newest entry is last, then drops from the head until
     * the cache fits {@see self::OBJECT_CACHE_MAX}. Every dropped entry is
     * counted — {@see self::objectCacheEvictions()} is the observable pin the
     * devices-031 fix requires: an eviction that no one can see is only
     * assumed bounded growth.
     *
     * @param array<string, mixed> $item
     */
    private function cacheObject(string $objectId, array $item): void
    {
        unset($this->objectCache[$objectId]);
        $this->objectCache[$objectId] = $item;

        while (count($this->objectCache) > self::OBJECT_CACHE_MAX) {
            $leastRecentlyUsed = array_key_first($this->objectCache);
            if ($leastRecentlyUsed === null) {
                break;
            }
            unset($this->objectCache[$leastRecentlyUsed]);
            $this->objectCacheEvictions++;
        }
    }

    /**
     * Current number of cached resolved objects.
     */
    public function objectCacheSize(): int
    {
        return count($this->objectCache);
    }

    /**
     * How many entries the bounded cache has evicted so far.
     */
    public function objectCacheEvictions(): int
    {
        return $this->objectCacheEvictions;
    }

    /**
     * Parse UPnP Search criteria.
     * Simplified implementation for common cases.
     *
     * @return array{property: string, op: string, value: mixed}|null
     */
    private function parseSearchCriteria(string $criteria): ?array
    {
        // Handle property comparisons
        // Format: property op "value" or property op value

        // Check for common patterns
        if (
            preg_match(
                '/^(dc:title|dc:creator|upnp:artist|upnp:album)\s+contains\s+["\'](.+)["\']$/i',
                $criteria,
                $matches
            )
        ) {
            return [
                'property' => strtolower($matches[1]),
                'op' => 'contains',
                'value' => $matches[2],
            ];
        }

        if (
            preg_match(
                '/^(dc:title|dc:creator|upnp:artist|upnp:album)\s+exists\s+["\'](.+)["\']$/i',
                $criteria,
                $matches
            )
        ) {
            return [
                'property' => strtolower($matches[1]),
                'op' => 'exists',
                'value' => $matches[2] === 'true',
            ];
        }

        // Unsupported or complex criteria
        return null;
    }

    /**
     * Perform search based on parsed criteria.
     *
     * @param array<string, mixed> $criteria
     * @return array<int, array<string, mixed>>
     */
    private function performSearch(string $containerId, array $criteria): array
    {
        // Bounded page-loop: walk the container one MAX_PAGE_ROWS page at a
        // time so rows beyond the first page are searched (a single
        // getChildren() call silently capped the haystack), stopping at the
        // container's reported total or SEARCH_MAX_PAGES, whichever is first.
        // TotalMatches is then the count of matches actually found.
        $filtered = [];
        $offset = 0;

        for ($page = 0; $page < self::SEARCH_MAX_PAGES; $page++) {
            $chunk = $this->childPage($containerId, $offset, LibraryBridge::MAX_PAGE_ROWS);

            foreach ($chunk['items'] as $item) {
                if ($this->itemMatchesCriteria($item, $criteria)) {
                    $filtered[] = $item;
                }
            }

            $offset += LibraryBridge::MAX_PAGE_ROWS;
            if ($chunk['items'] === [] || $offset >= $chunk['total']) {
                break;
            }

            // Cap reached with rows still unscanned: the search is bounded on
            // purpose (memory/latency), so TotalMatches can undercount. Say so.
            if ($page === self::SEARCH_MAX_PAGES - 1) {
                $this->logger->warning('DLNA search truncated at the scan cap; TotalMatches may undercount', [
                    'container_id' => $containerId,
                    'rows_scanned' => $offset,
                    'container_total' => $chunk['total'],
                    'max_pages' => self::SEARCH_MAX_PAGES,
                ]);
            }
        }

        return $filtered;
    }

    /**
     * Check if an item matches search criteria.
     *
     * @param array<string, mixed> $item
     * @param array<string, mixed> $criteria
     */
    private function itemMatchesCriteria(array $item, array $criteria): bool
    {
        $property = is_string($criteria['property'] ?? null) ? $criteria['property'] : '';
        $op = is_string($criteria['op'] ?? null) ? $criteria['op'] : '';
        $value = $criteria['value'] ?? '';

        $rawValue = match ($property) {
            'dc:title' => $item['name'] ?? '',
            'dc:creator' => $item['creator'] ?? '',
            'upnp:artist' => $item['artist'] ?? '',
            'upnp:album' => $item['album'] ?? '',
            default => '',
        };
        $itemValue = is_scalar($rawValue) ? (string) $rawValue : '';
        $valueStr = is_scalar($value) ? (string) $value : '';

        return match ($op) {
            'contains' => stripos($itemValue, $valueStr) !== false,
            'exists' => !empty($itemValue) === (bool) $value,
            '=' => strcasecmp($itemValue, $valueStr) === 0,
            '!=' => strcasecmp($itemValue, $valueStr) !== 0,
            default => true,
        };
    }

    /**
     * Sort items by sort criteria.
     *
     * @param array<int, array<string, mixed>> $items
     * @return array<int, array<string, mixed>>
     */
    private function sortItems(array $items, string $sortCriteria): array
    {
        $sortField = match (trim($sortCriteria, '+- ')) {
            'dc:title', 'title' => 'name',
            'dc:date', 'date' => 'created_at',
            'dc:creator', 'creator' => 'creator',
            default => 'name',
        };

        $descending = strpos($sortCriteria, '-') === 0;

        usort($items, function (array $a, array $b) use ($sortField, $descending): int {
            $aRaw = $a[$sortField] ?? '';
            $bRaw = $b[$sortField] ?? '';
            $aVal = is_scalar($aRaw) ? $aRaw : '';
            $bVal = is_scalar($bRaw) ? $bRaw : '';

            $result = is_numeric($aVal) && is_numeric($bVal)
                ? $aVal <=> $bVal
                : strcasecmp((string) $aVal, (string) $bVal);

            return $descending ? -$result : $result;
        });

        return $items;
    }

    /**
     * Generate DIDL-Lite XML for items.
     *
     * @param array<int, array<string, mixed>> $items Items to include in DIDL
     * @param bool $includeMeta Whether to include full metadata
     * @return string DIDL-Lite XML string
     */
    public function generateDidl(array $items, bool $includeMeta = false): string
    {
        $didl = '<DIDL-Lite xmlns="urn:schemas-upnp-org:metadata-1-0/DIDL-Lite/" ' .
                'xmlns:dc="http://purl.org/dc/elements/1.1/" ' .
                'xmlns:upnp="urn:schemas-upnp-org:metadata-1-0/upnp/">';

        foreach ($items as $item) {
            $didl .= $this->itemToDidl($item, $includeMeta);
        }

        $didl .= '</DIDL-Lite>';

        return $didl;
    }

    /**
     * Convert a single item to DIDL-Lite XML.
     *
     * @param array<string, mixed> $item
     */
    private function itemToDidl(array $item, bool $includeMeta): string
    {
        $idRaw = $item['id'] ?? $this->generateObjectId();
        $id = htmlspecialchars(is_scalar($idRaw) ? (string) $idRaw : $this->generateObjectId());
        $parentIdRaw = $item['parent_id'] ?? '0';
        $parentId = htmlspecialchars(is_scalar($parentIdRaw) ? (string) $parentIdRaw : '0');
        $nameRaw = $item['name'] ?? 'Unknown';
        $name = htmlspecialchars(is_scalar($nameRaw) ? (string) $nameRaw : 'Unknown');
        $type = is_string($item['type'] ?? null) ? $item['type'] : 'item';

        // Determine UPnP class
        $upnpClass = $this->getUpnpClass($item);

        // DIDL-Lite requires an `object.container…` class to be serialised as a
        // <container> element — emitting one inside <item> is malformed. The
        // node type stays authoritative for explicit container nodes; the class
        // check additionally covers media types that ARE containers by
        // definition (album, artist).
        $isContainer = $type === 'container' || UpnpClassMap::isContainerClass($upnpClass);

        $didl = sprintf(
            '<%s id="%s" parentID="%s" restricted="true">',
            $isContainer ? 'container' : 'item',
            $id,
            $parentId
        );

        $didl .= sprintf('<dc:title>%s</dc:title>', $name);
        $didl .= sprintf('<upnp:class>%s</upnp:class>', htmlspecialchars($upnpClass));

        if ($isContainer) {
            $childCountRaw = $item['child_count'] ?? 0;
            $childCount = is_numeric($childCountRaw) ? (int) $childCountRaw : 0;
            $didl .= sprintf('<upnp:childCount>%d</upnp:childCount>', $childCount);
        }

        // Add common metadata
        if ($includeMeta || $type === 'item') {
            $didl .= $this->addItemMetadata($item);
        }

        $didl .= $isContainer ? '</container>' : '</item>';

        return $didl;
    }

    /**
     * Get the UPnP class for an item.
     *
     * @param array<string, mixed> $item
     */
    private function getUpnpClass(array $item): string
    {
        // An already-resolved class wins. LibraryBridge::itemToCdsObject() sets
        // `class` to a FULL UPnP class, so the old code's
        // `'object.item.videoItem.' . $classStr` treated it as a suffix and
        // emitted `object.item.videoItem.object.item.videoItem.movie` for every
        // bridge-sourced movie — i.e. on the primary browse path. No producer
        // anywhere sets a bare suffix, so that concatenation is gone.
        $classRaw = $item['class'] ?? '';
        if (is_string($classRaw) && str_starts_with($classRaw, 'object.')) {
            return $classRaw;
        }

        $type = is_string($item['type'] ?? null) ? $item['type'] : '';

        return UpnpClassMap::forType($type);
    }

    /**
     * Add item-specific metadata to DIDL.
     *
     * @param array<string, mixed> $item
     */
    private function addItemMetadata(array $item): string
    {
        $metadata = '';

        // Artist
        if (!empty($item['artist']) && is_scalar($item['artist'])) {
            $metadata .= sprintf('<upnp:artist>%s</upnp:artist>', htmlspecialchars((string) $item['artist']));
        }

        // Album
        if (!empty($item['album']) && is_scalar($item['album'])) {
            $metadata .= sprintf('<upnp:album>%s</upnp:album>', htmlspecialchars((string) $item['album']));
        }

        // Genre
        if (!empty($item['genre']) && is_scalar($item['genre'])) {
            $metadata .= sprintf('<upnp:genre>%s</upnp:genre>', htmlspecialchars((string) $item['genre']));
        }

        // Duration — `upnp:duration` is an INTEGER SECONDS value per the UPnP
        // AV service spec (devices-024). This emitter used to write HH:MM:SS,
        // which spec-parsing control points read as a malformed number —
        // while AvTransport meanwhile learned to read the all-digits form the
        // spec defines. Emitter and parser now agree on the spec form.
        $durationSeconds = $this->durationSecondsFor($item);
        if ($durationSeconds > 0) {
            $metadata .= sprintf('<upnp:duration>%d</upnp:duration>', $durationSeconds);
        }

        // Date
        if (!empty($item['date']) && is_scalar($item['date'])) {
            $metadata .= sprintf('<dc:date>%s</dc:date>', htmlspecialchars((string) $item['date']));
        }

        // Resolution
        if (
            !empty($item['width']) && !empty($item['height'])
            && is_numeric($item['width']) && is_numeric($item['height'])
        ) {
            $metadata .= sprintf(
                '<upnp:resolution>%dx%d</upnp:resolution>',
                (int) $item['width'],
                (int) $item['height']
            );
        }

        // Thumbnail/icon
        if (!empty($item['thumbnail']) && is_scalar($item['thumbnail'])) {
            $metadata .= sprintf(
                '<upnp:albumArtURI xmlns:dlna="urn:schemas-dlna-org:metadata-1-0">%s</upnp:albumArtURI>',
                htmlspecialchars((string) $item['thumbnail'])
            );
        }

        // Resource URL for streaming — the authless, allowlist-gated
        // /dlna/stream/{id} route (S52), built by LibraryBridge::getStreamUrl().
        //
        // `res` belongs to the DIDL-Lite DEFAULT namespace
        // (urn:schemas-upnp-org:metadata-1-0/DIDL-Lite/), declared as xmlns= on
        // the <DIDL-Lite> root in generateDidl(). It is NOT a `upnp:` element:
        // only upnp-namespace properties (upnp:class, upnp:album, upnp:artist,
        // upnp:albumArtURI, …) take that prefix, exactly as dc:title takes dc:.
        //
        // Emitting <upnp:res> put the resource in the wrong namespace, so
        // control points did not recognise the element as a resource at all and
        // treated the object as having no playable content.
        //
        // 🚨 THERE IS DELIBERATELY NO `elseif` FALLBACK HERE. Until S53 this
        // block ended with "no LibraryBridge? then emit $item['path']" — the
        // ABSOLUTE FILESYSTEM PATH of the media file, as the resource value. A
        // Browse response is unauthenticated on the allowlisted path, so that
        // published the server's directory layout to anything on the LAN, and it
        // was not even playable: no renderer can open `/srv/media/...`. A
        // bridge-less ContentDirectory serves stub data and has nothing
        // streamable to point at, so the honest answer is NO <res> element.
        // {@see \Phlix\Tests\Unit\Dlna\DlnaResUrlIsRoutableTest} fails if a
        // filesystem path ever reappears in a resource value.
        if ($this->libraryBridge !== null && !empty($item['id'])) {
            $streamUrl = $this->libraryBridge->getStreamUrl($item);
            if ($streamUrl !== '') {
                $protocolInfo = $this->getProtocolInfo($item);
                // devices-024: `DLNA.ORG_OP=01` (byte-range seek) is
                // advertised, yet `<res>` carried neither `size=` nor
                // `duration=`. A renderer cannot build a seek bar or resolve
                // byte-position seeking without them — org.pnosort and
                // range-offset arithmetic are defined against resource size.
                // DIDL-Lite: `size` is bytes, `duration` is milliseconds.
                // Both are emitted only when the row actually carries the
                // value; inventing a length is exactly the guessing this
                // file's protocolInfo table refuses.
                $attributes = sprintf(' protocolInfo="%s"', htmlspecialchars($protocolInfo));

                $sizeBytes = $this->sizeBytesFor($item);
                if ($sizeBytes !== null) {
                    $attributes .= sprintf(' size="%d"', $sizeBytes);
                }

                $durationSeconds = $this->durationSecondsFor($item);
                if ($durationSeconds > 0) {
                    $attributes .= sprintf(' duration="%d"', $durationSeconds * 1000);
                }

                $metadata .= sprintf(
                    '<res%s>%s</res>',
                    $attributes,
                    htmlspecialchars($streamUrl)
                );
            }
        }

        return $metadata;
    }

    /**
     * The item's duration in whole seconds, or 0 when it carries none.
     *
     * Candidate order mirrors the two shapes an item reaches this class in:
     * the bridge path's flattened CDS object carries a top-level int
     * `duration` (already parsed by {@see LibraryBridge::parseDuration()}),
     * while a hydrated raw row carries only `metadata.duration`, which the
     * scanner may have written as int seconds or as an `HH:MM:SS`/`MM:SS`
     * string — both forms are accepted, matching the bridge's own tolerant
     * parse. This is the single source for BOTH the `<upnp:duration>`
     * element (integer seconds, the UPnP AV spec form — devices-024) and the
     * `<res duration=` attribute (milliseconds, the DIDL-Lite form).
     *
     * @param array<string, mixed> $item
     */
    private function durationSecondsFor(array $item): int
    {
        return $this->parseDurationSeconds($item['duration'] ?? null)
            ?? $this->parseDurationSeconds($this->metadataOf($item)['duration'] ?? null)
            ?? 0;
    }

    /**
     * The item's resource size in bytes, or null when it carries none.
     *
     * `media_items` has no size COLUMN — the scanned value lives in
     * `metadata_json` (`file_size`, per the scanners; `size` is also
     * tolerated for hand-built/hydrated arrays). A row without either gets
     * NO `size=` attribute rather than a fabricated one (devices-024).
     *
     * @param array<string, mixed> $item
     */
    private function sizeBytesFor(array $item): ?int
    {
        $candidates = [
            $item['file_size'] ?? null,
            $item['size'] ?? null,
            $this->metadataOf($item)['file_size'] ?? null,
            $this->metadataOf($item)['size'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_int($candidate) && $candidate > 0) {
                return $candidate;
            }

            if (is_string($candidate) && ctype_digit($candidate) && (int) $candidate > 0) {
                return (int) $candidate;
            }
        }

        return null;
    }

    /**
     * The decoded metadata blob of a hydrated row, defensively.
     *
     * @param array<string, mixed> $item
     *
     * @return array<string, mixed>
     */
    private function metadataOf(array $item): array
    {
        $metadata = $item['metadata'] ?? null;

        return is_array($metadata) ? $metadata : [];
    }

    /**
     * One duration value in any of its on-the-wire forms to whole seconds.
     *
     * @param mixed $value int/numeric-string seconds, `HH:MM:SS`, `MM:SS`, or junk.
     *
     * @return int|null null when the value names no duration at all.
     */
    private function parseDurationSeconds(mixed $value): ?int
    {
        if ($value === null || $value === '' || $value === false) {
            return null;
        }

        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (is_float($value)) {
            return $value > 0 ? (int) $value : null;
        }

        if (!is_string($value)) {
            return null;
        }

        if (ctype_digit($value)) {
            $seconds = (int) $value;

            // The `<res duration="">` emitter multiplies seconds by 1000 for
            // milliseconds; an arbitrary-length digit string saturates to
            // PHP_INT_MAX on the cast and overflows that product. Past the
            // multiplication ceiling the value answers as unknown — a
            // silently wrong duration is the same error class as a crash.
            if ($seconds <= 0 || $seconds > intdiv(PHP_INT_MAX, 1000)) {
                return null;
            }

            return $seconds;
        }

        if (preg_match('/^(\d+):(\d{1,2}):(\d{1,2})$/', $value, $parts) === 1) {
            return ((int) $parts[1]) * 3600 + ((int) $parts[2]) * 60 + (int) $parts[3];
        }

        if (preg_match('/^(\d+):(\d{1,2})$/', $value, $parts) === 1) {
            return ((int) $parts[1]) * 60 + (int) $parts[2];
        }

        return null;
    }

    /**
     * Get DLNA protocol info for an item.
     *
     * Delegates to {@see DlnaProtocolInfo}, which resolves the MIME through the
     * ONE {@see DlnaMimeTypes} table the stream route also serves under, so the
     * advertised type and the delivered `Content-Type` cannot drift.
     *
     * This method used to own a four-arm `match` over `$item['type']` that was
     * non-exhaustive over the 13-member `media_items.type` ENUM (`episode`,
     * `track` and `audiobook` all fell to the empty default), carried a dead
     * `'image'` arm (the ENUM member is `photo`), and asserted
     * `DLNA.ORG_PN=AVC_MP4_MP_HD` for every video row regardless of what the
     * container actually held. See that class's docblock for the derivation.
     *
     * @param array<string, mixed> $item
     */
    private function getProtocolInfo(array $item): string
    {
        return DlnaProtocolInfo::forItem($item);
    }

    /**
     * Generate a unique object ID.
     *
     * random_bytes(), not mt_rand(): an mt_rand() stream is steerable via
     * mt_srand() (PHPUnit's executionOrder=random re-seeds it mid-run — the
     * S443 hazard documented in Phlix\Common\Uuid), and reproducible object
     * ids let a Browse request collide with containers another process
     * minted for id-less items.
     */
    private function generateObjectId(): string
    {
        // 6 bytes = 48 bits, same budget as the three 16-bit draws, rendered
        // in the byte-identical 'obj-XXXXXXXX-XXXX' shape.
        $hex = bin2hex(random_bytes(6));

        return 'obj-' . substr($hex, 0, 8) . '-' . substr($hex, 8, 4);
    }

    /**
     * Create an error result.
     *
     * @return array<string, mixed>
     */
    private function createErrorResult(int $code, string $description): array
    {
        $this->logger->warning('ContentDirectory error', [
            'code' => $code,
            'description' => $description,
        ]);

        return [
            'Result' => '',
            'NumberReturned' => 0,
            'TotalMatches' => 0,
            'UpdateID' => $this->systemUpdateId,
            'Error' => ['code' => $code, 'description' => $description],
        ];
    }

    /**
     * Get the system update ID.
     */
    public function getSystemUpdateId(): int
    {
        return $this->systemUpdateId;
    }

    /**
     * Increment the system update ID (call when content changes).
     */
    public function incrementSystemUpdateId(): void
    {
        $this->systemUpdateId++;
    }

    /**
     * Get the SCPD (Service Description) for ContentDirectory service.
     */
    public function getScpdXml(): string
    {
        return '<?xml version="1.0"?>
<scpd xmlns="urn:schemas-upnp-org:service-1-0">
    <specVersion>
        <major>1</major>
        <minor>0</minor>
    </specVersion>
    <actionList>
        <action>
            <name>Browse</name>
            <argumentList>
                <argument>
                    <name>ObjectID</name>
                    <direction>in</direction>
                    <relatedStateVariable>A_ARG_TYPE_ObjectID</relatedStateVariable>
                </argument>
                <argument>
                    <name>BrowseFlag</name>
                    <direction>in</direction>
                    <relatedStateVariable>A_ARG_TYPE_BrowseFlag</relatedStateVariable>
                </argument>
                <argument>
                    <name>Filter</name>
                    <direction>in</direction>
                    <relatedStateVariable>A_ARG_TYPE_Filter</relatedStateVariable>
                </argument>
                <argument>
                    <name>StartingIndex</name>
                    <direction>in</direction>
                    <relatedStateVariable>A_ARG_TYPE_Index</relatedStateVariable>
                </argument>
                <argument>
                    <name>RequestedCount</name>
                    <direction>in</direction>
                    <relatedStateVariable>A_ARG_TYPE_Count</relatedStateVariable>
                </argument>
                <argument>
                    <name>SortCriteria</name>
                    <direction>in</direction>
                    <relatedStateVariable>A_ARG_TYPE_SortCriteria</relatedStateVariable>
                </argument>
                <argument>
                    <name>Result</name>
                    <direction>out</direction>
                    <relatedStateVariable>A_ARG_TYPE_Result</relatedStateVariable>
                </argument>
                <argument>
                    <name>NumberReturned</name>
                    <direction>out</direction>
                    <relatedStateVariable>A_ARG_TYPE_Count</relatedStateVariable>
                </argument>
                <argument>
                    <name>TotalMatches</name>
                    <direction>out</direction>
                    <relatedStateVariable>A_ARG_TYPE_Count</relatedStateVariable>
                </argument>
                <argument>
                    <name>UpdateID</name>
                    <direction>out</direction>
                    <relatedStateVariable>A_ARG_TYPE_UpdateID</relatedStateVariable>
                </argument>
            </argumentList>
        </action>
        <action>
            <name>Search</name>
            <argumentList>
                <argument>
                    <name>ContainerID</name>
                    <direction>in</direction>
                    <relatedStateVariable>A_ARG_TYPE_ObjectID</relatedStateVariable>
                </argument>
                <argument>
                    <name>SearchCriteria</name>
                    <direction>in</direction>
                    <relatedStateVariable>A_ARG_TYPE_SearchCriteria</relatedStateVariable>
                </argument>
                <argument>
                    <name>Filter</name>
                    <direction>in</direction>
                    <relatedStateVariable>A_ARG_TYPE_Filter</relatedStateVariable>
                </argument>
                <argument>
                    <name>StartingIndex</name>
                    <direction>in</direction>
                    <relatedStateVariable>A_ARG_TYPE_Index</relatedStateVariable>
                </argument>
                <argument>
                    <name>RequestedCount</name>
                    <direction>in</direction>
                    <relatedStateVariable>A_ARG_TYPE_Count</relatedStateVariable>
                </argument>
                <argument>
                    <name>SortCriteria</name>
                    <direction>in</direction>
                    <relatedStateVariable>A_ARG_TYPE_SortCriteria</relatedStateVariable>
                </argument>
                <argument>
                    <name>Result</name>
                    <direction>out</direction>
                    <relatedStateVariable>A_ARG_TYPE_Result</relatedStateVariable>
                </argument>
                <argument>
                    <name>NumberReturned</name>
                    <direction>out</direction>
                    <relatedStateVariable>A_ARG_TYPE_Count</relatedStateVariable>
                </argument>
                <argument>
                    <name>TotalMatches</name>
                    <direction>out</direction>
                    <relatedStateVariable>A_ARG_TYPE_Count</relatedStateVariable>
                </argument>
                <argument>
                    <name>UpdateID</name>
                    <direction>out</direction>
                    <relatedStateVariable>A_ARG_TYPE_UpdateID</relatedStateVariable>
                </argument>
            </argumentList>
        </action>
        <action>
            <name>GetSearchCapabilities</name>
            <argumentList>
                <argument>
                    <name>SearchCaps</name>
                    <direction>out</direction>
                    <relatedStateVariable>SearchCaps</relatedStateVariable>
                </argument>
            </argumentList>
        </action>
        <action>
            <name>GetSortCapabilities</name>
            <argumentList>
                <argument>
                    <name>SortCaps</name>
                    <direction>out</direction>
                    <relatedStateVariable>SortCaps</relatedStateVariable>
                </argument>
            </argumentList>
        </action>
        <action>
            <name>GetSystemUpdateID</name>
            <argumentList>
                <argument>
                    <name>Id</name>
                    <direction>out</direction>
                    <relatedStateVariable>SystemUpdateID</relatedStateVariable>
                </argument>
            </argumentList>
        </action>
    </actionList>
    <serviceStateTable>
        <stateVariable sendEvents="yes">
            <name>TransferIDs</name>
            <dataType>string</dataType>
        </stateVariable>
        <stateVariable sendEvents="no">
            <name>A_ARG_TYPE_ObjectID</name>
            <dataType>string</dataType>
        </stateVariable>
        <stateVariable sendEvents="no">
            <name>A_ARG_TYPE_Result</name>
            <dataType>string</dataType>
        </stateVariable>
        <stateVariable sendEvents="no">
            <name>A_ARG_TYPE_BrowseFlag</name>
            <dataType>string</dataType>
            <allowedValueList>
                <allowedValue>BrowseMetadata</allowedValue>
                <allowedValue>BrowseDirectChildren</allowedValue>
            </allowedValueList>
        </stateVariable>
        <stateVariable sendEvents="no">
            <name>A_ARG_TYPE_Filter</name>
            <dataType>string</dataType>
        </stateVariable>
        <stateVariable sendEvents="no">
            <name>A_ARG_TYPE_SortCriteria</name>
            <dataType>string</dataType>
        </stateVariable>
        <stateVariable sendEvents="no">
            <name>A_ARG_TYPE_Index</name>
            <dataType>ui4</dataType>
        </stateVariable>
        <stateVariable sendEvents="no">
            <name>A_ARG_TYPE_Count</name>
            <dataType>ui4</dataType>
        </stateVariable>
        <stateVariable sendEvents="no">
            <name>A_ARG_TYPE_UpdateID</name>
            <dataType>ui4</dataType>
        </stateVariable>
        <stateVariable sendEvents="no">
            <name>A_ARG_TYPE_SearchCriteria</name>
            <dataType>string</dataType>
        </stateVariable>
        <stateVariable sendEvents="yes">
            <name>SearchCaps</name>
            <dataType>string</dataType>
        </stateVariable>
        <stateVariable sendEvents="yes">
            <name>SortCaps</name>
            <dataType>string</dataType>
        </stateVariable>
        <stateVariable sendEvents="yes">
            <name>SystemUpdateID</name>
            <dataType>ui4</dataType>
        </stateVariable>
        <stateVariable sendEvents="yes">
            <name>ContainerUpdateIDs</name>
            <dataType>string</dataType>
        </stateVariable>
    </serviceStateTable>
</scpd>';
    }
}
