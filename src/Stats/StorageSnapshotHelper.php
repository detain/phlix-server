<?php

/**
 * Phlix media server component: Stats.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Stats;

use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Common\Process\Bounded;
use Phlix\Common\Process\BoundedResult;
use Phlix\Common\Util\RowMap;
use Workerman\MySQL\Connection;

/**
 * Helper for bootstrapping storage snapshots from PHP-FPM context.
 *
 * When the Workerman daemon is running, storage snapshots are recorded
 * periodically via Application::startStorageSnapshotTimer(). When served
 * via PHP-FPM (e.g., admin dashboard), this helper provides a one-time
 * snapshot so the dashboard has data even without the daemon.
 *
 * Both paths share {@see collectBuckets()} so the folder map, the vault scan
 * and — critically — the {@see TYPE_TO_BUCKET} fold exist exactly once.
 *
 * @internal Phlix-internal helper for admin dashboard bootstrap.
 *
 * @package Phlix\Stats
 * @since 1.8
 */
final class StorageSnapshotHelper
{
    /**
     * The `stats_storage.media_type` ENUM (migration 019 → 086), i.e. the
     * coarse buckets a snapshot may be recorded under.
     *
     * @var list<string>
     */
    public const BUCKETS = ['movie', 'series', 'music', 'photo', 'book'];

    /**
     * Zeroed starting totals, one entry per {@see BUCKETS} member, so a bucket
     * with no rows is still recorded as an explicit zero rather than vanishing
     * from the dashboard.
     *
     * Spelled out as a literal (rather than built from {@see BUCKETS} in a
     * loop) so the array shape stays statically inferable at PHPStan level 9.
     * `testCollectBucketsAlwaysReturnsEveryBucketEvenWithNoRows` asserts the
     * two constants cannot drift apart.
     *
     * @var array<string, array{count: int, bytes: int}>
     */
    private const EMPTY_BUCKETS = [
        'movie' => ['count' => 0, 'bytes' => 0],
        'series' => ['count' => 0, 'bytes' => 0],
        'music' => ['count' => 0, 'bytes' => 0],
        'photo' => ['count' => 0, 'bytes' => 0],
        'book' => ['count' => 0, 'bytes' => 0],
    ];

    /**
     * EXHAUSTIVE fold of the `media_items.type` ENUM onto {@see BUCKETS}.
     *
     * Every member of {@see \Phlix\Media\MediaItemType::ALL} MUST appear here as
     * a key. A type missing from this map is dropped from the snapshot entirely
     * — here silently, since the row simply never reaches a bucket, and with an
     * `error` log line in
     * {@see \Phlix\Stats\StatsCollector::recordStorageSnapshots()} — which is
     * exactly how `track` (the type the music scanner actually writes, see
     * {@see \Phlix\Media\Library\AudioScanner}) came to be excluded from the
     * Music totals, and how `book`/`audiobook` were excluded from everything.
     *
     * The key set is pinned against `MediaItemType::ALL` by
     * {@see \Phlix\Tests\Unit\Media\MediaItemTypeDriftTest}, which also reads the
     * real ENUMs out of the migration SQL — so adding a 14th member without
     * giving it a bucket here is a red test, not a silent under-report.
     *
     * The fold is IDEMPOTENT: every bucket maps to itself, so it is safe to apply
     * to an already-folded value. {@see \Phlix\Stats\StatsCollector::recordStorageSnapshot()}
     * relies on that when it normalises whatever a caller hands it.
     *
     * @var array<string, string>
     */
    public const TYPE_TO_BUCKET = [
        // Video content.
        'movie' => 'movie',
        'video' => 'movie',
        // Series hierarchy — containers and leaves all count as series content.
        'series' => 'series',
        'season' => 'series',
        'episode' => 'series',
        // Music hierarchy. `track` is the scanner's real per-file type;
        // `music`/`album`/`artist` are containers, `audio` the generic leaf.
        'music' => 'music',
        'album' => 'music',
        'artist' => 'music',
        'audio' => 'music',
        'track' => 'music',
        // Stills.
        'photo' => 'photo',
        // Book shelf. `audiobook` is book content that happens to be
        // audio-encoded, so it is shelved with books rather than music.
        'book' => 'book',
        'audiobook' => 'book',
    ];

    /**
     * Map of top-level vault folder name to the bucket its bytes belong to.
     *
     * @var array<string, string>
     */
    private const FOLDER_TO_BUCKET = [
        'anime' => 'movie',
        'movies' => 'movie',
        'tv' => 'series',
        'music' => 'music',
    ];

    /**
     * Filesystem roots scanned for real on-disk sizes.
     *
     * @var list<string>
     */
    private const VAULT_ROOTS = ['/vault1', '/vault2'];

