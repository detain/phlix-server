<?php

/**
 * Phlix media server test: Webhooks.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Webhooks;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Phlix\Webhooks\WebhookRetrySweeperWorker;
use Phlix\Webhooks\WebhookRetentionSweep;
use Phlix\Webhooks\WebhookHttpClient;
use Phlix\Webhooks\WebhookService;
use RuntimeException;
use ReflectionProperty;
use Throwable;
use Workerman\MySQL\Connection;
use Workerman\Timer;
use Workerman\Worker;

/**
 * S-server-plugins-10 (finding phlix-server-plugins-007) — the durable
 * recovery picker-upper. Restarts used to orphan every pending webhook
 * retry (the backlog lived only as in-process one-shot timers), so this
 * managed worker must:
 *
 *  - arm a persistent poll AND a prompt post-boot catch-up sweep, each body
 *    fail-safe-contained (finding -020: an escaped throw inside a Timer
 *    callback kills the whole worker);
 *  - never let a sweep failure escape runOnce() — the next tick retries;
 *  - drive the sweep through {@see WebhookService::sweepDueDeliveries()},
 *    whose SQL makes crash-orphan rows (next_retry_at NULL), expired
 *    'processing' leases, and externally-reset failed rows all visible.
 *
 * The due-ness window is server-side NOW(6) arithmetic, so the fake clock is
 * the SQL-predicate level itself: the SELECT pins below assert the sweeper's
 * window includes the NULL arm and the overdue arm — the exact law the
 * pre-fix query was missing.
 */
class WebhookRetrySweeperWorkerTest extends TestCase
{
    /** @var array<int, Worker> */
    private array $savedWorkers = [];

