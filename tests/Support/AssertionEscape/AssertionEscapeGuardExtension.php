<?php

declare(strict_types=1);

namespace Phlix\Tests\Support\AssertionEscape;

use PHPUnit\Event\Code\TestMethod;
use PHPUnit\Event\Test\Errored;
use PHPUnit\Event\Test\ErroredSubscriber;
use PHPUnit\Event\Test\Failed;
use PHPUnit\Event\Test\FailedSubscriber;
use PHPUnit\Event\Test\Finished;
use PHPUnit\Event\Test\FinishedSubscriber;
use PHPUnit\Event\Test\Prepared;
use PHPUnit\Event\Test\PreparedSubscriber;
use PHPUnit\Event\Test\Skipped;
use PHPUnit\Event\Test\SkippedSubscriber;
use PHPUnit\Event\TestRunner\ExecutionFinished;
use PHPUnit\Event\TestRunner\ExecutionFinishedSubscriber;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;
use ReflectionMethod;

/**
 * S120 — the mechanical guard against adoption tests whose assertion contract drifts.
 *
 * Registered from `phpunit.xml`. It resolves each {@see AssertedContract} marker as the
 * test is prepared and compares the pinned count against
 * `Test\Finished::numberOfAssertionsPerformed()`; any marked test that performed a
 * different number of assertions is written to `.phpunit-assertion-escapes.json` and
 * printed to STDERR. See {@see EscapeCollector} for the defect class, the mechanism's
 * exactness argument, and the blind spots that remain the prober's job.
 *
 * ## Why a report file and not a throw
 *
 * PHPUnit's `DirectDispatcher::dispatch()`
 * (`vendor/phpunit/phpunit/src/Event/Dispatcher/DirectDispatcher.php`, read at 10.5.64)
 * catches every `Throwable` a subscriber raises and demotes it to a PHPUnit warning.
 * `scripts/assertion-escape-check.php` reads the report file and is what turns a
 * violation into a NAMED non-zero exit for CI.
 *
 * ⚠ CORRECTED 2026-08-02 (S120 AC audit). This docblock used to add that the demoted
 * warning "changes the exit code only under `failOnPhpunitWarning`", which this repo
 * "does NOT set, so a subscriber cannot change the exit code". Both halves of that
 * inference are unsound: `failOnPhpunitWarning` **defaults to `true`**
 * (`vendor/phpunit/phpunit/phpunit.xsd:184`, and
 * `.../TextUI/Configuration/Xml/Loader.php:833` passes `true` as the default), so an
 * unset attribute is an ENABLED one. Verified by execution: a subscriber that throws
 * makes an otherwise-green run exit 1 with `PHPUnit Warnings: 1`. Keeping the check in
 * a separate script is still the right call — it names the failure instead of leaving a
 * bare warning in the tail — but it is a legibility argument, not a necessity one.
 *
 * ## Why the mechanism changed on 2026-12-16 (owner-funded re-anchor)
 *
 * The 10.5 design watched the `Test\AssertionFailed` event. PHPUnit 11 removed it;
 * 12.5.50 dispatches nothing per-assertion (audited against the installed tree). The
 * interim shipped in `ce138cb9` kept the wiring but the runtime half was structurally
 * blind — documented, not hidden. The owner ruling (dep-wave additions, 2026-12-16)
 * funded the redesign onto the one channel that survived: the finished-test assertion
 * COUNT, made load-bearing by per-test pins (`#[AssertedContract(count: N)]`, measured
 * in ledger mode, registered in the census that
 * `tests/Unit/Support/AssertionCensusGuardTest` pins). The report path, the S457
 * per-chunk family, the check script and every CI step are UNCHANGED — the report now
 * carries count-drift violations instead of event-detected swallows, and the prober
 * keeps deciding the swallow-class sites the count cannot see.
 *
 * The wiring is pinned by `tests/Unit/Support/AssertionEscapeGuardWiringTest.php`
 * (registration + check-script paths + CI step), the marker census and the anti-
 * neutering source pins by `tests/Unit/Support/AssertionCensusGuardTest.php`, because
 * deleting the `<bootstrap>` line that registers THIS class from `phpunit.xml` used to
 * be entirely silent: no report, no warning, check script exit 0.
 */
final class AssertionEscapeGuardExtension implements Extension
{
    public const REPORT_FILE = '.phpunit-assertion-escapes.json';

    /** Dev/blessing aid: full per-test performed/declared census at the repo root. */
    public const LEDGER_FILE = '.phpunit-assertion-census-ledger.json';

    /**
     * Env var paraunit exports into every child (md5 of the chunk's test files).
     * Referenced by literal name on purpose: PHPUnit bootstraps extensions before
     * any dev-dependency autoload is reachable from here.
     */
    private const PARALLEL_ID_ENV = 'PARAUNIT_PROCESS_UNIQUE_ID';

    /** Ledger mode switch — set to any non-empty value to write LEDGER_FILE. */
    private const LEDGER_ENV = 'PHLIX_S120_LEDGER';

