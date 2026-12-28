<?php

declare(strict_types=1);

/**
 * PHP 8.5 deprecation-baseline guard (php85-server-wave cure, 2026-12-28).
 *
 * ## The defect this replaces
 *
 * The wave's landing commit message described a `phpunit.xml` deprecation gate
 * that did not exist in `phpunit.xml`: the file sets `failOnRisky` /
 * `failOnWarning` but NO `failOnDeprecation`, so PHP deprecations are counted,
 * displayed and never redden a run. That is how the 8.5 leg exited 0 while
 * carrying 89 deprecations, undisclosed. This script is the REAL gate: it runs
 * PHPUnit and asserts the PHP-deprecation set equals the disclosed baseline in
 * `scripts/php85-deprecation-baseline.json`, failing on ANY new site and — on
 * a full default run — on any baseline site that silently disappeared.
 *
 * Why not PHPUnit's native mechanism: `failOnDeprecation="true"` would redden
 * the suite on the 33 disclosed `PDO::MYSQL_ATTR_*` sites this repo has
 * consciously NOT migrated (see CHANGELOG "Known gaps"), and `<source>`-level
 * ignore paths silence deprecations — the opposite of this gate's point. Here
 * nothing is silenced: every residual site is enumerated by file:line in the
 * baseline file, and the run fails if the real set drifts from the disclosed
 * set in either direction.
 *
 * ## What is gated, precisely
 *
 * Only the "PHP deprecations" list PHPUnit prints under the
 * "<n> tests triggered <m> PHP deprecations:" header, plus its
 * "Deprecations: <m>" summary token. The separate "PHPUnit Deprecations:"
 * counter (PHPUnit's own metadata deprecations) is NOT gated here.
 *
 * ## Enforcement shape
 *
 * - Execs `vendor/phpunit/phpunit/phpunit` through PHP_BINARY (never the
 *   `vendor/bin/phpunit` shebang — same multi-PHP-box law the wave's
 *   SwooleGatedCoverageGuardTest cure records), passing every argument
 *   through, so `composer test -- --filter X` behaves as expected.
 * - Baseline band = the running interpreter's major.minor (80300 / 80400 /
 *   80500). An interpreter with no disclosed band fails loudly rather than
 *   passing vacuously.
 * - Runs with arguments (filtered/partial): observed must be a SUBSET of the
 *   baseline — a new deprecation anywhere fails immediately, while a partial
 *   run legitimately cannot trigger every baseline site.
 * - Runs with NO arguments (full suite): the observed multiset must EQUAL the
 *   baseline — a disclosed site that stopped firing means the file is stale
 *   and must be re-disclosed in the same commit, not left lying.
 * - Exit status: PHPUnit's own exit code wins when it is non-zero (red tests
 *   stay red); a green run with a drifted deprecation set exits 1.
 *
 * ## The measured baseline it ships with (2f7e35df verification logs)
 *
 * 8.3: 0 PHP deprecations. 8.4: 1 (single-arg `ReflectionMethod::__construct`)
 * — cured in this wave's fix by the two-argument form, so the 8.4 band is now
 * 0. 8.5: 89 = 55 no-op `setAccessible()` sites (all dropped in this cure;
 * inert since PHP 8.1) + 1 `ReflectionMethod` site (moved to the two-argument
 * form) + 33 `PDO::MYSQL_ATTR_*` constant reads (7 in
 * `src/Common/Database/PhlixMySQLConnection.php`, 26 in
 * `tests/Unit/Common/Database/PhlixMySQLConnectionSslAttributesTest.php` —
 * disclosed as a known gap, NOT migrated, because the `Pdo\Mysql::ATTR_*`
 * successors are rejected by both static analysts; see CHANGELOG).
 *
 * Wired into `composer test`. The CI/battery legs exec `vendor/bin/phpunit`
 * directly and are where the counts are MEASURED; the numbers above are those
 * measurements, re-verified by this cure's three-interpreter suite legs.
 */

$repoRoot = dirname(__DIR__);
$baselinePath = __DIR__ . '/php85-deprecation-baseline.json';
$phpunitBin = $repoRoot . '/vendor/phpunit/phpunit/phpunit';

/**
 * Report and terminate. Throws; the single catch below turns it into exit(1)
 * with the message on STDERR.
 */
function guard_fail(string $message): never
{
    throw new RuntimeException($message);
}

try {
    main($repoRoot, $baselinePath, $phpunitBin);
} catch (RuntimeException $e) {
    fwrite(STDERR, 'php85-deprecation-baseline: FAIL — ' . $e->getMessage() . "\n");
    exit(1);
}

