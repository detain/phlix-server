<?php

declare(strict_types=1);

namespace Phlix\Tests\Integration\Plugins\Oidc;

use Phlix\Common\Database\PhlixMySQLConnection;
use Phlix\Common\Uuid;
use Phlix\Plugins\Oidc\DbOidcStateStore;
use Phlix\Tests\Support\Database\IntegrationDbGuard;
use Phlix\Tests\Support\Database\RequiresRealDatabase;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

/**
 * phlix-server-auth-011 — REAL-MySQL proof for the OIDC state store's one-shot
 * consume, the port of the `SELECT … FOR UPDATE` hardening S48 review r1
 * Finding 11 gave {@see \Phlix\Plugins\OAuth2\DbOAuth2StateStore} and its
 * sibling test
 * {@see \Phlix\Tests\Integration\Plugins\DbOAuth2StateStoreRealDbIntegrationTest}.
 *
 * The unit mock hands back rows by call order — it cannot fail to lock a row,
 * so the double-consume window the finding describes (two concurrent OIDC
 * callbacks carrying the same state both reading it before either DELETE
 * landed) is only assertable against a live InnoDB. Covered here:
 *
 *   - sequential one-shot: consume hydrates {code_verifier, nonce, context}
 *     from real JSON + `FROM_UNIXTIME(?)` storage and really deletes the row;
 *   - the concurrent leg: while one consumer holds the row inside its
 *     locking transaction, a rival consumer on its OWN connection is refused
 *     `null` — no exception escapes the auth path and the row is NOT burned
 *     for the holder; after the holder commits, replay is burned (exactly ONE
 *     consumer ever walks away with the state);
 *   - unknown and expired states are never handed out.
 *
 * ⚠ Honest scope of the concurrent leg: in a single-threaded harness the
 * holder is driven with the class's own SQL (BEGIN / locking SELECT / DELETE /
 * COMMIT) while the rival runs through the REAL production entry point. Both
 * the parent (rival blocks on its DELETE) and the port (rival blocks on its
 * locking SELECT) refuse the rival `null` here, so this leg proves the
 * graceful-refusal contract, NOT the lock itself — the lock-shape conviction
 * is the unit pin
 * {@see \Phlix\Tests\Unit\Plugins\Oidc\DbOidcStateStoreTest::testConsumeLocksTheRowForUpdateInsideTheTransaction()},
 * which is RED at the parent. The blocking probe with
 * `innodb_lock_wait_timeout = 1` IS the synchronisation — no sleeps, no forks
 * (estate idiom).
 *
 * Self-skips when no MySQL is reachable; CI (`phpunit.yml`) provisions
 * `mysql:8.0` and applies every migration first, so this runs for real there.
 * Only rows tagged with `itest-oidc-*` state values under provider `oidc` are
 * written; tearDown deletes exactly that scope.
 */
final class DbOidcStateStoreRealDbTest extends TestCase
{
    use RequiresRealDatabase;

    /** Provider the class hard-codes into `oauth_state_store.provider`. */
    private const PROVIDER = 'oidc';

    /** Per-family state_value prefix, so rows can never collide. */
    private const STATE_PREFIX = 'itest-oidc-';

    private ?Connection $db = null;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->db = $this->requireRealDatabase(
            'skipping phlix-server-auth-011 OIDC state-store real-DB test. Runs in CI.'
        );

        $this->assertNotNull($this->db);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $db = $this->db;
        if ($db !== null) {
            $db->query(
                'DELETE FROM oauth_state_store WHERE provider = ? AND state_value LIKE ?',
                [self::PROVIDER, self::STATE_PREFIX . '%'],
            );
        }

