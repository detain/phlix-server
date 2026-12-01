<?php

/**
 * Phlix media server component: Access.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Access;

use DateTime;
use Workerman\MySQL\Connection;

/**
 * Service for managing and querying access schedules.
 *
 * Provides methods to retrieve access schedules for profiles and check
 * if access is currently allowed based on scheduled time windows.
 *
 * @package Phlix\Access
 */
final class AccessScheduleService
{
    /**
     * Staleness bound, in nanoseconds, for a profile's memoised schedule rows (#6c).
     *
     * Only the ROWS are memoised. The time-of-day test in
     * {@see AccessSchedule::isActiveAt()} still runs on every call, so a window
     * opening or closing takes effect at its exact boundary. A schedule written by
     * another process reaches this one within 30 s. Writes made by THIS instance
     * clear the memo at once (see {@see self::forgetMemo()}).
     */
    private const SCHEDULE_MEMO_TTL_NS = 30_000_000_000;

    /** Upper bound on the schedule memo; aged-out entries are pruned past it. */
    private const SCHEDULE_MEMO_MAX_ENTRIES = 512;

    /**
     * The active schedule rows per profile id, with the hrtime they were read at.
     *
     * @var array<string, array{at: int|float, schedules: list<AccessSchedule>}>
     */
    private array $activeMemo = [];

    /**
     * Bumped by every {@see self::forgetMemo()} call. A read captures it before the
     * query and stores its result only if it is unchanged afterwards: the query
     * yields to the event loop, so a write made here during it would otherwise be
     * overwritten by rows read before that write (the pre-write rows would then
     * stand for up to the full TTL).
     */
    private int $memoGeneration = 0;

    /**
     * Create a new AccessScheduleService instance.
     *
     * @param Connection $db Database connection for accessing schedule data.
     */
    public function __construct(
        private readonly Connection $db,
    ) {
    }

    /**
     * Get the currently active schedule for a profile.
     *
     * Returns the first active schedule that matches the current day and time,
     * or null if no schedule is currently active.
     *
     * @param string $profileId The profile ID (UUID) to check.
     *
     * @return AccessSchedule|null The active schedule, or null if none is active.
     */
    public function getActiveScheduleForProfile(string $profileId): ?AccessSchedule
    {
        $now = new DateTime();

        // The rows are memoised (#6c); the window test below is evaluated fresh.
        foreach ($this->activeSchedulesFor($profileId) as $schedule) {
            if ($schedule->isActiveAt($now)) {
                return $schedule;
            }
        }

        return null;
    }

