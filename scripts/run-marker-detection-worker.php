#!/usr/bin/env php
<?php

/**
 * Marker Detection Worker CLI
 *
 * Runs the BackgroundDetectorWorker in a loop to process
 * intro/outro detection jobs from the queue.
 *
 * Usage: php scripts/run-marker-detection-worker.php
 *
 * @since 0.12.0
 */

declare(strict_types=1);

$baseDir = dirname(__DIR__);
require_once $baseDir . '/vendor/autoload.php';
require_once __DIR__ . '/bootstrap_env.php';

use Phlix\Common\Database\ConnectionPool;
use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Media\Library\ItemRepository;
use Phlix\Media\Markers\Detection\BackgroundDetectorWorker;
use Phlix\Media\Markers\Detection\IntroDetectionJob;
use Phlix\Media\Markers\Detection\MarkerCandidateRepository;
use Phlix\Media\Markers\Detection\MarkerCandidateStore;
use Phlix\Media\Markers\Fingerprinting\ChromaPrintFactory;
use Phlix\Media\Markers\Fingerprinting\FingerprintRepository;

$config = require $baseDir . '/config/marker_detection.php';

$db = ConnectionPool::getConnection('mysql');

$itemRepo = new ItemRepository($db);
$fingerprintRepo = new FingerprintRepository($itemRepo);
$chromaPrint = ChromaPrintFactory::build('fpcalc');
$candidateStore = new MarkerCandidateStore($config['job_queue_dir']);
$candidateRepo = new MarkerCandidateRepository($itemRepo);

// Bootstrap the logger the same way the other scripts do (run-library-scan-worker.php,
// sweep-segment-cache.php): handlers come from config/logger.php, and a foreground
// run sees them on stdout when PHLIX_LOG_STDOUT is set.
LoggerFactory::init($baseDir . '/config/logger.php');
$logger = LoggerFactory::get(LogChannels::MEDIA);

$job = new IntroDetectionJob(
    $fingerprintRepo,
    $itemRepo,
    $chromaPrint,
    $logger,
    $config['min_episodes_for_detection'],
);

$worker = new BackgroundDetectorWorker(
    $job,
    $candidateStore,
    $candidateRepo,
    $logger,
);

echo "Marker Detection Worker started.\n";
echo "Queue directory: {$config['job_queue_dir']}\n";
echo "Worker interval: {$config['worker_interval']}s\n";
echo "Press Ctrl+C to stop.\n\n";

$worker->runLoop($config['worker_interval']);
