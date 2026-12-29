<?php

/**
 * S-server-auth-16 (phlix-server-auth-019) — the hot-path paired read batch.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Auth;

use Phlix\Auth\AuthManager;
use Phlix\Auth\JwtHandler;
use Phlix\Auth\TokenSessionRepository;
use Phlix\Auth\UserProfileManager;
use Phlix\Auth\UserRepository;
use Phlix\Common\Logger\AuditLogger;
use Phlix\Common\Logger\StructuredLogger;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

/**
 * The D-1a/S80 access-path pair as ONE round trip.
 *
 * `validateAccessToken()` consulted two stores back to back on every claim-
 * bearing request: the family liveness read (`auth_token_sessions`) and the
 * profile ownership re-verification (`user_profiles`). Both stayed LIVE per
 * the de573d6e law — the law is about STALENESS, not statement count — so the
 * cure here is batching the two single-row probes into one `UNION ALL` round
 * trip, never memoizing them.
 *
 * The law this file pins:
 *
 *  1. a fully-wired token with BOTH claims costs exactly ONE DB query, and
 *     that query carries both tables (`UNION ALL`);
 *  2. neither collaborator store method runs when the batch answers — the
 *     round trip IS the read;
 *  3. the batch's session verdict refuses BEFORE the profile verdict is
 *     consulted (the sequential order's semantics, preserved);
 *  4. a missing profile probe row reproduces the `ProfileNotOwnedException`
 *     arm byte-for-byte: the same refusal log line, the same null;
 *  5. a THROWN batch falls back to the sequential legs exactly — per-leg
 *     error contracts (session-throw propagates, profile-throw refuses) can
 *     not be attributed across a merged statement, so the fallback preserves
 *     them instead of guessing;
 *  6. shapes the gate excludes (no claim, blank claim, unwired collaborator,
 *     no connection) never build a batch statement at all.
 *
 * Construction notes: real JwtHandler (a batch pinned on a token this server
 * would never sign is worthless); mocked repositories with the shipped
 * auth-state shape so the ONLY moving part is the paired read.
 */
final class AuthManagerHotPathBatchReadTest extends TestCase
{
    private const USER_ID = 'user-1';
    private const FAMILY = 'family-1';
    private const PROFILE = 'profile-1';

    private JwtHandler $jwt;

    /** @var \PHPUnit\Framework\MockObject\MockObject&UserRepository */
    private $users;

    /** @var \PHPUnit\Framework\MockObject\MockObject&AuditLogger */
    private $audit;

    /** @var list<string> log files this test created (S439 zero-residue law). */
    private array $tempLogs = [];

