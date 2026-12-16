<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Metadata\Writer;

use Phlix\Media\Library\ItemRepository;
use Phlix\Media\Library\MediaItem;
use Phlix\Media\Metadata\Writer\MetadataWriteJob;
use Phlix\Media\Metadata\Writer\MetadataWriteJobStore;
use Phlix\Media\Metadata\Writer\MetadataWriteWorker;
use Phlix\Media\Metadata\Writer\MetadataWriterRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Workerman\MySQL\Connection;

/**
 * S87 — the queue CONSUMER: what drains a write job, what it hands a writer,
 * and what must stay true while no writers exist yet (the S87-era no-op).
 *
 * The worker is the ONLY sanctioned caller of MetadataWriterInterface::write()
 * — S87 AC 2's "never inline in the scan path" is enforced by there being no
 * other call site, and these tests pin the dispatch contract S88 (sidecar) and
 * S89 (embedded tags) will plug into: exact MediaItem, exact canonical
 * metadata map (fresh from the persisted row at drain time, NOT a queue-file
 * snapshot), exact sidecar directory, per-writer failure isolation, and drop
 * semantics for vanished rows.
 */
final class MetadataWriteWorkerTest extends TestCase
{
    private string $queueDir = '';

    #[\Override]
    protected function tearDown(): void
    {
        if ($this->queueDir !== '' && is_dir($this->queueDir)) {
            foreach ((array) glob($this->queueDir . '/*') as $file) {
                if (is_string($file) && is_file($file)) {
                    @unlink($file);
                }
            }
            @rmdir($this->queueDir);
        }
    }

    private function makeStore(): MetadataWriteJobStore
    {
        $this->queueDir = sys_get_temp_dir() . '/phlix_s87_wkq_' . uniqid('', true);
        return new MetadataWriteJobStore($this->queueDir);
    }

    /**
     * @param array<string, array<string, mixed>> $rows item id → row
     */
    private function makeRepo(array $rows): ItemRepository
    {
        return new RowLookupRepo($this->createMock(Connection::class), $rows);
    }

    private function movieRow(): array
    {
        return [
            'id' => 'item-1',
            'name' => 'Inception',
            'type' => 'movie',
            'path' => '/mnt/media/Inception (2010).mkv',
            'metadata_json' => json_encode(['title' => 'Inception', 'year' => 2010]),
        ];
    }

    public function test_runOnce_hands_the_writer_the_fresh_item_metadata_and_sidecar_dir(): void
    {
        $store = $this->makeStore();
        $registry = new MetadataWriterRegistry();
        $writer = new RecordingWriter(types: ['movie']);
        $registry->register($writer);
        $worker = new MetadataWriteWorker($store, $registry, $this->makeRepo(['item-1' => $this->movieRow()]));
        $store->enqueue(new MetadataWriteJob('item-1', 'lib-1'));

        $processed = $worker->runOnce();

        $this->assertSame(1, $processed);
        $this->assertCount(1, $writer->calls, 'The queued job must reach exactly one write().');
        $call = $writer->calls[0];
        $this->assertInstanceOf(MediaItem::class, $call['item']);
        $this->assertSame('item-1', $call['item']->id);
        $this->assertSame(
            ['title' => 'Inception', 'year' => 2010],
            $call['metadata'],
            'Canonical metadata is re-read from the persisted row at drain time (S88/S89 contract).'
        );
        $this->assertSame('/mnt/media', $call['mediaDir'], 'Sidecar dir is the media file directory.');
        $this->assertSame(0, $store->queueSize(), 'Drained jobs leave the queue.');
    }

    public function test_unsupported_type_is_never_handed_to_a_writer(): void
    {
        $store = $this->makeStore();
        $registry = new MetadataWriterRegistry();
        $writer = new RecordingWriter(types: ['track']);
        $registry->register($writer);
        $worker = new MetadataWriteWorker($store, $registry, $this->makeRepo(['item-1' => $this->movieRow()]));
        $store->enqueue(new MetadataWriteJob('item-1', 'lib-1'));

        $processed = $worker->runOnce();

        $this->assertSame(1, $processed, 'The job is still consumed — no writer took the type.');
        $this->assertSame([], $writer->calls, 'supports() gating must pre-filter before write().');
    }

