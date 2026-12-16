<?php

/**
 * Phlix media server component: Logger — per-request correlation (once-012).
 *
 * Pins the law that ONE request id (and, when authenticated, the auth-VERIFIED
 * user id) is minted once per request at the HTTP boundary and carried by
 * EVERY record the request emits — never the old per-record `uniqid()` that
 * made correlation impossible, and never harvested from ambient globals
 * (platform-053 stays honored: the coroutine context is request-scoped, the
 * processor reads ONLY that + the trusted proxy header).
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Common\Logger;

use Phlix\Common\Logger\StructuredLogger;
use Phlix\Server\Http\RequestContext;
use PHPUnit\Framework\TestCase;
use support\Context;

class RequestCorrelationTest extends TestCase
{
    private string $tempDir;
    private string $logFile;

    #[\Override]
    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/phlix_corr_' . bin2hex(random_bytes(4));
        mkdir($this->tempDir, 0700);
        $this->logFile = $this->tempDir . '/correlation.log';
        unset($_SERVER['HTTP_X_REQUEST_ID']);
        $this->clearContext();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->clearContext();
        unset($_SERVER['HTTP_X_REQUEST_ID']);
        @unlink($this->logFile);
        @rmdir($this->tempDir);
        parent::tearDown();
    }

    private function clearContext(): void
    {
        Context::set(StructuredLogger::CONTEXT_REQUEST_ID, null);
        Context::set(StructuredLogger::CONTEXT_USER_ID, null);
    }

    /**
     * @param array<string, bool> $processors
     */
    private function logger(array $processors = ['request_id' => true, 'user_id' => true]): StructuredLogger
    {
        return new StructuredLogger('correlation', [
            'handlers' => [
                'file' => ['type' => 'stream', 'path' => $this->logFile, 'level' => 'debug'],
            ],
            'processors' => $processors,
        ]);
    }

    /** @return list<string> */
    private function lines(): array
    {
        if (!file_exists($this->logFile)) {
            return [];
        }
        $raw = explode("\n", rtrim((string) file_get_contents($this->logFile), "\n"));

        return array_values(array_filter($raw, static fn (string $l): bool => $l !== ''));
    }

    /** @return list<string> every request_id value that reached the file */
    private function requestIds(): array
    {
        $ids = [];
        foreach ($this->lines() as $line) {
            if (preg_match('/"request_id":"([^"]*)"/', $line, $m) === 1) {
                $ids[] = $m[1];
            }
        }

        return $ids;
    }

    public function test_request_id_is_carried_unchanged_by_every_record_of_one_request(): void
    {
        Context::set(StructuredLogger::CONTEXT_REQUEST_ID, 'req-pin-0123456789abcdef0123');
        $logger = $this->logger();
        $logger->info('first record');
        $logger->warning('second record');

        $this->assertSame(
            ['req-pin-0123456789abcdef0123', 'req-pin-0123456789abcdef0123'],
            $this->requestIds(),
            'both records of one request context must carry the SAME id (once-012)',
        );
    }

    public function test_user_id_is_attached_when_the_boundary_published_one(): void
    {
        Context::set(StructuredLogger::CONTEXT_REQUEST_ID, 'req-user-1');
        Context::set(StructuredLogger::CONTEXT_USER_ID, 'user-77');
        $this->logger()->info('authenticated record');

        $this->assertStringContainsString('"user_id":"user-77"', $this->lines()[0]);
    }

    public function test_no_user_id_field_when_no_identity_is_published(): void
    {
        Context::set(StructuredLogger::CONTEXT_REQUEST_ID, 'req-anon-1');
        $this->logger()->info('anonymous record');

        $this->assertStringNotContainsString('"user_id"', $this->lines()[0]);
    }

    public function test_trusted_header_still_serves_when_no_context_id_exists(): void
    {
        $_SERVER['HTTP_X_REQUEST_ID'] = 'hdr-123';
        $this->logger()->info('header path');

        $this->assertSame(['hdr-123'], $this->requestIds());
    }

    public function test_process_fallback_id_is_stable_and_opaque(): void
    {
        $logger = $this->logger();
        $logger->info('one');
        $logger->info('two');

        $ids = $this->requestIds();
        $this->assertCount(2, $ids);
        $this->assertSame($ids[0], $ids[1], 'no per-record churn: the fallback is minted once per process');
        $this->assertMatchesRegularExpression('/^proc-[0-9a-f]{16}$/', $ids[0]);
    }

    public function test_correlation_processors_off_by_default_in_hand_built_configs(): void
    {
        // Configs without the processors key keep the historic zero-extra shape
        // (guards the false-gate contract every existing suite relies on).
        $this->logger([])->info('no processors');

        $this->assertStringNotContainsString('"request_id"', $this->lines()[0]);
    }

    public function test_shipped_config_enables_both_correlation_processors(): void
    {
        $config = require __DIR__ . '/../../../../config/logger.php';
        $this->assertIsArray($config);
        $processors = $config['processors'] ?? null;
        $this->assertIsArray($processors, 'config/logger.php must ship the correlation processors (once-012)');
        $this->assertTrue($processors['request_id'] ?? false);
        $this->assertTrue($processors['user_id'] ?? false);
    }

    public function test_user_id_context_key_is_the_same_literal_requestcontext_uses(): void
    {
        // One key, two spellings: the HTTP boundary publishes via
        // RequestContext::setUserId(), the processor reads via
        // StructuredLogger::CONTEXT_USER_ID — the literals MUST stay identical.
        $this->assertSame(RequestContext::KEY_USER_ID, StructuredLogger::CONTEXT_USER_ID);

        RequestContext::setUserId('user-mw-9');
        $this->assertSame('user-mw-9', Context::get(StructuredLogger::CONTEXT_USER_ID));
    }

    public function test_http_handler_publishes_the_minted_uid_once_and_clears_in_finally(): void
    {
        $source = (string) file_get_contents(
            __DIR__ . '/../../../../src/Server/Workerman/HttpHandler.php',
        );

        $this->assertSame(
            1,
            preg_match_all(
                '/Context::set\(\s*StructuredLogger::CONTEXT_REQUEST_ID\s*,\s*\$requestUid\b/',
                $source,
            ),
            'exactly one publish of the minted uid, right at the boundary (once-012)',
        );

        $publish = strpos($source, 'Context::set(StructuredLogger::CONTEXT_REQUEST_ID, $requestUid);');
        $authenticate = strpos($source, '$this->authenticator->authenticate($request);');
        $publishUser = strpos($source, 'RequestContext::setUserId($request->userId);');
        $clear = strpos($source, 'Context::set(StructuredLogger::CONTEXT_REQUEST_ID, null);');

        $this->assertIsInt($publish);
        $this->assertIsInt($authenticate);
        $this->assertIsInt($publishUser, 'the auth-VERIFIED identity must be published after authenticate()');
        $this->assertIsInt($clear, 'the finally must clear the published id (keep-alive law)');
        $this->assertLessThan($authenticate, $publish, 'id published BEFORE authentication');
        $this->assertLessThan($publishUser, $authenticate, 'identity published AFTER authenticate()');
        $this->assertLessThan($clear, $publishUser, 'clearance happens after publication');
    }
}
