<?php

declare(strict_types=1);

namespace Phlix\Tests\Support\AssertionEscape;

use Attribute;

/**
 * S120 (2026-12-16 re-anchor) — pins EXACTLY how many assertions a marked test
 * must perform.
 *
 * ## Why this exists on PHPUnit 12
 *
 * The original S120 runtime guard watched the `PHPUnit\Event\Test\AssertionFailed`
 * event, which PHPUnit 11 removed; 12.x dispatches nothing per-assertion (audited on
 * the installed tree — see the dated notes in {@see EscapeCollector}). The one honest
 * per-test channel that survived is `Test\Finished::numberOfAssertionsPerformed()`.
 * A raw count cannot see an assertion that FAILED and was swallowed (failed assertions
 * increment it too), so it cannot replicate the old detector. What it CAN do — and
 * what this attribute implements — is pin the count: a marked adoption test is
 * contractually N assertions; if an assertion is deleted, skipped by an early return,
 * or swallowed by production (the count stops at call entry only for the first two;
 * for swallowed-later ones the prober arm decides), the run drops below N and the
 * guard names the drift in the S120 report family, which
 * `scripts/assertion-escape-check.php` already turns into a CI exit.
 *
 * ## Contract rules
 *
 *  - `count` is the EXACT number of assertions the method performs per execution
 *    (`expectException` registration counts as one — measure, never hand-compute).
 *  - Measure with the ledger: `PHLIX_S120_LEDGER=1 ./vendor/bin/phpunit <file>`, then
 *    read `.phpunit-assertion-census-ledger.json` — pinning from measurement is the
 *    house law, arithmetic from reading the file is guesswork.
 *  - Data-provider methods are NOT markable: the pin would bind every dataset row to
 *    one count. `tests/Unit/Support/AssertionCensusGuardTest` enforces this.
 *  - Every marker is registered in the census pinned inside
 *    {@see \Phlix\Tests\Unit\Support\AssertionCensusGuardTest} — deleting or editing a
 *    marker without moving the pin reddens the suite exactly like the old silent
 *    `<bootstrap>` deletion did.
 *
 * The guard mechanism (collector, report path, S457 chunk family, CI step) is
 * unchanged from the original S120 design; only the SIGNAL source moved from the
 * removed event to this pinned ledger.
 */
#[Attribute(Attribute::TARGET_METHOD)]
final class AssertedContract
{
    public function __construct(public readonly int $count)
    {
    }
}