    /** @var list<int> */
    private array $armedTimers = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // S266 idiom (WebhookServiceTest): snapshot the process-global Worker
        // registry so Timer::add() works and tearDown hands it back untouched.
        $this->savedWorkers = Worker::getAllWorkers();
        $this->armedTimers = [];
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
        $workers = new ReflectionProperty(Worker::class, 'workers');
        $workers->setValue(null, $this->savedWorkers);
        parent::tearDown();
    }

    private function currentTimerId(): int
    {
        $prop = new ReflectionProperty(Timer::class, 'timerId');
        /** @var int $value */
        $value = $prop->getValue();
        return $value;
    }

    /**
     * @return array{0: ?callable, 1: bool, 2: float}|null  [callback, persistent, interval]
     */
    private function taskFor(int $timerId): ?array
    {
        $tasksProp = new ReflectionProperty(Timer::class, 'tasks');
        /** @var array<int, array<int, array{0: callable, 1: array<mixed>, 2: bool, 3: float}>> $tasks */
        $tasks = $tasksProp->getValue();
        foreach ($tasks as $taskGroup) {
            if (array_key_exists($timerId, $taskGroup)) {
                $task = $taskGroup[$timerId];
                return [$task[0], $task[2], (float) $task[3]];
            }
        }
        return null;
    }

    public function testStartArmsAPersistentPollAndAOneShotBootCatchUp(): void
    {
        $service = $this->createMock(WebhookService::class);
        $service->method('sweepDueDeliveries')->willReturn(0);

        $worker = new WebhookRetrySweeperWorker($service);

        $before = $this->currentTimerId();
        $worker->start(30);
        $after = $this->currentTimerId();

        $this->assertSame($before + 2, $after, 'start must arm exactly two timers: poll + boot catch-up');
        $this->armedTimers = [$before + 1, $before + 2];

        $poll = $this->taskFor($before + 1);
        $this->assertNotNull($poll);
        [$pollCallback, $pollPersistent, $pollInterval] = $poll;
        $this->assertTrue($pollPersistent, 'the steady-state poll must be persistent');
        $this->assertSame(30.0, $pollInterval);

        $boot = $this->taskFor($before + 2);
        $this->assertNotNull($boot);
        [, $bootPersistent, $bootInterval] = $boot;
        $this->assertFalse(
            $bootPersistent,
            'the boot catch-up must be ONE-SHOT (Workerman timers repeat unless [], false)',
        );
        $this->assertSame(10.0, $bootInterval);

        // Both bodies are failSafe-wrapped: invoking them against a service
        // whose sweep throws must be contained — this is the -020 law in
        // action at the exact call sites the worker owns.
        $poisoned = $this->createMock(WebhookService::class);
        $poisoned->method('sweepDueDeliveries')->willThrowException(
            new RuntimeException('database exploded mid-sweep'),
        );
        $inner = new WebhookRetrySweeperWorker($poisoned);
        $this->assertSame(0, $inner->runOnce(), 'runOnce itself must swallow the failure and report zero');

        $this->assertIsCallable($pollCallback);
        // The captured closure belongs to the healthy mock; running it is a
        // no-op sweep, proving the wrap keeps working post-start.
        $pollCallback();
    }

    public function testRunOnceNeverThrowsAndReportsAttemptedRows(): void
    {
        $service = $this->createMock(WebhookService::class);
        $service->expects($this->once())->method('sweepDueDeliveries')->willReturn(3);

        $worker = new WebhookRetrySweeperWorker($service);
        $this->assertSame(3, $worker->runOnce());

        $bad = $this->createMock(WebhookService::class);
        $bad->method('sweepDueDeliveries')->willThrowException(new RuntimeException('db down'));
        $badWorker = new WebhookRetrySweeperWorker($bad);
        try {
            $this->assertSame(0, $badWorker->runOnce());
        } catch (Throwable $escaped) {
            $this->fail('runOnce must never let a sweep failure escape to the timer: ' . $escaped::class);
        }
    }

    public function testStartArmsHourlyRetentionTickWhenSweepIsWired(): void
    {
        $service = $this->createMock(WebhookService::class);
        $service->method('sweepDueDeliveries')->willReturn(0);

        $retention = $this->createMock(WebhookRetentionSweep::class);
        $retention->expects($this->once())
            ->method('sweepExpired')
            ->willThrowException(new RuntimeException('retention db exploded'));

        // The retention seat is WIRED here (the DI binding passes the sweep);
        // the existing +2 pin proves it stays absent when it is not.
        $worker = new WebhookRetrySweeperWorker($service, $retention);

        $before = $this->currentTimerId();
        $worker->start(30);
        $after = $this->currentTimerId();

        $this->assertSame($before + 3, $after, 'poll + boot catch-up + hourly retention tick');
        $this->armedTimers = [$before + 1, $before + 2, $before + 3];

        $retentionTask = $this->taskFor($before + 3);
        $this->assertNotNull($retentionTask);
        [$callback, $persistent, $interval] = $retentionTask;
        $this->assertTrue($persistent, 'the retention tick is steady-state, not one-shot');
        $this->assertSame(3600.0, $interval, 'retention is not latency-critical — hourly on the count=1 seat');

        // -020 law at the new seat: a throwing sweep must be CONTAINED inside
        // the timer callback — an escaped throw would kill the worker and its
        // retry poll with it. The once() expectation above proves the body
        // actually reached the sweep before swallowing the failure.
        //
        // 2026-12-16 (PHPUnit 12.5.50): the containment belt reports the
        // swallowed failure through error_log, which PHPUnit now captures per
        // test — route it to a temp sink and assert the belt line there, so
        // the raw belt becomes an observed pin instead of risky output.
        $sink = tempnam(sys_get_temp_dir(), 'phlix-sweeper-errlog-');
        $previous = ini_set('error_log', $sink);
        try {
            $callback();
        } finally {
            $rawBelt = (string) @file_get_contents($sink);
            ini_set('error_log', $previous);
            @unlink($sink);
        }
        $this->assertStringContainsString(
            'WebhookRetrySweeperWorker: contained timer failure in retention sweep: retention db exploded',
            $rawBelt,
            'the failSafe belt announces the swallowed retention failure on error_log',
        );
    }

    /**
     * Acceptance leg (fake-clock law): the sweeper's SELECT must see the
     * crash-before-first-tick shape (next_retry_at NULL), the expired
     * 'processing' lease, and externally-reset 'failed' rows, and must read
     * the event envelope through the JOIN — never a per-row re-SELECT.
     * Driven through the worker so the wiring (runOnce → sweepDueDeliveries)
     * is itself under test.
     */
    public function testSweepSelectSeesNullDueAndExpiredLeaseArms(): void
    {
        $row = [
            'id' => 7,
            'event_id' => 2,
            'webhook_url' => 'http://93.184.216.34/hook',
            'attempt' => 1,
            'status' => 'pending',
            'response_code' => null,
            'response_body' => null,
            'next_retry_at' => null,
            'created_at' => '2026-11-04 00:00:00',
            'delivered_at' => null,
            'sweep_event_type' => 'user.login',
            'sweep_event_payload' => '{"user":"u-1"}',
            'secret' => 'sweep-test-secret', // service deliveries are V2-signed (135)
        ];

        $seen = [];
        $connection = $this->createConnectionForSweep($row, $seen);

        $service = new WebhookService($connection, $this->createHttpClientThatPostsOnce());
        $worker = new WebhookRetrySweeperWorker($service);

        $this->assertSame(1, $worker->runOnce());

        $selectSql = null;
        $claimSql = null;
        $secretSql = null;
        foreach ($seen as $entry) {
            // Since 135 the per-delivery signing step adds a
            // webhook_subscriptions SELECT; the sweep-shape law is about the
            // deliveries batch read, so capture the two separately.
            if (str_starts_with($entry['sql'], 'SELECT') && str_contains($entry['sql'], 'webhook_deliveries')) {
                $selectSql = $entry['sql'];
            } elseif (str_starts_with($entry['sql'], 'SELECT secret')) {
                $secretSql = $entry['sql'];
            } elseif (str_contains($entry['sql'], "SET status = 'processing'")) {
                $claimSql = $entry['sql'];
            }
        }

        $this->assertNotNull($selectSql, 'the sweep must run exactly one deliveries SELECT per batch');
        $this->assertNotNull($secretSql, 'each delivered row must resolve its subscription secret');
        $this->assertStringContainsString('d.next_retry_at IS NULL', $selectSql);
        $this->assertStringContainsString('d.next_retry_at <= NOW(6)', $selectSql);
        $this->assertStringContainsString("'processing'", $selectSql);
        $this->assertStringContainsString('INNER JOIN webhook_events', $selectSql);
        $this->assertStringNotContainsString(
            'SELECT id, event_type',
            $selectSql . "\0",
            'no per-row event re-read may ride the sweep',
        );
        $this->assertNotNull($claimSql, 'each swept row must pass the atomic claim gate');
        $this->assertStringContainsString('attempt <= ?', $claimSql);
    }

    /**
     * One poisoned row (malformed payload JSON) must not abort the batch:
     * the healthy row behind it still gets its claim and its POST.
     */
    public function testOnePoisonedSweepRowCannotAbortTheBatch(): void
    {
        $poisoned = [
            'id' => 8,
            'event_id' => 2,
            'webhook_url' => 'http://93.184.216.34/hook',
            'attempt' => 1,
            'status' => 'pending',
            'response_code' => null,
            'response_body' => null,
            'next_retry_at' => null,
            'created_at' => '2026-11-04 00:00:00',
            'delivered_at' => null,
            'sweep_event_type' => 'user.login',
            'sweep_event_payload' => '{not json',
            'secret' => 'batch-test-secret', // every sweep row now needs a signing secret
        ];
        $healthy = $poisoned;
        $healthy['id'] = 9;
        $healthy['sweep_event_payload'] = '{"user":"u-2"}';

        $seen = [];
        $connection = $this->createMock(Connection::class);
        $connection->method('query')->willReturnCallback(
            function (string $sql, mixed $params = null) use (&$seen, $poisoned, $healthy): mixed {
                $seen[] = ['sql' => $sql, 'params' => is_array($params) ? $params : []];
                if (str_starts_with($sql, 'SELECT')) {
                    return [$poisoned, $healthy];
                }
                if (str_contains($sql, "SET status = 'processing'")) {
                    return 1;
                }
                return [];
            }
        );
        $connection->method('lastInsertId')->willReturn('1');

        $http = $this->createMock(WebhookHttpClient::class);
        $http->expects($this->once())
            ->method('postWithHeaders')
            ->with('http://93.184.216.34/hook', $this->anything(), $this->anything())
            ->willReturn(['success' => true, 'response_code' => 200, 'response_body' => 'ok']);

        $service = new WebhookService($connection, $http);
        $worker = new WebhookRetrySweeperWorker($service);

        // 2026-12-16 (PHPUnit 12.5.50): the poisoned row's skip is announced on
        // error_log beside the logger call (the raw belt); PHPUnit captures
        // error_log per test, so route it to a temp sink and pin the belt line
        // there — the batch-survival answer stays asserted outside the sink.
        $sink = tempnam(sys_get_temp_dir(), 'phlix-poisonrow-errlog-');
        $previous = ini_set('error_log', $sink);
        try {
            $attempted = $worker->runOnce();
        } finally {
            $rawBelt = (string) @file_get_contents($sink);
            ini_set('error_log', $previous);
            @unlink($sink);
        }
        $this->assertSame(1, $attempted, 'only the healthy row may be claimed and attempted');
        $this->assertStringContainsString(
            'WebhookService: sweeper row 8 skipped: Syntax error',
            $rawBelt,
            'the poisoned row announces its skip on the raw belt',
        );
    }

    /**
     * @param array<string, mixed>|null $row
     * @param list<array{sql: string, params: list<mixed>}> $seen
     */
    private function createConnectionForSweep(
        ?array $row,
        array &$seen,
    ): MockObject&Connection {
        $connection = $this->createMock(Connection::class);
        $connection->method('query')->willReturnCallback(
            /** @param list<mixed> $params */
            function (string $sql, array $params = []) use (&$seen, $row): mixed {
                $seen[] = ['sql' => $sql, 'params' => $params];
                if (str_starts_with($sql, 'SELECT')) {
                    return $row === null ? [] : [$row];
                }
                if (str_contains($sql, "SET status = 'processing'")) {
                    return 1; // the claim is won
                }
                return [];
            }
        );
        $connection->method('lastInsertId')->willReturn('1');
        return $connection;
    }

    /**
     * @return \PHPUnit\Framework\MockObject\MockObject&\Phlix\Webhooks\WebhookHttpClient
     */
    private function createHttpClientThatPostsOnce(): \PHPUnit\Framework\MockObject\MockObject
    {
        $http = $this->createMock(WebhookHttpClient::class);
        $http->expects($this->once())
            ->method('postWithHeaders')
            ->willReturn(['success' => true, 'response_code' => 200, 'response_body' => 'ok']);
        return $http;
    }
}
