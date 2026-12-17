<?php

/**
 * Phlix media server test: Webhooks.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Webhooks;

use DateTimeImmutable;
use InvalidArgumentException;
use Phlix\Tests\Support\AssertionEscape\AssertedContract;
use PHPUnit\Framework\TestCase;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Common\Net\SsrfGuard;
use Phlix\Tests\Support\Coroutine\RunsInCoroutine;
use Phlix\Tests\Support\Coroutine\WithWorkerEventLoop;
use Phlix\Webhooks\WebhookDeliveryRecord;
use Phlix\Webhooks\WebhookEvent;
use Phlix\Webhooks\WebhookHttpClient;
use Phlix\Webhooks\WebhookService;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Workerman\Http\Client as HttpClientTransport;
use Workerman\MySQL\Connection;
use Workerman\Psr7\Response;
use Workerman\Timer;
use Workerman\Worker;

/**
 * Unit tests for WebhookService's delivery law (S-server-plugins-10).
 *
 * The SV-4.4/S-F10 retry-scheduling trio at the bottom keeps its original
 * teeth (one-shot timers, single-source jitter, max-attempt cap); the legs
 * added by this step pin the durability contract from findings
 * phlix-server-plugins-007/008/032/042:
 *
 *  - emit pays ONE multi-VALUES INSERT and ZERO re-SELECTs;
 *  - delivery POSTs only behind the atomic claim (exactly one executor wins);
 *  - the sweeper SELECT sees NULL-`next_retry_at` crash-orphan rows, expired
 *    'processing' leases, and externally-reset failed rows;
 *  - a throwing dependency inside a timer callback is CONTAINED (logged,
 *    never escapes to the event loop);
 *  - deleteSubscription returns write truth, not theater.
 *
 * And the legs added by S-server-plugins-16 (finding phlix-server-plugins-019)
 * pin the delivery-seat law: emit persists without touching the HTTP client or
 * arming timers, and the transport fork is exercised from the executor seats —
 * async arm inside a coroutine, blocking arm on the main-stack tick.
 */
class WebhookServiceTest extends TestCase
{
    use RunsInCoroutine;
    use WithWorkerEventLoop;

    /** @var array<int, Worker> */
    private array $savedWorkers = [];

    /** @var array<int, int> Timer ids armed during the current test */
    private array $armedTimers = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        // S266: snapshot the process-global Worker registry BEFORE registering
        // our bare worker, so tearDown hands it back untouched. A leaked Worker
        // is what made Workerman\Timer::add() order-dependent for the six
        // LiveTv/Relay cases across the estate (±6 skips between seeds).
        $this->savedWorkers = Worker::getAllWorkers();
        $this->armedTimers = [];

