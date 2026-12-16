<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Subtitles;

use Phlix\Admin\Maintenance\MaintenanceTaskRunner;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Media\Library\FolderWatcher;
use Phlix\Media\Library\ItemRepository;
use Phlix\Media\Library\LibraryManager;
use Phlix\Media\Library\MediaScanner;
use Phlix\Media\Library\PathDeduper;
use Phlix\Media\Library\ScanJobRepository;
use Phlix\Media\Music\MusicLibraryService;
use Phlix\Media\Storage\ArtworkStorage;
use Phlix\Media\Subtitles\EmbeddedSubtitleCache;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

/**
 * Tests for EmbeddedSubtitleCache (minors M-SERVER-54(a)): the persisted
 * WebVTT derivations of embedded subtitle tracks — layout, fingerprint-keyed
 * naming (invalidation idiom), traversal jail, best-effort atomic write.
 *
 * S-server-stream-32 extends the file with the eviction half of the contract:
 * deleteFor()/sweep(), the maintenance sweep task dispatching through
 * MaintenanceTaskRunner::run(), and the item-deletion hook beside the artwork
 * precedent in LibraryManager::clearArtwork() — the pair that makes
 * "extracting then deleting an item leaves no cache residue" executable.
 */
final class EmbeddedSubtitleCacheTest extends TestCase
{
    private string $baseDir = '';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->baseDir = sys_get_temp_dir() . '/phlix_subcache_' . uniqid('', true);
        mkdir($this->baseDir, 0o775, true);
    }

    #[\Override]
    protected function tearDown(): void
    {
        if (is_dir($this->baseDir)) {
            @system('rm -rf ' . escapeshellarg($this->baseDir));
        }
        parent::tearDown();
    }

    public function testPathForIsTheFingerprintKeyedPerItemLayout(): void
    {
        $cache = new EmbeddedSubtitleCache($this->baseDir);

        $path = $cache->pathFor('item-54', 2, 1730000000, 4096);

        // <base>/<itemId>/embedded-<index>-<mtime>-<size>.vtt — the source
        // fingerprint lives in the NAME, so a replaced media file can never
        // alias the previous generation's cached VTT.
        $this->assertSame($this->baseDir . '/item-54/embedded-2-1730000000-4096.vtt', $path);
    }

    public function testPathForSanitisesTheItemComponentAgainstTraversal(): void
    {
        $cache = new EmbeddedSubtitleCache($this->baseDir);

        $path = $cache->pathFor('../../etc/passwd', 0, 1, 1);

        // basename + allowlist reduce the crafted id to ONE safe component; the
        // path can never leave the base directory.
        $this->assertStringStartsWith($this->baseDir . '/', $path);
        $dirComponent = basename(dirname($path));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9._-]+$/', $dirComponent);
        $this->assertNotSame('..', $dirComponent);
    }

    public function testReadWriteRoundTripsUnderTheBase(): void
    {
        $cache = new EmbeddedSubtitleCache($this->baseDir);
        $path = $cache->pathFor('item-54', 0, 1730000001, 2048);

        $this->assertTrue($cache->write($path, "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nCached"));
        $content = $cache->read($path);

        $this->assertNotNull($content);
        $this->assertStringStartsWith('WEBVTT', (string) $content);
        // The atomic idiom leaves no scratch files behind.
        $this->assertSame([], glob(dirname($path) . '/*.tmp.*'));
    }

    public function testReadRefusesPathsOutsideTheJail(): void
    {
        $cache = new EmbeddedSubtitleCache($this->baseDir);

        $outside = tempnam(sys_get_temp_dir(), 'phlix-jail-');
        $this->assertIsString($outside);
        file_put_contents($outside, 'WEBVTT secret-outside');

        try {
            $this->assertNull($cache->read($outside));
            $this->assertNull($cache->read(''));
            $this->assertNull($cache->read($this->baseDir . '/missing/embedded-0-1-1.vtt'));

            // Shared-PREFIX sibling: a raw string that merely starts with the
            // base must still be refused — the jail compares at DIRECTORY
            // granularity, not by bare prefix.
            $sibling = $this->baseDir . '_sibling';
            mkdir($sibling, 0o775, true);
            file_put_contents($sibling . '/embedded-0-1-1.vtt', 'WEBVTT sibling');
            $this->assertNull($cache->read($sibling . '/embedded-0-1-1.vtt'));
        } finally {
            @unlink($outside);
            @system('rm -rf ' . escapeshellarg($this->baseDir . '_sibling'));
        }
    }

    public function testWriteFailureIsFalseNotThrown(): void
    {
        $cache = new EmbeddedSubtitleCache($this->baseDir);

        // A path whose parent is an EXISTING FILE can never be created — the
        // best-effort contract is a false return, never an exception that
        // would turn a playable subtitle into a 500.
        $blocker = $this->baseDir . '/blocker';
        file_put_contents($blocker, 'not a directory');

        $this->assertFalse($cache->write($blocker . '/embedded-0-1-1.vtt', 'WEBVTT'));
    }

    // -----------------------------------------------------------------
    // Eviction (S-server-stream-32): deleteFor / sweep / task / hook
    // -----------------------------------------------------------------

    public function testDeleteForPurgesTheWholeItemDirectory(): void
    {
        $cache = new EmbeddedSubtitleCache($this->baseDir);

        $fresh = $cache->pathFor('item-9', 0, 1730000000, 10);
        $this->assertTrue($cache->write($fresh, "WEBVTT\n\nfresh"));
        // An aged generation and a crashed-write tmp file ride along — the
        // per-item purge removes EVERYTHING in the item's directory, the same
        // "delete the item's whole cache dir" shape ArtworkStorage uses.
        $aged = $cache->pathFor('item-9', 1, 1, 1);
        file_put_contents($aged, "WEBVTT\n\naged");
        touch($aged, time() - 900);
        $scratch = dirname($fresh) . '/embedded-2-3-4.vtt.tmp.4242';
        file_put_contents($scratch, 'WEBVTT scratch');

        // Another item's cache must survive, untouched.
        $other = $cache->pathFor('item-10', 0, 1730000000, 10);
        $this->assertTrue($cache->write($other, 'WEBVTT other'));

        $removed = $cache->deleteFor('item-9');

        $this->assertSame(3, $removed);
        $this->assertDirectoryDoesNotExist(dirname($fresh));
        $this->assertFileExists($other);
        $this->assertDirectoryExists(dirname($other));
    }

    public function testDeleteForIsIdempotentAndCannotEscapeTheJail(): void
    {
        $cache = new EmbeddedSubtitleCache($this->baseDir);

        // Never-extracted item: a no-op returning zero, never an error.
        $this->assertSame(0, $cache->deleteFor('never-had-one'));

        // A crafted id collapses to ONE safe component inside the jail; the
        // shared-PREFIX sibling directory outside it is never touched.
        $sibling = $this->baseDir . '_sibling';
        mkdir($sibling, 0o775, true);
        file_put_contents($sibling . '/passwd.vtt', 'WEBVTT sibling');

        try {
            $this->assertSame(0, $cache->deleteFor('../' . basename($sibling) . '/passwd'));
            $this->assertFileExists($sibling . '/passwd.vtt');
        } finally {
            @system('rm -rf ' . escapeshellarg($sibling));
        }
    }

    public function testSweepReclaimsTtlExpiredEntriesAndKeepsEverythingElse(): void
    {
        $cache = new EmbeddedSubtitleCache($this->baseDir);

        $aged = $cache->pathFor('item-old', 0, 1730000000, 10);
        $this->assertTrue($cache->write($aged, 'WEBVTT aged'));
        touch($aged, time() - 900);
        $agedTmp = dirname($aged) . '/embedded-1-2-3.vtt.tmp.99';
        file_put_contents($agedTmp, 'WEBVTT scratch');
        touch($agedTmp, time() - 900);

        $fresh = $cache->pathFor('item-new', 0, 1730000000, 10);
        $this->assertTrue($cache->write($fresh, 'WEBVTT fresh'));

        // A foreign-named file (not a cache entry) is kept — so its directory
        // is kept — even when older than the TTL: the sweep only reclaims the
        // names THIS cache's own layout can mint.
        $foreignHome = dirname($cache->pathFor('item-foreign', 0, 1, 1));
        mkdir($foreignHome, 0o775, true);
        $foreign = $foreignHome . '/notes.txt';
        file_put_contents($foreign, 'not a cache entry');
        touch($foreign, time() - 900);

        $removed = $cache->sweep(600);

        $this->assertSame(2, $removed);
        $this->assertDirectoryDoesNotExist(dirname($aged));
        $this->assertFileExists($fresh);
        $this->assertFileExists($foreign);
    }

    public function testSweepClampsNonPositiveTtlAndToleratesMissingBase(): void
    {
        // A base directory that was never created: zero, no error — the sweep
        // must never be the thing that breaks a maintenance tick.
        $missing = new EmbeddedSubtitleCache($this->baseDir . '_absent');
        $this->assertSame(0, $missing->sweep(600));

        // ttl <= 0 clamps the cutoff to "now": everything strictly older than
        // this instant goes; nothing older is created by this test.
        $cache = new EmbeddedSubtitleCache($this->baseDir);
        $aged = $cache->pathFor('item-old', 0, 1730000000, 10);
        $this->assertTrue($cache->write($aged, 'WEBVTT aged'));
        touch($aged, time() - 900);

        $this->assertSame(1, $cache->sweep(-900));
        $this->assertDirectoryDoesNotExist(dirname($aged));
    }

    public function testMaintenanceSweepTaskDispatchesThroughTheRunner(): void
    {
        $cache = new EmbeddedSubtitleCache($this->baseDir);
        $aged = $cache->pathFor('item-task', 0, 1730000000, 10);
        $this->assertTrue($cache->write($aged, 'WEBVTT aged'));
        touch($aged, time() - 900);

        $runner = new MaintenanceTaskRunner(
            $this->createMock(Connection::class),
            $this->createMock(ScanJobRepository::class),
            $this->createMock(PathDeduper::class),
            null,
            $cache,
        );

        $this->assertSame(
            ['removed' => 1, 'ttl_seconds' => 300],
            $runner->run(MaintenanceTaskRunner::SWEEP_EMBEDDED_SUBTITLES, ['ttl_seconds' => 300]),
        );
        $this->assertDirectoryDoesNotExist(dirname($aged));
    }

    public function testMaintenanceSweepTaskFailsLoudlyWhenCacheUnwired(): void
    {
        $runner = new MaintenanceTaskRunner(
            $this->createMock(Connection::class),
            $this->createMock(ScanJobRepository::class),
            $this->createMock(PathDeduper::class),
        );

        // The honest answer when the dependency is not wired: a loud failure
        // the queue records as a failed job — never a silently-empty success
        // that would let TTL-expired residue masquerade as reclaimed.
        $this->expectException(\RuntimeException::class);
        $runner->run(MaintenanceTaskRunner::SWEEP_EMBEDDED_SUBTITLES);
    }

    public function testDeletingAnItemPurgesItsSubtitleCacheBesideItsArtwork(): void
    {
        LoggerFactory::init(__DIR__ . '/../../../../config/logger.php');

        $cache = new EmbeddedSubtitleCache($this->baseDir);
        // "Extracting" first: a cached VTT exists for item i1, plus an aged
        // generation and a scratch file — exactly the residue class this step
        // exists to clear.
        $extracted = $cache->pathFor('i1', 0, 1730000000, 10);
        $this->assertTrue($cache->write($extracted, 'WEBVTT extracted'));
        $aged = $cache->pathFor('i1', 1, 1, 1);
        file_put_contents($aged, 'WEBVTT aged');
        touch($aged, time() - 900);
        $scratch = dirname($extracted) . '/embedded-9-9-9.vtt.tmp.7';
        file_put_contents($scratch, 'WEBVTT scratch');
        // An unrelated item's cache must survive the op.
        $kept = $cache->pathFor('other-item', 0, 1730000000, 10);
        $this->assertTrue($cache->write($kept, 'WEBVTT kept'));

        $cleared = [];
        $artwork = $this->createMock(ArtworkStorage::class);
        $artwork
            ->method('deleteItemArtwork')
            ->willReturnCallback(function (string $id) use (&$cleared): void {
                $cleared[] = $id;
            });

        $processed = $this->makeManagerWith($cache, $artwork)->clearArtwork('lib-1');

        $this->assertSame(2, $processed);
        $this->assertSame(['i1', 'i2'], $cleared);
        // Extracting then deleting an item leaves NO cache residue: i1's whole
        // directory (aged + fresh + tmp) is gone; i2 never had one; the
        // unrelated item is untouched.
        $this->assertDirectoryDoesNotExist($this->baseDir . '/i1');
        $this->assertDirectoryDoesNotExist($this->baseDir . '/i2');
        $this->assertFileExists($kept);
    }

    public function testItemPurgeStaysFailSoftWhenNoSubtitleCacheIsWired(): void
    {
        LoggerFactory::init(__DIR__ . '/../../../../config/logger.php');

        $cache = new EmbeddedSubtitleCache($this->baseDir);
        $extracted = $cache->pathFor('i1', 0, 1730000000, 10);
        $this->assertTrue($cache->write($extracted, 'WEBVTT extracted'));

        $cleared = [];
        $artwork = $this->createMock(ArtworkStorage::class);
        $artwork
            ->method('deleteItemArtwork')
            ->willReturnCallback(function (string $id) use (&$cleared): void {
                $cleared[] = $id;
            });

        // The back-compat shape: no cache injected at all. The artwork op must
        // still complete normally — the missing secondary cache never vetoes it.
        $processed = $this->makeManagerWith($cache, $artwork, withCache: false)->clearArtwork('lib-1');

        $this->assertSame(2, $processed);
        $this->assertSame(['i1', 'i2'], $cleared);
        $this->assertFileExists($extracted);
    }

    /**
     * LibraryManager wired exactly like the maintenance caller: real cache for
     * the item dirs, mocked repositories and artwork storage over a stubbed
     * libraries/media_items query connection (the LibraryManagerTest shape).
     */
    private function makeManagerWith(
        ?EmbeddedSubtitleCache $cache,
        ArtworkStorage $artwork,
        bool $withCache = true
    ): LibraryManager {
        $items = $this->createMock(ItemRepository::class);
        $items
            ->method('getByLibrary')
            ->willReturnCallback(
                static fn (string $libraryId, int $limit, int $offset): array => $offset === 0
                    ? [
                        [
                            'id' => 'i1',
                            'path' => '/media/a.mkv',
                            'metadata' => [
                                'title' => 'A',
                                'overview' => 'keep me',
                                'poster_url' => '/api/v1/artwork/i1?size=w500',
                            ],
                        ],
                        [
                            'id' => 'i2',
                            'path' => '/media/b.mkv',
                            'metadata' => ['title' => 'B'],
                        ],
                    ]
                    : []
            );
        return new LibraryManager(
            $this->makeDb(),
            $this->createMock(MediaScanner::class),
            $this->createMock(FolderWatcher::class),
            $this->createMock(MusicLibraryService::class),
            null,
            $items,
            $artwork,
            $withCache ? $cache : null,
        );
    }

    /**
     * Connection stub answering the two queries clearArtwork performs: the
     * library row lookup and the item-count progress query.
     */
    private function makeDb(): Connection
    {
        $db = $this->createMock(Connection::class);
        $db
            ->method('query')
            ->willReturnCallback(
                static function (string $sql, array $params = []): array {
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
                        return [['item_count' => 2]];
                    }

                    return [];
                }
            );

        return $db;
    }
}
