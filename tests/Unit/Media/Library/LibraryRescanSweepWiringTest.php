<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Library;

use PHPUnit\Framework\TestCase;

/**
 * S-server-once-30 — the start.php structural delegate pin.
 *
 * `start.php` runs outside PHPUnit — no CI job executes the daemon — so the
 * scheduled-rescan sweep's due-decision lives in
 * {@see \Phlix\Media\Library\LibraryRescanSweep} and is pinned here against
 * start.php's SOURCE (comments stripped, so the assertions cannot be satisfied
 * by the explanatory comment block next to the code), in the same family as
 * {@see \Phlix\Tests\Unit\Server\Integrations\Trakt\TraktSyncBootWiringTest}
 * and {@see \Phlix\Tests\Unit\Media\Library\FolderWatchWiringTest}. The failure
 * guarded is "the call site was never added / the bare-interval shape came
 * back / the sweep arms even when the knob is off", none of which any runtime
 * test in this suite can observe.
 *
 * @package Phlix\Tests\Unit\Media\Library
 */
final class LibraryRescanSweepWiringTest extends TestCase
{
    public function testStartPhpDelegatesTheRescanSweepToLibraryRescanSweep(): void
    {
        $code = $this->startPhpWithoutComments();

        // Guard is vacuous unless the sweep block is present in the stripped source.
        self::assertStringContainsString(
            "'scan_interval_minutes'",
            $code,
            'guard is vacuous unless the scanner knob read is present in the stripped source',
        );

        // The due-decision must be delegated, not re-invented inline.
        self::assertStringContainsString(
            'LibraryRescanSweep::runIfDue(',
            $code,
            'start.php must route every rescan sweep tick through LibraryRescanSweep::runIfDue()',
        );

        // The fan-out must be the production one over the real repositories.
        self::assertStringContainsString(
            'enqueueRescansForAllLibraries(',
            $code,
            'start.php must enqueue through LibraryRescanSweep::enqueueRescansForAllLibraries()',
        );

        // The timer must be armed at the SWEEP cadence, not the bare interval.
        self::assertMatchesRegularExpression(
            '/Timer::add\(\s*\\\\Phlix\\\\Media\\\\Library\\\\LibraryRescanSweep::DEFAULT_SWEEP_SECONDS/',
            $code,
            'start.php must arm the rescan timer at LibraryRescanSweep::DEFAULT_SWEEP_SECONDS — '
            . 'the bare-interval shape (first tick a full interval after boot) is the S340 defect.',
        );

        // The bare-interval arming must be impossible: no Timer::add armed at the
        // raw knob value. (The minutes still appear, but only as the
        // due-interval argument to runIfDue, in seconds.)
        self::assertDoesNotMatchRegularExpression(
            '/Timer::add\(\s*\$scanIntervalMinutes/',
            $code,
            'Timer::add() may never take the configured interval directly',
        );

        // The configured interval must reach the due-decision in seconds.
        self::assertStringContainsString(
            '$scanIntervalMinutes * 60',
            $code,
            'the configured interval (minutes * 60) must be passed to the due-decision as seconds',
        );

        // The arm gate must require a positive interval: at the shipped default
        // of 0 nothing is registered at all (the acceptance requirement that the
        // timer is ps-visible only when armed).
        self::assertMatchesRegularExpression(
            '/if \(\s*\$scanIntervalMinutes > 0\s*\)/',
            $code,
            'the arm gate must require a positive interval — knob off must arm nothing',
        );
    }

    public function testSweepArmsInTheBackgroundTimerWorkerAfterTheExistingTimers(): void
    {
        $code = $this->startPhpWithoutComments();

        $backgroundTimers = strpos($code, 'startBackgroundTimers()');
        $sweepArming = strpos($code, 'LibraryRescanSweep::runIfDue(');

        self::assertIsInt($backgroundTimers, 'the background timer worker block must exist');
        self::assertIsInt($sweepArming, 'the rescan sweep arming must exist');
        self::assertGreaterThan(
            $backgroundTimers,
            $sweepArming,
            'the rescan sweep must arm inside the background-timers worker, after the '
            . 'existing startBackgroundTimers() registrations — not in the HTTP worker',
        );
    }

    /** start.php source with all comments removed. */
    private function startPhpWithoutComments(): string
    {
        $path = dirname(__DIR__, 4) . '/start.php';
        $source = file_get_contents($path);
        self::assertIsString($source);

        $out = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token)) {
                if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                    continue;
                }
                $out .= $token[1];
                continue;
            }
            $out .= $token;
        }

        return $out;
    }
}
