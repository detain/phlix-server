<?php

/**
 * Phlix media server component: Media.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Support;

use Phlix\Common\Logger\LoggerFactory;
use Phlix\Media\CollectionJob;
use Phlix\Media\CollectionJobStore;
use Phlix\Media\Metadata\Writer\MetadataWriteJob;
use Phlix\Media\Metadata\Writer\MetadataWriteJobStore;
use Phlix\Media\SimilarityJob;
use Phlix\Media\SimilarityJobStore;
use Phlix\Media\Support\JsonJobStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * D-10 / S-server-library-07 format contract: the on-disk grammar shared by
 * the three JSON job stores (SimilarityJobStore, CollectionJobStore,
 * MetadataWriteJobStore), upgraded to the file-queue substrate law.
 *
 * Grammar pinned (S-server-library-07):
 *   file name  : {queueDir}/{%020d-microsecond enqueue stamp}-{itemId percent
 *                -encoded to [a-zA-Z0-9-]}{.job.json}. The name stamp is THE
 *                queue-time authority (single copy, finding -047); every byte
 *                outside [a-zA-Z0-9-] becomes %XX uppercase hex — injective,
 *                no glob metachars, no traversal (-042).
 *   payload    : json_encode($job->toArray(), JSON_THROW_ON_ERROR) . "\n"
 *                — ONE line plus the empty tail after the final \n. The old
 *                second (microtime float) line is gone for new writes; legacy
 *                two-line files still parse through the same first-line reader.
 *   write      : rename-atomic — content lands in a dot-named .{16hex}.tmp
 *                that is renamed into its final name, so a final name is
 *                never observed half-written (-005); the write throws if it
 *                could not persist. Enqueue is idempotent per item id and
 *                NEVER rewrites an existing payload.
 *   drain      : oldest first by NAME: legacy (unstamped) names drain before
 *                stamped names (they predate the deploy), stamped names in
 *                strcmp order (fixed-width stamp = chronological). No file is
 *                ever read to order the queue (-008/-021 comparator death).
 *                Dequeue claims by renaming pending -> {name}.inflight.{claim}
 *                (-012; the digit tail is invisible to every pending glob);
 *                an unreadable claimed entry is LEFT in
 *                flight and logged, never deleted (-021 fail-closed); a
 *                corrupt first line drops the entry and nulls exactly that
 *                one dequeue call.
 *   complete   : keys on the dequeued in-flight token first (same process),
 *                falling back to a name scan (cross-process / never-dequeued)
 *                so a re-enqueue mid-job is never reaped by completion (-019).
 *   eviction   : at count >= MAX_QUEUE_SIZE the enqueue drops the OLDEST
 *                drain-order victim (legacy bucket first, then lowest stamp —
 *                never the lexicographically-first newcomer-adjacent name)
 *                BEFORE the newcomer is written and LOGS the dropped id (-020).
 *   ladder     : a failed run calls failAndRequeue() — the claimed entry
 *                re-queues at the tail with a fresh stamp up to
 *                MAX_FAILED_ATTEMPTS (3) consecutive failures counted in a
 *                dot-named `.{id}.attempts` sidecar, then is preserved as a
 *                `{pending-basename}.deadletter` file; neither kind matches
 *                any queue glob, complete() resets the counter, clear()
 *                sweeps the residue (finding -013).
 *
 * The legacy-bytes legs write with a verbatim copy of the pre-fold clone
 * writer, never through store code: a file written by the old generation must
 * drain through the new one (rolling-deploy back-compat vector).
 *
 * File modes: the family never chmods payload files, so no mode is asserted;
 * umask default applies.
 */
final class JsonJobStoreFormatTest extends TestCase
{
    /** @var list<string> temp queue dirs swept in tearDown */
    private array $tmpQueues = [];

    /** @var list<string> logger-config/log dirs swept in tearDown */
    private array $logDirs = [];

    /** The trio union — the exact surface the fold must keep identical. */
    private const STORE_SIMILARITY = SimilarityJobStore::class;
    private const STORE_COLLECTION = CollectionJobStore::class;
    private const STORE_METADATA_WRITE = MetadataWriteJobStore::class;

