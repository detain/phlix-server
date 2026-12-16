<?php

declare(strict_types=1);

namespace Phlix\Tests\Support\AssertionEscape;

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

/**
 * S120 — the mechanical guard against assertions that fail without failing their test.
 *
 * Registered from `phpunit.xml`. It subscribes to PHPUnit's own assertion and outcome
 * events and reports any test where an assertion failure did not become the outcome —
 * see {@see EscapeCollector} for the mechanism, the exactness argument, the failure
 * paths that emit no event, and the one known false-positive class.
 *
 * On a run with violations it writes `.phpunit-assertion-escapes.json` at the repo root
 * and prints a block to STDERR. It deliberately does NOT try to fail the run from
 * inside the event system: `DirectDispatcher::dispatch()`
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
 * The wiring is pinned by `tests/Unit/Support/AssertionEscapeGuardWiringTest.php`,
 * because deleting the `<bootstrap>` line that registers THIS class from `phpunit.xml`
 * used to be entirely silent: no report, no warning, check script exit 0.
 *
 * ⚠ 2026-12-16 (PHPUnit 12.5.50 upgrade, dep-wave). The `PHPUnit\Event\Test\AssertionFailed`
 * event this half was built on was REMOVED upstream in PHPUnit 11; at 12.5.50 the whole
 * event system carries no assertion-level event or subscriber at all (audited against the
 * installed tree: the full Events/Test subscriber census contains none, and
 * `Assert::assertThat()` is a bare `self::$count += ...; $constraint->evaluate(...)` with
 * no emitter). The outcome subscriptions kept here (Prepared/Failed/Errored/Skipped/
 * Finished/ExecutionFinished) still exist at identical FQCNs, so the registration, the
 * report path and the check script stay wired — but with the one input source gone,
 * `EscapeCollector::assertionFailed()` has no caller and this runtime half is STRUCTURALLY
 * BLIND to new escapes. The mutation prober (`assertion-escape-probe` job, outcome-based,
 * unaffected by the removal) is the only armed S120 limb on 12.x. The wiring is kept
 * deliberately, pending the owner ruling on retire-vs-restore recorded in the 2026-12-16
 * dep-wave lane report: restoring the event upstream, or a ruling to retire this half, each
 * re-arms or removes exactly what is here — deleting it silently while blind would repeat
 * the very failure mode the wiring test exists to punish.
 */
final class AssertionEscapeGuardExtension implements Extension
{
    public const REPORT_FILE = '.phpunit-assertion-escapes.json';

    /**
     * Env var paraunit exports into every child (md5 of the chunk's test files).
     * Referenced by literal name on purpose: PHPUnit bootstraps extensions before
     * any dev-dependency autoload is reachable from here.
     */
    private const PARALLEL_ID_ENV = 'PARAUNIT_PROCESS_UNIQUE_ID';

    /**
     * S457 — per-process report path.
     *
     * Serial runs keep the fixed `.phpunit-assertion-escapes.json` (every existing
     * pin of it stays true). Parallel children share the repo root as CWD, and each
     * child's ExecutionFinished handler would overwrite the previous child's report —
     * the LAST worker to finish alone decides whether an escape anywhere else in the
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
                    $this->collector->testPrepared($event->test()->id());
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
                    $this->collector->testFinished();
                }
            },
            new class ($collector, $reportPath) implements ExecutionFinishedSubscriber {
                public function __construct(
                    private readonly EscapeCollector $collector,
                    private readonly string $reportPath,
                ) {
                }

                #[\Override]
                public function notify(ExecutionFinished $event): void
                {
                    $violations = $this->collector->violations();

                    if ($violations === []) {
                        return;
                    }

                    file_put_contents(
                        $this->reportPath,
                        json_encode($violations, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"
                    );

                    $out = "\nS120 ASSERTION-ESCAPE GUARD — " . count($violations)
                        . " test(s) had an assertion failure that did not decide the outcome:\n";

                    foreach ($violations as $v) {
                        $out .= sprintf("  %s\n    outcome=%s  %s\n", $v['test'], $v['outcome'], $v['kind']);

                        foreach ($v['failures'] as $message) {
                            $first = strtok($message, "\n");
                            $out .= '      · ' . ($first === false ? '' : $first) . "\n";
                        }
                    }

                    $out .= '  Report: ' . $this->reportPath . "\n";

                    fwrite(STDERR, $out);
                }
            },
        );
    }
}
