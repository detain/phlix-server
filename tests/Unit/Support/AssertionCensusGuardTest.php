<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;

use function token_get_all;

/**
 * S120 (2026-12-16 re-anchor) — the census that keeps the runtime arm honest.
 *
 * The ledger guard (`AssertionEscapeGuardExtension` + `EscapeCollector`) decides
 * drift for tests that opted in via `#[AssertedContract]`. An opt-in mechanism whose
 * opt-ins can vanish silently repeats S120's founding mistake — the original guard's
 * only un-punished mutation was deleting the `<bootstrap>` line, which the wiring test
 * now exists to punish. THIS test is the same punishment for the marker layer:
 *
 *  1. the set of markers found by token-scanning `tests/**\/*Test.php` must EQUAL a
 *     pinned census (method + declared count, both directions);
 *  2. no marker may sit on a data-provider method (the pin would bind every dataset
 *     row to one count — the rules in the attribute's own docblock, enforced);
 *  3. every declared count is > 0;
 *  4. the extension and collector sources still carry the comparison the report is
 *     built from (anti-neutering string pins, house precedent);
 *  5. the mutation prober's site census is pinned: closure-assertion sites in the tree
 *     must be decided by `--probe` and the count re-anchored deliberately, never drift.
 *
 * Removing a marker, resizing a count, or adding a new marked site without moving the
 * pin reddens the suite with a named diff — the mutation this whole redesign is
 * protecting against.
 */
final class AssertionCensusGuardTest extends TestCase
{
    private const REPO = __DIR__ . '/../../..';

    /**
     * The pinned marker census: repo-relative file => method => declared count.
     * Measured in ledger mode (`PHLIX_S120_LEDGER=1`), 2026-12-16 — never hand-computed.
     */
    private const EXPECTED_MARKED = [
        'tests/Unit/Common/Logger/StructuredLoggerTest.php' => [
            'testThrowingInnerHandlerDoesNotCrashLoggingAndSiblingsStillWrite' => 7,
        ],
        'tests/Unit/Media/MediaAsset/MediaAssetJobStoreIdempotencyTest.php' => [
            'testAStreamJobIsWrittenThroughATempFileAndRenamedIntoPlace' => 11,
        ],
        'tests/Unit/Server/Http/Controllers/Admin/BackupControllerBodyPersistenceTest.php' => [
            'test_schedule_request_body_reaches_the_persisted_config_file' => 8,
        ],
        'tests/Unit/Webhooks/WebhookServiceTest.php' => [
            'testThrowingDependencyInsideATimerCallbackIsContainedAndLogged' => 5,
        ],
    ];

    /**
     * Closure-assertion sites the prober enumerates — re-measure with `--probe`.
     * 93 -> 94 (plugins-069, 2026-12-31): the message-law closure inside
     * HttpInstallerBoundedDownloadTest::testForeignPhlixPluginResidueFromAnotherProcessCannotRedTheCensus;
     * decided GATES by `--probe --only=66` on this box (PHP 8.3.38), so no
     * probe-baseline.json entry is owed.
     */
    private const EXPECTED_PROBER_SITES = 94;

    public function testMarkedCensusEqualsThePinnedRegistry(): void
    {
        $found = $this->scanMarkers();

        $this->assertSame(
            $this->sorted(self::EXPECTED_MARKED),
            $this->sorted($found),
            "the marker census drifted from the pinned registry.\n\n"
            . 'Added/changed without a pin update, or removed silently. Either way the fix is the same:'
            . ' move this pin and the attribute in the SAME commit, having measured with'
            . ' PHLIX_S120_LEDGER=1.',
        );
    }

    public function testNoMarkerSitsOnADataProviderMethod(): void
    {
        foreach ($this->scanMarkersWithProviderFlag() as $entry) {
            $this->assertFalse(
                $entry['dataProviderBetween'],
                sprintf(
                    'marker on %s::%s is unsupported: a data-provider method runs the'
                    . ' same contract against every dataset row, so a single pinned count cannot'
                    . ' hold. Remove the marker (the prober still decides its sites).',
                    $entry['file'],
                    $entry['method'],
                ),
            );
        }
    }

