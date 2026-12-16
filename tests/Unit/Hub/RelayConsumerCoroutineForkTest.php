<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Hub;

use Phlix\Common\Logger\StructuredLogger;
use Phlix\Hub\HubClient;
use Phlix\Hub\RelayConfig;
use Phlix\Hub\RelayConsumer;
use Phlix\Server\Http\Response;
use Phlix\Shared\Relay\RelayHttpRequest;
use Phlix\Tests\Support\Coroutine\RunsInCoroutine;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Workerman\Timer;
use Workerman\Worker;

/**
 * S196 + M3 — the `RelayConsumer::dispatchWithDeadlineInner()` coroutine fork on
 * both arms.
 *
 * Inside a coroutine the dispatch now runs the dispatcher in a CHILD coroutine
 * raced against `Swoole\Coroutine\Channel::pop($deadline)` in the parent: a
 * dispatcher that overruns its deadline gets a sentinel 504 sent by the parent
 * and a `null` return (the child is orphaned), while a dispatcher that RETURNS
 * — genuinely 504 or otherwise — has its response passed through UNCHANGED.
 * (The pre-M3 sentinel could never fire: the dispatcher ran synchronously in the
 * same coroutine and its late return overwrote the timer's 504, so an immediate
 * genuine 504 was misread as a timeout and any real overrun never reached the
 * check. These tests pin the corrected semantics.) Outside a coroutine (the
 * fallback arm) the dispatcher's response is returned unchanged. The existing
 * `RelayConsumerTest` never enters a coroutine, so the deadline-enforcing arm
 * — the one a production worker's relay dispatch executes — was unexecuted by
 * the suite (the S170 defect class).
 *
 * Branch identity is OBSERVED through the documented outcome set: the SAME
 * 504-returning dispatcher yields the raw 504 response on BOTH arms now — the
 * arms are distinguished by the overrun case (deadline 1 s, the dispatcher
 * announcing entry on a flag channel and then blocking until the parent's
 * deadline arm releases it via a wake channel — S-devices-18 sync points
 * replaced the old fixed 2 s sleep bet), which only the coroutine arm can
 * time out on.
 */
final class RelayConsumerCoroutineForkTest extends TestCase
{
    use RunsInCoroutine;

    /**
     * S-devices-18 (phlix-server-devices-042): the overrun dispatcher parks on a
     * wake channel instead of a fixed `Coroutine::sleep(2.0)`; this ceiling is a
     * pure hang-backstop (4× the 1 s test deadline — the old 2 s sleep was only
     * a bare 2× ordering bet on scheduler speed), while the real sequencing
     * (parent must answer the deadline before the child can finish) is enforced
     * by the channels themselves.
     */
    private const WAKE_CEILING_SECONDS = 4.0;

    /** Bounded wait on the child's entry flag after the deadline branch completes. */
    private const ENTRY_FLAG_TIMEOUT_SECONDS = 1.0;

    /** @var array<int, Worker> */
    private array $savedWorkers = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $workers = new \ReflectionProperty(Worker::class, 'workers');
        /** @var array<int, Worker> $existing */
        $existing = $workers->getValue();
        $this->savedWorkers = $existing;

        $stub = new Worker();
        $workers->setValue(null, [spl_object_id($stub) => $stub]);

