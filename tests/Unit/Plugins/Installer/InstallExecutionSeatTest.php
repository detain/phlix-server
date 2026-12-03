<?php

/**
 * Phlix media server component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Installer;

use Phlix\Plugins\Exception\PluginInstallException;
use Phlix\Plugins\Installer\ComposerRunner;
use Phlix\Plugins\Installer\HttpInstaller;
use Phlix\Plugins\Installer\InstallExecutionSeat;
use PHPUnit\Framework\TestCase;

/**
 * {@see InstallExecutionSeat} — the default-deny guard that keeps the
 * blocking plugin legs (download/extract/Composer) off resident HTTP
 * workers (finding phlix-server-plugins-017, S-server-plugins-06).
 *
 * The seat is process-local static state, so every test here must leave it
 * closed; the restore-on-throw case is exactly the leak this relies on.
 */
final class InstallExecutionSeatTest extends TestCase
{
    public function test_a_plain_process_is_not_a_seat(): void
    {
        self::assertFalse(InstallExecutionSeat::isBlockingSeat());
    }

    public function test_assert_refuses_and_names_the_site_and_the_cure(): void
    {
        try {
            InstallExecutionSeat::assertBlockingSeat('ComposerRunner::install');
            self::fail('Expected the seat guard to refuse a non-seat process.');
        } catch (PluginInstallException $e) {
            self::assertStringContainsString('ComposerRunner::install', $e->getMessage());
            self::assertStringContainsString('not a marked install seat', $e->getMessage());
            self::assertStringContainsString('202', $e->getMessage());
        }

        // A refused assert must not have opened the seat on the way out.
        self::assertFalse(InstallExecutionSeat::isBlockingSeat());
    }

    public function test_run_blocking_opens_the_seat_for_the_work_and_closes_after(): void
    {
        $seen = null;
        $out = InstallExecutionSeat::runBlocking(static function () use (&$seen): string {
            $seen = InstallExecutionSeat::isBlockingSeat();

            return 'work-done';
        });

        self::assertTrue($seen, 'the leg ran without a marked seat');
        self::assertSame('work-done', $out);
        self::assertFalse(InstallExecutionSeat::isBlockingSeat());
    }

    public function test_nesting_restores_the_previous_value_not_a_blind_close(): void
    {
        InstallExecutionSeat::runBlocking(static function (): void {
            self::assertTrue(InstallExecutionSeat::isBlockingSeat());

            InstallExecutionSeat::runBlocking(static function (): void {
                self::assertTrue(InstallExecutionSeat::isBlockingSeat());
            });

            // The inner frame closed; the OUTER seat must survive it.
            self::assertTrue(InstallExecutionSeat::isBlockingSeat());
        });

        self::assertFalse(InstallExecutionSeat::isBlockingSeat());
    }

    public function test_a_throw_inside_the_work_still_restores_the_seat(): void
    {
        $message = 'WORK NEVER RAN';
        try {
            InstallExecutionSeat::runBlocking(static function (): void {
                throw new \RuntimeException('leg exploded');
            });
        } catch (\RuntimeException $e) {
            $message = $e->getMessage();
        }

        self::assertSame('leg exploded', $message);

        // finally-restore: the throw must not leave a permanently open seat —
        // that would silently re-admit blocking work on this (HTTP-shaped)
        // process for the rest of its life.
        self::assertFalse(InstallExecutionSeat::isBlockingSeat());
    }

    // ------------------------------------------------------------------
    // Entry probes: the guard sits at the blocking legs' FIRST statement, so
    // a non-seat call fails WITHOUT touching composer, the network, or disk.
    // ------------------------------------------------------------------

    public function test_composer_runner_install_refuses_a_non_seat_call(): void
    {
        $this->expectException(PluginInstallException::class);
        $this->expectExceptionMessage('ComposerRunner::install');

        (new ComposerRunner())->install('/tmp/seat-probe-does-not-need-to-exist');
    }

    public function test_http_installer_install_refuses_a_non_seat_call(): void
    {
        $this->expectException(PluginInstallException::class);
        $this->expectExceptionMessage('HttpInstaller::install');

        (new HttpInstaller('/tmp/seat-probe-plugins'))->install('https://example.invalid/p.tar.gz');
    }

    public function test_the_legs_run_when_a_seat_is_marked(): void
    {
        // Positive-direction probe: under a seat, the guard is NOT what stops
        // the call — ComposerRunner proceeds far enough to fail on the absent
        // composer.json (a different message), proving the seat admits work.
        try {
            InstallExecutionSeat::runBlocking(static function (): void {
                (new ComposerRunner())->install('/tmp/seat-probe-does-not-need-to-exist');
            });
            self::fail('Expected the missing-composer.json refusal from the real leg.');
        } catch (PluginInstallException $e) {
            self::assertStringNotContainsString('install seat', $e->getMessage());
            self::assertStringContainsString('composer.json', $e->getMessage());
        }

        self::assertFalse(InstallExecutionSeat::isBlockingSeat());
    }
}