    public function testEveryDeclaredCountIsPositive(): void
    {
        foreach ($this->scanMarkers() as $file => $methods) {
            foreach ($methods as $method => $count) {
                $this->assertGreaterThan(
                    0,
                    $count,
                    "{$file}::{$method} pins a zero-assertion contract — a marked test must"
                    . ' assert something; un-mark it instead.',
                );
            }
        }
    }

    public function testRuntimeArmSourcesStillCarryTheComparisonTheReportIsBuiltFrom(): void
    {
        $extension = (string) file_get_contents(
            self::REPO . '/tests/Support/AssertionEscape/AssertionEscapeGuardExtension.php',
        );
        $collector = (string) file_get_contents(
            self::REPO . '/tests/Support/AssertionEscape/EscapeCollector.php',
        );

        $extensionNeedles = [
            'numberOfAssertionsPerformed()',
            'getAttributes(AssertedContract::class)',
            '$this->collector->finish(',
        ];

        foreach ($extensionNeedles as $needle) {
            $this->assertStringContainsString(
                $needle,
                $extension,
                'the extension no longer contains `' . $needle . '` — the runtime arm was'
                . ' neutered (or renamed without moving this pin). A silent no-op guard is'
                . ' worse than none; this is the string that ties the report to the count.',
            );
        }

        $this->assertStringContainsString(
            'ASSERTION-COUNT-MISMATCH',
            $collector,
            'the collector no longer names the drift verdict — the report has lost its'
            . ' reason string.',
        );

        $this->assertStringContainsString(
            '$performed !== $this->currentDeclared',
            $collector,
            'the collector no longer compares performed against declared — the drift'
            . ' detection itself was removed.',
        );
    }

    public function testProberSiteCensusStaysPinned(): void
    {
        $output = [];
        $exit = 0;
        exec(
            escapeshellarg(PHP_BINARY) . ' '
            . escapeshellarg(self::REPO . '/scripts/assertion-escape-audit.php') . ' 2>&1',
            $output,
            $exit,
        );

        $this->assertSame(0, $exit, "prober check mode must pass:\n" . implode("\n", $output));

        $text = implode("\n", $output);
        $this->assertSame(
            1,
            preg_match('/(\d+) assertion-bearing closure/', $text, $m),
            'the prober did not print its census line — the summary format drifted and this'
            . ' pin can no longer decide anything. Fix the parse here, in the same commit.',
        );

        $this->assertSame(
            self::EXPECTED_PROBER_SITES,
            (int) $m[1],
            'a new closure-assertion site entered the tree (or one left) without its verdict'
            . ' being decided: run `php scripts/assertion-escape-audit.php --probe`, account'
            . ' for every site (GATES/VACUOUS/DEGRADED/NOT-REACHED + probe-baseline.json), and'
            . ' only then move this number.',
        );
    }

    /**
     * @return array<string, array<string, int>> repo-relative file => method => count
     */
    private function scanMarkers(): array
    {
        $registry = [];

        foreach ($this->scanMarkersWithProviderFlag() as $entry) {
            $registry[$entry['file']][$entry['method']] = $entry['count'];
        }

        return $registry;
    }

