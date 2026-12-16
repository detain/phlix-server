<?php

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
use PHPUnit\Framework\TestCase;

/**
 * S-server-library-08 (finding -013): the bounded requeue ladder of the
 * file-queue engine. A failed run calls failAndRequeue() — the claimed entry
 * re-queues at the tail with a fresh stamp up to 3 consecutive failures
 * (counted in a dot-named per-item sidecar), then is preserved as a
 * {pending-basename}.deadletter file and logged loudly. complete() resets
 * the counter; clear() sweeps the residue; a fail with no in-flight token
 * touches nothing (the -019 collision law holds even on the failure path).
 */
final class JsonJobStoreLadderTest extends TestCase
{
    /** @var list<string> */
    private array $tmpQueues = [];

    /** @var list<string> */
    private array $logDirs = [];

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->tmpQueues as $dir) {
            if (is_dir($dir)) {
                $files = array_merge((array) glob($dir . '/*'), (array) glob($dir . '/.*'));
                foreach ($files as $file) {
                    if (is_string($file) && is_file($file)) {
                        @unlink($file);
                    }
                }
                @rmdir($dir);
            }
        }
        $this->tmpQueues = [];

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

        LoggerFactory::reset();
        // PHPUnit 12.5.50 captures error_log per test: leave the factory
        // configured (repo handlers) instead of bare, so a later resolve in
        // this child never fires the once-014 belt notice as test output.
        \Phlix\Common\Logger\LoggerFactory::init(dirname(__DIR__, 4) . '/config/logger.php');
    }

    private function makeStore(string $class): SimilarityJobStore|CollectionJobStore|MetadataWriteJobStore
    {
        $dir = sys_get_temp_dir() . '/phlix_ladder_' . bin2hex(random_bytes(6));
        $this->tmpQueues[] = $dir;

        if ($class === SimilarityJobStore::class) {
            return new SimilarityJobStore($dir);
        }

        if ($class === CollectionJobStore::class) {
            return new CollectionJobStore($dir);
        }

        return new MetadataWriteJobStore($dir);
    }

    private function dirOf(SimilarityJobStore|CollectionJobStore|MetadataWriteJobStore $store): string
    {
        $property = new \ReflectionProperty(JsonJobStore::class, 'queueDir');

        return (string) $property->getValue($store);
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
     * @return list<string>
     */
    private function pendingNames(SimilarityJobStore|CollectionJobStore|MetadataWriteJobStore $store): array
    {
        $names = array_map('basename', (array) glob($this->dirOf($store) . '/*.job.json'));

        return array_values(array_filter($names, static fn ($n): bool => is_string($n)));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('storeClassProvider')]
    public function testAFailedRunRequeuesTheClaimedEntryAtTheTail(string $class): void
    {
        $store = $this->makeStore($class);
        $this->enqueueFor($store, 'alpha');

        $job = $store->dequeue();
        $this->assertNotNull($job, 'sanity: the entry claims.');

        $store->failAndRequeue('alpha');

        $this->assertSame(1, $store->queueSize(), 'the failed entry must ride back into the queue, not be dropped');
        $this->assertSame([], $this->pendingGoneInFlight($store));
        $this->assertSame(
            ['alpha'],
            array_map(
                static fn (string $name): string => (string) preg_replace('/^\d{20}-|\.job\.json$/', '', $name),
                $this->pendingNames($store)
            ),
            'the requeued entry keeps its identity (sanitized id in the name)'
        );
        $this->assertStringEqualsFile(
            $this->dirOf($store) . '/.alpha.attempts',
            '1',
            'the first failed run counts one attempt in the dot-named sidecar'
        );
        $bytes = (string) file_get_contents($this->dirOf($store) . '/' . $this->pendingNames($store)[0]);
        $this->assertStringContainsString('"item_id":"alpha"', $bytes, 'the payload bytes ride along unchanged');
    }

    /**
     * @return list<string>
     */
    private function pendingGoneInFlight(SimilarityJobStore|CollectionJobStore|MetadataWriteJobStore $store): array
    {
        $files = (array) glob($this->dirOf($store) . '/*.inflight.*');

        return array_values(array_filter($files, static fn ($f): bool => is_string($f) && is_file($f)));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('storeClassProvider')]
    public function testTheLadderIsBoundedAndDeadLettersAtTheBound(string $class): void
    {
        $store = $this->makeStore($class);
        $dir = $this->dirOf($store);
        $this->enqueueFor($store, 'alpha');

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $job = $store->dequeue();
            $this->assertNotNull($job, "attempt $attempt claims the requeued entry");
            $store->failAndRequeue('alpha');
        }

        $this->assertSame(
            0,
            $store->queueSize(),
            'the bound releases the queue: a poison entry must not stay pending forever'
        );
        $this->assertSame([], $this->pendingGoneInFlight($store), 'the dead-letter step consumes the claim');
        $this->assertFileDoesNotExist($dir . '/.alpha.attempts', 'the sidecar dies with the dead-letter');

        $dead = (array) glob($dir . '/*.job.json.deadletter');
        $this->assertCount(1, $dead, 'exactly one dead-letter file preserves the bytes');
        $this->assertMatchesRegularExpression(
            '/^\d{20}-alpha\.job\.json\.deadletter$/',
            basename($dead[0]),
            'the dead-letter is the pending basename plus the .deadletter suffix'
        );
        $bytes = (string) file_get_contents($dead[0]);
        $this->assertStringContainsString(
            '"item_id":"alpha"',
            $bytes,
            'dead-lettering preserves the payload for audit'
        );
        $this->assertSame(
            [],
            array_filter((array) glob($dir . '/*.job.json'), static fn ($f): bool => is_string($f)),
            'the queue holds no pending jobs once the entry dead-letters'
        );
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('storeClassProvider')]
    public function testASuccessfulRunResetsTheLadderCounter(string $class): void
    {
        $store = $this->makeStore($class);
        $dir = $this->dirOf($store);
        $this->enqueueFor($store, 'alpha');

        $job = $store->dequeue();
        $this->assertNotNull($job);
        $store->failAndRequeue('alpha');
        $this->assertStringEqualsFile($dir . '/.alpha.attempts', '1');

        $job = $store->dequeue();
        $this->assertNotNull($job);
        $store->complete('alpha');
        $this->assertFileDoesNotExist(
            $dir . '/.alpha.attempts',
            'success resets the counter — the bound counts CONSECUTIVE failures'
        );

        $this->enqueueFor($store, 'alpha');
        $job = $store->dequeue();
        $this->assertNotNull($job);
        $store->failAndRequeue('alpha');
        $this->assertStringEqualsFile(
            $dir . '/.alpha.attempts',
            '1',
            'a fresh run after success starts the ladder again at one'
        );
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('storeClassProvider')]
    public function testAFailWithoutAnInFlightClaimTouchesNothing(string $class): void
    {
        $store = $this->makeStore($class);
        $dir = $this->dirOf($store);
        $this->enqueueFor($store, 'alpha');
        $before = $this->pendingNames($store);

        // A different process (fresh instance, no tokens) fails "the job".
        $peer = $this->makeStoreAtSameDir($class, $dir);
        $peer->failAndRequeue('alpha');

        $this->assertSame(
            $before,
            $this->pendingNames($store),
            'no blind sweep: the pending entry is left to its owner'
        );
        $this->assertFileDoesNotExist($dir . '/.alpha.attempts', 'a fail with no claim never counts');
        $this->assertSame([], $this->pendingGoneInFlight($store), 'the inert path never mints claims');
    }

    private function makeStoreAtSameDir(
        string $class,
        string $dir
    ): SimilarityJobStore|CollectionJobStore|MetadataWriteJobStore {

        $this->tmpQueues[] = $dir;

        if ($class === SimilarityJobStore::class) {
            return new SimilarityJobStore($dir);
        }

        if ($class === CollectionJobStore::class) {
            return new CollectionJobStore($dir);
        }

        return new MetadataWriteJobStore($dir);
    }

    public function testRequeuedEntriesDrainAtTheTailBehindNewcomers(): void
    {
        $store = $this->makeStore(SimilarityJobStore::class);
        $this->enqueueFor($store, 'alpha');
        usleep(2000);
        $this->enqueueFor($store, 'beta');

        $job = $store->dequeue();
        $this->assertInstanceOf(SimilarityJob::class, $job);
        $this->assertSame('alpha', $job->itemId, 'sanity: oldest drains first');
        $store->failAndRequeue('alpha');

        $next = $store->dequeue();
        $this->assertInstanceOf(SimilarityJob::class, $next);
        $this->assertSame(
            'beta',
            $next->itemId,
            'a requeued entry lands at the TAIL, behind entries enqueued after its first run'
        );
    }

    public function testClearSweepsTheLadderResidue(): void
    {
        $store = $this->makeStore(SimilarityJobStore::class);
        $dir = $this->dirOf($store);
        $this->enqueueFor($store, 'alpha');

        $job = $store->dequeue();
        $this->assertNotNull($job);
        $store->failAndRequeue('alpha');
        $this->assertFileExists($dir . '/.alpha.attempts');

        $store->clear();

        $this->assertSame([], array_filter((array) glob($dir . '/*'), 'is_file'));
        $this->assertSame([], array_filter((array) glob($dir . '/.*'), 'is_file'));
    }

    public function testTheDeadLetterIsLoggedLoudly(): void
    {
        $log = $this->armLogCapture();
        $store = $this->makeStore(SimilarityJobStore::class);
        $this->enqueueFor($store, 'alpha');

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $job = $store->dequeue();
            $this->assertNotNull($job);
            $store->failAndRequeue('alpha');
        }

        $bytes = (string) file_get_contents($log);
        $this->assertStringContainsString(
            'dead-lettered',
            $bytes,
            'the drop must be a loud event, never a silent hole'
        );
        $this->assertStringContainsString('alpha', $bytes, 'the log names the lost item');
    }

    private function armLogCapture(): string
    {
        LoggerFactory::reset();
        // PHPUnit 12.5.50 captures error_log per test: leave the factory
        // configured (repo handlers) instead of bare, so a later resolve in
        // this child never fires the once-014 belt notice as test output.
        \Phlix\Common\Logger\LoggerFactory::init(dirname(__DIR__, 4) . '/config/logger.php');
        $dir = sys_get_temp_dir() . '/phlix_ladder_log_' . uniqid('', true);
        mkdir($dir, 0700, true);
        $this->logDirs[] = $dir;
        $path = $dir . '/app.log';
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
     * @return array<string, array{string}>
     */
    public static function storeClassProvider(): array
    {
        return [
            'similarity' => [SimilarityJobStore::class],
            'collection' => [CollectionJobStore::class],
            'metadata_write' => [MetadataWriteJobStore::class],
        ];
    }
}