    /**
     * The profile's active schedule rows, memoised for SCHEDULE_MEMO_TTL_NS.
     *
     * @return list<AccessSchedule>
     */
    private function activeSchedulesFor(string $profileId): array
    {
        $readAt = hrtime(true);
        $hit = $this->activeMemo[$profileId] ?? null;
        if ($hit !== null && $readAt - $hit['at'] < self::SCHEDULE_MEMO_TTL_NS) {
            return $hit['schedules'];
        }

        // Captured before the query: a write that clears the memo while the query
        // is in flight bumps the generation, and its pre-write rows are not stored.
        $generation = $this->memoGeneration;

        /** @var array<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT * FROM access_schedules WHERE profile_id = ? AND is_active = TRUE',
            [$profileId],
        );

        $schedules = [];
        if (is_array($rows)) {
            foreach ($rows as $row) {
                if (is_array($row)) {
                    $schedules[] = AccessSchedule::fromRow($row);
                }
            }
        }

        if ($generation !== $this->memoGeneration) {
            return $schedules;
        }

        $this->activeMemo[$profileId] = ['at' => $readAt, 'schedules' => $schedules];
        if (count($this->activeMemo) > self::SCHEDULE_MEMO_MAX_ENTRIES) {
            foreach ($this->activeMemo as $id => $entry) {
                if ($readAt - $entry['at'] >= self::SCHEDULE_MEMO_TTL_NS) {
                    unset($this->activeMemo[$id]);
                }
            }
            if (count($this->activeMemo) > self::SCHEDULE_MEMO_MAX_ENTRIES) {
                $this->activeMemo = [];
            }
        }

        return $schedules;
    }

    /**
     * Drop every memoised schedule row. Called by this instance's writes, so an
     * admin edit made here is visible to the very next access check. Also bumps
     * the generation so a read still in flight does not store pre-write rows.
     */
    private function forgetMemo(): void
    {
        $this->activeMemo = [];
        $this->memoGeneration++;
    }

    /**
     * Check if access is allowed for a profile at the current time.
     *
     * Access is ALLOWED when:
     * - The profile has no schedules defined (no restrictions)
     * - No active schedule matches the current time
     *
     * Access is DENIED when:
     * - An active schedule exists that matches the current day and time
     *
     * @param string $profileId The profile ID (UUID) to check.
     *
     * @return bool True if access is allowed, false if denied.
     */
    public function isAccessAllowed(string $profileId): bool
    {
        return $this->getActiveScheduleForProfile($profileId) === null;
    }

    /**
     * Get all schedules for a profile.
     *
     * @param string $profileId The profile ID (UUID) to get schedules for.
     *
     * @return list<AccessSchedule> List of all schedules for the profile.
     */
    public function getSchedulesForProfile(string $profileId): array
    {
        /** @var array<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT * FROM access_schedules WHERE profile_id = ? ORDER BY created_at DESC',
            [$profileId],
        );

        if (!is_array($rows) || $rows === []) {
            return [];
        }

        $schedules = [];
        foreach ($rows as $row) {
            if (is_array($row)) {
                $schedules[] = AccessSchedule::fromRow($row);
            }
        }

        return $schedules;
    }

    /**
     * Get a single schedule by ID.
     *
     * @param int $scheduleId The schedule ID to retrieve.
     *
     * @return AccessSchedule|null The schedule, or null if not found.
     */
    public function getScheduleById(int $scheduleId): ?AccessSchedule
    {
        /** @var array<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT * FROM access_schedules WHERE id = ?',
            [$scheduleId],
        );

        if (!is_array($rows) || $rows === [] || !is_array($rows[0])) {
            return null;
        }

        /** @var array<string, mixed> $firstRow */
        $firstRow = $rows[0];
        return AccessSchedule::fromRow($firstRow);
    }

    /**
     * Normalize day tokens before they reach the `days_of_week` column.
     *
     * S-auth-015: the write path used to implode the caller's array
     * verbatim, so 'Mon' (or ' MON ') could be stored as-is. The HTTP
     * controller validates and lowercases, but the SERVICE is the storage
     * boundary and has non-controller callers — those stored variants are
     * exactly what the strict day gate used to miss (failing a curfew
     * open). Readers are now case-insensitive too
     * ({@see AccessSchedule::isActiveAt()}); this is the belt-and-braces
     * pair that keeps NEW rows canonical without rewriting legacy ones
     * (a data migration is out of this guard's scope).
     *
     * Folding is trim+lowercase ONLY, deliberately not vocabulary
     * validation: rejecting non-day tokens is the controller's job at the
     * HTTP boundary, and an unknown token can never match a day name, so
     * preserving it here cannot fail a curfew open.
     *
     * @param array<string> $daysOfWeek
     *
     * @return list<string>
     */
    private static function normalizeDays(array $daysOfWeek): array
    {
        return array_values(array_map(
            static fn (string $day): string => strtolower(trim($day)),
            $daysOfWeek,
        ));
    }

    /**
     * Create a new access schedule.
     *
     * @param string   $profileId  The profile ID (UUID) this schedule belongs to.
     * @param string   $name       Human-readable name for the schedule.
     * @param string   $startTime  Start time in HH:MM:SS format.
     * @param string   $endTime    End time in HH:MM:SS format.
     * @param array<string> $daysOfWeek Array of day abbreviations.
     * @param bool     $isActive   Whether the schedule is active.
     *
     * @return int The ID of the newly created schedule.
     */
    public function createSchedule(
        string $profileId,
        string $name,
        string $startTime,
        string $endTime,
        array $daysOfWeek,
        bool $isActive = true,
    ): int {
        $daysOfWeekStr = implode(',', self::normalizeDays($daysOfWeek));

        $this->db->query(
            'INSERT INTO access_schedules (profile_id, name, start_time, end_time, days_of_week, is_active)'
            . ' VALUES (?, ?, ?, ?, ?, ?)',
            [$profileId, $name, $startTime, $endTime, $daysOfWeekStr, $isActive],
        );
        $this->forgetMemo();

        /** @var int */
        return (int) $this->db->lastInsertId();
    }

    /**
     * Update an existing access schedule.
     *
     * @param int      $scheduleId The schedule ID to update.
     * @param array<string, mixed> $data Fields to update.
     *
     * @return bool True if the schedule was updated.
     */
    public function updateSchedule(int $scheduleId, array $data): bool
    {
        $sets = [];
        $values = [];

        if (isset($data['name'])) {
            $sets[] = 'name = ?';
            $values[] = $data['name'];
        }

        if (isset($data['start_time'])) {
            $sets[] = 'start_time = ?';
            $values[] = $data['start_time'];
        }

        if (isset($data['end_time'])) {
            $sets[] = 'end_time = ?';
            $values[] = $data['end_time'];
        }

        if (isset($data['days_of_week'])) {
            $sets[] = 'days_of_week = ?';
            /** @var mixed $rawDays */
            $rawDays = $data['days_of_week'];
            if (is_array($rawDays)) {
                /** @var array<string> $rawDaysArr */
                $rawDaysArr = $rawDays;
                $values[] = implode(',', self::normalizeDays($rawDaysArr));
            } elseif (is_string($rawDays)) {
                // Same per-token normalization as the array shape: legacy
                // callers hand the service a raw CSV string here, and
                // 'Mon,tue' must not reach the column either (S-auth-015).
                $values[] = implode(',', self::normalizeDays(explode(',', $rawDays)));
            } else {
                $values[] = '';
            }
        }

        if (isset($data['is_active'])) {
            $sets[] = 'is_active = ?';
            $values[] = (bool) $data['is_active'];
        }

        if (empty($sets)) {
            return false;
        }

        $values[] = $scheduleId;

        $result = $this->db->query(
            'UPDATE access_schedules SET ' . implode(', ', $sets) . ' WHERE id = ?',
            $values,
        );
        $this->forgetMemo();

        // L-7 (security audit 2026-09-29): `return $result !== false` was dead
        // code — Workerman's query() never returns false (failures THROW), so
        // the expression was always true and the docblock's "True if the
        // schedule was updated" was a lie. Same S131 family as
        // {@see \Phlix\Access\StreamSessionService::updateStreamLimit()}, but
        // here the statement is a plain `UPDATE … WHERE id = ?`, NOT an upsert:
        // affected-rows 0 means the id matched nothing, which is genuinely
        // "did not update" (no already-current-row success shape to protect,
        // unlike the upsert's null case). So the honest contract for an id-keyed
        // UPDATE is: the write RAN (int rowcount returned) — MySQL reports 0 on
        // identical-values no-op too, and that IS success for the caller's
        // intent — while `is_int()` guards the shape.
        return is_int($result);
    }

    /**
     * Delete an access schedule.
     *
     * @param int $scheduleId The schedule ID to delete.
     *
     * @return bool True when a row was actually removed; false when the id
     *              matched nothing (L-7: the old `!== false` always said true).
     */
    public function deleteSchedule(int $scheduleId): bool
    {
        $result = $this->db->query(
            'DELETE FROM access_schedules WHERE id = ?',
            [$scheduleId],
        );
        $this->forgetMemo();

        // Mirrors StreamSessionService::deleteStreamLimit's S131 narrowing
        // (`is_int($result) ? $result : 0`): DELETE's rowcount IS the answer,
        // and 0 rows deleted is a miss, not a silent success.
        return is_int($result) ? $result > 0 : false;
    }
}
