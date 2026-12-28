<?php

/**
 * Phlix test suite component: Roku.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Roku;

use PHPUnit\Framework\TestCase;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Roku\RokuEcpClient;
use RuntimeException;

/**
 * Behaviour pins for S-server-devices-06 (finding devices-009, with the
 * devices-040 comment-truth leg): playMedia() must never report a success it
 * has not attempted, and a failed deferred media POST must be contained and
 * logged instead of escaping the Workerman timer callback as an unhandled
 * worker error.
 *
 * The timer itself only runs inside a live Workerman environment, so the
 * double below drives the two protected seams (scheduleDeferredPlay /
 * fetchBlocking) exactly the way preferAsyncHttp() is already test-driven in
 * this client. RokuEcpClientTest.php is deliberately untouched (devices-17
 * owns its rewrite); these pins land in their own file.
 */
final class RokuEcpClientDeferredPlayTest extends TestCase
{
    private const MEDIA_URL = 'http://example.invalid/media.mp4';

    private const THUMBNAIL_URL = 'http://example.invalid/thumb.jpg';

    public function testDeferredPlayReturnsPendingReceiptNotFabricatedSuccess(): void
    {
        $client = new RokuEcpClientDeferredPlayDouble();

        $result = $client->playMedia(self::MEDIA_URL, 'video/mp4', 'Title', 'Thumb');

        // devices-009 core pin: the MediaPlayer launch POST is the ONLY network
        // attempt so far — the play POST must not have been attempted yet, and
        // the return must not claim success the way the old fabricated
        // ['success' => true, 'response' => ''] did.
        $this->assertCount(1, $client->attempts);
        $this->assertStringContainsString('/launch/', $client->attempts[0]['url']);

        $this->assertSame(
            ['success' => false, 'pending' => true, 'status' => 'launched', 'response' => ''],
            $result,
            'the deferred path must return the honest pending receipt, never a fabricated success'
        );

        // The deferral was scheduled and NOT run inline.
        $this->assertNotNull($client->scheduled);
    }

    public function testDeferredPlaySuccessPostsMediaAndNotifiesTrue(): void
    {
        $notifications = [];
        $notify = static function (bool $ok, ?string $reason) use (&$notifications): void {
            $notifications[] = [$ok, $reason];
        };

        $client = new RokuEcpClientDeferredPlayDouble();
        $client->playMedia(self::MEDIA_URL, 'video/mp4', 'Title', self::THUMBNAIL_URL, $notify);

        $client->blockingResponse = '<html><body>played</body></html>';
        $client->runDeferredPlay();

        $this->assertCount(2, $client->attempts);
        $play = $client->attempts[1];
        $this->assertStringEndsWith('/media/play', $play['url']);
        $this->assertSame(
            http_build_query([
                'url' => self::MEDIA_URL,
                'mimeType' => 'video/mp4',
                'title' => 'Title',
                'thumbnail' => self::THUMBNAIL_URL,
            ]),
            $play['body']
        );

        $this->assertSame(
            [[true, null]],
            $notifications,
            'the deferred success must notify the caller with exactly one (true, null)'
        );
    }

    public function testDeferredPlayFailureIsContainedLoggedAndNotifiesFalse(): void
    {
        $logged = [];
        $logger = $this->createMock(StructuredLogger::class);
        $logger->method('error')->willReturnCallback(
            static function (string|\Stringable $message, array $context = []) use (&$logged): void {
                $logged[] = [(string) $message, $context];
            }
        );

        $notifications = [];
        $notify = static function (bool $ok, ?string $reason) use (&$notifications): void {
            $notifications[] = [$ok, $reason];
        };

        $client = new RokuEcpClientDeferredPlayDouble($logger);
        $client->playMedia(self::MEDIA_URL, 'video/mp4', 'Title', '', $notify);

        // The device goes dead between the scheduling and the timer firing.
        $client->blockingResponse = null;

        $escaped = null;
        try {
            $client->runDeferredPlay();
        } catch (\Throwable $error) {
            $escaped = $error;
        }

        // Mutation teeth: stripping the try/catch out of attemptDeferredPlay()
        // lets the RuntimeException escape here — an unhandled worker error in
        // the timer context, which is the exact devices-009 defect.
        $this->assertNull($escaped, 'a deferred play POST error must never escape the timer callback');

        $this->assertCount(1, $logged, 'a failed deferred play POST must be logged at error level');
        $this->assertStringContainsString('deferred media play', $logged[0][0]);
        $this->assertStringContainsString('Failed to connect', (string) $logged[0][1]['error']);

        // Session-failure signal: the consumer flips its session state on this
        // (false, reason) verdict (RokuSession wiring is a separate consumer
        // row; the mechanism is pinned here).
        $this->assertCount(1, $notifications, 'the failure must notify the caller exactly once');
        $this->assertFalse($notifications[0][0]);
        $this->assertStringContainsString('Failed to connect', (string) $notifications[0][1]);
    }

