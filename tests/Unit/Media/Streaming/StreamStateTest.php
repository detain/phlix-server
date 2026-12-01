<?php

namespace Phlix\Tests\Unit\Media\Streaming;

use PHPUnit\Framework\TestCase;
use Phlix\Media\Streaming\StreamState;
use ReflectionProperty;

class StreamStateTest extends TestCase
{
    public function testCanCreateStreamState(): void
    {
        $state = new StreamState();
        $this->assertInstanceOf(StreamState::class, $state);
        $this->assertEquals('stopped', $state->status);
    }

    public function testPlayChangesStatus(): void
    {
        $state = new StreamState();
        $state->play();
        $this->assertEquals('playing', $state->status);
    }

    public function testPauseChangesStatus(): void
    {
        $state = new StreamState();
        $state->play();
        $state->pause();
        $this->assertEquals('paused', $state->status);
    }

    public function testSeekClampsPosition(): void
    {
        $state = new StreamState();
        $state->durationTicks = 100000000;

        $state->seek(50000000);
        $this->assertEquals(50000000, $state->positionTicks);

        // Test clamping at boundaries
        $state->seek(-10000000);
        $this->assertEquals(0, $state->positionTicks);

        $state->seek(200000000);
        $this->assertEquals(100000000, $state->positionTicks);
    }

    public function testToArray(): void
    {
        $state = new StreamState();
        $state->id = 'test-id';
        $state->mediaItemId = 'media-1';

        $arr = $state->toArray();
        $this->assertEquals('test-id', $arr['id']);
        $this->assertEquals('media-1', $arr['media_item_id']);
    }

    /**
     * Regression pin for phlix-server-stream-014: the playback interval must be
     * measured on the monotonic clock, never the wall clock. A backward NTP
     * step (or a DST flip) during a pause used to land directly on the
     * pause-duration subtraction in play(), warping startedAt by the size of
     * the step. hrtime(true) has no wall-clock surface to step, so the class
     * now reads only the monotonic counter — these two pins hold that line.
     */
    public function test_started_at_and_pause_stamps_are_the_monotonic_clock(): void
    {
        $before = hrtime(true);
        $state = new StreamState();
        $after = hrtime(true);

        // startedAt is an int ns stamp taken from the same monotonic counter,
        // bracketed by two hrtime samples around construction. The declared
        // property type is pinned by reflection (a float/microtime revival is
        // a type-level regression this catches); a wall-clock epoch value —
        // seconds ~1.7e9, or epoch µs ~1.7e15 — cannot land inside a bracket
        // this narrow: epoch-µs would numerically collide with hrtime-ns only
        // at ~20.5 days of uptime, and epoch-seconds only at ~1.7 seconds —
        // neither is a state a test run can be in.
        self::assertSame(
            'int',
            (string) (new ReflectionProperty(StreamState::class, 'startedAt'))->getType(),
            'startedAt must stay an int monotonic ns stamp, never a float wall-clock value',
        );
        self::assertGreaterThanOrEqual($before, $state->startedAt);
        self::assertLessThanOrEqual($after, $state->startedAt);

        $state->play();
        $pauseBefore = hrtime(true);
        $state->pause();
        $pauseAfter = hrtime(true);

        self::assertSame(
            '?int',
            (string) (new ReflectionProperty(StreamState::class, 'pausedAt'))->getType(),
            'pausedAt must stay an int monotonic ns stamp, never a float wall-clock value',
        );
        self::assertGreaterThanOrEqual($pauseBefore, $state->pausedAt);
        self::assertLessThanOrEqual($pauseAfter, $state->pausedAt);
    }

    public function test_resume_charges_the_pause_span_exactly_once_in_monotonic_time(): void
    {
        $state = new StreamState();
        $state->play();
        $state->pause();

        // Simulate a pause span without waiting: the charge is a pure
        // hrtime-domain subtraction, so rewinding the stamp by 5 s must shift
        // startedAt forward by exactly that span on resume. The wall clock is
        // never consulted — there is no seam for it to leak in.
        $state->pausedAt -= 5_000_000_000;

        $anchorBefore = $state->startedAt;
        $state->play();

        $charge = $state->startedAt - $anchorBefore;
        self::assertGreaterThanOrEqual(5_000_000_000, $charge, 'the paused span must be excluded from playback time');
        self::assertLessThan(6_000_000_000, $charge, 'the span must be charged once, not compounded');
        self::assertNull($state->pausedAt);

        // A second play() with nothing paused moves the anchor by zero.
        $settled = $state->startedAt;
        $state->play();
        self::assertSame($settled, $state->startedAt);
    }
}