    public function test_empty_registry_drains_without_error_s87_era_steady_state(): void
    {
        $store = $this->makeStore();
        $worker = new MetadataWriteWorker(
            $store,
            new MetadataWriterRegistry(),
            $this->makeRepo(['item-1' => $this->movieRow()])
        );
        $store->enqueue(new MetadataWriteJob('item-1', 'lib-1'));

        $processed = $worker->runOnce();

        $this->assertSame(1, $processed, 'S87 ships NO writers: every drain is a clean no-op.');
        $this->assertSame(0, $store->queueSize(), 'The queue must not grow when nobody handles the type.');
    }

    public function test_vanished_item_drops_the_job_instead_of_throwing(): void
    {
        $store = $this->makeStore();
        $registry = new MetadataWriterRegistry();
        $writer = new RecordingWriter(types: ['movie']);
        $registry->register($writer);
        $worker = new MetadataWriteWorker($store, $registry, $this->makeRepo([]));
        $store->enqueue(new MetadataWriteJob('deleted-1', 'lib-1'));

        $processed = $worker->runOnce();

        $this->assertSame(1, $processed);
        $this->assertSame([], $writer->calls, 'A row deleted between enqueue and drain writes nothing.');
    }

    public function test_throwing_writer_is_isolated_and_the_batch_continues(): void
    {
        $store = $this->makeStore();
        $registry = new MetadataWriterRegistry();
        $exploding = new RecordingWriter(types: ['movie']);
        $exploding->throwOnWrite = true;
        $reliable = new ReliableMovieWriter();
        $registry->register($exploding);
        $registry->register($reliable);
        $worker = new MetadataWriteWorker($store, $registry, $this->makeRepo(['item-1' => $this->movieRow()]));
        $store->enqueue(new MetadataWriteJob('item-1', 'lib-1'));

        $processed = $worker->runOnce();

        $this->assertSame(1, $processed, 'A writer failure (S88 unwritable dir, S89 policy refusal) must not kill the drain.');
        $this->assertCount(1, $reliable->calls, 'Later writers still run after an earlier one throws.');
        $this->assertSame(
            0,
            $store->queueSize(),
            'Writer-level failures are CONSUMED (S88/S89 isolation law); only job-level escapes requeue.'
        );
    }

    public function test_runOnce_on_empty_queue_is_zero(): void
    {
        $worker = new MetadataWriteWorker(
            $this->makeStore(),
            new MetadataWriterRegistry(),
            $this->makeRepo([])
        );

        $this->assertSame(0, $worker->runOnce());
        $this->assertSame(0, $worker->getPendingCount());
    }

    /**
     * E-09 cohort 5a: pins the RowMap fold of MediaItem::fromRow against a
     * verbatim transcription of the pre-fold metadata_json walker and the
     * ??-guarded strict ternaries (ca91c293 shape).
     */
    public function testMediaItemFromRowDecodeIsByteIdenticalToLegacyAcrossVectors(): void
    {
        /** @var list<array<string, mixed>> $vectors */
        $vectors = [
            [
                'id' => 'item-1',
                'name' => 'Dune',
                'type' => 'movie',
                'path' => '/m/d.mkv',
                'metadata_json' => '{"a":1}',
            ],
            ['id' => null, 'name' => 7, 'type' => 1.5, 'path' => true],
            ['id' => '', 'name' => '', 'type' => '', 'path' => ''],
            ['metadata_json' => '{"images":{"poster_url":"p"}}'],
            ['metadata_json' => 'not-json'],
            ['metadata_json' => ['pre' => 'decoded']],
            ['name' => 'Partial only'],
            [],
        ];

        foreach ($vectors as $row) {
            $decoded = MediaItem::fromRow($row);

            // Verbatim from the ca91c293 tree.
            $metadata = [];
            $rawJson = $row['metadata_json'] ?? null;
            if (is_string($rawJson)) {
                $legacyDecoded = json_decode($rawJson, true);
                if (is_array($legacyDecoded)) {
                    foreach ($legacyDecoded as $key => $value) {
                        if (is_string($key)) {
                            $metadata[$key] = $value;
                        }
                    }
                }
            }
            $id = is_string($row['id'] ?? null) ? $row['id'] : '';
            $name = is_string($row['name'] ?? null) ? $row['name'] : '';
            $type = is_string($row['type'] ?? null) ? $row['type'] : '';
            $path = is_string($row['path'] ?? null) ? $row['path'] : '';
            $legacy = new MediaItem(id: $id, name: $name, type: $type, path: $path, metadata: $metadata);

            $this->assertSame($legacy->id, $decoded->id);
            $this->assertSame($legacy->name, $decoded->name);
            $this->assertSame($legacy->type, $decoded->type);
            $this->assertSame($legacy->path, $decoded->path);
            $this->assertSame($legacy->metadata, $decoded->metadata);
        }
    }

