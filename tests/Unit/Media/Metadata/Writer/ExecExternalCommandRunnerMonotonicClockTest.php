<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Metadata\Writer;

use PHPUnit\Framework\TestCase;

/**
 * phlix-server__metadata::S-metadata-007 — the runner's deadline math must read
 * the MONOTONIC clock, and that law must survive a future edit.
 *
 * ## Why a static guard rather than a behavioral test
 *
 * The defect finding is that a wall-clock NTP step taken mid-remux can stall or
 * prematurely cut an external metadata write. Nothing in a PHPUnit process can
 * step the system clock mid-call, so no behavioral test can distinguish
 * `microtime(true)` from `hrtime(true)` — both advance at the same rate under a
 * stable clock, which is exactly why the swap is behavior-identical on the happy
 * path. The estate law for a cure whose teeth are structural (S-shell-017/033/046,
 * S-edge-007/022) is a source-form assertion over the real file, and this is that
 * assertion: extinction of the wall-clock call, presence of the monotonic one at
 * every site, and one declared scale crossing.
 *
 * ## The scanner is token-based, so prose cannot launder a violation
 *
 * The S-shell-017 lesson: a regex over raw source let a mutation pass because the
 * forbidden word still appeared in an explanatory comment. Here every rule reads
 * `token_get_all()` output, so comments are structurally invisible — a docblock
 * that NAMES `microtime(true)` to explain the law (this file's own target does)
 * never convicts, and a real call hidden inside a comment never hides. String
 * literals are likewise not calls, so only T_STRING function-name tokens count.
 *
 * ## The numeric-domain law this pins (estate law from S-playback-038)
 *
 * `hrtime(true)` returns an int of NANOSECONDS; `microtime(true)` returned a float
 * of SECONDS. Every quantity this class reasons about — the caller's
 * `$timeoutSeconds`, `KILL_GRACE_SECONDS`, `DRAIN_STOP_MARGIN_SECONDS`, the
 * elapsed value `classify()` compares against the deadline, the `stream_select()`
 * budget — is denominated in SECONDS. So the fix must change the CLOCK, not the
 * domain, and a `/ 1_000` where `/ 1_000_000_000` belongs is a six-orders-of-
 * magnitude timeout bug that no test here would catch by behavior alone. Hence the
 * scale census below: one nanosecond-scale literal (the declared constant), one
 * microseconds-scale literal (the `stream_select()` seconds->µs step that predates
 * this change and must stay), and every crossing expressed as
 * `self::NANOS_PER_SECOND` — an inlined `1e9`, a stray `1000`, or a second
 * `1000000` all redden this file.
 *
 * ## Non-vacuity
 *
 * `testTheGuardConvictsMutantsAndRefusesCleanShapes()` runs the same readers over
 * mutants of the real source (wall-clock reintroduced, deadline math deleted, the
 * scale fudged three different ways) and over clean shapes, so a green here is
 * evidence the assertions bite rather than that they scan nothing.
 */
final class ExecExternalCommandRunnerMonotonicClockTest extends TestCase
{
    private const RUNNER_FILE = __DIR__ . '/../../../../../src/Media/Metadata/Writer/ExecExternalCommandRunner.php';

    /** The four interval sites the finding names (:99, :128, :162, :179 pre-fix). */
    private const EXPECTED_HRTIME_SITES = 4;

    /** Seconds <-> nanoseconds crossings: stop-instant, elapsed, remaining. */
    private const EXPECTED_SCALE_CROSSINGS = 3;

    public function testTheGuardItselfIsPresentAtItsCanonicalPath(): void
    {
        // Own-coverage law: renaming or deleting this tripwire reddens the suite
        // from inside the suite, so the source-form gate cannot be dropped quietly.
        self::assertFileExists(
            __DIR__ . '/ExecExternalCommandRunnerMonotonicClockTest.php',
            'the monotonic-clock tripwire must live at tests/Unit/Media/Metadata/Writer/'
        );
    }