    /**
     * S457 — per-process report path.
     *
     * Serial runs keep the fixed `.phpunit-assertion-escapes.json` (every existing
     * pin of it stays true). Parallel children share the repo root as CWD, and each
     * child's ExecutionFinished handler would overwrite the previous child's report —
     * the LAST worker to finish alone decides whether a drift anywhere else in the
     * run is visible. With a chunk id set, the report is written to
     * `.phpunit-assertion-escapes.<id>.json`; scripts/assertion-escape-check.php
     * GLOBS the family and aggregates.
     */
    public static function reportPath(): string
    {
        $chunkId = getenv(self::PARALLEL_ID_ENV);
        $fileName = is_string($chunkId) && $chunkId !== ''
            ? substr(self::REPORT_FILE, 0, -strlen('.json')) . '.' . $chunkId . '.json'
            : self::REPORT_FILE;

        return dirname(__DIR__, 3) . '/' . $fileName;
    }

    #[\Override]
    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $collector = new EscapeCollector();
        $reportPath = self::reportPath();
        $ledgerPath = dirname(__DIR__, 3) . '/' . self::LEDGER_FILE;
        $ledgerMode = getenv(self::LEDGER_ENV) !== false
            && getenv(self::LEDGER_ENV) !== '';

        if (is_file($reportPath)) {
            @unlink($reportPath);
        }

        $facade->registerSubscribers(
            new class ($collector) implements PreparedSubscriber {
                public function __construct(private readonly EscapeCollector $collector)
                {
                }

                #[\Override]
                public function notify(Prepared $event): void
                {
                    $this->collector->prepare($event->test()->id(), self::declaredFor($event->test()));
                }

                /**
                 * Resolve the marker attribute on the prepared method. Anything that
                 * is not a plain, reflectable, marked test method counts as UNMARKED
                 * (null) — the guard constrains only what opted in, and resolution
                 * errors must never be able to silence an already-marked test's
                 * checking by accident... they can, in fact, by leaving it unmarked
                 * for this run: the census test pins markers file-side every run, so
                 * the window cannot outlive one suite pass.
                 */
                private static function declaredFor(\PHPUnit\Event\Code\Test $test): ?int
                {
                    if (!$test instanceof TestMethod) {
                        return null;
                    }

                    try {
                        $attributes = (new ReflectionMethod($test->className(), $test->methodName()))
                            ->getAttributes(AssertedContract::class);
                    } catch (\Throwable) {
                        return null;
                    }

                    if ($attributes === []) {
                        return null;
                    }

                    try {
                        $instance = $attributes[0]->newInstance();
                    } catch (\Throwable) {
                        return null;
                    }

                    return $instance->count;
                }
            },
            new class ($collector) implements FailedSubscriber {
                public function __construct(private readonly EscapeCollector $collector)
                {
                }

                #[\Override]
                public function notify(Failed $event): void
                {
                    $this->collector->outcome('failed');
                }
            },
            new class ($collector) implements ErroredSubscriber {
                public function __construct(private readonly EscapeCollector $collector)
                {
                }

                #[\Override]
                public function notify(Errored $event): void
                {
                    $this->collector->outcome('errored');
                }
            },
            new class ($collector) implements SkippedSubscriber {
                public function __construct(private readonly EscapeCollector $collector)
                {
                }

                #[\Override]
                public function notify(Skipped $event): void
                {
                    $this->collector->outcome('skipped');
                }
            },
            new class ($collector) implements FinishedSubscriber {
                public function __construct(private readonly EscapeCollector $collector)
                {
                }

                #[\Override]
                public function notify(Finished $event): void
                {
                    $this->collector->finish($event->numberOfAssertionsPerformed());
                }
            },
            new class ($collector, $reportPath, $ledgerPath, $ledgerMode) implements ExecutionFinishedSubscriber {
                public function __construct(
                    private readonly EscapeCollector $collector,
                    private readonly string $reportPath,
                    private readonly string $ledgerPath,
                    private readonly bool $ledgerMode,
                ) {
                }

                #[\Override]
                public function notify(ExecutionFinished $event): void
                {
                    if ($this->ledgerMode) {
                        file_put_contents(
                            $this->ledgerPath,
                            json_encode($this->collector->ledger(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"
                        );
                    }

                    $violations = $this->collector->violations();

                    if ($violations === []) {
                        return;
                    }

                    file_put_contents(
                        $this->reportPath,
                        json_encode($violations, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"
                    );

                    $out = "\nS120 ASSERTION-CENSUS GUARD — " . count($violations)
                        . " marked test(s) performed a different number of assertions than"
                        . " their #[AssertedContract] pins (a swallowed, deleted or short-circuited"
                        . " adoption assertion):\n";

                    foreach ($violations as $v) {
                        $out .= sprintf("  %s\n    outcome=%s  %s\n", $v['test'], $v['outcome'], $v['kind']);

                        foreach ($v['failures'] as $message) {
                            $first = strtok($message, "\n");
                            $out .= '      · ' . ($first === false ? '' : $first) . "\n";
                        }
                    }

                    $out .= '  Report: ' . $this->reportPath . "\n";
                    $out .= "  Remedy: re-measure in ledger mode (PHLIX_S120_LEDGER=1) and move"
                        . " the contract AND the AssertionCensusGuardTest pin in the same commit,"
                        . " or restore the assertion the contract counts.\n";

                    fwrite(STDERR, $out);
                }
            },
        );
    }
}
