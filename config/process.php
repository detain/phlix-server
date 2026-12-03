<?php

/**
 * Managed worker-process settings (Step 1.1b).
 *
 * Single source of truth for the long-running worker processes this app
 * supervises alongside its HTTP worker.
 *
 * IMPORTANT: this app uses a HAND-ROLLED `start.php` that builds `Worker`s and
 * calls `Worker::runAll()` itself — it does NOT boot through Webman's
 * `support\App::run()`, so this file is NOT auto-consumed by the framework and
 * deliberately does NOT use Webman's `handler`/`constructor` instantiation
 * contract (that contract cannot supply this worker's DI dependencies). Instead
 * it carries PLAIN SETTINGS read by:
 *   - `start.php` — spawns each enabled entry as a managed `count`-sized sibling
 *     `Worker` under the same `Worker::runAll()` process group; and
 *   - `scripts/run-library-scan-worker.php` — the standalone alternative for
 *     operators who run the scan worker as its own isolated service.
 *
 * ⚠ **DO NOT RAISE `library-scan`'s `count`, AND DO NOT RUN TWO DRAINING
 * CONSUMERS (liveness-bounded reaper restated 2026-12-03, S-server-library-19;
 * the S96(c) note this replaces is superseded history).** This paragraph used to
 * forbid running both paths at once because `LibraryScanWorker::start()` calls
 * `ScanJobRepository::reapStaleJobs()`, which PRE-S-19 failed EVERY `running`
 * row in the table with no age guard and no `library_id` filter — correct only
 * while nothing else was draining this queue, since it is how a job orphaned by
 * a crash stops spinning the UI forever. Migration 138 gave every `running` row
 * an `owner_token` stamp (`claimNext()` stamps the worker kind,
 * `startRunning()`/`startRunningIfIdle()` the cli kind), and the reap is now
 * LIVENESS-BOUNDED: a boot pass leaves every row whose owner is still alive on
 * this machine and boot generation `running`, and fails only orphans — a dead
 * or PID-recycled owner, a different boot generation, a foreign host, or a
 * legacy NULL stamp. The standalone script and the managed worker may therefore
 * coexist on ONE machine for claiming AND reaping; a row stamped on ANOTHER
 * host cannot be probed here and stays reapable (the documented conservative
 * limit of /proc-based liveness). What stays forbidden is two simultaneously
 * DRAINING consumers: `count` MUST stay 1, because concurrent forks double-run
 * claimed work no matter how atomic the claim is. See
 * `LibraryScanWorker::start()` and the `ScanJobRepository::reapStaleJobs()`
 * docblock for the full invariant.
 *
 * Each entry:
 *   - `enabled`      bool — when false, `start.php` does not spawn the worker.
 *   - `count`        int  — number of worker processes. For `library-scan` this MUST
 *                           stay 1 (see the reaper warning above); `claimNext()`
 *                           being atomic is not sufficient on its own.
 *   - `poll_seconds` int  — `Workerman\Timer` poll interval for the loop.
 *
 * @return array<string, array{enabled: bool, count: int, poll_seconds: int}>
 */

declare(strict_types=1);

return [
    // ⚠ `count` MUST remain 1: two draining forks double-run claimed work.
    // (Since S-19/migration 138 the boot reaper is liveness-bounded via
    // owner_token, so the invariant is about DRAINING, not about reaping.)
    'library-scan' => [
        'enabled'      => true,
        'count'        => 1,
        'poll_seconds' => 5,
    ],

    // Plugin auto-update worker. Each tick is a cheap no-op unless the operator
    // has enabled auto-update in the admin Plugins section, so a slow daily
    // cadence is fine — the toggle is honoured without a restart.
    'plugin-auto-update' => [
        'enabled'      => true,
        'count'        => 1,
        'poll_seconds' => 86400,
    ],

    // SV-0.7: marker/intro-detection worker. Drains the file-based job queue
    // (marker_detection.job_queue_dir) of shows needing intro/outro detection.
    // Each tick runs one show's detection; a backlog of N drains in ≤ N ticks.
    'marker-detection' => [
        'enabled'      => true,
        'count'        => 1,
        'poll_seconds' => 30,   // matches config/marker_detection.php worker_interval
    ],

    // SV-1.3: chapter-thumbnail + trickplay generation worker. Drains the
    // file-based job queue (media_asset_jobs.job_queue_dir) of media items
    // awaiting per-chapter thumbnail and trickplay sprite generation.
    // Bounded concurrency (max_concurrent) limits parallel ffmpeg runs.
    'media-asset' => [
        'enabled'      => true,
        'count'        => 1,
        'poll_seconds' => 30,   // matches config/media_asset_jobs.php worker_interval
    ],

    // SV-2.9: similarity computation worker. Drains the file-based job queue
    // (similarity_jobs.job_queue_dir) of media items awaiting item-similarity
    // computation. Without this consumer the scanner's per-item enqueue would
    // accumulate undrained in /tmp (disk leak). Bounded concurrency
    // (max_concurrent) limits parallel per-library candidate scans.
    'similarity' => [
        'enabled'      => true,
        'count'        => 1,
        'poll_seconds' => 30,   // matches config/similarity_jobs.php worker_interval
    ],

    // S215: TMDB box-set collection sync worker. Drains the file-based job
    // queue (collection_jobs.job_queue_dir) of media items awaiting collection
    // membership sync. The scanner only ENQUEUES — the sync's TMDB HTTPS calls
    // are blocking cURL on this transport and must never stall the scan loop.
    // Without this consumer the queue would accumulate undrained in /tmp
    // (disk leak). max_concurrent (config/collection_jobs.php) bounds parallel
    // TMDB request volume (the API rate-limits per key).
    'collection' => [
        'enabled'      => true,
        'count'        => 1,
        'poll_seconds' => 30,   // matches config/collection_jobs.php worker_interval
    ],

    // S87: metadata write-back worker. Drains the file-based job queue
    // (metadata_write_jobs.job_queue_dir) of media items awaiting canonical
    // metadata to be written back to disk by plugin writers
    // (MetadataWriterInterface — sidecars in S88, embedded tags in S89). The
    // scanner only ENQUEUES, gated per library on options.metadataWrite.enabled
    // (default OFF). Without this consumer the queue would accumulate undrained
    // in /tmp (disk leak); inside it the fork re-runs PluginLoader::
    // bootstrapEnabled() because plugin registries are per-process state.
    'metadata-write' => [
        'enabled'      => true,
        'count'        => 1,
        'poll_seconds' => 30,   // matches config/metadata_write_jobs.php worker_interval
    ],

    // S-server-plugins-10: webhook delivery recovery sweeper. Polls the
    // webhook_deliveries table for DUE rows no in-process timer will ever
    // fire again — restart backlogs mid-backoff, crash-before-first-tick
    // rows (next_retry_at default now makes them due-at-birth, migration
    // 133), and 'processing' leases whose executor died. The prompt retry
    // timers stay armed (latency), but durability no longer depends on the
    // process that queued the row staying alive. 30 s recovery latency on a
    // path whose own backoff ladder starts at 30 s; a busy poll would only
    // compete with the HTTP pool for one indexed range read.
    'webhook-retry-sweep' => [
        'enabled'      => true,
        'count'        => 1,
        'poll_seconds' => 30,
    ],
];