    public function testDeferredPlayFailureWithoutListenerIsStillContainedAndLogged(): void
    {
        $logged = [];
        $logger = $this->createMock(StructuredLogger::class);
        $logger->method('error')->willReturnCallback(
            static function (string|\Stringable $message, array $context = []) use (&$logged): void {
                $logged[] = [(string) $message];
            }
        );

        $client = new RokuEcpClientDeferredPlayDouble($logger);
        $client->playMedia(self::MEDIA_URL, 'video/mp4');

        $client->blockingResponse = null;

        $escaped = null;
        try {
            $client->runDeferredPlay();
        } catch (\Throwable $error) {
            $escaped = $error;
        }

        $this->assertNull($escaped, 'a null listener must not TypeError on the error path');
        $this->assertCount(1, $logged, 'the failure is logged even with no listener attached');
    }

    /**
     * r2 containment pin (review round 1, Major): $onPlayResult is
     * caller-supplied code running inside the Workerman timer callback, so a
     * throwing listener would reintroduce the devices-009 unhandled-worker-
     * error class through this step's own seam. The notification must be
     * contained on BOTH verdict arms, logged at error level, and the listener
     * never re-notified — the exactly-once law holds even when the listener
     * itself fails.
     */
    public function testThrowingPlayResultListenerIsContainedAndLoggedOnBothArms(): void
    {
        $logged = [];
        $logger = $this->createMock(StructuredLogger::class);
        $logger->method('error')->willReturnCallback(
            static function (string|\Stringable $message, array $context = []) use (&$logged): void {
                $logged[] = [(string) $message, $context];
            }
        );

        $seen = [];
        $notify = static function (bool $ok, ?string $reason) use (&$seen): void {
            $seen[] = [$ok, $reason];
            throw new RuntimeException('listener blew up');
        };

        // Both captures are bound by reference: reassigning $logged/$seen
        // between the arms resets them.

        // --- success arm: the POST lands, the listener blows up -----------
        $client = new RokuEcpClientDeferredPlayDouble($logger);
        $client->playMedia(self::MEDIA_URL, 'video/mp4', 'Title', '', $notify);
        $client->blockingResponse = '<html><body>played</body></html>';

        $escaped = null;
        try {
            $client->runDeferredPlay();
        } catch (\Throwable $error) {
            $escaped = $error;
        }

        // Mutation teeth: strip the try/catch around the notification in
        // notifyPlayResult() and this RuntimeException escapes the timer body.
        $this->assertNull($escaped, 'a throwing listener must never escape the timer callback');
        $this->assertSame([[true, null]], $seen, 'verdict reaches the listener exactly once');
        $this->assertCount(1, $logged, 'the throwing listener is logged once on the success arm');
        $this->assertStringContainsString('deferred play result listener failed', $logged[0][0]);
        $this->assertStringContainsString('listener blew up', (string) $logged[0][1]['error']);

        // --- failure arm: POST fails, listener blows up on (false, reason) --
        // Reset the by-reference accumulators; the @var documents their shape
        // for static analysis, which cannot see the closure-side writes past
        // a literal reassignment (same types as the success-arm declarations).
        /** @var list<array{0: string, 1: array<string, mixed>}> $logged */
        $logged = [];
        /** @var list<array{0: bool, 1: string|null}> $seen */
        $seen = [];
        $client = new RokuEcpClientDeferredPlayDouble($logger);
        $client->playMedia(self::MEDIA_URL, 'video/mp4', 'Title', '', $notify);
        $client->blockingResponse = null;

        $escaped = null;
        try {
            $client->runDeferredPlay();
        } catch (\Throwable $error) {
            $escaped = $error;
        }

        $this->assertNull($escaped, 'a throwing listener must not escape on the failure arm either');
        $this->assertCount(1, $seen, 'the (false, reason) verdict reaches the listener exactly once');
        $this->assertFalse($seen[0][0]);
        $this->assertStringContainsString('Failed to connect', (string) $seen[0][1]);
        $this->assertCount(2, $logged, 'the failure arm logs the POST error and the listener error, in order');
        $this->assertStringContainsString('deferred media play POST failed', $logged[0][0]);
        $this->assertStringContainsString('deferred play result listener failed', $logged[1][0]);
    }

