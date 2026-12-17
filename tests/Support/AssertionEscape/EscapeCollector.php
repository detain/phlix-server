<?php

declare(strict_types=1);

namespace Phlix\Tests\Support\AssertionEscape;

/**
 * S120 — records a marked adoption test that performed a different number of
 * assertions than its {@see AssertedContract} pins.
 *
 * ## The defect class this exists to catch
 *
 * PHPUnit's `ExpectationFailedException` extends `AssertionFailedError` extends
 * `PHPUnit\Framework\Exception` extends `RuntimeException` extends `Exception`
 * (verified by executing `class_parents(ExpectationFailedException::class)` — see the
 * S120 worklog). So an assertion that runs inside a callback which production invokes
 * inside a `try` is caught by whichever of `catch (\Throwable)`, `catch (\Exception)`
 * or `catch (\RuntimeException)` that `try` carries, and never reaches PHPUnit's
 * outcome. A `return` inside a `finally` discards the in-flight exception too, with no
 * `catch` anywhere — so "grep for the two catch types" is NOT a sound way to find these
 * (all four shapes were planted and confirmed swallowed on 2026-08-02). Two observed
 * forms:
 *
 *  - the catch is in the test's OWN body → the test goes fully **GREEN** while the
 *    assertion said `false`. Silently vacuous.
 *  - the catch is in production code → the test still goes RED, but on some *later*
 *    assertion, with a misleading diff instead of the named message that was written
 *    to explain the failure.
 *
 * ## Mechanism — 2026-12-16 re-anchor (PHPUnit 12.5.50)
 *
 * ORIGINAL (10.5, kept here as history because the reasoning still describes the
 * terrain): `Assert::assertThat()` emitted
 * `PHPUnit\Event\Test\AssertionFailed` from a `finally` BEFORE the exception
 * propagated, so comparing "assertion failures emitted" against "did a failure decide
 * the outcome" saw every swallowed assertion exactly, at the cost of one integer
 * increment. That event was REMOVED upstream in PHPUnit 11; 12.5.50 dispatches nothing
 * per-assertion (audited against the installed tree: no assertion-level event or
 * subscriber exists, and `Assert::assertThat()` is a bare
 * `self::$count += ...; $constraint->evaluate(...)` with no emitter). The event-based
 * detector is structurally dead on 12.x — the interim `⚠ 2026-12-16` note kept this
 * class wired-but-blind pending the owner ruling; the ruling arrived with the dep-wave
 * additions and this revision implements it.
 *
 * CURRENT: the one per-test channel that survived is
 * `Test\Finished::numberOfAssertionsPerformed()`. A raw count cannot distinguish a
 * PASSED from a FAILED assertion (both increment), so it does not replicate the old
 * detector. It does something stronger in kind for ADOPTION tests: each marked test
 * pins its exact assertion count, and any drift — a deleted assertion, a swallowed one
 * that never re-fires, an early `return` that skips assertions, a mock expectation
 * quietly dropped — lands on a number different from the pin, is named in the report
 * file the CI check script already consumes, and reddens the run. The count is
 * MEASURED via the extension's ledger mode (`PHLIX_S120_LEDGER=1`), never hand-
 * computed — pinning from measurement is the house law.
 *
 * WHAT THIS DOES NOT REPLACE, stated plainly: an un-marked test with a swallowed
 * assertion still needs the mutation prober (`scripts/assertion-escape-audit.php
 * --probe`, outcome-based, unaffected by the event removal) to be seen — that stays
 * the armed census for EVERY closure-assertion site, and its site count is itself
 * pinned by `tests/Unit/Support/AssertionCensusGuardTest`. The ledger's coverage grows
 * marker-by-marker; the prober's does not (it enumerates automatically). Both halves
 * are additive, neither replaces the other — the same law the 10.5-era design stated.
 *
 * ## Known blind spots — carried forward where they still apply
 *
 *  1-3 (from the 10.5 ledger, still true of the PROBER's domain, restated honestly for
 *     this one): `Assert::fail()`, mock parameter/invocation rules, and
 *     `markTestSkipped()`/`markTestIncomplete()` raise without the (now nonexistent)
 *     `AssertionFailed` event. Under the CURRENT design they are blind spots only if a
 *     marked test's DRIFT happens invisibly: e.g. a swallowed `Assert::fail()` inside a
 *     marked test keeps the performed count unchanged, so the mismatch never fires and
 *     the prober decides that shape (it is one of the 93 enumerated sites whenever it
 *     lives in a closure). Mock-rule drift DOES move the count in the ways that matter:
 *     a dropped expectation stops counting at verify time and reddens the pin.
 *  4. THE OLD BUDGET IS GONE: the 10.5 design's `FAILED_OUTCOME_BUDGET = 1` heuristic
 *     (and its documented escape — a test failing through a non-event path absorbed one
 *     real swallow) was a property of the event detector. The ledger has no budget: the
 *     expected number is pinned per test, so the budget-class blind spot cannot exist.
 *     The historical evidence entry stays:
 *     `tests/Unit/Playlists/SmartPlaylistRefreshSubscriberTest::test_drain_tick_refreshes_the_linked_smart_collections`
 *     escaped the budget design between S120 shipping and 2026-08-02; `--probe` decides
 *     it correctly (`DEGRADED`, exit 1, verified 2026-08-02).
 *
 * ## Known false-positive class — and why there is deliberately no opt-out
 *
 * Unchanged from 2026-08-02, restated for the ledger: a test that DELIBERATELY catches
 * its own assertion failure (the normal way to test a custom assertion helper) would,
 * if marked, pin a count that includes the caught assertion — and the ledger compares
 * totals, so the self-swallow shape is INVISIBLE to the count channel exactly as it was
 * to the event channel, and `--probe` deliberately excludes it too (a green test whose
 * tripwire is caught by its own `catch (AssertionFailedError)` cannot be decided by
 * mutation either). Marking such a test is permitted and useless; do not mark it.
 * No suppression mechanism and no allow-list exists here either: a census the guarded
 * party can quietly resize is not a census.
 *
 * Remedies when a legitimate behavior change moves a marked count, in order:
 *
 *  1. Re-measure in ledger mode and update BOTH the attribute and the pin in
 *     `AssertionCensusGuardTest` in the same commit — the point is a deliberate,
 *     visible double-move, not inertia.
 *  2. If the change shrinks the assertions, prefer adding the missing assertion back
 *     (the count IS the adoption contract).
 *  3. Un-marking entirely is allowed but must update the census pin in the same commit —
 *     silently deleting a marker is the exact mutation this file's history says was the
 *     only un-punished escape, and the new census test exists because the old design
 *     could not see a removed marker.
 */
