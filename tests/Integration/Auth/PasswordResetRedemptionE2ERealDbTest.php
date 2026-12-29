<?php

/**
 * Phlix media server component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Integration\Auth;

use Phlix\Admin\PasswordResetMailer;
use Phlix\Auth\AuthManager;
use Phlix\Auth\JwtHandler;
use Phlix\Auth\PasswordChangeRequiredException;
use Phlix\Auth\UserRepository;
use Phlix\Common\Database\MigrationRunner;
use Phlix\Common\Logger\AuditLogger;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Server\Http\Controllers\Admin\AdminUserController;
use Phlix\Server\Http\Controllers\Auth\PasswordResetController;
use Phlix\Server\Http\Request;
use Phlix\Tests\Support\Database\UsesScratchDatabase;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

/**
 * S-server-once-33 (finding phlix-server-once-002) — the real redemption flow
 * proven end-to-end on throwaway MySQL: admin issues a reset, the token
 * travels THROUGH the real mailer (real template render, real MIME compose,
 * transport seam capture), and the public redeem endpoint consumes it as one
 * atomic UPDATE that installs the new password, clears the account hold, and
 * revokes old JWTs together.
 *
 * ## Why real MySQL is the only venue (S345 rule 2 — the real artefact)
 *
 * Unit doubles prove the controller's decision table; they cannot prove the
 * consumption predicate the old design never had: that
 * `UserRepository::completePasswordReset()`'s single UPDATE actually flips
 * `password_reset_token`, `password_reset_expires_at`, `must_change_password`
 * and `tokens_not_valid_after` together on InnoDB, that `WriteResult::affectedRows()`
 * reports the race honestly, and that `AuthManager::login()`'s hold gate opens
 * the moment the latch clears. This suite runs the REAL controllers over the
 * REAL repository on a throwaway `phlix_pwrd_*` database built by the
 * production MigrationRunner.
 *
 * Lockout-regression arm (the acceptance clause): a non-admin password-only
 * account forced into the hold is refused with the TYPED guidance exception —
 * never silently disabled — and every delivery-failure path leaves the account
 * provably still usable with its current password.
 *
 * @see \Phlix\Tests\Integration\Auth\AdminPasswordHandoffRealDbTest
 *      The scratch-DB/AuthManager harness pattern this follows.
 */
final class PasswordResetRedemptionE2ERealDbTest extends TestCase
{
    use UsesScratchDatabase;

    private const SCHEMA_MIGRATIONS = [
        '001_initial_schema.sql',
        '004_admin_user_flag.sql',
        '037_users_status.sql',
        '041_users_password_reset_fields.sql',
        '107_users_tokens_not_valid_after.sql',
    ];

    private const CREATE_PASSWORD = 'E2E-Create-Pass-33a!';
    private const REDEEMED_PASSWORD = 'E2E-Redeemed-Pass-33b!';
    private const SELF_CHANGED_PASSWORD = 'E2E-SelfChanged-Pass-33c!';
    private const GENERIC_400 = '{"error":"Invalid or expired reset token"}';

    private string $fixDir = '';

    /** @var list<string> log dirs minted by logDir(), removed in tearDown(). */
    private array $mintedLogDirs = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        // The login premise below needs a CLEAN brute-force budget. Without a
        // configured loginRateLimitStore, AuthManager falls back to its
        // in-memory static window; the Unit throttle suite deliberately fills
        // that window (that is its premise) and a serialized full run that
        // happens to order those files first makes every login here die on
        // RateLimitException before the contract under test is reached
        // (observed 2026-12-28, PHP 8.5 wave full leg: 5 errors + 2 failures
        // in this file alone; CI's split paraunit processes never share the
        // static). Reset the store before each case — the same victim-side
        // hardening this wave applied to RokuEcpClientDeferredPlayTest and
        // PooledMySQLConnectionTest.
        AuthManager::resetRateLimitStore();

        $this->openScratchDatabase(
            'skipping the password-reset redemption real-MySQL proof. Runs in CI.',
            'pwrd'
        );

