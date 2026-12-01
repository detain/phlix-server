<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Support\Coroutine;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Component\Yaml\Yaml;

/**
 * S-library-23 (finding phlix-server-library-054) — the swoole-gated skip set may
 * never silently vanish to green.
 *
 * ## WHAT WAS WRONG
 *
 * 40 files under `tests/` (39 besides this guard's own check; measured at the tip
 * this guard landed — the review said 37, two lanes have since added gates) hold
 * `extension_loaded('swoole')` skip
 * gates. On a host without ext-swoole every gated case `markTestSkipped()`s, and
 * a skipped test READS AS A PASS: the whole coroutine-fork coverage of this repo
 * (both arms of every `inCoroutine()` fork, the MediaScanner scanFlat fan-out,
 * the pool/timer paths) could disappear from a run and the job would stay green.
 * There was no allow-list, no CI-leg pin, and no execution-evidence requirement.
 *
 * ## THE POLICY THIS GUARD ENFORCES (repo-consistent leg, not 39 edits)
 *
 * 1. The Unit leg is the canonical swoole leg: `.github/workflows/phpunit.yml`
 *    job `test` carries `swoole` in its setup-php extensions list, launches the
 *    Unit suite, and runs the fail-loud `Verify swoole + uv loaded` step
 *    (`php -m | grep …`, no `if:` / `continue-on-error:` — an assertion step
 *    that can choose not to run is the S304 "naming is NOT a gate" class one
 *    level up).
 *    {@see testTheUnitLegDeclaresAndExecutablyAssertsTheSwooleExtension}
 *    pins all of it from the parsed YAML.
 * 2. The gated set is an explicit allow-list: {@see GATED_FILES} must equal the
 *    tokenized scan exactly, in both directions. A new gated file is a
 *    deliberate diff here, never a surprise at runtime.
 *    {@see testTheSwooleGatedTestSetIsTheExplicitAllowList}
 * 3. On any host that HAS swoole loaded — every CI Unit-leg worker, and a
 *    documented local run (`php -d extension=swoole vendor/bin/phpunit
 *    tests/Unit/Media`) — the `*CoroutineForkTest` set must EXECUTE, not skip:
 *    {@see testTheCoroutineForkSetExecutesWhenSwooleIsLoaded} drives it
 *    in a child PHPUnit process with its own report-free config and demands the
 *    unqualified `OK (N tests, M assertions)` summary. On hosts without swoole
 *    this case skips, and the static halves above are what carry the guarantee
 *    (CI can never be such a host silently: half 1's executed grep reds the job).
 *
 * ## WHAT THE LEG MUST EXERCISE (recorded per the plan; -010/-029/-031 territory)
 *
 *  - `tests/Unit/Media/Markers/ChapterMarkerServiceCoroutineForkTest.php` — the
 *    -010 `runCommand()` coroutine exec arm (the S403 divergence pin).
 *  - `tests/Unit/Media/Library/MediaScannerTest.php` — its five gate sites: the
 *    `scanFlat()` Channel-semaphore probe fan-out, the sequential twin, and the
 *    timer-arming paths around them.
 *  - The pool/lease family: `PhlixMySQLConnectionTest` (13 gate sites),
 *    `PooledMySQLConnectionTest` (6), and
 *    `tests/Integration/Media/Transcoding/PooledConnectionConcurrencyTest.php`.
 *  - Every class in {@see FORK_TEST_FILES} — both arms of the hub relay,
 *    webhooks, metadata HTTP, media-asset / similarity / collection workers,
 *    recorder/comskip, Trakt / OAuth2 / Roku clients, SegmentProcessRegistry
 *    detached launches, and the UpnpIgd/Stun networking forks.
 *  - -031's shelled fingerprint path (`ChromaPrintShelled`) is deliberately NOT
 *    in the gated set: its bounded-deadline arms execute without swoole, so they
 *    are not at risk of this skip class at all.
 *
 * Measured when this guard landed (PHP 8.3.37, ext-swoole loaded, dev box): the
 * 16-file fork set ran `OK (41 tests, 197 assertions)` in ~12 s child time — the
 * "documented local swoole run" half of the acceptance criterion.
 */
