<?php

/**
 * Phlix media server component: Logger — shipped config policy (S130).
 *
 * Reads the REAL `config/logger.php` (not a hand-built mirror) and pins the two
 * decisions S130 made: the general app.log runs at a deliberate production level
 * (not the inherited `debug` default), and every file log is size-bounded. These
 * are the assertions that go RED if the policy is quietly reverted.
 *
 * MUTATION PROOF:
 *   - change the `file` handler level back to `debug`  -> test_appLogFileLevelIsDeliberate RED;
 *   - change any handler type off `size_rotating`, or drop its `max_file_size_mb`
 *     -> test_everyFileHandlerIsSizeBounded RED.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Common\Logger;

use Monolog\Handler\StreamHandler;
use Monolog\Handler\WhatFailureGroupHandler;
use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\StructuredLogger;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

class LoggerConfigPolicyTest extends TestCase
{
    private string $tempDir;

    #[\Override]
    protected function setUp(): void
    {
        // Scratch for the behavioural fallback arms below; the config-shape
        // pins only ever READ config/logger.php.
        $this->tempDir = sys_get_temp_dir() . '/phlix_logpolicy_' . bin2hex(random_bytes(4));
        mkdir($this->tempDir, 0700);
        StructuredLogger::resetLoggingDeathNotices();
    }

    #[\Override]
    protected function tearDown(): void
    {
        StructuredLogger::resetLoggingDeathNotices();
        @rmdir($this->tempDir);
    }

    /**
     * @return array{handlers: array<string, array<string, mixed>>}
     */
    private function loadConfig(): array
    {
        $config = require __DIR__ . '/../../../../config/logger.php';
        $this->assertIsArray($config);
        $this->assertArrayHasKey('handlers', $config);
        /** @var array{handlers: array<string, array<string, mixed>>} $config */
        return $config;
    }

    public function test_appLogFileLevelIsDeliberateNotDebugDefault(): void
    {
        $file = $this->loadConfig()['handlers']['file'];

        // info is the deliberate S130 production choice: keep the scanners'
        // info + warning + error, drop only the verbose per-item debug chatter.
        $this->assertSame('info', $file['level'], 'app.log level must be the deliberate production value, not debug');
    }

    public function test_everyFileHandlerIsSizeBounded(): void
    {
        foreach ($this->loadConfig()['handlers'] as $name => $handler) {
            $type = $handler['type'] ?? null;
            // R14-09 amended the S130 law precisely: what reaches the DISK
            // must be size_rotating; a stream sink to php://stdout owns no
            // disk and is exempt — but it must be a stdout stream, never a
            // hand-rolled file path dodging the size bound.
            if ($type === 'stream') {
                $this->assertSame(
                    'php://stdout',
                    $handler['path'] ?? null,
                    "stream handler '{$name}' must write to php://stdout, not to disk",
                );
                continue;
            }
            $this->assertSame(
                'size_rotating',
                $type,
                "handler '{$name}' must be size_rotating so its on-disk size is capped",
            );
            $this->assertArrayHasKey('max_file_size_mb', $handler, "handler '{$name}' must declare a size ceiling");
            $this->assertIsInt($handler['max_file_size_mb']);
            $this->assertGreaterThan(0, $handler['max_file_size_mb'], "handler '{$name}' ceiling must be positive");
            $shardCount = (int) ($handler['max_files'] ?? -1);
            $this->assertGreaterThanOrEqual(0, $shardCount, "handler '{$name}' shard count must be >= 0");
        }
    }

    public function test_appLogDocumentedWorstCaseFootprintIsBounded(): void
    {
        $file = $this->loadConfig()['handlers']['file'];

        // The (max_files + 1) * max_file_size_mb arithmetic the config header
        // documents for app.log; a ceiling change must update that prose too.
        $worstCaseMb = ((int) $file['max_files'] + 1) * (int) $file['max_file_size_mb'];
        $this->assertSame(240, $worstCaseMb, 'app.log worst-case footprint is pinned to the documented 240 MB');
    }

    public function test_auditSinkIsDedicatedSizeBoundedAndFloorExempt(): void
    {
        // once-013: the audit trail gets its OWN sink, and `fixed_level` is
        // the declared exemption from PHLIX_LOG_LEVEL — an operator dropping
        // the floor to `error` during an incident must not silence the
        // failed-auth warnings that incident review needs afterwards.
        $handlers = $this->loadConfig()['handlers'];
        $audit = $handlers['audit'] ?? null;

        $this->assertIsArray($audit, 'config must declare a dedicated audit handler');
        $this->assertSame('audit.log', basename((string) $audit['path']));
        $this->assertSame('size_rotating', $audit['type']);
        $this->assertSame([LogChannels::AUDIT], $audit['channels']);
        $this->assertSame('info', $audit['fixed_level']);

        // Every OTHER shipped handler stays governed by the knob: a stray
        // fixed_level there would silently widen the exemption surface.
        foreach (['file', 'error', 'events', 'plugins', 'stdout'] as $name) {
            $this->assertArrayNotHasKey('fixed_level', $handlers[$name], "handler '{$name}' must stay floor-governed");
        }
    }

    public function test_zeroHandlerConfigFallsBackToStderrAndNoticesOnce(): void
    {
        // once-014: a channel that resolves to ZERO handlers used to discard
        // every record in total silence (LoggerFactory::loadConfig returning
        // [] on a missing config path included). Now: one-time notice + a
        // minimal php://stderr sink, and NOT a notice per construction.
        StructuredLogger::resetLoggingDeathNotices();
        $noticeFile = $this->tempDir . '/death-notice.log';
        $previous = ini_get('error_log');
        ini_set('error_log', $noticeFile);
        try {
            $logger = new StructuredLogger('deadchannel', ['handlers' => []]);

            $monolog = (new ReflectionProperty(StructuredLogger::class, 'logger'))->getValue($logger);
            $attached = $monolog->getHandlers();
            $this->assertCount(1, $attached, 'the fallback sink must attach when nothing else did');
            /** @var array<int, mixed> $attached */
            $this->assertInstanceOf(WhatFailureGroupHandler::class, $attached[0]);
            $inner = (new ReflectionProperty(WhatFailureGroupHandler::class, 'handlers'))->getValue($attached[0]);
            $this->assertInstanceOf(StreamHandler::class, $inner[0]);
            $this->assertSame('php://stderr', $inner[0]->getUrl());

            // A second zero-handler build (another channel) attaches its own
            // sink but stays SILENT — once per process, not once per logger.
            new StructuredLogger('deadchannel-2', ['handlers' => []]);

            $notices = array_values(array_filter(
                file($noticeFile, FILE_IGNORE_NEW_LINES) ?: [],
                static fn (string $line): bool => str_contains($line, 'zero-handler'),
            ));
            $this->assertCount(1, $notices, 'exactly one once-per-process notice');
            $this->assertStringContainsString('deadchannel', $notices[0]);
        } finally {
            ini_set('error_log', is_string($previous) ? $previous : '');
            @unlink($noticeFile);
        }
    }

    public function test_swallowedWriteFailureNoticesOncePerRateWindow(): void
    {
        // once-014 second half: WhatFailureGroup still NEVER throws (the
        // PHP 8.5 + Swoole hazard law holds), but the swallow stops being
        // forever-invisible: one rate-limited stderr notice per window.
        StructuredLogger::resetLoggingDeathNotices();
        $noticeFile = $this->tempDir . '/write-failure.log';
        // Monolog's StreamHandler CREATES missing parent dirs, so "no such
        // subdir" would not throw at all — make the dir exist but non-writable
        // (we run unprivileged): fopen() then fails -> UnexpectedValueException
        // inside handle() -> swallowed by the wrapper -> rate-limited notice.
        $deadDir = $this->tempDir . '/read-only-subdir';
        mkdir($deadDir, 0500);
        $previous = ini_get('error_log');
        ini_set('error_log', $noticeFile);
        try {
            $logger = new StructuredLogger('swallow', [
                'handlers' => [
                    'bad' => [
                        'type' => 'stream',
                        'path' => $deadDir . '/dead.log',
                        'level' => 'debug',
                    ],
                ],
            ]);

            // Logging must survive the throw (no exception escapes) AND shout
            // about it — once, not per record.
            $logger->error('record one');
            $logger->error('record two');

            $this->assertFileDoesNotExist($deadDir . '/dead.log');

            $notices = array_values(array_filter(
                file($noticeFile, FILE_IGNORE_NEW_LINES) ?: [],
                static fn (string $line): bool => str_contains($line, 'swallowed log-write failure'),
            ));
            $this->assertCount(1, $notices, 'exactly one rate-limited notice for two swallowed failures');
        } finally {
            ini_set('error_log', is_string($previous) ? $previous : '');
            @unlink($noticeFile);
            @chmod($deadDir, 0700);
            @rmdir($deadDir);
        }
    }
}