    #[\Override]
    protected function tearDown(): void
    {
        LoggerFactory::reset();
        // PHPUnit 12.5.50 captures error_log per test: leave the factory
        // configured (repo handlers) instead of bare, so a later resolve in
        // this child never fires the once-014 belt notice as test output.
        \Phlix\Common\Logger\LoggerFactory::init(dirname(__DIR__, 4) . '/config/logger.php');
        foreach ($this->logDirs as $dir) {
            if (is_dir($dir)) {
                foreach ((array) glob($dir . '/*') as $file) {
                    if (is_string($file) && is_file($file)) {
                        @unlink($file);
                    }
                }
                @rmdir($dir);
            }
        }
        $this->logDirs = [];
        foreach ($this->tmpQueues as $dir) {
            if (is_dir($dir)) {
                foreach (array_merge((array) glob($dir . '/*'), (array) glob($dir . '/.*')) as $file) {
                    if (is_string($file) && is_file($file)) {
                        @chmod($file, 0644);
                        @unlink($file);
                    }
                }
                @rmdir($dir);
            }
        }
        $this->tmpQueues = [];
        parent::tearDown();
    }

    /**
     * @return array<string, array{0: class-string}>
     */
    public static function storeClassProvider(): array
    {
        return [
            'similarity' => [self::STORE_SIMILARITY],
            'collection' => [self::STORE_COLLECTION],
            'metadata_write' => [self::STORE_METADATA_WRITE],
        ];
    }

    private function makeStore(string $class): SimilarityJobStore|CollectionJobStore|MetadataWriteJobStore
    {
        $dir = sys_get_temp_dir() . '/phlix_d10_' . bin2hex(random_bytes(6));

        return $this->makeStoreAt($class, $dir);
    }

    /**
     * Build a store over an EXISTING dir (crash-simulation legs) and register it for cleanup.
     */
    private function makeStoreAt(
        string $class,
        string $dir
    ): SimilarityJobStore|CollectionJobStore|MetadataWriteJobStore {
        $this->tmpQueues[] = $dir;

        if ($class === self::STORE_SIMILARITY) {
            return new SimilarityJobStore($dir);
        }
        if ($class === self::STORE_COLLECTION) {
            return new CollectionJobStore($dir);
        }

        return new MetadataWriteJobStore($dir);
    }

    private function dirOf(SimilarityJobStore|CollectionJobStore|MetadataWriteJobStore $store): string
    {
        if ($store instanceof SimilarityJobStore) {
            // Similarity has no public getQueueDir() (unlike its two siblings)
            // — the fold must not silently GROW its public surface.
            $property = new \ReflectionProperty($store, 'queueDir');

            return (string) $property->getValue($store);
        }

        return $store->getQueueDir();
    }

    private function enqueueFor(
        SimilarityJobStore|CollectionJobStore|MetadataWriteJobStore $store,
        string $itemId
    ): void {
        if ($store instanceof SimilarityJobStore) {
            $store->enqueue(new SimilarityJob($itemId, 'lib-1'));

            return;
        }
        if ($store instanceof CollectionJobStore) {
            $store->enqueue(new CollectionJob($itemId));

            return;
        }

        $store->enqueue(new MetadataWriteJob($itemId, 'lib-1'));
    }

    /**
     * @return array<string, mixed>|null the drained job as its raw payload array
     */
    private function dequeueFor(
        SimilarityJobStore|CollectionJobStore|MetadataWriteJobStore $store
    ): ?array {
        $job = null;

        if ($store instanceof SimilarityJobStore) {
            $job = $store->dequeue();
        } elseif ($store instanceof CollectionJobStore) {
            $job = $store->dequeue();
        } else {
            $job = $store->dequeue();
        }

        return $job?->toArray();
    }

    private function soleJobFile(string $dir): string
    {
        $files = (array) glob($dir . '/*.job.json');
        $this->assertCount(1, $files, 'exactly one payload file on disk');

        return (string) $files[0];
    }

    /**
     * The bound the eviction leg must honour. Post-fold this is the BASE's own
     * private MAX_QUEUE_SIZE (single source); the fold-census test below pins
     * that the concrete stores re-declare neither the bound nor the extension.
     */
    private function maxQueueSize(): int
    {
        $constant = (new \ReflectionClass(JsonJobStore::class))->getReflectionConstant('MAX_QUEUE_SIZE');
        $this->assertNotFalse($constant, 'the base declares MAX_QUEUE_SIZE');

        return (int) $constant->getValue();
    }

