<?php

/**
 * Phlix media server component: Access.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Access;

use DateTimeInterface;
use Phlix\Common\Util\RowMap;

/**
 * Represents a time-based access control schedule for a profile.
 *
 * ⚠ L-7 (security audit 2026-09-29): PROSE FIX — this class docblock used to
 * say the window was when access is ALLOWED. The consumer semantics are the
 * INVERSE, and they are the shipped, middleware-enforced truth (see
 * {@see \Phlix\Access\AccessScheduleService::isAccessAllowed()} and
 * `AccessScheduleMiddleware`): a schedule defines a recurring **BLOCKED**
 * ("curfew") window. A profile with NO schedules — or whose schedules do not
 * match the current day/time — is ALLOWED; the moment a matching active
 * schedule exists, access is DENIED.
 *
 * Example: a schedule "School Night Curfew" blocking Monday–Friday 08:00 to
 * 15:00 lets the profile play outside those hours and locks it inside them.
 *
 * @package Phlix\Access
 */
final class AccessSchedule
{
    /**
     * Create a new AccessSchedule instance.
     *
     * @param int           $id         Unique identifier for the schedule.
     * @param string        $profileId  The profile (CHAR(36) UUID) this schedule belongs to.
     * @param string        $name       Human-readable name for the schedule.
     * @param string        $startTime  Start time in HH:MM:SS format.
     * @param string        $endTime    End time in HH:MM:SS format.
     * @param array<string> $daysOfWeek Array of day abbreviations ('mon', 'tue', etc.).
     * @param bool          $isActive   Whether the schedule is currently active.
     */
    public function __construct(
        public readonly int $id,
        public readonly string $profileId,
        public readonly string $name,
        public readonly string $startTime,
        public readonly string $endTime,
        public readonly array $daysOfWeek,
        public readonly bool $isActive,
    ) {
    }

    /**
     * Create an AccessSchedule from a database row.
     *
     * Coercion law lives in {@see \Phlix\Common\Util\RowMap} (E-09 cohort 3);
     * every fallback below is an EXPLICIT call-site default.
     *
     * @param array<string, mixed> $row Raw database row with keys:
     *                                  id, profile_id, name, start_time, end_time,
     *                                  days_of_week, is_active.
     *
     * @return self
     */
    public static function fromRow(array $row): self
    {
        $id = RowMap::intFromNumeric($row, 'id', 0);
        // `access_schedules.profile_id` is CHAR(36) — a `user_profiles.id` UUID
        // (see the explicit "FIX:" note at the head of migration 061). It used
        // to be narrowed with `is_numeric()` + `(int)`, which no UUID can pass,
        // so EVERY hydrated schedule carried `profileId === 0` and shipped
        // `profile_id: 0` in `toArray()`. Narrow strictly with RowMap::str() —
        // the same way {@see ProfileStreamLimit::fromRow()} does.
        $profileId = RowMap::str($row, 'profile_id', '');
        $name = RowMap::str($row, 'name', '');
        $startTime = RowMap::str($row, 'start_time', '00:00:00');
        $endTime = RowMap::str($row, 'end_time', '23:59:59');
        $isActive = RowMap::boolFromCast($row, 'is_active', true);

        $daysOfWeekStr = RowMap::str($row, 'days_of_week', '');
        $daysOfWeek = $daysOfWeekStr !== '' ? explode(',', $daysOfWeekStr) : [];

        return new self(
            id: $id,
            profileId: $profileId,
            name: $name,
            startTime: $startTime,
            endTime: $endTime,
            daysOfWeek: $daysOfWeek,
            isActive: $isActive,
        );
    }