        parent::tearDown();
    }

    /**
     * Sequential one-shot through the real API: the row lands, the first
     * consume hydrates the full entry including the server-side context, the
     * row is gone, and every later consume of the same state is null.
     */
    public function testConsumeIsOneShotThroughRealMysql(): void
    {
        $store = new DbOidcStateStore($this->conn(), 600);
        $state = self::STATE_PREFIX . Uuid::v4();

        $store->put($state, 'verifier-1', 'nonce-1', ['intent' => 'link', 'link_user_id' => 'user-7']);
        $this->assertSame(1, $this->rowCount($state), 'the state row must really be in the table');

        $entry = $store->consume($state);

        $this->assertIsArray($entry);
        $this->assertSame('verifier-1', $entry['code_verifier']);
        $this->assertSame('nonce-1', $entry['nonce']);
        $this->assertSame(['intent' => 'link', 'link_user_id' => 'user-7'], $entry['context'] ?? null);
        $this->assertSame(0, $this->rowCount($state), 'consume must really delete the row');

        $this->assertNull($store->consume($state), 'a consumed state must never replay');
        $this->assertNull($store->consume($state));
    }

    /**
     * The finding's headline: two callbacks carrying the SAME state in
     * overlapping transactions must not both obtain the verifier. The holder
     * is parked mid-transaction after its locking read (the exact window the
     * non-locking parent SELECT left open); the rival store — real
     * production code on a second connection — must come back null without
     * burning the row, and once the holder completes, replay must be burned.
     */
    public function testConcurrentDuplicateCallbackRefusesTheLoserAndBurnsNothing(): void
    {
        $store = new DbOidcStateStore($this->conn(), 600);
        $state = self::STATE_PREFIX . Uuid::v4();
        $store->put($state, 'verifier-race', 'nonce-race');

        // Holder: BEGIN + `FOR UPDATE` read, transaction left open. This is
        // the position the ported winner occupies between its locking SELECT
        // and its DELETE.
        $holder = $this->ownConnection();
        $holder->beginTrans();
        $locked = $holder->query(
            'SELECT data FROM oauth_state_store
             WHERE provider = ? AND state_value = ? AND expires_at > NOW()
             FOR UPDATE',
            [self::PROVIDER, $state],
        );
        $this->assertIsArray($locked);
        $this->assertCount(1, $locked, 'the holder must actually own the row lock or this leg is vacuous');

        // Rival: production consume() on its own connection, lock-wait ceiling
        // of 1s so the blocked path resolves as the graceful refusal instead of
        // an unbounded wait.
        $rival = $this->ownConnection();
        $rival->query('SET SESSION innodb_lock_wait_timeout = 1');
        $rivalStore = new DbOidcStateStore($rival, 600);

        $this->assertNull(
            $rivalStore->consume($state),
            'a concurrent consumer must be refused null, with no exception escaping the auth path',
        );
        $this->assertSame(
            1,
            $this->rowCount($state),
            'the refused consumer must not have burned the state meant for the holder',
        );

        // The holder completes exactly as fetchAndDelete does after its read.
        $deleted = $holder->query(
            'DELETE FROM oauth_state_store WHERE provider = ? AND state_value = ?',
            [self::PROVIDER, $state],
        );
        $this->assertSame(1, $deleted, 'the holder must be the only consumer that deleted the row');
        $holder->commitTrans();

        $this->assertNull($rivalStore->consume($state), 'after the winner commits, replay is burned');
        $this->assertSame(0, $this->rowCount($state));
    }

    /**
     * Unknown and expired states are never handed out — the `expires_at >
     * NOW()` predicate honored against real TIMESTAMP storage (a parent
     * hazard the mock shares with the OAuth2 sibling notes).
     */
    public function testUnknownAndExpiredStatesAreNeverHandedOut(): void
    {
        $store = new DbOidcStateStore($this->conn(), 600);

        $this->assertNull($store->consume(self::STATE_PREFIX . 'never-issued'));

        $state = self::STATE_PREFIX . Uuid::v4();
        $store->put($state, 'verifier-expired', 'nonce-expired');
        // Age the row past NOW() directly — no sleeping, same technique as the
        // OAuth2 real-DB test.
        $this->conn()->query(
            'UPDATE oauth_state_store SET expires_at = FROM_UNIXTIME(?) WHERE provider = ? AND state_value = ?',
            [time() - 3600, self::PROVIDER, $state],
        );

        $this->assertNull($store->consume($state), 'an expired state must never authenticate a callback');
    }

    // -----------------------------------------------------------------------
    // helpers
    // -----------------------------------------------------------------------

    private function conn(): Connection
    {
        $db = $this->db;
        if ($db === null) {
            $this->fail('No database connection');
        }

        return $db;
    }

    /**
     * A dedicated, UNPOOLED connection built from the very config the guard
     * probes (probe target == connection target), so two of them are genuinely
     * two MySQL sessions and can block each other. Typed as the estate's
     * {@see PhlixMySQLConnection} rather than the bare vendor class because
     * that subclass re-keys positional bind lists to PDO's 1-based indexing
     * (`bindMore()` on workerman/mysql v1.0.9 throws a ValueError on a 0-based
     * list under PHP 8) — exactly what the pooled lease hands the production
     * store, so these sessions speak with the class's own bind semantics.
     */
    private function ownConnection(): Connection
    {
        /** @var mixed $config */
        $config = require IntegrationDbGuard::configPath();
        $this->assertIsArray($config);

        /** @var mixed $connections */
        $connections = $config['connections'] ?? null;
        $this->assertIsArray($connections);
        /** @var mixed $mysql */
        $mysql = $connections['mysql'] ?? null;
        $this->assertIsArray($mysql);

        return new PhlixMySQLConnection(
            (string) ($mysql['host'] ?? '127.0.0.1'),
            (int) ($mysql['port'] ?? 3306),
            (string) ($mysql['username'] ?? 'root'),
            (string) ($mysql['password'] ?? ''),
            (string) ($mysql['database'] ?? 'phlix_test'),
            (string) ($mysql['charset'] ?? 'utf8mb4'),
        );
    }

    private function rowCount(string $state): int
    {
        $rows = $this->conn()->query(
            'SELECT COUNT(*) AS c FROM oauth_state_store WHERE provider = ? AND state_value = ?',
            [self::PROVIDER, $state],
        );

        return is_array($rows) && isset($rows[0]) && is_array($rows[0]) ? (int) ($rows[0]['c'] ?? 0) : 0;
    }
}
