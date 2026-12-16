<?php

/**
 * Phlix media server component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\LiveTv;

use Phlix\LiveTv\LiveTvManager;

/**
 * Fake-clock LiveTvManager for the phlix-server-stream-015 probe auto-release
 * pins (LiveTvManagerTest): drives the unixTime() seam directly instead of
 * waiting on wall-clock time (ComskipRunner::monotonicNanos precedent).
 * Created NEW as its own file so the subclass can exist without tripping the
 * PSR-1 MultipleClasses constraint (no prior in-suite class was relocated —
 * forward correction to the carrier commit's "moved" wording, review r1).
 */
final class FakeClockLiveTvManager extends LiveTvManager
{
    public int $now = 0;

    #[\Override]
    protected function unixTime(): int
    {
        return $this->now;
    }
}