    /**
     * Point LoggerFactory's MEDIA channel at a throwaway stream log for the
     * rest of this test (estate captured-logger pattern, reset in tearDown()).
     */
    private function armLogCapture(): string
    {
        LoggerFactory::reset();
        // PHPUnit 12.5.50 captures error_log per test: leave the factory
        // configured (repo handlers) instead of bare, so a later resolve in
        // this child never fires the once-014 belt notice as test output.
        \Phlix\Common\Logger\LoggerFactory::init(dirname(__DIR__, 4) . '/config/logger.php');
        $dir = sys_get_temp_dir() . '/phlix_d10_log_' . uniqid('', true);
        mkdir($dir, 0700, true);
        $this->logDirs[] = $dir;
        $path            = $dir . '/app.log';
        file_put_contents(
            $dir . '/logger.php',
            "<?php\nreturn [\n"
            . "    'default' => 'file',\n"
            . "    'handlers' => [\n"
            . "        'file' => [\n"
            . "            'type' => 'stream',\n"
            . "            'path' => " . var_export($path, true) . ",\n"
            . "            'level' => 'debug',\n"
            . "        ],\n"
            . "    ],\n"
            . "];\n"
        );
        LoggerFactory::init($dir . '/logger.php');

        return $path;
    }

    /**
     * The pending-name grammar re-implemented for fixtures that must plant
     * EXACT stamped names (ordering/eviction legs). Mirrors the production
     * sanitizer: every byte outside [a-zA-Z0-9-] becomes %XX uppercase hex.
     */
    private function pendingName(string $itemId, float $stampSeconds): string
    {
        $sanitized = preg_replace_callback(
            '/[^a-zA-Z0-9-]/',
            static fn (array $match): string => sprintf('%%%02X', ord($match[0])),
            $itemId
        );

        return sprintf('%020d-%s.job.json', (int) round($stampSeconds * 1000000), (string) $sanitized);
    }

    /**
     * Verbatim copy of the PRE-FOLD clone writer (the trio shipped this exact
     * expression); used only to mint legacy bytes for the read-compat legs.
     *
     * @param array<string, mixed> $payload
     */
    private function writeLegacyJobFile(string $dir, string $fileName, array $payload, float $timestamp): void
    {
        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        file_put_contents($dir . '/' . $fileName, $json . "\n" . $timestamp . "\n", LOCK_EX);
    }

    /**
     * D-10 fold census: the format constants live on the base ONLY.
     *
     * PHP does not reflect a parent's PRIVATE constants through a child class,
     * so getReflectionConstant() returning false on each concrete store is
     * proof that the store re-declares nothing — the grammar has exactly one
     * declaration site after the fold.
     */
    public function testFoldCensusTheStoresDeclareTheFormatConstantsOnTheBaseOnly(): void
    {
        $base = new \ReflectionClass(JsonJobStore::class);

        $ext = $base->getReflectionConstant('JOB_EXT');
        $bound = $base->getReflectionConstant('MAX_QUEUE_SIZE');
        $this->assertNotFalse($ext);
        $this->assertNotFalse($bound);
        $this->assertSame('.job.json', $ext->getValue());
        $this->assertSame(1000, $bound->getValue());
        $this->assertTrue($ext->isPrivate(), 'the extension is base-internal');
        $this->assertTrue($bound->isPrivate(), 'the bound is base-internal');
        $this->assertSame(JsonJobStore::class, $ext->getDeclaringClass()->getName());
        $this->assertSame(JsonJobStore::class, $bound->getDeclaringClass()->getName());

        foreach ([self::STORE_SIMILARITY, self::STORE_COLLECTION, self::STORE_METADATA_WRITE] as $class) {
            $store = new \ReflectionClass($class);
            $this->assertFalse(
                $store->getReflectionConstant('JOB_EXT'),
                $class . ' must not re-declare the extension constant'
            );
            $this->assertFalse(
                $store->getReflectionConstant('MAX_QUEUE_SIZE'),
                $class . ' must not re-declare the queue bound'
            );
            $this->assertFalse(
                $store->getReflectionConstant('MAX_FAILED_ATTEMPTS'),
                $class . ' must not re-declare the ladder bound'
            );
            $this->assertFalse(
                $store->getReflectionConstant('ATTEMPTS_EXT'),
                $class . ' must not re-declare the attempts sidecar suffix'
            );
            $this->assertFalse(
                $store->getReflectionConstant('DEADLETTER_EXT'),
                $class . ' must not re-declare the dead-letter suffix'
            );
        }

        // S-server-library-08: the requeue ladder is engine law — its
        // constants live on the base alone, same invisibility proof.
        $bound = $base->getReflectionConstant('MAX_FAILED_ATTEMPTS');
        $sidecar = $base->getReflectionConstant('ATTEMPTS_EXT');
        $dead = $base->getReflectionConstant('DEADLETTER_EXT');
        $this->assertNotFalse($bound);
        $this->assertNotFalse($sidecar);
        $this->assertNotFalse($dead);
        $this->assertSame(3, $bound->getValue(), 'the ladder bound matches StreamProbeJob::MAX_ATTEMPTS');
        $this->assertSame('.attempts', $sidecar->getValue());
        $this->assertSame('.deadletter', $dead->getValue());
        $this->assertTrue($bound->isPrivate());
        $this->assertTrue($sidecar->isPrivate());
        $this->assertTrue($dead->isPrivate());
        $this->assertSame(JsonJobStore::class, $bound->getDeclaringClass()->getName());
        $this->assertSame(JsonJobStore::class, $sidecar->getDeclaringClass()->getName());
        $this->assertSame(JsonJobStore::class, $dead->getDeclaringClass()->getName());
    }

