<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Stats;

use PHPUnit\Framework\TestCase;
use Phlix\Common\Process\Bounded;
use Phlix\Common\Process\BoundedResult;
use Phlix\Media\Library\MediaItemShaper;
use Phlix\Stats\StatsCollector;
use Phlix\Stats\StorageSnapshotHelper;
use ReflectionClass;
use ReflectionMethod;
use Workerman\MySQL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

class StorageSnapshotHelperTest extends TestCase
{
    /**
     * The EXACT members of the `media_items.type` column ENUM as built up by
     * migrations 001 → 011 → 034. Spelled out literally (rather than derived)
     * so this test fails loudly if either the schema or the fold map moves.
     *
     * @var list<string>
     */
    private const MEDIA_ITEM_TYPE_ENUM = [
        'movie',
        'series',
        'season',
        'episode',
        'track',
        'music',
        'album',
        'artist',
        'video',
        'audio',
        'book',
        'photo',
        'audiobook',
    ];

    /**
     * The EXACT members of the `stats_storage.media_type` column ENUM after
     * migration 086 widened it with `book`.
     *
     * @var list<string>
     */
    private const STATS_STORAGE_MEDIA_TYPE_ENUM = ['movie', 'series', 'music', 'photo', 'book'];

    /**
     * Build a DB mock whose type-count query returns the given rows.
     *
     * `bootstrapSnapshot()` also asks `stats_storage` how old the newest snapshot
     * is (see {@see StorageSnapshotHelper::bootstrapSnapshot()}), so the mock
     * answers per statement rather than per call: by default it reports an EMPTY
     * `stats_storage` (i.e. stale ⇒ record), and `$snapshotAgeSeconds` makes it
     * report an existing snapshot of that age.
     *
     * @param array<int, array{type: string, item_count: int}> $rows
     * @param int|null $snapshotAgeSeconds Age of the newest stats_storage row, or
     *        null for "table is empty".
     * @return Connection&\PHPUnit\Framework\MockObject\MockObject
     */
    private function dbReturningTypeCounts(array $rows, ?int $snapshotAgeSeconds = null)
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static function (string $sql) use ($rows, $snapshotAgeSeconds): array {
                if (str_contains($sql, 'FROM stats_storage')) {
                    return $snapshotAgeSeconds === null
                        ? [['newest' => null, 'age_seconds' => null]]
                        : [['newest' => '2026-01-01 00:00:00', 'age_seconds' => $snapshotAgeSeconds]];
                }

                return $rows;
            }
        );

        return $db;
    }

    public function testTypeToBucketCoversEveryMediaItemTypeEnumMember(): void
    {
        $mapped = array_keys(StorageSnapshotHelper::TYPE_TO_BUCKET);
        sort($mapped);

        $expected = self::MEDIA_ITEM_TYPE_ENUM;
        sort($expected);

        $this->assertSame(
            $expected,
            $mapped,
            'Every media_items.type ENUM member must fold to a bucket; an unmapped '
            . 'type is silently dropped from the storage snapshot.'
        );
    }

    public function testTypeToBucketAgreesWithMediaItemShaperValidTypes(): void
    {
        $shaperTypes = (new \ReflectionClass(MediaItemShaper::class))
            ->getConstant('VALID_TYPES');

        $this->assertIsArray($shaperTypes);

        $shaper = $shaperTypes;
        sort($shaper);

        $mapped = array_keys(StorageSnapshotHelper::TYPE_TO_BUCKET);
        sort($mapped);

        $this->assertSame(
            $shaper,
            $mapped,
            'StorageSnapshotHelper::TYPE_TO_BUCKET and MediaItemShaper::VALID_TYPES '
            . 'enumerate the same column ENUM and must stay in lockstep.'
        );
    }

    public function testEveryBucketIsAValidStatsStorageEnumMember(): void
    {
        $this->assertSame(self::STATS_STORAGE_MEDIA_TYPE_ENUM, StorageSnapshotHelper::BUCKETS);

        foreach (StorageSnapshotHelper::TYPE_TO_BUCKET as $type => $bucket) {
            $this->assertContains(
                $bucket,
                self::STATS_STORAGE_MEDIA_TYPE_ENUM,
                sprintf('Type "%s" folds to "%s", which is not a stats_storage ENUM member.', $type, $bucket)
            );
        }
    }

    public function testCollectBucketsAlwaysReturnsEveryBucketEvenWithNoRows(): void
    {
        $buckets = StorageSnapshotHelper::collectBuckets($this->dbReturningTypeCounts([]));

        $this->assertSame(StorageSnapshotHelper::BUCKETS, array_keys($buckets));
        foreach ($buckets as $totals) {
            $this->assertSame(0, $totals['count']);
            $this->assertSame(0, $totals['bytes']);
        }
    }

    /**
     * `track` is the type the music scanner actually writes, and it was absent
     * from the pre-fix map — so the Music bucket counted zero for a fully
     * populated music library.
     */
    public function testTrackCountsTowardTheMusicBucket(): void
    {
        $buckets = StorageSnapshotHelper::collectBuckets($this->dbReturningTypeCounts([
            ['type' => 'track', 'item_count' => 4200],
        ]));

        $this->assertSame(4200, $buckets['music']['count']);
    }

    public function testBookAndAudiobookBothCountTowardTheBookBucket(): void
    {
        $buckets = StorageSnapshotHelper::collectBuckets($this->dbReturningTypeCounts([
            ['type' => 'book', 'item_count' => 12],
            ['type' => 'audiobook', 'item_count' => 5],
        ]));

        $this->assertSame(17, $buckets['book']['count']);
    }

    public function testVideoCountsTowardTheMovieBucket(): void
    {
        $buckets = StorageSnapshotHelper::collectBuckets($this->dbReturningTypeCounts([
            ['type' => 'movie', 'item_count' => 150],
            ['type' => 'video', 'item_count' => 7],
        ]));

        $this->assertSame(157, $buckets['movie']['count']);
    }

    public function testAllThirteenTypesFoldWithoutDroppingAnyCount(): void
    {
        $rows = [];
        foreach (self::MEDIA_ITEM_TYPE_ENUM as $index => $type) {
            // Distinct per-type counts so a mis-fold changes the totals.
            $rows[] = ['type' => $type, 'item_count' => $index + 1];
        }
        $expectedTotal = array_sum(range(1, count(self::MEDIA_ITEM_TYPE_ENUM)));

        $buckets = StorageSnapshotHelper::collectBuckets($this->dbReturningTypeCounts($rows));

        $actualTotal = 0;
        foreach ($buckets as $totals) {
            $actualTotal += $totals['count'];
        }

        $this->assertSame(
            $expectedTotal,
            $actualTotal,
            'No row of any valid type may be dropped by the fold.'
        );
    }

    public function testUnknownTypeIsIgnoredRatherThanFatal(): void
    {
        $buckets = StorageSnapshotHelper::collectBuckets($this->dbReturningTypeCounts([
            ['type' => 'movie', 'item_count' => 3],
            ['type' => 'not-a-real-enum-member', 'item_count' => 99],
        ]));

        $this->assertSame(3, $buckets['movie']['count']);
        $actualTotal = 0;
        foreach ($buckets as $totals) {
            $actualTotal += $totals['count'];
        }
        $this->assertSame(3, $actualTotal);
    }

    public function testNonStringTypeIsIgnored(): void
    {
        /** @var array<int, array{type: string, item_count: int}> $rows */
        $rows = [
            ['type' => null, 'item_count' => 10],
            ['item_count' => 20],
        ];

        $buckets = StorageSnapshotHelper::collectBuckets($this->dbReturningTypeCounts($rows));

        foreach ($buckets as $totals) {
            $this->assertSame(0, $totals['count']);
        }
    }

    /**
     * ONE batch call carrying every bucket — not one call per bucket.
     *
     * `DashboardService::getStorageSummary()` SUMS the rows that share a
     * `recorded_at` second, so a snapshot run must produce exactly one row per
     * bucket (S102 review r1, MED-2). Recording bucket-by-bucket is what let
     * several raw types collide inside one bucket.
     */
    public function testBootstrapSnapshotRecordsOneSnapshotPerBucketInASingleBatch(): void
    {
        $db = $this->dbReturningTypeCounts([
            ['type' => 'episode', 'item_count' => 300],
            ['type' => 'track', 'item_count' => 900],
        ]);

        /** @var array<string, int> $recorded */
        $recorded = [];
        $collector = $this->createMock(StatsCollector::class);
        $collector->expects($this->never())->method('recordStorageSnapshot');
        $collector->expects($this->once())
            ->method('recordStorageSnapshots')
            ->willReturnCallback(
                function (array $totals) use (&$recorded): void {
                    foreach ($totals as $bucket => $entry) {
                        $recorded[$bucket] = $entry['count'];
                    }
                }
            );

        StorageSnapshotHelper::bootstrapSnapshot($collector, $db);

        $this->assertSame(StorageSnapshotHelper::BUCKETS, array_keys($recorded));
        $this->assertSame(300, $recorded['series']);
        $this->assertSame(900, $recorded['music']);
        $this->assertSame(0, $recorded['photo']);
        $this->assertSame(0, $recorded['book']);
    }

    /**
     * `public/index.php` (deleted by S171) used to call `bootstrapSnapshot()` on
     * EVERY PHP-FPM request. Its
     * docblock always promised "if data is stale or missing", but nothing checked
     * — so every request re-ran `du -sb` over both vault roots and wrote another
     * five rows. Now that the dashboard SUMS same-second rows, a second run inside
     * one `recorded_at` second would double the totals, so the promise has to be
     * real (S102 review r1, MED-2).
     */
    public function testBootstrapSnapshotSkipsWhenTheNewestSnapshotIsFresh(): void
    {
        $db = $this->dbReturningTypeCounts(
            [['type' => 'movie', 'item_count' => 10]],
            60,
        );

        $collector = $this->createMock(StatsCollector::class);
        $collector->expects($this->never())->method('recordStorageSnapshots');
        $collector->expects($this->never())->method('recordStorageSnapshot');

        StorageSnapshotHelper::bootstrapSnapshot($collector, $db);
    }

    public function testBootstrapSnapshotRecordsWhenTheNewestSnapshotIsStale(): void
    {
        $db = $this->dbReturningTypeCounts(
            [['type' => 'movie', 'item_count' => 10]],
            86_400,
        );

        $collector = $this->createMock(StatsCollector::class);
        $collector->expects($this->once())->method('recordStorageSnapshots');

        StorageSnapshotHelper::bootstrapSnapshot($collector, $db);
    }

    /**
     * S102 review r2 LOW-5 — a FUTURE-dated newest row must not read as "fresh
     * forever", which contradicted `snapshotIsStale()`'s own "fails OPEN" docblock.
     *
     * `TIMESTAMPDIFF(SECOND, MAX(recorded_at), NOW())` is NEGATIVE once the newest
     * row is ahead of the clock (the clock stepped backwards after a write, or one
     * stray row carries a future date), and a plain `>=` then never fires again: the
     * PHP-FPM fallback stops refreshing permanently. Measured pre-fix: one row dated
     * +1 day → `bootstrapSnapshot()` wrote nothing at all, forever.
     *
     * @return array<string, array{0: int}>
     */
    public static function futureDatedSnapshotProvider(): array
    {
        return [
            'a day into the future' => [-86_400],
            'a year into the future' => [-31_536_000],
            'just past the staleness window, backwards' => [-21_600],
        ];
    }

    #[DataProvider('futureDatedSnapshotProvider')]
    public function testBootstrapSnapshotRecordsWhenTheNewestSnapshotIsDatedInTheFuture(int $age): void
    {
        $db = $this->dbReturningTypeCounts([['type' => 'movie', 'item_count' => 10]], $age);

        $collector = $this->createMock(StatsCollector::class);
        $collector->expects($this->once())
            ->method('recordStorageSnapshots')
            ->willReturnCallback(static function (): void {
            });

        StorageSnapshotHelper::bootstrapSnapshot($collector, $db);
    }

    /**
     * The other side of LOW-5: a few seconds of clock jitter is NOT staleness, so
     * the absolute-distance comparison must not turn every tiny backwards step into
     * a fresh `du -sb` sweep of both vault roots.
     */
    public function testBootstrapSnapshotStillSkipsForAFewSecondsOfBackwardsJitter(): void
    {
        $db = $this->dbReturningTypeCounts([['type' => 'movie', 'item_count' => 10]], -5);

        $collector = $this->createMock(StatsCollector::class);
        $collector->expects($this->never())->method('recordStorageSnapshots');

        StorageSnapshotHelper::bootstrapSnapshot($collector, $db);
    }

    /**
     * E-09 cohort 5a (W5): collectBuckets type/item_count fold legs vs the
     * pre-fold ternaries + KEPT TYPE_TO_BUCKET lookup. Only the per-bucket
     * counts are compared — byte legs touch host filesystem state.
     */
    public function test_bucket_row_decode_legs_are_byte_identical_to_legacy_across_vectors(): void
    {
        /** @var list<array<string, mixed>> $vectors */
        $vectors = [
            ['type' => 'movie', 'item_count' => 3],
            ['type' => 'series', 'item_count' => '7'],
            ['type' => 'episode', 'item_count' => 2.9],
            ['type' => 'bogus', 'item_count' => 9],
            ['type' => null, 'item_count' => null],
            ['item_count' => 4],
            ['type' => 'photo'],
            [],
        ];

        foreach ($vectors as $row) {
            $db = $this->createMock(Connection::class);
            $db->method('query')->willReturn([$row]);

            $actual = StorageSnapshotHelper::collectBuckets($db);

            $type = is_string($row['type'] ?? null) ? $row['type'] : '';
            $bucket = StorageSnapshotHelper::TYPE_TO_BUCKET[$type] ?? null;
            $base = (new ReflectionClass(StorageSnapshotHelper::class))
                ->getConstant('EMPTY_BUCKETS');
            $expectedCounts = [];
            foreach (array_keys((array) $base) as $name) {
                $expectedCounts[$name] = 0;
            }
            if ($bucket !== null) {
                $expectedCounts[$bucket] += is_numeric($row['item_count'] ?? null)
                    ? (int) $row['item_count']
                    : 0;
            }

            $actualCounts = [];
            foreach ($actual as $name => $bucketRow) {
                $actualCounts[$name] = $bucketRow['count'];
            }

            $this->assertSame($expectedCounts, $actualCounts, 'vector ' . json_encode($row));
        }
    }

    // ------------------------------------------------------------------
    // S-metadata-13 (finding phlix-server-metadata-040): every `du` leg runs
    // under a deadline, and each failure mode is reported as a failure —
    // never as the zero that a snapshot would have recorded as fact.
    // ------------------------------------------------------------------

    /**
     * Apparent bytes seeded into the temp vault's movie folder — a real du
     * leg must measure at least this much.
     */
    private const SEEDED_BYTES = 8192;

    /**
     * Classification vectors for duBytesFromResult(): the outcome of spawning
     * one leg ⇒ the byte count it may contribute (null = failure).
     *
     * @return array<string, array{0: BoundedResult|null, 1: int|null}>
     */
    public static function duLegClassificationProvider(): array
    {
        return [
            'spawn never started' => [null, null],
            'deadline fired mid-scan' => [new BoundedResult(-1, '', 'Terminated', true), null],
            'non-zero exit, clean line' => [new BoundedResult(1, "9\t/tv\n", 'denied', false), null],
            'error text where a count belongs' => [new BoundedResult(0, "du: cannot access\n", '', false), null],
            'empty stdout is not a zero' => [new BoundedResult(0, '', '', false), null],
            'digits not tab-terminated' => [new BoundedResult(0, '12abc', '', false), null],
            'genuine zero line stays a zero' => [new BoundedResult(0, "0\t/movies\n", '', false), 0],
            'healthy measured line parses' => [new BoundedResult(0, "12345\t/movies\n", '', false), 12345],
        ];
    }

    #[DataProvider('duLegClassificationProvider')]
    public function test_du_leg_is_classified_parse_before_cast(?BoundedResult $result, ?int $expected): void
    {
        $classify = new ReflectionMethod(StorageSnapshotHelper::class, 'duBytesFromResult');

        $this->assertSame(
            $expected,
            $classify->invoke(null, $result, '/vault1/movies'),
            'A failed du leg must be reported as a failure, never as a fabricated byte count.'
        );
    }

    public function test_du_leg_on_a_missing_directory_fails_rather_than_reporting_zero(): void
    {
        $du = new ReflectionMethod(StorageSnapshotHelper::class, 'duDirectoryBytes');

        $this->assertNull(
            $du->invoke(null, '/phlix-no-such-vault-' . bin2hex(random_bytes(6))),
            'A real du that cannot reach its argument must fail the leg, not cast to 0.'
        );
    }

    public function test_real_du_leg_measures_a_seeded_temp_directory(): void
    {
        $du = new ReflectionMethod(StorageSnapshotHelper::class, 'duDirectoryBytes');

        $root = $this->makeTempVault();
        try {
            $bytes = $du->invoke(null, $root . '/movies');
            $this->assertIsInt($bytes);
            $this->assertGreaterThanOrEqual(self::SEEDED_BYTES, $bytes);
        } finally {
            $this->removeTempTree($root);
        }
    }

    /**
     * The du leg spawns through Bounded::run with DU_TIMEOUT_SECONDS; this
     * proves that call shape actually kills a stalled child inside deadline +
     * grace instead of pinning the worker forever, and that the constant is a
     * real bound (0 would mean "no deadline").
     */
    public function test_stalled_child_is_killed_by_the_deadline_the_du_leg_uses(): void
    {
        $timeout = (int) (new ReflectionClass(StorageSnapshotHelper::class))
            ->getConstant('DU_TIMEOUT_SECONDS');
        $this->assertGreaterThan(
            0,
            $timeout,
            'A zero ceiling means NO deadline — the defect this step removes.'
        );

        $start = hrtime(true);
        $result = Bounded::run(['sleep', '30'], null, 1);
        $elapsedSeconds = (hrtime(true) - $start) / 1_000_000_000;

        $this->assertNotNull($result, 'Bounded::run must return the killed result.');
        $this->assertTrue($result->timedOut, 'A child outliving its deadline is a timeout.');
        $this->assertLessThan(8.0, $elapsedSeconds, 'deadline (1s) + grace (5s) bound the wait.');
    }

    /**
     * Teeth against regressing to the historical leg: the du spawn must stay
     * on the bounded path and the class must never shell out again.
     */
    public function test_du_leg_source_stays_on_the_bounded_spawn(): void
    {
        $du = new ReflectionMethod(StorageSnapshotHelper::class, 'duDirectoryBytes');
        $file = $du->getFileName();
        $this->assertIsString($file);
        $source = file_get_contents($file);
        $this->assertIsString($source);

        $this->assertStringContainsString('Bounded::run(', $source, 'du legs run under the bounded spawn.');
        $this->assertStringContainsString('self::DU_TIMEOUT_SECONDS', $source, 'du legs pass the deadline.');
        $this->assertStringNotContainsString('shell_exec', $source, 'the unbounded shell leg must never return');
        $this->assertStringNotContainsString('escapeshellarg', $source, 'the argv spawn leaves no quoting surface');
    }

    public function test_collect_buckets_reports_healthy_scan_without_the_failure_flag(): void
    {
        $root = $this->makeTempVault();
        try {
            $scanFailed = false;
            $buckets = StorageSnapshotHelper::collectBuckets(
                $this->dbReturningTypeCounts([]),
                $scanFailed,
                [$root]
            );

            $this->assertFalse($scanFailed, 'A clean scan must not mark itself failed.');
            $this->assertGreaterThanOrEqual(self::SEEDED_BYTES, $buckets['movie']['bytes']);
            $this->assertSame(StorageSnapshotHelper::BUCKETS, array_keys($buckets));
        } finally {
            $this->removeTempTree($root);
        }
    }

    /**
     * A leg whose du exits non-zero (unreadable subdirectory) must (a) leave
     * its bucket visibly short AND (b) raise the out-flag — the pairing that
     * lets callers refuse to store the undercount as fact. Root bypasses DAC,
     * so the leg is skipped when running as root.
     */
    public function test_failed_du_leg_raises_the_scan_flag_instead_of_zero_as_fact(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root bypasses DAC: an unreadable-directory du failure cannot be produced.');
        }

        $root = $this->makeTempVault();
        $secret = $root . '/tv/secret';
        $this->assertTrue(mkdir($secret));
        $this->assertTrue(chmod($secret, 0000));
        try {
            $scanFailed = false;
            $buckets = StorageSnapshotHelper::collectBuckets(
                $this->dbReturningTypeCounts([]),
                $scanFailed,
                [$root]
            );

            $this->assertTrue($scanFailed, 'The failed leg must raise the scan flag.');
            $this->assertSame(0, $buckets['series']['bytes'], 'a failed leg contributes no bytes');
            $this->assertGreaterThanOrEqual(
                self::SEEDED_BYTES,
                $buckets['movie']['bytes'],
                'while healthy legs still measure normally'
            );
        } finally {
            chmod($secret, 0700);
            $this->removeTempTree($root);
        }
    }

    public function test_bootstrap_snapshot_records_a_healthy_temp_vault_scan(): void
    {
        $root = $this->makeTempVault();
        try {
            $db = $this->dbReturningTypeCounts([['type' => 'movie', 'item_count' => 4]]);

            /** @var array<string, array{count: int, bytes: int}>|null $recorded */
            $recorded = null;
            $collector = $this->createMock(StatsCollector::class);
            $collector->expects($this->once())
                ->method('recordStorageSnapshots')
                ->willReturnCallback(function (array $totals) use (&$recorded): void {
                    $recorded = $totals;
                });

            StorageSnapshotHelper::bootstrapSnapshot($collector, $db, [$root]);

            $this->assertIsArray($recorded);
            $this->assertGreaterThanOrEqual(self::SEEDED_BYTES, $recorded['movie']['bytes']);
            $this->assertSame(4, $recorded['movie']['count']);
        } finally {
            $this->removeTempTree($root);
        }
    }

    /**
     * The acceptance contract: when a du leg fails the FPM bootstrap must skip
     * recording entirely — partial totals, once stored, are indistinguishable
     * from a genuinely emptier vault.
     */
    public function test_bootstrap_snapshot_skips_recording_when_a_du_leg_fails(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root bypasses DAC: an unreadable-directory du failure cannot be produced.');
        }

        $root = $this->makeTempVault();
        $secret = $root . '/tv/secret';
        $this->assertTrue(mkdir($secret));
        $this->assertTrue(chmod($secret, 0000));
        try {
            $collector = $this->createMock(StatsCollector::class);
            $collector->expects($this->never())->method('recordStorageSnapshots');
            $collector->expects($this->never())->method('recordStorageSnapshot');

            StorageSnapshotHelper::bootstrapSnapshot($collector, $this->dbReturningTypeCounts([]), [$root]);
        } finally {
            chmod($secret, 0700);
            $this->removeTempTree($root);
        }
    }

    /**
     * A temp "vault root" holding two mapped folders: movies/ with a seeded
     * file (healthy measurable leg) and an empty tv/ (healthy zero-content
     * leg). Tests poison subdirectories themselves when they need a failure.
     */
    private function makeTempVault(): string
    {
        $root = sys_get_temp_dir() . '/storage-snapshot-' . bin2hex(random_bytes(6));
        $this->assertTrue(mkdir($root . '/movies', 0700, true));
        $this->assertNotFalse(
            file_put_contents($root . '/movies/medium.mkv', str_repeat('x', self::SEEDED_BYTES))
        );
        $this->assertTrue(mkdir($root . '/tv', 0700, true));

        return $root;
    }

    private function removeTempTree(string $root): void
    {
        if (!is_dir($root)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $node) {
            if ($node->isDir()) {
                @chmod($node->getPathname(), 0700);
                @rmdir($node->getPathname());
            } else {
                @unlink($node->getPathname());
            }
        }
        @rmdir($root);
    }
}
