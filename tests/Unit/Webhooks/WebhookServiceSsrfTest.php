<?php

/**
 * Phlix media server test: Webhooks.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Webhooks;

use InvalidArgumentException;
use Phlix\Common\Net\SsrfGuard;
use Phlix\Webhooks\WebhookDeliveryRecord;
use Phlix\Webhooks\WebhookHttpClient;
use Phlix\Webhooks\WebhookService;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Workerman\Worker;
use Workerman\MySQL\Connection;

/**
 * SRV-M20 (review server__secaudit): the unsigned subscription subsystem
 * ({@see WebhookService}) must carry the same SSRF law its signed sibling
 * {@see WebhookDispatcher} already enforces — at write time INSIDE the
 * service (not controller-only), and at dispatch time against the STORED
 * row, so a delivery mutated after creation cannot reach link-local,
 * loopback, or private targets.
 *
 * Denied legs use IPv4 literals (169.254.169.254 / 127.0.0.1): SsrfGuard
 * resolves literals without DNS, keeping these tests network-free. The
 * allowed leg uses the public literal 93.184.216.34 for the same reason.
 */
class WebhookServiceSsrfTest extends TestCase
{
    /** @var array<int, Worker> */
    private array $savedWorkers = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->savedWorkers = Worker::getAllWorkers();
        // handleFailedDelivery schedules one-shot retry timers; Timer::add()
        // requires a registered Worker (same bare-Worker idiom as
        // WebhookServiceTest).
        if (!Worker::getAllWorkers()) {
            new Worker();
        }
    }

    #[\Override]
    protected function tearDown(): void
    {
        SsrfGuard::reset();
        $workers = new \ReflectionProperty(Worker::class, 'workers');
        $workers->setValue(null, $this->savedWorkers);
        parent::tearDown();
    }

    // ─── write-time leg (service-layer law) ───────────────────────────────────

    public function testCreateSubscriptionRefusesLinkLocalMetadataUrlBeforeAnyInsert(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->never())->method('query');
        $httpClient = $this->createMock(WebhookHttpClient::class);
        $service = new WebhookService($db, $httpClient);

        try {
            $service->createSubscription('http://169.254.169.254/latest/meta-data/', ['user.login']);
            $this->fail('createSubscription accepted a link-local metadata URL');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('169.254.169.254', $e->getMessage());
        }
    }

    public function testCreateSubscriptionRefusesLoopbackUrlBeforeAnyInsert(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->never())->method('query');
        $service = new WebhookService($db, $this->createMock(WebhookHttpClient::class));

        $this->expectException(InvalidArgumentException::class);
        $service->createSubscription('http://127.0.0.1:8097/admin/oops', ['user.login']);
    }

    public function testCreateSubscriptionStillAcceptsAPublicUrl(): void
    {
        /** @var array<int, array{0: string, 1: array<mixed>}> $inserts */
        $inserts = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')
            ->willReturnCallback(function (string $sql, array $bind = []) use (&$inserts) {
                $inserts[] = [$sql, $bind];
                return [];
            });
        $db->method('lastInsertId')->willReturn(7);

        $service = new WebhookService($db, $this->createMock(WebhookHttpClient::class));

        $this->assertSame(7, $service->createSubscription('http://93.184.216.34/hook', ['user.login']));
        $this->assertCount(1, $inserts);
        $this->assertStringContainsString('INSERT INTO webhook_subscriptions', $inserts[0][0]);
    }

    // ─── dispatch-time leg (stored-row re-validation) ─────────────────────────

    public function testProcessDeliveryRefusesARowMutatedToTheMetadataIpWithoutPosting(): void
    {
        $url = 'http://169.254.169.254/latest/meta-data/';
        $updated = $this->runProcessDeliveryWithStoredUrl($url);

        $this->assertNotNull($updated, 'the refused delivery must still be recorded as failed');
        // bind order: [attempt, response_code, response_body, next_retry_at, id]
        $this->assertStringContainsString('SSRF guard blocked URL', (string) $updated[1][2]);
        // SRV-m44: the guard message quotes the full URL it examined; the
        // persisted response_body must redact that destination the way the
        // notification plugins redact their delivery-failure logs (the
        // verdict's host/IP prose is the informative part and survives).
        $this->assertStringContainsString('<destination-redacted>', (string) $updated[1][2]);
        $this->assertStringNotContainsString($url, (string) $updated[1][2]);
        $this->assertStringNotContainsString('/latest/meta-data/', (string) $updated[1][2]);
    }

    public function testProcessDeliveryRefusesARowMutatedToLoopbackWithoutPosting(): void
    {
        $url = 'http://127.0.0.1/internal';
        $updated = $this->runProcessDeliveryWithStoredUrl($url);

        $this->assertNotNull($updated);
        $this->assertStringContainsString('SSRF guard blocked URL', (string) $updated[1][2]);
        $this->assertStringContainsString('<destination-redacted>', (string) $updated[1][2]);
        $this->assertStringNotContainsString($url, (string) $updated[1][2]);
    }

    public function testTheRetryLegReRefusesAPoisonedStoredRow(): void
    {
        // S-server-plugins-10 (-042): the dedicated retryDelivery() re-SELECT
        // path is gone — retries now re-enter processDelivery() with the
        // hydrated record, which re-runs the SAME moment-of-use SSRF law on
        // every attempt (SRV-M20). An attempt-2 poisoned row must refuse
        // exactly like attempt 1: redact, record, never POST.
        $updated = $this->runProcessDeliveryWithStoredUrl(
            'http://169.254.169.254/latest/meta-data/',
            attempt: 2,
        );

        $this->assertNotNull($updated, 'the refused retry must still be recorded');
        $this->assertStringContainsString('SSRF guard blocked URL', (string) $updated[1][2]);
        // SRV-m44: the retry arm re-runs the same refusal, so its persisted
        // response_body carries the same destination redaction.
        $this->assertStringContainsString('<destination-redacted>', (string) $updated[1][2]);
        $this->assertStringNotContainsString(
            'http://169.254.169.254/latest/meta-data/',
            (string) $updated[1][2],
        );
    }

    public function testProcessDeliveryPostsWhenTheStoredUrlIsPublic(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')
            ->willReturnCallback(function (string $sql, array $bind = []): mixed {
                if (str_contains($sql, "SET status = 'processing'")) {
                    return 1; // win the claim (-008): the POST leg may proceed
                }
                if (str_contains($sql, 'FROM webhook_subscriptions')) {
                    return [['secret' => 'ssrf-test-secret']]; // V2 leg needs a secret (135)
                }
                return [];
            });

        $httpClient = $this->createMock(WebhookHttpClient::class);
        $httpClient->expects($this->once())
            ->method('postWithHeaders')
            ->with('http://93.184.216.34/hook', $this->anything(), $this->anything())
            ->willReturn(['success' => true, 'response_code' => 200, 'response_body' => 'ok']);

        $service = new WebhookService($db, $httpClient);
        $process = new ReflectionMethod(WebhookService::class, 'processDelivery');
        $this->assertTrue($process->invoke($service, 1, 'user.login', [], $this->deliveryRecord('http://93.184.216.34/hook')));
    }

    // ─── helpers ──────────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function deliveryRow(string $url, int $attempt = 1): array
    {
        return [
            'id' => 42,
            'event_id' => 1,
            'webhook_url' => $url,
            'attempt' => $attempt,
            'status' => WebhookDeliveryRecord::STATUS_PENDING,
            'response_code' => null,
            'response_body' => null,
            'next_retry_at' => null,
            'created_at' => '2026-11-04 00:00:00',
            'delivered_at' => null,
        ];
    }

    /**
     * Run processDelivery against a stored row carrying $url and return the
     * bound parameters of the handleFailedDelivery UPDATE (response_body at
     * index 2), or null when no such UPDATE was issued.
     *
     * S-server-plugins-10: the leg now flows through the atomic claim
     * (finding -008) — the callback WINs it (rowCount 1) so the delivery
     * proceeds to the moment-of-use SSRF re-validation; the claim UPDATE
     * itself is not a delivery record and stays out of $writes. Pre-(-042)
     * this path re-SELECTed the row by id; the record is now hydrated from
     * the caller's row and passed in directly.
     *
     * @return array{0: string, 1: array<mixed>}|null
     */
    private function runProcessDeliveryWithStoredUrl(string $url, int $attempt = 1): ?array
    {
        /** @var array<int, array{0: string, 1: array<mixed>}> $writes */
        $writes = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')
            ->willReturnCallback(function (string $sql, mixed $bind = null) use (&$writes): mixed {
                if (str_contains($sql, "SET status = 'processing'")) {
                    return 1; // win the claim: this executor owns the row
                }
                $writes[] = [$sql, $bind];
                return [];
            });

        $httpClient = $this->createMock(WebhookHttpClient::class);
        $httpClient->expects($this->never())->method('post');
        $httpClient->expects($this->never())->method('postWithHeaders');

        $service = new WebhookService($db, $httpClient);
        $process = new ReflectionMethod(WebhookService::class, 'processDelivery');
        $process->invoke($service, 1, 'user.login', [], $this->deliveryRecord($url, $attempt));

        return $this->findDeliveryUpdate($writes);
    }

    private function deliveryRecord(string $url, int $attempt = 1): WebhookDeliveryRecord
    {
        return WebhookDeliveryRecord::fromRow($this->deliveryRow($url, $attempt));
    }

    /**
     * @param array<int, array{0: string, 1: array<mixed>}> $writes
     * @return array{0: string, 1: array<mixed>}|null
     */
    private function findDeliveryUpdate(array $writes): ?array
    {
        foreach ($writes as $write) {
            if (str_starts_with($write[0], 'UPDATE webhook_deliveries')) {
                return $write;
            }
        }
        return null;
    }
}