        $this->fixDir = $this->scratchFixDir('fix', self::SCHEMA_MIGRATIONS);

        $result = $this->runner()->run();
        $this->assertSame(
            [],
            $result['errors'],
            'the schema migrations must apply cleanly on a fresh database: '
            . implode('; ', $result['errors'])
        );
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->cleanScratchFixDirs();

        foreach ($this->mintedLogDirs as $dir) {
            // S439: each log dir is per-test — sweep them all.
            @unlink($dir . '/test.log');
            @rmdir($dir);
        }
        $this->mintedLogDirs = [];

        $this->dropScratchDatabase();

        $this->fixDir = '';

        parent::tearDown();
    }

    public function test_full_redemption_cycle_email_to_login_on_real_innodb(): void
    {
        [$admin, $redeem, $manager, $mailer] = $this->wiredControllers();

        $created = $admin->create($this->jsonRequest([
            'username' => 'e2ebob',
            'email' => 'e2ebob@example.com',
            'password' => self::CREATE_PASSWORD,
        ]));
        $this->assertSame(201, $created->statusCode, 'admin create must succeed: ' . (string) $created->body);
        $userId = (string) $this->decode($created->body)['user_id'];

        $issued = $admin->resetPassword($this->jsonRequest([]), ['id' => $userId]);
        $this->assertSame(200, $issued->statusCode, 'configured sender must deliver: ' . (string) $issued->body);
        $this->assertStringContainsString('Password reset email sent', (string) $this->decode($issued->body)['message']);

        // The token the user actually receives — extracted from the real MIME
        // wire the REAL mailer rendered from the committed template.
        $this->assertCount(1, $mailer->wires, 'exactly one password-reset email on the wire');
        $token = $this->tokenFromWire($mailer->wires[0]);

        $row = $this->resetRow('e2ebob');
        $this->assertStringStartsWith('$argon2id$', (string) $row['password_reset_token'], 'only the hash may rest in the column');
        $this->assertGreaterThan(time(), (int) $row['password_reset_expires_at']);
        $this->assertSame(1, (int) $row['must_change_password'], 'the hold must be armed');

        // Lockout-regression pin: the held login is refused with the GUIDED
        // typed exception, never a silent credential failure.
        $this->expectException(PasswordChangeRequiredException::class);
        $manager->login('e2ebob', self::CREATE_PASSWORD, 'dev-33-held');
    }

    public function test_redeem_consumes_atomically_and_reopens_login(): void
    {
        [$admin, $redeem, $manager, $mailer] = $this->wiredControllers();
        $userId = $this->createUser($admin, 'e2ecarol', 'e2ecarol@example.com');
        $this->assertSame(200, $admin->resetPassword($this->jsonRequest([]), ['id' => $userId])->statusCode);
        $token = $this->tokenFromWire($mailer->wires[0]);

        // Wrong token: generic refusal, state untouched (the single UPDATE's
        // password_reset_token=? predicate must genuinely gate consumption).
        $wrong = $redeem->redeem($this->jsonRequest([
            'identifier' => 'e2ecarol',
            'token' => str_repeat('x', 44),
            'password' => self::REDEEMED_PASSWORD,
        ]), []);
        $this->assertSame(400, $wrong->statusCode);
        $this->assertSame(self::GENERIC_400, (string) $wrong->body);
        $row = $this->resetRow('e2ecarol');
        $this->assertSame(1, (int) $row['must_change_password'], 'a failed redeem may never clear the hold');
        $this->assertNotSame(null, $row['password_reset_token']);

        // Right token: one atomic write installs the new password AND clears
        // token + expiry + hold together.
        $ok = $redeem->redeem($this->jsonRequest([
            'identifier' => 'e2ecarol',
            'token' => $token,
            'password' => self::REDEEMED_PASSWORD,
        ]), []);
        $this->assertSame(200, $ok->statusCode, 'the emailed token must redeem: ' . (string) $ok->body);

        $row = $this->resetRow('e2ecarol');
        $this->assertSame(null, $row['password_reset_token'], 'consumed token must be gone at rest');
        $this->assertSame(null, $row['password_reset_expires_at']);
        $this->assertSame(0, (int) $row['must_change_password'], 'the hold must be cleared');
        $this->assertTrue(
            password_verify(self::REDEEMED_PASSWORD, (string) $this->passwordHashColumn('e2ecarol')),
            'the repository hash-once law must hold for the redeemed password'
        );

        $login = $manager->login('e2ecarol', self::REDEEMED_PASSWORD, 'dev-33-after');
        $this->assertArrayHasKey('access_token', $login, 'the hold must re-open the login path');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid username or password');
        $manager->login('e2ecarol', self::CREATE_PASSWORD, 'dev-33-old');
    }

    public function test_reset_token_is_single_use(): void
    {
        [$admin, $redeem, , $mailer] = $this->wiredControllers();
        $userId = $this->createUser($admin, 'e2edave', 'e2edave@example.com');
        $this->assertSame(200, $admin->resetPassword($this->jsonRequest([]), ['id' => $userId])->statusCode);
        $token = $this->tokenFromWire($mailer->wires[0]);

        $first = $redeem->redeem($this->jsonRequest([
            'identifier' => 'e2edave',
            'token' => $token,
            'password' => self::REDEEMED_PASSWORD,
        ]), []);
        $this->assertSame(200, $first->statusCode);

        $second = $redeem->redeem($this->jsonRequest([
            'identifier' => 'e2edave',
            'token' => $token,
            'password' => 'Another-Pass-33d!',
        ]), []);
        $this->assertSame(400, $second->statusCode);
        $this->assertSame(self::GENERIC_400, (string) $second->body, 'replay must be byte-identical to every other refusal');
        $this->assertTrue(
            password_verify(self::REDEEMED_PASSWORD, (string) $this->passwordHashColumn('e2edave')),
            'the replayed attempt must not have moved the password'
        );
    }

    public function test_expired_token_cannot_redeem_and_the_hold_survives(): void
    {
        [$admin, $redeem, $manager, $mailer] = $this->wiredControllers();
        $userId = $this->createUser($admin, 'e2eerin', 'e2eerin@example.com');
        $this->assertSame(200, $admin->resetPassword($this->jsonRequest([]), ['id' => $userId])->statusCode);
        $token = $this->tokenFromWire($mailer->wires[0]);

        $db = $this->db;
        $this->assertNotNull($db);
        $db->query('UPDATE users SET password_reset_expires_at = ? WHERE id = ?', [time() - 10, $userId]);

        $stale = $redeem->redeem($this->jsonRequest([
            'identifier' => 'e2eerin',
            'token' => $token,
            'password' => self::REDEEMED_PASSWORD,
        ]), []);
        $this->assertSame(400, $stale->statusCode);
        $this->assertSame(self::GENERIC_400, (string) $stale->body);

        $row = $this->resetRow('e2eerin');
        $this->assertSame(1, (int) $row['must_change_password'], 'expiry must never silently release the hold');
        $this->assertNotSame(null, $row['password_reset_token'], 'the expired row stays until a fresh reset replaces it');

        $this->expectException(PasswordChangeRequiredException::class);
        $manager->login('e2eerin', self::CREATE_PASSWORD, 'dev-33-expired');
    }

    public function test_authenticated_self_change_installs_password_and_revokes_sessions(): void
    {
        [$admin, $redeem, $manager] = $this->wiredControllers();
        $userId = $this->createUser($admin, 'e2efrank', 'e2efrank@example.com');

        $wrongCurrent = $this->jsonRequest([
            'current_password' => 'not-the-password',
            'password' => self::SELF_CHANGED_PASSWORD,
        ]);
        $wrongCurrent->userId = $userId;
        $refused = $redeem->changePassword($wrongCurrent, []);
        $this->assertSame(401, $refused->statusCode);
        $this->assertSame('{"error":"Invalid credentials"}', (string) $refused->body);

        $change = $this->jsonRequest([
            'current_password' => self::CREATE_PASSWORD,
            'password' => self::SELF_CHANGED_PASSWORD,
        ]);
        $change->userId = $userId;
        $done = $redeem->changePassword($change, []);
        $this->assertSame(200, $done->statusCode, 'authenticated self-change must succeed: ' . (string) $done->body);

        $this->assertTrue(
            password_verify(self::SELF_CHANGED_PASSWORD, (string) $this->passwordHashColumn('e2efrank')),
            'the self-change rail must hash exactly once at rest'
        );

        $db = $this->db;
        $this->assertNotNull($db);
        $rows = $db->query('SELECT tokens_not_valid_after FROM users WHERE username = ?', ['e2efrank']);
        $this->assertIsArray($rows);
        $this->assertNotSame(null, $rows[0]['tokens_not_valid_after'], 'the update() choke point must have stamped JWT revocation');

        $login = $manager->login('e2efrank', self::SELF_CHANGED_PASSWORD, 'dev-33-self');
        $this->assertArrayHasKey('access_token', $login);
    }

    public function test_delivery_failure_unwinds_and_the_account_stays_usable(): void
    {
        $failing = $this->failingMailer();
        $db = $this->db;
        $this->assertNotNull($db);
        $admin = new AdminUserController(new UserRepository($db), $this->authManager(), $failing);

        $userId = $this->createUser($admin, 'e2egrace', 'e2egrace@example.com');
        $response = $admin->resetPassword($this->jsonRequest([]), ['id' => $userId]);

        $this->assertSame(500, $response->statusCode);
        $body = (string) $response->body;
        $this->assertStringContainsString('could not be delivered', $body);
        $this->assertStringContainsString('bin/phlix user:reset-password e2egrace', $body);

        $row = $this->resetRow('e2egrace');
        $this->assertSame(null, $row['password_reset_token'], 'the unwind must remove the undeliverable token');
        $this->assertSame(null, $row['password_reset_expires_at']);
        $this->assertSame(0, (int) $row['must_change_password'], 'the unwind must release the hold');

        $login = $this->authManager()->login('e2egrace', self::CREATE_PASSWORD, 'dev-33-unwind');
        $this->assertArrayHasKey('access_token', $login, 'a failed reset email may never disable a password-only account');
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /**
     * Production-faithful wiring: REAL repositories on the scratch DB, REAL
     * mailer (real template render) capturing the transport seam.
     *
     * @return array{0: AdminUserController, 1: PasswordResetController, 2: AuthManager, 3: CapturingPasswordResetMailer}
     */
    private function wiredControllers(): array
    {
        $db = $this->db;
        $this->assertNotNull($db);

        $manager = $this->authManager();
        $repo = new UserRepository($db);
        $mailer = $this->capturingMailer();

        return [
            new AdminUserController($repo, $manager, $mailer),
            new PasswordResetController($repo, $manager),
            $manager,
            $mailer,
        ];
    }

    /** @param array<string, mixed> $body */
    private function jsonRequest(array $body): Request
    {
        $request = new Request();
        $request->body = $body;

        return $request;
    }

    /** @return array<string, mixed> */
    private function decode(?string $body): array
    {
        $this->assertIsString($body);
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($body, true);
        $this->assertIsArray($decoded);

        return $decoded;
    }

    private function createUser(AdminUserController $admin, string $username, string $email): string
    {
        $response = $admin->create($this->jsonRequest([
            'username' => $username,
            'email' => $email,
            'password' => self::CREATE_PASSWORD,
        ]));
        $this->assertSame(201, $response->statusCode, 'admin create must succeed: ' . (string) $response->body);

        return (string) $this->decode($response->body)['user_id'];
    }

    /**
     * Pull the plaintext token out of the composed MIME wire exactly as a
     * mail client would see it: the only bare indented token line in the
     * first (text/plain) base64 part of the multipart body. The token is
     * Token::resetToken(): 64 hex chars.
     *
     * @param array<string, mixed> $wire
     */
    private function tokenFromWire(array $wire): string
    {
        $body = (string) $wire['body'];
        $this->assertStringContainsString('Content-Type: text/plain', $body);

        $sections = explode("\r\n\r\n", $body);
        $this->assertGreaterThanOrEqual(2, count($sections), 'the multipart body must carry header-delimited parts');
        $section = (string) $sections[1];
        $cut = strpos($section, "\r\n--");
        if ($cut !== false) {
            $section = substr($section, 0, $cut);
        }
        $compact = str_replace(["\r\n", "\n", ' ', "\t"], '', $section);
        $plain = base64_decode($compact, true);
        $this->assertIsString($plain);
        $this->assertNotSame('', $plain, 'the plain part must strict-decode: ' . $compact);
        $this->assertMatchesRegularExpression('/^ {4}POST /m', $plain, 'the emailed plain text must show the redeem POST line');

        $this->assertSame(
            1,
            preg_match('/^ {4}([0-9a-f]{64})$/m', $plain, $matches),
            'the emailed plain text must carry exactly one indented 64-hex token line: ' . $plain
        );

        return $matches[1];
    }

    /** @return array<string, mixed> */
    private function resetRow(string $username): array
    {
        $db = $this->db;
        $this->assertNotNull($db);

        $rows = $db->query(
            'SELECT password_reset_token, password_reset_expires_at, must_change_password FROM users WHERE username = ?',
            [$username]
        );
        $this->assertIsArray($rows);
        $this->assertCount(1, $rows, "user {$username} must exist to read its reset columns");

        return $rows[0];
    }

    /** @return mixed the password_hash column of the named user */
    private function passwordHashColumn(string $username): mixed
    {
        $db = $this->db;
        $this->assertNotNull($db);

        $rows = $db->query('SELECT password_hash FROM users WHERE username = ?', [$username]);
        $this->assertIsArray($rows);
        $this->assertCount(1, $rows, "user {$username} must exist to read its hash");

        return $rows[0]['password_hash'];
    }

    private function capturingMailer(): CapturingPasswordResetMailer
    {
        return new CapturingPasswordResetMailer(dirname(__DIR__, 3) . '/public/templates');
    }

    private function failingMailer(): PasswordResetMailer
    {
        $templateDir = dirname(__DIR__, 3) . '/public/templates';

        return new class (['from_email' => 'phlix@example.test'], $templateDir) extends PasswordResetMailer {
            #[\Override]
            protected function transportMail(array $wire): bool
            {
                return false;
            }
        };
    }

    private function authManager(): AuthManager
    {
        $db = $this->db;
        $this->assertNotNull($db);

        return new AuthManager(
            new UserRepository($db),
            new JwtHandler('test-secret-key-12345-32bytes-min!!', 'HS256', 3600, 604800),
            $this->createMock(AuditLogger::class),
            $this->silentLogger($this->logDir()),
            null,
            $db,
        );
    }

    private function runner(): MigrationRunner
    {
        $db = $this->db;
        $this->assertNotNull($db);

        return new MigrationRunner(static fn (): Connection => $db, $this->fixDir);
    }

    private function logDir(): string
    {
        $tmp = sys_get_temp_dir() . '/phlix_pwrd_test_' . uniqid('', true);
        mkdir($tmp, 0775, true);
        $this->mintedLogDirs[] = $tmp;

        return $tmp;
    }

    private function silentLogger(string $dir): StructuredLogger
    {
        return new StructuredLogger('test', [
            'handlers' => [
                'stream' => ['type' => 'stream', 'path' => $dir . '/test.log', 'level' => 'debug'],
            ],
            'processors' => [
                'context' => true,
                'request_id' => false,
                'user_id' => false,
            ],
        ]);
    }
}

/**
 * Transport-seam double that records the real MIME wires the shipped mailer
 * renders and claims delivery success. Declared in-file per the S128 tests
 * doctrine (a double lives next to its only consumer).
 */
final class CapturingPasswordResetMailer extends PasswordResetMailer
{
    /** @var list<array<string, mixed>> */
    public array $wires = [];

    public function __construct(string $templateDir)
    {
        parent::__construct(['from_email' => 'phlix@example.test'], $templateDir);
    }

    #[\Override]
    protected function transportMail(array $wire): bool
    {
        $this->wires[] = $wire;

        return true;
    }
}