    public function testFallbackPathPostsSynchronouslyWithHonestResult(): void
    {
        $client = new RokuEcpClientDeferredPlayDouble();
        $client->timerAvailable = false;
        $client->blockingResponse = '<html><body>played</body></html>';

        $result = $client->playMedia(self::MEDIA_URL, 'video/mp4', 'Title', '');

        $this->assertTrue($result['success']);
        $this->assertSame('<html><body>played</body></html>', $result['response']);
        $this->assertArrayNotHasKey(
            'pending',
            $result,
            'the synchronous path already knows the truth — it must not emit a pending receipt'
        );
        $this->assertCount(2, $client->attempts);
        $this->assertStringEndsWith('/media/play', $client->attempts[1]['url']);
    }

    public function testFallbackPathDeadConnectionThrowsInsteadOfFabricatedReceipt(): void
    {
        $client = new RokuEcpClientDeferredPlayDouble();
        $client->timerAvailable = false;
        $client->blockingResponse = null;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Failed to connect to Roku device');

        $client->playMedia(self::MEDIA_URL, 'video/mp4');
    }

    public function testDefaultScheduleSeamDelegatesToRealWorkermanTimer(): void
    {
        $client = new RokuEcpClientDeferredPlayDouble();
        $client->delegateToRealTimer = true;

        // Anti-vacuity: the production default of scheduleDeferredPlay() must
        // really reach \Workerman\Timer::add(). Outside a Workerman runtime
        // that call refuses with the environment error — proving the seam did
        // not silently no-op the timer this step depends on.
        //
        // The premise is "outside a Workerman runtime", which the randomised
        // order does not guarantee: a sibling test that leaves Timer::$event
        // armed or a Worker registered (the exact leak class
        // WorkermanStaticStateLeakGuardTest exists to police across CHILD
        // processes — within one process the order decides) makes Timer::add()
        // SUCCEED here and the expected throw never happens (observed
        // 2026-12-27 full-suite runs: order-dependent red). Snapshot-and-zero
        // the two statics for the duration of the call, restore in finally —
        // the same reflection idiom PreRouterFastPathsAccessScheduleTest
        // ::resetWorkermanEnvironmentForTest() uses. [PHP 8.5 wave]
        $eventProp = new \ReflectionProperty(\Workerman\Timer::class, 'event');
        $workersProp = new \ReflectionProperty(\Workerman\Worker::class, 'workers');
        $savedEvent = $eventProp->getValue();
        $savedWorkers = $workersProp->getValue();
        $eventProp->setValue(null, null);
        $workersProp->setValue(null, []);

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Timer can only be used in workerman running environment');

            $client->playMedia(self::MEDIA_URL, 'video/mp4');
        } finally {
            $eventProp->setValue(null, $savedEvent);
            $workersProp->setValue(null, $savedWorkers);
        }
    }
}

/**
 * Real-code double of RokuEcpClient for S-server-devices-06: records every
 * blocking transport attempt and captures — without running — the deferred
 * play deferral so each test drives the timer body on demand. Everything else
 * (launch, form assembly, error containment, logging, notification) runs the
 * production code untouched. The blocking fetch seam is the fetchBlocking()
 * override, the same seam preferAsyncHttp()/fetchBlocking() already expose
 * this client to tests.
 */
final class RokuEcpClientDeferredPlayDouble extends RokuEcpClient
{
    /** @var list<array{method: string, url: string, body: string|null}> */
    public array $attempts = [];

    public ?string $blockingResponse = '<html><body>OK</body></html>';

    public bool $timerAvailable = true;

    public bool $delegateToRealTimer = false;

    /** @var array{0: string, 1: callable(bool, string|null): void|null}|null */
    public ?array $scheduled = null;

    public function __construct(?StructuredLogger $logger = null)
    {
        parent::__construct('192.0.2.10', 8060, $logger, 2);
    }

    #[\Override]
    protected function fetchBlocking(string $method, string $url, ?string $body): ?string
    {
        $this->attempts[] = ['method' => $method, 'url' => $url, 'body' => $body];

        return $this->blockingResponse;
    }

    #[\Override]
    protected function hasDeferredPlayTimer(): bool
    {
        return $this->timerAvailable;
    }

    #[\Override]
    protected function scheduleDeferredPlay(string $formData, ?callable $onPlayResult): void
    {
        if ($this->delegateToRealTimer) {
            parent::scheduleDeferredPlay($formData, $onPlayResult);

            return;
        }

        $this->scheduled = [$formData, $onPlayResult];
    }

    /**
     * Run the timer body with the captured deferral — what the one-shot
     * \Workerman\Timer::add() callback invokes in production.
     */
    public function runDeferredPlay(): void
    {
        if ($this->scheduled === null) {
            throw new \LogicException('no deferred play was scheduled before runDeferredPlay()');
        }

        $this->attemptDeferredPlay($this->scheduled[0], $this->scheduled[1]);
    }
}