    public function testTheRunnerCallsNoWallClockTimer(): void
    {
        foreach (['microtime', 'time'] as $forbidden) {
            self::assertSame(
                [],
                self::callSites(self::runnerCode(), $forbidden),
                "the Monotonic Time law forbids $forbidden() for elapsed intervals in "
                . 'ExecExternalCommandRunner: a clock step taken mid-remux would move the deadline '
                . 'that bounds the metadata-write fork.'
            );
        }
    }

    public function testEveryIntervalSiteReadsTheMonotonicAxis(): void
    {
        // Presence pin: extinction alone is satisfiable by deleting the timing
        // entirely (a hardcoded elapsed would also silence a grep), so the sites
        // the finding names must actually call hrtime(true).
        $sites = self::callSites(self::runnerCode(), 'hrtime');

        self::assertCount(
            self::EXPECTED_HRTIME_SITES,
            $sites,
            'the four interval sites must each read hrtime(true) — found at lines ' . implode(', ', $sites)
        );
        foreach ($sites as $line) {
            self::assertTrue(
                self::hrtimeCalledWithTrue(self::runnerCode(), $line),
                "the hrtime() call at line $line must pass true (nanoseconds); a bare hrtime() is seconds-resolution."
            );
        }
    }

    public function testTheNanosecondScaleIsCrossedThroughOneDeclaredConstant(): void
    {
        $code = self::runnerCode();

        // The scale census: exactly the declared nanoseconds-per-second constant
        // and the pre-existing stream_select() seconds->microseconds step. Any
        // inlined 1e9 / 1e6 / 1e3 at a call site is the six-orders bug.
        self::assertSame(
            [1_000_000, 1_000_000_000],
            self::clockScaleLiterals($code),
            'ExecExternalCommandRunner must carry exactly one nanosecond-scale literal (the '
            . 'NANOS_PER_SECOND declaration) and the one microsecond literal the stream_select() '
            . 'budget split already used; a second scale literal means a hand-inlined conversion '
            . 'whose divisor nobody checked.'
        );

        self::assertSame(
            self::EXPECTED_SCALE_CROSSINGS,
            substr_count($code, 'self::NANOS_PER_SECOND'),
            'every seconds <-> nanoseconds crossing must name the constant — the stop-instant '
            . 'scale, the elapsed conversion and the remaining-budget conversion.'
        );
    }

    public function testTheElapsedBudgetStillReachesClassifyInSeconds(): void
    {
        // Domain pin, not clock pin: classify() compares elapsed against
        // $deadlineSeconds, so the value handed it must be seconds. Pinning the
        // signature and the comparison keeps a future "consistency" refactor from
        // converting the argument to nanoseconds and silently arming a
        // deadline that fires 1e9 seconds late.
        $code = self::runnerCode();

        self::assertMatchesRegularExpression(
            '/private function classify\(int \$exitCode, float \$elapsedSeconds, int \$deadlineSeconds\)/',
            $code,
            'classify() must keep reading its elapsed argument as SECONDS.'
        );
        self::assertMatchesRegularExpression(
            '/\$elapsedSeconds >= \$deadlineSeconds - 0\.25/',
            $code,
            'the deadline comparison must stay a seconds-to-seconds comparison.'
        );
        self::assertMatchesRegularExpression(
            '/\$elapsed = \(hrtime\(true\) - \$startedAtNs\) \/ self::NANOS_PER_SECOND;/',
            $code,
            'the elapsed value must be the nanosecond delta divided by the declared constant, '
            . 'so it arrives at classify() in the same seconds domain it always had.'
        );
    }

