<?php

/**
 * Phlix media server component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Integration\Auth;

use Phlix\Auth\DbLoginRateLimitStore;
use Phlix\Auth\RateLimitException;
use Phlix\Tests\Support\Database\RequiresRealDatabase;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

/**
 * S-auth-19 — real-MySQL semantics suite for the login throttle
 * (finding phlix-server-auth-014: every statement in
 * {@see DbLoginRateLimitStore} was mocked-only until this file; the
 * login_rate_limit tables appeared in NO integration test).
 *
 * ## Why real MySQL is the only venue (S345 rule 2 — the real artefact)
 *
 * The properties proven below are server behaviour, not PHP behaviour: the
 * `ON DUPLICATE KEY UPDATE` collapse of five failures into one row at
 * attempts=5, the `reset_at = IF(reset_at <= ?, ?, reset_at)` clamp that
 * keeps a tripped window from sliding, the expired-window DELETE that
 * check() fires lazily, the LIMIT-bounded retention sweep actually deleting
 * at most one batch, and — the point of migration 132 — PK equality of the
 * throttle keys being BYTE-exact under utf8mb4_bin, which no mock double
 * can model because mocks have no collation.
 *
 * ## Proof branches
 *
 *   | scenario                              | outcome                     |
 *   |---------------------------------------|-----------------------------|
 *   | 5 failures, budget 5                  | one row at attempts=5       |
 *   | 6th check                             | throws with stored reset_at |
 *   | window backdated, check               | allowed AND row GONE        |
 *   | both windows tripped                  | IP exception wins (074 lad- |
 *   |                                       |  der precedence, real rows) |
 *   | account tripped, fresh IP             | still blocked (SH-017)      |
 *   | account expired, fresh IP             | allowed again               |
 *   | 130 expired rows, one sweep pass      | exactly 100 deleted         |
 *   | 'Alice<id>' vs 'alice<id>'            | two distinct budgets (bin)  |
 *
 * SAFETY: runs against the shared `phlix_test` database like every sibling
 * auth integration test. Both tables are self-healed with the verbatim
 * migration 074/126 CREATEs in their POST-132 shape (key columns
 * utf8mb4_bin), stale boxes get the same guarded ALTER migration 132 runs,
 * every row is minted under the per-run 203.0.113.x TEST-NET / auth19-
 * namespaces, and tearDown deletes exactly the tracked keys — never a
 * broader sweep.
 */
final class DbLoginRateLimitStoreRealDbTest extends TestCase
{
    use RequiresRealDatabase;

    /**
     * migrations/074 + 132 shape — ip restated with the bin collation
     * column-level, table default stays unicode_ci exactly as migrated.
     * Do not "improve"; this mirrors what CI's migrated database carries.
     */
    private const IP_SCHEMA_SQL = 'CREATE TABLE IF NOT EXISTS login_rate_limit ('
        . ' ip VARCHAR(45) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin PRIMARY KEY,'
        . ' attempts INT UNSIGNED NOT NULL DEFAULT 0,'
        . ' reset_at INT UNSIGNED NOT NULL,'
        . ' created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,'
        . ' INDEX idx_reset_at (reset_at)'
        . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    /** migrations/126 + 132 shape (see IP_SCHEMA_SQL note). */
    private const ACCOUNT_SCHEMA_SQL = 'CREATE TABLE IF NOT EXISTS login_rate_limit_account ('
        . ' identifier VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin PRIMARY KEY,'
        . ' attempts INT UNSIGNED NOT NULL DEFAULT 0,'
        . ' reset_at INT UNSIGNED NOT NULL,'
        . ' created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,'
        . ' INDEX idx_reset_at (reset_at)'
        . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    /** Pin to DbLoginRateLimitStore::CLEANUP_BATCH_SIZE (private const). */
    private const SWEEP_BATCH_SIZE = 100;

    private ?Connection $db = null;

    private string $runId = '';

    private int $ipBase = 1;

    private int $ipSeq = 0;

    /** @var list<string> IPs this test minted — the exact tearDown scope. */
    private array $ips = [];

    /** @var list<string> identifiers this test minted — ditto. */
    private array $identifiers = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->db = $this->requireRealDatabase('skipping the S-auth-19 login-throttle proof. Runs in CI.');

