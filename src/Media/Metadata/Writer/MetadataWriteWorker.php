<?php

/**
 * Phlix media server component: Metadata.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Media\Metadata\Writer;

use Phlix\Media\Library\ItemRepository;
use Phlix\Media\Library\MediaItem;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;
use Workerman\Timer;

/**
 * Background consumer that drains the {@see MetadataWriteJobStore} queue (S87).
 *
 * The scanner only ENQUEUES (S87 AC 1); this worker is the sole place a
 * {@see MetadataWriterInterface} is ever invoked, which is what makes S87 AC 2
 * ("no blocking filesystem I/O happens inline in the scan path") structurally
 * true: disk-write capability lives exclusively in this managed process, away
 * from every scan and HTTP worker.
 *
 * S87 shipped the plumbing with zero writers; S88 added the built-in
 * {@see SidecarWriter} and S89 the built-in {@see EmbeddedMetadataWriter}
 * through the registry's DI definition (rulings R1/R4), so a drain now executes
 * real sidecar writes plus — only behind its own explicit opt-in — real
 * embedded-tag writes for movie/episode/track rows. A plugin registered through
 * the S87 capability arm executes alongside them — `supporting()` returns every
 * registered writer whose type sniff passes, each isolated by the per-writer
 * catch below.
 *
 * Two invariants this class exists to hold:
 *  - The plugin registry is PER-PROCESS resident state, so the fork running
 *    this worker must have wired its enabled plugins first. `start.php` calls
 *    `PluginLoader::bootstrapEnabled()` inside the `metadata-write` fork for
 *    exactly this reason; a worker that skipped it would silently no-op every
 *    job because its registry is empty.
 *  - Without this consumer the queue accumulates undrained on disk (the exact
 *    SV-1.3 / SV-2.9 disk-leak bug class), so `config/process.php` +
 *    `config/managed_workers.php` spawn it alongside the queue's producer.
 *  - Since metadata-012/014 the consumer is BOUNDED and SELF-HEALING at two
 *    levels: every remux runs under an exec deadline (destroyed process group,
 *    never a wedged fork), and both the per-job barrier (findById onward, with
 *    requeue) and the tick barrier in {@see self::tick()} keep one bad batch
 *    from unseating the Timer — Workerman drops a timer whose callback
 *    escapes, which would silently end the service (start.php barrier idiom).
 *
 * Writers are invoked SEQUENTIALLY here — deliberately, not for
 * backward-compatibility: an S88/S89 write is blocking filesystem I/O of
 * unknown cost (poster download-and-copy, ffmpeg remux to a temp file, atomic
 * rename), and bounded parallelism over that belongs to the step that
 * measures it, not to the plumbing step. S88/S89 may adopt the Swoole
 * Channel-as-semaphore pattern from {@see \Phlix\Media\SimilarityWorker} if
 * drain latency demands it.
 *
 * @since S87
 */
final class MetadataWriteWorker
{
    /** Default per-batch job cap. */
    private const DEFAULT_MAX_CONCURRENT = 2;

    /** @var MetadataWriteJobStore File queue to drain */
    private MetadataWriteJobStore $store;

    /** @var MetadataWriterRegistry Enabled plugin writers for THIS process */
    private MetadataWriterRegistry $registry;

    /** @var ItemRepository Re-reads the freshest canonical row at drain time */
    private ItemRepository $itemRepository;

    /** @var LoggerInterface */
    private LoggerInterface $logger;

    /** @var bool When false, {@see self::runLoop()} returns at the next iteration */
    private bool $running = true;

    /** @var int Maximum jobs drained per batch */
    private int $maxConcurrent;

    public function __construct(
        MetadataWriteJobStore $store,
        MetadataWriterRegistry $registry,
        ItemRepository $itemRepository,
        ?LoggerInterface $logger = null,
        int $maxConcurrent = self::DEFAULT_MAX_CONCURRENT,
    ) {
        $this->store = $store;
        $this->registry = $registry;
        $this->itemRepository = $itemRepository;
        $this->logger = $logger ?? new NullLogger();
        $this->maxConcurrent = $maxConcurrent > 0 ? $maxConcurrent : self::DEFAULT_MAX_CONCURRENT;
    }

    /**
     * Process one batch of queued jobs (up to the batch cap), sequentially.
     *
     * @return int Number of jobs drained (a job whose type has no writer still counts as drained;
     *              a job the metadata-014 barrier requeued does NOT)
     */
    public function runOnce(): int
    {
        $jobs = [];
        for ($i = 0; $i < $this->maxConcurrent; $i++) {
            $job = $this->store->dequeue();
            if ($job === null) {
                break;
            }
            $jobs[] = $job;
        }

        if ($jobs === []) {
            $this->logger->debug('MetadataWriteWorker: queue empty, nothing to process');
            return 0;
        }

        $processed = 0;
        foreach ($jobs as $job) {
            if ($this->processOneJob($job)) {
                $processed++;
            }
        }

        return $processed;
    }

    /**
     * Run continuously with a sleep interval between iterations.
     *
     * @param int $sleepSeconds Seconds to sleep when the queue is empty
     */
    public function runLoop(int $sleepSeconds = 30): void
    {
        $this->logger->info('MetadataWriteWorker: starting loop', [
            'sleep_interval' => $sleepSeconds,
            'max_concurrent' => $this->maxConcurrent,
        ]);

        while ($this->running) {
            $processed = $this->tick();

            if ($processed === 0) {
                Timer::sleep((float) $sleepSeconds);
            }
        }
    }

