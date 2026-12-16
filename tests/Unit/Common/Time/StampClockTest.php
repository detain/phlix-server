<?php

/**
 * This file is part of the phlix-media server.
 * Testing the StampClock — the single PHP-side mint for DATETIME column stamps.
 *
 * (c) 2026 Joe Huss <diveos@hotmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Common\Time;

use DateTimeImmutable;
use DateTimeZone;
use Phlix\Common\Time\StampClock;
use PHPUnit\Framework\TestCase;

/**
 * S-server-plugins-25 (finding phlix-server-plugins-045) — the helper behind
 * the php-minted timestamp family (plugins.installed_at,
 * plugin_settings.updated_at, theme_media.scanned_at) must mint on ONE axis:
 * the same UTC axis the MySQL NOW()/NOW(6) columns already use. Before this
 * file's subject existed, those three columns were stamped with
 * `new DateTimeImmutable('now')` — i.e. the HOST clock's wall calendar — which
 * is how the two clock sides drifted apart on any box whose default timezone
 * is not UTC (this dev box: America/New_York; CI: UTC — the split only showed
 * up on hosts). These tests pin the grammar, the axis, and the host-TZ
 * invariance directly.
 *
 * @see StampClock
 * @see ClockSourceGuardTest for the per-table-family written-path law
 */
final class StampClockTest extends TestCase
{
    private string $originalTimeZone;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->originalTimeZone = date_default_timezone_get();
    }

    #[\Override]
    protected function tearDown(): void
    {
        date_default_timezone_set($this->originalTimeZone);
        parent::tearDown();
    }

    public function testTheStampGrammarIsTheNaiveDatetimeColumnGrammar(): void
    {
        $this->assertSame('Y-m-d H:i:s', StampClock::FORMAT);
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
            StampClock::stamp(),
            'the mint must be byte-shaped for a DATETIME (no fractional, no offset)',
        );
    }

    public function testTheNowMintIsExplicitUtcNeverTheHostClock(): void
    {
        $now = StampClock::now();

        $this->assertSame('UTC', $now->getTimezone()->getName());
        $this->assertEqualsWithDelta(
            time(),
            $now->getTimestamp(),
            2.0,
            'now() must be the real current instant, just on the UTC axis',
        );

        // The whole point: a host-TZ swap must not move the mint's instant or
        // put the mint on the host's wall axis. Under a forced non-UTC host
        // zone the naive `new DateTimeImmutable('now')` (the -045 shape) and
        // the helper agree on the instant but disagree on the stored digits —
        // the helper alone lands on the DB-clock (UTC) axis.
        date_default_timezone_set('Asia/Tokyo');

        $naiveNow = new DateTimeImmutable('now');
        $after = StampClock::now();
        $this->assertSame('UTC', $after->getTimezone()->getName());
        $this->assertEqualsWithDelta($naiveNow->getTimestamp(), $after->getTimestamp(), 2.0);
        $this->assertNotSame(
            $naiveNow->format(StampClock::FORMAT),
            $after->format(StampClock::FORMAT),
            'on a non-UTC host the naive mint must NOT be adopted (this is the -045 bug)',
        );
    }

    public function testAPassedInInstantIsNormalizedOntoTheUtcAxis(): void
    {
        // Same instant, expressed through an explicit non-UTC zone: the stamp
        // is the instant's UTC wall time, not its host/zone wall time.
        $instant = new DateTimeImmutable('2026-01-15 05:00:00', new DateTimeZone('America/New_York'));

        $this->assertSame('2026-01-15 10:00:00', StampClock::stamp($instant));
    }

    public function testTheStampOfAFixedInstantIsHostTimeZoneInvariant(): void
    {
        $utcInstant = new DateTimeImmutable('2026-06-15 12:00:00', new DateTimeZone('UTC'));

        date_default_timezone_set('America/New_York');
        $eastern = StampClock::stamp($utcInstant);

        date_default_timezone_set('Asia/Tokyo');
        $western = StampClock::stamp($utcInstant);

        $this->assertSame('2026-06-15 12:00:00', $eastern);
        $this->assertSame('2026-06-15 12:00:00', $western);
    }

    public function testTheClockIsAMintNotAnObject(): void
    {
        $reflection = new \ReflectionClass(StampClock::class);

        $this->assertTrue($reflection->isFinal());
        $constructor = $reflection->getConstructor();
        $this->assertNotNull($constructor);
        $this->assertTrue($constructor->isPrivate(), 'the helper is static-only; no state to hold');
    }
}
