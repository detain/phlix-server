<?php

/**
 * Phlix media server component: Common.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Common\Time;

/**
 * The ONE mint for PHP-side DATETIME column stamps (S-server-plugins-25).
 *
 * Finding phlix-server-plugins-045 recorded two clock idioms writing the same
 * conceptual timestamp-column family: the plugin/theme repositories minted
 * wall-clock strings from `new DateTimeImmutable('now')` — the HOST clock,
 * `date.timezone`-dependent (America/New_York on the dev box) — while the
 * webhook family stamps every column server-side with `NOW()`/`NOW(6)`, which
 * is the DB clock (UTC on CI and prod). Two axes, one family: rows written
 * around a DST change or on a misconfigured host drift by the host's UTC
 * offset, and the 00:00–04:00Z TZ-skew flake class lives in exactly that gap.
 *
 * The law this class anchors (guarded by
 * `tests/Unit/Common/Time/ClockSourceGuardTest.php`): each managed table
 * family has ONE written path. The php-minted families —
 * `plugins.installed_at`, `plugin_settings.updated_at`,
 * `theme_media.scanned_at` — write their stamps ONLY through
 * {@see StampClock::stamp()}. The mysql-clocked webhook family
 * (`webhooks`, `webhook_logs`, `webhook_subscriptions`, `webhook_events`,
 * `webhook_deliveries`) writes its timestamps ONLY server-side
 * (`NOW()`, `NOW(6)`, `DATE_ADD(NOW(6), INTERVAL ? SECOND)`, or a column
 * DEFAULT) and must bind no PHP mint into a timestamp column at all.
 *
 * Stamps are UTC-normalized so the php-minted axis equals the DB-clock axis
 * the sibling webhook columns already use. Read paths keep parsing the stored
 * naive digits as before — the wall-clock display of pre-fix rows is
 * unchanged, and the two families were already ≤ a host-offset apart; the fix
 * is the axis of NEW writes.
 *
 * @package Phlix\Common\Time
 * @since   in-lane (S-server-plugins-25 / finding phlix-server-plugins-045)
 */
final class StampClock
{
    /**
     * DATETIME grammar — year-month-day, space, hour:min:sec, zero-padded —
     * the historical inline literals of the three php-minted repositories
     * reproduced verbatim; only the clock axis changed. Stamped with it means
     * a stored string is ALWAYS UTC wall clock, never host-local.
     */
    public const FORMAT = 'Y-m-d H:i:s';

    /**
     * Static-entry helper — like {@see HttpDate}, there is nothing to
     * instantiate and the private constructor says so.
     */
    private function __construct()
    {
    }

    /**
     * The current instant on the UTC axis, explicitly — never via the
     * process-default timezone.
     */
    public static function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    /**
     * The DATETIME stamp to bind into a php-minted timestamp column.
     *
     * With no argument this mints the current instant (the three
     * `(new DateTimeImmutable('now'))->format(...)` sites it replaces). With
     * an explicit instant — e.g. the caller-minted `ThemeMedia::$scannedAt` —
     * the instant is KEPT and only its axis normalized to UTC, so callers may
     * continue to mint at their decision point while the write boundary
     * remains the single idiom.
     */
    public static function stamp(?\DateTimeImmutable $moment = null): string
    {
        return ($moment ?? self::now())
            ->setTimezone(new \DateTimeZone('UTC'))
            ->format(self::FORMAT);
    }
}