    /** Path of the most recently built silent logger (log-content pins). */
    private string $lastLogPath = '';

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->tempLogs as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        $this->tempLogs = [];
        parent::tearDown();
    }

    public function test_batched_pair_costs_exactly_one_union_round_trip(): void
    {
        $this->harness();
        [$db, $rec] = $this->recordingDb([
            ['probe' => 'session', 'value' => 'active'],
            ['probe' => 'profile', 'value' => self::PROFILE],
        ]);

        $store = $this->createMock(TokenSessionRepository::class);
        $store->expects($this->never())->method('isSessionActive');
        $profiles = $this->createMock(UserProfileManager::class);
        $profiles->expects($this->never())->method('resolveProfileIdForUser');

        $auth = $this->manager($db, $store, $profiles)
            ->validateAccessToken($this->familyToken());

        $this->assertNotNull($auth, 'the batched verdicts must authenticate the token');
        /** @var array{session_id: ?string, profile_id: ?string} $auth */
        $this->assertSame(self::FAMILY, $auth['session_id']);
        $this->assertSame(self::PROFILE, $auth['profile_id']);
        $this->assertSame(1, count($rec->sqls), 'the paired read is ONE round trip');
        $this->assertStringContainsString('UNION ALL', $rec->sqls[0]);
        $this->assertStringContainsString('auth_token_sessions', $rec->sqls[0]);
        $this->assertStringContainsString('user_profiles', $rec->sqls[0]);
        // Statement-shape pins (r1 Minor-1): the mock answers independently of
        // the SQL text, so only these literals keep a mislabeled or unparenthesized
        // leg from surviving the suite — on a real DB either feeds the wrong row
        // into the wrong verdict.
        $this->assertStringStartsWith("SELECT 'session' AS probe", $rec->sqls[0], 'the liveness leg leads');
        $this->assertStringContainsString("(SELECT 'profile' AS probe", $rec->sqls[0], 'parenthesized profile leg');
        $this->assertStringContainsString('AND user_id = ? LIMIT 1)', $rec->sqls[0], 'LIMIT binds the leg');
    }

    public function test_batch_session_verdict_refuses_before_the_profile_verdict(): void
    {
        $this->harness();
        // The profile row says owned; the session row says revoked. The
        // sequential order refused on the session leg without ever consulting
        // the profile — the batch must answer identically.
        [$db, $rec] = $this->recordingDb([
            ['probe' => 'session', 'value' => 'revoked'],
            ['probe' => 'profile', 'value' => self::PROFILE],
        ]);

        $store = $this->createMock(TokenSessionRepository::class);
        $store->expects($this->never())->method('isSessionActive');
        $profiles = $this->createMock(UserProfileManager::class);
        $profiles->expects($this->never())->method('resolveProfileIdForUser');

        $auth = $this->manager($db, $store, $profiles)
            ->validateAccessToken($this->familyToken());

        $this->assertNull($auth);
        $this->assertSame(1, count($rec->sqls));
    }

    public function test_batch_missing_profile_row_reproduces_the_not_owned_refusal(): void
    {
        $this->harness();
        [$db, $rec] = $this->recordingDb([
            ['probe' => 'session', 'value' => 'active'],
            // No profile row: the account no longer owns the claimed profile.
        ]);

        $store = $this->createMock(TokenSessionRepository::class);
        $store->expects($this->never())->method('isSessionActive');
        $profiles = $this->createMock(UserProfileManager::class);
        $profiles->expects($this->never())->method('resolveProfileIdForUser');

        $logger = $this->silentLogger();
        $auth = $this->manager($db, $store, $profiles, $logger)
            ->validateAccessToken($this->familyToken());

        $this->assertNull($auth);
        $this->assertSame(1, count($rec->sqls));
        // The exact shipped refusal line (arm identity), byte-for-byte.
        $this->assertStringContainsString(
            'Access token profile claim no longer owned; refusing the token',
            (string) file_get_contents($this->lastLogPath)
        );
    }

    public function test_thrown_batch_falls_back_to_the_sequential_legs_exactly(): void
    {
        $this->harness();
        $db = $this->createMock(Connection::class);
        $db->method('query')->willThrowException(new \RuntimeException('socket died'));

        // Each leg's OWN answer shape is preserved: the session store says
        // active, the profile resolver answers the claim — the token must
        // authenticate through the sequential path, not die on the batch.
        $store = $this->createMock(TokenSessionRepository::class);
        $store->expects($this->once())->method('isSessionActive')->with(self::FAMILY)->willReturn(true);
        $profiles = $this->createMock(UserProfileManager::class);
        $profiles->expects($this->once())->method('resolveProfileIdForUser')
            ->with(self::USER_ID, self::PROFILE)->willReturn(self::PROFILE);

        $auth = $this->manager($db, $store, $profiles)
            ->validateAccessToken($this->familyToken());

        $this->assertNotNull($auth, 'a thrown batch must not change the auth outcome');
    }

    public function test_shapes_outside_the_batch_gate_never_build_a_union_statement(): void
    {
        $this->harness();

        // (a) no profile claim at all: pre-S80 shape.
        [$db, $rec] = $this->recordingDb([['probe' => 'session', 'value' => 'active']]);
        $store = $this->createMock(TokenSessionRepository::class);
        $store->expects($this->once())->method('isSessionActive')->willReturn(true);
        $profiles = $this->createMock(UserProfileManager::class);

        $auth = $this->manager($db, $store, $profiles)->validateAccessToken(
            $this->jwt->createAccessToken(self::USER_ID, [JwtHandler::CLAIM_SESSION_ID => self::FAMILY])
        );
        $this->assertNotNull($auth);
        $this->assertSame([], $rec->sqls, 'a one-legged shape must not pay for a batch');

        // (b) blank profile claim: JwtHandler::profileIdClaim() trims and
        // normalizes '' to NULL (src/Auth/JwtHandler.php:361-375), so a
        // whitespace claim IS the legacy no-claim shape — it rides
        // resolveProfileForUser(userId, null) exactly as before and the batch
        // is never consulted.
        [$db2, $rec2] = $this->recordingDb([]);
        $store2 = $this->createMock(TokenSessionRepository::class);
        $store2->expects($this->once())->method('isSessionActive')->willReturn(true);
        $profiles2 = $this->createMock(UserProfileManager::class);
        $profiles2->expects($this->once())->method('resolveProfileIdForUser')
            ->with(self::USER_ID, null)->willReturn(self::PROFILE);

        $auth = $this->manager($db2, $store2, $profiles2)->validateAccessToken(
            $this->jwt->createAccessToken(self::USER_ID, [
                JwtHandler::CLAIM_SESSION_ID => self::FAMILY,
                JwtHandler::CLAIM_PROFILE_ID => '  ',
            ])
        );
        $this->assertNotNull($auth);
        $this->assertSame([], $rec2->sqls);

        // (c) unwired profile resolver: fails closed on the shipped arm,
        // no batch, no silent accept.
        [$db3, $rec3] = $this->recordingDb([]);
        $store3 = $this->createMock(TokenSessionRepository::class);
        $store3->expects($this->once())->method('isSessionActive')->willReturn(true);

        $auth = $this->manager($db3, $store3, null)->validateAccessToken($this->familyToken());
        $this->assertNull($auth);
        $this->assertSame([], $rec3->sqls);

        // (d) no connection at all: legacy hand-built shape, sequential path.
        $store4 = $this->createMock(TokenSessionRepository::class);
        $store4->expects($this->once())->method('isSessionActive')->willReturn(true);
        $profiles4 = $this->createMock(UserProfileManager::class);
        $profiles4->expects($this->once())->method('resolveProfileIdForUser')->willReturn(self::PROFILE);

        $auth = $this->manager(null, $store4, $profiles4)->validateAccessToken($this->familyToken());
        $this->assertNotNull($auth);
    }

    // ---------------------------------------------------------------------
    // Construction
    // ---------------------------------------------------------------------

    private function familyToken(): string
    {
        return $this->jwt->createAccessToken(self::USER_ID, [
            JwtHandler::CLAIM_SESSION_ID => self::FAMILY,
            JwtHandler::CLAIM_PROFILE_ID => self::PROFILE,
        ]);
    }

    /**
     * Fresh active-state mocks: the manager's only uncertainty is the pair.
     */
    private function harness(): void
    {
        $this->jwt = new JwtHandler('test-secret-key-12345-32bytes-min!!', 'HS256', 3600, 604800);
        $this->users = $this->createMock(UserRepository::class);
        $this->users->method('getStatus')->willReturn('active');
        $this->users->method('getAuthState')->willReturnCallback(
            fn (string $id): ?array => $id === self::USER_ID
                ? ['status' => 'active', 'tokensNotValidAfter' => 0]
                : null
        );
        $this->users->method('findById')->willReturn([
            'id' => self::USER_ID,
            'username' => 'nina',
            'status' => 'active',
        ]);
        $this->users->method('mustChangePassword')->willReturn(false);
        $this->audit = $this->createMock(AuditLogger::class);
    }

    /** @param list<array<string, mixed>> $rows */
    private function recordingDb(array $rows): array
    {
        $rec = new \stdClass();
        $rec->sqls = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = null, $fetchmode = null) use ($rows, $rec) {
                $rec->sqls[] = $sql;

                return $rows;
            }
        );

        return [$db, $rec];
    }

    private function manager(
        ?Connection $db,
        ?TokenSessionRepository $store,
        ?UserProfileManager $profiles,
        ?StructuredLogger $logger = null
    ): AuthManager {
        return new AuthManager(
            userRepository: $this->users,
            jwtHandler: $this->jwt,
            auditLogger: $this->audit,
            logger: $logger ?? $this->silentLogger(),
            db: $db,
            profileManager: $profiles,
            tokenSessions: $store
        );
    }

    private function silentLogger(): StructuredLogger
    {
        $path = sys_get_temp_dir() . '/phlix_hotbatch_' . uniqid('', true) . '.log';
        $this->tempLogs[] = $path;
        $this->lastLogPath = $path;

        return new StructuredLogger('test', [
            'handlers' => ['stream' => [
                'type' => 'stream',
                'path' => $path,
                'level' => 'debug',
            ]],
            'processors' => ['context' => true, 'request_id' => false, 'user_id' => false],
        ]);
    }
}