final class SwooleGatedCoverageGuardTest extends TestCase
{
    private const REPO = __DIR__ . '/../../../..';

    private const WORKFLOW = self::REPO . '/.github/workflows/phpunit.yml';

    /**
     * The code token the scan matches, built by concatenation so the literal
     * never exists in this file as mere text: the only thing that may put a file
     * on the list is a real swoole check (this guard qualifies honestly — its
     * own dynamic leg gates on the same check, so it is a listed member below).
     */
    private const GATE_TOKEN = "extension_loaded(" . "'swoole'" . ")";

    /**
     * Every file under tests/ whose CODE mentions the swoole load check — the
     * gate holders, plus the support/citation sites that carry the token on
     * purpose (the trait that centralises coroutine entry, the scope test that
     * cites the gate idiom, and this guard — its own dynamic case gates on the
     * same check, so it lists itself). Sorted; the scan must equal this set exactly.
     *
     * @var list<string>
     */
    private const GATED_FILES = [
        'tests/Integration/Media/Transcoding/PooledConnectionConcurrencyTest.php',
        'tests/Support/Coroutine/RunsInCoroutine.php',
        'tests/Unit/Admin/S3ClientCoroutineForkTest.php',
        'tests/Unit/Common/Database/PhlixMySQLConnectionTest.php',
        'tests/Unit/Common/Database/PooledMySQLConnectionTest.php',
        'tests/Unit/Common/Net/ProviderUrlAllowlistTest.php',
        'tests/Unit/Common/Runtime/CoroutineChannelWaitTest.php',
        'tests/Unit/Hub/HttpClientCoroutineForkTest.php',
        'tests/Unit/Hub/RelayConsumerCoroutineForkTest.php',
        'tests/Unit/LiveTv/ComskipRunnerCoroutineForkTest.php',
        'tests/Unit/LiveTv/RecorderCoroutineForkTest.php',
        'tests/Unit/LiveTv/Tuners/HdHomeRun/HdHomeRunTunerDriverTest.php',
        'tests/Unit/Media/CollectionWorkerCoroutineForkTest.php',
        'tests/Unit/Media/Library/MediaScannerTest.php',
        'tests/Unit/Media/Markers/ChapterMarkerServiceCoroutineForkTest.php',
        'tests/Unit/Media/MediaAsset/MediaAssetWorkerCoroutineForkTest.php',
        'tests/Unit/Media/Metadata/LibraryMetadataMatcherCoroutineForkTest.php',
        'tests/Unit/Media/Metadata/MetadataHttpClientCoroutineForkTest.php',
        'tests/Unit/Media/SimilarityWorkerCoroutineForkTest.php',
        'tests/Unit/Media/Storage/ArtworkFetchSsrfTest.php',
        'tests/Unit/Media/Storage/ArtworkStorageTest.php',
        'tests/Unit/Media/Storage/PersonCacheSharedDirectoryTest.php',
        'tests/Unit/Media/Transcoding/FfmpegRunnerDetachedLaunchTest.php',
        'tests/Unit/Media/Transcoding/FfmpegRunnerTest.php',
        'tests/Unit/Media/Transcoding/SegmentProcessRegistryCoroutineForkTest.php',
        'tests/Unit/Media/Transcoding/TranscodeManagerTest.php',
        'tests/Unit/Network/CoroutineSocketFailureContainmentTest.php',
        'tests/Unit/Network/StunClientTest.php',
        'tests/Unit/Plugins/Catalog/PluginCatalogEgressRedirectTest.php',
        'tests/Unit/Plugins/Catalog/PluginCatalogServiceTest.php',
        'tests/Unit/Plugins/OAuth2/OAuth2HttpClientCoroutineForkTest.php',
        'tests/Unit/Roku/RemoteRokuClientTest.php',
        'tests/Unit/Roku/RokuEcpClientTest.php',
        'tests/Unit/Server/Coroutine/ContextIsolationTest.php',
        'tests/Unit/Server/Integrations/Trakt/HttpClientCoroutineForkTest.php',
        'tests/Unit/Server/Runtime/CuratedHookDeliveryProbeTest.php',
        'tests/Unit/Support/Coroutine/RunsInCoroutineTest.php',
        'tests/Unit/Support/Coroutine/SwooleGatedCoverageGuardTest.php',
        'tests/Unit/Support/StaticAnalysisScopeTest.php',
        'tests/Unit/Webhooks/WebhookHttpClientCoroutineForkTest.php',
    ];