    /**
     * Request the {@see self::runLoop()} loop to exit at the next iteration.
     */
    public function stop(): void
    {
        $this->running = false;
    }

    /**
     * Start the polling loop on the Workerman event loop.
     *
     * Installs a {@see Timer} that calls {@see self::tick()} once per tick —
     * through the barrier, so no batch failure can unseat the timer.
     * Must be called from inside a worker's `onWorkerStart` because
     * {@see Timer} requires a running event loop.
     *
     * @param int $pollSeconds Poll interval in seconds
     */
    public function start(int $pollSeconds): void
    {
        $this->logger->info('MetadataWriteWorker::start [poll_interval=' .
            $pollSeconds . '] [max_concurrent=' . $this->maxConcurrent . ']');

        // Timer barrier: a failed tick must log and let the next tick retry
        // (start.php idiom) — Workerman silently drops a Timer whose callback
        // escapes, and the queue would accumulate unbounded behind a fork
        // that still looks alive.
        Timer::add($pollSeconds, fn (): bool => $this->tick() > 0);
    }

    /**
     * One supervised batch: run {@see self::runOnce()} behind a tick barrier.
     *
     * This is the shape `start()` and `runLoop()` drive. Nothing a batch does
     * — including store IO around the drain — may escape the tick: the
     * job-level barrier inside processOneJob() already requeues per-job
     * failures, and this belt covers the rest with a logged, retryable zero.
     *
     * @return int Jobs drained this tick (0 after any failure — the caller
     *              treats it as "idle" and the next tick retries).
     */
    public function tick(): int
    {
        try {
            return $this->runOnce();
        } catch (Throwable $e) {
            $this->logger->error('MetadataWriteWorker: tick failed; next tick will retry', [
                'error' => $e->getMessage(),
                'error_class' => get_class($e),
            ]);

            return 0;
        }
    }

    /**
     * Get the number of pending jobs in the queue.
     */
    public function getPendingCount(): int
    {
        return $this->store->queueSize();
    }

    /**
     * Resolve the job's item and hand it to every registered writer that
     * supports its type.
     *
     * Failure isolation: a throwing writer must never stop the batch (the S88
     * is_writable() pre-flight and the S89 write-failure paths throw exactly
     * this way — S89's POLICY and CURATION skips are normal returns with a
     * logged reason, per ruling R1, and never reach this catch) and a vanished
     * row (item deleted between enqueue and drain) is a legitimate drop.
     *
     * metadata-014: the WHOLE job body — the findById lookup included — runs
     * under a job-level barrier. The queue claim deletes the job file before
     * hydration, so anything escaping past writer isolation would silently
     * consume the queued write; instead the job is requeued, the error class
     * is surfaced in the log, and the job counts as NOT drained so a
     * persistently failing item hits the idle backoff instead of spinning the
     * drain hot.
     *
     * @return bool True when the job reached a terminal outcome this tick
     *               (handled, dropped, or writer-failed-but-consumed); false
     *               when it was requeued for a later tick.
     */
    private function processOneJob(MetadataWriteJob $job): bool
    {
        try {
            $row = $this->itemRepository->findById($job->itemId);
            if ($row === null) {
                $this->logger->debug('MetadataWriteWorker: item vanished before drain, dropping job', [
                    'item_id' => $job->itemId,
                ]);

                return true;
            }

            $item = MediaItem::fromRow($row);
            $writers = $this->registry->supporting($item->type);

            if ($writers === []) {
                // S87-era normal path: writers arrive with S88/S89.
                $this->logger->debug('MetadataWriteWorker: no writer supports this type, no-op', [
                    'item_id' => $item->id,
                    'type' => $item->type,
                ]);

                return true;
            }

            $mediaDir = dirname($item->path);
            foreach ($writers as $writer) {
                try {
                    $writer->write($item, $item->metadata, $mediaDir);
                } catch (Throwable $e) {
                    $this->logger->warning('MetadataWriteWorker: writer failed for item', [
                        'item_id' => $item->id,
                        'writer' => $writer::class,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            return true;
        } catch (Throwable $e) {
            $this->logger->error('MetadataWriteWorker: job failed outside writer isolation; requeued', [
                'item_id' => $job->itemId,
                'library_id' => $job->libraryId,
                'error' => $e->getMessage(),
                'error_class' => get_class($e),
            ]);
            $this->requeue($job);

            return false;
        }
    }

    /**
     * Put a claimed job back on the queue after a job-level failure.
     *
     * {@see MetadataWriteJobStore::enqueue()} keys the file by item id, so a
     * re-enqueue of the same job is idempotent — it cannot duplicate the
     * pending write even if the drain races itself.
     */
    private function requeue(MetadataWriteJob $job): void
    {
        try {
            $this->store->enqueue($job);
        } catch (Throwable $e) {
            // Queue IO itself failed at the last step: the job is lost, but
            // the tick survives and reports zero — same failure posture as
            // the original claim, and LOUD instead of silent.
            $this->logger->error('MetadataWriteWorker: requeue failed; job dropped', [
                'item_id' => $job->itemId,
                'error' => $e->getMessage(),
                'error_class' => get_class($e),
            ]);
        }
    }
}