    #[DataProvider('storeClassProvider')]
    public function testEnqueueWritesThePinnedPayloadGrammar(string $class): void
    {
        $store = $this->makeStore($class);
        $dir = $this->dirOf($store);

        $this->enqueueFor($store, 'alpha');

        $path = $this->soleJobFile($dir);
        $this->assertMatchesRegularExpression(
            '/^\d{20}-alpha\.job\.json$/',
            basename($path),
            'name is the zero-padded microsecond enqueue stamp, a dash, and the id'
        );

        $bytes = (string) file_get_contents($path);

        $this->assertStringEndsWith("\n", $bytes, 'payload ends with a trailing newline');

        $lines = explode("\n", $bytes);
        $this->assertCount(2, $lines, 'one JSON line plus the empty tail after the final \n');
        $this->assertSame('', $lines[1], 'no second content line — the NAME stamp is the single time authority');

        $expectedPayload = $class === self::STORE_COLLECTION
            ? ['item_id' => 'alpha']
            : ['item_id' => 'alpha', 'library_id' => 'lib-1'];

        $this->assertSame(
            json_encode($expectedPayload, JSON_THROW_ON_ERROR),
            $lines[0],
            'line 1 is the byte-exact JSON payload — the identity anchor for the fold'
        );
    }

    #[DataProvider('storeClassProvider')]
    public function testFileNameIsInjectivePercentEncodingInsideTheQueueDir(string $class): void
    {
        $store = $this->makeStore($class);
        $dir = $this->dirOf($store);

        $this->enqueueFor($store, "../../etc/passwd\x00w3");

        // Percent-encoding is injective and emits only [a-zA-Z0-9%-]: the two
        // traversal pairs become %2E%2E%2F twice, the NUL becomes %00. Pinned
        // as a literal suffix, NOT through the production regex — a
        // re-implementation here would drift unnoticed (the leading stamp is
        // wall-clock so only the suffix is pinned).
        $suffix = '-%2E%2E%2F%2E%2E%2Fetc%2Fpasswd%00w3.job.json';
        $files = (array) glob($dir . '/*' . $suffix);
        $this->assertCount(1, $files, 'exactly one file, name ends in the pinned encoding');
        $this->assertMatchesRegularExpression(
            '/^\d{20}' . preg_quote($suffix, '/') . '$/',
            basename((string) $files[0])
        );
        $this->assertStringStartsWith($dir . '/', (string) $files[0]);
        $this->assertSame([$dir . '/' . basename((string) $files[0])], (array) glob($dir . '/*.job.json'));

        // An underscore does NOT survive this sanitizer (it is outside
        // [a-zA-Z0-9-]), and space/dash/underscore now produce DISTINCT names
        // — unlike the OLD '_'-collapse where 'a_b', 'a-b'… collided.
        $this->enqueueFor($store, 'a b');
        $this->enqueueFor($store, 'a-b');
        $this->enqueueFor($store, 'a_b');
        $names = array_map('basename', (array) glob($dir . '/*.job.json'));
        $this->assertCount(4, array_unique($names), 'space/dash/underscore ids never collide on disk');
        $suffixes = array_map(static fn (string $name): string => substr($name, 21), $names);
        $this->assertContains('a%20b.job.json', $suffixes);
        $this->assertContains('a%5Fb.job.json', $suffixes, 'underscore percent-encodes (injective law)');
        $this->assertContains('a-b.job.json', $suffixes, 'the dash is the only punctuation kept');
    }