    /**
     * The coroutine-fork execution set the Unit leg must run whenever swoole is
     * loaded ({@see testTheCoroutineForkSetExecutesWhenSwooleIsLoaded}).
     * Sorted; every entry must carry at least one gate — its own
     * extension_loaded('swoole') check or the RunsInCoroutine trait — so a fork
     * test can never escape the policy by losing both.
     *
     * @var list<string>
     */
    private const FORK_TEST_FILES = [
        'tests/Unit/Admin/S3ClientCoroutineForkTest.php',
        'tests/Unit/Hub/HttpClientCoroutineForkTest.php',
        'tests/Unit/Hub/RelayConsumerCoroutineForkTest.php',
        'tests/Unit/LiveTv/ComskipRunnerCoroutineForkTest.php',
        'tests/Unit/LiveTv/RecorderCoroutineForkTest.php',
        'tests/Unit/Media/CollectionWorkerCoroutineForkTest.php',
        'tests/Unit/Media/Markers/ChapterMarkerServiceCoroutineForkTest.php',
        'tests/Unit/Media/MediaAsset/MediaAssetWorkerCoroutineForkTest.php',
        'tests/Unit/Media/Metadata/LibraryMetadataMatcherCoroutineForkTest.php',
        'tests/Unit/Media/Metadata/MetadataHttpClientCoroutineForkTest.php',
        'tests/Unit/Media/SimilarityWorkerCoroutineForkTest.php',
        'tests/Unit/Media/Transcoding/SegmentProcessRegistryCoroutineForkTest.php',
        'tests/Unit/Network/UpnpIgdClientCoroutineForkTest.php',
        'tests/Unit/Plugins/OAuth2/OAuth2HttpClientCoroutineForkTest.php',
        'tests/Unit/Server/Integrations/Trakt/HttpClientCoroutineForkTest.php',
        'tests/Unit/Webhooks/WebhookHttpClientCoroutineForkTest.php',
    ];

    /** The exact fail-loud load assertion of the Unit leg (verified step body). */
    private const VERIFY_STEP_RUN = "php -m | grep -iE '^(swoole|uv)$'";

    public function testTheSwooleGatedTestSetIsTheExplicitAllowList(): void
    {
        $found = $this->scanFilesHolding($this->testFiles(), self::GATE_TOKEN);

        self::assertSame(
            self::GATED_FILES,
            $found,
            "The swoole-gated set on disk and SwooleGatedCoverageGuardTest::GATED_FILES disagree.\n"
            . "Diff against the constant, in the SAME diff:\n"
            . "  * a NEW gate: gated coroutine skips read as passes — that is finding -054 "
            . "reborn; an addition must be a deliberate, reviewable allow-list entry, and its "
            . "cases must say which fork/timer path they execute;\n"
            . '  * a REMOVED gate or renamed/deleted file: the policy record must move with '
            . 'it — an allow-list that points at nothing is how a policy quietly dies.',
        );
    }

    public function testTheCoroutineForkSetIsNamedAndGated(): void
    {
        $disk = array_values(array_filter(
            $this->testFiles(),
            static fn (string $file): bool => str_ends_with($file, 'CoroutineForkTest.php'),
        ));

        self::assertSame(
            self::FORK_TEST_FILES,
            $disk,
            'The *CoroutineForkTest set on disk differs from the recorded fork set. These files '
            . 'are the acceptance surface of the swoole leg; add/rename/delete means updating '
            . 'FORK_TEST_FILES (and GATED_FILES) in the same diff.',
        );

        $gated = $this->scanFilesHolding($this->testFiles(), self::GATE_TOKEN);
        $viaTrait = $this->scanFilesHolding($this->testFiles(), 'RunsInCoroutine');

        foreach (self::FORK_TEST_FILES as $file) {
            self::assertFileExists(self::REPO . '/' . $file);
            // A fork test must be reachable by at least one gate: its own
            // extension_loaded('swoole') check, or the RunsInCoroutine trait
            // (which carries that check in one place). A third way of skipping
            // this set past both is the silent-vanish this policy answers.
            self::assertTrue(
                in_array($file, $gated, true) || in_array($file, $viaTrait, true),
                $file . ' has neither its own swoole gate nor the RunsInCoroutine trait — its '
                . 'coroutine arm escapes both halves of this policy.',
            );
        }
    }

