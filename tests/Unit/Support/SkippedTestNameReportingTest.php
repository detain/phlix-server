<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Support;

use DOMDocument;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * S345 — a skip set must be comparable BY NAME, not by count.
 *
 * ## What was actually wrong, measured rather than asserted
 *
 * `phpunit.xml` displayed details for deprecations, warnings and errors, and NOT for
 * skipped tests, and no workflow passed the CLI flag either. So the only thing any run
 * of this suite published about its skips was the number in
 * `Tests: N, ..., Skipped: M.`. Measured on master run `32027697809`
 * (head `e5099b88`): the log says `Skipped: 3` and contains ZERO
 * `There were N skipped tests:` sections.
 *
 * A count cannot distinguish the three things that move it —
 *
 *   1. a test STARTED skipping (a real regression),
 *   2. a conditionally-skipped test turned into a FAILURE (it left the skip set),
 *   3. a test DISAPPEARED (deleted, renamed, or no longer collected),
 *
 * — and it drifts on its own between runs, because this repo has legitimate
 * environment-dependent skips: CI reports 3 where a box with no MySQL, no Chromium and
 * no mysqldump reports ~259. Worse, 1 and 2 can happen together and leave the count
 * UNMOVED. Two audits were forced to record skip movement as "unproven" for exactly
 * this reason. A NAME SET compared with `comm` separates all three.
 *
 * ## Why half of this file drives the REAL phpunit binary
 *
 * The first cut of this test pinned the script against a hand-written constant that
 * mirrored PHPUnit's output. That fixture was, by construction, unable to notice that
 * the real thing differs — and it differed twice:
 *
 *   * `--testdox` can NEVER name a skipped test. The 10.5-era default result
 *     printer received `$displayDetailsOnSkippedTests` hardcoded `false` on that path
 *     (`vendor/phpunit/phpunit/src/TextUI/Output/Facade.php:204-221`); re-measured on the
 *     pinned PHPUnit 12.5.50, the testdox printer is constructed with NO skip-details
 *     capability at all (`Facade.php:218-225`), so the config
 *     value is not consulted at all. `syncplay-e2e.yml` passed `--testdox`; the
 *     fixture could not see it, and the script blamed `phpunit.xml` for it.
 *   * a skipped test SUITE is counted in the same `Skipped: N` (`SummaryPrinter.php:106`)
 *     but named under a DIFFERENT header, with no `::` in its entries — and a run in
 *     which every suite skipped prints `No tests executed!` and no `Tests:` line at all
 *     (both bullets describe the 10.5-era discovery as then measured; the 12.5.50 era is
 *     re-anchored in the test bodies and in the dated notes beside them).
 *
 * So the shapes are now RE-DERIVED from `./vendor/bin/phpunit` in a subprocess. The
 * one-skip shape used to be borrowed from
 * `tests/Unit/Admin/BackupManagerTest.php` — the estate's only unconditional
 * `markTestSkipped()` — and S452 turned that case into a real end-to-end backup, so
 * every shape is now generated here: the one-skip and two-skip shapes are throwaway
 * test classes with skipping test methods, the suite-skip shape a throwaway class with a
 * skipping `setUpBeforeClass()`. Minting them is also what stops this guard from
 * depending on a permanent skip surviving somewhere else in the estate. Hand-written
 * fixtures are kept ONLY for the shapes the binary cannot produce here: a `gh run view
 * --log` prefix, a whole-workflow log containing several runs, and format DRIFT.
 *
 * ## What this test pins, and what it deliberately does not
 *
 * Two halves, and both must hold or the guarantee is gone:
 *
 *   * `phpunit.xml` carries `displayDetailsOnSkippedTests="true"` — checked against the
 *     PARSED document, not the file's text, so commenting the root element's attribute
 *     out cannot pass. Deleting it is otherwise SILENT: every run stays green and every
 *     count keeps being reported, and the loss shows up only the next time somebody
 *     needs a name set and no longer has one.
 *   * `scripts/skipped-test-names.sh` still turns that output into a sorted,
 *     `comm`-ready set — and each refusal path names the cause its own arithmetic
 *     supports, for every input measured here, because a parser that quietly matches
 *     NOTHING reads as a pass and a WRONG diagnosis is worse than none. That is a set of
 *     pinned inputs, NOT a proof over all inputs. Since S352 the contract is evaluated
 *     PER RUN (segment_runs() splits the input at PHPUnit banners and each run is judged
 *     on its own declared/summarised/extracted/testdox arithmetic; the first failing
 *     run's exit code wins and every failing run is named), so a multi-run log can no
 *     longer net one run's shortfall against another's surplus, and a stray ` ↩ ` from
 *     another tool is attributed to no run and can never reach the exit-5 branch
 *     (AC2a — see KNOWN LIMITS in `scripts/skipped-test-names.sh` for what remains).
 *     One member of that family — a SURPLUS of testdox skip glyphs, which no real testdox
 *     run can produce because PHPUnit counts every glyph it prints in the same run's
 *     `Skipped: N` — was closed by DELETING the branch that read it rather than by
 *     another clamp, since it had no legitimate input and could only ever print a false
 *     cause. Its fixture uses ` ↩ ` specifically: the earlier stray-glyph fixture used
 *     `✔`, which never reaches the attribution arithmetic at all, and that is why the
 *     defect survived three rounds of review. Both glyphs are fixtured now.
 *
 * It does NOT try to defend the script against being rewritten, and it does not assert
 * a skip COUNT anywhere. Asserting a count here would reintroduce the exact measure the
 * step exists to replace.
 */
final class SkippedTestNameReportingTest extends TestCase
{
    private const REPO = __DIR__ . '/../../..';

    private const SCRIPT = self::REPO . '/scripts/skipped-test-names.sh';

    private const CONFIG = self::REPO . '/phpunit.xml';

    /**
     * The class {@see self::writeOneTestSkipProbe()} mints: a test file with exactly ONE
     * skip, taken unconditionally in the body of `test_skips_exactly_one()` (the name in
     * {@see self::PROBE_SKIPPED_NAME}), so the real-binary expectations below do not
     * depend on MySQL, Chromium, FFI, mysqldump or anything else about the box.
     *
     * It used to be `tests/Unit/Admin/BackupManagerTest.php`, whose
     * `testCreateBackupGeneratesIdAndPath()` carried the estate's only unconditional
     * skip. S452 made that case run for real, and a guard of a reporting mechanism must
     * not be the reason a permanent skip is kept alive somewhere else in the estate — so
     * the fixture is written here, in the run's own scratch directory, beside the
     * suite-skip and two-skip probes.
     *
     * Cited by METHOD, never by line: S345 shipped a line citation here that its own
     * commit could have moved, and the whole step is about hand-written references that
     * never re-derive. The premise is not taken on trust either —
     * {@see self::assertTheFixtureStillSkipsExactlyOneTest()} re-derives it from the real
     * binary before every expectation that depends on it, and blames the fixture rather
     * than `phpunit.xml` when it stops holding.
     */
    private const PROBE_CLASS = 'S345OneSkipProbeTest';

    private const PROBE_SKIPPED_NAME = 'Phlix\Tests\Scratch\S345OneSkipProbeTest::test_skips_exactly_one';

    /** The probe's green member — filtering to it produces a run that skips NOTHING. */
    private const PROBE_PASSING_NAME = 'test_runs_green';

    /**
     * A minimal but realistic PHPUnit 10.5 tail: a first list (so the `--` separator is
     * present, as it is in a real red run), the skipped-details list, and the summary.
     * Kept for the shapes the real binary cannot produce here — the `gh` log prefix and
     * deliberate format drift.
     */
    private const FIXTURE = <<<'OUT'
        PHPUnit 10.5.64 by Sebastian Bergmann and contributors.

        Runtime:       PHP 8.3.6
        Configuration: /repo/phpunit.xml

        There was 1 failure:

        1) Phlix\Tests\Unit\Zeta\ZetaTest::testUnrelated
        Failed asserting that false is true.

        --

        There were 4 skipped tests:

        1) Phlix\Tests\Integration\Media\MusicDtoTest::testColumnIsChar36
        No MySQL on 127.0.0.1:3306

        /repo/tests/Support/Database/RequiresRealDatabase.php:41

        2) Phlix\Tests\E2E\Media\Transcoding\Fmp4HlsPlaybackE2ETest::testRemovingTheExtXMapBreaksPlayback
        no Chrome/Chromium binary

        3) Phlix\Tests\Unit\Admin\BackupManagerTest::testCreateBackupGeneratesIdAndPath with data set "a b"
        createBackup requires mysqldump

        4) Phlix\Tests\Unit\Alpha\AlphaTest::testGamma
        FFI is not available on this system

        FAILURES!
        Tests: 9, Assertions: 12, Failures: 1, Skipped: 4.
        OUT;

    /**
     * Master's own pre-S345 shape: a skip COUNT and no detail list to read it from.
     * Shared by every test about the diagnosis of a missing list, so they cannot drift
     * apart from each other.
     */
    private const COUNT_ONLY = "PHPUnit 10.5.64\n\nOK, but there were issues!\nTests: 9, Assertions: 12, Skipped: 4.\n";

    /** @var list<string> */
    private const EXPECTED_NAMES = [
        'Phlix\Tests\E2E\Media\Transcoding\Fmp4HlsPlaybackE2ETest::testRemovingTheExtXMapBreaksPlayback',
        'Phlix\Tests\Integration\Media\MusicDtoTest::testColumnIsChar36',
        'Phlix\Tests\Unit\Admin\BackupManagerTest::testCreateBackupGeneratesIdAndPath with data set "a b"',
        'Phlix\Tests\Unit\Alpha\AlphaTest::testGamma',
    ];

    /**
     * Two names whose byte order (`LC_ALL=C`) is the REVERSE of their order under a
     * UTF-8 collation, because `\` (0x5C) sorts after `B` (0x42) byte-wise while a
     * locale-aware sort ignores the punctuation at the first level. GNU `comm` compares
     * byte-wise, so the C order is the only one it accepts.
     */
    private const C_ORDER_PAIR = [
        'Phlix\Tests\UnitB\ATest::testA',
        'Phlix\Tests\Unit\Admin\ZTest::testA',
    ];

    private string $tmpDir = '';

    #[\Override]
    protected function setUp(): void
    {
        $dir = sys_get_temp_dir() . '/phlix-s345-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($dir, 0o700), 'could not create the fixture directory');
        $this->tmpDir = $dir;
    }

    #[\Override]
    protected function tearDown(): void
    {
        if ($this->tmpDir === '') {
            return;
        }

        foreach ((glob($this->tmpDir . '/*') ?: []) as $file) {
            @unlink($file);
        }

        @rmdir($this->tmpDir);
        $this->tmpDir = '';
    }

    public function test_phpunit_xml_still_asks_for_skipped_test_names(): void
    {
        $document = new DOMDocument();
        self::assertTrue(
            $document->load(self::CONFIG),
            'phpunit.xml could not be parsed.',
        );

        $root = $document->documentElement;
        self::assertNotNull($root, 'phpunit.xml has no root element.');

        self::assertSame(
            'true',
            $root->getAttribute('displayDetailsOnSkippedTests'),
            'phpunit.xml has lost displayDetailsOnSkippedTests="true" (S345). Without it PHPUnit '
            . 'prints only the skip COUNT, and a count cannot distinguish a test that started '
            . 'skipping from one that turned into a failure from one that disappeared. Removing it '
            . 'is otherwise SILENT — every run stays green. Restore the attribute; do not delete '
            . 'this test.',
        );
    }

    public function test_the_extraction_script_is_present_and_executable(): void
    {
        self::assertFileExists(
            self::SCRIPT,
            'scripts/skipped-test-names.sh is gone. It is the documented way to turn a run into a '
            . '`comm`-ready name set (README, "Comparing skip sets between two runs").',
        );
        self::assertTrue(
            is_executable(self::SCRIPT),
            'scripts/skipped-test-names.sh has lost its executable bit, so the documented '
            . '`| scripts/skipped-test-names.sh` pipeline no longer runs.',
        );
    }

    public function test_the_readme_documents_the_comm_ready_one_liner(): void
    {
        $readme = (string) file_get_contents(self::REPO . '/README.md');

        self::assertStringContainsString(
            'scripts/skipped-test-names.sh',
            $readme,
            'README.md no longer points at the extraction script. A one-liner that lives only in a '
            . 'PR description is not documentation.',
        );
        self::assertStringContainsString(
            'comm -3',
            $readme,
            'README.md no longer shows the `comm` comparison, which is the whole point of producing '
            . 'a name set rather than a count.',
        );
    }

    /**
     * No workflow may pass `--testdox` to PHPUnit, because such a run adds to
     * `Skipped: N` and can never name those skips (10.5-era Facade.php:204-221; on
     * 12.5.50 NO skip-details capability at all: Facade.php:218-225) — so a
     * whole-workflow log stops being comparable. `syncplay-e2e.yml` used to.
     *
     * Re-derived from the workflow DIRECTORY, never from a list of file names, and
     * round 2 of this step's review found two ways the first version of that
     * re-derivation could be defeated while staying green: a `.yaml` extension (GitHub
     * Actions accepts both) and a `\`-continuation line (the flag on its own line). Both
     * are now pinned by their own fixtures below — {@see
     * test_the_testdox_ban_discovers_yaml_as_well_as_yml_workflows} and {@see
     * test_the_testdox_ban_sees_a_flag_on_a_shell_continuation_line} — because the real
     * directory cannot exhibit either shape without reintroducing the defect.
     */
    public function test_no_workflow_invokes_phpunit_with_testdox(): void
    {
        $files = $this->workflowFiles(self::REPO . '/.github/workflows');

        // Anti-vacuity: this guard is a search over these files, so an empty or shrunken
        // list must fail rather than pass.
        self::assertGreaterThanOrEqual(
            6,
            count($files),
            'the workflow directory looks empty or the glob stopped matching — this guard '
            . 'would then prove nothing: ' . implode(', ', array_map('basename', $files)),
        );

        $offenders = [];

        foreach ($files as $file) {
            $offenders = [...$offenders, ...$this->testdoxOffenders(
                (string) file_get_contents($file),
                basename($file),
            )];
        }

        self::assertSame(
            [],
            $offenders,
            "A workflow passes --testdox to PHPUnit (S345). PHPUnit constructs the default result\n"
            . "printer with \$displayDetailsOnSkippedTests hardcoded FALSE for testdox runs\n"
            . "(vendor/phpunit/phpunit/src/TextUI/Output/Facade.php:218-225), so that step counts its\n"
            . "skips in `Skipped: N` and can NEVER name them — neither phpunit.xml's\n"
            . "displayDetailsOnSkippedTests=\"true\" nor --display-skipped can fix it. It also makes a\n"
            . "whole-run `gh run view --log` un-comparable, because the count and the name set no\n"
            . "longer agree. Drop the flag:\n" . implode("\n", $offenders),
        );
    }

    /**
     * Fixture for the first hole: `glob('*.yml')` cannot see `new-suite.yaml`, and GitHub
     * Actions runs both extensions. Measured before the fix: adding such a file with
     * `--testdox` in it left the guard above green.
     */
    public function test_the_testdox_ban_discovers_yaml_as_well_as_yml_workflows(): void
    {
        file_put_contents($this->tmpDir . '/a.yml', "on: push\njobs: {}\n");
        file_put_contents($this->tmpDir . '/b.yaml', "on: push\njobs: {}\n");
        file_put_contents($this->tmpDir . '/c.txt', 'not a workflow');

        self::assertSame(
            ['a.yml', 'b.yaml'],
            array_map('basename', $this->workflowFiles($this->tmpDir)),
            'the workflow discovery must cover BOTH extensions GitHub Actions accepts, or a '
            . '`.yaml` workflow can pass --testdox invisibly (S345 round-2 finding 2a)',
        );
    }

    /**
     * Fixture for the second hole: the flag on a `\`-continuation line of a `run: |`
     * block. Measured before the fix: rewriting the syncplay step that way left the guard
     * green, because the per-line check needed `phpunit` and `--testdox` on ONE line.
     *
     * The third case is the negative control that keeps the rule from being noisy:
     * `--testdox-html`/`--testdox-text` are logging targets and do NOT put PHPUnit into
     * testdox output mode (Cli/Builder.php:851-862 sets `$testdoxOutput` only for
     * `--testdox`), so a substring match would fire on them wrongly.
     */
    public function test_the_testdox_ban_sees_a_flag_on_a_shell_continuation_line(): void
    {
        $wrapped = <<<'YAML'
            on: push
            jobs:
              e2e:
                steps:
                  - name: Run E2E tests
                    run: |
                      ./vendor/bin/phpunit tests/E2E/Foo.php \
                        --testdox \
                        --colors=never
            YAML;

        self::assertNotSame(
            [],
            $this->testdoxOffenders($wrapped, 'wrapped.yml'),
            'a `\`-continuation must be folded before matching, or wrapping the command hides '
            . 'the flag from this guard (S345 round-2 finding 2b)',
        );

        $sameLine = str_replace(" \\\n    ", ' ', $wrapped);
        self::assertNotSame(
            [],
            $this->testdoxOffenders($sameLine, 'oneline.yml'),
            'the same command on one line must still be caught — this is the control that shows '
            . 'the fixture above is not passing for an unrelated reason',
        );

        $clean = <<<'YAML'
            on: push
            jobs:
              e2e:
                steps:
                  - name: Run E2E tests
                    # --testdox is deliberately NOT passed to phpunit here (S345)
                    run: |
                      ./vendor/bin/phpunit tests/E2E/Foo.php \
                        --testdox-html build/testdox.html \
                        --colors=never   # a # inside a comment, and "a # in a quote"
            YAML;

        self::assertSame(
            [],
            $this->testdoxOffenders($clean, 'clean.yml'),
            'the ban must not fire on prose in a comment, nor on --testdox-html/--testdox-text, '
            . 'which do not put PHPUnit into testdox OUTPUT mode. A noisy rule gets deleted.',
        );
    }

    /**
     * AC3 mutant (a): the flag hides in a shell VARIABLE inside the `run: |` block.
     * `DOX=--testdox` is one logical line and the phpunit invocation that expands it
     * is another, so the pre-AC3 same-line ban — which needed `phpunit` AND
     * `--testdox` on ONE folded command line — measured this green end-to-end
     * (S352-followup item 3). The whole-file scan must see the assignment.
     */
    public function test_the_testdox_ban_catches_the_flag_smuggled_through_a_shell_variable(): void
    {
        $content = $this->writeMutantWorkflow('mutant-shell-var.yml', <<<'YAML'
            on: push
            jobs:
              e2e:
                steps:
                  - name: Run E2E tests
                    run: |
                      DOX=--testdox
                      ./vendor/bin/phpunit tests/E2E/Foo.php $DOX --colors=never
            YAML);

        self::assertSame(
            [],
            $this->sameLineTestdoxOffenders($content, 'mutant-shell-var.yml'),
            'the pre-AC3 same-line ban must NOT see a flag assigned on its own line — that is '
            . 'exactly the evasion round-3 finding 5 measured green',
        );
        self::assertNotSame(
            [],
            $this->testdoxOffenders($content, 'mutant-shell-var.yml'),
            'the widened ban must flag --testdox on ANY non-comment line of a phpunit-invoking '
            . 'workflow, including the `DOX=--testdox` assignment (AC3)',
        );
    }

    /**
     * AC3 mutant (b): the flag is injected through an `env:` VALUE. The phpunit
     * invocation expands `$DOX`, so the same-line ban reads a phpunit line without
     * the token and stays green; the token lives on the `DOX:` line above it.
     */
    public function test_the_testdox_ban_catches_the_flag_injected_via_an_env_value(): void
    {
        $content = $this->writeMutantWorkflow('mutant-env.yml', <<<'YAML'
            on: push
            jobs:
              e2e:
                env:
                  DOX: --testdox
                steps:
                  - name: Run E2E tests
                    run: ./vendor/bin/phpunit tests/E2E/Foo.php $DOX --colors=never
            YAML);

        self::assertSame(
            [],
            $this->sameLineTestdoxOffenders($content, 'mutant-env.yml'),
            'the pre-AC3 same-line ban must NOT see a flag injected via env: — the phpunit '
            . 'line itself is clean, which is the whole point of the indirection',
        );
        self::assertNotSame(
            [],
            $this->testdoxOffenders($content, 'mutant-env.yml'),
            'the widened ban must flag --testdox in an env: value of a phpunit-invoking '
            . 'workflow (AC3)',
        );
    }

    /**
     * AC3 mutant (c): the flag is injected through a `matrix` EXPANSION. The phpunit
     * line expands `${{ matrix.dox }}` and carries no literal token; the token sits
     * in the matrix definition, where the old ban never looked.
     */
    public function test_the_testdox_ban_catches_the_flag_injected_via_a_matrix_expansion(): void
    {
        $content = $this->writeMutantWorkflow('mutant-matrix.yml', <<<'YAML'
            on: push
            jobs:
              e2e:
                strategy:
                  matrix:
                    dox: [--testdox]
                steps:
                  - name: Run E2E tests
                    run: ./vendor/bin/phpunit tests/E2E/Foo.php ${{ matrix.dox }} --colors=never
            YAML);

        self::assertSame(
            [],
            $this->sameLineTestdoxOffenders($content, 'mutant-matrix.yml'),
            'the pre-AC3 same-line ban must NOT see a flag injected via matrix: — the token '
            . 'is inside the flow list, not on the phpunit line',
        );
        self::assertNotSame(
            [],
            $this->testdoxOffenders($content, 'mutant-matrix.yml'),
            'the widened ban must flag --testdox in a matrix expansion of a phpunit-invoking '
            . 'workflow (AC3)',
        );
    }

    /**
     * AC3 mutant (d): the flag lives in a COMPOSITE ACTION's own `action.yml`. The
     * old ban's parser only descends into `jobs:` (`{@see self::runScalars()}`) and
     * an action.yml has none, so a composite action was a free corridor for
     * `--testdox` even with the token on the SAME line as phpunit. The widened ban
     * reads the composite `runs:` block as a phpunit invocation and then scans the
     * file.
     */
    public function test_the_testdox_ban_catches_the_flag_inside_a_composite_action(): void
    {
        $content = $this->writeMutantWorkflow('mutant-composite-action.yml', <<<'YAML'
            name: Run E2E tests
            description: A composite action that invokes PHPUnit
            runs:
              using: composite
              steps:
                - name: Run E2E tests
                  run: ./vendor/bin/phpunit tests/E2E/Foo.php --testdox --colors=never
                  shell: bash
            YAML);

        self::assertSame(
            [],
            $this->sameLineTestdoxOffenders($content, 'mutant-composite-action.yml'),
            'the pre-AC3 ban must NOT see a composite action file at all — it has no `jobs:` '
            . 'for the parser to descend into',
        );
        self::assertNotSame(
            [],
            $this->testdoxOffenders($content, 'mutant-composite-action.yml'),
            'the widened ban must flag --testdox inside a composite action\'s own runs: block '
            . '(AC3)',
        );
    }

    /**
     * AC3 mutant (e): the flag is smuggled through a REUSABLE-WORKFLOW `uses:`. The
     * job has no steps and therefore no `run:` scalar, so the old ban read nothing;
     * PHPUnit runs in the referenced workflow file, and the `--testdox` token
     * arrives here as a `with:` input on a non-comment line. The widened ban treats
     * a `.github/workflows/` `uses:` as a phpunit invocation and flags the token.
     */
    public function test_the_testdox_ban_catches_the_flag_smuggled_through_a_reusable_workflow_uses(): void
    {
        $content = $this->writeMutantWorkflow('mutant-reusable-uses.yml', <<<'YAML'
            on: push
            jobs:
              e2e:
                uses: owner/repo/.github/workflows/reusable-tests.yml@v1
                with:
                  args: --testdox
            YAML);

        self::assertSame(
            [],
            $this->sameLineTestdoxOffenders($content, 'mutant-reusable-uses.yml'),
            'the pre-AC3 ban must NOT see a reusable-workflow job — there is no run: scalar '
            . 'for it to read',
        );
        self::assertNotSame(
            [],
            $this->testdoxOffenders($content, 'mutant-reusable-uses.yml'),
            'the widened ban must flag --testdox on a non-comment line of a workflow that '
            . 'delegates to a reusable workflow (AC3)',
        );
    }

    /**
     * The invocation-site claim made by `phpunit.xml`, this script's header, `README.md`
     * and `CHANGELOG.md` — "five places" — RE-DERIVED, because round-1 found the number
     * wrong and round-2 found the line numbers it cited stale by the same commit that
     * wrote them. Line numbers are gone from those documents for that reason; this test
     * is what keeps the remaining claim honest.
     *
     * The four workflow sites are derived from the parsed `run:` scalars. The fifth is the
     * prober, which is a PHP `exec` rather than a workflow step, so it is asserted
     * separately — including the property that makes it an exception rather than a bug
     * (its output is captured into a variable, never echoed).
     */
    public function test_the_documented_invocation_sites_are_still_the_real_ones(): void
    {
        $perWorkflow = [];

        foreach ($this->workflowFiles(self::REPO . '/.github/workflows') as $file) {
            foreach ($this->runScalars((string) file_get_contents($file)) as $run) {
                foreach ($this->logicalCommandLines($run) as $line) {
                    if (str_contains($line, 'vendor/bin/phpunit')) {
                        $perWorkflow[basename($file)] = ($perWorkflow[basename($file)] ?? 0) + 1;
                    }
                }
            }
        }

        ksort($perWorkflow);

        self::assertSame(
            [
                'phpunit.yml' => 2,
                'syncplay-e2e.yml' => 2,
            ],
            $perWorkflow,
            'the set of workflow steps that invoke PHPUnit has changed. Four of the five '
            . '"places" documented in phpunit.xml, scripts/skipped-test-names.sh, README.md and '
            . 'CHANGELOG.md are these; update those documents (by FILE, not by line number) and '
            . 'this expectation together. A new invocation is exactly the case the config '
            . 'attribute exists to cover, so check it does not pass --testdox either.',
        );

        $prober = (string) file_get_contents(self::REPO . '/scripts/assertion-escape-audit.php');

        self::assertStringContainsString(
            'vendor/bin/phpunit',
            $prober,
            'the fifth documented invocation site (the assertion-escape prober) no longer runs '
            . 'PHPUnit — update the "five places" claim in the four documents that make it',
        );
        self::assertMatchesRegularExpression(
            '/exec\(\$command[^;]*\$output/',
            $prober,
            'the prober no longer captures PHPUnit\'s output into a variable. If it echoes it '
            . 'now, it is no longer an exception to the mechanism and the documents that call it '
            . 'one are wrong.',
        );
        self::assertDoesNotMatchRegularExpression(
            '/\b(passthru|system)\s*\(/',
            $prober,
            'the prober now writes a subprocess\'s output straight to its own stdout, so the '
            . '"its output never leaves the process" exception documented in four places may no '
            . 'longer hold — re-derive it before trusting those documents',
        );
    }

    // ---------------------------------------------------------------------------------
    // Shapes RE-DERIVED from the real phpunit binary
    // ---------------------------------------------------------------------------------

    public function test_a_real_run_yields_the_skipped_name_through_the_script(): void
    {
        $output = $this->runRealPhpunit([$this->writeOneTestSkipProbe()]);

        $this->assertTheFixtureStillSkipsExactlyOneTest($output);

        self::assertStringContainsString(
            'skipped test:',
            $output,
            'the real binary counted a skip and printed no skipped-details list for it, so '
            . 'phpunit.xml is not reaching this invocation (the fixture premise is asserted '
            . 'separately above, so it is not the explanation here)',
        );

        $result = $this->runScript($this->fixtureFile('real.log', $output));

        self::assertSame(0, $result['exit'], $result['stderr'] . "\n--- phpunit output ---\n" . $output);
        self::assertSame([self::PROBE_SKIPPED_NAME], $result['lines'], $result['stderr']);
    }

    public function test_a_real_testdox_run_is_reported_as_testdox_and_never_blamed_on_phpunit_xml(): void
    {
        $output = $this->runRealPhpunit([$this->writeOneTestSkipProbe(), '--testdox']);

        // The premise, re-derived rather than assumed: testdox counts the skip and never names it.
        $this->assertTheFixtureStillSkipsExactlyOneTest($output);
        self::assertStringNotContainsString(
            'skipped test:',
            $output,
            'testdox now prints a skipped-details list — Facade.php changed, so the exit-5 '
            . 'diagnosis needs re-deriving',
        );

        $result = $this->runScript($this->fixtureFile('testdox.log', $output));

        self::assertSame(
            5,
            $result['exit'],
            "a --testdox run must be reported AS a testdox run (exit 5). Exit 4 here would be a\n"
            . "FALSE diagnosis — it blames phpunit.xml, which is correct, and sends the reader to\n"
            . "change a config that cannot affect this. stderr was:\n" . $result['stderr'],
        );
        self::assertSame([], $result['lines'], 'a partial set must not be written');
        self::assertStringContainsString('--testdox', $result['stderr']);
        self::assertStringContainsString('Facade.php:218-225', $result['stderr']);
        self::assertStringNotContainsString(
            'has lost displayDetailsOnSkippedTests',
            $result['stderr'],
            'the testdox case must NOT be diagnosed as a missing attribute — the attribute is '
            . 'present and PHPUnit ignores it on that path',
        );
    }

    public function test_a_real_skipped_test_suite_is_named_rather_than_counted(): void
    {
        $probe = $this->writeSuiteSkipProbe();

        // Suite skip ALONE: on the 10.5-era binary this printed `No tests executed!` and NO
        // `Tests:` line, so the `Skipped: N` cross-check did not exist for the shape.
        // Measured on the pinned PHPUnit 12.5.50: the suite skip counts towards
        // `Skipped: 1` beside a full totals line, and the
        // `There was 1 skipped test suite:` list remains the ONLY source of the
        // SUITE:<name> entry the script emits.
        $alone = $this->runRealPhpunit([$probe]);

        // The PROBE's premise first, and separately: a whole-suite skip really happened and
        // it publishes totals on 12 — if this is what broke, the list assertion below would
        // blame the config for it.
        self::assertStringContainsString(
            'Skipped: 1',
            $alone,
            'the probe class no longer skips its whole suite (markTestSkipped() in '
            . 'setUpBeforeClass()), so nothing below is measuring the suite-skip shape — '
            . 'regenerate the probe, do not touch phpunit.xml',
        );
        self::assertStringContainsString(
            'Tests: ',
            $alone,
            '12.5.50 publishes totals for a suite-skip run (measured); if the '
            . 'shape loses them, re-derive the nototals allowance, do not widen it silently',
        );

        self::assertStringContainsString(
            'skipped test suite:',
            $alone,
            'a suite really was skipped (asserted above) and the real binary named none of '
            . 'them, so displayDetailsOnSkippedTests is not reaching this invocation',
        );

        $result = $this->runScript($this->fixtureFile('suite-alone.log', $alone));
        self::assertSame(0, $result['exit'], $result['stderr'] . "\n--- phpunit output ---\n" . $alone);
        self::assertSame(['SUITE:Phlix\Tests\Scratch\S345SuiteSkipProbeTest'], $result['lines'], $result['stderr']);

        // Suite skip PLUS a test skip: one `Skipped: 2`, two different headers.
        $mixed = $this->runRealPhpunit([$probe, $this->writeOneTestSkipProbe()]);
        self::assertStringContainsString('Skipped: 2', $mixed, 'a suite skip must count towards Skipped: N');

        $result = $this->runScript($this->fixtureFile('suite-mixed.log', $mixed));
        self::assertSame(
            0,
            $result['exit'],
            "a skipped SUITE is part of `Skipped: N` but is named under its own header, so blaming\n"
            . "the config (exit 4) or the parser (exit 3) for it is a FALSE diagnosis. stderr:\n"
            . $result['stderr'] . "\n--- phpunit output ---\n" . $mixed,
        );
        self::assertSame(
            [
                self::PROBE_SKIPPED_NAME,
                'SUITE:Phlix\Tests\Scratch\S345SuiteSkipProbeTest',
            ],
            $result['lines'],
            $result['stderr'],
        );
    }

    /**
     * AC2 (S352): the mixed `--testdox` + skipped-SUITE shape. A testdox run emits a glyph
     * per TEST result (TextUI/Output/TestDox/ResultPrinter::symbolFor), so the suite skip
     * lands in `Skipped: N` with no glyph to attribute it to — before AC2 the attribution
     * was the glyph count, this shape's shortfall came out one short of the glyphs, and the
     * script accused `phpunit.xml` of a config that was correct and that testdox could not
     * have named the residual skip either. The attribution is now the run's OWN `Skipped: N`
     * once its glyphs prove it is a testdox run: the suite skip testdox cannot name is
     * accounted for, and the run takes the testdox verdict (exit 5, "Do NOT change
     * phpunit.xml").
     *
     * Re-measured on PHPUnit 12.5.50 for the upgrade: the suite skip now renders a
     * cosmetic `↩ Never runs` testdox line (the subscriber feeds the testdox collector)
     * but still never a name-set entry, so the verdict below lands identically. Dated
     * honesty: on the 10.5-era binary, reverting `testdox_covers` from the run's
     * `Skipped: N` back to the glyph count reddened this input; on 12.5.50 the two
     * attributions agree for THIS shape (glyphs happen to match), so this test now pins
     * the verdict, while the regime where the count carries the decision survives in the
     * legacy no-totals fixtures further down.
     */
    public function test_ac2_the_mixed_testdox_suite_skip_shape_takes_the_testdox_verdict(): void
    {
        $probe = $this->writeSuiteSkipProbe();

        // The shape on 12.5.50: one suite skip (cosmetic glyph) plus one test skip (its
        // glyph), a single `Skipped: 2` and NO detail list — testdox has no skip-details
        // capability at all (Facade.php:218-225).
        $mixed = $this->runRealPhpunit([$probe, $this->writeOneTestSkipProbe(), '--testdox']);

        self::assertStringContainsString(
            'Skipped: 2',
            $mixed,
            'the suite skip must count towards Skipped: N under --testdox, or this input is '
            . 'not the mixed shape',
        );
        self::assertSame(
            2,
            preg_match_all('/^ \x{21A9} /mu', $mixed),
            'measured on 12.5.50: testdox prints TWO ↩ lines here — the test skip plus the '
            . 'suite skip\'s cosmetic Never-runs line — and neither names anything; if the '
            . 'glyph family moves, re-derive this premise, do not delete it',
        );
        self::assertStringNotContainsString(
            'skipped test suite:',
            $mixed,
            'testdox never prints the skipped-suite details list (Facade.php:218-225), so '
            . 'this run really does under-declare by the suite skip',
        );

        $result = $this->runScript($this->fixtureFile('ac2-testdox-suite-mixed.log', $mixed));

        self::assertSame(
            5,
            $result['exit'],
            "the mixed testdox+suite-skip run is a testdox run whose suite skip testdox\n"
            . "cannot name, so testdox accounts for the WHOLE Skipped: N. Exit 4 here is the pre-AC2 false\n"
            . "accusation -- it blames phpunit.xml, which is correct, for a skip testdox could\n"
            . "not have named either. stderr:\n" . $result['stderr'],
        );
        self::assertSame([], $result['lines'], 'no partial set may be written');
        self::assertStringContainsString('--testdox', $result['stderr']);
        self::assertStringContainsString('Facade.php:218-225', $result['stderr']);
        self::assertStringContainsString(
            'Do NOT change phpunit.xml',
            $result['stderr'],
            'the mixed shape is a testdox shape: the config is exonerated, not accused',
        );
        self::assertStringNotContainsString(
            'has lost displayDetailsOnSkippedTests',
            $result['stderr'],
            'phpunit.xml must NOT be named as the cause — that is the exact false diagnosis '
            . 'AC2 removes',
        );
    }

    /**
     * AC2 (S352): the suite-skip-ONLY shape — the input that publishes NOTHING about a
     * skip. On the 10.5-era binary a whole-suite skip under `--testdox` printed the
     * quietly-empty log (`No tests executed!`, no totals, no glyph, no list); before AC2
     * the script exited 0 with an EMPTY set about it — reporting "nothing skipped" about a
     * run that skipped its whole suite.
     *
     * Re-measured on the pinned PHPUnit 12.5.50: a LIVE suite-skip `--testdox` run is no
     * longer silent — it prints a cosmetic `↩ Never runs` line and full `Skipped: 1`
     * totals — while the bare `No tests executed!` log now belongs to genuinely-empty runs
     * (a typo'd `--filter`, an empty directory) and to LEGACY pre-12 logs this guard still
     * reads on purpose. Both arms below drive the real binary and pin the two refusals:
     * the testdox arm must still take the exit-5 testdox verdict (glyphs prove testdox;
     * the run's own `Skipped: N` carries the attribution, AC2), and the loud-empty arm
     * must be REFUSED with a message naming the invisible skip class. The message does not
     * over-claim a cause: a plain run that genuinely executed nothing prints the identical
     * shape, so it is refused too — loudly, with no set written (recorded in KNOWN LIMIT 2).
     */
    public function test_ac2_the_suite_skip_only_testdox_shape_is_refused_not_reported_as_empty(): void
    {
        $probe = $this->writeSuiteSkipProbe();

        $alone = $this->runRealPhpunit([$probe, '--testdox']);

        // Arm (a) premises, measured on 12.5.50: a whole-suite skip under --testdox is
        // cosmetic-glyph + full-totals, and it still names NOTHING (no detail list).
        self::assertStringContainsString(
            'Skipped: 1',
            $alone,
            'the probe class no longer skips its whole suite under --testdox, so this input '
            . 'is not the suite-skip-only shape — regenerate the probe, do not touch phpunit.xml',
        );
        self::assertSame(
            1,
            preg_match_all('/^ \x{21A9} /mu', $alone),
            'a skipped SUITE renders exactly one cosmetic Never-runs line on 12.5.50 and no '
            . 'name-set entry — if the render moves, re-derive this premise, do not delete it',
        );
        self::assertStringContainsString(
            'Tests: ',
            $alone,
            'arm (a) is measured to publish totals on 12.5.50 — if it goes '
            . 'silent again, the shape itself changed',
        );

        $result = $this->runScript($this->fixtureFile('ac2-testdox-suite-only.log', $alone));

        self::assertSame(
            5,
            $result['exit'],
            "a whole-suite skip under --testdox must NOT exit 0 with an empty set — that\n"
            . "reports 'nothing skipped' about a run that skipped its suite. It is refused\n"
            . "instead, as the testdox run it is. stderr:\n" . $result['stderr'],
        );
        self::assertSame([], $result['lines'], 'no set may be written for an unnameable skip');
        self::assertStringContainsString('--testdox', $result['stderr']);
        self::assertStringContainsString('Facade.php:218-225', $result['stderr']);
        self::assertStringContainsString(
            'Do NOT change phpunit.xml',
            $result['stderr'],
            'the testdox shape is not a config fault: the config is exonerated, not accused',
        );
        self::assertStringNotContainsString(
            'has lost displayDetailsOnSkippedTests',
            $result['stderr'],
            'phpunit.xml must NOT be named as the cause — the config is correct on this path',
        );

        // Arm (b): the loud-empty refusal. A zero-match --filter run on the real binary
        // publishes the identical public shape the 10.5-era silent suite skip had, and the
        // INVISIBLE branch must refuse it naming the invisible-skip class.
        $empty = $this->runRealPhpunit([$this->writeOneTestSkipProbe(), '--filter', 'test_does_not_exist_at_all_zzz']);

        self::assertStringContainsString(
            'No tests executed!',
            $empty,
            'a zero-match --filter no longer produces the bare no-totals shape on this binary, '
            . 'so arm (b) is not measuring the invisible class — re-derive the probe',
        );
        self::assertStringNotContainsString('Tests: ', $empty, 'arm (b) publishes no totals line by construction');

        $refused = $this->runScript($this->fixtureFile('ac2-zero-execution.log', $empty));

        self::assertSame(
            5,
            $refused['exit'],
            "a run that names NOTHING while a skip may hide must be refused, never reported\n"
            . "as an empty set. stderr:\n" . $refused['stderr'],
        );
        self::assertSame([], $refused['lines'], 'no set may be written for an unnameable skip');
        self::assertStringContainsString(
            'No tests executed!',
            $refused['stderr'],
            'the refusal must quote the summary it is refusing about',
        );
        self::assertStringContainsString(
            'INVISIBLE',
            $refused['stderr'],
            'the refusal must NAME the invisible suite-skip class — the whole point of AC2\'s '
            . 'second shape',
        );
        self::assertStringContainsString(
            'verify the invocation',
            $refused['stderr'],
            'the refusal must not over-claim a cause — an empty run prints this shape too',
        );
    }

    public function test_a_real_colorized_run_is_parsed_rather_than_refused(): void
    {
        // `colors="true"` in phpunit.xml means COLOR_AUTO, so a pipe is never colorized in
        // practice — but a human running `--colors=always` and pasting the log must not be told
        // "this is not a PHPUnit run". The summary lines are the ANSI-wrapped ones, which is
        // exactly what defeats the positive control if escapes are not stripped.
        $output = $this->runRealPhpunit([$this->writeOneTestSkipProbe(), '--colors=always']);

        $this->assertTheFixtureStillSkipsExactlyOneTest($output);

        self::assertStringContainsString(
            "\033[",
            $output,
            'the run produced no ANSI escapes, so this test would not be measuring anything',
        );

        $result = $this->runScript($this->fixtureFile('colors.log', $output));

        self::assertSame(
            0,
            $result['exit'],
            'a colorized run parses correctly apart from the escapes, so refusing it as "not a '
            . "PHPUnit run\" would be a false diagnosis. stderr:\n" . $result['stderr'],
        );
        self::assertSame([self::PROBE_SKIPPED_NAME], $result['lines'], $result['stderr']);
    }

    public function test_a_truncated_write_is_refused_instead_of_handing_comm_a_short_set(): void
    {
        // `sort`'s exit status must be checked: a failing write (ENOSPC here, SIGPIPE in a
        // pipeline) otherwise yields a TRUNCATED set and exit 0 — the precise "quietly wrong
        // set handed to comm" outcome the whole exit contract exists to prevent.
        $output = $this->runRealPhpunit([$this->writeOneTestSkipProbe()]);
        $input = $this->fixtureFile('write-fail.log', $output);

        if (!is_writable('/dev/full')) {
            // No always-full device on this box, so the failure cannot be provoked; pin the
            // mechanism textually rather than reporting a pass that measured nothing.
            self::assertStringContainsString(
                '[ "$write_status" -ne 0 ]',
                // CODE only, and the CHECK, not the variable name: a header comment must not
                // satisfy a fallback that stands in for a measurement (S345 round-2 finding 4,
                // same shape), and neither may a surviving `write_status=$?` assignment alone --
                // deleting the guard while keeping the assignment is the AC4 mutation this pins
                // (S352-followup item 4).
                $this->scriptCode(),
                '/dev/full is unavailable, so the truncated-write path cannot be exercised here; '
                . 'the script must still check the status of its `sort` pipeline '
                . '(`[ "$write_status" -ne 0 ]` is the guard the fallback pins)',
            );

            return;
        }

        $stderrFile = $this->tmpDir . '/full-stderr.txt';
        $exit = 0;
        exec(
            escapeshellarg(self::SCRIPT) . ' ' . escapeshellarg($input)
            . ' > /dev/full 2> ' . escapeshellarg($stderrFile),
            $ignored,
            $exit,
        );

        self::assertSame(6, $exit, (string) file_get_contents($stderrFile));
        self::assertStringContainsString(
            'stdout is TRUNCATED',
            (string) file_get_contents($stderrFile),
        );
    }

    // ---------------------------------------------------------------------------------
    // Hand-written shapes the binary cannot produce here
    // ---------------------------------------------------------------------------------

    public function test_it_emits_the_sorted_name_set_and_nothing_else(): void
    {
        $result = $this->runScript($this->fixtureFile('run.log'));

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertSame(self::EXPECTED_NAMES, $result['lines'], $result['stderr']);

        // "nothing else", asserted on the RAW bytes rather than on a filtered array: a blank
        // line is a set member as far as `comm` is concerned, and leading whitespace changes
        // the byte comparison.
        self::assertSame(
            implode("\n", self::EXPECTED_NAMES) . "\n",
            $result['stdout'],
            'stdout must be exactly the set, newline-terminated, with no blank or indented lines',
        );

        // Sortedness is delivered by the assertion ABOVE, because the fixture lists the names
        // in a different order from the sorted one. Pin that premise instead of re-sorting an
        // already-sorted array, which cannot fail.
        $asPrinted = [];
        preg_match_all('/^[0-9]+\) (\S+::\S.*)$/m', self::FIXTURE, $matches);
        foreach ($matches[1] as $name) {
            $asPrinted[] = trim($name);
        }

        self::assertNotSame(
            self::EXPECTED_NAMES,
            array_slice($asPrinted, 1),
            'the fixture must print the names in an UNSORTED order, or the assertion above cannot '
            . 'prove that the script sorts',
        );
    }

    public function test_a_class_name_containing_digits_is_not_dropped(): void
    {
        // The bug the denominator caught: `Fmp4Hls…` and `OAuth2…` were silently lost.
        self::assertContains(
            'Phlix\Tests\E2E\Media\Transcoding\Fmp4HlsPlaybackE2ETest::testRemovingTheExtXMapBreaksPlayback',
            $this->runScript($this->fixtureFile('run.log'))['lines'],
        );
    }

    public function test_it_reads_a_gh_run_view_log_with_its_job_step_timestamp_prefix(): void
    {
        $prefixed = [];
        foreach (explode("\n", self::FIXTURE) as $line) {
            $prefixed[] = "PHPUnit Test Suite\tRun PHPUnit tests\t2026-08-20T06:22:33.1234567Z " . $line;
        }

        $result = $this->runScript($this->fixtureFile('gh.log', implode("\n", $prefixed)));

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertSame(self::EXPECTED_NAMES, $result['lines'], $result['stderr']);
    }

    public function test_the_same_name_from_two_jobs_is_emitted_once(): void
    {
        // A whole-workflow log: tests/Unit/Server/ skips appear in both `test` and
        // `test-server`. Without `sort -u` the set has a duplicate line and `comm` reports a
        // difference that does not exist.
        $run = "PHPUnit 10.5.64\n\nThere was 1 skipped test:\n\n"
            . '1) ' . self::PROBE_SKIPPED_NAME . "\nreason\n\n"
            . "OK, but some tests were skipped!\nTests: 4, Assertions: 4, Skipped: 1.\n";

        $result = $this->runScript($this->fixtureFile('two-jobs.log', $run . "\n" . $run));

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertSame([self::PROBE_SKIPPED_NAME], $result['lines'], $result['stderr']);
    }

    public function test_the_set_is_ordered_BYTE_wise_so_comm_accepts_it(): void
    {
        $run = "PHPUnit 10.5.64\n\nThere were 2 skipped tests:\n\n"
            . '1) ' . self::C_ORDER_PAIR[1] . "\nreason\n\n"
            . '2) ' . self::C_ORDER_PAIR[0] . "\nreason\n\n"
            . "OK, but some tests were skipped!\nTests: 4, Assertions: 4, Skipped: 2.\n";

        $file = $this->fixtureFile('locale.log', $run);
        $utf8Locale = $this->localeWhoseCollationDiffersFromC();

        // Run the script under a locale whose collation would reorder these two names, so that
        // dropping the script's own `LC_ALL=C` changes the output. `comm` compares byte-wise
        // (GNU coreutils 9.4: it rejects a locale-ordered file with "is not in sorted order").
        $result = $this->runScript($file, $utf8Locale === null ? [] : ['LC_ALL' => $utf8Locale]);

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertSame(
            self::C_ORDER_PAIR,
            $result['lines'],
            'the set must be in BYTE order (LC_ALL=C), whatever locale the caller runs under, '
            . 'or GNU `comm` refuses it as unsorted. Ambient locale for this run: '
            . ($utf8Locale ?? 'none available that collates differently from C'),
        );

        if ($utf8Locale === null) {
            // No locale on this box reorders the pair, so the behavioural check above cannot
            // fail. Fall back to pinning the mechanism textually rather than reporting a pass
            // that proves nothing — and pin it against the script's CODE only. The literal
            // `LC_ALL=C sort -u` also appears in the script's header comment (the copy-paste
            // one-liner), so a str_contains over the whole file could be satisfied by the very
            // prose this test exists to verify, and would pass with the real command mutated.
            self::assertStringContainsString(
                'LC_ALL=C sort -u',
                $this->scriptCode(),
                'no locale on this box collates differently from C, so the byte-order property '
                . 'cannot be measured here; the script must still pin LC_ALL=C explicitly in its '
                . 'CODE (the header comment does not count)',
            );
        }
    }

    public function test_input_that_is_not_a_phpunit_run_is_refused_rather_than_reported_as_empty(): void
    {
        $result = $this->runScript($this->fixtureFile('junk.log', "hello\nworld\n"));

        self::assertSame(2, $result['exit'], 'a parser fed the wrong input must not read as "no skips"');
        self::assertSame([], $result['lines']);
        self::assertStringContainsString('no PHPUnit result summary', $result['stderr']);
    }

    public function test_a_run_that_skipped_tests_but_printed_no_names_is_refused(): void
    {
        // Exactly master's shape before S345: a count, and no detail list to read it from.
        $result = $this->runScript($this->fixtureFile('countonly.log', self::COUNT_ONLY));

        self::assertSame(4, $result['exit'], 'a missing displayDetailsOnSkippedTests must be loud, not empty');
        self::assertSame([], $result['lines']);
        self::assertStringContainsString('displayDetailsOnSkippedTests', $result['stderr']);
    }

    public function test_a_run_with_no_skips_at_all_is_an_empty_set_and_a_success(): void
    {
        $clean = "PHPUnit 10.5.64\n\nOK (9 tests, 12 assertions)\n";

        $result = $this->runScript($this->fixtureFile('clean.log', $clean));

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertSame([], $result['lines']);
    }

    public function test_extraction_that_disagrees_with_phpunits_own_count_is_refused(): void
    {
        // One name mangled: PHPUnit still declares 4, only 3 are recoverable.
        $drifted = str_replace(
            '4) Phlix\Tests\Unit\Alpha\AlphaTest::testGamma',
            '4) something the parser cannot read',
            self::FIXTURE,
        );

        $result = $this->runScript($this->fixtureFile('drift.log', $drifted));

        self::assertSame(3, $result['exit'], 'a partial extraction must not be handed to `comm` as if complete');
        self::assertSame([], $result['lines']);
        self::assertStringContainsString('entry format has drifted', $result['stderr']);
    }

    /**
     * The branch findings 1 and 2 both fired and which nothing reached: the summaries
     * report MORE skips than the detail lists declared, without testdox output to explain
     * it and with a non-empty list (so neither exit 5 nor exit 4 applies). The shape is
     * real — a whole-workflow log in which one job did not load `phpunit.xml`.
     */
    public function test_a_list_that_names_fewer_skips_than_the_summary_is_refused_as_partial(): void
    {
        $partial = "PHPUnit 10.5.64\n\nThere was 1 skipped test:\n\n"
            . "1) Phlix\Tests\Unit\Alpha\AlphaTest::testGamma\nreason\n\n"
            . "OK, but some tests were skipped!\nTests: 9, Assertions: 12, Skipped: 3.\n";

        $result = $this->runScript($this->fixtureFile('partial.log', $partial));

        self::assertSame(3, $result['exit'], 'a set missing 2 of 3 names must not be handed to `comm`');
        self::assertSame([], $result['lines'], 'a PARTIAL set must not be written');
        self::assertStringContainsString('2 name(s) are missing', $result['stderr']);
    }

    /**
     * The mirror image, and the reason the `No tests executed!` allowance is conditional:
     * MORE declared than summarised, with no run reporting `No tests executed!`, can only
     * be the parser over-counting.
     */
    public function test_a_list_that_names_more_skips_than_the_summary_is_refused_as_drift(): void
    {
        $over = "PHPUnit 10.5.64\n\nThere were 2 skipped tests:\n\n"
            . "1) Phlix\Tests\Unit\Alpha\AlphaTest::testGamma\nreason\n\n"
            . "2) Phlix\Tests\Unit\Beta\BetaTest::testDelta\nreason\n\n"
            . "OK, but some tests were skipped!\nTests: 9, Assertions: 12, Skipped: 1.\n";

        $result = $this->runScript($this->fixtureFile('over.log', $over));

        self::assertSame(3, $result['exit'], 'over-counting is drift and must be loud');
        self::assertSame([], $result['lines']);
        self::assertStringContainsString('No tests executed!', $result['stderr']);
    }

    /**
     * Round-2 finding 1, measured: exit 5 used to be gated on the mere PRESENCE of
     * testdox-looking output, so a count-only run that shared a log with a ZERO-skip
     * testdox run was told "Do NOT change phpunit.xml -- it is not the cause" while
     * phpunit.xml WAS the cause. Both halves of the input are real here: the testdox half
     * comes from the binary, the count-only half is master's own pre-S345 shape.
     */
    public function test_a_zero_skip_testdox_run_does_not_hijack_the_diagnosis_of_a_count_only_run(): void
    {
        $testdox = $this->runRealPhpunit([
            $this->writeOneTestSkipProbe(),
            '--testdox',
            '--filter',
            self::PROBE_PASSING_NAME,
        ]);

        // Premise, with its own message: this testdox run must skip NOTHING, or it is not
        // the input class this test is about.
        self::assertStringNotContainsString(
            'Skipped:',
            $testdox,
            'the filtered testdox run skipped something after all, so this input is no longer '
            . 'the "testdox present but explains nothing" class — pick another filter',
        );

        // And it must have RUN something: a run that executed nothing is just as silent
        // about skips, and would quietly swap the input class being diagnosed here. The
        // green summary is the stable half — testdox prettifies both class and method
        // names (and strips the `Test` suffix from the class), so neither literal in this
        // file appears in that output unchanged.
        self::assertStringContainsString(
            'OK (1 test',
            $testdox,
            'the filtered testdox run did not execute exactly one green test, so its silence about '
            . 'skips proves nothing — ' . self::PROBE_PASSING_NAME . ' no longer names a single '
            . 'passing test of ' . self::PROBE_CLASS . ". output was:\n" . $testdox,
        );

        $result = $this->runScript($this->fixtureFile(
            'zero-skip-testdox.log',
            $testdox . "\n" . self::COUNT_ONLY,
        ));

        self::assertSame(
            4,
            $result['exit'],
            "testdox that skipped NOTHING explains none of the missing names, so the true cause\n"
            . "is the missing detail list. Exit 5 here would tell the reader to leave phpunit.xml\n"
            . "alone about a run whose only fault IS phpunit.xml. stderr:\n" . $result['stderr'],
        );
        self::assertStringContainsString('displayDetailsOnSkippedTests', $result['stderr']);
        self::assertStringNotContainsString(
            'Do NOT change phpunit.xml',
            $result['stderr'],
            'the exoneration sentence may only appear when testdox accounts for EVERY unnamed '
            . 'skip. This is the round-1 defect in mirror image and it must stay dead.',
        );
    }

    /**
     * Cheaper than a whole testdox run and the same defect: the detector greps the WHOLE
     * input for testdox's glyphs, and the documented recipe is `gh run view --log`, which
     * carries every tool's output. One unrelated line used to flip a correct exit 4 into a
     * false exit 5.
     *
     * ⚠ Do NOT delete this as redundant against its ` ↩ ` siblings below. RE-DERIVED for
     * per-run accounting (S352): under per-run attribution the stray glyph (before the
     * banner) is attributed to NO run, so `testdox_skips` stays 0 for the run and the
     * script reports the glyph as "Evidence, not a cause"; the ` ↩ ` siblings differ in
     * the INPUT-WIDE tally that feeds that evidence note — a `✔` leaves it at 0 skips
     * (evidence-only message), a ` ↩ ` raises it and selects the "BOTH causes are in
     * play" note instead. The three assert three different messages on three different
     * branches. The reverse deletion is what actually happened: for three review rounds
     * this `✔` fixture was the ONLY stray-glyph guard, and because it can never reach
     * the attribution arithmetic it could not see the surplus defect that
     * {@see self::test_a_surplus_of_stray_skip_glyphs_does_not_exonerate_phpunit_xml()}
     * now pins.
     */
    public function test_one_stray_line_in_testdox_glyph_format_does_not_hijack_the_diagnosis(): void
    {
        $result = $this->runScript($this->fixtureFile(
            'stray-glyph.log',
            " \u{2714} some other tool says ok\n" . self::COUNT_ONLY,
        ));

        self::assertSame(
            4,
            $result['exit'],
            "one line in testdox's glyph format, from anything at all, must not change the\n"
            . "diagnosis of the run that actually lost its detail list. stderr:\n" . $result['stderr'],
        );
        self::assertStringNotContainsString('Do NOT change phpunit.xml', $result['stderr']);
        self::assertStringContainsString(
            'Evidence, not a cause',
            $result['stderr'],
            'the glyph lines should still be REPORTED — suppressing them would trade a false '
            . 'diagnosis for a missing one',
        );
    }

    /**
     * The sibling of the test above, with testdox's SKIP glyph rather than its pass glyph —
     * kept alongside it, not instead of it, because the two take different paths: `✔`
     * leaves the input-wide skip tally at 0 (evidence-only note), ` ↩ ` raises it and
     * selects the "BOTH causes are in play" note. The `✔` fixture is precisely why the
     * surplus defect below stayed invisible for three rounds, so the glyph that actually
     * feeds the attribution needs its own fixture.
     *
     * RE-DERIVED for per-run accounting (S352): the stray glyph (before the banner) is
     * attributed to NO run, so testdox is credited with NONE of the four missing names —
     * the message says so, names BOTH candidate causes, and `phpunit.xml` stays in play.
     */
    public function test_one_stray_SKIP_glyph_is_credited_at_most_once_and_never_exonerates(): void
    {
        $result = $this->runScript($this->fixtureFile(
            'stray-skip-glyph.log',
            " \u{21A9} some other tool says it skipped something\n" . self::COUNT_ONLY,
        ));

        self::assertSame(
            4,
            $result['exit'],
            "one stray ↩ line cannot account for four lost names, so the run that lost its\n"
            . "detail list is still the diagnosis. stderr:\n" . $result['stderr'],
        );
        self::assertSame([], $result['lines'], 'nothing was named, so nothing may be written');
        self::assertStringNotContainsString('Do NOT change phpunit.xml', $result['stderr']);
        self::assertStringContainsString(
            'BOTH causes are in play',
            $result['stderr'],
            'the glyph is reported and bounded at one, and phpunit.xml is not exonerated',
        );
    }

    /**
     * S345's test engineer proved at RUNTIME that the last surviving member of the
     * false-exoneration family had a live input, and that every input reaching it got a
     * false cause. `testdox_covers` used to be CLAMPED to the shortfall when there were
     * more ` ↩ ` skip glyphs than unnamed skips, which forced `residual` to 0 and printed
     * "Do NOT change phpunit.xml — it is not the cause" about a config that WAS the cause.
     *
     * That branch had no legitimate input at all. A real testdox run cannot produce a
     * surplus: PHPUnit prints one glyph per test result AND counts that same skip in the
     * run's own `Skipped: N` (`SummaryPrinter.php:106`), so genuine testdox output always
     * satisfies `testdox_skips <= missing`. The only inputs that could reach the clamp were
     * therefore FOREIGN glyphs — and the documented recipe is `gh run view <run-id> --log`,
     * a whole-workflow log in which another tool's output is squarely in scope.
     *
     * The input is the test engineer's verbatim reproduction: two stray glyph lines from
     * something else, plus a count-only run that genuinely lost its detail list. The clamp
     * is gone, so the surplus now attributes NOTHING and both candidate causes are named.
     */
    public function test_a_surplus_of_stray_skip_glyphs_does_not_exonerate_phpunit_xml(): void
    {
        $result = $this->runScript($this->fixtureFile(
            'glyph-surplus.log',
            " \u{21A9} something else says skipped\n \u{21A9} and again\n"
            . "PHPUnit 10.5.64\n\nOK, but there were issues!\nTests: 9, Assertions: 12, Skipped: 1.\n",
        ));

        // The premise, asserted separately so a change to the glyph detector cannot turn
        // this test into a measurement of some other input class.
        self::assertStringContainsString(
            '1 skipped test(s) in the run summaries',
            $result['stderr'],
            'this fixture must present exactly ONE unnamed skip, or it is not the surplus class',
        );
        self::assertStringContainsString(
            '2 testdox result line(s) (2 skipped)',
            $result['stderr'],
            'this fixture must present TWO skip glyphs — more than the shortfall — or the '
            . 'surplus branch is not the one under test',
        );

        self::assertSame(
            4,
            $result['exit'],
            "more skip glyphs than unnamed skips is not something a real testdox run can\n"
            . "produce, so the glyph count is unattributable and explains nothing. Exit 5\n"
            . "here is the clamp back: it tells the reader to leave phpunit.xml alone about\n"
            . "an input whose only candidate causes are phpunit.xml and a testdox run that\n"
            . "cannot be located. stderr:\n" . $result['stderr'],
        );
        self::assertSame([], $result['lines'], 'no name was recovered, so nothing may be written');
        self::assertStringNotContainsString(
            'Do NOT change phpunit.xml',
            $result['stderr'],
            'the exoneration sentence may only appear when the skip glyphs match the '
            . 'shortfall exactly. A surplus is evidence of foreign output, not of innocence.',
        );
        self::assertStringContainsString(
            'displayDetailsOnSkippedTests',
            $result['stderr'],
            'phpunit.xml must still be named as a candidate cause — it is the one this '
            . 'input actually supports',
        );
        self::assertStringContainsString(
            'NOT attributable',
            $result['stderr'],
            'the surplus must be REPORTED as unattributable, not silently dropped: '
            . 'suppressing it would trade a false diagnosis for a missing one',
        );
        self::assertStringContainsString(
            'BOTH causes remain in play',
            $result['stderr'],
            'both candidate causes must be named; neither may be ruled out',
        );
    }

    /**
     * AC2a (S352): the last member of the false-exoneration family, the one the clamp
     * removal could not close. Exit 5 used to rest on an EQUALITY of two INPUT-WIDE totals
     * (KNOWN LIMIT 3): one stray ` ↩ ` line beside a count-only `Skipped: 1.` was
     * arithmetically indistinguishable from a genuine testdox run that skipped one, and the
     * script printed "Do NOT change phpunit.xml" about a config that WAS the cause.
     *
     * Per-run segmentation closes it: segment_runs() attributes a glyph only to the run
     * that printed it, and a glyph before any PHPUnit banner is attributed to NO run — so
     * this single count-only run's shortfall has no same-run glyphs to mark it as testdox,
     * and the exit-5 branch cannot be reached. The input falls to exit 4 naming
     * phpunit.xml, with the stray glyph reported as evidence only (never exoneration).
     * A glyph AFTER a run's terminating summary line is attributed to NO run the same
     * way, because the segment is flushed and closed AT the totals line or
     * `No tests executed!` — {@see
     * self::test_a_stray_skip_glyph_after_a_runs_terminating_summary_is_attributed_to_no_run()}
     * (round-1 review finding 1).
     */
    public function test_ac2a_one_stray_skip_glyph_beside_a_count_only_run_cannot_reach_exit_5(): void
    {
        $result = $this->runScript($this->fixtureFile(
            'ac2a-stray-glyph-countonly.log',
            " \u{21A9} some other tool says skipped\n" . $this->countOnlyRun(1),
        ));

        self::assertSame(
            4,
            $result['exit'],
            "one stray ↩ beside a count-only Skipped: 1 is NOT a testdox run: the glyph is\n"
            . "attributed to no run, so exit 5 (the testdox verdict) must not be\n"
            . "taken. This exact input exited 5 under input-wide sums (KNOWN LIMIT 3); per-run\n"
            . "attribution is what AC2a closes. stderr:\n" . $result['stderr'],
        );
        self::assertSame([], $result['lines'], 'no name was recovered, so nothing may be written');
        self::assertStringNotContainsString(
            'Do NOT change phpunit.xml',
            $result['stderr'],
            'the exoneration sentence may only appear when the skip glyphs belong to the SAME '
            . 'run as the shortfall. A foreign glyph is evidence, never exoneration.',
        );
        self::assertStringContainsString(
            'displayDetailsOnSkippedTests',
            $result['stderr'],
            'phpunit.xml must still be named as a candidate cause — it is the one this input '
            . 'actually supports',
        );
        self::assertStringContainsString(
            'attributed to this run',
            $result['stderr'],
            'the message must state that the stray glyph is not attributed to this run, or '
            . 'the fixture cannot tell per-run attribution from the input-wide sums it '
            . 'replaced',
        );
    }

    /**
     * Round-1 review finding 1 (S352 fix round 1): the AC2a claim "stray glyphs cannot
     * reach exit 5 whatever their count" held only for glyphs BEFORE any banner. A glyph
     * AFTER a run's terminating summary line was still attributed to that run — the
     * segment stayed open past the `Tests: ...` totals line, so `testdox_skips` picked
     * the glyph up and the run's own arithmetic said testdox, printing "Do NOT change
     * phpunit.xml" about a count-only run whose list phpunit.xml HAD lost. Real testdox
     * glyphs always precede the summary (a glyph is printed per test result, the
     * summary comes last), so a post-summary glyph is foreign by construction.
     *
     * The segment is now flushed and CLOSED at its last terminating line (the totals
     * line or `No tests executed!`), so this exact input exits 4 with a truthful
     * message: the run has zero attributed glyphs and phpunit.xml stays in play.
     * Mutation-proof: reverting the flush means the post-summary glyph is attributed to
     * the run again and this input exits 5 with the false exoneration.
     */
    public function test_a_stray_skip_glyph_after_a_runs_terminating_summary_is_attributed_to_no_run(): void
    {
        $result = $this->runScript($this->fixtureFile(
            'post-summary-stray-glyph.log',
            "PHPUnit 10.5.64\n\nOK, but there were issues!\n"
            . "Tests: 9, Assertions: 12, Skipped: 1.\n"
            . " \u{21A9} some other tool says skipped\n",
        ));

        self::assertSame(
            4,
            $result['exit'],
            "a ↩ after the run's terminating summary is foreign output, not a testdox\n"
            . "verdict: the segment is closed AT the totals line, so the run has no\n"
            . "attributed glyphs and the missing list is phpunit.xml's fault. Exit 5 here\n"
            . "is the pre-fix false exoneration. stderr:\n" . $result['stderr'],
        );
        self::assertSame([], $result['lines'], 'no name was recovered, so nothing may be written');
        self::assertStringContainsString(
            '0 testdox skip glyph(s) present',
            $result['stderr'],
            'the run must report ZERO attributed glyphs — the post-summary glyph is '
            . 'attributed to no run, exactly like a pre-banner one',
        );
        self::assertStringNotContainsString('Do NOT change phpunit.xml', $result['stderr']);
        self::assertStringContainsString(
            'displayDetailsOnSkippedTests',
            $result['stderr'],
            'phpunit.xml must still be named as the candidate cause — the one this input '
            . 'actually supports',
        );
        self::assertStringContainsString(
            'attributed to this run',
            $result['stderr'],
            'the evidence note must state that the stray glyph is not attributed to this run',
        );
    }

    /**
     * Round-2 review finding 1 (S352 fix round 2): the round-1 flush closes the segment
     * AT the terminating summary line, but the detail-list header branches did not get
     * the same `if (!open) open_run("")` guard the summary branch has — so a list header
     * + entry AFTER a closed segment accumulated into the closed run's already-flushed
     * `declared`/`extracted` and was silently dropped, with the run's verdict already
     * passed: exit 0, a set missing the post-flush names. Pre-segmentation the same
     * shape stayed open and hit `declared > summarised` → exit 3; the round-1 flush
     * traded that loud refusal for a silent one. The guard re-opens an implicit run for
     * the post-close list, which then has no terminating summary and is REFUSED
     * (exit 2). Mutation-proof: reverting the guard makes this input exit 0 again.
     */
    public function test_list_content_after_a_closed_run_is_refused_not_quietly_dropped(): void
    {
        $result = $this->runScript($this->fixtureFile(
            'post-summary-list.log',
            "PHPUnit 10.5.64\n\nThere was 1 skipped test:\n\n"
            . "1) Phlix\Tests\Unit\Alpha\AlphaTest::testGamma\nreason\n\n"
            . "OK, but there were issues!\nTests: 9, Assertions: 12, Skipped: 1.\n\n"
            . "There was 1 skipped test:\n\n"
            . "1) Phlix\Tests\Unit\Beta\BetaTest::testDelta\nreason\n",
        ));

        self::assertSame(
            2,
            $result['exit'],
            "a list header + entry after a run's terminating summary is foreign output,\n"
            . "not part of the closed run: it must open a fresh implicit run that fails\n"
            . "loudly (no summary) instead of silently exiting 0 with a set missing the\n"
            . "post-flush names. stderr:\n" . $result['stderr'],
        );
        self::assertSame([], $result['lines'], 'the set would be PARTIAL, so nothing may be written');
        self::assertStringContainsString(
            'run 2: no PHPUnit terminating summary line was seen',
            $result['stderr'],
            'the post-close list must be attributed to a fresh run and refused for having no '
            . 'summary, not silently dropped into the closed run',
        );
    }

    /**
     * The middle case RE-DERIVED for per-run accounting (S352). The input-wide "testdox
     * explains SOME of the shortfall" shape is unreachable: each run is judged on its own
     * arithmetic, so the testdox run's shortfall is fully explained by ITS OWN glyphs
     * (exit 5, and "Do NOT change phpunit.xml" is correct for IT) while the count-only
     * run's lost list is a separate exit-4 diagnosis naming phpunit.xml. The first failing
     * run — the testdox run — sets the exit code, and every failing run is named.
     */
    public function test_a_testdox_run_and_a_count_only_run_get_separate_per_run_diagnoses(): void
    {
        $testdox = $this->runRealPhpunit([$this->writeOneTestSkipProbe(), '--testdox']);
        $this->assertTheFixtureStillSkipsExactlyOneTest($testdox);

        $result = $this->runScript($this->fixtureFile(
            'partial-testdox.log',
            $testdox . "\n" . self::COUNT_ONLY,
        ));

        self::assertSame(
            5,
            $result['exit'],
            "per-run accounting: the testdox run's own shortfall is matched one-for-one by its\n"
            . "own glyphs (exit 5), and the count-only run's lost list is diagnosed separately\n"
            . "(exit 4). The input-wide 'explains only part of the shortfall' shape no longer\n"
            . "exists. stderr:\n" . $result['stderr'],
        );
        self::assertSame([], $result['lines'], 'no set may be written while any run is missing names');
        self::assertStringContainsString('per-run accounting', $result['stderr']);
        self::assertStringContainsString('failing run #1', $result['stderr']);
        self::assertStringContainsString(
            'Do NOT change phpunit.xml',
            $result['stderr'],
            'run 1 is a genuine testdox run, so for IT the exoneration is correct — the false '
            . 'input-wide exoneration is what per-run accounting removed',
        );
        self::assertStringContainsString('failing run #2', $result['stderr']);
        self::assertStringContainsString(
            'displayDetailsOnSkippedTests',
            $result['stderr'],
            'run 2 is a genuine count-only run, so for IT phpunit.xml IS the cause',
        );
    }

    /**
     * AC1 (S352): the per-run proof built from TWO runs. Run A over-declares — a
     * suite-skip run publishes 1 detail-list entry and NO `Skipped: N` term of its own
     * (the legacy 10.5-era `No tests executed!` shape, declared 1 > summarised 0). Run B
     * under-declares — a real
     * `--testdox` run counts its skip in `Skipped: N` and can never name it (declared 0 <
     * summarised 1). Input-wide sums could net the pair to a code that is right for the sum
     * and wrong for both runs; per-run accounting refuses and NAMES the failing run (run B,
     * the testdox run, exit 5 — never exit 0). Deleting the `run_count >= 2` segmentation
     * branch makes this input fall back to input-wide sums, where no run is named at all.
     */
    public function test_ac1_a_multi_run_input_where_run_a_over_declares_and_run_b_under_declares_names_run_b(): void
    {
        // Run A over-declares: 1 detail-list entry and no totals line, so its declared count
        // has no `Skipped: N` term to match. LEGACY form on 12.5.50 — a live suite-skip run
        // publishes totals now (re-anchored in the arms above), and the shape that still
        // arrives this way is a pre-12 CI log, which this guard reads by design.
        $runA = $this->legacySuiteSkipNoTotalsLog(1);
        self::assertStringContainsString(
            'No tests executed!',
            $runA,
            'run A must be the no-totals shape (declared > summarised with no Skipped: N term), '
            . 'or this fixture is not the over-declaring half of the AC1 pair',
        );
        self::assertStringNotContainsString('Tests: ', $runA, 'run A must publish no totals line');

        // Run B under-declares: a real testdox run counts its skip in `Skipped: N` and can
        // never name it, so declared (0) < summarised (1).
        $runB = $this->runRealPhpunit([$this->writeOneTestSkipProbe(), '--testdox']);
        $this->assertTheFixtureStillSkipsExactlyOneTest($runB);
        self::assertStringNotContainsString(
            'skipped test:',
            $runB,
            'premise: testdox never names a skipped test (Facade.php:218-225), so run B really '
            . 'under-declares',
        );

        $result = $this->runScript($this->fixtureFile('ac1-over-under.log', $runA . "\n" . $runB));

        self::assertNotSame(
            0,
            $result['exit'],
            "run A over-declares and run B under-declares, so the pair must NEVER net to exit 0\n"
            . "(that would hand comm a set short by run B's name). stderr:\n" . $result['stderr'],
        );
        self::assertSame(
            5,
            $result['exit'],
            "run B (the testdox run) is the first failing run and must set the exit code.\n"
            . "stderr:\n" . $result['stderr'],
        );
        self::assertSame([], $result['lines'], 'no partial set may be written');
        self::assertStringContainsString('per-run accounting', $result['stderr']);
        self::assertStringContainsString(
            'failing run #2',
            $result['stderr'],
            'the failing run must be NAMED (run B, the testdox run) — the input-wide sums name '
            . 'no run at all, which is the shape deleting the segmentation would restore',
        );
        self::assertStringNotContainsString(
            'failing run #1',
            $result['stderr'],
            'run A (the no-totals run) is legitimate on its own and must not be blamed',
        );
        self::assertStringContainsString('Do NOT change phpunit.xml', $result['stderr']);
    }

    /**
     * Round-2 finding 5: `No tests executed!` anywhere in the input used to switch the
     * over-count check off for the whole input, so a genuinely drifting second run rode in
     * free. The allowance is now bounded by what the no-totals runs themselves declared.
     */
    public function test_a_no_totals_run_does_not_excuse_over_counting_elsewhere_in_the_same_log(): void
    {
        // LEGACY form (10.5-era): a suite-skip run with a declared list and no totals line.
        // On 12.5.50 the real binary prints totals for this shape; the no-totals logs this
        // allowance exists for are pre-12 CI logs, so the fixture carries the legacy banner.
        $alone = $this->legacySuiteSkipNoTotalsLog(1);
        self::assertStringContainsString('No tests executed!', $alone, 'the legacy shape must publish no totals');

        // Control: on its own, the no-totals shape is legitimate and must still pass.
        $control = $this->runScript($this->fixtureFile('nototals-alone.log', $alone));
        self::assertSame(0, $control['exit'], $control['stderr']);
        self::assertSame(
            ['SUITE:Phlix\Tests\Scratch\S345SuiteSkipProbeTest'],
            $control['lines'],
            'the allowance must not swallow the declared name itself',
        );

        // A second run in the same log declaring 2 while its summary says 1 is real drift,
        // and the first run's missing totals line does not explain it.
        $over = "PHPUnit 10.5.64\n\nThere were 2 skipped tests:\n\n"
            . "1) Phlix\Tests\Unit\Alpha\AlphaTest::testGamma\nreason\n\n"
            . "2) Phlix\Tests\Unit\Beta\BogusTest::testBogus\nreason\n\n"
            . "OK, but some tests were skipped!\nTests: 9, Assertions: 12, Skipped: 1.\n";

        $result = $this->runScript($this->fixtureFile('nototals-plus-drift.log', $alone . "\n" . $over));

        self::assertSame(
            3,
            $result['exit'],
            "the `No tests executed!` allowance must be BOUNDED by what those runs declared (1\n"
            . "here), not switched off for the whole input — otherwise a bogus name rides in on\n"
            . "exit 0. stderr:\n" . $result['stderr'],
        );
        self::assertSame([], $result['lines'], 'no set may be written when the numbers do not add up');
        self::assertStringContainsString('leaving 1 unexplained', $result['stderr']);
    }

    /**
     * Round-3 finding 1, measured verbatim — RE-DERIVED for per-run accounting (S352).
     * The input-wide sums used to let the `No tests executed!` run's declared entries
     * cancel a DIFFERENT run's lost names, shrinking the shortfall to what testdox could
     * carry and printing "Do NOT change phpunit.xml" about a log that also contained a
     * count-only run whose list phpunit.xml HAD genuinely lost. Per-run accounting makes
     * that family unreachable: the suite-skip run is judged alone (its 2 declared entries
     * have no `Skipped: N` term of their own and can no longer pay for anything) and each
     * failing run gets its own diagnosis. The first failing run is the testdox run (exit 5
     * — for IT the exoneration is correct, because its own glyphs match its own shortfall);
     * the count-only run fails on its own (exit 4) and phpunit.xml stays named for IT.
     *
     * All three halves stay real inputs: a LEGACY two-suite no-totals log (declared 2,
     * summarised 0 — the 10.5-era shape; on 12.5.50 the live binary publishes totals for
     * that, so this form arrives as a pre-12 CI log, which this guard reads by design), a
     * real `--testdox` run over a two-skip class (summarised 2, `↩`×2),
     * and master's own pre-S345 count-only shape for the third.
     */
    public function test_per_run_accounting_judges_a_no_totals_run_alone_and_names_each_failing_run(): void
    {
        // LEGACY form (10.5-era) — see legacySuiteSkipNoTotalsLog(): on 12.5.50 a live
        // two-suite run publishes totals, so this no-totals shape arrives as a pre-12 log.
        $suites = $this->legacySuiteSkipNoTotalsLog(2);

        // Premises, each with its own message, so a broken fixture never reads as a broken script.
        self::assertStringContainsString(
            'There were 2 skipped test suites:',
            $suites,
            'this input is not the no-totals two-suite shape any more — regenerate the fixture, '
            . 'do not touch phpunit.xml',
        );
        self::assertStringNotContainsString('Tests: ', $suites, 'this shape publishes no totals line');

        $testdox = $this->runRealPhpunit([$this->writeTwoTestSkipProbe(), '--testdox']);
        self::assertStringContainsString(
            'Skipped: 2',
            $testdox,
            'the two-skip probe no longer skips two tests, so testdox cannot be the thing that '
            . 'over-carries the shortfall here',
        );
        self::assertSame(
            2,
            preg_match_all('/^ \x{21A9} /mu', $testdox),
            'testdox must print one ↩ glyph per skipped TEST, or this fixture is not measuring '
            . 'the attribution clamp',
        );

        $result = $this->runScript($this->fixtureFile(
            'nototals-testdox-countonly.log',
            $suites . "\n" . $testdox . "\n" . $this->countOnlyRun(2),
        ));

        self::assertSame(
            5,
            $result['exit'],
            "per-run accounting judges each run independently: the suite-skip run's 2 declared\n"
            . "entries have no Skipped: N term of their own, so they cannot offset ANY other run\n"
            . "(that netting family is unreachable). The first failing run is run 2, a GENUINE\n"
            . "testdox run (exit 5 — its own glyphs match its own shortfall), and run 3's lost\n"
            . "list is diagnosed on its own (exit 4). stderr:\n" . $result['stderr'],
        );
        self::assertSame([], $result['lines'], 'no set may be written while any run is missing names');
        self::assertStringContainsString('per-run accounting', $result['stderr']);
        self::assertStringContainsString('failing run #2', $result['stderr']);
        self::assertStringContainsString(
            'Do NOT change phpunit.xml',
            $result['stderr'],
            'run 2 is a genuine testdox run, so ITS diagnosis is the testdox one — the false '
            . 'exoneration of an input-wide sum is what per-run accounting removed',
        );
        self::assertStringContainsString('failing run #3', $result['stderr']);
        self::assertStringContainsString(
            'displayDetailsOnSkippedTests',
            $result['stderr'],
            'run 3 is a genuine count-only run, so ITS diagnosis must still name phpunit.xml',
        );
    }

    /**
     * Round-3 finding 2, measured verbatim, and the worst outcome the exit contract exists to
     * prevent: the SAME input-wide sum, with no `--testdox` anywhere, made the script hand `comm`
     * a set short by one name and exit 0 — silent loss reported as success. The second run alone
     * is a correct exit 4.
     */
    public function test_a_no_totals_run_does_not_turn_a_count_only_runs_lost_names_into_exit_0(): void
    {
        // LEGACY form (10.5-era, see legacySuiteSkipNoTotalsLog()): on 12.5.50 a live
        // suite-skip run publishes totals, so the no-totals logs this contract judges are
        // pre-12 CI logs — the inputs this guard reads on purpose.
        $alone = $this->legacySuiteSkipNoTotalsLog(1);
        self::assertStringContainsString(
            'No tests executed!',
            $alone,
            'this fixture is not the no-totals shape it must be',
        );

        // Control: the same run on its own is legitimate and must still emit its name at exit 0.
        $control = $this->runScript($this->fixtureFile('nototals-only.log', $alone));
        self::assertSame(0, $control['exit'], $control['stderr']);
        self::assertSame(['SUITE:Phlix\Tests\Scratch\S345SuiteSkipProbeTest'], $control['lines']);

        // Control: the count-only run on its own is a correct exit 4.
        $lost = $this->runScript($this->fixtureFile('countonly-1.log', $this->countOnlyRun(1)));
        self::assertSame(4, $lost['exit'], $lost['stderr']);

        $result = $this->runScript($this->fixtureFile(
            'nototals-plus-countonly.log',
            $alone . "\n" . $this->countOnlyRun(1),
        ));

        self::assertSame(
            4,
            $result['exit'],
            "concatenating the two must not cancel them out: exit 0 here writes a set that is\n"
            . "short by the count-only run's name, which is the one outcome this contract exists\n"
            . "to prevent. stderr:\n" . $result['stderr'],
        );
        self::assertSame(
            [],
            $result['lines'],
            'a set that is short by a name must NOT be written — `comm` cannot tell it from a '
            . 'complete one',
        );
        self::assertStringContainsString('displayDetailsOnSkippedTests', $result['stderr']);
    }

    /**
     * The README's headline recipe is a PIPE (`./vendor/bin/phpunit 2>&1 | scripts/...`), and
     * every other test here hands the script a FILE argument instead. That left the stdin path
     * — the only form the documentation tells anyone to use — with no test at all: changing the
     * `${1:--}` default so that stdin is never read left all 29 tests green (measured).
     */
    public function test_the_documented_stdin_pipeline_yields_the_same_set_as_a_file_argument(): void
    {
        $output = $this->runRealPhpunit([$this->writeOneTestSkipProbe()]);
        $this->assertTheFixtureStillSkipsExactlyOneTest($output);

        $log = $this->fixtureFile('pipe.log', $output);

        $viaArgument = $this->runScript($log);
        $viaStdin = $this->runScriptPipedFrom($log);

        self::assertSame(0, $viaStdin['exit'], 'the documented pipe form must work: ' . $viaStdin['stderr']);
        self::assertSame([self::PROBE_SKIPPED_NAME], $viaStdin['lines'], $viaStdin['stderr']);
        self::assertSame(
            $viaArgument['lines'],
            $viaStdin['lines'],
            'the pipe and the file argument must produce the SAME set, or the documented recipe '
            . 'and the tested one are two different tools',
        );
    }

    /**
     * `--help` must be answered without reading stdin and without writing to stdout: the
     * documented form has no argument, so a regression that treats `--help` as a FILENAME
     * would either wait on an inherited terminal or emit usage text into the name set, where
     * `comm` cannot tell prose from a skipped test.
     */
    public function test_the_help_flags_are_answered_on_stderr_and_never_pollute_the_set(): void
    {
        foreach (['-h', '--help'] as $flag) {
            $result = $this->runScriptWithArgv([$flag]);

            self::assertSame(0, $result['exit'], $flag . ' must exit 0: ' . $result['stderr']);
            self::assertSame('', $result['stdout'], $flag . ': usage text on stdout would be read as a NAME');
            self::assertStringContainsString('usage: skipped-test-names.sh', $result['stderr'], $flag);
            self::assertStringContainsString(
                '0/2/3/4/5/6',
                $result['stderr'],
                $flag . ': the usage must point at the exit contract, which is the only place the '
                . 'refusal codes are documented',
            );
        }
    }

    /**
     * A FILE argument that cannot be opened has its own exit-2 message, and it must not be
     * reported as "this is not PHPUnit output": that cause sends the reader to re-run PHPUnit
     * when the log was never opened at all. Deleting the guard keeps exit 2 and swaps in the
     * wrong cause, and all 29 earlier tests stayed green under exactly that mutation.
     */
    public function test_a_file_argument_that_cannot_be_read_is_named_rather_than_called_junk(): void
    {
        $missing = $this->tmpDir . '/never-written.log';
        self::assertFileDoesNotExist($missing);

        $result = $this->runScriptWithArgv([$missing]);

        self::assertSame(2, $result['exit'], $result['stderr']);
        self::assertSame('', $result['stdout'], 'nothing may be written to the set from an unreadable input');
        self::assertStringContainsString('cannot read', $result['stderr']);
        self::assertStringContainsString(
            $missing,
            $result['stderr'],
            'the refusal must name the path it could not read',
        );
        self::assertStringNotContainsString(
            'no PHPUnit result summary',
            $result['stderr'],
            'an unopenable path is not "the wrong kind of input" — naming that cause sends the '
            . 'reader to check the command that produced the log instead of the path',
        );
    }

    /**
     * The denominators on stderr are the whole defence against a parser that matched NOTHING
     * reading as a pass, and nothing asserted that they are printed: replacing that `printf`
     * with `true` left all 29 earlier tests green (measured). Asserted on the POPULATED and on
     * the EMPTY set, because the empty one is the case a reader has to be able to audit.
     */
    public function test_the_denominators_are_printed_for_a_populated_and_for_an_empty_set(): void
    {
        $populated = $this->runScript($this->fixtureFile('denominators.log'));

        self::assertSame(0, $populated['exit'], $populated['stderr']);
        self::assertCount(4, $populated['lines'], $populated['stderr']);
        self::assertStringContainsString('4 skipped test(s) in the run summaries', $populated['stderr']);
        self::assertStringContainsString('4 declared by the detail lists', $populated['stderr']);
        self::assertStringContainsString(
            count($populated['lines']) . ' name(s) extracted',
            $populated['stderr'],
            'the number of names emitted must be printed beside the number PHPUnit declared, or '
            . 'a set short by one cannot be spotted at all',
        );

        $empty = $this->runScript($this->fixtureFile(
            'nothing.log',
            "PHPUnit 10.5.64\n\nOK (9 tests, 12 assertions)\n",
        ));

        self::assertSame(0, $empty['exit'], $empty['stderr']);
        self::assertSame([], $empty['lines']);
        self::assertStringContainsString(
            '0 name(s) extracted',
            $empty['stderr'],
            'an empty set must still publish its denominators, or it is indistinguishable from a '
            . 'parser that matched nothing',
        );
        self::assertStringContainsString(
            '1 PHPUnit result summary line(s) seen',
            $empty['stderr'],
            'the positive control must be printed with the empty set, not only used internally',
        );
    }

    /**
     * The falsifiability control for the whole step, which nothing else here supplies: does
     * the attribute actually CAUSE the naming? Every other real-binary test runs WITH it, so
     * all of them would still pass if PHPUnit named skipped tests by default and the attribute
     * were decoration — a correct guard on a config that guards nothing. Measured against a
     * generated config that differs from its own control by that one attribute and nothing
     * else, with the real binary on both sides.
     */
    public function test_the_config_attribute_is_what_makes_the_real_binary_name_a_skip(): void
    {
        $with = $this->runRealPhpunitWithConfig($this->writeProbeConfig(true), [$this->writeOneTestSkipProbe()]);
        $without = $this->runRealPhpunitWithConfig($this->writeProbeConfig(false), [$this->writeOneTestSkipProbe()]);

        // Both runs skip the same single test and both publish the same COUNT, so a count
        // comparison cannot tell them apart. That is the whole reason names were needed.
        self::assertStringContainsString('Skipped: 1', $with, 'premise: the control run skips exactly one test');
        self::assertStringContainsString(
            'Skipped: 1',
            $without,
            'premise: dropping the attribute must change only the NAMES, not the count — if the '
            . 'count moved too, this pair is measuring something else',
        );

        self::assertStringContainsString(
            'skipped test:',
            $with,
            'premise: with the attribute the real binary prints the skipped-details list',
        );
        self::assertStringNotContainsString(
            'skipped test:',
            $without,
            'PHPUnit named the skipped test WITHOUT displayDetailsOnSkippedTests, so the attribute '
            . 'this step installs is decoration and the guard on it guards nothing. Re-derive the '
            . 'mechanism before trusting anything else in this file.',
        );

        $named = $this->runScript($this->fixtureFile('attribute-on.log', $with));
        self::assertSame(0, $named['exit'], $named['stderr']);
        self::assertSame([self::PROBE_SKIPPED_NAME], $named['lines'], $named['stderr']);

        $lost = $this->runScript($this->fixtureFile('attribute-off.log', $without));
        self::assertSame(4, $lost['exit'], $lost['stderr']);
        self::assertSame([], $lost['lines'], 'no set may be written when the names were never printed');
        self::assertStringContainsString('displayDetailsOnSkippedTests', $lost['stderr']);
    }

    // ---------------------------------------------------------------------------------
    // helpers
    // ---------------------------------------------------------------------------------

    /**
     * Master's own pre-S345 shape: a run that publishes a skip COUNT and no detail list at all.
     */
    private function countOnlyRun(int $skipped): string
    {
        return "PHPUnit 10.5.64\n\nOK, but there were issues!\n"
            . 'Tests: 9, Assertions: 12, Skipped: ' . $skipped . ".\n";
    }

    /**
     * A LEGACY (PHPUnit 10.5-era) log of the shape the real binary NO LONGER produces:
     * skipped test suites published their detail list but NO totals line
     * (`No tests executed!`). Re-measured on 12.5.50 a suite skip counts towards
     * `Skipped: N` beside a full totals line (see the re-anchored real-binary arms
     * above), so this public shape survives only in pre-12 CI logs — and this guard
     * deliberately reads old logs on purpose (`gh run view <id> --log` over historical
     * runs). These tests drive the nototals-allowance arithmetic with the legacy form so
     * that arm stays under test rather than going vacuous with the era.
     *
     * @param int<1, max> $suites
     */
    private function legacySuiteSkipNoTotalsLog(int $suites): string
    {
        $log = "PHPUnit 10.5.64\n\n";
        $log .= $suites === 1
            ? "There was 1 skipped test suite:\n\n"
            : 'There were ' . $suites . " skipped test suites:\n\n";

        for ($i = 1; $i <= $suites; $i++) {
            $log .= $i . ') Phlix\\Tests\\Scratch\\S345SuiteSkipProbe'
                . ($i === 2 ? 'B' : '') . "Test\nlegacy suite skip\n\n";
        }

        return $log . "No tests executed!\n";
    }

    /**
     * The premise every real-binary expectation below rests on, asserted with its OWN
     * message: the probe from {@see self::writeOneTestSkipProbe()} still skips exactly
     * one test.
     *
     * Round 2 of this step's review found three of those tests failing with "phpunit.xml is
     * not reaching it" when the likelier cause was the fixture's own skip disappearing —
     * which has nothing to do with `phpunit.xml`. That is precisely what S452 did to the
     * production file this used to borrow, and it is why the fixture is minted here: the
     * premise can no longer be edited away by unrelated work. `Skipped: N` is printed
     * whatever the config says (`SummaryPrinter.php`), so this check stays independent of
     * the thing under test.
     */
    private function assertTheFixtureStillSkipsExactlyOneTest(string $output): void
    {
        self::assertStringContainsString(
            'Skipped: 1',
            $output,
            self::PROBE_CLASS . ' no longer skips exactly one test, so every expectation '
            . 'in this test is measuring something else. This is NOT a phpunit.xml problem: '
            . 'the count is printed whatever the config says. Restore the single '
            . "unconditional markTestSkipped() in the probe. Output was:\n" . $output,
        );
    }

    /**
     * The script with its comment lines removed, so an assertion about the script's
     * BEHAVIOUR cannot be satisfied by the script's own prose. Round 2 of this step's
     * review found the byte-order fallback passing on the header's copy-paste one-liner.
     */
    private function scriptCode(): string
    {
        $code = [];

        foreach (explode("\n", (string) file_get_contents(self::SCRIPT)) as $line) {
            if (!str_starts_with(ltrim($line), '#')) {
                $code[] = $line;
            }
        }

        $joined = implode("\n", $code);

        // Anti-vacuity: stripping must leave the script, not empty it.
        self::assertStringContainsString('set -uo pipefail', $joined, 'comment stripping ate the script');
        self::assertStringNotContainsString('THE ONE-LINER', $joined, 'the header comment survived stripping');

        return $joined;
    }

    /**
     * Every workflow file in a directory. GitHub Actions accepts BOTH `.yml` and `.yaml`,
     * and a glob that sees only one of them is a guard with a hole in it.
     *
     * @return list<string>
     */
    private function workflowFiles(string $dir): array
    {
        $files = [
            ...(glob($dir . '/*.yml') ?: []),
            ...(glob($dir . '/*.yaml') ?: []),
        ];

        sort($files);

        return array_values($files);
    }

    /**
     * Every `run:` scalar of every step of every job in one workflow's SOURCE.
     *
     * Parsed, not grepped: a parse drops YAML comments (so the S345 prose that explains
     * why `--testdox` is banned cannot be mistaken for a command) and keeps a `run: |`
     * block whole, which is what makes folding its continuations possible.
     *
     * @return list<string>
     */
    private function runScalars(string $yaml): array
    {
        $parsed = Yaml::parse($yaml);
        self::assertIsArray($parsed, 'workflow does not parse as YAML');

        $out = [];

        foreach ((is_array($parsed['jobs'] ?? null) ? $parsed['jobs'] : []) as $job) {
            if (!is_array($job) || !is_array($job['steps'] ?? null)) {
                continue;
            }

            foreach ($job['steps'] as $step) {
                if (is_array($step) && is_string($step['run'] ?? null)) {
                    $out[] = $step['run'];
                }
            }
        }

        return $out;
    }

    /**
     * A shell body split into LOGICAL command lines: `\`-continuations folded into one
     * line, and any unquoted `#` comment removed.
     *
     * Both halves are load-bearing. Without the folding, `--testdox` on its own
     * continuation line is invisible to a per-line check. Stripping at the FIRST `#`
     * regardless of quoting (the previous version) hides the rest of a command that
     * legitimately contains one, e.g. `--filter '#[Group]'`.
     *
     * @return list<string>
     */
    private function logicalCommandLines(string $shell): array
    {
        // Fold `\` + newline (plus the continuation's leading indent) into a single space.
        $folded = preg_replace('/\\\\\n\s*/', ' ', $shell) ?? $shell;

        $out = [];

        foreach (explode("\n", $folded) as $line) {
            $out[] = $this->commentStripped($line);
        }

        return $out;
    }

    /**
     * One line with any unquoted `#` comment removed. Load-bearing on both sides:
     * the shell-body splitter uses it so a `#` inside a quoted argument survives,
     * and the whole-file AC3 scan uses it so YAML comment lines carrying the word
     * `--testdox` (which the real workflows do, explaining why the flag is banned)
     * cannot satisfy the ban. Stripping at the FIRST `#` regardless of quoting
     * would hide the rest of a command that legitimately contains one, e.g.
     * `--filter '#[Group]'`.
     */
    private function commentStripped(string $line): string
    {
        $quote = '';
        $code = '';

        foreach (str_split($line === '' ? ' ' : $line) as $index => $char) {
            if ($quote !== '') {
                $quote = $char === $quote ? '' : $quote;
            } elseif ($char === '"' || $char === "'") {
                $quote = $char;
            } elseif ($char === '#' && ($index === 0 || preg_match('/\s/', $line[$index - 1]) === 1)) {
                break;
            }

            $code .= $char;
        }

        return trim($code);
    }

    /**
     * Every place in one workflow file's source where `--testdox` appears on a
     * non-comment line, PROVIDED the file invokes PHPUnit at all (AC3, S352).
     *
     * The pre-AC3 ban needed `phpunit` and the `--testdox` token on the SAME
     * folded command line, and round-3 finding 5 measured five ways around that: a
     * shell variable (`DOX=--testdox`), an `env:` value, a `matrix` expansion, a
     * composite action file (which has no `jobs:` for the old parser to descend
     * into) and a reusable-workflow `uses:`. The ban is now whole-file: once
     * {@see self::workflowInvokesPhpunit()} decides the file can run PHPUnit, every
     * non-comment line is searched, so the flag is caught wherever it is smuggled,
     * not only where the command is assembled.
     *
     * `--testdox` is matched as a whitespace-delimited TOKEN, so `--testdox-html`
     * and `--testdox-text` — logging targets that do not put PHPUnit into testdox
     * output mode (Cli/Builder.php:851-862) — are not false positives.
     *
     * @return list<string>
     */
    private function testdoxOffenders(string $yaml, string $label): array
    {
        if (!$this->workflowInvokesPhpunit($yaml)) {
            return [];
        }

        $out = [];

        foreach (explode("\n", $yaml) as $line) {
            if ($this->lineCarriesTestdoxToken($line)) {
                $out[] = $label . ': ' . trim($line);
            }
        }

        return $out;
    }

    /**
     * Whether a workflow file can invoke PHPUnit at all — the AC3 gate for the
     * whole-file scan. Direct `run:` scalars (job steps and composite-action
     * steps) that mention phpunit, or a reusable-workflow `uses:` — the only
     * `uses:` form that provably delegates to another workflow FILE, which is how
     * PHPUnit reaches the run in that file. Plain action references
     * (`actions/checkout@v4`) do not gate, so a workflow that never runs PHPUnit
     * is not searched.
     */
    private function workflowInvokesPhpunit(string $yaml): bool
    {
        foreach ([...$this->runScalars($yaml), ...$this->compositeRunScalars($yaml)] as $run) {
            if (str_contains($run, 'phpunit')) {
                return true;
            }
        }

        foreach ($this->usesScalars($yaml) as $uses) {
            if (str_contains($uses, '.github/workflows/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether one raw workflow line carries the `--testdox` TOKEN after comment
     * stripping. The regex is a token match, not a substring match: `--testdox`
     * must be bounded on the left by anything except a word char or `-`, and on
     * the right by anything except a word char, `-` or `=`. That keeps
     * `--testdox-html` and `--testdox-text` (logging targets —
     * Cli/Builder.php:851-862 does not set testdox OUTPUT mode for them) and
     * `--testdox=1` (rejected by PHPUnit itself) out, while still seeing the token
     * after `=` (`DOX=--testdox`), inside a YAML flow list (`dox: [--testdox]`)
     * and quoted.
     */
    private function lineCarriesTestdoxToken(string $line): bool
    {
        return preg_match('/(?<![\w-])--testdox(?![-\w=])/', $this->commentStripped($line)) === 1;
    }

    /**
     * Every `run:` scalar of a composite action's own `runs:` block. The OLD ban
     * never saw these files at all: {@see self::runScalars()} only descends into
     * `jobs:`, and an action.yml has none — so a composite action was a free
     * corridor for `--testdox` (S352 round-3 finding 5).
     *
     * @return list<string>
     */
    private function compositeRunScalars(string $yaml): array
    {
        $parsed = Yaml::parse($yaml);
        self::assertIsArray($parsed, 'workflow does not parse as YAML');

        $runs = is_array($parsed['runs'] ?? null) ? $parsed['runs'] : [];
        $out = [];

        foreach ((is_array($runs['steps'] ?? null) ? $runs['steps'] : []) as $step) {
            if (is_array($step) && is_string($step['run'] ?? null)) {
                $out[] = $step['run'];
            }
        }

        return $out;
    }

    /**
     * Every `uses:` reference in a workflow — at the JOB level (a reusable
     * workflow) or in a step (a composite action). A file whose only PHPUnit
     * "invocation" is a reusable-workflow `uses:` has no `run:` scalar for the old
     * ban to read (S352 round-3 finding 5), so the widened ban needs these to
     * decide the file invokes PHPUnit at all.
     *
     * @return list<string>
     */
    private function usesScalars(string $yaml): array
    {
        $parsed = Yaml::parse($yaml);
        self::assertIsArray($parsed, 'workflow does not parse as YAML');

        $out = [];

        foreach ((is_array($parsed['jobs'] ?? null) ? $parsed['jobs'] : []) as $job) {
            if (!is_array($job)) {
                continue;
            }

            if (is_string($job['uses'] ?? null)) {
                $out[] = $job['uses'];
            }

            foreach ((is_array($job['steps'] ?? null) ? $job['steps'] : []) as $step) {
                if (is_array($step) && is_string($step['uses'] ?? null)) {
                    $out[] = $step['uses'];
                }
            }
        }

        return $out;
    }

    /**
     * The PRE-AC3 ban, kept so every AC3 mutant stays provably evasive: this is
     * the same-line logic round-3 finding 5 was measured against
     * (S352-followup item 3), and each mutant test below asserts BOTH sides — this
     * returns [] for the mutant, {@see self::testdoxOffenders()} does not.
     *
     * @return list<string>
     */
    private function sameLineTestdoxOffenders(string $yaml, string $label): array
    {
        $out = [];

        foreach ($this->runScalars($yaml) as $run) {
            foreach ($this->logicalCommandLines($run) as $line) {
                if (!str_contains($line, 'phpunit')) {
                    continue;
                }

                foreach (preg_split('/\s+/', $line) ?: [] as $token) {
                    if (trim($token, "'\"") === '--testdox') {
                        $out[] = $label . ': ' . $line;

                        continue 2;
                    }
                }
            }
        }

        return $out;
    }

    private function fixtureFile(string $name, ?string $contents = null): string
    {
        $path = $this->tmpDir . '/' . $name;
        file_put_contents($path, ($contents ?? self::FIXTURE) . "\n");

        return $path;
    }

    /**
     * Writes a mutant workflow into the fixture directory and returns its contents,
     * so every AC3 mutant proves against a FILE the way the real-directory scan
     * does — and never against a committed fixture. The tmpDir-only rule is
     * load-bearing: the real `.github/workflows/` directory must stay untouched by
     * mutants, and the guard that scans it is what the mutation must not fire on.
     */
    private function writeMutantWorkflow(string $name, string $yaml): string
    {
        return (string) file_get_contents($this->fixtureFile($name, $yaml));
    }

    /**
     * Writes a throwaway test class whose `setUpBeforeClass()` skips, which is how PHPUnit
     * emits a testSuiteSkipped event. Returns its path. `$tag` yields a SECOND, distinct
     * class so that one run can skip two suites (round-3 finding 1's input needs `There were
     * 2 skipped test suites:` in a single run).
     */
    private function writeSuiteSkipProbe(string $tag = ''): string
    {
        $class = 'S345SuiteSkipProbe' . $tag . 'Test';
        $path = $this->tmpDir . '/' . $class . '.php';

        $template = <<<'PROBE'
            <?php

            declare(strict_types=1);

            namespace Phlix\Tests\Scratch;

            use PHPUnit\Framework\TestCase;

            final class __CLASS_NAME__ extends TestCase
            {
                public static function setUpBeforeClass(): void
                {
                    self::markTestSkipped('S345 probe: the whole suite is skipped');
                }

                public function test_never_runs(): void
                {
                    self::assertTrue(true);
                }
            }
            PROBE;

        file_put_contents($path, str_replace('__CLASS_NAME__', $class, $template));

        return $path;
    }

    /**
     * Writes the throwaway test class that supplies the one shape every real-binary
     * expectation here needs: EXACTLY ONE test-level `markTestSkipped()`, plus one green
     * member so a filtered run can produce the zero-skip class of input. Returns its path.
     *
     * Minted rather than borrowed (S452): this guard used to run over
     * `tests/Unit/Admin/BackupManagerTest.php` and its single permanent skip.
     */
    private function writeOneTestSkipProbe(): string
    {
        $path = $this->tmpDir . '/' . self::PROBE_CLASS . '.php';

        file_put_contents($path, <<<'PROBE'
            <?php

            declare(strict_types=1);

            namespace Phlix\Tests\Scratch;

            use PHPUnit\Framework\TestCase;

            final class S345OneSkipProbeTest extends TestCase
            {
                public function test_runs_green(): void
                {
                    self::assertTrue(true);
                }

                public function test_skips_exactly_one(): void
                {
                    self::markTestSkipped('S345 probe: the one unconditional skip');
                }
            }
            PROBE);

        return $path;
    }

    /**
     * Writes a throwaway test class with TWO unconditional test-level skips, so a `--testdox`
     * run over it prints `Skipped: 2` and two `↩` glyphs. Returns its path.
     */
    private function writeTwoTestSkipProbe(): string
    {
        $path = $this->tmpDir . '/S345TwoSkipProbeTest.php';

        file_put_contents($path, <<<'PROBE'
            <?php

            declare(strict_types=1);

            namespace Phlix\Tests\Scratch;

            use PHPUnit\Framework\TestCase;

            final class S345TwoSkipProbeTest extends TestCase
            {
                public function test_first(): void
                {
                    self::markTestSkipped('S345 probe: skip 1 of 2');
                }

                public function test_second(): void
                {
                    self::markTestSkipped('S345 probe: skip 2 of 2');
                }
            }
            PROBE);

        return $path;
    }

    /**
     * @param list<string> $args
     */
    private function runRealPhpunit(array $args): string
    {
        $root = realpath(self::REPO);
        self::assertIsString($root);
        self::assertFileExists($root . '/vendor/bin/phpunit');

        $command = 'cd ' . escapeshellarg($root) . ' && '
            . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/vendor/bin/phpunit')
            . ' -c ' . escapeshellarg($root . '/phpunit.xml')
            . ' --no-coverage --colors=never';

        foreach ($args as $argument) {
            $command .= ' ' . escapeshellarg($argument);
        }

        $out = $this->tmpDir . '/phpunit-run.txt';
        exec($command . ' > ' . escapeshellarg($out) . ' 2>&1');

        $output = (string) file_get_contents($out);
        @unlink($out);

        // Era pin, re-anchored 2026-12-16 for the PHPUnit 12.5.50 upgrade: the recognition
        // names the MAJOR.MINOR the guard was verified against (was 'PHPUnit 10.5'); a future
        // 12.6+ bump must re-verify this file's real-binary measurements, not silently pass.
        self::assertStringContainsString(
            'PHPUnit 12.5',
            $output,
            "the real phpunit binary produced no recognisable output, so nothing below is measuring "
            . "anything:\n" . $output,
        );

        return $output;
    }

    /**
     * Finds a locale installed on this box whose collation orders C_ORDER_PAIR the other
     * way round, DERIVED by running `sort` rather than hard-coded.
     */
    private function localeWhoseCollationDiffersFromC(): ?string
    {
        $file = $this->tmpDir . '/collate.txt';
        file_put_contents($file, self::C_ORDER_PAIR[1] . "\n" . self::C_ORDER_PAIR[0] . "\n");

        $locales = [];
        exec('locale -a 2>/dev/null', $locales);

        foreach ($locales as $locale) {
            if (!str_contains(strtolower($locale), 'utf')) {
                continue;
            }

            $sorted = [];
            exec('LC_ALL=' . escapeshellarg($locale) . ' sort ' . escapeshellarg($file) . ' 2>/dev/null', $sorted);

            if (array_values($sorted) !== self::C_ORDER_PAIR) {
                @unlink($file);

                return $locale;
            }
        }

        @unlink($file);

        return null;
    }

    /**
     * @param array<string, string> $env
     *
     * @return array{exit: int, stdout: string, lines: list<string>, stderr: string}
     */
    private function runScript(string $input, array $env = []): array
    {
        $stdoutFile = $this->tmpDir . '/stdout.txt';
        $stderrFile = $this->tmpDir . '/stderr.txt';

        $prefix = '';
        foreach ($env as $name => $value) {
            $prefix .= $name . '=' . escapeshellarg($value) . ' ';
        }

        $exit = 0;
        exec(
            $prefix . escapeshellarg(self::SCRIPT) . ' ' . escapeshellarg($input)
            . ' > ' . escapeshellarg($stdoutFile) . ' 2> ' . escapeshellarg($stderrFile),
            $ignored,
            $exit,
        );

        $stdout = (string) file_get_contents($stdoutFile);

        return [
            'exit' => $exit,
            'stdout' => $stdout,
            // Deliberately NOT filtered: a blank line is a set member for `comm`, so it must
            // be able to fail an assertion rather than be dropped on the way in.
            'lines' => $stdout === '' ? [] : explode("\n", rtrim($stdout, "\n")),
            'stderr' => (string) file_get_contents($stderrFile),
        ];
    }

    /**
     * A config that differs from the repo's only in whether it asks for skipped-test NAMES, so
     * a difference measured with it is that attribute and nothing else. Written into the
     * fixture directory with ABSOLUTE paths and `cacheResult="false"`, so no cwd is involved
     * and no artefact is left in the repo or in the fixture directory.
     */
    private function writeProbeConfig(bool $displaySkipped): string
    {
        $root = realpath(self::REPO);
        self::assertIsString($root);

        $attribute = $displaySkipped ? ' displayDetailsOnSkippedTests="true"' : '';
        $path = $this->tmpDir . '/probe-config-' . ($displaySkipped ? 'on' : 'off') . '.xml';

        file_put_contents($path, <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <phpunit bootstrap="{$root}/tests/bootstrap.php" cacheResult="false" colors="false"{$attribute}>
              <testsuites>
                <testsuite name="S345Probe">
                  <directory suffix="Test.php">{$root}/tests/Unit/Admin</directory>
                </testsuite>
              </testsuites>
            </phpunit>
            XML);

        return $path;
    }

    /**
     * `runRealPhpunit()` with a config chosen by the caller. Kept separate rather than folded
     * into it, so the existing expectations keep running against the REPO's phpunit.xml.
     *
     * @param list<string> $args
     */
    private function runRealPhpunitWithConfig(string $config, array $args): string
    {
        $root = realpath(self::REPO);
        self::assertIsString($root);
        self::assertFileExists($root . '/vendor/bin/phpunit');

        $command = 'cd ' . escapeshellarg($root) . ' && '
            . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/vendor/bin/phpunit')
            . ' -c ' . escapeshellarg($config)
            . ' --no-coverage --colors=never';

        foreach ($args as $argument) {
            $command .= ' ' . escapeshellarg($argument);
        }

        $out = $this->tmpDir . '/phpunit-config-run.txt';
        exec($command . ' > ' . escapeshellarg($out) . ' 2>&1');

        $output = (string) file_get_contents($out);
        @unlink($out);

        // Era pin, re-anchored 2026-12-16 for the PHPUnit 12.5.50 upgrade (was 'PHPUnit 10.5');
        // see the recognition in runRealPhpunit() for the re-verification discipline.
        self::assertStringContainsString(
            'PHPUnit 12.5',
            $output,
            "the real phpunit binary produced no recognisable output with " . $config
            . ", so nothing measured from it means anything:\n" . $output,
        );

        return $output;
    }

    /**
     * The script with an explicit argv and stdin closed off, for the argument handling
     * `runScript()` cannot reach (`--help`, and a path that will not open). stdin is
     * redirected from `/dev/null` on purpose: a regression that falls through to reading it
     * then FAILS here instead of hanging the suite on an inherited terminal.
     *
     * @param list<string> $argv
     *
     * @return array{exit: int, stdout: string, lines: list<string>, stderr: string}
     */
    private function runScriptWithArgv(array $argv): array
    {
        $command = escapeshellarg(self::SCRIPT);

        foreach ($argv as $argument) {
            $command .= ' ' . escapeshellarg($argument);
        }

        return $this->captureScript($command . ' < /dev/null');
    }

    /**
     * The DOCUMENTED form: `<a run's output> | scripts/skipped-test-names.sh`, no argument.
     *
     * @return array{exit: int, stdout: string, lines: list<string>, stderr: string}
     */
    private function runScriptPipedFrom(string $file): array
    {
        return $this->captureScript('cat ' . escapeshellarg($file) . ' | ' . escapeshellarg(self::SCRIPT));
    }

    /**
     * @return array{exit: int, stdout: string, lines: list<string>, stderr: string}
     */
    private function captureScript(string $command): array
    {
        $stdoutFile = $this->tmpDir . '/argv-stdout.txt';
        $stderrFile = $this->tmpDir . '/argv-stderr.txt';

        $exit = 0;
        exec(
            $command . ' > ' . escapeshellarg($stdoutFile) . ' 2> ' . escapeshellarg($stderrFile),
            $ignored,
            $exit,
        );

        $stdout = (string) file_get_contents($stdoutFile);

        return [
            'exit' => $exit,
            'stdout' => $stdout,
            // Not filtered, for the same reason as `runScript()`: a blank line is a set member.
            'lines' => $stdout === '' ? [] : explode("\n", rtrim($stdout, "\n")),
            'stderr' => (string) file_get_contents($stderrFile),
        ];
    }
}
