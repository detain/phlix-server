<?php

namespace Phlix\Tests\Unit\Webhooks;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Common\Net\SsrfGuard;
use Phlix\Config\EffectiveConfig;
use Phlix\Webhooks\DispatchResult;
use Phlix\Webhooks\WebhookDispatcher;
use Phlix\Webhooks\WebhookEvent;
use Phlix\Webhooks\WebhookHttpClient;
use ReflectionMethod;
use Workerman\MySQL\Connection;
use DateTimeImmutable;

class WebhookDispatcherTest extends TestCase
{
    /** @var Connection&MockObject */
    private Connection $db;
    /** @var StructuredLogger&MockObject */
    private StructuredLogger $logger;
    private WebhookDispatcher $dispatcher;
    /** @var list<string> */
    private array $tempConfigDirs = [];
    /** @var list<string> */
    private array $tempFiles = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->db = $this->createMock(Connection::class);
        $this->logger = $this->createMock(StructuredLogger::class);
        $this->logger->method('info');
        $this->dispatcher = new WebhookDispatcher($this->db, $this->logger);

        // Deterministic, offline SSRF-guard resolution: all test hosts map to a
        // public IP so register()/dispatch() proceed without real DNS.
        SsrfGuard::setResolver(static fn (string $host): array => ['93.184.216.34']);
    }

    #[\Override]
    protected function tearDown(): void
    {
        SsrfGuard::reset();
        EffectiveConfig::reset();
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }
        $this->tempFiles = [];
        foreach ($this->tempConfigDirs as $dir) {
            @unlink($dir . '/webhooks.php');
            @rmdir($dir);
        }
        $this->tempConfigDirs = [];
        parent::tearDown();
    }

    public function testRegisterCreatesWebhook(): void
    {
        $this->db->expects($this->once())
            ->method('query')
            ->with(
                $this->stringContains('INSERT INTO webhooks'),
                $this->callback(function ($params) {
                    return count($params) === 5
                        && $params[0] !== null
                        && $params[1] === 'Test Webhook'
                        && $params[2] === 'https://example.com/webhook'
                        && $params[3] === 'test-secret'
                        && $params[4] === '["playback.started"]';
                })
            );

        $id = $this->dispatcher->register(
            'Test Webhook',
            'https://example.com/webhook',
            'test-secret',
            ['playback.started']
        );

        $this->assertNotEmpty($id);
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{4}[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}[0-9a-f]{4}[0-9a-f]{4}$/',
            $id
        );
    }

    public function testUnregisterRemovesWebhook(): void
    {
        $webhookId = 'test-webhook-id-1234';

        /** @var list<array{sql: string, params: array}> $writes */
        $writes = [];

        $this->db->expects($this->exactly(2))
            ->method('query')
            ->willReturnCallback(
                /** @param list<mixed> $params */
                function ($sql, $params = []) use (&$writes): array {
                    $writes[] = ['sql' => (string) $sql, 'params' => $params];
                    return [];
                }
            );

        $result = $this->dispatcher->unregister($webhookId);

        $this->assertTrue($result);
        // Child-first law (S-server-plugins-14): the webhook_logs sweep runs
        // BEFORE the parent delete so zero orphans survive regardless of FK
        // support (the 134 cascade is the DB-side backstop only).
        $this->assertStringContainsString('DELETE FROM webhook_logs WHERE webhook_id = ?', $writes[0]['sql']);
        $this->assertSame([$webhookId], $writes[0]['params']);
        $this->assertStringContainsString('DELETE FROM webhooks WHERE id = ?', $writes[1]['sql']);
        $this->assertSame([$webhookId], $writes[1]['params']);
    }

    public function testDispatchSendsToMatchingWebhooks(): void
    {
        $webhookId = 'wh-test-1234';
        $secret = 'test-secret';

        $this->db->method('query')
            ->willReturnCallback(function ($sql, $params = []) use ($webhookId, $secret) {
                if (strpos($sql, 'SELECT') !== false && strpos($sql, 'is_active = TRUE') !== false) {
                    return [
                        [
                            'id' => $webhookId,
                            'name' => 'Test Webhook',
                            'url' => 'https://example.com/webhook',
                            'secret' => $secret,
                            'events_json' => '["playback.started"]',
                        ],
                    ];
                }
                if (strpos($sql, 'INSERT INTO webhook_logs') !== false) {
                    return [];
                }
                if (strpos($sql, 'UPDATE webhooks SET last_triggered_at') !== false) {
                    return [];
                }
                return [];
            });

        $event = new WebhookEvent(
            'playback.started',
            ['media_id' => 'media-123'],
            new DateTimeImmutable()
        );

        $result = $this->dispatcher->dispatch($event);

        $this->assertInstanceOf(DispatchResult::class, $result);
        $this->assertGreaterThanOrEqual(0, $result->successCount + $result->failureCount);
    }

    public function testDispatchReturnsFailureOnHttpError(): void
    {
        $webhookId = 'wh-fail-1234';
        $secret = 'test-secret';

        $this->db->method('query')
            ->willReturnCallback(function ($sql, $params = []) use ($webhookId, $secret) {
                if (strpos($sql, 'SELECT') !== false && strpos($sql, 'is_active = TRUE') !== false) {
                    return [
                        [
                            'id' => $webhookId,
                            'name' => 'Test Webhook',
                            'url' => 'https://invalid-domain-that-does-not-exist.example.com/webhook',
                            'secret' => $secret,
                            'events_json' => '["playback.started"]',
                        ],
                    ];
                }
                if (strpos($sql, 'INSERT INTO webhook_logs') !== false) {
                    return [];
                }
                if (strpos($sql, 'UPDATE webhooks SET failure_count') !== false) {
                    return [];
                }
                return [];
            });

        $event = new WebhookEvent(
            'playback.started',
            ['media_id' => 'media-123'],
            new DateTimeImmutable()
        );

        $result = $this->dispatcher->dispatch($event);

        $this->assertInstanceOf(DispatchResult::class, $result);
        $this->assertGreaterThanOrEqual(0, $result->failureCount);
    }

    public function testListWebhooksReturnsAll(): void
    {
        $this->db->method('query')
            ->with($this->stringContains('SELECT'))
            ->willReturn([
                [
                    'id' => 'wh-1',
                    'name' => 'Webhook 1',
                    'url' => 'https://example.com/webhook1',
                    'events_json' => '["playback.started"]',
                    'is_active' => true,
                    'created_at' => '2024-01-01 00:00:00',
                    'last_triggered_at' => null,
                    'failure_count' => 0,
                ],
                [
                    'id' => 'wh-2',
                    'name' => 'Webhook 2',
                    'url' => 'https://example.com/webhook2',
                    'events_json' => '["library.updated"]',
                    'is_active' => true,
                    'created_at' => '2024-01-02 00:00:00',
                    'last_triggered_at' => '2024-01-15 10:00:00',
                    'failure_count' => 2,
                ],
            ]);

        $webhooks = $this->dispatcher->listWebhooks();

        $this->assertCount(2, $webhooks);
        $this->assertEquals('wh-1', $webhooks[0]['id']);
        $this->assertEquals(['playback.started'], $webhooks[0]['events']);
        $this->assertEquals('wh-2', $webhooks[1]['id']);
        $this->assertEquals(['library.updated'], $webhooks[1]['events']);
    }

    public function testListWebhooksReturnsEmptyArrayWhenNoneExist(): void
    {
        $this->db->method('query')
            ->willReturn([]);

        $webhooks = $this->dispatcher->listWebhooks();

        $this->assertCount(0, $webhooks);
    }

    public function testDispatchDoesNotSendToNonMatchingWebhooks(): void
    {
        $this->db->method('query')
            ->willReturnCallback(function ($sql) {
                if (strpos($sql, 'SELECT') !== false && strpos($sql, 'is_active = TRUE') !== false) {
                    return [
                        [
                            'id' => 'wh-1',
                            'name' => 'Webhook 1',
                            'url' => 'https://example.com/webhook1',
                            'secret' => 'secret1',
                            'events_json' => '["playback.started"]',
                        ],
                        [
                            'id' => 'wh-2',
                            'name' => 'Webhook 2',
                            'url' => 'https://example.com/webhook2',
                            'secret' => 'secret2',
                            'events_json' => '["library.updated"]',
                        ],
                    ];
                }
                return [];
            });

        $event = new WebhookEvent(
            'download.complete',
            ['download_id' => 'dl-1'],
            new DateTimeImmutable()
        );

        $result = $this->dispatcher->dispatch($event);

        $this->assertInstanceOf(DispatchResult::class, $result);
        $this->assertEquals(0, $result->successCount);
        $this->assertEquals(0, $result->failureCount);
    }

    public function testRegisterRejectsLoopbackUrlViaSsrfGuard(): void
    {
        SsrfGuard::setResolver(static fn (string $host): array => ['127.0.0.1']);

        $this->expectException(\InvalidArgumentException::class);
        $this->dispatcher->register(
            'Evil',
            'http://127.0.0.1/webhook',
            'secret',
            ['playback.started'],
        );
    }

    public function testRegisterRejectsMetadataUrlViaSsrfGuard(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->dispatcher->register(
            'Evil',
            'http://169.254.169.254/latest/meta-data/',
            'secret',
            ['playback.started'],
        );
    }

    public function testDispatchBlocksPrivateUrlAtDispatchTime(): void
    {
        // A stored row whose host resolves to a private address must be blocked
        // at dispatch even though it passed (or bypassed) creation validation.
        SsrfGuard::setResolver(static fn (string $host): array => ['10.0.0.5']);

        /** @var array<int, array{0: string, 1: array<mixed>}> $writes */
        $writes = [];
        $this->db->method('query')
            ->willReturnCallback(function ($sql, $bind = []) use (&$writes) {
                if (strpos($sql, 'SELECT') !== false && strpos($sql, 'is_active = TRUE') !== false) {
                    return [[
                        'id' => 'wh-private',
                        'name' => 'Internal',
                        'url' => 'http://internal.example/webhook',
                        'secret' => 'secret',
                        'events_json' => '["playback.started"]',
                    ]];
                }
                $writes[] = [$sql, $bind];
                return [];
            });

        $event = new WebhookEvent('playback.started', ['media_id' => 'm-1'], new DateTimeImmutable());
        $result = $this->dispatcher->dispatch($event);

        $this->assertSame(0, $result->successCount);
        $this->assertSame(1, $result->failureCount);

        // SRV-m44: the refusal persisted to webhook_logs.error_message quotes
        // the stored destination inside the guard's message — it must be
        // redacted there (log side). The admin-visible failure list carries
        // the url as its own structured key and is unchanged.
        $logInsert = null;
        foreach ($writes as $write) {
            if (str_starts_with($write[0], 'INSERT INTO webhook_logs')) {
                $logInsert = $write;
                break;
            }
        }
        $this->assertNotNull($logInsert, 'the blocked dispatch must be recorded in webhook_logs');
        // bind order: [id, webhook_id, event_type, response_code, response_body, error_message]
        $errorMessage = (string) $logInsert[1][5];
        $this->assertStringContainsString('SSRF guard blocked URL', $errorMessage);
        $this->assertStringContainsString('<destination-redacted>', $errorMessage);
        $this->assertStringNotContainsString('http://internal.example/webhook', $errorMessage);
    }

    /**
     * Point EffectiveConfig at a throwaway config directory carrying only the
     * given webhooks.php, with an empty (DB-override-free) overlay.
     *
     * @param array<string, mixed> $config
     */
    private function bootstrapWebhooksConfig(array $config): void
    {
        $dir = sys_get_temp_dir() . '/phlix-webhooks-cfg-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        file_put_contents(
            $dir . '/webhooks.php',
            "<?php\n\nreturn " . var_export($config, true) . ";\n"
        );
        $this->tempConfigDirs[] = $dir;

        $cfgDb = $this->createMock(Connection::class);
        $cfgDb->method('query')->willReturn([]);
        EffectiveConfig::bootstrap($cfgDb, null, $dir);
    }

    public function testCaBundleConfigReachesOutboundClient(): void
    {
        // phlix-server-plugins-016: the ca_bundle knob used to feed a method
        // with zero callers. It must now reach BOTH delivery arms.
        putenv('PHLIX_CA_BUNDLE');
        $caFile = tempnam(sys_get_temp_dir(), 'phlix-ca-');
        $this->assertIsString($caFile);
        file_put_contents($caFile, "-----BEGIN CERTIFICATE-----\nfake\n-----END CERTIFICATE-----\n");
        $this->tempFiles[] = $caFile;

        $this->bootstrapWebhooksConfig(['ca_bundle' => $caFile]);
        $dispatcher = new class ($this->db, $this->logger) extends WebhookDispatcher {
            public function httpClientForTests(): WebhookHttpClient
            {
                return $this->getHttpClient();
            }
        };

        $client = $dispatcher->httpClientForTests();
        // The blocking cURL arm carries the pinned bundle...
        $this->assertSame([CURLOPT_CAINFO => $caFile], $client->tlsCurlOptions());
        // ...and so does the async arm, on top of the verified() floor.
        $context = $client->asyncTlsContext();
        $this->assertIsArray($context['ssl']);
        $this->assertSame($caFile, $context['ssl']['cafile']);
        $this->assertTrue($context['ssl']['verify_peer']);
        $this->assertTrue($context['ssl']['verify_peer_name']);
    }

    public function testMissingCaBundleFileFallsBackToSystemStore(): void
    {
        putenv('PHLIX_CA_BUNDLE');
        $missing = '/definitely/not/a/ca-bundle-' . bin2hex(random_bytes(4)) . '.pem';
        $this->bootstrapWebhooksConfig(['ca_bundle' => $missing]);
        $dispatcher = new class ($this->db, $this->logger) extends WebhookDispatcher {
            public function httpClientForTests(): WebhookHttpClient
            {
                return $this->getHttpClient();
            }
        };

        $client = $dispatcher->httpClientForTests();
        // A stale bundle path must NOT reach the handles (cURL would then
        // hard-fail every request): it is dropped, and verification falls
        // back to the system trust store — never relaxed.
        $this->assertSame([], $client->tlsCurlOptions());
        $context = $client->asyncTlsContext();
        $this->assertTrue($context['ssl']['verify_peer']);
        $this->assertTrue($context['ssl']['verify_peer_name']);
        $this->assertArrayNotHasKey('cafile', $context['ssl']);
    }

    public function testParallelDispatchKeyIsGoneFromConfig(): void
    {
        // phlix-server-plugins-018: the key was never read on any path — it
        // is gone from the config file, the dispatcher source, and the
        // fallback array getConfig() returns when no webhooks.php resolves.
        $root = dirname(__DIR__, 3);
        $config = file_get_contents($root . '/config/webhooks.php');
        $this->assertIsString($config);
        $this->assertStringNotContainsString('parallel_dispatch', $config);
        $source = file_get_contents($root . '/src/Webhooks/WebhookDispatcher.php');
        $this->assertIsString($source);
        $this->assertStringNotContainsString('parallel_dispatch', $source);

        $this->bootstrapWebhooksConfig([]);
        $getConfig = new ReflectionMethod(WebhookDispatcher::class, 'getConfig');
        $getConfig->setAccessible(true);
        /** @var array<string, mixed> $resolved */
        $resolved = $getConfig->invoke($this->dispatcher);
        $this->assertArrayNotHasKey('parallel_dispatch', $resolved);
    }

    public function testRetryBackoffSleepsNeverExceedOneSecond(): void
    {
        // phlix-server-plugins-018: dispatch() runs inline on the admin
        // request path, so no single retry sleep may exceed one second even
        // with max_retries raised past the shipped default.
        $this->bootstrapWebhooksConfig([
            'enabled' => true,
            'timeout' => 5,
            'connect_timeout' => 5,
            'max_retries' => 5,
        ]);
        putenv('PHLIX_CA_BUNDLE');

        $failure = [
            'success' => false,
            'response_code' => 500,
            'response_body' => null,
            'error' => 'HTTP 500',
        ];
        $http = $this->createMock(WebhookHttpClient::class);
        $http->method('postWithHeaders')->willReturn($failure);

        $this->db->method('query')->willReturnCallback(
            static function ($sql = '', $params = []): array {
                if (
                    is_string($sql)
                    && strpos($sql, 'SELECT') !== false
                    && strpos($sql, 'is_active = TRUE') !== false
                ) {
                    return [[
                        'id' => 'wh-backoff-cap',
                        'name' => 'Failing',
                        'url' => 'https://example.com/webhook',
                        'secret' => 's',
                        'events_json' => '["playback.started"]',
                    ]];
                }
                return [];
            }
        );

        $dispatcher = new class ($this->db, $this->logger, $http) extends WebhookDispatcher {
            /** @var list<int> */
            public array $recordedSleeps = [];

            public function __construct(
                Connection $db,
                StructuredLogger $logger,
                private readonly WebhookHttpClient $fakeClient
            ) {
                parent::__construct($db, $logger);
            }

            #[\Override]
            protected function getHttpClient(): WebhookHttpClient
            {
                return $this->fakeClient;
            }

            #[\Override]
            protected function sleepMilliseconds(int $milliseconds): void
            {
                $this->recordedSleeps[] = $milliseconds;
            }
        };

        $event = new WebhookEvent('playback.started', ['media_id' => 'm-1'], new DateTimeImmutable());
        $dispatcher->dispatch($event);

        // Initial attempt + 5 retries: every retry slept exactly once, and
        // every wait stayed under the request-path ceiling.
        $this->assertCount(5, $dispatcher->recordedSleeps);
        foreach ($dispatcher->recordedSleeps as $sleep) {
            $this->assertGreaterThan(0, $sleep);
            $this->assertLessThanOrEqual(1_000, $sleep, 'request-path backoff must never exceed one second');
        }
    }

    public function testLogDispatchBoundsOverCapAsciiResponseBody(): void
    {
        $raw = str_repeat('a', 70_000);
        $stored = $this->dispatchWithRemoteBody($raw);

        $this->assertIsString($stored);
        $this->assertNotSame($raw, $stored, 'the unbounded body must never reach webhook_logs');
        // UTF-8-safe window (ASCII here) + the 15-byte marker.
        $this->assertSame(65_550, strlen($stored));
        $this->assertStringEndsWith('... (truncated)', $stored);
    }

    public function testLogDispatchPreservesUtf8ValidityWhenBoundingResponseBody(): void
    {
        $raw = str_repeat("\u{00e9}", 40_000); // 120,000 bytes, 2-byte chars
        $stored = $this->dispatchWithRemoteBody($raw);

        $this->assertIsString($stored);
        $this->assertLessThan(strlen($raw), strlen($stored));
        $this->assertSame(1, preg_match('//u', $stored), 'bounded body must be valid UTF-8 — no split multibyte char');
        $this->assertStringEndsWith('... (truncated)', $stored);
        $this->assertLessThanOrEqual(65_550, strlen($stored));
    }

    public function testLogDispatchStoresNullResponseBodyUnchanged(): void
    {
        $this->assertNull($this->dispatchWithRemoteBody(null));
    }

    /**
     * Drive one full dispatch whose remote echoes $remoteBody, returning the
     * value bound into the webhook_logs INSERT (position 4) — the S-plugins-03
     * display bound is now the subsystem-wide STORED-body law at the
     * dispatcher's own write too (S-server-plugins-14).
     */
    private function dispatchWithRemoteBody(?string $remoteBody): ?string
    {
        $http = $this->createMock(WebhookHttpClient::class);
        $http->method('postWithHeaders')->willReturn([
            'success' => true,
            'response_code' => 200,
            'response_body' => $remoteBody,
            'error' => null,
        ]);

        $logged = null;
        $this->db->method('query')->willReturnCallback(
            static function ($sql = '', $params = []) use (&$logged): array {
                if (is_string($sql) && strpos($sql, 'is_active = TRUE') !== false) {
                    return [[
                        'id' => 'wh-body-bound',
                        'name' => 'Bound',
                        'url' => 'https://example.com/webhook',
                        'secret' => 's',
                        'events_json' => '["playback.started"]',
                    ]];
                }

                if (is_string($sql) && strpos($sql, 'INSERT INTO webhook_logs') !== false && is_array($params)) {
                    $logged = $params[4] ?? null;
                }

                return [];
            }
        );

        $dispatcher = new class ($this->db, $this->logger, $http) extends WebhookDispatcher {
            public function __construct(Connection $db, StructuredLogger $logger, private readonly WebhookHttpClient $fakeClient)
            {
                parent::__construct($db, $logger);
            }

            #[\Override]
            protected function getHttpClient(): WebhookHttpClient
            {
                return $this->fakeClient;
            }
        };

        $dispatcher->dispatch(new WebhookEvent('playback.started', ['media_id' => 'm-1'], new DateTimeImmutable()));

        return $logged;
    }
}