    #[DataProvider('storeClassProvider')]
    public function testReEnqueueNeverRewritesThePayloadBytes(string $class): void
    {
        $store = $this->makeStore($class);
        $dir = $this->dirOf($store);

        $this->enqueueFor($store, 'alpha');
        $path = $this->soleJobFile($dir);
        $beforeBytes = (string) file_get_contents($path);
        clearstatcache(true, $path);
        $beforeMtime = (int) filemtime($path);

        // One full second so any rewrite would move mtime past second granularity.
        usleep(1200000);
        $this->enqueueFor($store, 'alpha');

        $this->assertSame($beforeBytes, (string) file_get_contents($path), 'bytes untouched');
        clearstatcache(true, $path);
        $this->assertSame($beforeMtime, (int) filemtime($path), 'mtime untouched — enqueue returned early');
        $this->assertSame(1, $store->queueSize());
    }

    #[DataProvider('storeClassProvider')]
    public function testLegacyCloneBytesDrainThroughTheStore(string $class): void
    {
        $store = $this->makeStore($class);
        $dir = $this->dirOf($store);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $payload = $class === self::STORE_COLLECTION
            ? ['item_id' => 'legacy-one']
            : ['item_id' => 'legacy-one', 'library_id' => 'lib-1'];

        $this->writeLegacyJobFile($dir, 'legacy-one.job.json', $payload, microtime(true));

        $restored = $this->dequeueFor($store);
        $this->assertNotNull($restored, 'legacy bytes must be readable by this generation');
        $this->assertSame($payload, $restored);
        $this->assertFileDoesNotExist($dir . '/legacy-one.job.json', 'drain removes the file');
    }

    /**
     * Rolling-deploy ordering law: legacy (unstamped) names predate any stamped
     * write, so they drain FIRST regardless of strcmp against stamped names.
     */
    #[DataProvider('storeClassProvider')]
    public function testLegacyNamesDrainBeforeStampedNames(string $class): void
    {
        $store = $this->makeStore($class);
        $dir = $this->dirOf($store);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $this->enqueueFor($store, 'stamped-one');
        $payload = $class === self::STORE_COLLECTION
            ? ['item_id' => 'legacy-first']
            : ['item_id' => 'legacy-first', 'library_id' => 'lib-1'];
        $this->writeLegacyJobFile($dir, 'legacy-first.job.json', $payload, microtime(true));

        $first = $this->dequeueFor($store);
        $second = $this->dequeueFor($store);
        $this->assertSame('legacy-first', $first['item_id'] ?? null, 'old-generation work drains first');
        $this->assertSame('stamped-one', $second['item_id'] ?? null);
    }

    /**
     * New-writer bytes must satisfy the LEGACY reader algorithm too. The reader
     * is re-implemented here verbatim from the pre-fold clone dequeue leg
     * (read, trim, explode, lines[0], json_decode, fromArray) so both
     * directions of the compatibility claim are proven inside one test.
     */
    #[DataProvider('storeClassProvider')]
    public function testCurrentWriterBytesParseThroughTheLegacyReaderAlgorithm(string $class): void
    {
        $store = $this->makeStore($class);
        $dir = $this->dirOf($store);

        $this->enqueueFor($store, 'alpha');

        $content = file_get_contents($this->soleJobFile($dir));
        $this->assertIsString($content);

        // Verbatim pre-fold reader leg.
        $lines = explode("\n", trim($content));
        $json = $lines[0] ?? '';
        $this->assertNotSame('', $json);
        /** @var array<string, mixed> $data */
        $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        $legacyParsed = $class === self::STORE_COLLECTION
            ? CollectionJob::fromArray($data)
            : ($class === self::STORE_SIMILARITY
                ? SimilarityJob::fromArray($data)
                : MetadataWriteJob::fromArray($data));

        $expectedPayload = $class === self::STORE_COLLECTION
            ? ['item_id' => 'alpha']
            : ['item_id' => 'alpha', 'library_id' => 'lib-1'];
        $this->assertSame($expectedPayload, $legacyParsed->toArray());
    }