    public function test_a_job_level_failure_requeues_the_job_instead_of_consuming_it(): void
    {
        // metadata-014: findById used to run OUTSIDE the try — an outage here
        // escaped runOnce and (via start()/Timer) killed the tick chain. The
        // job file is removed at CLAIM time, so a job-level failure must
        // requeue to survive — and must not count as a drained job, or the
        // runLoop would hot-spin re-draining the same poison job.
        $store = $this->makeStore();
        $registry = new MetadataWriterRegistry();
        $writer = new ReliableMovieWriter();
        $registry->register($writer);
        $repo = new RowLookupRepo($this->createMock(Connection::class), ['item-1' => $this->movieRow()]);
        $repo->throwOnFind = true;
        $logger = new CollectingLogger();
        $worker = new MetadataWriteWorker($store, $registry, $repo, $logger);
        $store->enqueue(new MetadataWriteJob('item-1', 'lib-1'));

        $processed = $worker->tick();

        $this->assertSame(0, $processed, 'A failed job is not a completion.');
        $this->assertSame(1, $store->queueSize(), 'The failed job must be back on the queue, not lost.');
        $this->assertSame([], $writer->calls);
        $error = $logger->recordAt('error');
        $this->assertNotNull($error, 'The escape must be logged at error level.');
        $this->assertSame(
            'RuntimeException',
            $error['context']['error_class'] ?? null,
            'The surfaced error carries its class.'
        );

        // The next tick runs — same worker, same queue, outage over: drained.
        $repo->throwOnFind = false;
        $this->assertSame(1, $worker->tick(), 'The next tick processes the requeued job.');
        $this->assertCount(1, $writer->calls);
        $this->assertSame(0, $store->queueSize());
    }

    public function test_a_persistent_job_failure_never_throws_out_of_the_tick(): void
    {
        // Timer callback law (start.php barrier idiom): the tick itself must
        // never propagate, no matter what a batch does — otherwise the timer
        // dies and the queue accumulates forever (finding-012's wedge shape).
        $store = $this->makeStore();
        $repo = new RowLookupRepo($this->createMock(Connection::class), ['item-1' => $this->movieRow()]);
        $repo->throwOnFind = true;
        $worker = new MetadataWriteWorker($store, new MetadataWriterRegistry(), $repo, new CollectingLogger());
        $store->enqueue(new MetadataWriteJob('item-1', 'lib-1'));

        $processed = null;
        for ($i = 0; $i < 3; $i++) {
            $processed = $worker->tick();
            $this->assertSame(0, $processed);
        }

        $this->assertSame(1, $store->queueSize(), 'Still queued, still retryable, never wedged.');
    }

    public function test_tick_delegates_runOnce_results(): void
    {
        $store = $this->makeStore();
        $registry = new MetadataWriterRegistry();
        $registry->register(new ReliableMovieWriter());
        $worker = new MetadataWriteWorker($store, $registry, $this->makeRepo(['item-1' => $this->movieRow()]));
        $store->enqueue(new MetadataWriteJob('item-1', 'lib-1'));

        $this->assertSame(1, $worker->tick());
        $this->assertSame(0, $worker->tick(), 'Empty queue: the tick reports zero drained jobs.');
    }

