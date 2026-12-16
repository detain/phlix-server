<?php

/**
 * Phlix media server component: Casting tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Casting;

use PHPUnit\Framework\TestCase;
use Phlix\Casting\CastPollBudget;

/**
 * [S-server-devices-05] The per-worker admission cap for cast state polls.
 *
 * N sessions x one blocking LAN fetch each, all on the same 5 s cadence, is
 * the stacking stall the budget exists to bound: at most
 * CastPollBudget::MAX_ACTIVE_POLLS polls may be in flight per worker, and an
 * over-cap tick SKIPS without charging a poll strike.
 */
final class CastPollBudgetTest extends TestCase
{
    #[\Override]
    protected function setUp(): void
    {
        CastPollBudget::reset();
    }

    #[\Override]
    protected function tearDown(): void
    {
        CastPollBudget::reset();

        parent::tearDown();
    }

    public function testTheBudgetAdmitsUpToTheCapAndRefusesBeyondIt(): void
    {
        for ($i = 0; $i < CastPollBudget::MAX_ACTIVE_POLLS; $i++) {
            $this->assertTrue(
                CastPollBudget::tryBegin(),
                sprintf('admission %d of %d must be granted', $i + 1, CastPollBudget::MAX_ACTIVE_POLLS)
            );
        }

        $this->assertSame(CastPollBudget::MAX_ACTIVE_POLLS, CastPollBudget::inFlight());
        $this->assertFalse(CastPollBudget::tryBegin(), 'the tick past the cap must be refused');
        $this->assertSame(
            CastPollBudget::MAX_ACTIVE_POLLS,
            CastPollBudget::inFlight(),
            'a refused admission must not consume a slot'
        );
    }

    public function testEndReleasesASlotForTheNextTick(): void
    {
        $this->assertTrue(CastPollBudget::tryBegin());
        CastPollBudget::end();

        $this->assertSame(0, CastPollBudget::inFlight());
        $this->assertTrue(CastPollBudget::tryBegin());
    }

    public function testStrayEndNeverDipsBelowZero(): void
    {
        CastPollBudget::end();

        $this->assertSame(0, CastPollBudget::inFlight());
    }

    public function testTheCapIsANonZeroDocumentedCeiling(): void
    {
        // The register cites the cap as the concurrency bound; a flip to 0
        // would silently disable every poll, so pin it above zero.
        $this->assertGreaterThan(0, CastPollBudget::MAX_ACTIVE_POLLS);

        // [S-server-devices-05 r2] The register's Exception 19 'Bound' row
        // names CastPollBudget::MAX_ACTIVE_POLLS = 4 as the shipped value;
        // this pin keeps the doc and the code from drifting apart.
        $this->assertSame(4, CastPollBudget::MAX_ACTIVE_POLLS);
    }
}