    #[DataProvider('storeClassProvider')]
    public function testDequeueOrdersByEnqueueStampInFileNameNotByItemName(string $class): void
    {
        $store = $this->makeStore($class);

        // 'zzz' enqueued first (older stamp) — lexicographic NAME order would
        // drain 'aaa' first; the fixed-width stamp in the file name pins FIFO.
        $this->enqueueFor($store, 'zzz');
        usleep(1500000);
        $this->enqueueFor($store, 'aaa');

        $first = $this->dequeueFor($store);
        $second = $this->dequeueFor($store);
        $this->assertSame('zzz', $first['item_id'] ?? null, 'FIFO is the enqueue stamp encoded in the name');
        $this->assertSame('aaa', $second['item_id'] ?? null);
        $this->assertNull($this->dequeueFor($store), 'drained queue yields null');
        $this->assertSame(0, $store->queueSize());
    }

    #[DataProvider('storeClassProvider')]
    public function testCorruptEntryNullsExactlyOneCallAndIsDropped(string $class): void
    {
        $store = $this->makeStore($class);
        $dir = $this->dirOf($store);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        // Corrupt legacy-named file sorts FIRST; a good stamped job sits behind it.
        file_put_contents($dir . '/broken.job.json', "not-json\n123\n", LOCK_EX);
        $this->enqueueFor($store, 'good');

        $this->assertNull($this->dequeueFor($store), 'corrupt entry reads as an empty dequeue');
        $this->assertFileDoesNotExist($dir . '/broken.job.json', 'the corrupt file is dropped');
        $this->assertSame(1, $store->queueSize(), 'the walk stops at the dropped entry — one call, one job');
        $restored = $this->dequeueFor($store);
        $this->assertSame('good', $restored['item_id'] ?? null, 'the next call drains the good job');
    }

    #[DataProvider('storeClassProvider')]
    public function testEmptyPayloadLineDequeuesNullAndIsDropped(string $class): void
    {
        $store = $this->makeStore($class);
        $dir = $this->dirOf($store);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        file_put_contents($dir . '/emptyone.job.json', "\n456\n", LOCK_EX);

        $this->assertNull($this->dequeueFor($store));
        $this->assertFileDoesNotExist($dir . '/emptyone.job.json');
    }

