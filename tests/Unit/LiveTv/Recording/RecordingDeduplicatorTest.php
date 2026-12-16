<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\LiveTv\Recording;

use PHPUnit\Framework\TestCase;
use Phlix\LiveTv\Dto\ResultSet;
use Phlix\LiveTv\Recording\RecordingDeduplicator;
use PHPUnit\Framework\MockObject\MockObject;
use Workerman\MySQL\Connection;

class RecordingDeduplicatorTest extends TestCase
{
    private RecordingDeduplicator $deduplicator;
    /** @var Connection&MockObject */
    private $mockDb;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->mockDb = $this->createMock(Connection::class);
        $this->deduplicator = new RecordingDeduplicator($this->mockDb);
    }

    public function testCanCreateDeduplicator(): void
    {
        $this->assertInstanceOf(RecordingDeduplicator::class, $this->deduplicator);
    }

    public function testIsDuplicateQueriesCorrectly(): void
    {
        $mockResult = new class {
            public int $num_rows = 0;
            public function fetch(): false
            {
                return false;
            }
        };

        $this->mockDb->expects($this->once())
            ->method('query')
            ->with(
                $this->stringContains('SELECT recording_id FROM livetv_recordings'),
                $this->anything()
            )
            ->willReturn($mockResult);

        $result = $this->deduplicator->isDuplicate('prog_123', 'ch_1', time());

        $this->assertFalse($result);
    }

    public function testIsDuplicateReturnsTrueForExisting(): void
    {
        $mockResult = new class extends ResultSet {
            public int $num_rows = 1;
            #[\Override]
            public function fetch(): array
            {
                return ['recording_id' => 'rec_existing'];
            }
        };

        $this->mockDb->expects($this->once())
            ->method('query')
            ->willReturn($mockResult);

        $result = $this->deduplicator->isDuplicate('prog_123', 'ch_1', time());

        $this->assertTrue($result);
    }

    public function testGetCanonicalReturnsNullWhenEmpty(): void
    {
        $mockResult = new class {
            public int $num_rows = 0;
            public function fetch(): false
            {
                return false;
            }
        };

        $this->mockDb->expects($this->once())
            ->method('query')
            ->willReturn($mockResult);

        $canonical = $this->deduplicator->getCanonical('nonexistent');

        $this->assertNull($canonical);
    }

    public function testFindDuplicatesReturnsEmptyWhenNone(): void
    {
        $mockResult = new class {
            public int $num_rows = 0;
            public function fetch(): false
            {
                return false;
            }
        };

        $this->mockDb->expects($this->once())
            ->method('query')
            ->willReturn($mockResult);

        $duplicates = $this->deduplicator->findDuplicates('prog_123');

        $this->assertCount(0, $duplicates);
        $this->assertEmpty($duplicates);
    }

    public function testAssignDuplicateGroupCallsUpdate(): void
    {
        $this->mockDb->expects($this->once())
            ->method('query')
            ->with(
                $this->stringContains('UPDATE livetv_recordings SET duplicate_group'),
                $this->callback(function ($params) {
                    return $params[0] === md5('prog_123:ch_1')
                        && $params[1] === 'rec_1';
                })
            );

        $this->deduplicator->assignDuplicateGroup('rec_1', 'prog_123', 'ch_1');
    }

    /**
     * S-server-stream-28 (phlix-server-stream-032): resolveDuplicates() must
     * issue ONE batched UPDATE per duplicate group, not one UPDATE per loser
     * recording (the old `WHERE recording_id = ?` loop was an N+1 write).
     */
    public function testResolveDuplicatesIssuesOneBatchedUpdatePerGroup(): void
    {
        // Rows arrive already ordered by effective_priority DESC, start_time ASC
        // (the SELECT's ORDER BY); the first row of each group is the keeper.
        $selectRows = [
            ['recording_id' => 'rec_a1', 'duplicate_group' => 'group_a'],
            ['recording_id' => 'rec_a2', 'duplicate_group' => 'group_a'],
            ['recording_id' => 'rec_a3', 'duplicate_group' => 'group_a'],
            ['recording_id' => 'rec_b1', 'duplicate_group' => 'group_b'],
            ['recording_id' => 'rec_c1', 'duplicate_group' => 'group_c'],
            ['recording_id' => 'rec_c2', 'duplicate_group' => 'group_c'],
            ['recording_id' => 'rec_x1', 'duplicate_group' => ''],
        ];

        /** @var list<array{sql: string, params: list<string>}> $updates */
        $updates = [];

        $this->mockDb->method('query')
            ->willReturnCallback(
                /**
                 * @return list<array<string, mixed>>|int
                 */
                function (string $sql, $params = null, $fetchmode = null) use ($selectRows, &$updates) {
                    $params = is_array($params) ? $params : [];

                    if (str_starts_with(ltrim($sql), 'SELECT')) {
                        return $selectRows;
                    }

                    $updates[] = ['sql' => $sql, 'params' => $params];

                    return count($params);
                }
            );

        $cancelled = $this->deduplicator->resolveDuplicates();

        self::assertSame(3, $cancelled, 'rec_a2, rec_a3 and rec_c2 are cancelled');
        self::assertCount(
            2,
            $updates,
            'one UPDATE per group with losers — group_a (2 losers) and group_c (1 loser); '
            . 'group_b has nothing to cancel and the empty-group row never enters a group'
        );

        self::assertStringContainsString("SET status = 'cancelled', updated_at = NOW()", $updates[0]['sql']);
        self::assertStringContainsString('WHERE recording_id IN (?,?)', $updates[0]['sql']);
        self::assertSame(['rec_a2', 'rec_a3'], $updates[0]['params']);

        self::assertStringContainsString('WHERE recording_id IN (?)', $updates[1]['sql']);
        self::assertSame(['rec_c2'], $updates[1]['params']);

        $allParams = array_merge(...array_column($updates, 'params'));
        self::assertEqualsCanonicalizing(
            ['rec_a2', 'rec_a3', 'rec_c2'],
            $allParams,
            'keepers (rec_a1, rec_b1, rec_c1) and the empty-group row are never cancelled'
        );

        foreach ($updates as $update) {
            self::assertSame(
                substr_count($update['sql'], '?'),
                count($update['params']),
                'every cancelled id rides a bound placeholder — never string interpolation'
            );
        }
    }

    public function testResolveDuplicatesIssuesNoUpdatesWhenEveryGroupIsASingleRecording(): void
    {
        $this->mockDb->method('query')
            ->willReturnCallback(
                /**
                 * @return list<array<string, mixed>>|int
                 */
                function (string $sql, $params = null, $fetchmode = null) {
                    if (str_starts_with(ltrim($sql), 'SELECT')) {
                        return [
                            ['recording_id' => 'rec_a1', 'duplicate_group' => 'group_a'],
                            ['recording_id' => 'rec_b1', 'duplicate_group' => 'group_b'],
                        ];
                    }

                    $this->fail('a single-recording group must not issue any UPDATE');
                }
            );

        self::assertSame(0, $this->deduplicator->resolveDuplicates());
    }

    public function testDeduplicatorWithCustomWindow(): void
    {
        $customWindow = 3600; // 1 hour window
        $deduplicator = new RecordingDeduplicator($this->mockDb, $customWindow);

        $this->assertInstanceOf(RecordingDeduplicator::class, $deduplicator);
    }
}