        Timer::delAll();
    }

    #[\Override]
    protected function tearDown(): void
    {
        Timer::delAll();

        $workers = new \ReflectionProperty(Worker::class, 'workers');
        $workers->setValue(null, $this->savedWorkers);

        parent::tearDown();
    }

    private function buildConsumer(callable $dispatcher, ?int $deadlineSeconds = null): RelayConsumer
    {
        $config = new RelayConfig();
        $hubClient = $this->createStub(HubClient::class);
        $logger = $this->createStub(StructuredLogger::class);

        return new RelayConsumer(
            $config,
            $hubClient,
            $logger,
            'server-1',
            httpDispatcher: $dispatcher,
            dispatchDeadlineSeconds: $deadlineSeconds,
        );
    }

    private function envelope(): RelayHttpRequest
    {
        return new RelayHttpRequest(
            method: 'GET',
            path: '/api/v1/health',
            query: '',
            headers: [],
            body: '',
        );
    }

    /**
     * Invoke the private deadline-enforcing body so both arms are testable
     * without a live tunnel (its sendHttpError() side effects no-op when the
     * consumer has no connection).
     *
     * @return Response|null
     */
    private function dispatch(RelayConsumer $consumer): ?Response
    {
        $dispatch = new \ReflectionMethod(RelayConsumer::class, 'dispatchWithDeadlineInner');

        /** @var Response|null $result */
        $result = $dispatch->invoke($consumer, 42, $this->envelope());
        return $result;
    }

    /**
     * OUTSIDE a coroutine the same 504-returning dispatcher must take the
     * fallback arm: the response is returned unchanged.
     */
    public function test_blocking_arm_passes_dispatcher_504_through(): void
    {
        $dispatcher = static fn (): Response => (new Response())
            ->status(504)
            ->text('relay request timed out');
        $consumer = $this->buildConsumer($dispatcher);

        $result = $this->dispatch($consumer);

        $this->assertNotNull($result, 'the blocking arm must return the dispatcher response unchanged');
        $this->assertSame(504, $result->statusCode);
    }

    /**
     * M3 REGRESSION PIN: INSIDE a coroutine, a dispatcher that RETURNS a genuine
     * 504 quickly must have it passed through UNCHANGED. Under the broken
     * pre-M3 sentinel this exact shape was swallowed and reported as a timeout —
     * a real gateway-timeout verdict from the app was indistinguishable from the
     * relay's own deadline, and the pass-through is what proves the parent took
     * the pop-returned branch of the race, not the timeout branch.
     */
    public function test_coroutine_arm_returns_genuine_dispatcher_504_unchanged(): void
    {
        if (!extension_loaded('swoole')) {
            $this->markTestSkipped('ext-swoole is required to execute the coroutine branch.');
        }

        $dispatcher = static fn (): Response => (new Response())
            ->status(504)
            ->text('genuine upstream timeout');
        $consumer = $this->buildConsumer($dispatcher);

        $result = $this->runInCoroutine(fn () => $this->dispatch($consumer));

        $this->assertNotNull($result, 'a genuine dispatcher 504 must NOT be swallowed as a deadline timeout');
        $this->assertSame(504, $result->statusCode);
        $this->assertSame('genuine upstream timeout', $result->body);
    }

    /**
     * THE DEADLINE ITSELF: a dispatcher that overruns the (test-shortened)
     * deadline must produce the null return (the parent answered 504 and
     * abandoned the request) while the slow child is orphaned. S-devices-18:
     * the child announces entry on a flag channel and then parks on a wake
     * channel, so it structurally cannot return before the deadline expires,
     * and the parent side releases it right after taking the timeout branch —
     * `Coroutine\run()`'s join returns at ≈ the deadline instead of idling
     * through a fixed sleep. The assertion is that the PARENT returned null at
     * the deadline — the pre-M3 code could never reach this state on a
     * never-returning dispatcher.
     */
    public function test_coroutine_arm_answers_timeout_when_dispatcher_overruns(): void
    {
        if (!extension_loaded('swoole')) {
            $this->markTestSkipped('ext-swoole is required to execute the coroutine branch.');
        }

        $entered = new \Swoole\Coroutine\Channel(1);
        $wake = new \Swoole\Coroutine\Channel(1);

        $dispatcher = static function () use ($entered, $wake): Response {
            $entered->push(true);
            $wake->pop(self::WAKE_CEILING_SECONDS);

            return (new Response())->status(200)->text('too late, nobody is listening');
        };
        $consumer = $this->buildConsumer($dispatcher, deadlineSeconds: 1);

        $package = $this->runInCoroutine(function () use ($consumer, $entered, $wake): array {
            $response = $this->dispatch($consumer);
            // The deadline branch completed — read the child's entry flag, then
            // release the orphan so the join returns immediately.
            $sawEntry = $entered->pop(self::ENTRY_FLAG_TIMEOUT_SECONDS);
            $wake->push(true);

            return [$response, $sawEntry];
        });
        [$result, $sawEntry] = $package;

        $this->assertNull($result, 'the deadline arm must answer 504 and return null once the dispatcher overruns');
        $this->assertTrue($sawEntry, 'the overrun dispatcher must have announced entry before the release');
    }

    /**
     * A dispatcher that throws inside the child coroutine must surface as the
     * documented 500 sentinel on the coroutine arm (the child's exception is
     * marshalled back through the channel, not allowed to escape the race).
     */
    public function test_coroutine_arm_converts_dispatcher_exception_to_500(): void
    {
        if (!extension_loaded('swoole')) {
            $this->markTestSkipped('ext-swoole is required to execute the coroutine branch.');
        }

        $dispatcher = static function (): Response {
            throw new RuntimeException('dispatcher exploded');
        };
        $consumer = $this->buildConsumer($dispatcher);

        $result = $this->runInCoroutine(fn () => $this->dispatch($consumer));

        $this->assertNotNull($result, 'a throwing dispatcher must yield the 500 sentinel, not null');
        $this->assertSame(500, $result->statusCode);
    }

    /**
     * S-devices-019 / S-server-devices-11 — the 504 timeout arm no longer just
     * orphans the launched encode: exactly like the HTTP_CANCEL path, it calls
     * `SegmentProcessRegistry::killGroup((string) $requestId)`, and the registry
     * itself owns the waiter-aware defer (it never signals a pid whose waiter is
     * mid-defer; SV-4.2 semantics). Group '42' is what dispatch() uses.
     * S-devices-18: the fixed 2 s sleep that kept the encode "in flight" is
     * replaced by the same entry-flag/wake-channel sync points as above.
     */
    public function test_coroutine_deadline_504_reaps_the_tracked_encode(): void
    {
        if (!extension_loaded('swoole')) {
            $this->markTestSkipped('ext-swoole is required to execute the coroutine deadline arm.');
        }

        /** @var list<int> $signalled */
        $signalled = [];
        $registry = new \Phlix\Media\Transcoding\SegmentProcessRegistry(
            null,
            static function (int $pid, int $signal) use (&$signalled): void {
                $signalled[] = $pid;
            },
            static fn (int $pid): bool => false,
            0.01,
            static function (string $key): void {
            },
        );

        $entered = new \Swoole\Coroutine\Channel(1);
        $wake = new \Swoole\Coroutine\Channel(1);

        $dispatcher = static function () use ($entered, $wake): Response {
            $entered->push(true);
            $wake->pop(self::WAKE_CEILING_SECONDS);

            return (new Response())->status(200)->text('far too late');
        };
        $consumer = $this->buildConsumer($dispatcher, deadlineSeconds: 1);
        $consumer->setSegmentProcessRegistry($registry);
        $registry->register('/tmp/hls/job/seg-deadline.ts', 9191, '42');

        $package = $this->runInCoroutine(function () use ($consumer, $entered, $wake): array {
            $response = $this->dispatch($consumer);
            // Released only after the deadline branch ran — the encode must
            // still be registered when the 504 arm reaps it.
            $sawEntry = $entered->pop(self::ENTRY_FLAG_TIMEOUT_SECONDS);
            $wake->push(true);

            return [$response, $sawEntry];
        });
        [$result, $sawEntry] = $package;

        $this->assertNull($result, 'the parent still returns null on a deadline overrun');
        $this->assertTrue($sawEntry, 'the overrun dispatcher must have announced entry before the release');
        $this->assertContains(9191, $signalled, 'the 504 deadline arm must reap the abandoned encode (S-devices-019)');
        $this->assertSame(0, $registry->registeredKeyCount(), 'the reaped encode leaves the registry');
    }

    /**
     * The reap must NOT become a blanket kill: a dispatcher that answers inside
     * its deadline leaves the tracked encode untouched (no signal, still
     * registered) — only the timeout arm reaps.
     */
    public function test_in_time_dispatch_does_not_reap_the_tracked_encode(): void
    {
        /** @var list<int> $signalled */
        $signalled = [];
        $registry = new \Phlix\Media\Transcoding\SegmentProcessRegistry(
            null,
            static function (int $pid, int $signal) use (&$signalled): void {
                $signalled[] = $pid;
            },
            static fn (int $pid): bool => false,
            0.01,
            static function (string $key): void {
            },
        );

        $dispatcher = static function (): Response {
            return (new Response())->status(200)->text('in time');
        };
        $consumer = $this->buildConsumer($dispatcher, deadlineSeconds: 1);
        $consumer->setSegmentProcessRegistry($registry);
        $registry->register('/tmp/hls/job/seg-keep.ts', 9292, '42');

        // Outside a coroutine: the fallback arm returns the response unchanged,
        // and the timeout arm's reap never runs.
        $result = $this->dispatch($consumer);

        $this->assertNotNull($result);
        $this->assertSame(200, $result->statusCode);
        $this->assertSame([], $signalled, 'an in-time dispatch must not signal the encode');
        $this->assertSame(1, $registry->registeredKeyCount());
    }
}