    /**
     * Finding -021 (fail-closed decode): an entry the worker cannot READ is
     * left in flight and logged — never silently deleted. Job loss by
     * unreadability was the old code's quiet data-destroyer.
     */
    #[DataProvider('storeClassProvider')]
    public function testUnreadableEntryIsLeftInFlightAndNeverDeleted(string $class): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('chmod-000 does not block root reads');
        }

        $store = $this->makeStore($class);
        $dir = $this->dirOf($store);

        $this->enqueueFor($store, 'alpha');
        $path = $this->soleJobFile($dir);
        chmod($path, 0000);

        $this->assertNull($this->dequeueFor($store), 'unreadable entry drains as null…');
        $this->assertSame(0, $store->queueSize(), '…the claim is invisible to the pending count…');

        $claims = (array) glob($dir . '/*.inflight.*');
        $this->assertCount(1, $claims, '…but the claimed entry SURVIVES in flight (fail-closed)');
        $this->assertStringContainsString('alpha.job.json.inflight.', (string) $claims[0]);

        // A fresh claim is NOT reaped; once its claim stamp ages out the boot
        // reap puts it back and the job drains — kill-mid-dequeue recovery.
        $this->assertSame(0, $store->reapStaleInFlight(), 'fresh claims are left alone');
        chmod((string) $claims[0], 0644);

        $stale = (string) $claims[0];
        $moved = $dir . '/' . basename($path) . '.inflight.00000000000000000001';
        rename($stale, $moved);
        $this->assertSame(1, $store->reapStaleInFlight(), 'stale claim is re-queued');
        $restored = $this->dequeueFor($store);
        $this->assertSame('alpha', $restored['item_id'] ?? null, 'the job survives the unreadable interval');
    }

    /**
     * Finding -012: a dequeue claim renames the pending file to an in-flight
     * name invisible to every glob; the lazy boot reap on a FRESH instance's
     * first dequeue re-queues aged claims without any explicit call.
     */
    #[DataProvider('storeClassProvider')]
    public function testDequeueClaimsByRenameAndFreshInstanceDrainsAgedClaimOnBoot(string $class): void
    {
        $store = $this->makeStore($class);
        $dir = $this->dirOf($store);

        $this->enqueueFor($store, 'alpha');
        $path = $this->soleJobFile($dir);
        $pendingBasename = basename($path);

        $job = $this->dequeueFor($store);
        $this->assertSame('alpha', $job['item_id'] ?? null);

        $claims = (array) glob($dir . '/*.inflight.*');
        $this->assertCount(1, $claims, 'dequeue renamed pending -> in-flight');
        $this->assertStringContainsString($pendingBasename, (string) $claims[0]);
        $this->assertSame(0, $store->queueSize(), 'in-flight is invisible to queueSize');
        $this->assertFalse($store->isEnqueued('alpha'), '…and to isEnqueued (pending-only law)');

        // Crash simulation: age the claim, then hand the dir to a NEW store
        // instance over it — its first dequeue must reap and drain the job.
        $aged = $dir . '/' . $pendingBasename . '.inflight.00000000000000000001';
        rename((string) $claims[0], $aged);

        $fresh = $this->makeStoreAt($class, $dir);
        $restored = $this->dequeueFor($fresh);
        $this->assertSame('alpha', $restored['item_id'] ?? null, 'boot reap re-queued the aged claim');
    }

    #[DataProvider('storeClassProvider')]
    public function testInFlightAgesOutReappearsAsPendingAndDrains(string $class): void
    {
        $store = $this->makeStore($class);
        $dir = $this->dirOf($store);

        $this->enqueueFor($store, 'alpha');
        $pendingBasename = basename($this->soleJobFile($dir));

        // Simulate a hard kill between claim and completion: move the claim
        // file to an aged name manually (the live instance forgets its token).
        $job = $this->dequeueFor($store);
        $this->assertNotNull($job);
        $claims = (array) glob($dir . '/*.inflight.*');
        $this->assertCount(1, $claims);
        $aged = $dir . '/' . $pendingBasename . '.inflight.00000000000000000001';
        rename((string) $claims[0], $aged);

        $this->assertSame(1, $store->reapStaleInFlight(), 'aged claim re-queued');
        $this->assertSame(1, $store->queueSize(), 'back into pending');
        $restored = $this->dequeueFor($store);
        $this->assertSame('alpha', $restored['item_id'] ?? null, 'the aged job drains again');
        // (The instance's stale token bookkeeping after a MANUAL rename is a
        // test artifact, not a law — the real crash path is a fresh process,
        // pinned by testDequeueClaimsByRenameAndFreshInstanceDrainsAgedClaimOnBoot.)
    }

    /**
     * Re-queue collision law: if a pending file under the claim's embedded
     * name already exists, the reap must NOT clobber it — it discards the
     * stale in-flight copy instead. (Both files planted directly: a live
     * re-enqueue always carries a NEW stamp, so the same-name collision is a
     * hand-built rolling-deploy shape.)
     */
    public function testReapDiscardsStaleClaimWhenPendingNameAlreadyTaken(): void
    {
        $store = $this->makeStore(self::STORE_COLLECTION);
        $dir = $this->dirOf($store);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $pendingName = $this->pendingName('alpha', 5000000000.0);
        file_put_contents($dir . '/' . $pendingName, "{\"item_id\":\"fresh-alpha\"}\n", LOCK_EX);
        $aged = $dir . '/' . $pendingName . '.inflight.00000000000000000001';
        file_put_contents($aged, "{\"item_id\":\"stale-alpha\"}\n", LOCK_EX);

        $this->assertSame(1, $store->reapStaleInFlight());
        $this->assertSame(
            ['fresh-alpha'],
            $store->getPendingItemIds(),
            'the fresh pending entry stands; the stale claim was discarded, not renamed over it'
        );
        $this->assertSame([], (array) glob($dir . '/*.inflight.*'));
    }

    /**
     * Finding -019: complete() keys on the dequeued in-flight token first, so
     * a re-enqueue made WHILE the job is in flight is never deleted by the
     * completion of the earlier run.
     */
    public function testCompleteAfterReEnqueueDoesNotReapTheNewPendingJob(): void
    {
        $store = $this->makeStore(self::STORE_SIMILARITY);
        $dir = $this->dirOf($store);

        $this->enqueueFor($store, 'alpha');
        $job = $this->dequeueFor($store);
        $this->assertNotNull($job);

        $this->enqueueFor($store, 'alpha'); // re-queued mid-job
        $this->assertSame(1, $store->queueSize());

        $store->complete('alpha'); // finishes the DEQUEUED run (token)

        $this->assertSame(1, $store->queueSize(), 'completion consumed the token, not the new pending job');
        $this->assertSame([], (array) glob($dir . '/*.inflight.*'));
    }

    #[DataProvider('storeClassProvider')]
    public function testEvictionAtBoundDropsOldestDrainOrderVictimAndLogsIt(string $class): void
    {
        $log = $this->armLogCapture();
        $store = $this->makeStore($class);
        $dir = $this->dirOf($store);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $bound = $this->maxQueueSize();

        // Fill to exactly the bound with legacy-grammar files named job-NNNN.
        // The eviction list is taken BEFORE the newcomer is written, so the
        // dropped file is the drain-order-first job-0000 (legacy bucket,
        // strcmp order) — and the victim's id is LOGGED (finding -020: the old
        // code silently destroyed the head of the queue with a comment that
        // lied about what it did).
        $ts = 1000000.0;
        for ($i = 0; $i < $bound; $i++) {
            $id = sprintf('job-%04d', $i);
            $payload = $class === self::STORE_COLLECTION
                ? ['item_id' => $id]
                : ['item_id' => $id, 'library_id' => 'lib-1'];
            $this->writeLegacyJobFile($dir, $id . '.job.json', $payload, $ts);
            $ts += 0.001;
        }
        $this->assertSame($bound, $store->queueSize());

        $this->enqueueFor($store, 'alpha');

        $this->assertCount($bound, (array) glob($dir . '/*.job.json'), 'exactly one eviction fired');
        $this->assertFileDoesNotExist($dir . '/job-0000.job.json', 'oldest drain-order victim dropped');
        $this->assertCount(1, (array) glob($dir . '/0*-alpha.job.json'), 'newcomer written after the evict');
        $this->assertFileExists($dir . '/job-0001.job.json', 'only one file dropped');

        $logged = (string) @file_get_contents($log);
        $this->assertStringContainsString('evicted', $logged, 'eviction is logged');
        $this->assertStringContainsString('job-0000', $logged, 'the dropped id names itself in the log');
    }

    public function testEvictionVictimIsTheOldestStampNotTheLexicographicFirstName(): void
    {
        $store = $this->makeStore(self::STORE_COLLECTION);
        $dir = $this->dirOf($store);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $bound = $this->maxQueueSize();
        $base = 5000000000.0;

        // Fill the bound with STAMPED names where the lexicographically-first
        // NAME (job-0000) carries the NEWEST stamp and the last name
        // (job-0999) carries the OLDEST. Name order and age order point in
        // opposite directions: the old code dropped job-0000 (sort() head);
        // the new law drops the OLDEST ENTRY by enqueue stamp.
        for ($i = 0; $i < $bound; $i++) {
            $id = sprintf('job-%04d', $i);
            $stamp = $base - $i; // job-0000 newest, descending by index
            file_put_contents(
                $dir . '/' . $this->pendingName($id, $stamp),
                json_encode(['item_id' => $id], JSON_THROW_ON_ERROR) . "\n",
                LOCK_EX
            );
        }
        $this->assertSame($bound, $store->queueSize());

        $this->enqueueFor($store, 'alpha');

        $this->assertSame($bound, $store->queueSize(), 'eviction fired to hold the bound');
        $this->assertSame(
            [],
            (array) glob($dir . '/0*-job-0999.job.json'),
            'the OLDEST stamp (lowest µs value) was the victim'
        );
        $this->assertFileExists(
            $dir . '/' . $this->pendingName('job-0000', $base),
            'the lexicographically-first name survived — proving the law is age, not name'
        );
        $this->assertCount(1, (array) glob($dir . '/0*-alpha.job.json'), 'newcomer written after the evict');
    }

    public function testPendingItemIdsOrderAndCorruptSkips(): void
    {
        foreach ([self::STORE_SIMILARITY, self::STORE_COLLECTION] as $class) {
            $store = $this->makeStore($class);
            $dir = $this->dirOf($store);
            $this->enqueueFor($store, 'beta');
            usleep(1500);
            $this->enqueueFor($store, 'gamma');
            file_put_contents($dir . '/broken.job.json', "not-json\n1.5\n", LOCK_EX);

            // The corrupt file is LEGACY-named so it sorts first in drain
            // order, but pending ids skip it without going fatal.
            $this->assertSame(
                ['beta', 'gamma'],
                $this->pendingIdsOf($store),
                'FIFO by name stamp, corrupt skipped — ' . $class
            );
        }
    }

    private function pendingIdsOf(SimilarityJobStore|CollectionJobStore|MetadataWriteJobStore $store): array
    {
        if ($store instanceof SimilarityJobStore) {
            return $store->getPendingItemIds();
        }
        if ($store instanceof CollectionJobStore) {
            return $store->getPendingItemIds();
        }

        $this->fail('MetadataWriteJobStore has no pending-ids surface (D-10 divergence pin).');
    }
}