    /**
     * Whether THIS schedule's window APPLIES at the given time.
     *
     * Returns true only if ALL of the following conditions are met:
     * - The schedule is marked as active
     * - The current day of week is in the schedule's days_of_week
     * - The current time is within the start_time and end_time range
     *
     * ⚠ true here means the schedule MATCHES — and per the class docblock
     * (L-7 correction) a matching schedule BLOCKS access; it does not grant
     * it. The method is named for schedule applicability, not permission.
     *
     * @param DateTimeInterface $now The time to check against.
     *
     * @return bool True if the (blocking) window applies at the given time.
     */
    public function isActiveAt(DateTimeInterface $now): bool
    {
        if (!$this->isActive) {
            return false;
        }

        // Check day of week.
        //
        // S-auth-015: the needle was already lowercased but the haystack was
        // matched RAW and strict, so a legacy row storing 'Mon' (or ' MON ')
        // — which the service write path used to persist verbatim — never
        // matched, and a never-matching curfew silently FAILS OPEN: the exact
        // shape of hole this whole guard exists to close. The gate now folds
        // the haystack the same way it folds the needle; case and padding can
        // never re-arm the fail-open direction. Unknown tokens still cannot
        // match any day, and a day that is not listed still returns false
        // before the time window is evaluated (pinned in AccessScheduleTest).
        $dayAbbrev = strtolower(substr($now->format('D'), 0, 3));
        $normalizedDays = array_map(
            static fn (string $day): string => strtolower(trim($day)),
            $this->daysOfWeek,
        );
        if (!in_array($dayAbbrev, $normalizedDays, true)) {
            return false;
        }

        // Check time range
        $currentMinutes = self::timeToMinutes($now->format('H:i:s'));
        $startMinutes = self::timeToMinutes($this->startTime);
        $endMinutes = self::timeToMinutes($this->endTime);

        // Handle overnight schedules (e.g., 22:00 to 06:00)
        if ($startMinutes <= $endMinutes) {
            return $currentMinutes >= $startMinutes && $currentMinutes <= $endMinutes;
        }

        // Overnight: allowed if current time is after start OR before end
        return $currentMinutes >= $startMinutes || $currentMinutes <= $endMinutes;
    }

    /**
     * Convert a time string (HH:MM:SS) to minutes since midnight.
     *
     * @param string $time Time in HH:MM:SS format.
     *
     * @return int Minutes since midnight (0-1440).
     */
    private static function timeToMinutes(string $time): int
    {
        $parts = explode(':', $time);
        $hours = (int) ($parts[0] ?? 0);
        $minutes = (int) ($parts[1] ?? 0);
        $seconds = (int) ($parts[2] ?? 0);

        // intdiv, not `/ 60`: this file declares strict_types=1, so any time whose
        // seconds component is not a multiple of 60 (e.g. "00:10:30") made `/`
        // yield a float and the `: int` return type raise a TypeError at runtime.
        // Truncating to whole minutes is what the declared 0-1440 range means.
        //
        // Prevention note (S119/S336, answered in S120 2026-07-27, execution-verified
        // against PHPStan 2.2.5, the version locked in composer.lock at the time of
        // writing): PHPStan level 9 does NOT flag this /-into-:int shape. It reports
        // "should return int but returns float" for an explicit float literal, but
        // reports nothing for the division form, because PHPStan types `$int / 60`
        // as a benevolent (float|int) union — it never concludes the expression IS
        // a float. So a static-analysis gate cannot pin this; only a test that
        // reaches this line with a non-multiple-of-60 seconds component can.
        return intdiv($hours * 3600 + $minutes * 60 + $seconds, 60);
    }

    /**
     * Convert the schedule to an array representation.
     *
     * @return array{
     *     id: int,
     *     profile_id: string,
     *     name: string,
     *     start_time: string,
     *     end_time: string,
     *     days_of_week: array<string>,
     *     is_active: bool
     * }
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'profile_id' => $this->profileId,
            'name' => $this->name,
            'start_time' => $this->startTime,
            'end_time' => $this->endTime,
            'days_of_week' => $this->daysOfWeek,
            'is_active' => $this->isActive,
        ];
    }
}