/**
 * @param non-empty-string $repoRoot
 * @param non-empty-string $baselinePath
 * @param non-empty-string $phpunitBin
 */
function main(string $repoRoot, string $baselinePath, string $phpunitBin): never
{
    if (!is_file($phpunitBin)) {
        guard_fail("PHPUnit binary not found at {$phpunitBin} (run composer install first).");
    }
    if (!is_file($baselinePath)) {
        guard_fail("baseline file not found at {$baselinePath}");
    }
    $baselineRaw = file_get_contents($baselinePath);
    if (!is_string($baselineRaw)) {
        guard_fail("baseline file could not be read at {$baselinePath}");
    }
    $baselineDoc = json_decode($baselineRaw, true);
    if (!is_array($baselineDoc) || !isset($baselineDoc['bands']) || !is_array($baselineDoc['bands'])) {
        guard_fail("baseline file is not a JSON object with a 'bands' object: {$baselinePath}");
    }

    $band = (string) (PHP_VERSION_ID - (PHP_VERSION_ID % 100));
    if (!isset($baselineDoc['bands'][$band]) || !is_array($baselineDoc['bands'][$band])) {
        guard_fail(
            'no disclosed baseline band for PHP ' . PHP_VERSION . " (band {$band}). "
            . "Measure the run, disclose every site in {$baselinePath}, or raise the floor — do not silence."
        );
    }

    $expectedEntries = $baselineDoc['bands'][$band]['expected'] ?? [];
    if (!is_array($expectedEntries)) {
        guard_fail("baseline band {$band} 'expected' is not an array.");
    }
    /** @var array<string, int> $expected */
    $expected = [];
    foreach ($expectedEntries as $i => $entry) {
        if (
            !is_array($entry)
            || !isset($entry['file'], $entry['line'], $entry['message'])
            || !is_string($entry['file'])
            || !is_int($entry['line'])
            || !is_string($entry['message'])
        ) {
            guard_fail("baseline entry {$i} is malformed (needs string file, int line, string message).");
        }
        $key = $entry['file'] . ':' . $entry['line'] . ' | ' . $entry['message'];
        $expected[$key] = ($expected[$key] ?? 0) + 1;
    }

    // ── run PHPUnit, streaming its output while capturing it ────────────────
    /** @var list<string> $argvList */
    $argvList = [];
    foreach (is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [] as $a) {
        if (is_string($a)) {
            $argvList[] = $a;
        }
    }
    /** @var list<string> $passThrough */
    $passThrough = array_slice($argvList, 1);
    $cmdline = [PHP_BINARY, $phpunitBin];
    foreach ($passThrough as $arg) {
        $cmdline[] = $arg;
    }

    $descriptors = [
        0 => STDIN,
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = proc_open($cmdline, $descriptors, $pipes, $repoRoot);
    if (!is_resource($proc)) {
        guard_fail('could not start ' . implode(' ', $cmdline));
    }
    if (!isset($pipes[1], $pipes[2]) || !is_resource($pipes[1]) || !is_resource($pipes[2])) {
        guard_fail('proc_open() did not hand back both output pipes.');
    }

    $capture = '';
    /** @var list<resource> $open */
    $open = [$pipes[1], $pipes[2]];
    while ($open !== []) {
        $read = $open;
        $write = null;
        $except = null;
        if (stream_select($read, $write, $except, 5) === false) {
            break;
        }
        foreach ($read as $stream) {
            $chunk = fread($stream, 8192);
            if ($chunk === false || $chunk === '') {
                // select() reported readability on a stream with nothing to give: EOF.
                fclose($stream);
                $open = array_values(array_filter($open, static fn ($s) => $s !== $stream));
                continue;
            }
            $capture .= $chunk;
            if ($stream === $pipes[1]) {
                fwrite(STDOUT, $chunk);
            } else {
                fwrite(STDERR, $chunk);
            }
        }
    }
    $exitCode = proc_close($proc);

    // ── parse the PHP-deprecation section out of the captured output ────────
    $plain = (string) preg_replace('/\x1b\[[0-9;]*m/', '', $capture);

    $summaryLine = null;
    foreach (explode("\n", $plain) as $line) {
        if (preg_match('/\bTests: \d/', $line) === 1) {
            $summaryLine = $line;
        }
    }
    if ($summaryLine === null) {
        guard_fail('no "Tests: N" summary line found in the run output — PHPUnit never reached its summary.');
    }
    $reportedTotal = 0;
    if (preg_match('/,\s*Deprecations:\s*(\d+)/', $summaryLine, $m) === 1) {
        $reportedTotal = (int) $m[1];
    }

    /** @var array<string, int> $observed */
    $observed = [];
    $headerMatched = preg_match(
        '/^\s*\d+\s+tests?\s+triggered\s+\d+\s+PHP deprecations:$/mi',
        $plain,
        $headerM,
        PREG_OFFSET_CAPTURE
    );
    if ($headerMatched === 1) {
        $section = (string) substr($plain, (int) $headerM[0][1] + strlen((string) $headerM[0][0]));
        // Stop at the summary so the "OK, but there were issues!" tail can't bleed in.
        // PREG_OFFSET_CAPTURE is load-bearing: without it, $sumM[0][1] would be the
        // second CHARACTER of the match, not its offset.
        if (preg_match('/^\s*Tests: \d/m', $section, $sumM, PREG_OFFSET_CAPTURE) === 1) {
            $section = (string) substr($section, 0, (int) $sumM[0][1]);
        }
        $lines = explode("\n", $section);
        $count = count($lines);
        for ($i = 0; $i < $count; $i++) {
            if (preg_match('/^\s*(\d+)\)\s+(.+?):(\d+)\s*$/', $lines[$i], $m) !== 1) {
                continue;
            }
            $file = str_replace('\\', '/', $m[2]);
            if (str_starts_with($file, $repoRoot . '/')) {
                $file = (string) substr($file, strlen($repoRoot) + 1);
            }
            // The message is the non-empty run of lines after the location, up
            // to the blank line / "Triggered by:" that ends the entry.
            $msg = '';
            $j = $i + 1;
            for (; $j < $count; $j++) {
                $next = rtrim($lines[$j]);
                if ($next === '' || preg_match('/^\s*Triggered by:/i', $next) === 1) {
                    break;
                }
                $msg .= ($msg === '' ? '' : ' ') . ltrim($next);
            }
            $key = $file . ':' . (int) $m[3] . ' | ' . $msg;
            $observed[$key] = ($observed[$key] ?? 0) + 1;
            $i = $j - 1;
        }
    }

    // Sanity: the parsed list and the summary token must agree.
    $observedTotal = array_sum($observed);
    if ($observedTotal !== $reportedTotal) {
        guard_fail(
            "parser disagreement: summary says Deprecations: {$reportedTotal}, "
            . "numbered list yields {$observedTotal} sites. The output format changed; "
            . 'fix the parser, do not trust either number.'
        );
    }

    // ── compare against the disclosed baseline ──────────────────────────────
    /** @var array<string, int> $new */
    $new = [];
    foreach ($observed as $key => $count) {
        $extra = $count - ($expected[$key] ?? 0);
        if ($extra > 0) {
            $new[$key] = $extra;
        }
    }
    $fullRun = $passThrough === [];
    /** @var array<string, int> $missing */
    $missing = [];
    if ($fullRun) {
        foreach ($expected as $key => $count) {
            $short = $count - ($observed[$key] ?? 0);
            if ($short > 0) {
                $missing[$key] = $short;
            }
        }
    }

    if ($exitCode !== 0) {
        // Red tests win: the run's own failure status is what callers must see.
        exit($exitCode);
    }

    $fail = false;
    if ($new !== []) {
        $fail = true;
        fwrite(STDERR, "\nphp85-deprecation-baseline: NEW PHP deprecations beyond the disclosed baseline (band {$band}):\n");
        foreach ($new as $key => $count) {
            fwrite(STDERR, "  +{$count}  {$key}\n");
        }
        fwrite(STDERR, "Fix them at the trigger site, or disclose honestly in {$baselinePath} + CHANGELOG.md 'Known gaps'. Never silence.\n");
    }
    if ($missing !== []) {
        $fail = true;
        fwrite(STDERR, "\nphp85-deprecation-baseline: baseline is OVER-INCLUSIVE for band {$band} — disclosed sites did not fire on a full run:\n");
        foreach ($missing as $key => $count) {
            fwrite(STDERR, "  -{$count}  {$key}\n");
        }
        fwrite(STDERR, "If you cured one, delete it from {$baselinePath} in the same commit — the baseline must match reality.\n");
    }
    if ($fail) {
        exit(1);
    }

    fwrite(STDOUT, "\nphp85-deprecation-baseline: OK — PHP deprecations match the disclosed baseline (band {$band}, "
        . ($fullRun ? 'exact' : 'subset') . ' check, ' . $observedTotal . ' observed / '
        . array_sum($expected) . " disclosed).\n");
    exit(0);
}