    public function testTheGuardConvictsMutantsAndRefusesCleanShapes(): void
    {
        $real = self::runnerCode();

        $convicting = [
            'wall-clock-reintroduced' => str_replace('hrtime(true)', 'microtime(true)', $real),
            'timing-deleted-hardcoded' => preg_replace(
                '/\$elapsed = \(hrtime\(true\) - \$startedAtNs\) \/ self::NANOS_PER_SECOND;/',
                '$elapsed = 1.0;',
                $real
            ),
            'scale-fudged-to-milliseconds' => str_replace(
                'private const NANOS_PER_SECOND = 1_000_000_000.0;',
                'private const NANOS_PER_SECOND = 1000.0;',
                $real
            ),
            'scale-inlined-at-a-crossing' => str_replace(
                '$elapsed = (hrtime(true) - $startedAtNs) / self::NANOS_PER_SECOND;',
                '$elapsed = (hrtime(true) - $startedAtNs) / 1_000_000_000.0;',
                $real
            ),
            'crossing-dropped-for-microseconds' => str_replace(
                '$elapsed = (hrtime(true) - $startedAtNs) / self::NANOS_PER_SECOND;',
                '$elapsed = (hrtime(true) - $startedAtNs) / 1000;',
                $real
            ),
            'classify-converted-to-nanoseconds' => str_replace(
                'float $elapsedSeconds, int $deadlineSeconds',
                'int $elapsedNanos, int $deadlineSeconds',
                $real
            ),
        ];
        foreach ($convicting as $shape => $code) {
            self::assertTrue(
                is_string($code) && $code !== $real,
                "canary '$shape': the mutation must find its target in the real source"
            );
            self::assertNotSame(
                self::violations($real),
                self::violations((string) $code),
                "canary: the '$shape' shape must redden at least one rule — a guard that "
                . 'cannot see this mutation has no teeth.'
            );
        }

        // Clean shapes must NOT convict, which is what makes the comment-proof
        // property safe to rely on rather than a lucky absence of prose.
        $clean = [
            'prose-naming-the-law' => "<?php\n/** Not microtime(true) — that was the bug. */\n\$x = hrtime(true) + 1_000_000_000;\n",
            'literal-holding-the-word' => "<?php\n\$why = 'microtime';\n\$t = hrtime(true);\n",
        ];
        foreach ($clean as $shape => $source) {
            self::assertSame([], self::callViolations($source), "canary: the '$shape' shape must never convict");
        }
    }

    /**
     * Every violation this file's rules would report, as a flat list, so the
     * mutant canary can assert that a mutation CHANGES the verdict.
     *
     * @return list<string>
     */
    private static function violations(string $code): array
    {
        $out = [];
        foreach (['microtime', 'time'] as $forbidden) {
            foreach (self::callSites($code, $forbidden) as $line) {
                $out[] = "wall-clock:$forbidden@$line";
            }
        }

        $hrtimeSites = self::callSites($code, 'hrtime');
        if (count($hrtimeSites) !== self::EXPECTED_HRTIME_SITES) {
            $out[] = 'hrtime-sites:' . count($hrtimeSites);
        }
        foreach ($hrtimeSites as $line) {
            if (!self::hrtimeCalledWithTrue($code, $line)) {
                $out[] = "hrtime-no-true@$line";
            }
        }

        if (self::clockScaleLiterals($code) !== [1_000_000, 1_000_000_000]) {
            $out[] = 'scale-census:' . implode('+', array_map('strval', self::clockScaleLiterals($code)));
        }
        if (substr_count($code, 'self::NANOS_PER_SECOND') !== self::EXPECTED_SCALE_CROSSINGS) {
            $out[] = 'crossings:' . substr_count($code, 'self::NANOS_PER_SECOND');
        }
        if (preg_match('/float \$elapsedSeconds, int \$deadlineSeconds/', $code) !== 1) {
            $out[] = 'classify-domain';
        }
        if (preg_match('/\$elapsedSeconds >= \$deadlineSeconds - 0\.25/', $code) !== 1) {
            $out[] = 'classify-comparison';
        }
        if (preg_match('/\$elapsed = \(hrtime\(true\) - \$startedAtNs\) \/ self::NANOS_PER_SECOND;/', $code) !== 1) {
            $out[] = 'elapsed-conversion';
        }

        return $out;
    }

