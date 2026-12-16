<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media;

use Phlix\Media\Library\ItemRepository;
use Phlix\Media\SimilarityJob;
use Phlix\Media\Support\JsonJobStore;
use Phlix\Media\SimilarityJobStore;
use Phlix\Media\SimilarityService;
use Phlix\Media\SimilarityWorker;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Workerman\MySQL\Connection;
use Workerman\Timer;
use Workerman\Worker;

/**
 * SV-2.9: the SimilarityWorker is the CONSUMER that drains the file-based
 * similarity queue the scanner enqueues into. These tests assert a queued job
 * is drained and results in a real similarity update (an INSERT into
 * item_similar), that the candidate scan is bounded to the job's library (not
 * the O(N²) full-table scan the original finding flagged), and that a failing
 * job rides the store's bounded requeue ladder — dead-lettered after three
 * consecutive failed runs — instead of being dropped or spun forever.
 */
final class SimilarityWorkerTest extends TestCase
{
    /** @var list<string> Queue directories to clean up in tearDown. */
    private array $tmpQueues = [];

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->tmpQueues as $dir) {
            if (is_dir($dir)) {
                foreach (array_merge((array) glob($dir . '/*'), (array) glob($dir . '/.*')) as $file) {
                    if (is_string($file) && is_file($file)) {
                        @unlink($file);
                    }
                }
                @rmdir($dir);
            }
        }
        $this->tmpQueues = [];
        parent::tearDown();
    }

    private function makeStore(): SimilarityJobStore
    {
        $dir = sys_get_temp_dir() . '/phlix_sim_worker_' . uniqid('', true);
        $this->tmpQueues[] = $dir;
        return new SimilarityJobStore($dir);
    }

    /**
     * @return array<string, mixed> A metadata blob that satisfies hasCompleteMetadata().
     */
    private function completeMetadata(): array
    {
        return [
            'genres' => ['Action', 'Sci-Fi'],
            'actors' => ['Alice', 'Bob'],
            'directors' => ['Carol'],
            'rating' => 8.0,
            'year' => 2020,
        ];
    }

    public function test_run_once_drains_queued_job_and_writes_similarity_bounded_to_library(): void
    {
        $store = $this->makeStore();
        $store->enqueue(new SimilarityJob('item-src', 'lib-1'));

        $meta = $this->completeMetadata();

        /** @var ItemRepository&\PHPUnit\Framework\MockObject\MockObject $itemRepo */
        $itemRepo = $this->createMock(ItemRepository::class);
        $itemRepo->method('findById')
            ->with('item-src')
            ->willReturn(['id' => 'item-src', 'metadata' => $meta]);

        $captured = [];
        /** @var Connection&\PHPUnit\Framework\MockObject\MockObject $db */
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function ($sql, $params = null) use (&$captured, $meta) {
                $captured[] = ['sql' => (string) $sql, 'params' => $params];
                if (str_contains((string) $sql, 'FROM media_items')) {
                    return [['id' => 'item-cand', 'metadata_json' => json_encode($meta)]];
                }
                return [];
            }
        );

        $service = new SimilarityService($db, $itemRepo);
        $worker = new SimilarityWorker($store, $service, null, 1);

        $processed = $worker->runOnce();

        $this->assertSame(1, $processed, 'The single queued job must be processed.');
        $this->assertSame(0, $store->queueSize(), 'The job must be drained from the queue.');

        // Behavioural proof of an actual similarity update.
        $inserted = array_filter(
            $captured,
            static fn (array $q): bool => str_starts_with(ltrim($q['sql']), 'INSERT INTO item_similar')
        );
        $this->assertNotEmpty($inserted, 'A similarity row must be INSERTed for the drained item.');

        // Proof the candidate set is bounded to the job's library, not the full table.
        $select = null;
        foreach ($captured as $q) {
            if (str_contains($q['sql'], 'FROM media_items')) {
                $select = $q;
                break;
            }
        }
        $this->assertNotNull($select, 'A candidate SELECT must have run.');
        $this->assertStringContainsString(
            'library_id = ?',
            $select['sql'],
            'The candidate scan must be library-bounded (SV-2.9), not a full-table scan.'
        );
        $this->assertIsArray($select['params']);
        $this->assertContains('lib-1', $select['params'], "The job's libraryId must bind the candidate scan.");
    }

    public function test_run_once_returns_zero_when_queue_empty(): void
    {
        $store = $this->makeStore();
        $db = $this->createMock(Connection::class);
        $db->expects($this->never())->method('query');
        $itemRepo = $this->createMock(ItemRepository::class);
        $service = new SimilarityService($db, $itemRepo);

        $worker = new SimilarityWorker($store, $service, null, 2);

        $this->assertSame(0, $worker->runOnce(), 'An empty queue processes nothing.');
    }

    public function test_failing_job_rides_the_bounded_requeue_ladder(): void
    {
        $store = $this->makeStore();
        $dir = $this->dirOf($store);
        $store->enqueue(new SimilarityJob('item-boom', 'lib-1'));

        $itemRepo = $this->createMock(ItemRepository::class);
        // Simulate a hard failure while computing similarity for the item.
        $itemRepo->method('findById')->willThrowException(new \RuntimeException('boom'));

        $db = $this->createMock(Connection::class);
        $service = new SimilarityService($db, $itemRepo);

        $worker = new SimilarityWorker($store, $service, null, 1);

        $processed = $worker->runOnce();

        // S-server-library-08 (finding -013): a transient hiccup must NOT
        // drop the work; the failed run re-queues at the tail and the
        // dead-letter bound keeps a poison item from spinning forever.
        $this->assertSame(1, $processed, 'A failing job still counts as processed.');
        $this->assertSame(1, $store->queueSize(), 'A failed job requeues for another attempt.');
        $this->assertSame([], array_filter((array) glob($dir . '/*.inflight.*'), 'is_file'));
        $this->assertStringEqualsFile($dir . '/.item-boom.attempts', '1');

        $worker->runOnce();
        $this->assertSame(1, $store->queueSize());
        $this->assertStringEqualsFile($dir . '/.item-boom.attempts', '2');

        $worker->runOnce();
        $this->assertSame(0, $store->queueSize(), 'The ladder is bounded: the poison item dead-letters.');
        $this->assertCount(1, (array) glob($dir . '/*.job.json.deadletter'));
        $this->assertFileDoesNotExist($dir . '/.item-boom.attempts');
    }

    public function test_poll_tick_logs_and_swallows_claim_failure(): void
    {
        // S-server-library-08 (finding -029): store/DB I/O BEFORE the
        // per-job try (dequeue glob and rename) must not escape the timer
        // tick. A poison pending file whose payload makes the hydrate
        // throw inside dequeue() reproduces the exact leak shape.
        $store = $this->makeStore();
        $dir = $this->dirOf($store);
        file_put_contents($dir . '/' . sprintf('%020d', 1) . '-poison.job.json', "{\"item_id\":\"poison\"}\n");

        $workersProperty = new \ReflectionProperty(Worker::class, 'workers');
        $saved = $workersProperty->getValue();
        $stub = new Worker();
        $workersProperty->setValue(null, [spl_object_id($stub) => $stub]);
        Timer::delAll();

        try {
            $logger = $this->createMock(LoggerInterface::class);
            $logger->expects($this->once())
                ->method('error')
                ->with(
                    $this->stringContains('SimilarityWorker: poll tick failed'),
                    $this->arrayHasKey('error')
                );

            $db = $this->createMock(Connection::class);
            $itemRepo = $this->createMock(ItemRepository::class);
            $service = new SimilarityService($db, $itemRepo);
            $worker = new SimilarityWorker($store, $service, $logger, 1);

            $worker->start(5);

            $tasksProperty = new \ReflectionProperty(Timer::class, 'tasks');
            $tasks = $tasksProperty->getValue();
            $this->assertNotEmpty($tasks, 'start() must have armed the poll timer.');
            $byId = is_array($tasks) ? reset($tasks) : null;
            $task = is_array($byId) ? reset($byId) : null;
            $callback = is_array($task) ? ($task[0] ?? null) : null;
            $this->assertIsCallable($callback);

            $this->assertFalse($callback(), 'The barrier swallows the throw and reports an idle tick.');
        } finally {
            Timer::delAll();
            $workersProperty->setValue(null, $saved);
        }
    }

    private function dirOf(SimilarityJobStore $store): string
    {
        $property = new \ReflectionProperty(JsonJobStore::class, 'queueDir');

        return (string) $property->getValue($store);
    }

    public function test_get_pending_count_reflects_queue(): void
    {
        $store = $this->makeStore();
        $store->enqueue(new SimilarityJob('a', 'lib-1'));
        $store->enqueue(new SimilarityJob('b', 'lib-1'));

        $db = $this->createMock(Connection::class);
        $itemRepo = $this->createMock(ItemRepository::class);
        $service = new SimilarityService($db, $itemRepo);

        $worker = new SimilarityWorker($store, $service);

        $this->assertSame(2, $worker->getPendingCount());
    }

    public function test_run_once_drains_up_to_max_concurrent_per_tick(): void
    {
        $store = $this->makeStore();
        $store->enqueue(new SimilarityJob('a', 'lib-1'));
        $store->enqueue(new SimilarityJob('b', 'lib-1'));
        $store->enqueue(new SimilarityJob('c', 'lib-1'));

        // Source items resolve to null → computeSimilarForItem returns early (no
        // DB writes), which keeps the batch-size assertion isolated from the
        // similarity math while still exercising the drain loop.
        $itemRepo = $this->createMock(ItemRepository::class);
        $itemRepo->method('findById')->willReturn(null);
        $db = $this->createMock(Connection::class);
        $service = new SimilarityService($db, $itemRepo);

        $worker = new SimilarityWorker($store, $service, null, 2);

        $this->assertSame(2, $worker->runOnce(), 'At most max_concurrent jobs drain per tick.');
        $this->assertSame(1, $store->queueSize(), 'The remaining job stays queued for the next tick.');
        $this->assertSame(1, $worker->runOnce(), 'The next tick drains the remainder.');
        $this->assertSame(0, $store->queueSize());
    }
}
