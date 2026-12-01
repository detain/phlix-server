<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Access;

use DateTimeImmutable;
use Phlix\Access\AccessSchedule;
use Phlix\Access\AccessScheduleService;
use Phlix\Access\ProfileStreamLimit;
use Phlix\Access\ProfileTag;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

/**
 * Regression tests for the timeToMinutes() intdiv fix (S146 / commit 06fff05d,
 * pinned by S336).
 *
 * Before the fix, timeToMinutes() ended with `(...) / 60`. This file declares
 * strict_types=1, so any time whose seconds component is not a multiple of 60
 * (e.g. "00:10:30", or the fromRow() default end_time "23:59:59") made `/`
 * yield a float and the `: int` return type raised a TypeError at runtime.
 * That crashed isActiveAt() -> getActiveScheduleForProfile() -> isAccessAllowed()
 * for 59 of every 60 seconds.
 *
 * These tests exercise the REAL classes (never a mirror): the full service call
 * graph enters AccessScheduleService::getActiveScheduleForProfile() line 69, and
 * the isActiveAt() cases pin every second of the clock and the boundary
 * semantics so the intdiv fix cannot regress unnoticed.
 *
 * Red-on-revert vs boundary-pinning: every test where timeToMinutes() receives
 * a time with a non-`:00` seconds component (as a probe OR as a schedule bound)
 * goes RED on the pre-fix token `/ 60`, because the division yields a float and
 * the `: int` return type raises TypeError under strict_types. That set is
 * Test A (end bound "23:59:59"), Test B (seconds 01..59), the two one-second
 * tests (probe "09:59:59" in testOneSecondBeforeStartIsDenied, and end bound
 * "11:59:59" in testOneSecondAfterEndIsDenied), the midnight default
 * ("23:59:59"), the "00:10:30" case, and the overnight test (its "05:59:59"
 * probe). The remaining tests — the two exact-bound probes (all `:00` seconds),
 * testServiceAllowsAccessWhenTheProfileHasNoSchedules (never reaches
 * timeToMinutes), and testInactiveScheduleNeverAllowsAccess (exits at the
 * isActive gate) — stay green pre-fix by design: they pin boundary SEMANTICS,
 * not the intdiv token.
 */
class AccessScheduleTest extends TestCase
{
    /**
     * Build a fixed instant on 2026-08-20 (a Thursday) so the day-of-week gate
     * always passes; the schedules below include all 7 days regardless.
     */
    private function at(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-08-20 ' . $time);
    }

    /**
     * Hydrate a schedule through the real fromRow() path.
     */
    private function schedule(string $startTime, string $endTime, bool $isActive = true): AccessSchedule
    {
        return AccessSchedule::fromRow([
            'id' => 1,
            'profile_id' => 'a1b2c3d4-0000-4000-8000-000000000001',
            'name' => 'TestSchedule',
            'start_time' => $startTime,
            'end_time' => $endTime,
            'days_of_week' => 'mon,tue,wed,thu,fri,sat,sun',
            'is_active' => $isActive,
        ]);
    }

    /**
     * Test A — full call graph through AccessScheduleService (line 69).
     *
     * The row is deliberately deterministic against the REAL current wall clock
     * (getActiveScheduleForProfile uses `new DateTime()`): all 7 days pass the
     * day gate, and 00:00:00-23:59:59 always contains the current time. Post-fix
     * the schedule is ALWAYS active; pre-fix the end_time "23:59:59" ALWAYS
     * threw TypeError. An active matching schedule DENIES access.
     */
    public function testServiceReturnsTheAllDayActiveScheduleForTheProfile(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([
            [
                'id' => 1,
                'profile_id' => 'a1b2c3d4-0000-4000-8000-000000000001',
                'name' => 'AllDay',
                'start_time' => '00:00:00',
                'end_time' => '23:59:59',
                'days_of_week' => 'mon,tue,wed,thu,fri,sat,sun',
                'is_active' => true,
            ],
        ]);

        $service = new AccessScheduleService($db);

        $schedule = $service->getActiveScheduleForProfile('profile-id');
        $this->assertInstanceOf(AccessSchedule::class, $schedule);
        $this->assertSame(1, $schedule->id);
        $this->assertFalse($service->isAccessAllowed('profile-id'));
    }

