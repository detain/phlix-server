<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\LiveTv;

use PHPUnit\Framework\TestCase;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\LiveTv\Recorder;
use Phlix\LiveTv\TimeShift\DbTimeShiftSessionStore;
use Workerman\MySQL\Connection;

/**
 * phlix-server-stream-044 (S-stream-041) — the DVR storage guard must size a
 * recording across the FULL post-roll window, and every padding default in
 * Recorder must read one shared class constant.
 *
 * Two laws are pinned here:
 *
 *  1. WINDOW: startRecording()'s hasStorageSpace() check covers
 *     [start - pre_padding, end + post_padding]. The pre-fix window ended at
 *     `end + pre_padding`, so a recording whose bytes only overflowed the
 *     budget during its post-roll slipped past the guard and overran the cap.
 *     - testStartRecordingRefusesWhenPostRollOverrunsBudget is the refusal
 *       pin (red against the unfixed window);
 *     - testStartRecordingAllowsWhenPostRollFitsInsideBudget is the
 *       over-refusal control.
 *
 *  2. SSOT: pre/post padding defaults (schedule persist, start-side
 *     fallbacks, stop-side endRecording fallback, the getRecordingsDueToStop()
 *     SQL COALESCE, and mapRecording hydration) all read
 *     Recorder::DEFAULT_PADDING_SECONDS — the guard and the stop-side agree by
 *     construction instead of by two hardcoded 60s agreeing by accident.
 *     - the DEFAULT_* behaviour pins (tests 3-8) redden when one side's
 *       default drifts away from the constant's value;
 *     - testPaddingDefaultsReadTheConstantNotTheirOwnLiterals greps the
 *       source for the retired per-site literals, so a drift back to a
 *       hardcoded default is caught even when it is behaviourally invisible.
 */
final class RecorderPostRollStorageGuardTest extends TestCase
{
    /** ~2 MB/min as bytes/second — mirrors Recorder::estimateRecordingSize(). */
    private const BYTES_PER_SECOND = 2 * 1024 * 1024 / 60;

    private const START = 1_700_000_000;