        $this->runId = bin2hex(random_bytes(6));
        $this->ipBase = random_int(1, 120);

        $this->healLegacyThrottleSchema();
        $this->db->query(self::IP_SCHEMA_SQL);
        $this->db->query(self::ACCOUNT_SCHEMA_SQL);
        $this->ensureBinCollation();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $db = $this->db;
        if ($db !== null) {
            foreach ($this->ips as $ip) {
                $db->query('DELETE FROM login_rate_limit WHERE ip = ?', [$ip]);
            }
            foreach ($this->identifiers as $identifier) {
                $db->query('DELETE FROM login_rate_limit_account WHERE identifier = ?', [$identifier]);
            }
        }
        $this->ips = [];
        $this->identifiers = [];
        $this->db = null;
        parent::tearDown();
    }

    /**
     * auth-014 leg 1 (trip): five failures collapse into ONE server row via
     * the ODKU upsert, the IF() clamp fixes reset_at at the first charge,
     * and the sixth check throws carrying the row's own stored window end.
     */
    public function testFiveFailuresTripOneServerRowAndCheckThrowsWithTheStoredReset(): void
    {
        $db = $this->db;
        $this->assertNotNull($db);

        $ip = $this->mintIp();
        $acct = $this->mintIdentifier('trip');
        $store = new DbLoginRateLimitStore($db);

        for ($i = 1; $i <= 4; $i++) {
            $store->recordFailedAttempt($ip, $acct);
            $this->assertTrue($store->check($ip, 5, $acct), "failure {$i} of 5 must stay within budget");
        }
        $store->recordFailedAttempt($ip, $acct);

        $ipRows = $db->query('SELECT attempts, reset_at FROM login_rate_limit WHERE ip = ?', [$ip]);
        $this->assertIsArray($ipRows);
        $this->assertCount(1, $ipRows, 'five charges must collapse into one row, not five');
        $this->assertSame(5, (int) $ipRows[0]['attempts']);
        $reset = (int) $ipRows[0]['reset_at'];
        $this->assertGreaterThanOrEqual(time() + 890, $reset, 'the window opened ~now');
        $this->assertLessThanOrEqual(time() + 900, $reset, 'the IF() clamp must not slide the window on refill');

        $acctRows = $db->query(
            'SELECT attempts FROM login_rate_limit_account WHERE identifier = ?',
            [$acct]
        );
        $this->assertIsArray($acctRows);
        $this->assertCount(1, $acctRows);
        $this->assertSame(5, (int) $acctRows[0]['attempts'], 'SH-017: the failure charged BOTH windows');

        try {
            $store->check($ip, 5, $acct);
            $this->fail('the sixth attempt against a tripped budget must throw');
        } catch (RateLimitException $e) {
            $this->assertSame(
                $reset,
                $e->resetAt,
                'the exception carries the stored window end, not a re-computed one'
            );
            $this->assertSame(0, $e->remaining);
            $this->assertGreaterThanOrEqual(880, $e->retryAfterSeconds());
        }

        $survivors = $db->query('SELECT ip FROM login_rate_limit WHERE ip = ?', [$ip]);
        $this->assertIsArray($survivors);
        $this->assertCount(1, $survivors, 'a tripped (NOT expired) window must survive check() untouched');
    }

    /**
     * auth-014 leg 2 (expire-window recovery): once reset_at has passed,
     * check() allows the attempt AND lazily deletes the row — on both
     * window tables, with real server-side row counts.
     */
    public function testExpiredWindowsAllowAgainAndAreLazyDeletedOnSight(): void
    {
        $db = $this->db;
        $this->assertNotNull($db);

        $ip = $this->mintIp();
        $acct = $this->mintIdentifier('expire');
        $store = new DbLoginRateLimitStore($db);
        for ($i = 0; $i < 5; $i++) {
            $store->recordFailedAttempt($ip, $acct);
        }

        $past = time() - 10;
        $db->query('UPDATE login_rate_limit SET reset_at = ? WHERE ip = ?', [$past, $ip]);
        $db->query('UPDATE login_rate_limit_account SET reset_at = ? WHERE identifier = ?', [$past, $acct]);

        $this->assertTrue($store->check($ip, 5, $acct), 'an expired window must release the budget');

        $this->assertSame(
            0,
            $this->countRows('SELECT COUNT(*) AS c FROM login_rate_limit WHERE ip = ?', [$ip]),
            'check() must delete the expired IP window it walked past'
        );
        $this->assertSame(
            0,
            $this->countRows('SELECT COUNT(*) AS c FROM login_rate_limit_account WHERE identifier = ?', [$acct]),
            '...and the expired account window too'
        );
    }

    /**
     * auth-014 leg 3 (ladder order): with BOTH windows tripped on real rows,
     * check() raises the IP window's exception first — the precedence
     * migration 074 established and SH-017 deliberately did not reorder.
     * The account row keeps its own (earlier) reset, proving each window
     * carries its own state.
     */
    public function testBothWindowsTrippedTheIpWindowSpeaksFirstOnRealRows(): void
    {
        $db = $this->db;
        $this->assertNotNull($db);

        $ip = $this->mintIp();
        $acct = $this->mintIdentifier('ladder');
        $ipReset = time() + 600;
        $acctReset = time() + 120;

        $db->query(
            'INSERT INTO login_rate_limit (ip, attempts, reset_at) VALUES (?, 5, ?)',
            [$ip, $ipReset]
        );
        $db->query(
            'INSERT INTO login_rate_limit_account (identifier, attempts, reset_at) VALUES (?, 5, ?)',
            [$acct, $acctReset]
        );

        $store = new DbLoginRateLimitStore($db);
        try {
            $store->check($ip, 5, $acct);
            $this->fail('both windows are tripped; check() must throw');
        } catch (RateLimitException $e) {
            $this->assertSame(
                $ipReset,
                $e->resetAt,
                'the IP window is evaluated FIRST even when the account window would trip moments later'
            );
        }

        // Cleared under a fresh IP, the SAME account throws carrying its OWN
        // reset — precedence is per-window, values never bleed across.
        $freshIp = $this->mintIp();
        try {
            $store->check($freshIp, 5, $acct);
            $this->fail('the account window is still tripped');
        } catch (RateLimitException $e) {
            $this->assertSame($acctReset, $e->resetAt);
        }

        $this->assertSame(1, $this->countRows('SELECT COUNT(*) AS c FROM login_rate_limit WHERE ip = ?', [$ip]));
        $this->assertSame(
            1,
            $this->countRows('SELECT COUNT(*) AS c FROM login_rate_limit_account WHERE identifier = ?', [$acct]),
            'two refusals must not disturb live windows'
        );
    }

    /**
     * auth-014 leg 4 (fresh-IP recovery): a tripped ACCOUNT budget follows
     * the user onto a brand-new IP (SH-017's flood-immune design), while a
     * null account key stays IP-only; once the account window expires the
     * fresh IP is allowed again.
     */
    public function testTrippedAccountFollowsTheUserToAFreshIpUntilItExpires(): void
    {
        $db = $this->db;
        $this->assertNotNull($db);

        $ipA = $this->mintIp();
        $ipB = $this->mintIp();
        $acct = $this->mintIdentifier('follow');
        $store = new DbLoginRateLimitStore($db);
        for ($i = 0; $i < 5; $i++) {
            $store->recordFailedAttempt($ipA, $acct);
        }

        try {
            $store->check($ipB, 5, $acct);
            $this->fail('a fresh IP must NOT dodge the per-account budget');
        } catch (RateLimitException $e) {
            $this->assertGreaterThan(time(), $e->resetAt);
        }

        $this->assertTrue(
            $store->check($ipB, 5, null),
            'without an account key the check is IP-only and the fresh IP is clean'
        );

        $db->query(
            'UPDATE login_rate_limit_account SET reset_at = ? WHERE identifier = ?',
            [time() - 10, $acct]
        );
        $this->assertTrue($store->check($ipB, 5, $acct), 'after the account window expires the fresh IP recovers');
        $this->assertSame(
            0,
            $this->countRows('SELECT COUNT(*) AS c FROM login_rate_limit_account WHERE identifier = ?', [$acct])
        );

        $freshAcct = $this->mintIdentifier('follow-fresh');
        $this->assertTrue($store->check($this->mintIp(), 5, $freshAcct), 'a fully fresh pair is uncharged');
    }

    /**
     * auth-014 leg 5 (bounded cleanup): seed 130 expired account rows; one
     * sweep pass deletes EXACTLY the batch limit (100), never more; the
     * live charge that triggered it survives (future reset_at); a second
     * pass from a fresh instance finishes the backlog — the per-instance
     * throttle stamp from auth-021 gates WHEN a sweep runs, never how much.
     */
    public function testTheSweepDeletesAtMostOneBatchOfExpiredRowsPerPass(): void
    {
        $db = $this->db;
        $this->assertNotNull($db);

        $now = time();
        for ($i = 1; $i <= 130; $i++) {
            $identifier = 'auth19-sweep-' . $this->runId . '-' . $i;
            $this->identifiers[] = $identifier;
            $db->query(
                'INSERT INTO login_rate_limit_account (identifier, attempts, reset_at) VALUES (?, 1, ?)',
                [$identifier, $now - 5]
            );
        }

        $before = $this->expiredAccountRows();
        $this->assertGreaterThanOrEqual(130, $before);

        $liveIp = $this->mintIp();
        $liveAcct = $this->mintIdentifier('sweep-live');
        $first = new DbLoginRateLimitStore($db);
        $first->recordFailedAttempt($liveIp, $liveAcct);

        $afterFirst = $this->expiredAccountRows();
        $this->assertSame(
            self::SWEEP_BATCH_SIZE,
            $before - $afterFirst,
            'one pass deletes at most CLEANUP_BATCH_SIZE even with 130+ expired rows due'
        );

        $this->assertSame(
            1,
            $this->countRows('SELECT COUNT(*) AS c FROM login_rate_limit_account WHERE identifier = ?', [$liveAcct]),
            'the just-charged (future) row must survive its own sweep'
        );

        $second = new DbLoginRateLimitStore($db);
        $second->recordFailedAttempt($this->mintIp(), $this->mintIdentifier('sweep-live2'));

        $afterSecond = $this->expiredAccountRows();
        $this->assertSame(max(0, $before - 2 * self::SWEEP_BATCH_SIZE), $afterSecond);
    }

    /**
     * auth-040 leg (case-exact budgets): under the shipped utf8mb4_unicode_ci
     * PKs, 'Alice…' and 'alice…' MERGE into one lockout budget — one user
     * mistyping their case burns another's attempts (cross-account lockout).
     * Migration 132 converts both throttle key columns to utf8mb4_bin; this
     * leg asserts the collation landed on the live server and that the two
     * case variants keep TWO independent budgets, exactly as the acceptance
     * criterion names it.
     */
    public function testCaseVariantIdentifiersHoldIndependentBudgetsUnderBinCollation(): void
    {
        $db = $this->db;
        $this->assertNotNull($db);

        $throttleKeys = [
            ['login_rate_limit', 'ip'],
            ['login_rate_limit_account', 'identifier'],
        ];
        foreach ($throttleKeys as [$table, $column]) {
            $rows = $db->query(
                'SELECT COLLATION_NAME FROM INFORMATION_SCHEMA.COLUMNS'
                . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                [$table, $column]
            );
            $this->assertIsArray($rows);
            $this->assertSame(
                'utf8mb4_bin',
                (string) ($rows[0]['COLLATION_NAME'] ?? ''),
                "throttle key {$table}.{$column} must be byte-exact (migration 132)"
            );
        }

        $acctUpper = 'Alice' . $this->runId;
        $acctLower = 'alice' . $this->runId;
        $this->identifiers[] = $acctUpper;
        $this->identifiers[] = $acctLower;

        $store = new DbLoginRateLimitStore($db);
        for ($i = 0; $i < 3; $i++) {
            $store->recordFailedAttempt($this->mintIp(), $acctUpper);
        }
        $store->recordFailedAttempt($this->mintIp(), $acctLower);

        $upper = $db->query('SELECT attempts FROM login_rate_limit_account WHERE identifier = ?', [$acctUpper]);
        $lower = $db->query('SELECT attempts FROM login_rate_limit_account WHERE identifier = ?', [$acctLower]);
        $this->assertIsArray($upper);
        $this->assertIsArray($lower);
        $this->assertCount(1, $upper, "'Alice…' kept its OWN row");
        $this->assertCount(1, $lower, "'alice…' did not collide into it");
        $this->assertSame(3, (int) $upper[0]['attempts']);
        $this->assertSame(
            1,
            (int) $lower[0]['attempts'],
            'under the old unicode_ci PK this row would not exist — all 4 strikes merged onto one budget'
        );

        $probeIp = $this->mintIp();
        $this->assertTrue($store->check($probeIp, 3, $acctLower), '1 of 3 on the lowercase budget is allowed');
        try {
            $store->check($probeIp, 3, $acctUpper);
            $this->fail('3 of 3 on the uppercase budget must be exhausted');
        } catch (RateLimitException $e) {
            $this->assertSame(0, $e->remaining);
        }
    }

    /**
     * Self-heal a stale scratch database: phlix_test can carry a pre-074
     * `login_rate_limit` whose key column is an obsolete `rate_key` scaffold
     * name. CREATE TABLE IF NOT EXISTS would leave such a table untouched
     * and every store statement would then fail with a 1054. The throttle
     * tables are disposable scratch state owned solely by this suite
     * (auth-014's very finding is that no other integration file references
     * them — re-confirmed by grep at lane time), so drop-and-recreate to the
     * shipped 074+126+132 shape is the correct lane-scoped repair. A table
     * that already carries its key column is kept exactly as found.
     */
    private function healLegacyThrottleSchema(): void
    {
        $db = $this->db;
        $this->assertNotNull($db);

        $shapes = [
            ['login_rate_limit', 'ip'],
            ['login_rate_limit_account', 'identifier'],
        ];
        foreach ($shapes as [$table, $keyColumn]) {
            $exists = $this->countRows(
                'SELECT COUNT(*) AS c FROM INFORMATION_SCHEMA.TABLES'
                . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                [$table]
            );
            if ($exists === 0) {
                continue;
            }
            $hasKey = $this->countRows(
                'SELECT COUNT(*) AS c FROM INFORMATION_SCHEMA.COLUMNS'
                . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                [$table, $keyColumn]
            );
            if ($hasKey === 0) {
                $db->query('DROP TABLE `' . $table . '`');
            }
        }
    }

    /**
     * Same guarded ALTERs migration 132 runs, for boxes whose phlix_test
     * predates it (the CREATEs above already land the final shape on a
     * fresh table; on a CI-migrated table this is a no-op probe).
     */
    private function ensureBinCollation(): void
    {
        $db = $this->db;
        $this->assertNotNull($db);

        $legs = [
            [
                'login_rate_limit',
                'ip',
                'ALTER TABLE login_rate_limit MODIFY ip VARCHAR(45)'
                . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL',
            ],
            [
                'login_rate_limit_account',
                'identifier',
                'ALTER TABLE login_rate_limit_account MODIFY identifier VARCHAR(255)'
                . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL',
            ],
        ];
        foreach ($legs as [$table, $column, $alter]) {
            $rows = $db->query(
                'SELECT COLLATION_NAME FROM INFORMATION_SCHEMA.COLUMNS'
                . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                [$table, $column]
            );
            $this->assertIsArray($rows);
            if ((string) ($rows[0]['COLLATION_NAME'] ?? '') !== 'utf8mb4_bin') {
                $db->query($alter);
            }
        }
    }

    /** Mint a namespaced TEST-NET-3 IPv4 and register it for tearDown. */
    private function mintIp(): string
    {
        $ip = sprintf('203.0.113.%d', $this->ipBase + $this->ipSeq++);
        $this->ips[] = $ip;

        return $ip;
    }

    /** Mint a run-namespaced account identifier and register it. */
    private function mintIdentifier(string $kind): string
    {
        $identifier = 'auth19-' . $kind . '-' . $this->runId;
        $this->identifiers[] = $identifier;

        return $identifier;
    }

    /** @param list<int|string> $params */
    private function countRows(string $sql, array $params = []): int
    {
        $db = $this->db;
        $this->assertNotNull($db);
        $rows = $db->query($sql, $params);
        $this->assertIsArray($rows);
        $first = $rows[0] ?? [];

        return (int) (array_values($first)[0] ?? 0);
    }

    private function expiredAccountRows(): int
    {
        return $this->countRows(
            'SELECT COUNT(*) AS c FROM login_rate_limit_account WHERE reset_at <= ?',
            [time()]
        );
    }
}
