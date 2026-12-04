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
 */
final class FakeClockLiveTvManager extends LiveTvManager
{
    public int $now = 0;

    protected function unixTime(): int
    {
        return $this->now;
    }
}