    /** @var list<string> Temp dirs created during a test, cleaned up in tearDown(). */
    private array $tempDirs = [];

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            if (is_dir($dir)) {
                @rmdir($dir);
            }
        }
        $this->tempDirs = [];
        parent::tearDown();
    }

    private function makeRecorder(
        Connection $db,
        string $storagePath,
        int $maxStorageBytes = 0,
        ?StructuredLogger $logger = null
    ): Recorder {
        return new Recorder(
            $db,
            new DbTimeShiftSessionStore($db),
            $storagePath,
            $maxStorageBytes,
            $logger ?? $this->createMock(StructuredLogger::class)
        );
    }

    /** Create a real temp directory so disk_free_space() returns a real value. */
    private function realTempDir(): string
    {
        $dir = sys_get_temp_dir() . '/phlix-dvr-postroll-' . uniqid('', true);
        mkdir($dir, 0755, true);
        $this->tempDirs[] = $dir;
        return $dir;
    }

    /**
     * The exact expression Recorder::estimateRecordingSize() computes — kept
     * identical (same float intermediate, same truncation) so budget fixtures
     * straddle the guard boundary deterministically.
     */
    private function est(int $durationSeconds): int
    {
        return (int) ($durationSeconds * self::BYTES_PER_SECOND);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function scheduledRow(array $overrides = []): array
    {
        return array_merge([
            'recording_id'         => 'rec-1',
            'channel_id'           => 'ch-1',
            'program_id'           => null,
            'user_id'              => null,
            'title'                => 'Test Show',
            'description'          => null,
            'start_time'           => self::START,
            'end_time'             => self::START + 3600,
            'priority'             => Recorder::PRIORITY_NORMAL,
            'quality'              => 'default',
            'storage_path'         => null,
            'storage_size'         => 0,
            'status'               => Recorder::STATUS_SCHEDULED,
            'pid'                  => null,
            'error_message'        => null,
            'series_rule_id'       => null,
            'duplicate_group'      => null,
            'pre_padding_seconds'  => 60,
            'post_padding_seconds' => 60,
            'created_at'           => '2024-01-01 00:00:00',
            'updated_at'           => '2024-01-01 00:00:00',
        ], $overrides);
    }

    /**
     * Mocked Connection for the startRecording() storage-gate path:
     * SELECT (getRecording) -> the row, SUM -> $used, UPDATE -> 1 affected.
     *
     * @param array<string, mixed> $row
     * @param list<array{sql:string,params:array<int,mixed>}> $calls
     * @return Connection&\PHPUnit\Framework\MockObject\MockObject
     */
    private function dbForStartGate(array $row, int $used, array &$calls): Connection
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, array $params = []) use ($row, $used, &$calls) {
                $calls[] = ['sql' => $sql, 'params' => $params];
                if (stripos($sql, 'SUM(storage_size)') !== false) {
                    return [['total' => $used]];
                }
                if (stripos($sql, 'SELECT') === 0) {
                    return [$row];
                }
                return 1;
            }
        );
        return $db;
    }

    /**
     * hasRealDiskSpace() runs against the real volume — the refusal tests
     * need the DB quota to be the limiter, so require enough free space that
     * the 5% margin can never be what blocks (same convention as the
     * margin-mutation guard in RecorderStorageAccountingTest).
     */
    private function requireVolumeHeadroom(string $dir, int $bytes): void
    {
        $free = @disk_free_space($dir);
        if ($free === false || $free < $bytes * 4) {
            $this->markTestSkipped('temp volume lacks headroom to isolate the DB quota leg');
        }
    }

    /**
     * @param list<array{sql:string,params:array<int,mixed>}> $calls
     * @return list<array{sql:string,params:array<int,mixed>}>
     */
    private function updatesOf(array $calls): array
    {
        return array_values(array_filter(
            $calls,
            static fn (array $c): bool => stripos($c['sql'], 'UPDATE') === 0
        ));
    }

    // ------------------------------------------------------------------
    // LAW 1 — the guard sizes over [effectiveStart, end + post_padding]
    // ------------------------------------------------------------------

    /**
     * REFUSAL PIN (finding phlix-server-stream-044). A 60-min programme with
     * pre=0 / post=600: its bytes fit the 130 MB budget up to endTime
     * (est(3600) = 125,829,120) but overrun it once the 10-minute post-roll
     * the stop side will actually capture is included (est(4200) =
     * 146,800,640). startRecording() must refuse it with the storage reason.
     *
     * Red against the unfixed window (`endTime + $prePadding` = endTime): the
     * guard sizes only the nominal programme, passes, and the row dies at the
     * tuner leg with 'No tuner available' instead — flipping the message
     * assertion below.
     */
    public function testStartRecordingRefusesWhenPostRollOverrunsBudget(): void
    {
        $max = 130_000_000;
        $row = $this->scheduledRow([
            'pre_padding_seconds'  => 0,
            'post_padding_seconds' => 600,
        ]);

        /** @var list<array{sql:string,params:array<int,mixed>}> $calls */
        $calls = [];
        $dir = $this->realTempDir();
        $this->requireVolumeHeadroom($dir, $this->est(4200));
        $recorder = $this->makeRecorder($this->dbForStartGate($row, 0, $calls), $dir, $max);

        // Fixture self-check: the refusal can only come from the post-roll leg.
        $this->assertLessThanOrEqual($max, $this->est(3600), 'nominal programme must fit the budget');
        $this->assertGreaterThan($max, $this->est(4200), 'post-roll span must overrun the budget');

        $this->assertFalse($recorder->startRecording('rec-1'));

        $updates = $this->updatesOf($calls);
        $this->assertCount(1, $updates, 'exactly one status UPDATE (the FAILED write)');
        $this->assertContains(Recorder::STATUS_FAILED, $updates[0]['params']);
        $this->assertContains(
            'Insufficient storage space',
            $updates[0]['params'],
            'the refusal must carry the storage reason — a post-roll overrun is exactly what the guard exists for'
        );
        foreach ($calls as $c) {
            $this->assertNotContains(
                Recorder::STATUS_RECORDING,
                $c['params'],
                'no capture may transition to recording past the guard'
            );
        }
    }

    /**
     * OVER-REFUSAL CONTROL: the same programme with a budget that covers the
     * full post-roll span must sail through the storage gate (it then fails
     * downstream at tuner resolution, which is the proof the guard passed).
     */
    public function testStartRecordingAllowsWhenPostRollFitsInsideBudget(): void
    {
        $max = 150_000_000;
        $row = $this->scheduledRow([
            'pre_padding_seconds'  => 0,
            'post_padding_seconds' => 600,
        ]);

        /** @var list<array{sql:string,params:array<int,mixed>}> $calls */
        $calls = [];
        $dir = $this->realTempDir();
        $this->requireVolumeHeadroom($dir, $this->est(4200));
        $recorder = $this->makeRecorder($this->dbForStartGate($row, 0, $calls), $dir, $max);

        $this->assertLessThanOrEqual($max, $this->est(4200), 'fixture: full span fits');

        $this->assertFalse($recorder->startRecording('rec-1'));

        $updates = $this->updatesOf($calls);
        $this->assertCount(1, $updates);
        $this->assertContains(
            'No tuner available',
            $updates[0]['params'],
            'blocked at the tuner leg, not the storage gate'
        );
        $this->assertNotContains('Insufficient storage space', $updates[0]['params']);
    }

    /**
     * The guard's window must include the PRE-roll too: same overrun, but
     * reached via effectiveStart = start - pre with a non-zero pre-padding
     * (window [start-300, end+0] = 3900 s > budget > 3600 s nominal).
     */
    public function testStartRecordingRefusesWhenPreRollOverrunsBudget(): void
    {
        $max = 130_000_000;
        $row = $this->scheduledRow([
            'pre_padding_seconds'  => 300,
            'post_padding_seconds' => 0,
        ]);

        /** @var list<array{sql:string,params:array<int,mixed>}> $calls */
        $calls = [];
        $dir = $this->realTempDir();
        $this->requireVolumeHeadroom($dir, $this->est(3900));
        $recorder = $this->makeRecorder($this->dbForStartGate($row, 0, $calls), $dir, $max);

        $this->assertLessThanOrEqual($max, $this->est(3600));
        $this->assertGreaterThan($max, $this->est(3900));

        $this->assertFalse($recorder->startRecording('rec-1'));

        $updates = $this->updatesOf($calls);
        $this->assertCount(1, $updates);
        $this->assertContains('Insufficient storage space', $updates[0]['params']);
    }

    // ------------------------------------------------------------------
    // LAW 2 — one padding constant, read by guard AND stop side
    // ------------------------------------------------------------------

    /**
     * The consolidation itself: the shipped default stays 60 seconds — the
     * unification must not change behaviour, only its provenance.
     */
    public function testPaddingDefaultConstantCarriesTheShippedSixtySeconds(): void
    {
        $this->assertSame(60, Recorder::DEFAULT_PADDING_SECONDS);
    }

    /**
     * START-SIDE default pin, refuse leg: a row with post_padding_seconds
     * NULL is sized by the guard to exactly end + DEFAULT_PADDING_SECONDS —
     * the budget est(nominal + DEFAULT) - 1 must already be overrun.
     *
     * If the start-side default drifts BELOW the constant (say 45), the
     * smaller window fits this budget and the refusal goes missing -> RED.
     */
    public function testStartGuardSizesDefaultPostRollExactly(): void
    {
        $row = $this->scheduledRow([
            'pre_padding_seconds'  => 0,
            'post_padding_seconds' => null,
        ]);
        $max = $this->est(3600 + Recorder::DEFAULT_PADDING_SECONDS) - 1;

        /** @var list<array{sql:string,params:array<int,mixed>}> $calls */
        $calls = [];
        $dir = $this->realTempDir();
        $this->requireVolumeHeadroom($dir, $max);
        $recorder = $this->makeRecorder($this->dbForStartGate($row, 0, $calls), $dir, $max);

        $this->assertFalse($recorder->startRecording('rec-1'));

        $updates = $this->updatesOf($calls);
        $this->assertCount(1, $updates);
        $this->assertContains(
            'Insufficient storage space',
            $updates[0]['params'],
            'the guard must size the default post-roll exactly at DEFAULT_PADDING_SECONDS'
        );
    }

    /**
     * START-SIDE default pin, allow leg: the budget that is exactly
     * est(nominal + DEFAULT) must FIT.
     *
     * If the start-side default drifts ABOVE the constant (say 75), the
     * larger window overruns this budget and the recording is wrongly refused
     * -> RED. Together with the refuse leg this brackets the default to the
     * constant's value at one-second (about 35 kB) resolution.
     */
    public function testStartGuardAllowsExactDefaultPostRollFit(): void
    {
        $row = $this->scheduledRow([
            'pre_padding_seconds'  => 0,
            'post_padding_seconds' => null,
        ]);
        $max = $this->est(3600 + Recorder::DEFAULT_PADDING_SECONDS);

        /** @var list<array{sql:string,params:array<int,mixed>}> $calls */
        $calls = [];
        $dir = $this->realTempDir();
        $this->requireVolumeHeadroom($dir, $max);
        $recorder = $this->makeRecorder($this->dbForStartGate($row, 0, $calls), $dir, $max);

        $this->assertFalse($recorder->startRecording('rec-1'));

        $updates = $this->updatesOf($calls);
        $this->assertCount(1, $updates);
        $this->assertContains(
            'No tuner available',
            $updates[0]['params'],
            'exact fit at the constant-derived default must pass the guard'
        );
        $this->assertNotContains('Insufficient storage space', $updates[0]['params']);
    }

    /**
     * STOP-SIDE default pin: the safety-net scan's SQL COALESCE default is
     * the shared constant, so the moment the guard budgeted bytes for is the
     * moment the capture is stopped — never two independently edited 60s.
     */
    public function testDueToStopScanDefaultsPostPaddingFromTheConstant(): void
    {
        $db = $this->createMock(Connection::class);
        $captured = ['sql' => '', 'params' => []];
        $db->method('query')->willReturnCallback(
            function (string $sql, array $params = []) use (&$captured) {
                $captured = ['sql' => $sql, 'params' => $params];
                return [['recording_id' => 'rec-1']];
            }
        );
        $recorder = $this->makeRecorder($db, '/tmp/recordings');

        $ids = $recorder->getRecordingsDueToStop(1_700_000_000);
        $this->assertSame(['rec-1'], $ids);

        $this->assertStringContainsString(
            'COALESCE(post_padding_seconds, ' . Recorder::DEFAULT_PADDING_SECONDS . ')',
            $captured['sql'],
            'the stop-side scan must default post-padding to the shared constant'
        );
    }

    /**
     * STOP-SIDE default pin (authoritative timed-stop path): for a row whose
     * post_padding_seconds is NULL, endRecording() computes the effective end
     * from the shared constant (observable in its stop-moment log).
     */
    public function testEndRecordingDefaultsEffectiveEndFromTheConstant(): void
    {
        $row = $this->scheduledRow([
            'status'               => Recorder::STATUS_SCHEDULED,
            'post_padding_seconds' => null,
        ]);

        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            fn (string $sql, array $params = []): array => [$row]
        );

        /** @var list<array{message:string,context:array<string,mixed>}> $logs */
        $logs = [];
        $logger = $this->createMock(StructuredLogger::class);
        $logger->method('info')->willReturnCallback(
            function (string $message, array $context = []) use (&$logs): void {
                $logs[] = ['message' => $message, 'context' => $context];
            }
        );

        $recorder = $this->makeRecorder($db, '/tmp/recordings', 0, $logger);
        $recorder->endRecording('rec-1');

        $ending = null;
        foreach ($logs as $log) {
            if (str_contains($log['message'], 'Ending recording at effective end')) {
                $ending = $log['context'];
            }
        }
        $this->assertNotNull($ending, 'endRecording logs its effective end');
        $this->assertSame(
            Recorder::DEFAULT_PADDING_SECONDS,
            $ending['post_padding'],
            'the stop-side padding default must come from the shared constant'
        );
        $this->assertSame(
            self::START + 3600 + Recorder::DEFAULT_PADDING_SECONDS,
            $ending['effective_end'],
            'effective_end = end_time + DEFAULT_PADDING_SECONDS'
        );
    }

    /**
     * SCHEDULE-SIDE default pin: scheduleRecording() persists the shared
     * constant for both padding legs when the caller omits them.
     */
    public function testScheduleRecordingPersistsTheSharedPaddingDefaults(): void
    {
        /** @var list<array{sql:string,params:array<int,mixed>}> $calls */
        $calls = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, array $params = []) use (&$calls) {
                $calls[] = ['sql' => $sql, 'params' => $params];
                if (stripos($sql, 'INSERT') !== false) {
                    return '1';
                }
                return [$this->scheduledRow()];
            }
        );
        $recorder = $this->makeRecorder($db, '/tmp/recordings');

        $recorder->scheduleRecording([
            'channel_id' => 'ch-1',
            'title'      => 'Padded',
            'start_time' => self::START,
            'end_time'   => self::START + 3600,
        ]);

        $inserts = array_values(array_filter(
            $calls,
            static fn (array $c): bool => stripos($c['sql'], 'INSERT') !== false
        ));
        $this->assertCount(1, $inserts);
        // Bind order: ..., pre_padding_seconds (12), post_padding_seconds (13), ...
        $this->assertSame(
            Recorder::DEFAULT_PADDING_SECONDS,
            $inserts[0]['params'][12],
            'pre-roll default must come from the shared constant'
        );
        $this->assertSame(
            Recorder::DEFAULT_PADDING_SECONDS,
            $inserts[0]['params'][13],
            'post-roll default must come from the shared constant'
        );
    }

    /**
     * HYDRATION default pin: a NULL padding column reads back as the shared
     * constant — the shape both the guard and the stop side consume.
     */
    public function testGetRecordingHydratesNullPaddingWithTheSharedDefault(): void
    {
        $row = $this->scheduledRow([
            'pre_padding_seconds'  => null,
            'post_padding_seconds' => null,
        ]);

        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            fn (string $sql, array $params = []): array => [$row]
        );
        $recorder = $this->makeRecorder($db, '/tmp/recordings');

        $recording = $recorder->getRecording('rec-1');
        $this->assertIsArray($recording);
        $this->assertSame(Recorder::DEFAULT_PADDING_SECONDS, $recording['pre_padding_seconds']);
        $this->assertSame(Recorder::DEFAULT_PADDING_SECONDS, $recording['post_padding_seconds']);
    }

    /**
     * SOURCE-LEVEL consolidation pin: every padding default in Recorder.php
     * reads the constant — the retired per-site literals must not come back.
     * A behavioural test cannot see a drift that replaces a constant read
     * with its own current value; this can.
     */
    public function testPaddingDefaultsReadTheConstantNotTheirOwnLiterals(): void
    {
        $src = (string) file_get_contents((string) (new \ReflectionClass(Recorder::class))->getFileName());

        // The constant declaration itself is the only place the default value
        // is spelled out at a padding site.
        $this->assertMatchesRegularExpression(
            '/const DEFAULT_PADDING_SECONDS\s*=\s*60\s*;/',
            $src,
            'Recorder must declare the shared padding default'
        );

        $retired = [
            'schedule-side ?? 60'       => '/padding_seconds[^\n]*\?\?\s*60\b/',
            'start-side fallback : 60'  => '/padding[^\n]*:\s*60\s*;/',
            'hydration default literal' => "/_padding_seconds',\s*60\)/",
            'stop-side scan literal'    => '/COALESCE\((?:r\.)?post_padding_seconds,\s*60\)/',
        ];
        foreach ($retired as $label => $pattern) {
            $this->assertDoesNotMatchRegularExpression(
                $pattern,
                $src,
                "padding default drifted back to a hardcoded literal ($label)"
            );
        }

        // Both sides actually read it: declaration + schedule (4) + start (2)
        // + endRecording (1) + scan SQL (1) + hydration (2) = 11 sites; a
        // floor keeps the pin honest if one call site reverts to a literal
        // that the patterns above happen to miss.
        $this->assertGreaterThanOrEqual(
            10,
            substr_count($src, 'self::DEFAULT_PADDING_SECONDS'),
            'guard and stop side must share the constant at every default site'
        );
    }
}