    /**
     * Test A — a profile with no schedule rows has no restrictions: access is
     * allowed.
     */
    public function testServiceAllowsAccessWhenTheProfileHasNoSchedules(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);

        $service = new AccessScheduleService($db);

        $this->assertNull($service->getActiveScheduleForProfile('profile-id'));
        $this->assertTrue($service->isAccessAllowed('profile-id'));
    }

    /**
     * Test B — no TypeError at ANY second of the clock.
     *
     * The 10:30:00-10:30:59 window contains all 60 seconds. Pre-fix,
     * timeToMinutes() threw TypeError for seconds 01..59 because the seconds
     * component is not a multiple of 60.
     */
    public function testNoTypeErrorAtAnySecondOfTheWindow(): void
    {
        $schedule = $this->schedule('10:30:00', '10:30:59');

        for ($second = 0; $second < 60; $second++) {
            $time = sprintf('10:30:%02d', $second);
            $this->assertTrue(
                $schedule->isActiveAt($this->at($time)),
                sprintf('second %02d of the window must be active', $second),
            );
        }
    }

    /**
     * Test C1 — the start bound of a same-day window is INCLUSIVE
     * (`>= $startMinutes`, AccessSchedule.php:120). A mutation to strict `>`
     * flips this probe. Uses `:00` seconds deliberately: this test pins the
     * boundary SEMANTICS, not the intdiv token, so it stays green pre-fix.
     */
    public function testExactStartSecondIsAllowed(): void
    {
        $schedule = $this->schedule('10:00:00', '12:00:00');

        $this->assertTrue($schedule->isActiveAt($this->at('10:00:00')));
    }

    /**
     * Test C2 — the end bound of a same-day window is INCLUSIVE
     * (`<= $endMinutes`, AccessSchedule.php:120). A mutation to strict `<`
     * flips this probe. Uses `:00` seconds deliberately: this test pins the
     * boundary SEMANTICS, not the intdiv token, so it stays green pre-fix.
     */
    public function testExactEndSecondIsAllowed(): void
    {
        $schedule = $this->schedule('10:00:00', '12:00:00');

        $this->assertTrue($schedule->isActiveAt($this->at('12:00:00')));
    }

    /**
     * Test C3 — one second before the start bound is DENIED (the start
     * comparison is `>=`, so 09:59:59 truncates to minute 599 < 600).
     */
    public function testOneSecondBeforeStartIsDenied(): void
    {
        $schedule = $this->schedule('10:00:00', '12:00:00');

        $this->assertFalse($schedule->isActiveAt($this->at('09:59:59')));
    }

    /**
     * Test C4 — one second after end denied.
     *
     * NOTE on the exact probe: seconds truncate to whole minutes, so the ENTIRE
     * end minute is inclusive — with end "12:00:00", 12:00:01 truncates to the
     * same minute (720) and is still active. The first denied time is therefore
     * the minute AFTER the end minute. To keep this case a literal one-second
     * probe, the end time is "11:59:59": it truncates to minute 719, and
     * 12:00:00 (one second later) truncates to 720 -> denied. Pre-fix, the end
     * value "11:59:59" (seconds=59) also threw TypeError.
     */
    public function testOneSecondAfterEndIsDenied(): void
    {
        $schedule = $this->schedule('10:00:00', '11:59:59');

        $this->assertFalse($schedule->isActiveAt($this->at('12:00:00')));
    }

    /**
     * Test C5 — the midnight boundary through the real row-hydration default
     * path: fromRow() with NO end_time key defaults to '23:59:59'. Both ends of
     * the all-day window must be active, and the default end value must NOT
     * throw (pre-fix, timeToMinutes('23:59:59') raised TypeError).
     */
    public function testMidnightBoundaryViaFromRowDefaultEndTime(): void
    {
        $schedule = AccessSchedule::fromRow([
            'id' => 1,
            'profile_id' => 'a1b2c3d4-0000-4000-8000-000000000001',
            'name' => 'MidnightDefault',
            'start_time' => '00:00:00',
            // deliberately no 'end_time' key: fromRow() defaults it to '23:59:59'
            'days_of_week' => 'mon,tue,wed,thu,fri,sat,sun',
            'is_active' => true,
        ]);

        $this->assertSame('23:59:59', $schedule->endTime);
        $this->assertTrue($schedule->isActiveAt($this->at('00:00:00')));
        $this->assertTrue($schedule->isActiveAt($this->at('23:59:59')));
    }

    /**
     * Test C6 — the exact example from the code comment: "00:10:30" has a
     * seconds component (30) that is not a multiple of 60. Pre-fix this threw
     * TypeError; post-fix the second is truncated to whole minutes and the time
     * is inside the window.
     */
    public function testNonMultipleOfSixtySecondsAreHandled(): void
    {
        $schedule = $this->schedule('00:10:00', '00:11:00');

        $this->assertTrue($schedule->isActiveAt($this->at('00:10:30')));
    }

    /**
     * Test C7 — the overnight branch (src/Access/AccessSchedule.php:124) is
     * INCLUSIVE at both bounds: `>= $startMinutes` and `<= $endMinutes`. The
     * exact-bound probes (22:00:00 -> 1320 = startMinutes, 06:00:00 -> 360 =
     * endMinutes) pin those comparisons; a mutation to strict `<`/`>` flips them.
     */
    public function testOvernightScheduleWindowIsInclusiveAtBothBounds(): void
    {
        $schedule = $this->schedule('22:00:00', '06:00:00');

        $this->assertTrue($schedule->isActiveAt($this->at('22:00:00'))); // exact start bound — inclusive
        $this->assertTrue($schedule->isActiveAt($this->at('06:00:00'))); // exact end bound — inclusive
        $this->assertTrue($schedule->isActiveAt($this->at('23:00:00')));
        $this->assertTrue($schedule->isActiveAt($this->at('05:59:59')));
        $this->assertFalse($schedule->isActiveAt($this->at('12:00:00')));
    }

    /**
     * Test C8 — an inactive schedule never allows access: isActiveAt() exits at
     * the `isActive` gate (AccessSchedule.php:103-105) before timeToMinutes()
     * is reached, so this test pins the gate, not the intdiv token, and stays
     * green pre-fix.
     */
    public function testInactiveScheduleNeverAllowsAccess(): void
    {
        $schedule = $this->schedule('00:00:00', '23:59:59', false);

        $this->assertFalse($schedule->isActiveAt($this->at('12:00:00')));
        $this->assertFalse($schedule->isActiveAt($this->at('23:59:59')));
    }

    /**
     * S-auth-015 — the day-gate DIRECTION, on both arms.
     *
     * The pre-existing {@see self::schedule()} helper seeded all 7 days, so
     * the strict membership test in isActiveAt() was never exercised on a
     * non-match: the entire non-listed-day half of the parental-curfew
     * semantics sat at zero coverage. A schedule that lists today applies;
     * one that does not list today must not — a day miss returns false
     * BEFORE any time window is evaluated.
     */
    public function testDayGateAppliesOnlyOnListedDays(): void
    {
        $thursdayOnly = AccessSchedule::fromRow([
            'id' => 1,
            'profile_id' => 'a1b2c3d4-0000-4000-8000-000000000001',
            'name' => 'ThursdayCurfew',
            'start_time' => '00:00:00',
            'end_time' => '23:59:59',
            'days_of_week' => 'thu',
            'is_active' => true,
        ]);

        // at() is 2026-08-20, a Thursday: the all-day window applies.
        $this->assertTrue($thursdayOnly->isActiveAt($this->at('12:00:00')));
        // 2026-08-19 is a Wednesday: not listed, so nothing about the
        // window may make the schedule match.
        $this->assertFalse($thursdayOnly->isActiveAt(new DateTimeImmutable('2026-08-19 12:00:00')));
    }

    /**
     * S-auth-015 — a stored day token is case- and padding-insensitive:
     * 'Mon' behaves EXACTLY like 'mon'.
     *
     * This is the security half of the finding: the needle was lowercased
     * but the haystack was compared RAW and strict, so a legacy row holding
     * 'Mon' (which the service write path used to store verbatim) never
     * matched. A never-matching curfew is not a strict rejection — it is a
     * silently DISARMED curfew. Both construction seams are pinned: the
     * fromRow() haystack (legacy rows) and the direct constructor.
     */
    public function testStoredMixedCaseDayBehavesIdenticallyToStoredLowercase(): void
    {
        $monday = new DateTimeImmutable('2026-08-17 12:00:00');
        $wednesday = new DateTimeImmutable('2026-08-19 12:00:00');

        foreach (['mon', 'Mon', 'MON', ' Mon '] as $stored) {
            $schedule = AccessSchedule::fromRow([
                'id' => 1,
                'profile_id' => 'a1b2c3d4-0000-4000-8000-000000000001',
                'name' => 'MondayCurfew',
                'start_time' => '09:00:00',
                'end_time' => '17:00:00',
                'days_of_week' => $stored,
                'is_active' => true,
            ]);

            $this->assertTrue(
                $schedule->isActiveAt($monday),
                "stored '{$stored}' must block Monday noon exactly like 'mon'",
            );
            $this->assertFalse(
                $schedule->isActiveAt($wednesday),
                "stored '{$stored}' must not apply on a non-listed day",
            );
        }

        $direct = new AccessSchedule(
            id: 1,
            profileId: 'a1b2c3d4-0000-4000-8000-000000000001',
            name: 'MondayCurfew',
            startTime: '09:00:00',
            endTime: '17:00:00',
            daysOfWeek: ['Mon'],
            isActive: true,
        );
        $this->assertTrue($direct->isActiveAt($monday), 'the gate folds the haystack for every construction seam');
    }

    /**
     * S-auth-015 — the finding as the shipped call graph sees it: a curfew
     * stored with TODAY's weekday capitalized must still DENY access.
     *
     * Pre-fix the strict raw-haystack match missed this row every time and
     * isAccessAllowed() returned true — fail OPEN, on the one feature whose
     * whole purpose is closing access. The row uses date('D') (a 'Thu'-style
     * token) so the pin holds on whatever day the suite runs.
     */
    public function testServiceDeniesAccessForAMixedCaseCurfewOnToday(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([[
            'id' => 1,
            'profile_id' => 'a1b2c3d4-0000-4000-8000-000000000001',
            'name' => 'CapitalizedCurfew',
            'start_time' => '00:00:00',
            'end_time' => '23:59:59',
            'days_of_week' => ucfirst(strtolower(date('D'))),
            'is_active' => 1,
        ]]);

        $service = new AccessScheduleService($db);

        $this->assertInstanceOf(AccessSchedule::class, $service->getActiveScheduleForProfile('profile-id'));
        $this->assertFalse($service->isAccessAllowed('profile-id'));
    }

    /**
     * S-auth-015 — the mirror arm: normalization is case-INSENSITIVE
     * matching, not a match-everything hammer. A capitalized weekday other
     * than today must still leave access allowed.
     */
    public function testServiceAllowsAccessForAMixedCaseCurfewOnADayOtherThanToday(): void
    {
        $today = strtolower(date('D'));
        // Deterministic weekday that can never equal today's abbreviation.
        $other = $today === 'mon' ? 'tue' : 'mon';

        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([[
            'id' => 1,
            'profile_id' => 'a1b2c3d4-0000-4000-8000-000000000001',
            'name' => 'WrongDayCurfew',
            'start_time' => '00:00:00',
            'end_time' => '23:59:59',
            'days_of_week' => ucfirst($other),
            'is_active' => 1,
        ]]);

        $service = new AccessScheduleService($db);

        $this->assertNull($service->getActiveScheduleForProfile('profile-id'));
        $this->assertTrue($service->isAccessAllowed('profile-id'));
    }

    /**
     * S-auth-015 — the write boundary now stores canonical lowercase:
     * createSchedule() used to implode the caller's array verbatim, so a
     * direct (non-controller) caller wrote 'Mon' straight into the column
     * and armed the fail-open above.
     */
    public function testCreateScheduleStoresDaysNormalized(): void
    {
        /** @var list<array{sql: string, params: array<int|string, mixed>}> $writes */
        $writes = [];
        $db = $this->recordingConnection($writes);

        $service = new AccessScheduleService($db);
        $id = $service->createSchedule(
            'a1b2c3d4-0000-4000-8000-000000000001',
            'Bedtime',
            '20:00:00',
            '22:00:00',
            ['Mon', ' TUE ', 'wed'],
        );

        $this->assertSame(7, $id);
        $this->assertCount(1, $writes);
        $this->assertStringContainsString('INSERT INTO access_schedules', $writes[0]['sql']);
        $this->assertSame(
            ['a1b2c3d4-0000-4000-8000-000000000001', 'Bedtime', '20:00:00', '22:00:00', 'mon,tue,wed', true],
            $writes[0]['params'],
        );
    }

    /**
     * S-auth-015 — same law on the update path, for BOTH input shapes the
     * branch accepts: the array form and the raw CSV string form.
     */
    public function testUpdateScheduleStoresDaysNormalizedForBothInputShapes(): void
    {
        /** @var list<array{sql: string, params: array<int|string, mixed>}> $writes */
        $writes = [];
        $db = $this->recordingConnection($writes);

        $service = new AccessScheduleService($db);

        $this->assertTrue($service->updateSchedule(5, ['days_of_week' => ['Fri', ' SAT']]));
        $this->assertTrue($service->updateSchedule(6, ['days_of_week' => 'Sun,mon']));

        $this->assertCount(2, $writes);
        $this->assertStringContainsString('UPDATE access_schedules', $writes[0]['sql']);
        $this->assertSame(['fri,sat', 5], $writes[0]['params']);
        $this->assertSame(['sun,mon', 6], $writes[1]['params']);
    }

    /**
     * A mock connection that records every access_schedules write and
     * answers with a fixed row count / insert id.
     *
     * @param list<array{sql: string, params: array<int|string, mixed>}> $writes
     */
    private function recordingConnection(array &$writes): Connection
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (mixed $sql = '', mixed $params = null) use (&$writes): mixed {
                if (is_string($sql) && is_array($params) && str_contains($sql, 'access_schedules')) {
                    /** @var array<int|string, mixed> $params */
                    $writes[] = ['sql' => $sql, 'params' => $params];
                }

                return 7;
            },
        );
        $db->method('lastInsertId')->willReturn('7');

        return $db;
    }

    /**
     * E-09 cohort-3 byte-identity oracle (SRV-ROWMAP): the Access trio's
     * hand-written fromRow() narrowings are re-expressed VERBATIM here and
     * compared against the live bodies over a fixed type-class corpus. The
     * suite is green against BOTH the legacy narrowings (pre-migration
     * characterization, log ROWMAP-C3-0) and the migrated RowMap-accessor
     * bodies (post-migration regression) — the wire output may not move.
     */
    public function testAccessTrioFromRowRemainsByteIdenticalToLegacyNarrowings(): void
    {
        $scalars = [
            'string' => 'abc',
            'empty-string' => '',
            'space' => ' ',
            'int-5' => 5,
            'int-0' => 0,
            'float-7.9' => 7.9,
            'bool-true' => true,
            'bool-false' => false,
            'array' => ['x'],
            'numeric-string' => '12',
            'numeric-string-0' => '0',
            'hex-string' => '0x1A',
            'exp-string' => '1e3',
            'uuid' => '2f1e0c3c-0000-4000-8000-000000000001',
        ];

        $rows = ['missing-all' => []];
        $columns = ['id', 'profile_id', 'name', 'start_time', 'end_time', 'is_active', 'days_of_week'];
        foreach ($columns as $col) {
            $rows['null:' . $col] = [$col => null];
            foreach ($scalars as $label => $value) {
                $rows[$col . ':' . $label] = [$col => $value];
            }
        }
        $rows['days-csv-3'] = ['days_of_week' => 'mon,tue,wed'];
        $rows['days-comma-only'] = ['days_of_week' => ','];
        $rows['days-trailing-comma'] = ['days_of_week' => 'mon,'];
        foreach ($rows as $label => $row) {
            $this->assertSame(
                self::legacyScheduleArray($row),
                AccessSchedule::fromRow($row)->toArray(),
                'schedule row [' . $label . ']'
            );
        }

        $tagRows = ['missing-all' => [], 'tag-type-null' => ['tag_type' => null]];
        foreach (['id', 'profile_id', 'tag', 'tag_type'] as $col) {
            $tagRows['null:' . $col] = [$col => null];
            foreach ($scalars as $label => $value) {
                $tagRows[$col . ':' . $label] = [$col => $value];
            }
        }
        $tagRows['blocked'] = ['tag_type' => 'blocked'];
        $tagRows['allowed'] = ['tag_type' => 'allowed'];
        foreach ($tagRows as $label => $row) {
            $this->assertSame(
                self::legacyTagArray($row),
                ProfileTag::fromRow($row)->toArray(),
                'tag row [' . $label . ']'
            );
        }

        $limitRows = ['missing-all' => [], 'bandwidth-null' => ['max_total_bandwidth_kbps' => null]];
        foreach (['profile_id', 'max_concurrent_streams', 'max_total_bandwidth_kbps'] as $col) {
            $limitRows['null:' . $col] = [$col => null];
            foreach ($scalars as $label => $value) {
                $limitRows[$col . ':' . $label] = [$col => $value];
            }
        }
        foreach ($limitRows as $label => $row) {
            $this->assertSame(
                self::legacyStreamLimitArray($row),
                ProfileStreamLimit::fromRow($row)->toArray(),
                'limit row [' . $label . ']'
            );
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function legacyScheduleArray(array $row): array
    {
        $id = isset($row['id']) && is_numeric($row['id']) ? (int) $row['id'] : 0;
        $profileId = isset($row['profile_id']) && is_string($row['profile_id']) ? $row['profile_id'] : '';
        $name = isset($row['name']) && is_string($row['name']) ? $row['name'] : '';
        $startTime = isset($row['start_time']) && is_string($row['start_time']) ? $row['start_time'] : '00:00:00';
        $endTime = isset($row['end_time']) && is_string($row['end_time']) ? $row['end_time'] : '23:59:59';
        $isActive = isset($row['is_active']) ? (bool) $row['is_active'] : true;
        $daysOfWeekStr = isset($row['days_of_week']) && is_string($row['days_of_week']) ? $row['days_of_week'] : '';
        $daysOfWeek = $daysOfWeekStr !== '' ? explode(',', $daysOfWeekStr) : [];

        return (new AccessSchedule(
            id: $id,
            profileId: $profileId,
            name: $name,
            startTime: $startTime,
            endTime: $endTime,
            daysOfWeek: $daysOfWeek,
            isActive: $isActive,
        ))->toArray();
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function legacyTagArray(array $row): array
    {
        $id = isset($row['id']) && is_numeric($row['id']) ? (int) $row['id'] : 0;
        $profileId = isset($row['profile_id']) && is_string($row['profile_id']) ? $row['profile_id'] : '';
        $tag = isset($row['tag']) && is_string($row['tag']) ? $row['tag'] : '';
        $tagType = isset($row['tag_type']) && is_string($row['tag_type']) ? $row['tag_type'] : ProfileTag::TYPE_BLOCKED;

        return (new ProfileTag(id: $id, profileId: $profileId, tag: $tag, tagType: $tagType))->toArray();
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function legacyStreamLimitArray(array $row): array
    {
        $profileId = isset($row['profile_id']) && is_string($row['profile_id']) ? $row['profile_id'] : '';
        $maxConcurrentStreams = isset($row['max_concurrent_streams']) && is_numeric($row['max_concurrent_streams'])
            ? (int) $row['max_concurrent_streams']
            : 1;
        $maxTotalBandwidthKbps = null;
        if (isset($row['max_total_bandwidth_kbps']) && is_numeric($row['max_total_bandwidth_kbps'])) {
            $maxTotalBandwidthKbps = (int) $row['max_total_bandwidth_kbps'];
        }

        return (new ProfileStreamLimit(
            profileId: $profileId,
            maxConcurrentStreams: $maxConcurrentStreams,
            maxTotalBandwidthKbps: $maxTotalBandwidthKbps,
        ))->toArray();
    }
}