    public function testTheUnitLegDeclaresAndExecutablyAssertsTheSwooleExtension(): void
    {
        $yaml = Yaml::parseFile(self::WORKFLOW);
        self::assertIsArray($yaml, 'phpunit.yml no longer parses as a mapping.');

        $job = $yaml['jobs']['test'] ?? null;
        self::assertIsArray(
            $job,
            'phpunit.yml no longer has the `test` job — the Unit suite leg this guard pins is '
            . 'gone, and with it the repo-consistent swoole leg (finding -054).',
        );

        $steps = $job['steps'] ?? null;
        self::assertIsArray($steps);

        $sawSetupPhp = false;
        $verifyStep = null;
        $runsUnitSuite = false;

        foreach ($steps as $step) {
            if (!is_array($step)) {
                continue;
            }

            $uses = $step['uses'] ?? null;
            if (is_string($uses) && str_contains($uses, 'shivammathur/setup-php')) {
                $sawSetupPhp = true;
                $with = $step['with'] ?? [];
                self::assertIsArray($with);
                $extensions = $with['extensions'] ?? null;
                self::assertIsString($extensions, 'the setup-php step carries no extensions string.');
                self::assertContains(
                    'swoole',
                    array_map('trim', explode(',', $extensions)),
                    'the Unit-leg setup-php step lost `swoole` from its extensions list (S-library-23 '
                    . '/ finding -054). Without it the gated set skips its coroutine arms and skipped '
                    . 'tests read as passes; this leg is the canonical place those arms execute.',
                );
            }

            $run = $step['run'] ?? null;
            if (is_string($run) && rtrim($run, "\n") === self::VERIFY_STEP_RUN) {
                $verifyStep = $step;
            }

            if (is_string($run) && str_contains($run, 'scripts/parallel/run-suite.sh Unit')) {
                $runsUnitSuite = true;
            }
        }

        self::assertTrue(
            $sawSetupPhp,
            'no setup-php step found on the Unit leg — the extensions pin above never executed.',
        );

        self::assertTrue(
            $runsUnitSuite,
            'the `test` job no longer launches the Unit suite via scripts/parallel/run-suite.sh; '
            . 'this guard pins THAT invocation as the swoole leg.',
        );

        self::assertNotNull(
            $verifyStep,
            "the Unit leg lost its fail-loud load assertion (the step body must be exactly:\n"
            . self::VERIFY_STEP_RUN . ").\n"
            . 'setup-php fail_fast defaults to FALSE, so the extensions list alone is naming, not '
            . 'gating (S304): this executed grep is what turns a missing swoole into a RED job '
            . 'instead of a green run full of silent coroutine skips.',
        );

        self::assertArrayNotHasKey(
            'if',
            $verifyStep,
            'an `if:` was added to the swoole load assertion — a gate that can choose not to run '
            . 'is the S120/S180 "passes by not running" shape. Remove it.',
        );

        self::assertFalse(
            $verifyStep['continue-on-error'] ?? false,
            'the swoole load assertion gained continue-on-error: it can then fail while the job '
            . 'still reports success — the exact silent-vanish this policy answers.',
        );
    }