final class EscapeCollector
{
    private string $currentTest = '';

    private ?int $currentDeclared = null;

    private string $currentOutcome = 'passed';

    /** @var list<array{test: string, kind: string, failures: list<string>, outcome: string}> */
    private array $violations = [];

    /** @var list<array{id: string, performed: int, declared: int|null}> */
    private array $ledger = [];

    /**
     * Called from the Prepared subscriber with the marker's count resolved from the
     * test method's attribute (null = unmarked; the test is unconstrained).
     */
    public function prepare(string $testId, ?int $declared): void
    {
        $this->currentTest = $testId;
        $this->currentDeclared = $declared;
        $this->currentOutcome = 'passed';
    }

    public function outcome(string $outcome): void
    {
        $this->currentOutcome = $outcome;
    }

    public function finish(int $performed): void
    {
        $this->ledger[] = [
            'id' => $this->currentTest,
            'performed' => $performed,
            'declared' => $this->currentDeclared,
        ];

        if ($this->currentDeclared !== null && $performed !== $this->currentDeclared) {
            $this->violations[] = [
                'test' => $this->currentTest,
                'kind' => 'ASSERTION-COUNT-MISMATCH (the contract declares ' . $this->currentDeclared
                    . ', the run performed ' . $performed . ')',
                'outcome' => $this->currentOutcome,
                'failures' => [
                    'AssertedContract(count: ' . $this->currentDeclared . ')'
                        . ' vs numberOfAssertionsPerformed: ' . $performed,
                ],
            ];
        }

        $this->currentTest = '';
        $this->currentDeclared = null;
        $this->currentOutcome = 'passed';
    }

    /**
     * @return list<array{test: string, kind: string, failures: list<string>, outcome: string}>
     */
    public function violations(): array
    {
        return $this->violations;
    }

    /**
     * Ledger mode only: the full per-test performed/declared census, used to MEASURE
     * the number an `#[AssertedContract]` will pin (and to audit drift when a pin and
     * the corpus disagree).
     *
     * @return list<array{id: string, performed: int, declared: int|null}>
     */
    public function ledger(): array
    {
        return $this->ledger;
    }
}