    public function test_the_tick_barrier_swallows_a_store_failure_raised_outside_the_job_belt(): void
    {
        // Review I-1: runOnce()'s dequeue leg sits OUTSIDE the per-job belt,
        // so a throwing store escapes runOnce entirely — only the tick()
        // barrier stands between that throw and the dead-timer wedge the
        // finding describes. The job-level pins above do NOT cover this path
        // (their throws are caught inside processOneJob). Mutation M3 (tick
        // body = bare runOnce()) must redden THIS test by name.
        $this->queueDir = sys_get_temp_dir() . '/phlix_s87_wkq_' . uniqid('', true);
        $store = new FailingQueueStore($this->queueDir);
        $registry = new MetadataWriterRegistry();
        $writer = new ReliableMovieWriter();
        $registry->register($writer);
        $logger = new CollectingLogger();
        $repo = $this->makeRepo(['item-1' => $this->movieRow()]);
        $worker = new MetadataWriteWorker($store, $registry, $repo, $logger);
        $store->enqueue(new MetadataWriteJob('item-1', 'lib-1'));

        $store->throwOnDequeue = true;
        $processed = $worker->tick();

        $this->assertSame(0, $processed, 'The escaped store failure must not reach the Timer callback.');
        $this->assertSame(1, $store->queueSize(), 'The override throws before claiming — the job file survives.');
        $this->assertSame([], $writer->calls, 'A store failure is not a writer failure.');
        $error = $logger->recordAt('error');
        $this->assertNotNull($error, 'The barrier must log the swallowed throw at error level.');
        $this->assertSame('MetadataWriteWorker: tick failed; next tick will retry', $error['message']);
        $this->assertSame(
            'RuntimeException',
            $error['context']['error_class'] ?? null,
            'The barrier context carries the escaped class.'
        );

        // The timer lives to tick again: store restored, the still-queued job drains.
        $store->throwOnDequeue = false;
        $this->assertSame(1, $worker->tick(), 'The following tick recovers and drains the untouched job.');
        $this->assertCount(1, $writer->calls);
        $this->assertSame(0, $store->queueSize());
    }
}

/**
 * In-memory row lookup for the worker: findById() is the ONLY repository read
 * the drain performs, so the double stays honest about what production does.
 */
final class RowLookupRepo extends ItemRepository
{
    /** @var array<string, array<string, mixed>> */
    private array $rows;

    /**
     * @param array<string, array<string, mixed>> $rows
     */
    public function __construct(Connection $db, array $rows)
    {
        parent::__construct($db);
        $this->rows = $rows;
    }

    /** metadata-014: job-level failure arm — when true, findById() throws. */
    public bool $throwOnFind = false;

    #[\Override]
    public function findById(string $id): ?array
    {
        if ($this->throwOnFind) {
            throw new RuntimeException('simulated repository outage after remux deadline');
        }

        return $this->rows[$id] ?? null;
    }
}

/**
 * Second writer for the isolation test — a throwing sibling must not shadow it.
 */
final class ReliableMovieWriter implements \Phlix\Media\Metadata\Writer\MetadataWriterInterface
{
    /** @var list<MediaItem> */
    public array $calls = [];

    #[\Override]
    public function supports(string $type): bool
    {
        return $type === 'movie';
    }

    #[\Override]
    public function write(MediaItem $item, array $canonicalMetadata, string $mediaDir): void
    {
        $this->calls[] = $item;
    }
}

/**
 * Records every log() call so the barrier tests can pin the requeue/tick
 * error context. psr/log v3 ships no TestLogger — house double.
 */
final class CollectingLogger extends AbstractLogger
{
    /** @var list<array{level:string,message:string,context:array<string,mixed>}> */
    public array $records = [];

    #[\Override]
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
    }

    /**
     * First record at $level, or null.
     *
     * @return array{message:string,context:array<string,mixed>}|null
     */
    public function recordAt(string $level): ?array
    {
        foreach ($this->records as $record) {
            if ($record['level'] === $level) {
                return ['message' => $record['message'], 'context' => $record['context']];
            }
        }

        return null;
    }
}

/**
 * Store double for the tick-barrier pin (review I-1): dequeue() raises while
 * armed — the one job-independent failure path runOnce() does not belt. The
 * override throws BEFORE parent::dequeue(), so the queued job file is never
 * claimed and the recovery tick genuinely finds it back on disk.
 */
final class FailingQueueStore extends MetadataWriteJobStore
{
    public bool $throwOnDequeue = false;

    #[\Override]
    public function dequeue(): ?MetadataWriteJob
    {
        if ($this->throwOnDequeue) {
            throw new RuntimeException('simulated store outage at dequeue');
        }

        return parent::dequeue();
    }
}
