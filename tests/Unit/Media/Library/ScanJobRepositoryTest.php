<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Library;

use InvalidArgumentException;
use Phlix\Media\Library\ScanJobRepository;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Unit tests for the library scan-job store (Step 1.1a).
 *
 * Drives a mocked {@see Connection} per the repo convention
 * (`$this->createMock(Connection::class)`, stub `->query(...)`), covering
 * every public method, both branches of {@see ScanJobRepository::claimNext()},
 * the {@see ScanJobRepository::enqueue()} invalid-type reject, and the
 * {@see ScanJobRepository::getHistoryForLibrary()} `$limit` clamp.
 */
final class ScanJobRepositoryTest extends TestCase
{
    public function testEnqueueInsertsQueuedRowAndReturnsGeneratedId(): void
    {
        $captured = ['sql' => '', 'params' => []];
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->willReturnCallback(
                static function (string $sql, ?array $params = null, $fetchmode = \PDO::FETCH_ASSOC) use (&$captured) {
                    $captured = ['sql' => $sql, 'params' => $params ?? []];
                    return 'job-id';
                },
            );

        $repo = new ScanJobRepository($db);
        $id = $repo->enqueue('lib-1', 'scan');

        $this->assertStringContainsString('INSERT INTO library_scan_jobs', $captured['sql']);
        // [id, library_id, type, status]
        $this->assertSame($id, $captured['params'][0]);
        $this->assertSame('lib-1', $captured['params'][1]);
        $this->assertSame('scan', $captured['params'][2]);
        $this->assertSame('queued', $captured['params'][3]);
        // The returned id must be the freshly generated UUID, not the DB return.
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $id,
        );
    }

    public function testEnqueueAcceptsRescanType(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->stringContains('INSERT INTO library_scan_jobs'),
                $this->callback(static fn (array $p): bool => $p[2] === 'rescan'),
            )
            ->willReturn('x');

        $repo = new ScanJobRepository($db);
        $this->assertNotSame('', $repo->enqueue('lib-1', 'rescan'));
    }

    public function testEnqueueAcceptsMetadataRefreshType(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->stringContains('INSERT INTO library_scan_jobs'),
                $this->callback(static fn (array $p): bool => $p[2] === 'metadata_refresh'),
            )
            ->willReturn('x');

        $repo = new ScanJobRepository($db);
        $this->assertNotSame('', $repo->enqueue('lib-1', 'metadata_refresh'));
    }

    /**
     * The four fine-grained maintenance job types (migration 084) are accepted
     * by enqueue() and forwarded as the third INSERT parameter.
     */
    #[DataProvider('maintenanceTypeProvider')]
    public function testEnqueueAcceptsMaintenanceTypes(string $type): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->stringContains('INSERT INTO library_scan_jobs'),
                $this->callback(static fn (array $p): bool => $p[2] === $type),
            )
            ->willReturn('x');

        $repo = new ScanJobRepository($db);
        $this->assertNotSame('', $repo->enqueue('lib-1', $type));
    }

    /**
     * @return list<array{0:string}>
     */
    public static function maintenanceTypeProvider(): array
    {
        return [
            ['prune'],
            ['clear_metadata'],
            ['clear_artwork'],
            ['delete_all'],
        ];
    }

    public function testEnqueueRejectsInvalidType(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->never())->method('query');

        $repo = new ScanJobRepository($db);

        $this->expectException(InvalidArgumentException::class);
        $repo->enqueue('lib-1', 'bogus');
    }

    public function testClaimNextReturnsNullWhenNothingQueued(): void
    {
        $db = $this->createMock(Connection::class);
        // The initial SELECT for the oldest queued id returns no rows.
        $db->expects($this->once())
            ->method('query')
            ->with($this->stringContains("status = 'queued'"))
            ->willReturn([]);

        $repo = new ScanJobRepository($db);
        $this->assertNull($repo->claimNext());
    }

    public function testClaimNextClaimsOldestQueuedJob(): void
    {
        $calls = 0;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, ?array $params = null, $fetchmode = \PDO::FETCH_ASSOC) use (&$calls) {
                $calls++;
                if ($calls === 1) {
                    // SELECT oldest queued id.
                    $this->assertStringContainsString("status = 'queued'", $sql);
                    $this->assertStringContainsString('ORDER BY queued_at ASC', $sql);
                    return [['id' => 'job-7']];
                }
                if ($calls === 2) {
                    // Conditional UPDATE -> claim. Affected-row count = 1.
                    // S-19: the claim also stamps the worker's owner token.
                    $this->assertStringContainsString('UPDATE library_scan_jobs', $sql);
                    $this->assertStringContainsString("status = 'running'", $sql);
                    $this->assertStringContainsString('owner_token = ?', $sql);
                    $this->assertIsArray($params);
                    $this->assertCount(2, $params);
                    $this->assertStringStartsWith('v1:worker:', $params[0]);
                    $segments = explode(':', $params[0]);
                    $this->assertSame((string) getmypid(), $segments[5]);
                    $this->assertSame('job-7', $params[1]);
                    return 1;
                }
                // findById(job-7) reload.
                $this->assertStringContainsString('WHERE id = ?', $sql);
                $this->assertSame(['job-7'], $params);
                return [[
                    'id'         => 'job-7',
                    'library_id' => 'lib-1',
                    'type'       => 'scan',
                    'status'     => 'running',
                ]];
            },
        );

        $repo = new ScanJobRepository($db);
        $job = $repo->claimNext();

        $this->assertIsArray($job);
        $this->assertSame('job-7', $job['id']);
        $this->assertSame('running', $job['status']);
    }

    public function testClaimNextReturnsNullWhenConditionalUpdateLosesRace(): void
    {
        $calls = 0;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static function (string $sql, ?array $params = null, $fetchmode = \PDO::FETCH_ASSOC) use (&$calls) {
                $calls++;
                if ($calls === 1) {
                    return [['id' => 'job-9']];
                }
                // Conditional UPDATE changed nothing (another claimant won).
                return 0;
            },
        );

        $repo = new ScanJobRepository($db);
        // Only the SELECT + UPDATE run; no findById reload happens on a lost race.
        $this->assertNull($repo->claimNext());
        $this->assertSame(2, $calls);
    }

    public function testClaimNextReturnsNullWhenCandidateRowHasNoStringId(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->willReturn([['id' => 123]]);

        $repo = new ScanJobRepository($db);
        $this->assertNull($repo->claimNext());
    }

    public function testUpdateProgressWritesOnlyKnownCountersAndPath(): void
    {
        $captured = ['sql' => '', 'params' => []];
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->willReturnCallback(
                static function (string $sql, ?array $params = null) use (&$captured) {
                    $captured = ['sql' => $sql, 'params' => $params ?? []];
                    return 1;
                },
            );

        $repo = new ScanJobRepository($db);
        $repo->updateProgress('job-1', [
            'items_found'   => '10',   // string -> cast to int
            'items_added'   => 4,
            'bogus_column'  => 99,     // ignored
        ], '/media/movies');

        $this->assertStringContainsString('items_found = ?', $captured['sql']);
        $this->assertStringContainsString('items_added = ?', $captured['sql']);
        $this->assertStringContainsString('current_path = ?', $captured['sql']);
        $this->assertStringNotContainsString('bogus_column', $captured['sql']);
        // [items_found(int), items_added(int), current_path, jobId]
        $this->assertSame([10, 4, '/media/movies', 'job-1'], $captured['params']);
    }

    public function testUpdateProgressIsNoOpWhenNothingToWrite(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->never())->method('query');

        $repo = new ScanJobRepository($db);
        $repo->updateProgress('job-1', ['unknown' => 1], null);
    }

    public function testMarkCompletedSetsStatusAndOptionalFinalCounts(): void
    {
        $captured = ['sql' => '', 'params' => []];
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->willReturnCallback(
                static function (string $sql, ?array $params = null) use (&$captured) {
                    $captured = ['sql' => $sql, 'params' => $params ?? []];
                    return 1;
                },
            );

        $repo = new ScanJobRepository($db);
        $repo->markCompleted('job-1', ['items_found' => 42]);

        $this->assertStringContainsString("status = 'completed'", $captured['sql']);
        $this->assertStringContainsString('completed_at = NOW()', $captured['sql']);
        $this->assertStringContainsString('items_found = ?', $captured['sql']);
        // [items_found(int), jobId]
        $this->assertSame([42, 'job-1'], $captured['params']);
    }

    public function testMarkCompletedWithoutCountsStillStampsStatus(): void
    {
        $captured = ['sql' => '', 'params' => []];
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->willReturnCallback(
                static function (string $sql, ?array $params = null) use (&$captured) {
                    $captured = ['sql' => $sql, 'params' => $params ?? []];
                    return 1;
                },
            );

        $repo = new ScanJobRepository($db);
        $repo->markCompleted('job-1');

        $this->assertStringContainsString("status = 'completed'", $captured['sql']);
        $this->assertSame(['job-1'], $captured['params']);
    }

    /**
     * Review r1 LOW-4 + review r2 F5: the cumulative counters may only be RAISED at
     * completion — and the set is exactly `items_added` + `items_failed`.
     *
     * A `rescan` job row carries the same quantity at two resolutions over its lifetime:
     * the live sink writes a lower bound (`new TRACK rows` for music), `markCompleted()`
     * writes `rescanLibrary()`'s exact all-types row-count delta. Plain
     * `items_added = ?` let a completing job report FEWER items than it had already been
     * observed to add in the one shape where that inequality inverts, which reads as data
     * disappearing at the exact moment the job finishes.
     *
     * The two exclusions are asserted as deliberately as the inclusions:
     * `items_found`/`items_updated` are the progress denominator/numerator and must stay
     * absolute or a corrected total could never come down; `items_removed` was dropped
     * from the clamp in r2 F5 because no code path ever gives it a prior value to clamp
     * against (`prune`/`delete_all` write it via `updateProgress()` and then reach
     * `markCompleted()` with an EMPTY `$finalCounts`; `rescan`'s live sink never writes
     * the key at all), so the clamp implied a protection that could not fire.
     */
    public function testMarkCompletedRaisesCumulativeCountersButNeverLowersThem(): void
    {
        $captured = ['sql' => '', 'params' => []];
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->willReturnCallback(
                static function (string $sql, ?array $params = null) use (&$captured) {
                    $captured = ['sql' => $sql, 'params' => $params ?? []];
                    return 1;
                },
            );

        $repo = new ScanJobRepository($db);
        $repo->markCompleted('job-1', [
            'items_added'   => 3,
            'items_removed' => 1,
            'items_failed'  => 0,
            'items_found'   => 12,
            'items_updated' => 12,
        ]);

        foreach (['items_added', 'items_failed'] as $column) {
            $this->assertStringContainsString(
                $column . ' = GREATEST(' . $column . ', ?)',
                $captured['sql'],
                $column . ' is a cumulative tally: a completion stamp must never retract what the live '
                . 'progress sink already observed',
            );
        }

        foreach (['items_found', 'items_updated', 'items_removed'] as $column) {
            $this->assertStringContainsString($column . ' = ?', $captured['sql']);
            $this->assertStringNotContainsString(
                'GREATEST(' . $column,
                $captured['sql'],
                $column . ' must NOT be clamped: found/updated are the progress denominator/numerator, so '
                . 'clamping them would make a downward correction impossible, and items_removed has no '
                . 'prior value to clamp against on any code path (r2 F5)',
            );
        }

        // Parameter order still follows COUNTER_COLUMNS, with the job id last.
        $this->assertSame([12, 3, 12, 1, 0, 'job-1'], $captured['params']);
    }

    public function testMarkFailedRecordsError(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->logicalAnd(
                    $this->stringContains("status = 'failed'"),
                    $this->stringContains('completed_at = NOW()'),
                ),
                $this->identicalTo(['disk full', 'job-1']),
            )
            ->willReturn(1);

        $repo = new ScanJobRepository($db);
        $repo->markFailed('job-1', 'disk full');
    }

    public function testFindByIdReturnsDecodedRow(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([[
            'id'            => 'job-1',
            'library_id'    => 'lib-1',
            'type'          => 'rescan',
            'status'        => 'completed',
            'items_found'   => '12',
            'items_added'   => '3',
            'items_updated' => '2',
            'items_removed' => '1',
            'current_path'  => null,
            'error'         => null,
            'queued_at'     => '2026-05-27 10:00:00',
            'started_at'    => '2026-05-27 10:00:01',
            'completed_at'  => '2026-05-27 10:05:00',
        ]]);

        $repo = new ScanJobRepository($db);
        $row = $repo->findById('job-1');

        $this->assertIsArray($row);
        $this->assertSame('job-1', $row['id']);
        $this->assertSame('rescan', $row['type']);
        $this->assertSame('completed', $row['status']);
        // Counters are cast to int.
        $this->assertSame(12, $row['items_found']);
        $this->assertSame(3, $row['items_added']);
        $this->assertSame(2, $row['items_updated']);
        $this->assertSame(1, $row['items_removed']);
        $this->assertNull($row['current_path']);
        $this->assertNull($row['error']);
        $this->assertSame('2026-05-27 10:05:00', $row['completed_at']);
    }

    public function testFindByIdReturnsNullWhenNoRow(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);

        $repo = new ScanJobRepository($db);
        $this->assertNull($repo->findById('nope'));
    }

    public function testFindByIdReturnsNullWhenResultNotArray(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn(false);

        $repo = new ScanJobRepository($db);
        $this->assertNull($repo->findById('nope'));
    }

    public function testFindByIdReturnsNullWhenRowNotArray(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn(['scalar-not-a-row']);

        $repo = new ScanJobRepository($db);
        $this->assertNull($repo->findById('nope'));
    }

    public function testGetLatestForLibraryReturnsNewestRow(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->logicalAnd(
                    $this->stringContains('WHERE library_id = ?'),
                    $this->stringContains('ORDER BY queued_at DESC'),
                    $this->stringContains('LIMIT 1'),
                ),
                $this->identicalTo(['lib-1']),
            )
            ->willReturn([[
                'id'         => 'job-latest',
                'library_id' => 'lib-1',
                'type'       => 'scan',
                'status'     => 'running',
            ]]);

        $repo = new ScanJobRepository($db);
        $row = $repo->getLatestForLibrary('lib-1');

        $this->assertIsArray($row);
        $this->assertSame('job-latest', $row['id']);
    }

    public function testGetLatestForLibraryReturnsNullWhenNone(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);

        $repo = new ScanJobRepository($db);
        $this->assertNull($repo->getLatestForLibrary('lib-1'));
    }

    public function testGetLatestForLibraryReturnsNullWhenRowNotArray(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn(['not-a-row']);

        $repo = new ScanJobRepository($db);
        $this->assertNull($repo->getLatestForLibrary('lib-1'));
    }

    public function testGetHistoryForLibraryReturnsDecodedRows(): void
    {
        $captured = ['sql' => '', 'params' => []];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static function (string $sql, ?array $params = null) use (&$captured) {
                $captured = ['sql' => $sql, 'params' => $params ?? []];
                return [
                    ['id' => 'a', 'library_id' => 'lib-1', 'type' => 'scan', 'status' => 'completed'],
                    'scalar-skipped',
                    ['id' => 'b', 'library_id' => 'lib-1', 'type' => 'scan', 'status' => 'failed'],
                ];
            },
        );

        $repo = new ScanJobRepository($db);
        $rows = $repo->getHistoryForLibrary('lib-1', 5);

        $this->assertStringContainsString('ORDER BY queued_at DESC', $captured['sql']);
        $this->assertSame(['lib-1', 5], $captured['params']);
        // The non-array element is skipped.
        $this->assertCount(2, $rows);
        $this->assertSame('a', $rows[0]['id']);
        $this->assertSame('b', $rows[1]['id']);
    }

    public function testGetHistoryForLibraryClampsLimitToUpperBound(): void
    {
        $captured = ['sql' => '', 'params' => []];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static function (string $sql, ?array $params = null) use (&$captured) {
                $captured = $params ?? [];
                return [];
            },
        );

        $repo = new ScanJobRepository($db);
        $repo->getHistoryForLibrary('lib-1', 5000);

        // Clamped to the documented max of 100.
        $this->assertSame(['lib-1', 100], $captured);
    }

    public function testGetHistoryForLibraryClampsLimitToLowerBound(): void
    {
        $captured = ['sql' => '', 'params' => []];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static function (string $sql, ?array $params = null) use (&$captured) {
                $captured = $params ?? [];
                return [];
            },
        );

        $repo = new ScanJobRepository($db);
        $repo->getHistoryForLibrary('lib-1', 0);

        // Clamped up to the documented min of 1.
        $this->assertSame(['lib-1', 1], $captured);
    }

    public function testGetHistoryForLibraryReturnsEmptyWhenResultNotArray(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn(false);

        $repo = new ScanJobRepository($db);
        $this->assertSame([], $repo->getHistoryForLibrary('lib-1'));
    }

    /**
     * S-server-library-19 two-phase reap: Phase 1 reads the running rows
     * WITH their owner tokens; the UPDATE then targets ONLY rows whose
     * stamped owner fails liveness. A row stamped by this (live) process is
     * never reaped; legacy NULL-token and foreign-host rows keep the old
     * boot-reap behaviour (finding phlix-server-library-044).
     */
    public function testReapStaleJobsFailsDeadOwnerRowsAndSparesLiveOwner(): void
    {
        $liveToken = ScanJobRepository::buildOwnerToken(ScanJobRepository::OWNER_KIND_CLI);
        // Foreign host AND pid 0 — reapable on either arm, deterministic
        // regardless of whether gethostname() answers in this environment.
        $deadForeign = sprintf(
            'v1:cli:%s:inst:this-host-cannot-match-%s:0:na',
            ScanJobRepository::machineBootId(),
            bin2hex(random_bytes(6)),
        );

        $calls = 0;
        $captured = ['sql' => '', 'params' => []];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, ?array $params = null) use (&$calls, &$captured, $liveToken, $deadForeign) {
                $calls++;
                if ($calls === 1) {
                    $this->assertStringContainsString('SELECT id, owner_token', $sql);
                    $this->assertStringContainsString("WHERE status = 'running'", $sql);
                    return [
                        ['id' => 'legacy-null', 'owner_token' => null],
                        ['id' => 'dead-foreign', 'owner_token' => $deadForeign],
                        ['id' => 'live-self', 'owner_token' => $liveToken],
                    ];
                }
                $captured = ['sql' => $sql, 'params' => $params ?? []];
                return 2; // affected rows
            },
        );

        $repo = new ScanJobRepository($db);
        $reaped = $repo->reapStaleJobs('Interrupted by server restart');

        $this->assertSame(2, $reaped);
        $this->assertSame(2, $calls);
        $this->assertStringContainsString('UPDATE library_scan_jobs', $captured['sql']);
        $this->assertStringContainsString("status = 'failed'", $captured['sql']);
        $this->assertStringContainsString("WHERE status = 'running'", $captured['sql']);
        $this->assertStringContainsString('id IN (?, ?)', $captured['sql']);
        $this->assertSame(
            ['Interrupted by server restart', 'legacy-null', 'dead-foreign'],
            $captured['params'],
        );
        $this->assertNotContains('live-self', $captured['params']);
    }

    public function testReapStaleJobsReturnsZeroWhenEveryRunningRowHasALiveOwner(): void
    {
        $tokens = [
            ScanJobRepository::buildOwnerToken(ScanJobRepository::OWNER_KIND_CLI),
            ScanJobRepository::buildOwnerToken(ScanJobRepository::OWNER_KIND_WORKER),
        ];

        $calls = 0;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static function (string $sql, ?array $params = null) use (&$calls, $tokens) {
                $calls++;
                return [
                    ['id' => 'cli-row', 'owner_token' => $tokens[0]],
                    ['id' => 'worker-row', 'owner_token' => $tokens[1]],
                ];
            },
        );

        $repo = new ScanJobRepository($db);
        $this->assertSame(0, $repo->reapStaleJobs('Interrupted by server restart'));
        $this->assertSame(1, $calls, 'No UPDATE is issued when every stamped owner is alive.');
    }

    public function testReapStaleJobsAppliesAgeBoundToLivenessSelect(): void
    {
        $calls = 0;
        $captured = ['sql' => '', 'params' => []];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, ?array $params = null) use (&$calls, &$captured) {
                $calls++;
                if ($calls === 1) {
                    $this->assertStringContainsString('started_at < (NOW() - INTERVAL 3600 SECOND)', $sql);
                    return [['id' => 'old-row', 'owner_token' => null]];
                }
                $captured = ['sql' => $sql, 'params' => $params ?? []];
                return 1;
            },
        );

        $repo = new ScanJobRepository($db);
        $this->assertSame(1, $repo->reapStaleJobs('Reaped by an administrator', 3600));
        $this->assertStringContainsString("WHERE status = 'running'", $captured['sql']);
        // The age bound is the Phase-1 pre-filter only; the UPDATE narrows by
        // the dead-id set, never re-interpolates the age clause.
        $this->assertStringNotContainsString('INTERVAL', $captured['sql']);
        $this->assertSame(['Reaped by an administrator', 'old-row'], $captured['params']);
    }

    public function testReapStaleJobsReturnsZeroWhenDriverResultNotInt(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn(true); // non-int driver return

        $repo = new ScanJobRepository($db);
        $this->assertSame(0, $repo->reapStaleJobs('x'));
    }

    public function testBuildOwnerTokenCarriesVersionKindAndOwnPid(): void
    {
        $token = ScanJobRepository::buildOwnerToken(ScanJobRepository::OWNER_KIND_WORKER);
        $segments = explode(':', $token);
        $this->assertCount(7, $segments);
        $this->assertSame('v1', $segments[0]);
        $this->assertSame('worker', $segments[1]);
        $this->assertSame(ScanJobRepository::machineBootId(), $segments[2]);
        $this->assertSame((string) getmypid(), $segments[5]);
        $this->assertFalse(ScanJobRepository::ownerRowFailsLiveness($token));
    }

    /**
     * @return array<string, array{?string, bool}>
     */
    public static function ownerTokenLivenessProvider(): array
    {
        $host = gethostname();
        $host = is_string($host) && $host !== '' ? $host : 'unknown-host';
        $boot = ScanJobRepository::machineBootId();

        return [
            'null (pre-138 legacy row)' => [null, true],
            'empty string' => ['', true],
            'garbage' => ['not-a-token', true],
            'future version' => ['v2:cli:b:i:h:1:na', true],
            'unknown kind' => ['v1:daemon:' . $boot . ':i:' . $host . ':' . getmypid() . ':na', true],
            'too few segments' => ['v1:cli:' . $boot, true],
            'pid zero' => ['v1:cli:' . $boot . ':i:' . $host . ':0:na', true],
            'pid negative' => ['v1:cli:' . $boot . ':i:' . $host . ':-5:na', true],
            'different boot' => ['v1:cli:some-other-boot-uuid:i:' . $host . ':' . getmypid() . ':na', true],
            'live worker stamp' => [
                ScanJobRepository::buildOwnerToken(ScanJobRepository::OWNER_KIND_WORKER),
                false,
            ],
            'live cli stamp' => [
                ScanJobRepository::buildOwnerToken(ScanJobRepository::OWNER_KIND_CLI),
                false,
            ],
        ];
    }

    #[DataProvider('ownerTokenLivenessProvider')]
    public function testOwnerRowFailsLivenessJudgesTokens(?string $token, bool $expected): void
    {
        $this->assertSame($expected, ScanJobRepository::ownerRowFailsLiveness($token));
    }

    public function testOwnerRowFailsLivenessReapsForeignHost(): void
    {
        if (gethostname() === false) {
            $this->markTestSkipped('gethostname() unreadable here; the host arm fail-opens by design.');
        }

        $token = sprintf(
            'v1:cli:%s:inst:host-that-can-never-match-%s:%d:na',
            ScanJobRepository::machineBootId(),
            bin2hex(random_bytes(6)),
            getmypid(),
        );
        $this->assertTrue(ScanJobRepository::ownerRowFailsLiveness($token));
    }

    public function testEnqueueIfNoneActiveOfTypeReportsCreatedWhenInsertSucceeded(): void
    {
        // '0' is what the client answers for a SUCCESSFUL INSERT into a
        // CHAR(36)-PK table (library_scan_jobs.id has no AUTO_INCREMENT) — and
        // '0' is FALSY. The site must read it through
        // WriteResult::wroteNothing(), never truthiness (S342).
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn('0');

        $repo = new ScanJobRepository($db);
        $result = $repo->enqueueIfNoneActiveOfType('lib-1', 'media_assets');

        $this->assertTrue($result['created']);
        // The minted job id is a real UUID, not a placeholder.
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/',
            $result['job_id'],
        );
    }

    public function testEnqueueIfNoneActiveOfTypeReportsRefusedWhenInsertWroteNothing(): void
    {
        // null is what the client answers for a zero-row INSERT
        // (INSERT ... SELECT ... WHERE NOT EXISTS refused because a job of the
        // same type is already queued/running).
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn(null);

        $repo = new ScanJobRepository($db);
        $result = $repo->enqueueIfNoneActiveOfType('lib-1', 'media_assets');

        $this->assertFalse($result['created']);
    }

    public function testEnqueueIfNoneActiveOfTypeRetriesOnceOnDeadlockAndConsumesTheRetryResult(): void
    {
        // The first query deadlocks (1213); the retry answers '0' — a
        // SUCCESSFUL insert that is FALSY, so the retried result must also be
        // read through WriteResult::wroteNothing(), not truthiness (S342).
        $calls = 0;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static function (string $sql, ?array $params = null, $fetchmode = \PDO::FETCH_ASSOC) use (&$calls) {
                $calls++;
                if ($calls === 1) {
                    throw new \RuntimeException(
                        'SQLSTATE[40001]: 1213 Deadlock found when trying to get lock; try restarting transaction',
                    );
                }

                return '0';
            },
        );

        $repo = new ScanJobRepository($db);
        $result = $repo->enqueueIfNoneActiveOfType('lib-1', 'media_assets');

        $this->assertSame(2, $calls);
        $this->assertTrue($result['created']);
    }

    public function testStartRunningIfIdleReturnsTheJobIdWhenInsertSucceeded(): void
    {
        // '0' is a SUCCESSFUL insert into a CHAR(36)-PK table (falsy!) — the
        // site must read it through WriteResult::wroteNothing(), never
        // truthiness (S342).
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn('0');

        $repo = new ScanJobRepository($db);
        $this->assertSame('job-pre-minted', $repo->startRunningIfIdle('lib-1', 'scan', 'job-pre-minted'));
    }

    public function testStartRunningIfIdleReturnsNullWhenInsertWroteNothing(): void
    {
        // null is what the client answers for a zero-row INSERT: the library
        // already had a queued/running job, so nothing was inserted.
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn(null);

        $repo = new ScanJobRepository($db);
        $this->assertNull($repo->startRunningIfIdle('lib-1', 'scan'));
    }

    public function testStartRunningIfIdleRetriesOnceOnDeadlockAndConsumesTheRetryResult(): void
    {
        // The first query deadlocks (1213); the retry answers null — a refusal
        // — so the retried result must be consumed by the SAME predicate as
        // the first attempt (S342).
        $calls = 0;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static function (string $sql, ?array $params = null, $fetchmode = \PDO::FETCH_ASSOC) use (&$calls) {
                $calls++;
                if ($calls === 1) {
                    throw new \RuntimeException(
                        'SQLSTATE[40001]: 1213 Deadlock found when trying to get lock; try restarting transaction',
                    );
                }

                return null;
            },
        );

        $repo = new ScanJobRepository($db);
        $this->assertNull($repo->startRunningIfIdle('lib-1', 'scan'));
        $this->assertSame(2, $calls);
    }

    /**
     * RED-FIRST (D-16 cure): the old detector accepted the literal digits
     * '1213' ANYWHERE in the message — including the echoed SQL template —
     * so a genuine duplicate-key rejection on a statement whose text merely
     * mentions 1213 burned the one lawful retry and then died anyway. The
     * cure reads the driver errno from the wire (errorInfo, or an actual
     * SQLSTATE segment) and nothing else when the wire speaks.
     */
    public function testPayloadDigitsCannotForgeALockRetry(): void
    {
        $failure = new \PDOException(
            "SQL:INSERT INTO library_scan_jobs (id, library_id, type, status) SELECT '1213', ?, ?, ? "
            . 'SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry for key \'PRIMARY\''
        );
        $calls = 0;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static function () use (&$calls, $failure) {
                $calls++;
                throw $failure;
            }
        );

        $repo = new ScanJobRepository($db);

        $this->expectException(\PDOException::class);
        try {
            $repo->enqueueIfNoneActiveOfType('lib-1', 'scan');
        } finally {
            // Wire code 1062 is not a lock error: the single INSERT is the
            // whole story — the old form retried (calls === 2).
            $this->assertSame(1, $calls);
        }
    }

    /**
     * RED-FIRST companion (D-16 cure): a localized deadlock carries neither
     * the English words the old belt demanded nor digits, but the wire fields
     * are unambiguous — the retry must happen. (ServerReaper HUB-m56 law: the
     * decision runs off wire identity; lc_messages is not a locale lottery.)
     */
    public function testLocalizedDeadlockRetriesOnWireIdentity(): void
    {
        $failure = new \PDOException('Kilit çarpışması nedeniyle işlem geri alındı');
        $failure->errorInfo = ['40001', 1213, 'Kilit çarpışması nedeniyle işlem geri alındı'];

        $calls = 0;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static function () use (&$calls, $failure) {
                $calls++;
                if ($calls === 1) {
                    throw $failure;
                }
                return 1;
            }
        );

        $repo = new ScanJobRepository($db);
        $result = $repo->enqueueIfNoneActiveOfType('lib-1', 'scan');

        $this->assertSame(2, $calls);
        $this->assertTrue($result['created']);
    }

    /**
     * Pin (strict-preservation witness): the English belt stays for the shapes
     * the wire cannot speak for — a hand-rolled deadlock notice with no
     * errorInfo and no SQLSTATE rendering still earns its one retry.
     */
    public function testEnglishPhraseBeltSurvivesForWirelessShapes(): void
    {
        $failure = new \PDOException('Deadlock found when trying to get lock; try restarting transaction');

        $calls = 0;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static function () use (&$calls, $failure) {
                $calls++;
                if ($calls === 1) {
                    throw $failure;
                }
                return 1;
            }
        );

        $repo = new ScanJobRepository($db);
        $result = $repo->enqueueIfNoneActiveOfType('lib-1', 'scan');

        $this->assertSame(2, $calls);
        $this->assertTrue($result['created']);
    }

    /**
     * E-09 cohort 4 legacy oracle: the pre-migration decodeRow body (verbatim,
     * local mirrors of the private nullableString()/intColumn() helpers) pinned
     * against the shipped path on every column-shape vector.
     */
    public function testDecodeRowMatchesThePreMigrationBodyOnEveryPinVector(): void
    {
        $legacy = static function (array $row): array {
            $nullableString = static function (mixed $value): ?string {
                if ($value === null) {
                    return null;
                }

                return is_scalar($value) ? (string) $value : null;
            };
            $intColumn = static function (mixed $value): int {
                return is_numeric($value) ? (int) $value : 0;
            };

            return [
                'id'            => is_string($row['id'] ?? null) ? $row['id'] : '',
                'library_id'    => is_string($row['library_id'] ?? null) ? $row['library_id'] : '',
                'type'          => is_string($row['type'] ?? null) ? $row['type'] : 'scan',
                'status'        => is_string($row['status'] ?? null) ? $row['status'] : 'queued',
                'items_found'   => $intColumn($row['items_found'] ?? null),
                'items_added'   => $intColumn($row['items_added'] ?? null),
                'items_updated' => $intColumn($row['items_updated'] ?? null),
                'items_removed' => $intColumn($row['items_removed'] ?? null),
                'items_failed'  => $intColumn($row['items_failed'] ?? null),
                'current_path'  => $nullableString($row['current_path'] ?? null),
                'error'         => $nullableString($row['error'] ?? null),
                'queued_at'     => $nullableString($row['queued_at'] ?? null),
                'started_at'    => $nullableString($row['started_at'] ?? null),
                'completed_at'  => $nullableString($row['completed_at'] ?? null),
            ];
        };

        $vectors = [
            'happy' => [
                'id' => 'sj-1',
                'library_id' => 'lib-1',
                'type' => 'scan',
                'status' => 'running',
                'items_found' => 100,
                'items_added' => '42',
                'items_updated' => null,
                'items_removed' => '0',
                'items_failed' => 7.0,
                'current_path' => '/data/a.mkv',
                'error' => null,
                'queued_at' => '2026-08-07 10:00:00',
                'started_at' => '',
                'completed_at' => 1754560000,
            ],
            'missing-most' => ['type' => 'rescan'],
            'junk-shapes' => [
                'id' => null,
                'library_id' => ['x'],
                'type' => true,
                'status' => 5,
                'items_found' => 'abc',
                'items_added' => true,
                'items_updated' => [],
                'items_removed' => 5.7,
                'items_failed' => null,
                'current_path' => ['a'],
                'error' => 42,
                'queued_at' => false,
                'started_at' => '  ',
                'completed_at' => null,
                7 => 'int-key noise',
            ],
            'numeric-edge-counters' => [
                'id' => 'sj-4',
                'library_id' => 'lib-4',
                'type' => '',
                'status' => 'completed',
                'items_found' => '1e3',
                'items_added' => '0x1A',
                'items_updated' => '-5',
                'items_removed' => ' 42 ',
                'items_failed' => '42.9',
                'current_path' => null,
                'error' => '',
                'queued_at' => null,
                'started_at' => null,
                'completed_at' => null,
            ],
        ];

        foreach ($vectors as $name => $row) {
            $db = $this->createMock(Connection::class);
            $db->method('query')->willReturnCallback(
                static fn (): array => [$row],
            );

            $decoded = (new ScanJobRepository($db))->findById('job-x');

            $this->assertIsArray($decoded, $name);
            $this->assertSame($legacy($row), $decoded, $name);
        }
    }

    /**
     * S-library-020 (finding phlix-server-library-015): `current_path` is a
     * VARCHAR(1024) progress hint — deep NAS trees exceed it, and the raw
     * bind died mid-batch with strict-mode 'Data too long' (1406), aborting
     * the whole scan job for one cosmetic write. updateProgress now clamps
     * CHARACTER-wise before binding.
     *
     * The path here is deliberately MULTIBYTE (two characters, three bytes per
     * segment): the column budget counts CHARACTERS under utf8mb4, so a
     * byte-wise substr would leave a 1024-byte string holding only ~512
     * characters — legal but wrong — or, cut at exactly 1024 bytes, split an é
     * mid-sequence and trade 1406 for 'Incorrect string value' (1366).
     * mb_strlen() === 1024 while strlen() > 1024 is the pin. (The real-DB
     * enforcement half lives in ScanJobRoundTripTest, where the column itself
     * rejects the unclamped write — a mock accepts anything.)
     */
    public function testUpdateProgressClampsMultibyteCurrentPathToThe1024CharacterBudget(): void
    {
        $captured = ['sql' => '', 'params' => []];
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->willReturnCallback(
                static function (string $sql, ?array $params = null) use (&$captured) {
                    $captured = ['sql' => $sql, 'params' => $params ?? []];
                    return 1;
                },
            );

        // 2000 characters / 3000 bytes.
        $longPath = str_repeat('/é', 1000);
        $this->assertSame(2000, mb_strlen($longPath, 'UTF-8'));

        $repo = new ScanJobRepository($db);
        $repo->updateProgress('job-1', [], $longPath);

        $bound = $captured['params'][0];
        $this->assertIsString($bound);
        $this->assertSame(
            1024,
            mb_strlen($bound, 'UTF-8'),
            'the bound hint must sit exactly on the 1024-CHARACTER column budget'
        );
        $this->assertGreaterThan(
            1024,
            strlen($bound),
            '...and must still exceed 1024 BYTES — proving the clamp counted characters, not bytes'
        );
        $this->assertSame(mb_substr($longPath, 0, 1024, 'UTF-8'), $bound);
    }

    /**
     * S-library-020: the clamp is a ceiling, not a rewrite — a hint at
     * exactly the budget passes through untouched (short paths are pinned by
     * testUpdateProgressWritesOnlyKnownCountersAndPath above; this is the
     * boundary case).
     */
    public function testUpdateProgressLeavesAPathAtExactlyTheBudgetUntouched(): void
    {
        $captured = ['sql' => '', 'params' => []];
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->willReturnCallback(
                static function (string $sql, ?array $params = null) use (&$captured) {
                    $captured = ['sql' => $sql, 'params' => $params ?? []];
                    return 1;
                },
            );

        $boundaryPath = str_repeat('/a', 512);
        $this->assertSame(1024, mb_strlen($boundaryPath, 'UTF-8'));

        $repo = new ScanJobRepository($db);
        $repo->updateProgress('job-1', [], $boundaryPath);

        $this->assertSame($boundaryPath, $captured['params'][0]);
    }

    /**
     * S-library-020: a filesystem path can carry stray non-UTF-8 bytes (the
     * Windows-1252 class MediaScannerTest pins for item names). The column is
     * utf8mb4, so an invalid sequence would trade 'Data too long' for
     * 'Incorrect string value' (1366) with the same abort-the-job blast
     * radius — the hint is scrubbed to valid UTF-8 before it is clamped.
     */
    public function testUpdateProgressScrubbsNonUtf8BytesFromTheHint(): void
    {
        $captured = ['sql' => '', 'params' => []];
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->willReturnCallback(
                static function (string $sql, ?array $params = null) use (&$captured) {
                    $captured = ['sql' => $sql, 'params' => $params ?? []];
                    return 1;
                },
            );

        // 2001 characters with a raw 0x9C byte (œ in Windows-1252) mid-stream.
        $badPath = str_repeat('/a', 500) . "\x9C" . str_repeat('/b', 500);
        $this->assertFalse(mb_check_encoding($badPath, 'UTF-8'));

        $repo = new ScanJobRepository($db);
        $repo->updateProgress('job-1', [], $badPath);

        $bound = $captured['params'][0];
        $this->assertIsString($bound);
        $this->assertTrue(mb_check_encoding($bound, 'UTF-8'), 'what reaches the utf8mb4 column must be valid UTF-8');
        $this->assertLessThanOrEqual(1024, mb_strlen($bound, 'UTF-8'));
    }
}
