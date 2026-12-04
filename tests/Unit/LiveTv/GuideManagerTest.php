<?php

namespace Phlix\Tests\Unit\LiveTv;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Phlix\LiveTv\GuideManager;
use Phlix\Common\Logger\StructuredLogger;
use Workerman\MySQL\Connection;

class GuideManagerTest extends TestCase
{
    private GuideManager $manager;
    /** @var Connection&MockObject */
    private $mockDb;
    /** @var StructuredLogger&MockObject */
    private $mockLogger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mockDb = $this->createMock(Connection::class);
        $this->mockLogger = $this->createMock(StructuredLogger::class);
        $this->manager = new GuideManager($this->mockDb, $this->mockLogger);
    }

    public function testCanCreateGuideManager(): void
    {
        $this->assertInstanceOf(GuideManager::class, $this->manager);
    }

    public function testCategoryConstants(): void
    {
        $this->assertEquals('movie', GuideManager::CATEGORY_MOVIE);
        $this->assertEquals('series', GuideManager::CATEGORY_SERIES);
        $this->assertEquals('news', GuideManager::CATEGORY_NEWS);
        $this->assertEquals('sports', GuideManager::CATEGORY_SPORTS);
        $this->assertEquals('kids', GuideManager::CATEGORY_KIDS);
        $this->assertEquals('music', GuideManager::CATEGORY_MUSIC);
        $this->assertEquals('education', GuideManager::CATEGORY_EDUCATION);
        $this->assertEquals('other', GuideManager::CATEGORY_OTHER);
    }

    public function testRatingSystemConstants(): void
    {
        $this->assertEquals('tv', GuideManager::RATING_SYSTEM_TV);
        $this->assertEquals('mpaa', GuideManager::RATING_SYSTEM_MPAA);
        $this->assertEquals('acb', GuideManager::RATING_SYSTEM_ACB);
    }

    public function testGetProgramsForChannelsReturnsEmptyArrayForEmptyInput(): void
    {
        $programs = $this->manager->getProgramsForChannels([], time(), time() + 3600);
        $this->assertCount(0, $programs);
        $this->assertEmpty($programs);
    }

    public function testImportGuideDataHandlesMissingFields(): void
    {
        $result = $this->manager->importGuideData([
            ['title' => 'Missing channel_id'],
        ]);

        $this->assertArrayHasKey('imported', $result);
        $this->assertEquals(0, $result['imported']);
        $this->assertNotEmpty($result['errors']);
    }

    public function testSetCacheTtl(): void
    {
        $this->manager->setCacheTtl(7200);
        $stats = $this->manager->getCacheStats();
        $this->assertEquals(7200, $stats['ttl']);
    }

    public function testGetCacheStatsReturnsArray(): void
    {
        $stats = $this->manager->getCacheStats();
        $this->assertCount(2, $stats);
        $this->assertArrayHasKey('entries', $stats);
        $this->assertArrayHasKey('ttl', $stats);
        $this->assertEquals(3600, $stats['ttl']); // default TTL
    }

    public function testClearCacheDoesNotThrow(): void
    {
        $this->manager->clearCache();
        // After clearing, the cache reports zero entries
        $stats = $this->manager->getCacheStats();
        $this->assertSame(0, $stats['entries']);
    }

    // ---- F-11: guide text is clamped to column widths at the boundary ----

    /**
     * Install a db->query capture and return the closure that reads the last
     * INSERT parameter list (the batch survives because the SELECT after it
     * simply finds no row in the double).
     *
     * @return \Closure(): ?array<int, mixed>
     */
    private function captureNextInsert(): \Closure
    {
        /** @var ?array<int, mixed> $last */
        $last = null;

        $this->mockDb->method('query')
            ->willReturnCallback(
                static function ($sql, $params = null) use (&$last) {
                    if (is_string($sql) && str_contains($sql, 'INSERT INTO livetv_programs')) {
                        /** @var array<int, mixed> $params */
                        $last = $params;
                    }
                    return null;
                }
            );

        return static function () use (&$last): ?array {
            return $last;
        };
    }

    public function testOverlongTitleIsTruncatedMbSafeAndBatchSurvives(): void
    {
        $insert = $this->captureNextInsert();

        // 700 CHARS of multibyte text (emoji = 4 bytes each): a raw insert
        // would 1406-abort the entire import batch.
        $longTitle = str_repeat('🎬', 700);

        $result = $this->manager->upsertProgram([
            'channel_id' => 'ch1',
            'title' => $longTitle,
            'start_time' => 1000,
            'end_time' => 2000,
        ]);

        $this->assertNull($result, 'Mocked SELECT finds no row; the point is the INSERT was issued, not fatal');

        $params = $insert();
        $this->assertNotNull($params, 'upsertProgram must still issue the INSERT');

        $title = (string) $params[2];
        $this->assertLessThanOrEqual(512, mb_strlen($title, 'UTF-8'));
        $this->assertSame(512, mb_strlen($title, 'UTF-8'));
        $this->assertStringEndsWith('…', $title, 'Truncation must be visible to readers');
        // Character-boundary safe: no replacement characters / partial sequences.
        $this->assertStringNotContainsString("\u{FFFD}", $title);
    }

    public function testOverlongDescriptionIsClampedToTextByteBudget(): void
    {
        $insert = $this->captureNextInsert();

        // 70000 BYTES with a multibyte tail straddling the cut point.
        $longDesc = str_repeat('a', 65530) . str_repeat('é', 20);

        $this->manager->upsertProgram([
            'channel_id' => 'ch1',
            'title' => 'Fine',
            'description' => $longDesc,
            'start_time' => 1000,
            'end_time' => 2000,
        ]);

        $params = $insert();
        $this->assertNotNull($params);

        $desc = (string) $params[3];
        $this->assertLessThanOrEqual(65535, strlen($desc), 'TEXT column is a BYTE budget');
        $this->assertStringEndsWith('…', $desc);
        // mb_strcut guarantees valid UTF-8 at the cut: round-trip proves it.
        $this->assertNotFalse(mb_check_encoding($desc, 'UTF-8'));
        $this->assertSame($desc, mb_convert_encoding($desc, 'UTF-8', 'UTF-8'));
    }

    public function testShortValuesPassThroughUnchanged(): void
    {
        $insert = $this->captureNextInsert();

        $this->manager->upsertProgram([
            'channel_id' => 'ch1',
            'title' => 'Normal Title',
            'description' => 'Normal desc',
            'category' => 'series',
            'rating_system' => 'tv',
            'rating' => 'PG',
            'series_id' => 's1',
            'episode_title' => 'e1',
            'series_episode' => '1x2',
            'start_time' => 1000,
            'end_time' => 2000,
        ]);

        $params = $insert();
        $this->assertNotNull($params);

        $this->assertSame('Normal Title', $params[2]);
        $this->assertSame('Normal desc', $params[3]);
        $this->assertSame('series', $params[6]);
        $this->assertSame('s1', $params[7]);
        $this->assertSame('e1', $params[9]);
        $this->assertSame('tv', $params[10]);
        $this->assertSame('PG', $params[11]);
        $this->assertSame('1x2', $params[13]);
    }

    public function testOversizedSizedColumnsAreAllClamped(): void
    {
        $insert = $this->captureNextInsert();

        $this->manager->upsertProgram([
            'channel_id' => 'ch1',
            'title' => 'ok',
            'category' => str_repeat('c', 200),
            'series_id' => str_repeat('s', 300),
            'episode_title' => str_repeat('e', 300),
            'rating_system' => str_repeat('r', 50),
            'rating' => str_repeat('g', 50),
            'series_episode' => str_repeat('n', 60),
            'start_time' => 1000,
            'end_time' => 2000,
        ]);

        $params = $insert();
        $this->assertNotNull($params);

        $this->assertSame(64, mb_strlen((string) $params[6]));
        $this->assertSame(255, mb_strlen((string) $params[7]));
        $this->assertSame(255, mb_strlen((string) $params[9]));
        $this->assertSame(16, mb_strlen((string) $params[10]));
        $this->assertSame(16, mb_strlen((string) $params[11]));
        $this->assertSame(32, mb_strlen((string) $params[13]));
    }

    // ---- F-11 follow-up: oversized feed ids are REFUSED, never clamped ----

    public function testOverlongProgramIdIsRefusedWithoutInsert(): void
    {
        $insert = $this->captureNextInsert();

        try {
            $this->manager->upsertProgram([
                'program_id' => str_repeat('p', 37),
                'channel_id' => 'ch1',
                'title' => 'ok',
                'start_time' => 1000,
                'end_time' => 2000,
            ]);
            $this->fail('Expected an oversized program_id refusal.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('program_id exceeds the 36-character id column width', $e->getMessage());
        }

        $this->assertNull($insert(), 'A refused record must never reach the INSERT');
    }

    public function testOverlongChannelIdIsRefusedWithoutInsert(): void
    {
        $insert = $this->captureNextInsert();

        try {
            $this->manager->upsertProgram([
                'channel_id' => str_repeat('c', 37),
                'title' => 'ok',
                'start_time' => 1000,
                'end_time' => 2000,
            ]);
            $this->fail('Expected an oversized channel_id refusal.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('channel_id exceeds the 36-character id column width', $e->getMessage());
        }

        $this->assertNull($insert(), 'A refused record must never reach the INSERT');
    }

    public function testIdOfExactlyColumnWidthIsAccepted(): void
    {
        $insert = $this->captureNextInsert();
        $id36 = str_repeat('a', 36);

        $this->manager->upsertProgram([
            'program_id' => $id36,
            'channel_id' => $id36,
            'title' => 'ok',
            'start_time' => 1000,
            'end_time' => 2000,
        ]);

        $params = $insert();
        $this->assertNotNull($params);
        $this->assertSame($id36, $params[0]);
        $this->assertSame($id36, $params[1]);
    }

    public function testImportGuideDataCountsOversizedIdRefusalAsError(): void
    {
        // The throw must land in the batch loop's per-record error counting —
        // one malformed id may neither abort the batch nor count as imported.
        $this->mockDb->method('query')->willReturn(null);

        $result = $this->manager->importGuideData([
            ['channel_id' => 'ch-ok', 'title' => 'Good', 'start_time' => 1000, 'end_time' => 2000],
            ['channel_id' => str_repeat('x', 40), 'title' => 'Bad', 'start_time' => 1000, 'end_time' => 2000],
            ['channel_id' => 'ch-ok2', 'title' => 'Good2', 'start_time' => 1000, 'end_time' => 2000],
        ]);

        $this->assertSame(2, $result['imported']);
        $this->assertCount(1, $result['errors']);
        $this->assertStringContainsString('channel_id exceeds the 36-character id column width', $result['errors'][0]);
    }

    // ---- phlix-server-stream-003: TTL enforcement, bucketed keys, scoped invalidation ----

    /**
     * Minimal raw livetv_programs row for the read-path cache tests.
     *
     * @return array<string, mixed>
     */
    private static function rawProgramRow(string $programId, string $channelId, int $start, int $end): array
    {
        return [
            'program_id' => $programId,
            'channel_id' => $channelId,
            'title' => 'T-' . $programId,
            'description' => null,
            'start_time' => $start,
            'end_time' => $end,
            'category' => 'series',
            'series_id' => null,
            'episode_number' => null,
            'episode_title' => null,
            'rating_system' => 'tv',
            'rating' => null,
            'year' => null,
            'series_episode' => null,
            'is_repeat' => 0,
            'is_film' => 0,
            'created_at' => null,
            'updated_at' => null,
        ];
    }

    public function testProgramCacheEntryExpiresPerTtlWithInjectedClock(): void
    {
        $now = 1_000_000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $manager = new GuideManager($this->mockDb, $this->mockLogger, $clock);

        $selects = 0;
        $this->mockDb->method('query')
            ->willReturnCallback(
                static function ($sql, $params = null) use (&$selects) {
                    $selects++;
                    return [self::rawProgramRow('p1', 'ch1', 10, 20)];
                }
            );

        $first = $manager->getProgram('p1');
        $second = $manager->getProgram('p1');
        $this->assertSame(1, $selects, 'Second lookup within the TTL must be served from the cache');
        $this->assertSame($first, $second);

        $now += 3600; // the entry's whole life has elapsed (expires_at > now fails)
        $manager->getProgram('p1');
        $this->assertSame(2, $selects, 'An entry older than the TTL must be re-read, not served stale');
    }

    public function testChannelListingKeyIsBucketedAcrossSecondGranularLookups(): void
    {
        $clock = static fn (): int => 1_000_000;
        $manager = new GuideManager($this->mockDb, $this->mockLogger, $clock);

        $selects = 0;
        $this->mockDb->method('query')
            ->willReturnCallback(
                static function ($sql, $params = null) use (&$selects) {
                    $selects++;
                    // Bucket superset: includes a row that ends inside the first
                    // requested window but before the second one starts.
                    return [
                        self::rawProgramRow('pA', 'ch1', 1_000_100, 1_000_200),
                        self::rawProgramRow('pB', 'ch1', 999_800, 1_000_005),
                    ];
                }
            );

        $wide = $manager->getProgramsForChannel('ch1', 1_000_000, 1_003_600);
        $this->assertCount(2, $wide);

        $narrow = $manager->getProgramsForChannel('ch1', 1_000_007, 1_003_607);
        $this->assertSame(1, $selects, 'Both windows fall in the same cache bucket; one query must serve both');
        $this->assertCount(1, $narrow, 'Cached bucket rows are re-filtered to the exact requested window');
        $this->assertSame('pA', $narrow[0]['program_id']);
    }

    public function testChannelListingCacheExpiresPerTtlWithInjectedClock(): void
    {
        $now = 1_000_000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $manager = new GuideManager($this->mockDb, $this->mockLogger, $clock);

        $selects = 0;
        $this->mockDb->method('query')
            ->willReturnCallback(
                static function ($sql, $params = null) use (&$selects) {
                    $selects++;
                    return [];
                }
            );

        $manager->getProgramsForChannel('ch1', 1_000_000, 1_003_600);
        $manager->getProgramsForChannel('ch1', 1_000_000, 1_003_600);
        $this->assertSame(1, $selects);

        $now += 3600;
        $manager->getProgramsForChannel('ch1', 1_000_000, 1_003_600);
        $this->assertSame(2, $selects, 'An expired listing must be re-read from the database');
    }

    public function testInvalidateCacheForChannelClearsOnlyThatChannelsEntries(): void
    {
        $clock = static fn (): int => 1_000_000;
        $manager = new GuideManager($this->mockDb, $this->mockLogger, $clock);

        $table = [
            self::rawProgramRow('pA', 'ch1', 1_000_100, 1_000_200),
            self::rawProgramRow('pB', 'ch1', 1_000_300, 1_000_400),
            self::rawProgramRow('pC', 'ch2', 1_000_100, 1_000_200),
        ];

        $listingSelects = 0;
        $programSelects = 0;
        $this->mockDb->method('query')
            ->willReturnCallback(
                static function ($sql, $params = null) use ($table, &$listingSelects, &$programSelects) {
                    if (is_string($sql) && str_contains($sql, 'WHERE program_id = ?')) {
                        $programSelects++;
                        $programId = is_array($params) ? (string) ($params[0] ?? '') : '';
                        foreach ($table as $row) {
                            if ($row['program_id'] === $programId) {
                                return [$row];
                            }
                        }
                        return [];
                    }

                    if (is_string($sql) && str_contains($sql, 'WHERE channel_id = ?')) {
                        $listingSelects++;
                        $wantedChannel = is_array($params) ? (string) ($params[0] ?? '') : '';
                        $rows = [];
                        foreach ($table as $row) {
                            if ($row['channel_id'] === $wantedChannel) {
                                $rows[] = $row;
                            }
                        }
                        return $rows;
                    }

                    // INSERT upsert
                    return null;
                }
            );

        $manager->getProgramsForChannel('ch1', 1_000_000, 1_003_600);
        $manager->getProgramsForChannel('ch2', 1_000_000, 1_003_600);
        $manager->getProgram('pA');
        $manager->getProgram('pC');
        $this->assertSame(2, $listingSelects);
        $this->assertSame(2, $programSelects);

        // A write on ch1 must invalidate only ch1's listing and program entries.
        $manager->upsertProgram([
            'program_id' => 'pB',
            'channel_id' => 'ch1',
            'title' => 'B2',
            'start_time' => 1_000_300,
            'end_time' => 1_000_400,
        ]);
        $programSelectsAfterUpsert = $programSelects; // read-back in upsertProgram re-queries pB

        $manager->getProgramsForChannel('ch2', 1_000_000, 1_003_600);
        $this->assertSame(2, $listingSelects, 'ch2 listing cache must survive a ch1 write');
        $manager->getProgram('pC');
        $this->assertSame(
            $programSelectsAfterUpsert,
            $programSelects,
            'ch2 program cache entry must survive a ch1 write'
        );

        $manager->getProgramsForChannel('ch1', 1_000_000, 1_003_600);
        $this->assertSame(3, $listingSelects, 'ch1 listing must be re-read after its invalidation');

        $manager->getProgram('pA');
        $this->assertSame(
            $programSelectsAfterUpsert + 1,
            $programSelects,
            'ch1 program entries must be dropped by the scoped invalidation'
        );
    }

    // ---- phlix-server-stream-019: batched imports ----

    public function testUpsertProgramsIssuesOneBatchedStatementPerChunk(): void
    {
        $records = [];
        for ($i = 0; $i < 250; $i++) {
            $records[] = [
                'channel_id' => 'ch1',
                'title' => 'T' . $i,
                'start_time' => 1_000 + $i * 1800,
                'end_time' => 1_000 + ($i + 1) * 1800,
            ];
        }

        /** @var array<int, int> $insertParamCounts */
        $insertParamCounts = [];
        $this->mockDb->method('query')
            ->willReturnCallback(
                static function ($sql, $params = null) use (&$insertParamCounts) {
                    if (is_string($sql) && str_contains($sql, 'INSERT INTO livetv_programs')) {
                        /** @var array<int, mixed> $params */
                        $insertParamCounts[] = count($params);
                    }
                    return null;
                }
            );

        $result = $this->manager->upsertPrograms($records);

        $this->assertSame(250, $result['imported']);
        $this->assertSame([], $result['errors']);
        $this->assertSame([1600, 1600, 800], $insertParamCounts, 'One INSERT per 100-record chunk (16 columns each)');
    }

    public function testUpsertProgramsKeepsPerRecordErrorStringsAndSkipsBadRows(): void
    {
        /** @var array<int, int> $insertParamCounts */
        $insertParamCounts = [];
        $this->mockDb->method('query')
            ->willReturnCallback(
                static function ($sql, $params = null) use (&$insertParamCounts) {
                    if (is_string($sql) && str_contains($sql, 'INSERT INTO livetv_programs')) {
                        /** @var array<int, mixed> $params */
                        $insertParamCounts[] = count($params);
                    }
                    return null;
                }
            );

        $result = $this->manager->upsertPrograms([
            ['channel_id' => 'ch1', 'title' => 'Good', 'start_time' => 1000, 'end_time' => 2000],
            ['title' => 'No channel'],
            ['channel_id' => str_repeat('x', 40), 'title' => 'Bad id', 'start_time' => 1000, 'end_time' => 2000],
            ['channel_id' => 'ch2', 'title' => 'Good2', 'start_time' => 1000, 'end_time' => 2000],
        ]);

        $this->assertSame(2, $result['imported']);
        $this->assertCount(2, $result['errors']);
        $this->assertStringStartsWith('Missing required fields: ', $result['errors'][0]);
        $this->assertStringContainsString('channel_id exceeds the 36-character id column width', $result['errors'][1]);
        $this->assertSame([32], $insertParamCounts, 'Only healthy rows reach the batched statement');
    }
}
