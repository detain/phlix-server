#!/usr/bin/env php
<?php

/**
 * Library Scan Worker — standalone runner (Step 1.1b).
 *
 * The standalone alternative to the managed worker that `start.php` spawns: run
 * this when you want the library-scan worker as its own isolated service (e.g. a
 * dedicated systemd unit on a box where `start.php` serves HTTP only). It reads
 * the SAME `config/process.php` settings as the embedded path.
 *
 * It drains the `library_scan_jobs` queue: {@see \Phlix\Media\Library\LibraryScanWorker}
 * polls with a {@see \Workerman\Timer} (NEVER a blocking `sleep`) and runs the
 * existing {@see \Phlix\Media\Library\LibraryManager} scan per claimed job.
 *
 * ⚠ **ONE DRAINING CONSUMER — `count` MUST STAY 1 (liveness-bounded reaper
 * restated 2026-12-03, S-server-library-19; the S96(c)/S150 note this replaces
 * is superseded history).** This header used to forbid running this script
 * alongside the `start.php`-EMBEDDED worker because `LibraryScanWorker::start()`
 * — called once per fork from the `onWorkerStart` hook below — calls
 * `ScanJobRepository::reapStaleJobs()`, which PRE-S-19 failed EVERY `running`
 * row in `library_scan_jobs` with no age guard and no `library_id` filter, so a
 * second consumer booting stamped the FIRST consumer's in-flight job `failed`
 * with `error = 'Interrupted by server restart'` while that scan carried on
 * unaware. That blind reaper is gone: migration 138 added `owner_token`,
 * `claimNext()` and `startRunning()` stamp each `running` row with its owning
 * process (`v1:<kind>:<boot-id>:<instance>:<host>:<pid>:<start-ticks>`), and
 * `reapStaleJobs()` is now LIVENESS-BOUNDED — a boot pass leaves every row whose
 * owner is still alive on this machine and boot generation `running`, and fails
 * only orphans: a dead or PID-recycled owner, a different boot generation, a
 * foreign host, or a legacy NULL stamp. Co-running this script with the managed
 * worker is therefore shipped, tested behaviour for BOTH claiming (the atomic
 * conditional UPDATE) and reaping, provided reaper and owner share a machine —
 * a stamp written on ANOTHER host cannot be probed here and stays reapable (the
 * conservative direction of /proc-based liveness, documented on the reaper).
 * What remains forbidden is two simultaneously DRAINING consumers: the
 * `library-scan` `count` this script honours MUST stay 1, because concurrent
 * forks double-run claimed work even though the boot reap is now owner-safe.
 * The execution plan listed this file "verify, not edit"; the contradiction the
 * plan could not foresee is that S-19's own landing made the verify-target
 * false, so this is that plan-ordered comment-only correction — no behaviour
 * here changed. See `config/process.php` and the
 * `ScanJobRepository::reapStaleJobs()` docblock for the full invariant.
 *
 * Usage:
 *   php scripts/run-library-scan-worker.php start          # foreground
 *   php scripts/run-library-scan-worker.php start -d       # daemonize
 *   php scripts/run-library-scan-worker.php stop
 *   php scripts/run-library-scan-worker.php restart
 *   php scripts/run-library-scan-worker.php status
 *
 * @since 1.1b
 */

declare(strict_types=1);

use Phlix\Common\Container\ContainerFactory;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Media\Library\LibraryScanWorker;
use Workerman\Worker;

$baseDir = dirname(__DIR__);
chdir($baseDir);
require_once $baseDir . '/vendor/autoload.php';
require_once __DIR__ . '/bootstrap_env.php';

// -----------------------------------------------------------------------------
// 0. Coroutine runtime — mirror start.php: set Swoole as the eventLoop driver
//    and enable coroutine hooks in the master process before any Worker is
//    instantiated. Degrades gracefully if ext-swoole is not available.
// -----------------------------------------------------------------------------

if (extension_loaded('swoole')) {
    Worker::$eventLoopClass = \Workerman\Events\Swoole::class;
    \Swoole\Runtime::enableCoroutine(SWOOLE_HOOK_ALL);
} else {
    trigger_error('Swoole extension not detected — coroutine runtime will not be active. Install ext-swoole to enable.', E_USER_WARNING);
}

// -----------------------------------------------------------------------------
// 1. Configuration (same assembly as start.php's HTTP worker).
// -----------------------------------------------------------------------------

/** @var array<string, mixed> $config */
$config = include $baseDir . '/config/server.php';
$config['db_config_path']     = $baseDir . '/config/database.php';
$config['logger_config_path'] = $baseDir . '/config/logger.php';

LoggerFactory::init($config['logger_config_path']);

// Worker settings: single source of truth in config/process.php.
$processCfgRaw = include $baseDir . '/config/process.php';
$processCfg = is_array($processCfgRaw) ? $processCfgRaw : [];
$scanCfgRaw = $processCfg['library-scan'] ?? [];
$scanCfg = is_array($scanCfgRaw) ? $scanCfgRaw : [];

$count = isset($scanCfg['count']) && is_int($scanCfg['count']) && $scanCfg['count'] > 0
    ? $scanCfg['count']
    : 1;
$pollSeconds = isset($scanCfg['poll_seconds']) && is_int($scanCfg['poll_seconds']) && $scanCfg['poll_seconds'] > 0
    ? $scanCfg['poll_seconds']
    : 5;

// -----------------------------------------------------------------------------
// 2. Scan worker. The container can't be built before fork (it caches
//    workerman/mysql PDO sockets and the like), so build it inside
//    onWorkerStart so each child has its own copy of long-lived state.
// -----------------------------------------------------------------------------

$worker = new Worker();
$worker->count = $count;
$worker->name = 'phlix-library-scan';

$worker->onWorkerStart = static function (Worker $w) use ($config, $pollSeconds): void {
    $container = ContainerFactory::create($config);
    /** @var LibraryScanWorker $scanWorker */
    $scanWorker = $container->get(LibraryScanWorker::class);
    // ⚠ start() runs the LIVENESS-BOUNDED boot reap before it begins draining
    // (see the header; owner_token + Detached probe since S-19/migration 138):
    // rows stamped by a process still alive on this machine are spared, and
    // only orphans — dead/recycled pid, different boot, foreign host, or a
    // legacy NULL stamp — are failed. If the managed worker in
    // config/process.php is also up on this machine, its live job survives this
    // pass. One DRAINING consumer only, count:1: two forks draining at once
    // double-run claimed work even though the reap itself is now owner-safe.
    $scanWorker->start($pollSeconds);
};

Worker::runAll();