    /**
     * How old the newest `stats_storage` row may be before
     * {@see bootstrapSnapshot()} records a fresh one.
     *
     * Deliberately the same 6 hours as `Application::STORAGE_SNAPSHOT_INTERVAL`
     * (private there, so it cannot be referenced): the FPM fallback should refresh
     * at the daemon's cadence, not on every request.
     */
    private const SNAPSHOT_MAX_AGE_SECONDS = 21600;

    /**
     * Hard ceiling for one filesystem `du` leg before the bounded spawn
     * (SIGTERM → grace → SIGKILL ladder) ends it.
     *
     * The historical leg was an unbounded blocking shell command: a `du` stuck
     * on a dead NFS/SMB vault mount pinned the worker forever. 30 s per mapped
     * folder bounds such an incident: a healthy multi-terabyte scan still
     * completes inside the window, and the worst case (two vault roots × four
     * mapped folders) is paid only when a snapshot is actually taken — the FPM
     * fallback is rate-limited by {@see SNAPSHOT_MAX_AGE_SECONDS} (one refresh
     * per 6 h) and the daemon timer records at the same cadence.
     *
     * (finding phlix-server-metadata-040)
     */
    private const DU_TIMEOUT_SECONDS = 30;

    /**
     * Build the per-bucket item counts and byte totals for one snapshot.
     *
     * Byte totals come from the filesystem (the `file_size` field in
     * `media_items.metadata_json` is never populated); item counts come from
     * the database so they reflect what is actually indexed.
     *
     * A `du` leg that fails — stalled past the deadline, exited non-zero, or
     * printed anything not parseable to an integer — contributes NO bytes and
     * raises the {@see $scanFailed} out-flag, and logs its own warning. The
     * historical shape (an unbounded, failure-silencing shell leg whose errors
     * collapsed to a silent zero) is finding phlix-server-metadata-040; the
     * flag exists so callers that store totals as fact can refuse a partial
     * scan instead of recording the undercount.
     *
     * @param Connection     $db         Live MySQL connection
     * @param bool|null      $scanFailed Out: true when at least one `du` leg
     *                                   failed, so a caller that records the
     *                                   result should skip the snapshot
     *                                   (see {@see bootstrapSnapshot()}).
     * @param list<string>|null $vaultRoots Roots to scan; null = {@see VAULT_ROOTS}.
     *                                   Production callers pass nothing — the
     *                                   override exists so the failure/skip
     *                                   plumbing is testable without a real
     *                                   /vault mount.
     *
     * @return array<string, array{count: int, bytes: int}> Totals keyed by
     *         bucket, always containing every {@see BUCKETS} member
     *
     * @since 1.8
     */
    public static function collectBuckets(
        Connection $db,
        ?bool &$scanFailed = null,
        ?array $vaultRoots = null
    ): array {
        $buckets = self::EMPTY_BUCKETS;

        // Scan filesystem for actual storage sizes.
        $bytesByBucket = self::scanBucketBytes($vaultRoots ?? self::VAULT_ROOTS, $scanFailed);
        foreach ($bytesByBucket as $bucket => $bytes) {
            if (!isset($buckets[$bucket])) {
                continue;
            }
            $buckets[$bucket]['bytes'] += $bytes;
        }

        // Get item counts from database.
        /** @var array<array<string, mixed>> $rows */
        $rows = $db->query(
            "SELECT type, COUNT(*) AS item_count
             FROM media_items
             GROUP BY type"
        );

        foreach ($rows as $row) {
            // E-09 cohort 5a: RowMap fold (defaults transcribed verbatim).
            // Pinned by the legacy-oracle vectors in
            // tests/Unit/Stats/StorageSnapshotHelperTest.php.
            $type = RowMap::str($row, 'type', '');
            // TYPE_TO_BUCKET covers the whole column ENUM, so a miss here means
            // the ENUM grew without this map being updated.
            $bucket = self::TYPE_TO_BUCKET[$type] ?? null;
            if ($bucket === null) {
                continue;
            }
            $count = RowMap::intFromNumeric($row, 'item_count', 0);
            $buckets[$bucket]['count'] += $count;
        }

        return $buckets;
    }