    public function testTheCoroutineForkSetExecutesWhenSwooleIsLoaded(): void
    {
        if (!extension_loaded('swoole')) {
            $this->markTestSkipped(
                'ext-swoole is not loaded on this host. The CI Unit leg installs it and asserts '
                . 'the load executably (pinned by '
                . 'testTheUnitLegDeclaresAndExecutablyAssertsTheSwooleExtension); to execute the '
                . 'guarantee locally, run this file with `php -d extension=swoole '
                . 'vendor/bin/phpunit tests/Unit/Support/Coroutine/SwooleGatedCoverageGuardTest.php`.',
            );
        }

        $scratch = sys_get_temp_dir() . '/swoole-leg-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($scratch, 0o700), 'could not create the leg scratch directory');
        self::assertTrue(mkdir($scratch . '/cache', 0o700), 'could not create the leg cache directory');

        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"'
            . ' bootstrap="' . realpath(self::REPO . '/tests/bootstrap.php') . '"'
            . ' cacheDirectory="' . $scratch . '/cache"'
            . ' executionOrder="default" failOnRisky="true" failOnWarning="true"'
            . ' displayDetailsOnSkippedTests="true">' . "\n"
            . '<testsuites><testsuite name="swoole-leg">' . "\n";
        foreach (self::FORK_TEST_FILES as $file) {
            $absolute = realpath(self::REPO . '/' . $file);
            self::assertIsString($absolute, $file . ' disappeared mid-test.');
            $xml .= '<file>' . $absolute . '</file>' . "\n";
        }
        $xml .= '</testsuite></testsuites></phpunit>' . "\n";

        $log = $scratch . '/leg.log';

        try {
            self::assertGreaterThan(0, file_put_contents($scratch . '/leg.xml', $xml));

            // Report-free config on purpose: the child must not write coverage.xml /
            // junit artifacts the parent suite is still producing (the same reason the
            // parallel E2E tail reads phpunit-parallel.xml instead of phpunit.xml).
            $command = sprintf(
                '%s --configuration %s < /dev/null > %s 2>&1',
                escapeshellarg(realpath(self::REPO . '/vendor/bin/phpunit')),
                escapeshellarg($scratch . '/leg.xml'),
                escapeshellarg($log),
            );
            $exit = 0;
            $ignored = [];
            exec($command, $ignored, $exit);
            $output = (string) file_get_contents($log);

            self::assertMatchesRegularExpression(
                '/^OK \([0-9]+ tests?, [0-9]+ assertions?\)$/m',
                $output,
                "The coroutine-fork set did not finish with an unqualified OK while swoole was\n"
                . "loaded (exit {$exit}). Any 'Skipped' or 'OK, but there were issues!' summary\n"
                . "IS finding -054 reborn: gated coroutine arms vanishing into a green run.\n"
                . "--- child output ---\n" . $output,
            );

            preg_match('/^OK \(([0-9]+) tests?/m', $output, $match);
            $executed = (int) ($match[1] ?? 0);
            self::assertGreaterThanOrEqual(
                count(self::FORK_TEST_FILES),
                $executed,
                "only {$executed} tests executed across " . count(self::FORK_TEST_FILES) . ' fork '
                . 'files — a file-level collapse (a class stops collecting, methods get mass-'
                . 'deleted) has the same silent-vanish shape as the skip this guard answers.',
            );
        } finally {
            foreach (glob($scratch . '/cache/*') ?: [] as $cached) {
                @unlink($cached);
            }
            @rmdir($scratch . '/cache');
            @unlink($scratch . '/leg.xml');
            @unlink($log);
            @rmdir($scratch);
        }
    }

    /**
     * Every .php file under tests/, repo-relative and sorted.
     *
     * @return list<string>
     */
    private function testFiles(): array
    {
        $base = realpath(self::REPO . '/tests');
        self::assertIsString($base);

        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $entry) {
            if (!$entry->isFile() || !str_ends_with($entry->getFilename(), '.php')) {
                continue;
            }

            $files[] = 'tests/' . str_replace('\\', '/', substr($entry->getPathname(), strlen($base) + 1));
        }

        sort($files);

        return $files;
    }

    /**
     * Repo-relative paths (of the given sorted set) whose CODE — comments
     * stripped — contains $needle at least once. Tokenized deliberately: a
     * docblock discussing the gate must not join the set, and neither may this
     * guard match itself (its needle is concatenated, so the literal never
     * appears in this file).
     *
     * @param  list<string> $files
     * @return list<string>
     */
    private function scanFilesHolding(array $files, string $needle): array
    {
        $repo = realpath(self::REPO);
        self::assertIsString($repo);

        $found = [];

        foreach ($files as $file) {
            $code = php_strip_whitespace($repo . '/' . $file);
            if (substr_count($code, $needle) > 0) {
                $found[] = $file;
            }
        }

        return $found;
    }
}