    /**
     * @return list<array{file: string, method: string, count: int, dataProviderBetween: bool}>
     */
    private function scanMarkersWithProviderFlag(): array
    {
        $entries = [];

        foreach ($this->testFiles() as $absolute) {
            $relative = (string) preg_replace(
                '#^' . preg_quote(str_replace('\\', '/', (string) realpath(self::REPO)), '#') . '/#',
                '',
                str_replace('\\', '/', (string) realpath($absolute)),
            );
            $tokens = token_get_all((string) file_get_contents($absolute));
            $count = count($tokens);

            for ($i = 0; $i < $count; $i++) {
                $token = $tokens[$i];

                if (!is_array($token) || $token[0] !== T_ATTRIBUTE) {
                    continue;
                }

                // Collect the WHOLE contiguous attribute group decorating the next
                // declaration (a provider may sit before the marker in the group),
                // stopping AT that declaration so scanning resumes cleanly.
                $groupText = '';
                $method = '';

                for (; $i < $count; $i++) {
                    $t = $tokens[$i];

                    if (is_array($t) && $t[0] === T_ATTRIBUTE) {
                        $end = $i;
                        $groupText .= $this->attributeText($tokens, $i, $count, $end) . "\n";
                        $i = $end;
                        continue;
                    }

                    if (is_array($t) && ($t[0] === T_FUNCTION || $t[0] === T_CONST)) {
                        if ($t[0] === T_FUNCTION) {
                            for ($k = $i + 1; $k < $count; $k++) {
                                if (is_array($tokens[$k]) && $tokens[$k][0] === T_STRING) {
                                    $method = $tokens[$k][1];
                                    break;
                                }
                            }
                        }

                        break;
                    }

                    if (
                        is_array($t)
                        && !in_array(
                            $t[0],
                            [
                                T_WHITESPACE,
                                T_DOC_COMMENT,
                                T_COMMENT,
                                T_PUBLIC,
                                T_PROTECTED,
                                T_PRIVATE,
                                T_STATIC,
                            ],
                            true,
                        )
                    ) {
                        break; // group detached from a declaration
                    }
                }

                if (!str_contains($groupText, 'AssertedContract')) {
                    continue; // outer loop's ++ moves past this declaration
                }

                $declared = preg_match('/count\s*:\s*(\d+)/', $groupText, $mc) === 1
                    ? (int) $mc[1]
                    : (preg_match('/AssertedContract\(\s*(\d+)/', $groupText, $mp) === 1
                        ? (int) $mp[1]
                        : 0);

                $entries[] = [
                    'file' => $relative,
                    'method' => $method,
                    'count' => $declared,
                    'dataProviderBetween' => str_contains($groupText, 'DataProvider'),
                ];
            }
        }

        return $entries;
    }

    /**
     * Full text of the attribute starting at index $start (a T_ATTRIBUTE token, which
     * includes the opening '['), through its matching ']'; $end receives the index of
     * that closing bracket so callers can resume after it.
     *
     * @param list<array{0:int,1:string,2:int}|string> $tokens
     */
    private function attributeText(array $tokens, int $start, int $count, int &$end): string
    {
        $text = '';
        $depth = 1; // T_ATTRIBUTE itself carries the '['
        $end = $start;

        for ($i = $start; $i < $count; $i++) {
            $t = $tokens[$i];
            $text .= is_array($t) ? $t[1] : $t;

            if (!is_array($t) && ($t === '[' || $t === '(')) {
                $depth++;
            }

            if (!is_array($t) && ($t === ']' || $t === ')')) {
                $depth--;

                if ($depth === 0) {
                    $end = $i;
                    break;
                }
            }
        }

        return $text;
    }

    /** @return list<string> every file under tests/ named *Test.php */
    private function testFiles(): array
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(self::REPO . '/tests', \FilesystemIterator::SKIP_DOTS),
        );
        $files = [];

        foreach ($iterator as $file) {
            if ($file->isFile() && substr($file->getFilename(), -8) === 'Test.php') {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        return $files;
    }

    /**
     * @param array<string, array<string, int>> $registry
     * @return list<string>
     */
    private function sorted(array $registry): array
    {
        $lines = [];

        foreach ($registry as $file => $methods) {
            foreach ($methods as $method => $count) {
                $lines[] = $file . '::' . $method . ':' . $count;
            }
        }

        sort($lines);

        return $lines;
    }
}