    /**
     * Filesystem leg of {@see collectBuckets()}: per-bucket byte totals from a
     * bounded `du -sb` over every mapped folder found under $vaultRoots.
     *
     * Only measured buckets appear in the result — a folder whose leg failed
     * is absent rather than present with zero bytes, so the map itself never
     * disguises a failure as an empty vault.
     *
     * Out: $scanFailed — set to true when any leg failed; see
     *      {@see duDirectoryBytes()}.
     *
     * @param list<string> $vaultRoots
     *
     * @return array<string, int> Apparent byte totals keyed by bucket
     *
     * @since 1.9
     */
    private static function scanBucketBytes(array $vaultRoots, ?bool &$scanFailed = null): array
    {
        $bytesByBucket = [];

        foreach ($vaultRoots as $vaultRoot) {
            if (!is_dir($vaultRoot)) {
                continue;
            }

            $entries = @scandir($vaultRoot) ?: [];
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $bucket = self::FOLDER_TO_BUCKET[$entry] ?? null;
                if ($bucket === null) {
                    continue;
                }
                $dirPath = $vaultRoot . '/' . $entry;
                if (!is_dir($dirPath)) {
                    continue;
                }
                // du -sb: apparent size in bytes (follows symlinks), run under
                // a deadline so a stuck mount cannot pin this worker.
                $bytes = self::duDirectoryBytes($dirPath);
                if ($bytes === null) {
                    if ($scanFailed !== null) {
                        $scanFailed = true;
                    }
                    continue;
                }
                $bytesByBucket[$bucket] = ($bytesByBucket[$bucket] ?? 0) + $bytes;
            }
        }

