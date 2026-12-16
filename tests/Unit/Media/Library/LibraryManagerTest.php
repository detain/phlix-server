<?php

namespace Phlix\Tests\Unit\Media\Library;

use PHPUnit\Framework\TestCase;
use Phlix\Media\Library\LibraryManager;
use Phlix\Media\Library\MediaScanner;
use Phlix\Media\Library\FolderWatcher;
use Phlix\Media\Library\ItemRepository;
use Phlix\Media\Library\ScanResult;
use Phlix\Media\Music\MusicLibraryService;
use Phlix\Media\Music\MusicLibraryScanner;
use Phlix\Media\Storage\ArtworkStorage;
use Phlix\Media\MediaAsset\MediaAssetArtifactPruner;
use Phlix\Common\Logger\LoggerFactory;
use Workerman\MySQL\Connection;
use InvalidArgumentException;
use RuntimeException;
use ReflectionMethod;
use PHPUnit\Framework\Attributes\DataProvider;

class LibraryManagerTest extends TestCase
{
    /** @var list<string> Directories to remove in tearDown(). */
    private array $cleanup = [];

    /** @var list<string> Non-empty scratch roots (artifact-pruner tests) removed recursively. */
    private array $cleanupRoots = [];

    #[\Override]
    protected function setUp(): void
    {
        LoggerFactory::init(__DIR__ . '/../../../../config/logger.php');
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->cleanup as $dir) {
            if (is_dir($dir)) {
                @rmdir($dir);
            }
        }
        foreach ($this->cleanupRoots as $dir) {
            $this->removeTree($dir);
        }
        $this->cleanup = [];
        $this->cleanupRoots = [];
        parent::tearDown();
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $entry) {
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->removeTree($path) : unlink($path);
        }
        rmdir($dir);
    }

    /**
     * A temp transcode root with the two pruner subtrees, cleaned recursively.
     */
    private function scratchPruneRoot(): string
    {
        $dir = sys_get_temp_dir() . '/lib_mgr_prune_' . uniqid('', true);
        $this->assertTrue(mkdir($dir . '/chapters', 0777, true));
        $this->assertTrue(mkdir($dir . '/trickplay', 0777, true));
        $this->cleanupRoots[] = $dir;

        return $dir;
    }

    /**
     * Seed chapters/<id>/0.jpg + trickplay/<id>/sprite.jpg under $root.
     */
    private function seedArtifactDirs(string $root, string $itemId): void
    {
        mkdir($root . '/chapters/' . $itemId, 0755, true);
        file_put_contents($root . '/chapters/' . $itemId . '/0.jpg', 'stale');
        mkdir($root . '/trickplay/' . $itemId, 0755, true);
        file_put_contents($root . '/trickplay/' . $itemId . '/sprite.jpg', 'stale');
    }

    /**
     * A scratch directory removed by tearDown().
     *
     * Deliberately NOT `try { … } finally { rmdir() }`: a bare try/finally does not
     * swallow an `ExpectationFailedException`, but every assertion in this repo's
     * scanner tests is kept OUT of a `try` block on principle, because that exception
     * is itself a `RuntimeException` and one added `catch` turns a RED test GREEN.
     */
    private function scratchDir(string $prefix): string
    {
        $dir = sys_get_temp_dir() . '/' . $prefix . uniqid();
        $this->assertTrue(mkdir($dir, 0777, true));
        $this->cleanup[] = $dir;

        return $dir;
    }

    public function testCanCreateLibraryManager(): void
    {
        $db = $this->createMock(Connection::class);
        $scanner = $this->createMock(MediaScanner::class);
        $watcher = $this->createMock(FolderWatcher::class);
        $musicScanner = $this->createMock(MusicLibraryScanner::class);
        $musicLibraryService = $this->createMock(MusicLibraryService::class);

        $manager = new LibraryManager($db, $scanner, $watcher, $musicLibraryService);

        $this->assertInstanceOf(LibraryManager::class, $manager);
    }

    /**
     * Rider R-SERVER-07 law: the creation-time `watch()` kick runs an INLINE
     * initial checksum walk, so an over-cap (1M+ files) or unreadable tree
     * throws AFTER the libraries row was already inserted. The insert is not
     * rolled back by anything, so a propagating throw 500s a creation that
     * actually succeeded and leaves an orphan unwatched row behind a
     * misleading error. createLibrary() must swallow the watch failure with a
     * warning — FolderWatchScheduler::syncLibraries() re-registers any
     * library absent from the watcher on a later tick, so the library self-
     * heals without ever being silently dropped. Red on the parent (throw
     * escapes), green with the guard.
     */
    public function testCreateLibrarySurvivesARefusedInitialWatch(): void
    {
        $queries = [];
        $db = $this->makeDb($queries, []);

        $scanner = $this->createMock(MediaScanner::class);
        $watcher = $this->createMock(FolderWatcher::class);
        $watcher->method('watch')->willThrowException(
            new RuntimeException('simulated over-cap watch walk (M-SERVER-07 shape)')
        );
        $musicLibraryService = $this->createMock(MusicLibraryService::class);

        $manager = new LibraryManager($db, $scanner, $watcher, $musicLibraryService);

        // No throw is the whole assertion; the row must also be on record.
        $id = $manager->createLibrary('Giant', 'video', ['/mnt/giant']);

        $this->assertNotSame('', $id);

        $insertSeen = false;
        foreach ($queries as $recorded) {
            if (str_starts_with($recorded[0], 'INSERT INTO libraries')) {
                $insertSeen = true;
            }
        }
        $this->assertTrue($insertSeen, 'the libraries row must be inserted before the watch kick');
    }

    /**
     * Regression: rescanLibrary() must NEVER issue the destructive
     * `DELETE FROM media_items WHERE library_id = ?`. That statement used to wipe
     * every user's watch progress / favorites / ratings for the library because
     * `user_item_data` (and the watch-history tables) reference `media_items(id)`
     * with `ON DELETE CASCADE`. The new implementation re-scans in place and only
     * prunes items whose source file is gone.
     */
    public function testRescanIsNonDestructiveAndPreservesSurvivingRows(): void
    {
        // A file that still exists on disk (its row must survive the rescan).
        $survivingPath = tempnam(sys_get_temp_dir(), 'phlix_rescan_keep_');
        $this->assertIsString($survivingPath);

        $queries = [];
        $db = $this->makeDb($queries, [
            'library_row' => [
                'id' => 'lib-1',
                'name' => 'Movies',
                'type' => 'video',
                'paths' => json_encode(['/nonexistent/library/path']),
                'options' => json_encode([]),
            ],
            'prune_rows' => [
                ['id' => 'keep-1', 'path' => $survivingPath],
            ],
            'count_before' => 3,
            'count_after' => 3,
        ]);

        $scanner = $this->createMock(MediaScanner::class);
        $watcher = $this->createMock(FolderWatcher::class);
        $musicLibraryService = $this->createMock(MusicLibraryService::class);

        $manager = new LibraryManager($db, $scanner, $watcher, $musicLibraryService);

        $result = $manager->rescanLibrary('lib-1');

        // The whole point: no library-wide DELETE (which would cascade user data).
        foreach ($queries as [$sql, $sqlParams]) {
            $this->assertStringNotContainsString(
                'DELETE FROM media_items WHERE library_id',
                $sql,
                'rescan must not delete media_items by library_id',
            );
        }

        // The surviving file's row must NOT be pruned (its file still exists).
        $this->assertNotContains(
            ['DELETE FROM media_items WHERE id = ?', ['keep-1']],
            $this->deletes($queries),
        );

        $this->assertInstanceOf(ScanResult::class, $result);

        // Review r2 F6 / review r3 MED-2: `durationMs` comes from a MONOTONIC `hrtime()`
        // pair (`LibraryManager.php:878` + `:915`). This is THE manager the `rescan` job
        // type actually runs and whose duration `php bin/phlix library:scan` prints to an
        // operator, and it was the least-guarded of the five F6 touched: r3 mutated the end
        // timestamp back to `microtime(true)` — seconds against a nanosecond origin — and
        // measured zero durationMs failures in the FULL suite. BOTH bounds are required: a
        // one-sided `assertLessThan()` passes for the negative number the mutation produces
        // (r3 saw -88274223122786272 from the same class of edit).
        $this->assertGreaterThanOrEqual(
            0,
            $result->durationMs,
            'durationMs must be a sane elapsed millisecond count — a negative value means the start '
            . 'and end timestamps came from different clocks/units'
        );
        $this->assertLessThan(
            600000,
            $result->durationMs,
            'a fully mocked rescan cannot take ten minutes; a huge value here is the same mixed-unit '
            . 'bug with the operands the other way round'
        );

        @unlink($survivingPath);
    }

    /**
     * A file that no longer exists on disk is pruned (its leaf row deleted by id),
     * while a surviving file's row is left in place.
     */
    public function testRescanPrunesItemsWhoseSourceFileIsGone(): void
    {
        // An accessible library root so the storage-availability guard permits
        // pruning (the surviving file lives inside it).
        $rootDir = sys_get_temp_dir() . '/phlix_rescan_root_' . uniqid();
        mkdir($rootDir, 0755, true);
        $survivingPath = tempnam($rootDir, 'phlix_rescan_keep_');
        $this->assertIsString($survivingPath);
        // A genuinely-removed file that lived UNDER the accessible root.
        $gonePath = $rootDir . '/removed-file.mkv';

        $queries = [];
        $db = $this->makeDb($queries, [
            'library_row' => [
                'id' => 'lib-1',
                'name' => 'Movies',
                'type' => 'video',
                'paths' => json_encode([$rootDir]),
                'options' => json_encode([]),
            ],
            'prune_rows' => [
                ['id' => 'keep-1', 'path' => $survivingPath],
                ['id' => 'gone-1', 'path' => $gonePath],
                // A synthetic container row must never be file-existence checked.
                ['id' => 'series-1', 'path' => 'series:lib-1:the-office'],
            ],
            'count_before' => 3,
            'count_after' => 2,
        ]);

        $scanner = $this->createMock(MediaScanner::class);
        $watcher = $this->createMock(FolderWatcher::class);
        $musicLibraryService = $this->createMock(MusicLibraryService::class);

        $manager = new LibraryManager($db, $scanner, $watcher, $musicLibraryService);

        $result = $manager->rescanLibrary('lib-1');

        $deletes = $this->deletes($queries);

        // The removed file's leaf row IS pruned.
        $this->assertContains(['DELETE FROM media_items WHERE id = ?', ['gone-1']], $deletes);
        // The surviving file's row is preserved.
        $this->assertNotContains(['DELETE FROM media_items WHERE id = ?', ['keep-1']], $deletes);
        // The synthetic container is not filesystem-checked / pruned as a leaf.
        $this->assertNotContains(['DELETE FROM media_items WHERE id = ?', ['series-1']], $deletes);

        // removed = 1 leaf pruned; ScanResult surfaces it.
        $this->assertSame(1, $result->removed);

        @unlink($survivingPath);
        @rmdir($rootDir);
    }

    /**
     * Empty series/season containers left behind after leaf pruning are removed
     * (seasons first, then series).
     */
    public function testRescanPrunesEmptyContainers(): void
    {
        // An accessible library root so the storage-availability guard permits
        // pruning of the now-empty containers.
        $rootDir = sys_get_temp_dir() . '/phlix_rescan_root_' . uniqid();
        mkdir($rootDir, 0755, true);

        $queries = [];
        $db = $this->makeDb($queries, [
            'library_row' => [
                'id' => 'lib-1',
                'name' => 'Shows',
                'type' => 'series',
                'paths' => json_encode([$rootDir]),
                'options' => json_encode([]),
            ],
            'prune_rows' => [],
            'count_before' => 2,
            'count_after' => 0,
            'childless_season' => [['id' => 'season-1']],
            'childless_series' => [['id' => 'series-1']],
        ]);

        $scanner = $this->createMock(MediaScanner::class);
        $watcher = $this->createMock(FolderWatcher::class);
        $musicLibraryService = $this->createMock(MusicLibraryService::class);

        $manager = new LibraryManager($db, $scanner, $watcher, $musicLibraryService);

        $result = $manager->rescanLibrary('lib-1');

        $deletes = $this->deletes($queries);
        $this->assertContains(['DELETE FROM media_items WHERE id = ?', ['season-1']], $deletes);
        $this->assertContains(['DELETE FROM media_items WHERE id = ?', ['series-1']], $deletes);

        // Two empty containers pruned.
        $this->assertSame(2, $result->removed);

        @rmdir($rootDir);
    }

    /**
     * CRITICAL data-loss guard: when the library's storage is temporarily
     * unavailable (unmounted NAS/SMB/USB, autofs not triggered, misconfigured
     * path) the configured root is not a directory, the scan finds ZERO files,
     * and an unguarded prune would see file_exists()===false for EVERY item and
     * DELETE the whole library — cascading into user_item_data / watch-history.
     * The guard must SKIP pruning entirely: no deletes issued, items + user data
     * intact, ScanResult.removed == 0.
     */
    public function testRescanSkipsPruneWhenLibraryRootIsUnavailable(): void
    {
        $queries = [];
        $db = $this->makeDb($queries, [
            'library_row' => [
                'id' => 'lib-1',
                'name' => 'Movies',
                'type' => 'video',
                // Root is not a directory — storage unavailable / unmounted.
                'paths' => json_encode(['/nonexistent/unmounted/library/path']),
                'options' => json_encode([]),
            ],
            // DB still holds items — a naive prune would delete them all.
            'prune_rows' => [
                ['id' => 'keep-1', 'path' => '/nonexistent/unmounted/library/path/a.mkv'],
                ['id' => 'keep-2', 'path' => '/nonexistent/unmounted/library/path/b.mkv'],
            ],
            'count_before' => 2,
            'count_after' => 2,
        ]);

        $scanner = $this->createMock(MediaScanner::class);
        $watcher = $this->createMock(FolderWatcher::class);
        $musicLibraryService = $this->createMock(MusicLibraryService::class);

        $manager = new LibraryManager($db, $scanner, $watcher, $musicLibraryService);

        $result = $manager->rescanLibrary('lib-1');

        // NO deletes at all — neither library-wide nor per-item leaf deletes.
        $deletes = $this->deletes($queries);
        $this->assertSame([], $deletes, 'unavailable storage must issue no DELETE');
        foreach ($queries as [$sql, $sqlParams]) {
            $this->assertStringNotContainsString(
                'DELETE FROM media_items WHERE library_id',
                $sql,
            );
        }

        // Nothing pruned — user data preserved.
        $this->assertSame(0, $result->removed);
    }

    /**
     * CRITICAL single-root unmount / empty-mountpoint data-loss guard (finding
     * #1). When a NAS/SMB/USB share unmounts, the mountpoint DIRECTORY usually
     * persists as an empty dir, so is_dir($root) still returns true (the root
     * looks "accessible") while EVERY file under it reports file_exists()===false.
     * is_dir() cannot distinguish "unmounted leftover" from "legitimately
     * emptied", so the per-root PRESENCE GUARD refuses to prune ANY root whose
     * attributed items are all missing: no deletes, removed==0, items + cascading
     * user data preserved. (Behaviour change: a genuinely-emptied library now
     * RETAINS its last items — intentional full clears use the explicit
     * "delete all items" op, NOT rescan.)
     */
    public function testRescanSkipsPruneForRootWithNoPresentFiles(): void
    {
        // Root exists (empty dir — indistinguishable from an unmounted mountpoint
        // leftover) but none of the DB items' files are present any more.
        $rootDir = sys_get_temp_dir() . '/phlix_rescan_root_' . uniqid();
        mkdir($rootDir, 0755, true);

        $queries = [];
        $db = $this->makeDb($queries, [
            'library_row' => [
                'id' => 'lib-1',
                'name' => 'Movies',
                'type' => 'video',
                'paths' => json_encode([$rootDir]),
                'options' => json_encode([]),
            ],
            'prune_rows' => [
                ['id' => 'gone-1', 'path' => $rootDir . '/gone-a.mkv'],
                ['id' => 'gone-2', 'path' => $rootDir . '/gone-b.mkv'],
            ],
            'count_before' => 2,
            'count_after' => 2,
        ]);

        $scanner = $this->createMock(MediaScanner::class);
        $watcher = $this->createMock(FolderWatcher::class);
        $musicLibraryService = $this->createMock(MusicLibraryService::class);

        $manager = new LibraryManager($db, $scanner, $watcher, $musicLibraryService);

        $result = $manager->rescanLibrary('lib-1');

        // Root has ZERO present items → presence guard skips it → NO deletes.
        $deletes = $this->deletes($queries);
        $this->assertSame([], $deletes, 'a root with no present files must issue no DELETE');
        $this->assertNotContains(['DELETE FROM media_items WHERE id = ?', ['gone-1']], $deletes);
        $this->assertNotContains(['DELETE FROM media_items WHERE id = ?', ['gone-2']], $deletes);
        $this->assertSame(0, $result->removed);

        @rmdir($rootDir);
    }

    /**
     * MULTI-ROOT sibling presence guard. Root A is accessible and holds one
     * present + one gone file (A HAS presence). Root B is present as an empty
     * directory (is_dir true — e.g. an unmounted mountpoint leftover) with all of
     * its attributed items gone. Only root A's gone file is pruned; every item
     * under root B is preserved because B has zero present items. removed==1.
     */
    public function testRescanMultiRootSiblingSkipsRootWithNoPresentFiles(): void
    {
        // Root A: accessible, one present file + one genuinely-gone file.
        $rootA = sys_get_temp_dir() . '/phlix_rescan_rootA_' . uniqid();
        mkdir($rootA, 0755, true);
        $presentA = tempnam($rootA, 'phlix_rescan_keep_');
        $this->assertIsString($presentA);
        $goneA = $rootA . '/gone-under-a.mkv';

        // Root B: present as an empty dir (is_dir true) but all its items gone.
        $rootB = sys_get_temp_dir() . '/phlix_rescan_rootB_' . uniqid();
        mkdir($rootB, 0755, true);

        $queries = [];
        $db = $this->makeDb($queries, [
            'library_row' => [
                'id' => 'lib-1',
                'name' => 'Movies',
                'type' => 'video',
                'paths' => json_encode([$rootA, $rootB]),
                'options' => json_encode([]),
            ],
            'prune_rows' => [
                ['id' => 'keepA', 'path' => $presentA],
                ['id' => 'goneA', 'path' => $goneA],
                ['id' => 'b1', 'path' => $rootB . '/show-a.mkv'],
                ['id' => 'b2', 'path' => $rootB . '/show-b.mkv'],
            ],
            'count_before' => 4,
            'count_after' => 3,
        ]);

        $scanner = $this->createMock(MediaScanner::class);
        $watcher = $this->createMock(FolderWatcher::class);
        $musicLibraryService = $this->createMock(MusicLibraryService::class);

        $manager = new LibraryManager($db, $scanner, $watcher, $musicLibraryService);

        $result = $manager->rescanLibrary('lib-1');

        $deletes = $this->deletes($queries);
        // Root A HAS a present item → its gone file is pruned.
        $this->assertContains(['DELETE FROM media_items WHERE id = ?', ['goneA']], $deletes);
        $this->assertNotContains(['DELETE FROM media_items WHERE id = ?', ['keepA']], $deletes);
        // Root B has ZERO present items → presence guard preserves ALL its items.
        $this->assertNotContains(['DELETE FROM media_items WHERE id = ?', ['b1']], $deletes);
        $this->assertNotContains(['DELETE FROM media_items WHERE id = ?', ['b2']], $deletes);
        $this->assertSame(1, $result->removed);

        @unlink($presentA);
        @rmdir($rootA);
        @rmdir($rootB);
    }

    /**
     * NESTED-roots presence guard (finding #2). A library configured with a
     * parent root `/parent` (accessible, ≥1 present item) AND a nested child root
     * `/parent/child` (present as a dir, all its items gone). Each child item is
     * attributed to the MOST-SPECIFIC matching root — the child, not the parent —
     * so the child (zero present items) is skipped and its items are preserved,
     * while the parent's genuinely-gone file is pruned. This prevents items under
     * an unmounted nested root from being deleted just because they share the
     * accessible parent's path prefix.
     */
    public function testRescanNestedRootsSkipsChildWithNoPresentFiles(): void
    {
        // Parent root: accessible, holds one present file + one gone file.
        $parent = sys_get_temp_dir() . '/phlix_rescan_parent_' . uniqid();
        mkdir($parent, 0755, true);
        $presentParent = tempnam($parent, 'phlix_rescan_keep_');
        $this->assertIsString($presentParent);
        $goneParent = $parent . '/gone-parent.mkv';

        // Nested child root under the parent — present as a dir, all items gone.
        $child = $parent . '/child';
        mkdir($child, 0755, true);

        $queries = [];
        $db = $this->makeDb($queries, [
            'library_row' => [
                'id' => 'lib-1',
                'name' => 'Movies',
                'type' => 'video',
                'paths' => json_encode([$parent, $child]),
                'options' => json_encode([]),
            ],
            'prune_rows' => [
                ['id' => 'keepP', 'path' => $presentParent],
                ['id' => 'goneP', 'path' => $goneParent],
                ['id' => 'c1', 'path' => $child . '/ep-a.mkv'],
                ['id' => 'c2', 'path' => $child . '/ep-b.mkv'],
            ],
            'count_before' => 4,
            'count_after' => 3,
        ]);

        $scanner = $this->createMock(MediaScanner::class);
        $watcher = $this->createMock(FolderWatcher::class);
        $musicLibraryService = $this->createMock(MusicLibraryService::class);

        $manager = new LibraryManager($db, $scanner, $watcher, $musicLibraryService);

        $result = $manager->rescanLibrary('lib-1');

        $deletes = $this->deletes($queries);
        // Parent HAS a present item → its gone file is pruned.
        $this->assertContains(['DELETE FROM media_items WHERE id = ?', ['goneP']], $deletes);
        $this->assertNotContains(['DELETE FROM media_items WHERE id = ?', ['keepP']], $deletes);
        // Child items attributed to the child root (most-specific) → child has
        // zero present items → preserved, NOT deleted via the parent's prefix.
        $this->assertNotContains(['DELETE FROM media_items WHERE id = ?', ['c1']], $deletes);
        $this->assertNotContains(['DELETE FROM media_items WHERE id = ?', ['c2']], $deletes);
        $this->assertSame(1, $result->removed);

        @unlink($presentParent);
        @rmdir($child);
        @rmdir($parent);
    }

    /**
     * CRITICAL multi-root partial-mount data-loss guard. A library configured with
     * two roots — root A mounted/accessible, root B unmounted — must prune only the
     * genuinely-gone file UNDER the accessible root A, while EVERY item whose path
     * lives under the unavailable root B is preserved (its storage is merely
     * unreachable, not removed). Deleting B's items here would cascade through
     * `ON DELETE CASCADE` into user_item_data / watch-history — silent partial
     * data-loss the old ANY-root-accessible + presentCount heuristic allowed.
     */
    public function testRescanMultiRootPreservesItemsUnderUnavailableRoot(): void
    {
        // Root A: an accessible temp dir holding one present file; one path under
        // A is genuinely gone.
        $rootA = sys_get_temp_dir() . '/phlix_rescan_rootA_' . uniqid();
        mkdir($rootA, 0755, true);
        $presentA = tempnam($rootA, 'phlix_rescan_keep_');
        $this->assertIsString($presentA);
        $goneA = $rootA . '/gone-under-a.mkv';

        // Root B: an unmounted / non-existent directory whose items are in the DB.
        $rootB = '/nonexistent/unmounted/nas/root_' . uniqid();

        $queries = [];
        $db = $this->makeDb($queries, [
            'library_row' => [
                'id' => 'lib-1',
                'name' => 'Movies',
                'type' => 'video',
                'paths' => json_encode([$rootA, $rootB]),
                'options' => json_encode([]),
            ],
            'prune_rows' => [
                ['id' => 'keepA', 'path' => $presentA],
                ['id' => 'goneA', 'path' => $goneA],
                ['id' => 'b1', 'path' => $rootB . '/show-a.mkv'],
                ['id' => 'b2', 'path' => $rootB . '/show-b.mkv'],
            ],
            'count_before' => 4,
            'count_after' => 3,
        ]);

        $scanner = $this->createMock(MediaScanner::class);
        $watcher = $this->createMock(FolderWatcher::class);
        $musicLibraryService = $this->createMock(MusicLibraryService::class);

        $manager = new LibraryManager($db, $scanner, $watcher, $musicLibraryService);

        $result = $manager->rescanLibrary('lib-1');

        $deletes = $this->deletes($queries);

        // The gone file UNDER the accessible root A is pruned.
        $this->assertContains(['DELETE FROM media_items WHERE id = ?', ['goneA']], $deletes);
        // The present file under root A is kept.
        $this->assertNotContains(['DELETE FROM media_items WHERE id = ?', ['keepA']], $deletes);
        // EVERY item under the unavailable root B is preserved.
        $this->assertNotContains(['DELETE FROM media_items WHERE id = ?', ['b1']], $deletes);
        $this->assertNotContains(['DELETE FROM media_items WHERE id = ?', ['b2']], $deletes);

        // removed counts only root A's genuinely-gone file.
        $this->assertSame(1, $result->removed);

        @unlink($presentA);
        @rmdir($rootA);
    }

    // ---------------------------------------------------------------------
    // Fine-grained maintenance ops (migration 084): prune / clear_metadata /
    // clear_artwork / delete_all.
    // ---------------------------------------------------------------------

    /**
     * clear_metadata: NULLs metadata_refreshed_at and STRIPS every provider field
     * from metadata_json, while PRESERVING the filesystem-derived keys (title,
     * year, canonical_key, source, duration_seconds) and never deleting the item
     * row (no DELETE on media_items → user_item_data / watch history untouched).
     */
    public function testClearMetadataStripsProviderFieldsAndPreservesBasics(): void
    {
        $queries = [];
        $db = $this->makeDb($queries, [
            'library_row' => [
                'id' => 'lib-1',
                'name' => 'Movies',
                'type' => 'video',
                'paths' => json_encode(['/media']),
                'options' => json_encode([]),
            ],
            'count_before' => 2,
        ]);

        $items = $this->createMock(ItemRepository::class);
        $items->method('getByLibrary')->willReturnCallback(
            static function (string $lib, int $limit, int $offset): array {
                if ($offset !== 0) {
                    return [];
                }
                return [
                    [
                        'id' => 'i1',
                        'path' => '/media/a.mkv',
                        'metadata' => [
                            'title' => 'A Movie',
                            'year' => 2020,
                            'canonical_key' => 'a-movie-2020',
                            'source' => ['width' => 1920, 'height' => 1080],
                            'duration_seconds' => 7200,
                            'overview' => 'provider synopsis',
                            'poster_url' => 'https://image.tmdb.org/p.jpg',
                            'backdrop_url' => 'https://image.tmdb.org/t/p/w500/bg.jpg',
                            'backdrop_srcset' => '/api/v1/artwork/i1/bg-780.jpg 780w',
                            'genres' => ['Action'],
                            'official_rating' => 'PG-13',
                            'cast' => ['Somebody'],
                            'vote_average' => 7.5,
                            'still_url' => 'https://image.tmdb.org/s.jpg',
                        ],
                    ],
                    [
                        'id' => 'i2',
                        'path' => '/media/b.mkv',
                        'metadata' => ['title' => 'B', 'backdrop_url' => 'https://x/b.jpg'],
                    ],
                ];
            },
        );

        $captured = [];
        $items->method('update')->willReturnCallback(
            static function (string $id, array $data) use (&$captured): void {
                $captured[$id] = $data;
            },
        );
        // No item rows are ever deleted by clear_metadata.
        $items->expects($this->never())->method('delete');
        $items->expects($this->never())->method('deleteByLibrary');

        $manager = $this->makeManager($db, $items, null);

        $this->assertSame(2, $manager->clearMetadata('lib-1'));

        // No library-wide media_items DELETE was issued (user data preserved).
        foreach ($this->deletes($queries) as [$sql]) {
            $this->assertStringNotContainsString('media_items', $sql);
        }

        $this->assertArrayHasKey('i1', $captured);
        $meta = $captured['i1']['metadata_json'];
        $this->assertIsArray($meta);

        // Provider fields stripped. `backdrop_srcset` is in the list on purpose:
        // MediaItemShaper::shape() PREFERS a stored srcset over deriving one, so
        // stripping `backdrop_url` while leaving it behind would emit a null
        // `backdrop_url` beside a live srcset pointing at artwork `clear_artwork`
        // may already have deleted (and per HTML a bare `srcset` is honoured).
        $stripped = [
            'overview',
            'poster_url',
            'backdrop_url',
            'backdrop_srcset',
            'genres',
            'official_rating',
            'cast',
            'vote_average',
            'still_url',
        ];
        foreach ($stripped as $k) {
            $this->assertArrayNotHasKey($k, $meta, "provider key {$k} should be stripped");
        }
        // Filesystem/probe-derived basics preserved.
        $this->assertSame('A Movie', $meta['title']);
        $this->assertSame(2020, $meta['year']);
        $this->assertSame('a-movie-2020', $meta['canonical_key']);
        $this->assertArrayHasKey('source', $meta);
        $this->assertSame(7200, $meta['duration_seconds']);
        // path is never part of the update payload (row identity preserved).
        $this->assertArrayNotHasKey('path', $captured['i1']);
        // metadata_refreshed_at explicitly NULLed.
        $this->assertArrayHasKey('metadata_refreshed_at', $captured['i1']);
        $this->assertNull($captured['i1']['metadata_refreshed_at']);
    }

    /**
     * clear_metadata throws (so the job is marked failed) when no ItemRepository
     * dependency was injected.
     */
    public function testClearMetadataThrowsWithoutItemRepository(): void
    {
        $queries = [];
        $db = $this->makeDb($queries, []);
        $manager = $this->makeManager($db, null, null);

        $this->expectException(RuntimeException::class);
        $manager->clearMetadata('lib-1');
    }

    /**
     * clear_metadata throws InvalidArgumentException for a missing library.
     */
    public function testClearMetadataThrowsForMissingLibrary(): void
    {
        $queries = [];
        $db = $this->makeDb($queries, ['library_row' => null]);
        $items = $this->createMock(ItemRepository::class);
        $manager = $this->makeManager($db, $items, null);

        $this->expectException(InvalidArgumentException::class);
        $manager->clearMetadata('missing');
    }

    /**
     * clear_artwork: calls ArtworkStorage::deleteItemArtwork() for every item,
     * NULLs ONLY local (/api/v1/artwork/…) poster/logo URLs so they re-derive,
     * and leaves remote URLs + all other metadata text untouched.
     */
    public function testClearArtworkDeletesCachedArtworkAndClearsLocalUrls(): void
    {
        $queries = [];
        $db = $this->makeDb($queries, [
            'library_row' => [
                'id' => 'lib-1',
                'name' => 'Movies',
                'type' => 'video',
                'paths' => json_encode(['/media']),
                'options' => json_encode([]),
            ],
            'count_before' => 2,
        ]);

        $items = $this->createMock(ItemRepository::class);
        $items->method('getByLibrary')->willReturnCallback(
            static function (string $lib, int $limit, int $offset): array {
                if ($offset !== 0) {
                    return [];
                }
                return [
                    [
                        'id' => 'i1',
                        'path' => '/media/a.mkv',
                        'metadata' => [
                            'title' => 'A',
                            'overview' => 'keep me',
                            'poster_url' => '/api/v1/artwork/i1?size=w500',
                            'logo_url' => '/api/v1/artwork/i1?size=logo',
                        ],
                    ],
                    [
                        'id' => 'i2',
                        'path' => '/media/b.mkv',
                        'metadata' => ['title' => 'B', 'poster_url' => 'https://image.tmdb.org/x.jpg'],
                    ],
                ];
            },
        );

        $captured = [];
        $items->method('update')->willReturnCallback(
            static function (string $id, array $data) use (&$captured): void {
                $captured[$id] = $data;
            },
        );

        $deleted = [];
        $artwork = $this->createMock(ArtworkStorage::class);
        $artwork->method('deleteItemArtwork')->willReturnCallback(
            static function (string $id) use (&$deleted): void {
                $deleted[] = $id;
            },
        );

        $manager = $this->makeManager($db, $items, $artwork);

        $this->assertSame(2, $manager->clearArtwork('lib-1'));

        // Every item's on-disk artwork cache is dropped.
        $this->assertSame(['i1', 'i2'], $deleted);

        // i1 had LOCAL poster/logo URLs → they were cleared, metadata text kept.
        $this->assertArrayHasKey('i1', $captured);
        $meta = $captured['i1']['metadata_json'];
        $this->assertIsArray($meta);
        $this->assertArrayNotHasKey('poster_url', $meta);
        $this->assertArrayNotHasKey('logo_url', $meta);
        $this->assertSame('keep me', $meta['overview'], 'metadata text must be preserved');
        $this->assertSame('A', $meta['title']);

        // i2 had only a REMOTE poster URL → nothing to clear → no update issued.
        $this->assertArrayNotHasKey('i2', $captured);
    }

    /**
     * clear_artwork throws when no ArtworkStorage dependency was injected.
     */
    public function testClearArtworkThrowsWithoutArtworkStorage(): void
    {
        $queries = [];
        $db = $this->makeDb($queries, []);
        $items = $this->createMock(ItemRepository::class);
        $manager = $this->makeManager($db, $items, null);

        $this->expectException(RuntimeException::class);
        $manager->clearArtwork('lib-1');
    }

    /**
     * prune reuses the shared pruneRemovedItems() pass: with an ACCESSIBLE root
     * that has a present file, an item whose file is gone IS pruned and the
     * present one is kept (guards intact).
     */
    public function testPruneLibraryDropsGoneItemsWhenRootAccessible(): void
    {
        $root = sys_get_temp_dir() . '/phlix_prune_' . uniqid();
        mkdir($root);
        $present = $root . '/present.mkv';
        touch($present);
        $gone = $root . '/gone.mkv'; // never created

        $queries = [];
        $db = $this->makeDb($queries, [
            'library_row' => [
                'id' => 'lib-1',
                'name' => 'Movies',
                'type' => 'video',
                'paths' => json_encode([$root]),
                'options' => json_encode([]),
            ],
            'prune_rows' => [
                ['id' => 'keep', 'path' => $present],
                ['id' => 'drop', 'path' => $gone],
            ],
        ]);

        $manager = $this->makeManager($db, null, null);
        $removed = $manager->pruneLibrary('lib-1');

        $deletes = $this->deletes($queries);
        $this->assertContains(['DELETE FROM media_items WHERE id = ?', ['drop']], $deletes);
        $this->assertNotContains(['DELETE FROM media_items WHERE id = ?', ['keep']], $deletes);
        $this->assertSame(1, $removed);

        @unlink($present);
        @rmdir($root);
    }

    /**
     * prune honours the safety guard: when NO configured root is accessible, it
     * refuses to delete anything (0 removed, no DELETE issued).
     */
    public function testPruneLibrarySkipsWhenNoRootAccessible(): void
    {
        $queries = [];
        $db = $this->makeDb($queries, [
            'library_row' => [
                'id' => 'lib-1',
                'name' => 'Movies',
                'type' => 'video',
                'paths' => json_encode(['/nonexistent/root']),
                'options' => json_encode([]),
            ],
            'prune_rows' => [
                ['id' => 'a', 'path' => '/nonexistent/root/a.mkv'],
            ],
        ]);

        $manager = $this->makeManager($db, null, null);
        $this->assertSame(0, $manager->pruneLibrary('lib-1'));
        $this->assertSame([], $this->deletes($queries));
    }

    /**
     * delete_all delegates to ItemRepository::deleteByLibrary() (so genre/stats
     * caches are invalidated) and returns the pre-delete item count.
     */
    public function testDeleteAllItemsDelegatesToRepositoryAndReturnsCount(): void
    {
        $queries = [];
        $db = $this->makeDb($queries, [
            'library_row' => [
                'id' => 'lib-1',
                'name' => 'Movies',
                'type' => 'video',
                'paths' => json_encode(['/media']),
                'options' => json_encode([]),
            ],
            'count_before' => 7,
        ]);

        $items = $this->createMock(ItemRepository::class);
        $items->expects($this->once())->method('deleteByLibrary')->with('lib-1');

        $manager = $this->makeManager($db, $items, null);
        $this->assertSame(7, $manager->deleteAllItems('lib-1'));
    }

    /**
     * delete_all falls back to a direct parameterised DELETE when no
     * ItemRepository is wired.
     */
    public function testDeleteAllItemsFallsBackToDirectDelete(): void
    {
        $queries = [];
        $db = $this->makeDb($queries, [
            'library_row' => [
                'id' => 'lib-1',
                'name' => 'Movies',
                'type' => 'video',
                'paths' => json_encode(['/media']),
                'options' => json_encode([]),
            ],
            'count_before' => 3,
        ]);

        $manager = $this->makeManager($db, null, null);
        $this->assertSame(3, $manager->deleteAllItems('lib-1'));

        $this->assertContains(
            ['DELETE FROM media_items WHERE library_id = ?', ['lib-1']],
            $this->deletes($queries),
        );
    }

    /**
     * S-server-library-15 (finding phlix-server-library-018): deleteLibrary()
     * walks the library's item ids BEFORE the library row dies, so the FK
     * cascade never leaves chapters/<id> and trickplay/<id> subtrees orphaned.
     */
    public function testDeleteLibraryPrunesItemSubtreesBeforeTheRowDies(): void
    {
        $root = $this->scratchPruneRoot();
        $this->seedArtifactDirs($root, 'item-1');
        $this->seedArtifactDirs($root, 'item-2');
        mkdir($root . '/chapters/foreign-item', 0755, true);
        file_put_contents($root . '/chapters/foreign-item/0.jpg', 'keep');

        $queries = [];
        $walkCalls = 0;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, array $params = []) use (&$queries, &$walkCalls): mixed {
                $queries[] = [$sql, $params];
                if (str_contains($sql, 'media_items WHERE library_id = ? AND id > ?')) {
                    $walkCalls++;

                    // One short page (count < MAINTENANCE_PAGE_SIZE) ends the walk.
                    return $walkCalls === 1 ? [['id' => 'item-1'], ['id' => 'item-2']] : [];
                }
                if (str_starts_with($sql, 'DELETE')) {
                    return 1;
                }

                return [];
            },
        );

        $manager = new LibraryManager(
            $db,
            $this->createMock(MediaScanner::class),
            $this->createMock(FolderWatcher::class),
            $this->createMock(MusicLibraryService::class),
            null,
            null,
            null,
            null,
            new MediaAssetArtifactPruner($root),
        );

        $manager->deleteLibrary('lib-1');

        $this->assertDirectoryDoesNotExist($root . '/chapters/item-1', 'finding library-018: library delete drops chapter thumbs');
        $this->assertDirectoryDoesNotExist($root . '/trickplay/item-1');
        $this->assertDirectoryDoesNotExist($root . '/chapters/item-2', 'every id on the page is pruned');
        $this->assertDirectoryDoesNotExist($root . '/trickplay/item-2');
        $this->assertDirectoryExists($root . '/chapters/foreign-item', 'the walk is scoped to this library — a foreign subtree survives');
        $this->assertContains(
            ['DELETE FROM libraries WHERE id = ?', ['lib-1']],
            $this->deletes($queries),
            'the row still dies after the prune walk',
        );
    }

    /**
     * S-server-library-15: the repo-less delete_all fallback prunes through the
     * same walk before its direct DELETE (the wired branch must NOT double-walk
     * — pinned beside it below).
     */
    public function testDeleteAllItemsFallbackPrunesBeforeDirectDelete(): void
    {
        $root = $this->scratchPruneRoot();
        $this->seedArtifactDirs($root, 'item-2');

        $walkCalls = 0;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql) use (&$walkCalls): mixed {
                if (str_contains($sql, 'FROM libraries WHERE id')) {
                    return [[
                        'id' => 'lib-1',
                        'name' => 'Movies',
                        'type' => 'video',
                        'paths' => json_encode(['/media']),
                        'options' => json_encode([]),
                    ]];
                }
                if (str_contains($sql, 'COUNT(*) AS item_count')) {
                    return [['item_count' => 1]];
                }
                if (str_contains($sql, 'media_items WHERE library_id = ? AND id > ?')) {
                    $walkCalls++;

                    return $walkCalls === 1 ? [['id' => 'item-2']] : [];
                }
                if (str_starts_with($sql, 'DELETE')) {
                    return 1;
                }

                return [];
            },
        );

        $manager = new LibraryManager(
            $db,
            $this->createMock(MediaScanner::class),
            $this->createMock(FolderWatcher::class),
            $this->createMock(MusicLibraryService::class),
            null,
            null,
            null,
            null,
            new MediaAssetArtifactPruner($root),
        );

        $this->assertSame(1, $manager->deleteAllItems('lib-1'));
        $this->assertGreaterThan(0, $walkCalls, 'the fallback branch walks ids so subtrees die too');
        $this->assertDirectoryDoesNotExist($root . '/chapters/item-2');
        $this->assertDirectoryDoesNotExist($root . '/trickplay/item-2');
    }

    /**
     * S-server-library-15: with an ItemRepository wired, delete_all defers
     * entirely to deleteByLibrary() (which prunes each batch id itself) — the
     * manager must not run its own artifact walk on top.
     */
    public function testDeleteAllItemsWithRepositoryDoesNotDoubleWalk(): void
    {
        $sqls = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql) use (&$sqls): mixed {
                $sqls[] = $sql;

                if (str_contains($sql, 'FROM libraries WHERE id')) {
                    return [[
                        'id' => 'lib-1',
                        'name' => 'Movies',
                        'type' => 'video',
                        'paths' => json_encode(['/media']),
                        'options' => json_encode([]),
                    ]];
                }
                if (str_contains($sql, 'COUNT(*) AS item_count')) {
                    return [['item_count' => 4]];
                }

                return [];
            },
        );

        $items = $this->createMock(ItemRepository::class);
        $items->expects($this->once())->method('deleteByLibrary')->with('lib-1');

        $manager = new LibraryManager(
            $db,
            $this->createMock(MediaScanner::class),
            $this->createMock(FolderWatcher::class),
            $this->createMock(MusicLibraryService::class),
            null,
            $items,
            null,
            null,
            new MediaAssetArtifactPruner(sys_get_temp_dir() . '/lib_mgr_unused_' . uniqid('', true)),
        );

        $this->assertSame(4, $manager->deleteAllItems('lib-1'));
        foreach ($sqls as $sql) {
            $this->assertStringNotContainsString(
                'media_items WHERE library_id = ? AND id > ?',
                $sql,
                'pruning is deleteByLibrary\'s duty when the repo is wired — no second walk',
            );
        }
    }

    // -- S96(b): items_added must reflect reality on EVERY library type ---------

    /**
     * `scanLibrary()` must route each non-video library type to its own helper and put
     * that helper's file count into `ScanResult::$added` — the value that ends up in the
     * scan job row's `items_added` column.
     *
     * ⚠ This is the gap the S96 coverage pass found. S96(b) changed
     * `scanPhotoLibrary()`, `scanBookLibrary()` and `scanAudiobookLibrary()` from
     * "returns nothing an operator can see" to `: int`, and wired each into
     * `$result->added` — and **no test in the suite executed one line of any of them**
     * (measured: `scanLibrary():527-540` and all three helpers at `count=0`, so
     * `return 0;` in any of them was a GREEN mutation and a fully successful photo,
     * book or audiobook scan would have gone on reporting `added = 0`, which is the
     * exact defect S96(b) exists to fix, in three types nobody looked at).
     *
     * The type LABEL handed to the scanner is asserted too: `'image'` is the SCANNER's
     * library-type label while the `media_items.type` ENUM member is `photo` (the
     * type-ENUM landmine), so "correcting" it to `'photo'` here would index nothing.
     * And a second, MISSING path is supplied so the per-path `is_dir()` guard is
     * exercised in the same call — a missing path must be skipped, not counted.
     *
     * @param string $libraryType          `libraries.type` as stored.
     * @param string $expectedScannerLabel The label `MediaScanner::scan()` must receive.
     */
    #[DataProvider('nonVideoLibraryTypesProvider')]
    public function testScanLibraryRoutesEachTypeToItsHelperAndReportsWhatItAdded(
        string $libraryType,
        string $expectedScannerLabel
    ): void {
        $dir = $this->scratchDir('phlix_s96_route_');

        $queries = [];
        $db = $this->makeDb($queries, [
            'library_row' => [
                'id' => 'lib-1',
                'name' => 'Routed',
                'type' => $libraryType,
                'paths' => json_encode([$dir, '/no/such/s96/path']),
                'options' => json_encode([]),
            ],
        ]);

        $seen = [];
        $scanner = $this->createMock(MediaScanner::class);
        $scanner->method('scan')->willReturnCallback(
            function (string $libraryId, string $path, string $type) use (&$seen): int {
                $seen[] = [$libraryId, $path, $type];
                return 7;
            },
        );

        $manager = new LibraryManager(
            $db,
            $scanner,
            $this->createMock(FolderWatcher::class),
            $this->createMock(MusicLibraryService::class),
        );

        $result = $manager->scanLibrary('lib-1');

        // NB: no `assertInstanceOf(ScanResult::class, $result)` — scanLibrary()'s declared
        // return type makes that assertion unfalsifiable under strict_types.
        $this->assertSame(
            7,
            $result->added,
            'the helper\'s count must reach ScanResult::$added — 0 here is S96(b) itself, '
            . 'a successful scan reporting nothing added',
        );
        $this->assertSame(
            [['lib-1', $dir, $expectedScannerLabel]],
            $seen,
            'exactly ONE scan of the ONE real path, with the SCANNER label for this type '
            . '(photo libraries scan as "image" — the type-ENUM landmine)',
        );
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function nonVideoLibraryTypesProvider(): array
    {
        return [
            'photo scans as the "image" label, not the "photo" ENUM member' => ['photo', 'image'],
            'book' => ['book', 'book'],
            'audiobook' => ['audiobook', 'audiobook'],
        ];
    }

    /**
     * The music arm of that same routing block: `scanLibrary()` must hand a music library
     * to `MusicLibraryService`, not to `MediaScanner`, and return ITS counters.
     *
     * `scanMusicLibrary()`'s body is covered (by `LibraryManagerMusicScanTest`, which
     * reaches it through reflection to avoid rebuilding `fetchLibraryRow()`'s DB shape) —
     * but the ROUTING line that selects it was executed by nothing, so a `type === 'music'`
     * that fell through would have sent every music library down the video scanner with no
     * test noticing.
     */
    public function testScanLibraryRoutesAMusicLibraryThroughTheMusicLibraryService(): void
    {
        $dir = $this->scratchDir('phlix_s96_route_music_');

        $queries = [];
        $db = $this->makeDb($queries, [
            'library_row' => [
                'id' => 'lib-music',
                'name' => 'Tunes',
                'type' => 'music',
                'paths' => json_encode([$dir]),
                'options' => json_encode([]),
            ],
        ]);

        $perPath = new ScanResult();
        $perPath->scanned = 9;
        $perPath->added = 5;
        $perPath->updated = 3;
        $perPath->failed = 1;

        $music = $this->createMock(MusicLibraryService::class);
        $music->expects($this->once())
            ->method('scanDirectory')
            ->with($dir, null, 'lib-music')
            ->willReturn($perPath);

        $scanner = $this->createMock(MediaScanner::class);
        $scanner->expects($this->never())->method('scan');

        $manager = new LibraryManager(
            $db,
            $scanner,
            $this->createMock(FolderWatcher::class),
            $music,
        );

        $result = $manager->scanLibrary('lib-music');

        // Distinguishable per counter, so a routing that returned a fresh ScanResult
        // (all zeros) or dropped one field cannot look identical to a correct one.
        $this->assertSame([9, 5, 3, 1], [
            $result->scanned,
            $result->added,
            $result->updated,
            $result->failed,
        ], 'the music manager\'s counters must be what scanLibrary() returns');
    }

    /**
     * Build a LibraryManager with mocked scanner/watcher/music-service and the
     * optional item/artwork deps under test.
     */
    private function makeManager(
        Connection $db,
        ?ItemRepository $items,
        ?ArtworkStorage $artwork
    ): LibraryManager {
        return new LibraryManager(
            $db,
            $this->createMock(MediaScanner::class),
            $this->createMock(FolderWatcher::class),
            $this->createMock(MusicLibraryService::class),
            null,
            $items,
            $artwork,
        );
    }

    /**
     * Build a mocked Workerman MySQL connection whose query() dispatches on the
     * SQL text, records every call into $queries (by reference), and returns the
     * canned rows for the library row / prune scan / count / childless-container
     * queries a rescan issues.
     *
     * @param list<array{0:string,1:array<int,mixed>}> $queries Recorder (by ref).
     * @param array<string, mixed>                     $fixtures Canned responses.
     */
    private function makeDb(array &$queries, array $fixtures): Connection
    {
        $countCall = 0;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, array $params = []) use (&$queries, $fixtures, &$countCall): mixed {
                $queries[] = [$sql, $params];

                if (str_contains($sql, 'FROM libraries WHERE id')) {
                    $row = $fixtures['library_row'] ?? null;
                    return is_array($row) ? [$row] : [];
                }
                if (str_contains($sql, 'COUNT(*) AS item_count')) {
                    // First COUNT is "before", subsequent is "after".
                    $countCall++;
                    $key = $countCall === 1 ? 'count_before' : 'count_after';
                    return [['item_count' => $fixtures[$key] ?? 0]];
                }
                if (str_contains($sql, 'SELECT id, path FROM media_items WHERE library_id')) {
                    $rows = $fixtures['prune_rows'] ?? [];
                    return is_array($rows) ? $rows : [];
                }
                if (str_contains($sql, 'NOT EXISTS') && str_contains($sql, 'c.type = ?')) {
                    $type = $params[1] ?? null;
                    if ($type === 'season') {
                        return $fixtures['childless_season'] ?? [];
                    }
                    if ($type === 'series') {
                        return $fixtures['childless_series'] ?? [];
                    }
                    return [];
                }
                if (str_starts_with($sql, 'DELETE')) {
                    return 1;
                }
                return [];
            },
        );

        return $db;
    }

    /**
     * Extract the [sql, params] pairs for DELETE statements from the recorder.
     *
     * @param list<array{0:string,1:array<int,mixed>}> $queries
     * @return list<array{0:string,1:array<int,mixed>}>
     */
    private function deletes(array $queries): array
    {
        $out = [];
        foreach ($queries as $entry) {
            if (str_starts_with($entry[0], 'DELETE')) {
                $out[] = $entry;
            }
        }
        return $out;
    }

    /**
     * E-09 cohort 5a: pins the RowMap fold of pruneRemovedItems' row decode
     * (id/path legs + synthetic-path skip) against a verbatim transcription of
     * the pre-fold ??-guarded strict ternaries (ca91c293 shape). Each vector
     * rides beside a present file so the roots-without-anything-live refusal
     * never fires and the phase guard always admits deletion.
     */
    public function testPruneRowDecodeLegsAreByteIdenticalToLegacyAcrossVectors(): void
    {
        $root = '/tmp/opencode/refactor-exec-1119/w4-root';
        @mkdir($root, 0777, true);
        $present = $root . '/present.mkv';
        file_put_contents($present, 'x');

        try {
            /** @var list<array<string, mixed>> $vectors */
            $vectors = [
                ['id' => 'g-1', 'path' => $root . '/gone.mkv'],
                ['id' => null, 'path' => $root . '/gone2.mkv'],
                ['id' => 5, 'path' => $root . '/gone3.mkv'],
                ['path' => $root . '/gone4.mkv'],
                ['id' => 'e-1', 'path' => ''],
                ['id' => 'e-2', 'path' => 3.5],
                ['id' => 's-1', 'path' => 'series:x'],
                ['id' => 'e-3'],
                [],
            ];

            foreach ($vectors as $row) {
                $deleted = [];
                $db = $this->createMock(Connection::class);
                $db->method('query')->willReturnCallback(
                    static function (string $sql, array $params = []) use ($row, $present, &$deleted) {
                        if (str_contains($sql, 'SELECT id, path FROM media_items')) {
                            return [['id' => 'p-1', 'path' => $present], $row];
                        }
                        if (str_contains($sql, 'NOT EXISTS')) {
                            return [];
                        }
                        if (str_contains($sql, 'DELETE FROM media_items')) {
                            $deleted[] = $params[0];
                            return [];
                        }
                        return [];
                    }
                );

                // Verbatim from the ca91c293 tree (root-attribution guards
                // kept out of the transcription: every vector path is under
                // the single root the invocation passes).
                $id = is_string($row['id'] ?? null) ? $row['id'] : null;
                $path = is_string($row['path'] ?? null) ? $row['path'] : '';
                $synthetic = str_starts_with($path, 'series:') || str_starts_with($path, 'season:');
                $expected = $id !== null && $path !== '' && !$synthetic && !file_exists($path) ? [$id] : [];

                $manager = new LibraryManager(
                    $db,
                    $this->createMock(MediaScanner::class),
                    $this->createMock(FolderWatcher::class),
                    $this->createMock(MusicLibraryService::class)
                );
                $prune = new ReflectionMethod(LibraryManager::class, 'pruneRemovedItems');
                $prune->setAccessible(true);

                $removed = $prune->invoke($manager, 'lib-1', [$root]);

                $this->assertSame(count($expected), $removed);
                $this->assertSame($expected, $deleted);
            }
        } finally {
            unlink($present);
            @rmdir($root);
        }
    }

    /**
     * E-09 cohort 5a: the id leg of pruneEmptyContainers, seasons leg driven
     * with six decode-domain vectors, series leg kept empty.
     */
    public function testPruneEmptyContainerRowDecodeIsByteIdenticalToLegacyAcrossVectors(): void
    {
        $childless = [
            ['id' => 'c-1'],
            ['id' => null],
            ['id' => 7],
            [],
            ['id' => ''],
            ['id' => 'c-2'],
        ];

        $deleted = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static function (string $sql, array $params = []) use ($childless, &$deleted) {
                if (str_contains($sql, 'NOT EXISTS')) {
                    return ($params[1] ?? '') === 'season' ? $childless : [];
                }
                if (str_contains($sql, 'DELETE FROM media_items')) {
                    $deleted[] = $params[0];
                    return [];
                }
                return [];
            }
        );

        // Verbatim from the ca91c293 tree.
        $expected = [];
        foreach ($childless as $row) {
            $id = is_string($row['id'] ?? null) ? $row['id'] : null;
            if ($id === null) {
                continue;
            }
            $expected[] = $id;
        }

        $manager = new LibraryManager(
            $db,
            $this->createMock(MediaScanner::class),
            $this->createMock(FolderWatcher::class),
            $this->createMock(MusicLibraryService::class)
        );
        $prune = new ReflectionMethod(LibraryManager::class, 'pruneEmptyContainers');
        $prune->setAccessible(true);

        $removed = $prune->invoke($manager, 'lib-1');

        $this->assertSame(count($expected), $removed);
        $this->assertSame($expected, $deleted);
    }
}
