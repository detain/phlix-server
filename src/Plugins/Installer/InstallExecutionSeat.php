<?php

/**
 * Phlix media server component: Installer.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Plugins\Installer;

use Phlix\Plugins\Exception\PluginInstallException;
use Throwable;

/**
 * The per-process seat that decides whether blocking plugin work may run HERE.
 *
 * ## What this guards
 *
 * A plugin install/update is minutes of blocking I/O and subprocess work:
 * download-to-temp, archive extraction, and up to two 120-second Composer
 * {@see ComposerRunner} legs. On a resident Workerman HTTP worker that is
 * ALSO serving media requests, any single one of those legs freezes the
 * worker's event loop for its whole duration — which is exactly the defect
 * finding phlix-server-plugins-017 measured (S-server-plugins-06).
 *
 * ## The posture: default-deny
 *
 * A process may run the blocking legs only after it has marked itself a
 * seat via {@see self::runBlocking()}. Three seats exist, each deliberate:
 *
 *  - the count=1 `plugin-auto-update` managed worker fork, whose queue drain
 *    and sweep wrap every leg ({@see \Phlix\Plugins\Catalog\PluginAutoUpdateWorker});
 *  - the CLI `plugin:install` command, an operator context with no event loop
 *    to starve ({@see \Phlix\Console\Commands\PluginInstallCommand});
 *  - test harnesses exercising the installer directly, which wrap their call
 *    the same way.
 *
 * HTTP workers never call {@see self::runBlocking()} — they enqueue a job
 * (see the 202 endpoints on the admin controllers) and the drain above runs
 * it. The guard at the {@see HttpInstaller}::install() and
 * {@see ComposerRunner}::install() entries therefore converts a discipline
 * into a mechanism: a future controller that tried to install inline would
 * FAIL, loudly, instead of silently re-introducing the stall.
 *
 * ## Mechanism notes
 *
 * The flag is process-local static state — deliberately: the thing being
 * decided is "what kind of process am I", which is exactly what a fork-
 * scoped, non-persisted boolean models. {@see self::runBlocking()} restores
 * the PREVIOUS value in a `finally`, so nesting is safe and a throw inside
 * the work can never leave a seat permanently open.
 *
 * @package Phlix\Plugins\Installer
 * @since 1.10
 */
final class InstallExecutionSeat
{
    private static bool $blockingSeat = false;

    /**
     * Run `$work` with this process marked as a blocking seat.
     *
     * @template T
     * @param callable(): T $work
     *
     * @return T Whatever the work returned.
     *
     * @throws Throwable Anything the work threw — the seat is restored first
     *                   (`finally`), never swallowed here.
     */
    public static function runBlocking(callable $work): mixed
    {
        $previous = self::$blockingSeat;
        self::$blockingSeat = true;

        try {
            return $work();
        } finally {
            self::$blockingSeat = $previous;
        }
    }

    /**
     * True when this process currently holds a marked blocking seat.
     */
    public static function isBlockingSeat(): bool
    {
        return self::$blockingSeat;
    }

    /**
     * Refuse blocking plugin work unless this process is a marked seat.
     *
     * Called at the entry of every blocking leg. The thrown message names the
     * site and the cure because whoever (or whatever test) trips it is by
     * definition in the wrong place and needs the vocabulary to fix it.
     *
     * @param string $site Human-readable call site, e.g. `ComposerRunner::install`.
     *
     * @throws PluginInstallException When no seat is marked.
     */
    public static function assertBlockingSeat(string $site): void
    {
        if (self::$blockingSeat) {
            return;
        }

        throw new PluginInstallException(sprintf(
            'Blocking plugin work at %s was refused: this process is not a marked install seat.'
            . ' Admin requests must enqueue a plugin_install_jobs row (202 + job id) and let the'
            . ' plugin-auto-update worker drain it; operator/CLI and direct installer tests wrap'
            . ' the call in InstallExecutionSeat::runBlocking(). See docs/dev/BLOCKING_IO_EXCEPTIONS.md.',
            $site,
        ));
    }

    private function __construct()
    {
    }
}