        return $bytesByBucket;
    }

    /**
     * One bounded `du -sb` leg: apparent size of $dirPath in bytes, or null
     * when the leg did not produce a trustworthy number.
     *
     * Replaces the historical unbounded shell leg (finding
     * phlix-server-metadata-040), which had two compounding faults: a `du`
     * stuck on a dead NFS/SMB mount pinned the worker forever, and its failure
     * modes (error suppression, an integer cast of null/false) collapsed into
     * a silent zero-byte contribution recorded as fact. Now the child runs
     * through {@see Bounded::run()} under a {@see DU_TIMEOUT_SECONDS} deadline
     * with the SIGTERM→grace→SIGKILL ladder, is spawned as a raw argv list (no
     * shell re-parses the path, so no quoting surface remains), and every
     * failure path is logged and reported as null by
     * {@see duBytesFromResult()}.
     *
     * @param string $dirPath Directory to measure; the caller has already
     *                        is_dir()-checked it.
     *
     * @return int|null Measured apparent bytes, or null when this leg failed
     *
     * @since 1.9
     */
    private static function duDirectoryBytes(string $dirPath): ?int
    {
        $result = Bounded::run(['du', '-sb', $dirPath], null, self::DU_TIMEOUT_SECONDS);

        return self::duBytesFromResult($result, $dirPath);
    }

    /**
     * Classify one bounded `du` leg: parse-before-cast failure honesty.
     *
     * A leg contributes bytes only when the spawn happened, the deadline did
     * not fire, the child exited 0, AND stdout starts with the integer line
     * `du -sb` prints (`<bytes>\t<path>`). Anything else is a FAILURE — logged
     * with context and reported as null — never a zero: casting empty stdout,
     * error text, or a truncated line to int would record an undercount as
     * fact, the exact defect this method exists to kill. A literal "0" line
     * from a scan that genuinely measured zero stays a legitimate zero.
     *
     * @param BoundedResult|null $result  Spawn outcome (null = the child never started)
     * @param string             $dirPath Measured directory, for log context
     *
     * @return int|null Trustworthy byte count, or null when the leg failed
     *
     * @since 1.9
     */
    private static function duBytesFromResult(?BoundedResult $result, string $dirPath): ?int
    {
        $logger = LoggerFactory::get(LogChannels::APPLICATION);

        if ($result === null) {
            $logger->warning('Storage snapshot du leg failed to spawn', ['dir' => $dirPath]);
            return null;
        }

        if ($result->timedOut) {
            $logger->warning('Storage snapshot du leg timed out', [
                'dir' => $dirPath,
                'timeout_seconds' => self::DU_TIMEOUT_SECONDS,
            ]);
            return null;
        }

        if ($result->exitCode !== 0) {
            $logger->warning('Storage snapshot du leg exited non-zero', [
                'dir' => $dirPath,
                'exit_code' => $result->exitCode,
                'stderr' => $result->stderr,
            ]);
            return null;
        }

        $matches = [];
        if (preg_match('/^(\d+)\t/', $result->stdout, $matches) !== 1) {
            $logger->warning('Storage snapshot du leg produced non-numeric output', [
                'dir' => $dirPath,
                'output_prefix' => substr($result->stdout, 0, 120),
            ]);
            return null;
        }

        return (int) $matches[1];
    }

    /**
     * Record one storage snapshot if data is stale or missing.
     *
     * This is a one-time bootstrap for the PHP-FPM context it was built for. It scans the
     * filesystem at /vault1 and /vault2 to get real storage sizes and
     * queries the database for item counts, then records a snapshot.
     *
     * ## The staleness check (S102 review r1, MED-2)
     *
     * "If data is stale or missing" was the documented contract but was never
     * implemented — `public/index.php:111` called this on EVERY request (that file was
     * deleted by S171 as the unserved CGI front controller; the staleness guard below
     * stands on its own), so every
     * PHP-FPM request re-ran `du -sb` over both vault roots and wrote another five
     * rows. That was survivable while `DashboardService::getStorageSummary()`
     * ASSIGNED each bucket's bytes (a duplicate run in the same second overwrote
     * itself with an identical value), but the summary now SUMS colliding rows —
     * which it must, to stop a folded bucket losing bytes — so two runs inside one
     * `recorded_at` second would double the dashboard's totals. Honouring the
     * documented contract is therefore part of that fix, not an extra: one
     * snapshot per {@see SNAPSHOT_MAX_AGE_SECONDS}, matching the daemon's own
     * cadence.
     *
     * The race between two concurrent requests that both observed stale data was
     * closed in S114: migration 105 added the UNIQUE key on
     * `(recorded_at, media_type, library_id)` and the snapshot write became an
     * accumulating upsert, so the second writer folds into the first writer's row
     * instead of duplicating it. The dashboard totals for such a pair are what the
     * S102 reader already computed from two rows — one row now, same bytes.
     *
     * A scan whose `du` legs failed is NOT recorded: once stored, partial byte
     * totals are indistinguishable from a genuinely emptier vault, so the
     * honest move is to skip this refresh and let the next one try again —
     * every failed leg has already logged its own warning, and the skip is
     * logged too (finding phlix-server-metadata-040).
     *
     * @param StatsCollector  $collector  Collector to write through
     * @param Connection      $db         Live MySQL connection
     * @param list<string>|null $vaultRoots Roots to scan; null = {@see VAULT_ROOTS}.
     *                                    Production callers pass nothing; the
     *                                    override exists so the skip-on-failure
     *                                    leg is testable without a real /vault
     *                                    mount (see {@see collectBuckets()}).
     *
     * @return void
     *
     * @since 1.8
     */
    public static function bootstrapSnapshot(
        StatsCollector $collector,
        Connection $db,
        ?array $vaultRoots = null
    ): void {
        if (!self::snapshotIsStale($db)) {
            return;
        }

        $scanFailed = false;
        $buckets = self::collectBuckets($db, $scanFailed, $vaultRoots);

        if ($scanFailed) {
            LoggerFactory::get(LogChannels::APPLICATION)->warning(
                'Storage snapshot skipped: a du leg failed; refusing to record partial totals as fact'
            );
            return;
        }

        // One batch call, so several raw types folding onto the same bucket become
        // ONE summed row instead of several rows sharing a `recorded_at` second.
        $collector->recordStorageSnapshots($buckets);
    }

    /**
     * Is the newest `stats_storage` row missing or older than
     * {@see SNAPSHOT_MAX_AGE_SECONDS}?
     *
     * Fails OPEN (returns true) on any unexpected result shape: recording a
     * possibly-redundant snapshot is much cheaper than a dashboard that is
     * permanently empty because a read went sideways.
     *
     * That promise includes a newest row dated in the FUTURE (S102 review r2,
     * LOW-5). `TIMESTAMPDIFF(SECOND, MAX(recorded_at), NOW())` goes NEGATIVE when
     * the clock has stepped backwards since a write, or when one stray row carries a
     * future date, and a plain `>=` then reads that row as "fresh" — forever, so
     * this fallback would never refresh again (measured: one row dated +1 day →
     * `bootstrapSnapshot()` wrote nothing at all). The age is therefore compared by
     * ABSOLUTE distance: a row far from now in either direction is stale, which
     * fails open exactly as documented, while the seconds of jitter a clock
     * adjustment can leave behind stay inside the window.
     *
     * @param Connection $db Live MySQL connection
     *
     * @return bool True when a fresh snapshot should be recorded
     *
     * @since 1.9
     */
    private static function snapshotIsStale(Connection $db): bool
    {
        /** @var mixed $rows */
        $rows = $db->query(
            'SELECT MAX(recorded_at) AS newest,
                    TIMESTAMPDIFF(SECOND, MAX(recorded_at), NOW()) AS age_seconds
             FROM stats_storage'
        );

        if (!is_array($rows) || !isset($rows[0]) || !is_array($rows[0])) {
            return true;
        }

        /** @var array<string, mixed> $row */
        $row = $rows[0];
        if (($row['newest'] ?? null) === null) {
            return true;
        }

        $age = $row['age_seconds'] ?? null;

        return !is_numeric($age) || abs((int) $age) >= self::SNAPSHOT_MAX_AGE_SECONDS;
    }
}