    /**
     * Only the clock-call rules, for the clean-shape canaries (those fixtures are
     * not the runner and must not trip the structural pins for a reason unrelated
     * to the comment-proof property under test).
     *
     * @return list<string>
     */
    private static function callViolations(string $code): array
    {
        $out = [];
        foreach (['microtime', 'time'] as $forbidden) {
            foreach (self::callSites($code, $forbidden) as $line) {
                $out[] = "$forbidden@$line";
            }
        }

        return $out;
    }

    /** The runner's source with comments removed, so prose cannot forge or hide a hit. */
    private static function runnerCode(): string
    {
        $source = file_get_contents(self::RUNNER_FILE);
        self::assertIsString($source, 'the runner under guard must be readable at ' . self::RUNNER_FILE);

        $out = '';
        foreach (token_get_all($source) as $token) {
            if (is_string($token)) {
                $out .= $token;
                continue;
            }
            // Each removed comment leaves a newline, so two code lines can never
            // splice into a false adjacency.
            $out .= $token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT ? "\n" : $token[1];
        }

        return $out;
    }

    /**
     * Line numbers of every CALL to $function — a T_STRING name token immediately
     * followed by '(' and not preceded by an object/operator arrow or a
     * declaration keyword, so a method named `hrtime` on some other class and a
     * quoted literal are both out of the census.
     *
     * @return list<int>
     */
    private static function callSites(string $code, string $function): array
    {
        $tokens = token_get_all($code);
        $count = count($tokens);
        $sites = [];

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (!is_array($token) || $token[0] !== T_STRING || $token[1] !== $function) {
                continue;
            }

            $prev = self::previousSignificant($tokens, $i);
            if (
                is_array($prev)
                && in_array(
                    $prev[0],
                    [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_STRING],
                    true
                )
            ) {
                continue;
            }

            $next = $tokens[$i + 1] ?? null;
            if ($next === '(') {
                $sites[] = $token[2];
            }
        }

        return $sites;
    }

    /** True when the hrtime call starting at $line passes the literal `true`. */
    private static function hrtimeCalledWithTrue(string $code, int $line): bool
    {
        $tokens = token_get_all($code);
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (!is_array($token) || $token[0] !== T_STRING || $token[1] !== 'hrtime' || $token[2] !== $line) {
                continue;
            }

            $open = $i + 1;
            if (($tokens[$open] ?? null) !== '(') {
                return false;
            }
            $arg = $tokens[$open + 1] ?? null;

            return is_array($arg) && $arg[0] === T_STRING && strtolower($arg[1]) === 'true';
        }

        return false;
    }

    /**
     * Numeric literals in code whose value is a clock scale (1e3, 1e6, 1e9),
     * ascending and de-duplicated, so an inlined conversion or a wrong divisor is
     * visible as a changed census rather than as plausible-looking prose.
     *
     * @return list<int>
     */
    private static function clockScaleLiterals(string $code): array
    {
        $found = [];
        foreach (token_get_all($code) as $token) {
            if (!is_array($token) || ($token[0] !== T_LNUMBER && $token[0] !== T_DNUMBER)) {
                continue;
            }
            $value = (int) (float) str_replace('_', '', $token[1]);
            if (in_array($value, [1_000, 1_000_000, 1_000_000_000], true)) {
                $found[$value] = true;
            }
        }
        $list = array_keys($found);
        sort($list);

        return array_map('intval', $list);
    }

    /** @param list<array{0:int,1:string,2:int}|string> $tokens */
    private static function previousSignificant(array $tokens, int $index): mixed
    {
        for ($i = $index - 1; $i >= 0; $i--) {
            $token = $tokens[$i];
            if (is_array($token) && ($token[0] === T_WHITESPACE || $token[0] === T_COMMENT)) {
                continue;
            }

            return $token;
        }

        return null;
    }
}