        // Workerman\Timer::add() throws unless at least one Worker exists in
        // the process (same bare-Worker idiom as StreamSessionServiceTest,
        // covering the SV-0.5 one-shot heartbeat timer).
        if (!Worker::getAllWorkers()) {
            new Worker();
        }
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->armedTimers as $timerId) {
            Timer::del($timerId);
        }
        SsrfGuard::reset();

        $workers = new ReflectionProperty(Worker::class, 'workers');
        $workers->setValue(null, $this->savedWorkers);
        parent::tearDown();
    }

    private function delivery(int $attempt, int $id = 42): WebhookDeliveryRecord
    {
        return new WebhookDeliveryRecord(
            id: $id,
            eventId: 1,
            webhookUrl: 'https://example.com/webhook',
            attempt: $attempt,
            status: WebhookDeliveryRecord::STATUS_PENDING,
            responseCode: 500,
            responseBody: null,
            nextRetryAt: null,
            createdAt: new DateTimeImmutable(),
            deliveredAt: null,
        );
    }

    /**
     * @param array<string, mixed> $httpResponse
     */
    private function invokeHandleFailedDelivery(
        WebhookService $service,
        WebhookDeliveryRecord $delivery,
        array $httpResponse,
    ): void {
        $method = new ReflectionMethod(WebhookService::class, 'handleFailedDelivery');
        $method->invoke($service, $delivery, $httpResponse, 1, 'playback.started', []);
    }

    private function invokeClaim(WebhookService $service, int $deliveryId): bool
    {
        $method = new ReflectionMethod(WebhookService::class, 'claimDelivery');
        return $method->invoke($service, $deliveryId);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function invokeProcessDelivery(
        WebhookService $service,
        int $eventId,
        string $eventType,
        array $payload,
        WebhookDeliveryRecord $delivery,
    ): bool {
        $method = new ReflectionMethod(WebhookService::class, 'processDelivery');
        return $method->invoke($service, $eventId, $eventType, $payload, $delivery);
    }

    /**
     * Reads Workerman\Timer's own internal counter — used to identify which
     * timer id a call under test just registered (the id is not otherwise
     * exposed by WebhookService's fire-and-forget scheduling).
     */
    private function currentTimerId(): int
    {
        $prop = new ReflectionProperty(Timer::class, 'timerId');
        /** @var int $value */
        $value = $prop->getValue();
        return $value;
    }

    /**
     * Reads the `persistent` flag Workerman actually stored for a given timer
     * id — this is what genuinely proves a call sequence used the one-shot
     * (`persistent = false`) form of Timer::add(), independent of source-level
     * inspection. Returns null if the timer id can't be found (e.g. it was a
     * pcntl-fallback slot from an unrelated already-fired/removed timer).
     */
    private function persistentFlagFor(int $timerId): ?bool
    {
        $tasksProp = new ReflectionProperty(Timer::class, 'tasks');
        /** @var array<int, array<int, array{0: callable, 1: array<mixed>, 2: bool, 3: float}>> $tasks */
        $tasks = $tasksProp->getValue();

        foreach ($tasks as $taskGroup) {
            if (array_key_exists($timerId, $taskGroup)) {
                return $taskGroup[$timerId][2];
            }
        }

        return null;
    }

    /**
     * Reads the interval (4th tuple element, index [3]) Workerman actually
     * registered a given timer id with — i.e. the concrete delay
     * {@see Timer::add()} was invoked with. This is what lets a test compare
     * the SCHEDULED retry delay against the persisted `next_retry_at`, proving
     * both were derived from the ONE computed `$delaySeconds` (SV-4.4's
     * single-source-of-truth guarantee) rather than two independent jitter
     * draws. Returns null if the timer id isn't in Workerman's task table.
     */
    private function scheduledIntervalFor(int $timerId): ?float
    {
        $tasksProp = new ReflectionProperty(Timer::class, 'tasks');
        /** @var array<int, array<int, array{0: callable, 1: array<mixed>, 2: bool, 3: float}>> $tasks */
        $tasks = $tasksProp->getValue();

        foreach ($tasks as $taskGroup) {
            if (array_key_exists($timerId, $taskGroup)) {
                return (float) $taskGroup[$timerId][3];
            }
        }

        return null;
    }

    /**
     * Reads the callback Workerman stored for a timer id (tuple slot [0]).
     */
    private function timerCallbackFor(int $timerId): ?callable
    {
        $tasksProp = new ReflectionProperty(Timer::class, 'tasks');
        /** @var array<int, array<int, array{0: callable, 1: array<mixed>, 2: bool, 3: float}>> $tasks */
        $tasks = $tasksProp->getValue();

        foreach ($tasks as $taskGroup) {
            if (array_key_exists($timerId, $taskGroup)) {
                return $taskGroup[$timerId][0];
            }
        }

        return null;
    }

    /**
     * A Connection mock that records every (sql, params) pair and answers
     * SELECTs containing $selectRows needles with rows, writes with
     * $writeResult. Params arrive `mixed` because some service calls pass no
     * bind list at all (Workerman's own signature defaults it to null) — the
     * recorder normalizes to a list.
     *
     * @param array<string, list<array<string, mixed>>> $selectRows
     * @param list<array{sql: string, params: list<mixed>}> $seen
     */
    private function recordingConnection(array &$seen, array $selectRows = [], mixed $writeResult = []): Connection
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, mixed $params = null) use (&$seen, $selectRows, $writeResult): mixed {
                $seen[] = ['sql' => $sql, 'params' => is_array($params) ? $params : []];
                foreach ($selectRows as $needle => $rows) {
                    if (str_contains($sql, (string) $needle)) {
                        return $rows;
                    }
                }
                return $writeResult;
            }
        );
        $db->method('lastInsertId')->willReturn('10');

        return $db;
    }

    // ─── -042: batched emit, zero re-SELECTs ─────────────────────────────────

    public function testEmitWritesOneBatchedDeliveryInsertAndZeroDeliveryReselects(): void
    {
        $subscriptionRows = [
            ['id' => 1, 'url' => 'http://93.184.216.34/a', 'events' => '["playback.started"]',
             'is_active' => true, 'created_at' => '2026-11-04 00:00:00',
             'updated_at' => '2026-11-04 00:00:00'],
            ['id' => 2, 'url' => 'http://93.184.216.34/b', 'events' => '["playback.started"]',
             'is_active' => true, 'created_at' => '2026-11-04 00:00:00',
             'updated_at' => '2026-11-04 00:00:00'],
            ['id' => 3, 'url' => 'http://93.184.216.34/c', 'events' => '["playback.started"]',
             'is_active' => true, 'created_at' => '2026-11-04 00:00:00',
             'updated_at' => '2026-11-04 00:00:00'],
        ];
        /** @var list<array{sql: string, params: list<mixed>}> $seen */
        $seen = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, mixed $params = null) use (&$seen, $subscriptionRows): mixed {
                $seen[] = ['sql' => $sql, 'params' => is_array($params) ? $params : []];
                if (str_contains($sql, 'FROM webhook_subscriptions')) {
                    return $subscriptionRows;
                }
                return [];
            }
        );
        $db->method('lastInsertId')->willReturn('10');

        $service = new WebhookService($db, $this->createMock(WebhookHttpClient::class));

        $before = $this->currentTimerId();
        $service->emit('playback.started', ['media' => 'm-1']);

        $inserts = array_values(array_filter(
            $seen,
            static fn (array $q): bool => str_starts_with($q['sql'], 'INSERT'),
        ));
        // Exactly two INSERTs for three subscriptions: the event row plus ONE
        // multi-VALUES delivery row-set. (Pre-fix: 1 + N singles.)
        $this->assertCount(2, $inserts, 'emit must pay one event INSERT and one BATCHED delivery INSERT');
        $this->assertStringContainsString('INSERT INTO webhook_events', $inserts[0]['sql']);
        $this->assertStringContainsString('INSERT INTO webhook_deliveries', $inserts[1]['sql']);
        $this->assertSame(
            3,
            substr_count($inserts[1]['sql'], '(?, ?, 1,'),
            'the delivery INSERT must carry one value group per subscription',
        );
        // next_retry_at deliberately unlisted: migration 133 defaults it
        // CURRENT_TIMESTAMP(6) so every row is due-at-birth.
        $this->assertStringNotContainsString('next_retry_at', $inserts[1]['sql']);
        $this->assertSame(
            [10, 'http://93.184.216.34/a', 10, 'http://93.184.216.34/b', 10, 'http://93.184.216.34/c'],
            $inserts[1]['params'],
        );

        $deliverySelects = array_values(array_filter(
            $seen,
            static fn (array $q): bool => str_starts_with($q['sql'], 'SELECT')
                && str_contains($q['sql'], 'FROM webhook_deliveries'),
        ));
        $this->assertCount(0, $deliverySelects, 'the emit hot path must never re-SELECT a delivery row (finding -042)');

        // S-server-plugins-16 (finding -019) rotated this leg: emit used to
        // arm one zero-delay one-shot per delivery, and the callback's POST
        // ran on the SERVING worker's next tick. Emit is persistence-only
        // now — the zero-timer delta IS the cure's load-bearing assertion.
        $this->assertSame(
            $before,
            $this->currentTimerId(),
            'emit must arm ZERO delivery timers; the drain seat executes (finding -019)',
        );
    }

    // ─── -008: the atomic claim gate ─────────────────────────────────────────

    public function testClaimSqlIsTheWholeDueNessGateInOneStatement(): void
    {
        $seen = [];
        $db = $this->recordingConnection($seen, [], 1);
        $service = new WebhookService($db, $this->createMock(WebhookHttpClient::class));

        $this->assertTrue($this->invokeClaim($service, 42));
        $this->assertCount(1, $seen);
        $sql = $seen[0]['sql'];
        $this->assertStringContainsString("SET status = 'processing'", $sql);
        $this->assertStringContainsString('next_retry_at IS NULL', $sql);
        $this->assertStringContainsString('attempt <= ?', $sql);
        $this->assertStringContainsString("status = 'failed' AND attempt < ?", $sql);
        $this->assertSame([120, 42, 3, 3], $seen[0]['params']);
    }

    public function testTwoExecutorsRaceTheClaimAndExactlyOneDelivers(): void
    {
        $claimed = false;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, mixed $params = null) use (&$claimed): mixed {
                if (str_contains($sql, "SET status = 'processing'")) {
                    if ($claimed) {
                        return 0; // second claimer: the row is already owned
                    }
                    $claimed = true;
                    return 1;
                }
                if (str_contains($sql, 'FROM webhook_subscriptions')) {
                    return [['secret' => 'race-test-secret']]; // S-server-plugins-15 V2 leg
                }
                return [];
            }
        );

        $httpClient = $this->createMock(WebhookHttpClient::class);
        $httpClient->expects($this->once())
            ->method('postWithHeaders')
            ->willReturn(['success' => true, 'response_code' => 200, 'response_body' => 'ok']);

        $service = new WebhookService($db, $httpClient);
        $delivery = $this->delivery(attempt: 1);

        $this->assertTrue($this->invokeProcessDelivery($service, 1, 'playback.started', [], $delivery));
        $this->assertFalse(
            $this->invokeProcessDelivery($service, 1, 'playback.started', [], $delivery),
            'losing the claim must be a silent stand-down, never a second POST',
        );
    }

    public function testLosingTheClaimPostsNothingAndWritesNothingElse(): void
    {
        // Mutation guard for the claim condition itself: with the claim UPDATE
        // answering rowCount 0 (the value a stripped WHERE would still return
        // when no row matched), the delivery leg must never run. Reverting
        // processDelivery to a lock-free read-check-act makes this RED: the
        // POST expectation below gets two calls and the params list gains
        // mark/handle writes.
        $seen = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, mixed $params = null) use (&$seen): mixed {
                $seen[] = ['sql' => $sql, 'params' => $params];
                return 0;
            }
        );
        $httpClient = $this->createMock(WebhookHttpClient::class);
        $httpClient->expects($this->never())->method('post');
        $httpClient->expects($this->never())->method('postWithHeaders');

        $service = new WebhookService($db, $httpClient);
        $this->assertFalse(
            $this->invokeProcessDelivery($service, 1, 'playback.started', [], $this->delivery(attempt: 1)),
        );
        $this->assertCount(1, $seen, 'only the claim UPDATE may run when the claim is lost');
    }

    // ─── -020: timer-callback containment (arm rotated by S-server-plugins-16) ─

    /**
     * Post-cure, {@see WebhookService::emit()} arms nothing, so this law is
     * pinned on the service's only remaining in-process arm: the retry
     * one-shot scheduled by handleFailedDelivery(). Its callback runs the
     * very same processDelivery body inside failSafe(), so the containment
     * guarantee is unchanged — only the seat that arms it is.
     */
    #[AssertedContract(count: 5)]
    public function testThrowingDependencyInsideATimerCallbackIsContainedAndLogged(): void
    {
        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects($this->atLeastOnce())->method('error');

        $claimGate = new class {
            public bool $nowThrows = false;
        };
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, mixed $params = null) use ($claimGate): mixed {
                if (str_contains($sql, "SET status = 'processing'")) {
                    if ($claimGate->nowThrows) {
                        // The first statement inside the armed callback.
                        throw new RuntimeException('database exploded mid-tick');
                    }
                    return 1;
                }
                return [];
            }
        );

        $service = new WebhookService($db, $this->createMock(WebhookHttpClient::class), $logger);

        $before = $this->currentTimerId();
        $this->invokeHandleFailedDelivery($service, $this->delivery(attempt: 1, id: 42), [
            'response_code' => 500, 'response_body' => null, 'error' => 'HTTP 500',
        ]);
        $timerId = $this->currentTimerId();
        $this->armedTimers[] = $timerId;
        $this->assertSame($before + 1, $timerId, 'a retryable failure arms exactly one one-shot');

        $claimGate->nowThrows = true;
        $callback = $this->timerCallbackFor($timerId);
        $this->assertNotNull($callback);

        // The Workerman event loop would die on an escaped throw; failSafe()
        // must convert the very same failure into a logged, swallowed event.
        // Reaching the next line at all IS the assertion (an escaping
        // RuntimeException would fail the test), and the $logger expectation
        // above proves the failure was REPORTED, not merely silenced.
        //
        // PHPUnit 12 captures php://stderr writes as test output, so the raw
        // error_log() belt beside the logger call (invisible under the 10.5
        // runner) would taint this test. Redirect error_log() to a scratch
        // sink for the tick and assert the belt line lands there: both
        // containment belts are now observable, neither is silenced.
        $rawSink = tempnam(sys_get_temp_dir(), 'phlix-webhook-errlog-');
        $previousErrorLog = ini_get('error_log');
        ini_set('error_log', $rawSink);

        try {
            $callback();
        } finally {
            ini_set('error_log', $previousErrorLog);
        }

        $rawBelt = (string) file_get_contents($rawSink);
        unlink($rawSink);
        $this->assertStringContainsString(
            'WebhookService: contained timer failure in retry delivery 42: database exploded mid-tick',
            $rawBelt,
            'the raw error_log belt must fire beside the structured-logger call',
        );
        // The timer entry still holds its callable after the contained throw —
        // the worker did not die and Workerman's bookkeeping is intact.
        $this->assertSame($callback, $this->timerCallbackFor($timerId));
    }

    // ─── -032: truthful delete ───────────────────────────────────────────────

    public function testDeleteSubscriptionReturnsWriteTruth(): void
    {
        $rowsDeleted = 1;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, mixed $params = null) use (&$rowsDeleted): mixed {
                $this->assertStringStartsWith('DELETE FROM webhook_subscriptions', $sql);
                return $rowsDeleted--;
            }
        );
        $service = new WebhookService($db, $this->createMock(WebhookHttpClient::class));

        $this->assertTrue($service->deleteSubscription(7), 'an affected row must report true');
        $this->assertFalse($service->deleteSubscription(7), 'a miss-id delete must report false (finding -032)');
    }

    // ─── -007: recovery-visibility of stuck rows ─────────────────────────────

    public function testPendingRetryListingSeesNullNextRetryAtRows(): void
    {
        $seen = [];
        $db = $this->recordingConnection($seen, ['FROM webhook_deliveries' => []]);
        $service = new WebhookService($db, $this->createMock(WebhookHttpClient::class));

        $service->getPendingRetries();

        $this->assertCount(1, $seen);
        $sql = $seen[0]['sql'];
        // The pre-fix listing required next_retry_at NOT NULL — exactly the
        // crash-before-first-tick rows the finding calls invisible.
        $this->assertStringContainsString('(next_retry_at IS NULL OR next_retry_at <= NOW(6))', $sql);
        $this->assertStringNotContainsString('next_retry_at IS NOT NULL', $sql);
        $this->assertStringContainsString("status IN ('pending', 'failed')", $sql);
    }

    public function testSweeperSelectCoversNullDueProcessingLeaseAndResetFailedArms(): void
    {
        $seen = [];
        $db = $this->recordingConnection($seen, ['FROM webhook_deliveries d' => []]);
        $service = new WebhookService($db, $this->createMock(WebhookHttpClient::class));

        $this->assertSame(0, $service->sweepDueDeliveries());

        $this->assertCount(1, $seen);
        $sql = $seen[0]['sql'];
        $this->assertStringContainsString(
            'INNER JOIN webhook_events',
            $sql,
            'the envelope must ride the same query — no per-row event re-read',
        );
        $this->assertStringContainsString('d.next_retry_at IS NULL', $sql, 'crash-before-first-tick rows must be due');
        $this->assertStringContainsString("'processing'", $sql, 'expired-lease rows must be reclaimable');
        $this->assertStringContainsString(
            "'failed' AND d.attempt < ?",
            $sql,
            'externally-reset failed rows must be recoverable',
        );
        $this->assertStringContainsString('LIMIT ?', $sql);
        $this->assertSame([3, 3, 50], $seen[0]['params']);
    }

    public function testSweepRehydratesCrashOrphanRowAndDeliversItOnce(): void
    {
        $row = [
            'id' => 42,
            'event_id' => 1,
            'webhook_url' => 'http://93.184.216.34/a',
            'attempt' => 1,
            'status' => 'pending',
            'response_code' => null,
            'response_body' => null,
            'next_retry_at' => null, // the crash-before-first-tick shape
            'created_at' => '2026-11-04 00:00:00',
            'delivered_at' => null,
            'sweep_event_type' => 'playback.started',
            'sweep_event_payload' => '{"media":"m-1"}',
            'secret' => 'sweep-test-secret', // S-server-plugins-15: service path is V2-signed
        ];
        $seen = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, mixed $params = null) use (&$seen, $row): mixed {
                $seen[] = ['sql' => $sql, 'params' => $params];
                if (str_starts_with($sql, 'SELECT')) {
                    return [$row];
                }
                if (str_contains($sql, "SET status = 'processing'")) {
                    return 1; // the claim is won
                }
                return [];
            }
        );

        $httpClient = $this->createMock(WebhookHttpClient::class);
        $httpClient->expects($this->once())
            ->method('postWithHeaders')
            ->with(
                'http://93.184.216.34/a',
                $this->callback(static fn (array $headers): bool => $headers['X-Phlix-Event'] === 'playback.started'
                    && $headers['X-Phlix-Delivery'] === '42'
                    && isset($headers['X-Phlix-Signature-V2'])), // signed since 135
                $this->callback(static function (string $body): bool {
                    $envelope = json_decode($body, true);
                    return is_array($envelope)
                        && $envelope['payload'] === ['media' => 'm-1']
                        && $envelope['event_id'] === 1
                        && $envelope['delivery_id'] === 42;
                }),
            )
            ->willReturn(['success' => true, 'response_code' => 200, 'response_body' => 'ok']);

        $service = new WebhookService($db, $httpClient);

        $this->assertSame(1, $service->sweepDueDeliveries());
        $this->assertTrue(
            (bool) array_filter(
                $seen,
                static fn (array $q): bool => str_contains($q['sql'], "SET status = 'delivered'"),
            ),
            'a swept success must land the delivered write',
        );
    }

    // ─── SV-4.4 / S-F10 retry-scheduling trio (pre-existing law, re-anchored) ─

    public function testFailedDeliveryWithRetriesRemainingSchedulesAGenuineOneShotTimer(): void
    {
        $capturedParams = null;
        $capturedSql = null;

        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->callback(function (string $sql) use (&$capturedSql): bool {
                    $capturedSql = $sql;
                    return str_contains($sql, 'UPDATE webhook_deliveries');
                }),
                $this->callback(function ($params) use (&$capturedParams) {
                    $capturedParams = $params;
                    return true;
                })
            )
            ->willReturn([]);

        $httpClient = $this->createMock(WebhookHttpClient::class);
        $service = new WebhookService($db, $httpClient);

        $delivery = $this->delivery(attempt: 1);

        // Deterministic jitter so the single-source-of-truth invariant below is
        // exactly checkable: with a fixed seed the ONE jitter draw that feeds
        // both next_retry_at and the retry Timer is reproducible, and reverting
        // SV-4.4 to two INDEPENDENT draws makes them diverge by a fixed, non-zero
        // amount (with the attempt-1 rung's ±6s window this seed's first two
        // draws are -3s then -6s — a 3s divergence), flipping the
        // interval-equality assertion below RED.
        mt_srand(20260713);

        $timerIdBefore = $this->currentTimerId();

        $this->invokeHandleFailedDelivery($service, $delivery, [
            'response_code' => 500,
            'response_body' => null,
            'error' => 'HTTP 500',
        ]);

        $timerIdAfter = $this->currentTimerId();
        $this->assertSame($timerIdBefore + 1, $timerIdAfter, 'exactly one new timer must be registered');
        $this->armedTimers[] = $timerIdAfter;

        // Genuinely one-shot: Workerman's own bookkeeping (not just the source
        // code) must show `persistent === false` for the timer this call
        // registered — this is the SV-0.5-class timer-storm regression guard.
        $this->assertSame(
            false,
            $this->persistentFlagFor($timerIdAfter),
            'the retry timer must be one-shot (persistent=false), never repeating'
        );

        // Single source of truth: the persisted next_retry_at and the actual
        // scheduled retry Timer must BOTH derive from the ONE computed
        // $delaySeconds — never two independent jitter draws. Read the interval
        // Workerman actually registered the timer with (Timer::$tasks index [3])
        // and assert the delay implied by next_retry_at EQUALS it. Reverting
        // SV-4.4 so next_retry_at and the Timer each draw their own jitter makes
        // these two diverge (drift bug) — and this assertion goes RED.
        $this->assertIsArray($capturedParams);
        $this->assertStringContainsString(
            'next_retry_at = DATE_ADD(NOW(6), INTERVAL ? SECOND)',
            (string) $capturedSql,
            'S-server-plugins-25 (finding -045): the retry arm must stamp next_retry_at '
            . 'from the SAME MySQL clock that owns created_at/delivered_at on this table — '
            . 'never from a PHP-minted timestamp string',
        );
        $boundDelay = $capturedParams[3];
        $this->assertIsInt($boundDelay);

        $scheduledInterval = $this->scheduledIntervalFor($timerIdAfter);
        $this->assertNotNull(
            $scheduledInterval,
            "the retry timer's interval must be registered in Workerman's task table",
        );

        // Since S-server-plugins-25 the one-draw law is STRUCTURAL: the integer
        // bound into DATE_ADD(NOW(6), INTERVAL ? SECOND) is literally the value
        // handed to Timer::add, so the persisted timestamp and the scheduled
        // retry cannot be different draws. Reverting SV-4.4 to two independent
        // jitter draws makes the bound param and the timer interval differ —
        // and this equality goes RED (deterministically, under the fixed seed).
        $this->assertEqualsWithDelta(
            $scheduledInterval,
            (float) $boundDelay,
            0.0,
            'the interval bound into DATE_ADD(NOW(6), ...) and the scheduled retry Timer '
            . 'must be the ONE computed delay — the persisted timestamp and the actual '
            . 'retry must never drift apart',
        );

        // That single shared delay is the attempt-1 rung (RETRY_DELAYS[1]=30s,
        // the documented FIRST retry — finding phlix-server-plugins-029 cured
        // the attempt+1 shift that made this band 300s) with the documented
        // +/-20% jitter applied.
        $this->assertGreaterThanOrEqual(
            24,
            $scheduledInterval,
            'scheduled retry interval must stay within the documented +/-20% jitter window (lower bound)',
        );
        $this->assertLessThanOrEqual(
            36,
            $scheduledInterval,
            'scheduled retry interval must stay within the documented +/-20% jitter window (upper bound)',
        );

        // attempt was bumped to 2 (nextAttempt = attempt + 1).
        $this->assertSame(2, $capturedParams[0]);

        // The release write must hand the row back to 'pending' so the
        // sweeper's due-ness law (and the next claim) can see it (finding
        // -008's lease discipline).
        $this->assertStringContainsString("status = 'pending'", (string) $capturedSql);
    }

    public function testFailedDeliveryAtMaxAttemptsMarksPermanentlyFailedWithoutSchedulingATimer(): void
    {
        $capturedSql = null;
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->callback(function (string $sql) use (&$capturedSql): bool {
                    $capturedSql = $sql;
                    return str_contains($sql, "status = 'failed'");
                }),
            )
            ->willReturn([]);

        $httpClient = $this->createMock(WebhookHttpClient::class);
        $service = new WebhookService($db, $httpClient);

        $delivery = $this->delivery(attempt: WebhookDeliveryRecord::MAX_ATTEMPTS);

        $timerIdBefore = $this->currentTimerId();

        $this->invokeHandleFailedDelivery($service, $delivery, [
            'response_code' => 500,
            'response_body' => null,
            'error' => 'HTTP 500',
        ]);

        $this->assertSame(
            $timerIdBefore,
            $this->currentTimerId(),
            'max attempts must be capped — no further retry timer scheduled',
        );
        // The terminal write must also be claim-scoped (only the lease holder
        // may land 'failed'), so a stale executor cannot overwrite a fresher
        // state after its lease expired.
        $this->assertStringContainsString("WHERE id = ? AND status = 'processing'", (string) $capturedSql);
    }

    /**
     * Two consecutive failures at different attempt numbers must schedule two
     * DISTINCT one-shot timers (never a single repeating timer standing in
     * for both) — a direct regression guard against accidentally reusing a
     * `persistent = true` timer for the whole retry sequence.
     */
    public function testConsecutiveRetriesEachScheduleTheirOwnOneShotTimer(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);

        $httpClient = $this->createMock(WebhookHttpClient::class);
        $service = new WebhookService($db, $httpClient);

        $timerIdBefore = $this->currentTimerId();

        $this->invokeHandleFailedDelivery($service, $this->delivery(attempt: 1, id: 1), [
            'response_code' => 500, 'response_body' => null, 'error' => 'HTTP 500',
        ]);
        $firstTimerId = $this->currentTimerId();

        $this->invokeHandleFailedDelivery($service, $this->delivery(attempt: 2, id: 2), [
            'response_code' => 500, 'response_body' => null, 'error' => 'HTTP 500',
        ]);
        $secondTimerId = $this->currentTimerId();

        $this->assertSame($timerIdBefore + 1, $firstTimerId);
        $this->assertSame($timerIdBefore + 2, $secondTimerId);
        $this->assertNotSame($firstTimerId, $secondTimerId);
        $this->assertSame(false, $this->persistentFlagFor($firstTimerId));
        $this->assertSame(false, $this->persistentFlagFor($secondTimerId));

        $this->armedTimers[] = $firstTimerId;
        $this->armedTimers[] = $secondTimerId;
    }

    // ─── -019: the delivery seat (S-server-plugins-16) ──────────────────────

    /**
     * Acceptance leg 1: emit must be persistence-only. A slow https receiver
     * cannot stall a serving worker through a path the HTTP client never
     * sees: the client is spied with never() arms and the timer counter must
     * not move at all, so there is no zero-delay callback whose invocation
     * could ever reach postCurl on this tick.
     */
    public function testEmitPersistsWithoutTouchingHttpClient(): void
    {
        $subscriptionRows = [
            ['id' => 1, 'url' => 'https://slow.example.com/webhook', 'events' => '["playback.started"]',
             'is_active' => true, 'created_at' => '2026-11-04 00:00:00',
             'updated_at' => '2026-11-04 00:00:00'],
        ];
        $seen = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, mixed $params = null) use (&$seen, $subscriptionRows): mixed {
                $seen[] = ['sql' => $sql, 'params' => is_array($params) ? $params : []];
                if (str_contains($sql, 'FROM webhook_subscriptions')) {
                    return $subscriptionRows;
                }
                return [];
            }
        );
        $db->method('lastInsertId')->willReturn('10');

        $httpClient = $this->createMock(WebhookHttpClient::class);
        $httpClient->expects($this->never())->method('post');
        $httpClient->expects($this->never())->method('postWithHeaders');

        $service = new WebhookService($db, $httpClient);

        $before = $this->currentTimerId();
        $service->emit('playback.started', ['media' => 'm-1']);

        $this->assertSame(
            $before,
            $this->currentTimerId(),
            'emit that arms any timer re-creates the -019 stall door',
        );
        $this->assertCount(
            2,
            array_filter($seen, static fn (array $q): bool => str_starts_with($q['sql'], 'INSERT')),
            'emit still pays exactly the event INSERT and the batched delivery INSERT',
        );
    }

    /**
     * Acceptance leg 2 ("Coroutine test with the async client green"): when
     * the delivery seat runs inside a coroutine on a live event loop — where
     * the transport fork says async is legal (http://) — the POST flows
     * through the async transport. The fork lives in WebhookHttpClient; the
     * sweep executes the delivery as its caller, so the drain seat executed
     * from a coroutine IS the live async path.
     */
    public function testSweepInsideCoroutineTakesAsyncArm(): void
    {
        if (!extension_loaded('swoole')) {
            $this->markTestSkipped('the coroutine delivery seat requires ext-swoole');
        }

        $row = [
            'id' => 42,
            'event_id' => 1,
            'webhook_url' => 'http://93.184.216.34/a',
            'attempt' => 1,
            'status' => 'pending',
            'response_code' => null,
            'response_body' => null,
            'next_retry_at' => null,
            'created_at' => '2026-11-04 00:00:00',
            'delivered_at' => null,
            'sweep_event_type' => 'playback.started',
            'sweep_event_payload' => '{"media":"m-1"}',
            'secret' => 'sweep-test-secret', // V2 signing needs a secret (S-server-plugins-15)
        ];
        $seen = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, mixed $params = null) use (&$seen, $row): mixed {
                $seen[] = ['sql' => $sql, 'params' => $params];
                if (str_starts_with($sql, 'SELECT')) {
                    return [$row];
                }
                if (str_contains($sql, "SET status = 'processing'")) {
                    return 1; // the claim is won
                }
                return [];
            }
        );

        $transport = $this->createMock(HttpClientTransport::class);
        $transport->expects($this->once())
            ->method('request')
            ->willReturnCallback(
                function (string $url, array $options) use ($transport): HttpClientTransport {
                    $onSuccess = $options['success'] ?? null;
                    $this->assertIsCallable($onSuccess, 'postAsync must pass its success callback via options');
                    /** @var callable $onSuccess */
                    $onSuccess(new Response(200, [], 'ok'));
                    return $transport;
                }
            );

        $httpClient = new WebhookHttpClient();
        (new ReflectionProperty(WebhookHttpClient::class, 'asyncClient'))->setValue($httpClient, $transport);

        $service = new WebhookService($db, $httpClient);

        $attempted = $this->runWithWorkerEventLoop(
            fn (): int => $this->runInCoroutine(fn (): int => $service->sweepDueDeliveries())
        );

        $this->assertSame(1, $attempted, 'the coroutine-driven sweep must deliver the row');
        $this->assertTrue(
            (bool) array_filter(
                $seen,
                static fn (array $q): bool => str_contains((string) $q['sql'], "SET status = 'delivered'"),
            ),
            'async-arm success must land the delivered write',
        );
        $this->assertWorkerEventLoopRestored();
    }

    /**
     * Acceptance leg 3, the mirror: the production drain tick is a main-stack
     * Timer callback, and a main-stack delivery must never touch the async
     * transport. The unroutable port fails fast in the blocking arm; the row
     * lands on the retry path (attempt bump + one-shot armed on the seat that
     * just posted).
     */
    public function testSweepOnMainStackNeverTouchesAsyncArm(): void
    {
        $row = [
            'id' => 42,
            'event_id' => 1,
            'webhook_url' => 'http://93.184.216.34:12345/a',
            'attempt' => 1,
            'status' => 'pending',
            'response_code' => null,
            'response_body' => null,
            'next_retry_at' => null,
            'created_at' => '2026-11-04 00:00:00',
            'delivered_at' => null,
            'sweep_event_type' => 'playback.started',
            'sweep_event_payload' => '{"media":"m-1"}',
            'secret' => 'sweep-test-secret', // V2 signing needs a secret (135)
        ];
        $seen = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, mixed $params = null) use (&$seen, $row): mixed {
                $seen[] = ['sql' => $sql, 'params' => $params];
                if (str_starts_with($sql, 'SELECT')) {
                    return [$row];
                }
                if (str_contains($sql, "SET status = 'processing'")) {
                    return 1; // the claim is won
                }
                return [];
            }
        );

        $transport = $this->createMock(HttpClientTransport::class);
        $transport->expects($this->never())->method('request');

        $httpClient = new WebhookHttpClient();
        (new ReflectionProperty(WebhookHttpClient::class, 'asyncClient'))->setValue($httpClient, $transport);

        $service = new WebhookService($db, $httpClient);

        $before = $this->currentTimerId();
        $attempted = $service->sweepDueDeliveries();

        $this->assertSame(1, $attempted, 'the claim is won, so the row was attempted on the blocking arm');
        $deliveredSeen = array_filter(
            $seen,
            static fn (array $q): bool => str_contains((string) $q['sql'], "SET status = 'delivered'"),
        );
        $this->assertCount(
            0,
            $deliveredSeen,
            'a refused connection must never land the delivered write',
        );
        $retryWrites = array_values(array_filter(
            $seen,
            static fn (array $q): bool => str_contains((string) $q['sql'], "status = 'pending'"),
        ));
        $this->assertCount(1, $retryWrites, 'the transport failure must land the retry UPDATE');
        $this->assertSame(2, $retryWrites[0]['params'][0], 'attempt bumped to 2');
        $this->assertSame(
            $before + 1,
            $this->currentTimerId(),
            'the retry one-shot arms on the seat that just ran the POST',
        );
        $this->armedTimers[] = $this->currentTimerId();
    }

    // ─── S-server-plugins-14: stored response-body bound on the delivery writes ─

    public function testDeliveredWriteBoundsOverCapResponseBody(): void
    {
        $raw = str_repeat('d', 70_000);
        $row = [
            'id' => 42,
            'event_id' => 1,
            'webhook_url' => 'http://93.184.216.34/a',
            'attempt' => 1,
            'status' => 'pending',
            'response_code' => null,
            'response_body' => null,
            'next_retry_at' => null,
            'created_at' => '2026-11-04 00:00:00',
            'delivered_at' => null,
            'sweep_event_type' => 'playback.started',
            'sweep_event_payload' => '{"media":"m-1"}',
            'secret' => 'sweep-test-secret', // V2 signing needs a secret (S-server-plugins-15)
        ];
        $seen = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, mixed $params = null) use (&$seen, $row): mixed {
                $seen[] = ['sql' => $sql, 'params' => $params];
                if (str_starts_with($sql, 'SELECT')) {
                    return [$row];
                }
                if (str_contains($sql, "SET status = 'processing'")) {
                    return 1;
                }
                return [];
            }
        );

        $httpClient = $this->createMock(WebhookHttpClient::class);
        $httpClient->method('postWithHeaders')->willReturn([
            'success' => true,
            'response_code' => 200,
            'response_body' => $raw,
        ]);

        $service = new WebhookService($db, $httpClient);
        $this->assertSame(1, $service->sweepDueDeliveries());

        $delivered = array_values(array_filter(
            $seen,
            static fn (array $q): bool => str_contains((string) $q['sql'], "SET status = 'delivered'"),
        ));
        $this->assertCount(1, $delivered, 'the success must land the delivered write');
        $bound = $delivered[0]['params'][1];
        $this->assertIsString($bound);
        $this->assertNotSame($raw, $bound, 'the unbounded body must never reach webhook_deliveries');
        $this->assertSame(65_550, strlen($bound));
        $this->assertStringEndsWith('... (truncated)', $bound);
    }

    public function testRetryArmBoundsOverCapResponseBody(): void
    {
        $raw = str_repeat('r', 70_000);
        $capturedParams = null;

        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->callback(static fn (string $sql): bool => str_contains($sql, 'UPDATE webhook_deliveries')),
                $this->callback(function ($params) use (&$capturedParams): bool {
                    $capturedParams = $params;
                    return true;
                })
            )
            ->willReturn([]);

        $service = new WebhookService($db, $this->createMock(WebhookHttpClient::class));

        $before = $this->currentTimerId();
        $this->invokeHandleFailedDelivery($service, $this->delivery(attempt: 1), [
            'response_code' => 500,
            'response_body' => $raw,
            'error' => 'HTTP 500',
        ]);
        $after = $this->currentTimerId();
        $this->assertSame($before + 1, $after, 'exactly one retry timer must be registered');
        $this->armedTimers[] = $after;

        $this->assertIsArray($capturedParams);
        $this->assertSame(2, $capturedParams[0]);
        $bound = $capturedParams[2];
        $this->assertIsString($bound);
        $this->assertNotSame($raw, $bound);
        $this->assertSame(65_550, strlen($bound));
        $this->assertStringEndsWith('... (truncated)', $bound);
    }

    public function testTerminalArmBoundsOverCapResponseBody(): void
    {
        $raw = str_repeat('t', 70_000);
        $capturedParams = null;

        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->callback(static fn (string $sql): bool => str_contains($sql, "status = 'failed'")),
                $this->callback(function ($params) use (&$capturedParams): bool {
                    $capturedParams = $params;
                    return true;
                })
            )
            ->willReturn([]);

        $service = new WebhookService($db, $this->createMock(WebhookHttpClient::class));

        $before = $this->currentTimerId();
        $this->invokeHandleFailedDelivery($service, $this->delivery(attempt: WebhookDeliveryRecord::MAX_ATTEMPTS), [
            'response_code' => 503,
            'response_body' => $raw,
            'error' => 'HTTP 503',
        ]);
        $this->assertSame($before, $this->currentTimerId(), 'terminal arm must never arm a retry timer');

        $this->assertIsArray($capturedParams);
        $bound = $capturedParams[1];
        $this->assertIsString($bound);
        $this->assertNotSame($raw, $bound);
        $this->assertSame(65_550, strlen($bound));
        $this->assertStringEndsWith('... (truncated)', $bound);
    }

    // ─── S-server-plugins-15: V2 signing + stored secrets on the service path ────

    public function testCreateSubscriptionStoresTheProvidedSecret(): void
    {
        $insertParams = null;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, mixed $params = null) use (&$insertParams): mixed {
                if (str_contains($sql, 'INSERT INTO webhook_subscriptions')) {
                    $insertParams = $params;
                }
                return 0;
            }
        );
        $db->method('lastInsertId')->willReturn('7');

        $service = new WebhookService($db, $this->createMock(WebhookHttpClient::class));
        $id = $service->createSubscription('http://93.184.216.34/hook', ['media.*'], 'given-secret-1');

        $this->assertSame(7, $id);
        $this->assertIsArray($insertParams);
        $this->assertSame('http://93.184.216.34/hook', $insertParams[0]);
        $this->assertSame('given-secret-1', $insertParams[2], 'caller secret lands in the secret column');
    }

    public function testCreateSubscriptionMintsSixtyFourHexSecretWhenAbsent(): void
    {
        $insertParams = null;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, mixed $params = null) use (&$insertParams): mixed {
                if (str_contains($sql, 'INSERT INTO webhook_subscriptions')) {
                    $insertParams = $params;
                }
                return 0;
            }
        );
        $db->method('lastInsertId')->willReturn('8');

        $service = new WebhookService($db, $this->createMock(WebhookHttpClient::class));
        $service->createSubscription('http://93.184.216.34/hook', ['media.*']);

        $this->assertIsArray($insertParams);
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{64}$/',
            $insertParams[2],
            'an absent secret is minted as 32 random bytes, hex-encoded',
        );
    }

    public function testCreateSubscriptionRejectsEmptyOrOversizedSecrets(): void
    {
        $sawWrite = false;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql) use (&$sawWrite): mixed {
                if (str_contains($sql, 'INSERT')) {
                    $sawWrite = true;
                }
                return 0;
            }
        );

        $service = new WebhookService($db, $this->createMock(WebhookHttpClient::class));
        foreach (['', str_repeat('s', 256)] as $bad) {
            try {
                $service->createSubscription('http://93.184.216.34/hook', ['media.*'], $bad);
                $this->fail('invalid secret must be refused at the service boundary');
            } catch (InvalidArgumentException $failure) {
                $this->assertStringContainsString('non-empty string', $failure->getMessage());
            }
        }
        $this->assertFalse($sawWrite, 'a refused secret never reaches an INSERT');
    }

    public function testSubscriptionCreateLogNeverLeaksTheSecret(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn(0);
        $db->method('lastInsertId')->willReturn('9');

        $contexts = [];
        $logger = $this->createMock(StructuredLogger::class);
        $logger->method('info')->willReturnCallback(
            function (string $message, array $context = []) use (&$contexts): void {
                $contexts[] = $context;
            }
        );

        $service = new WebhookService($db, $this->createMock(WebhookHttpClient::class), $logger);
        $service->createSubscription('http://93.184.216.34/hook', ['media.*'], 'top-secret-value');

        foreach ($contexts as $context) {
            $this->assertStringNotContainsString(
                'top-secret-value',
                json_encode($context, JSON_THROW_ON_ERROR),
                'signing secrets never enter the logs',
            );
        }
    }

    public function testServiceDeliveryCarriesV2SignatureOverTheExactBody(): void
    {
        $secret = 'v2-pin-secret';
        $row = [
            'id' => 42,
            'event_id' => 1,
            'webhook_url' => 'http://93.184.216.34/a',
            'attempt' => 1,
            'status' => 'pending',
            'response_code' => null,
            'response_body' => null,
            'next_retry_at' => null,
            'created_at' => '2026-11-04 00:00:00',
            'delivered_at' => null,
            'sweep_event_type' => 'playback.started',
            'sweep_event_payload' => '{"media":"m-1"}',
            'secret' => $secret,
        ];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static function (string $sql, mixed $params = null) use ($row): mixed {
                if (str_contains($sql, "SET status = 'processing'")) {
                    return 1;
                }
                if (str_starts_with($sql, 'SELECT')) {
                    return [$row];
                }
                return [];
            }
        );

        $captured = null;
        $httpClient = $this->createMock(WebhookHttpClient::class);
        $httpClient->method('postWithHeaders')->willReturnCallback(
            static function (string $url, array $headers, string $body) use (&$captured): array {
                $captured = ['headers' => $headers, 'body' => $body];
                return ['success' => true, 'response_code' => 200, 'response_body' => 'ok'];
            }
        );

        $service = new WebhookService($db, $httpClient);
        $this->assertSame(1, $service->sweepDueDeliveries());

        $this->assertIsArray($captured);
        $header = $captured['headers']['X-Phlix-Signature-V2'] ?? null;
        $this->assertIsString($header, 'every service-path delivery carries the V2 header');
        $this->assertSame(1, preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $header, $matches));
        $this->assertLessThanOrEqual(
            5,
            abs(time() - (int) $matches[1]),
            'the V2 timestamp is fresh (replay-immune, unlike legacy V1)',
        );

        // The signed material is the raw body, and the body binds the event id
        // and delivery id (finding -035: identity inside the signed bytes).
        $envelope = json_decode($captured['body'], true);
        $this->assertSame(1, $envelope['event_id']);
        $this->assertSame(42, $envelope['delivery_id']);

        $this->assertSame(
            $header,
            WebhookEvent::signTimestampedBody($secret, $captured['body'], (int) $matches[1]),
            'header recomputes byte-for-byte over the delivered body',
        );
        $this->assertTrue(
            WebhookEvent::verify($secret, $captured['body'], $header),
            'a receiver with the subscription secret verifies V2 by default',
        );
    }

    public function testIdentityTamperOfSignedServiceBodyFailsReceiverVerification(): void
    {
        $secret = 'v2-tamper-secret';
        $row = [
            'id' => 42,
            'event_id' => 1,
            'webhook_url' => 'http://93.184.216.34/a',
            'attempt' => 1,
            'status' => 'pending',
            'response_code' => null,
            'response_body' => null,
            'next_retry_at' => null,
            'created_at' => '2026-11-04 00:00:00',
            'delivered_at' => null,
            'sweep_event_type' => 'playback.started',
            'sweep_event_payload' => '{"media":"m-1"}',
            'secret' => $secret,
        ];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static function (string $sql, mixed $params = null) use ($row): mixed {
                if (str_contains($sql, "SET status = 'processing'")) {
                    return 1;
                }
                if (str_starts_with($sql, 'SELECT')) {
                    return [$row];
                }
                return [];
            }
        );

        $captured = null;
        $httpClient = $this->createMock(WebhookHttpClient::class);
        $httpClient->method('postWithHeaders')->willReturnCallback(
            static function (string $url, array $headers, string $body) use (&$captured): array {
                $captured = ['headers' => $headers, 'body' => $body];
                return ['success' => true, 'response_code' => 200, 'response_body' => 'ok'];
            }
        );

        $service = new WebhookService($db, $httpClient);
        $service->sweepDueDeliveries();

        $header = $captured['headers']['X-Phlix-Signature-V2'];
        $body = $captured['body'];

        $eventTampered = str_replace('"event_id":1', '"event_id":999', $body);
        $this->assertNotSame($body, $eventTampered, 'fixture sanity: body binds the event id');
        $this->assertFalse(
            WebhookEvent::verify($secret, $eventTampered, $header),
            'a re-bound event_id invalidates the V2 signature',
        );

        $deliveryTampered = str_replace('"delivery_id":42', '"delivery_id":43', $body);
        $this->assertNotSame($body, $deliveryTampered, 'fixture sanity: body binds the delivery id');
        $this->assertFalse(
            WebhookEvent::verify($secret, $deliveryTampered, $header),
            'a re-bound delivery_id invalidates the V2 signature',
        );
    }

    public function testDeliveryWithoutSecretIsRefusedAndNeverSentUnsigned(): void
    {
        $row = [
            'id' => 42,
            'event_id' => 1,
            'webhook_url' => 'http://93.184.216.34/a',
            'attempt' => 1,
            'status' => 'pending',
            'response_code' => null,
            'response_body' => null,
            'next_retry_at' => null,
            'created_at' => '2026-11-04 00:00:00',
            'delivered_at' => null,
            'sweep_event_type' => 'playback.started',
            'sweep_event_payload' => '{"media":"m-1"}',
        ];
        $seen = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, mixed $params = null) use (&$seen, $row): mixed {
                $seen[] = ['sql' => $sql, 'params' => $params];
                if (str_contains($sql, 'FROM webhook_subscriptions')) {
                    return []; // the 135 backfill never touched this subscription
                }
                if (str_starts_with($sql, 'SELECT')) {
                    return [$row];
                }
                if (str_contains($sql, "SET status = 'processing'")) {
                    return 1;
                }
                return [];
            }
        );

        $httpClient = $this->createMock(WebhookHttpClient::class);
        $httpClient->expects($this->never())->method('post');
        $httpClient->expects($this->never())->method('postWithHeaders');

        $service = new WebhookService($db, $httpClient);

        $before = $this->currentTimerId();
        $this->assertSame(
            1,
            $service->sweepDueDeliveries(),
            'the row is attempted: refusal is a handled outcome, not a crash',
        );

        $retryWrites = array_values(array_filter(
            $seen,
            static fn (array $q): bool => str_contains((string) $q['sql'], "status = 'pending'"),
        ));
        $this->assertCount(1, $retryWrites, 'the refusal lands the retry UPDATE');
        $this->assertTrue(
            (bool) array_filter(
                (array) $retryWrites[0]['params'],
                static fn (mixed $v): bool => is_string($v) && str_contains($v, 'never sent unsigned'),
            ),
            'the stored failure names the unsigned-refusal law',
        );
        if ($this->currentTimerId() !== $before) {
            $this->armedTimers[] = $this->currentTimerId();
        }
    }
}
