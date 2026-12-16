<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Http\Controllers\Admin;

use Phlix\Admin\PasswordResetMailer;
use Phlix\Auth\AuthManager;
use Phlix\Auth\PasswordHasher;
use Phlix\Auth\UserRepository;
use Phlix\Server\Http\Controllers\Admin\AdminUserController;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\RequestContext;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for AdminUserController (Step 1.2a).
 *
 * Auth (401/403) is enforced by {@see \Phlix\Server\Http\Middleware\AdminMiddleware}
 * upstream of this controller; here we assert the controller's behaviour given an
 * already-authenticated-admin request.
 */
final class AdminUserControllerTest extends TestCase
{
    /**
     * @param array<string, mixed> $body
     */
    private function makeRequest(array $body = []): Request
    {
        $request = new Request();
        $request->body = $body;

        return $request;
    }

    /**
     * Helper to set the current user ID in the request context.
     */
    private function setCurrentUser(string $userId): void
    {
        RequestContext::setUserId($userId);
    }

    /**
     * A password-reset mailer whose transport records wires instead of
     * calling mail() (S-server-once-33). Config governs isConfigured() for
     * real — blank/missing from_email takes the refuse arm through the
     * mailer's own law, exactly as production would.
     *
     * @param array<int, array<string, string>> $wires
     */
    private function mailer(array &$wires, bool $configured, bool $deliver): PasswordResetMailer
    {
        $templateDir = dirname(__DIR__, 6) . '/public/templates';
        return new class ($wires, $configured, $deliver, $templateDir) extends PasswordResetMailer {
            /** @var array<int, array<string, string>> */
            public array $capture;

            public bool $deliver;

            /** @param array<int, array<string, string>> $wires */
            public function __construct(array &$wires, bool $configured, bool $deliver, string $templateDir)
            {
                $this->capture = &$wires;
                $this->deliver = $deliver;
                parent::__construct($configured ? ['from_email' => 'phlix@example.test'] : [], $templateDir);
            }

            #[\Override]
            protected function transportMail(array $wire): bool
            {
                $this->capture[] = $wire;
                return $this->deliver;
            }
        };
    }

    /**
     * Helper to clear the current user ID.
     */
    private function clearCurrentUser(): void
    {
        RequestContext::setUserId(null);
    }

    // ─────────────────────────────────────────────────────────────────
    // list()
    // ─────────────────────────────────────────────────────────────────

    public function testListReturnsUsersArray(): void
    {
        $users = [
            ['id' => '1', 'username' => 'alice', 'email' => 'alice@example.com', 'is_admin' => 1],
            ['id' => '2', 'username' => 'bob', 'email' => 'bob@example.com', 'is_admin' => 0],
        ];

        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->once())
            ->method('findAll')
            ->willReturn($users);

        $controller = new AdminUserController($repo);
        $response = $controller->list();

        $this->assertSame(200, $response->statusCode);
        /** @var array{users: list<array<string, mixed>>} $body */
        $body = json_decode($response->body, true);
        $this->assertArrayHasKey('users', $body);
        $this->assertCount(2, $body['users']);
        $this->assertSame('alice', $body['users'][0]['username']);
    }

    public function testListReturnsEmptyArrayWhenNoUsers(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->once())
            ->method('findAll')
            ->willReturn([]);

        $controller = new AdminUserController($repo);
        $response = $controller->list();

        $this->assertSame(200, $response->statusCode);
        /** @var array{users: list<array<string, mixed>>} $body */
        $body = json_decode($response->body, true);
        $this->assertArrayHasKey('users', $body);
        $this->assertCount(0, $body['users']);
    }

    // ─────────────────────────────────────────────────────────────────
    // get()
    // ─────────────────────────────────────────────────────────────────

    public function testGetHappyPath(): void
    {
        $user = ['id' => '1', 'username' => 'alice', 'email' => 'alice@example.com', 'is_admin' => 1];

        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->once())
            ->method('findById')
            ->with('1')
            ->willReturn($user);

        $controller = new AdminUserController($repo);
        $response = $controller->get($this->makeRequest(), ['id' => '1']);

        $this->assertSame(200, $response->statusCode);
        /** @var array{user: array<string, mixed>} $body */
        $body = json_decode($response->body, true);
        $this->assertArrayHasKey('user', $body);
        $this->assertSame('alice', $body['user']['username']);
    }

    /**
     * Regression: the daemon Router always invokes a controller method as
     * `$method($request, $params)`. Before this fix `get()` declared
     * `int $id` first, so the Router passed a Request where an int was
     * expected → TypeError → HTTP 500 (observed live). A UUID `$params['id']`
     * must now be forwarded verbatim to the repository and return a non-500.
     */
    public function testGetWithUuidParamsDoesNotTypeError(): void
    {
        $uuid = '3f8a1c2d-0b4e-4a6f-9c1d-2e3f4a5b6c7d';
        $user = ['id' => $uuid, 'username' => 'alice', 'email' => 'alice@example.com', 'is_admin' => 1];

        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->once())
            ->method('findById')
            ->with($uuid)
            ->willReturn($user);

        $controller = new AdminUserController($repo);
        $response = $controller->get($this->makeRequest(), ['id' => $uuid]);

        $this->assertLessThan(500, $response->statusCode);
        $this->assertSame(200, $response->statusCode);
        /** @var array{user: array<string, mixed>} $body */
        $body = json_decode($response->body, true);
        $this->assertSame('alice', $body['user']['username']);
    }

    public function testGetNotFound(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->once())
            ->method('findById')
            ->with('999')
            ->willReturn(null);

        $controller = new AdminUserController($repo);
        $response = $controller->get($this->makeRequest(), ['id' => '999']);

        $this->assertSame(404, $response->statusCode);
        /** @var array<string, mixed> */
        $body = json_decode($response->body, true);
        $this->assertArrayHasKey('error', $body);
        $this->assertSame('User not found', $body['error']);
    }

    // ─────────────────────────────────────────────────────────────────
    // create()
    // ─────────────────────────────────────────────────────────────────

    public function testCreateHappyPath(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->once())
            ->method('emailExists')
            ->with('alice@example.com')
            ->willReturn(false);
        // HASH-ONCE law (2026-11-03 review server__srphp CRITICAL): password
        // hashing is the repository's job — the controller must hand the
        // PLAINTEXT straight through. The old test pinned the double-hash
        // contract itself (password_verify on the captured argument), so the
        // corruption stayed invisible; the create arm is pinned with() below.
        $repo->expects($this->once())
            ->method('create')
            ->with($this->callback(fn (array $data): bool => ($data['password'] ?? null) === 'securepassword123'))
            ->willReturn('new-user-id');

        $controller = new AdminUserController($repo);
        $response = $controller->create($this->makeRequest([
            'username' => 'alice',
            'email' => 'alice@example.com',
            'password' => 'securepassword123',
            'is_admin' => false,
        ]));

        $this->assertSame(201, $response->statusCode);
        /** @var array<string, mixed> */
        $body = json_decode($response->body, true);
        $this->assertArrayHasKey('user_id', $body);
        $this->assertSame('new-user-id', $body['user_id']);
        $this->assertSame('User created successfully.', $body['message']);
    }

    public function testCreateValidationUsernameTooShort(): void
    {
        $repo = $this->createMock(UserRepository::class);
        // emailExists should NOT be called because validation fails first
        $repo->expects($this->never())->method('emailExists');

        $controller = new AdminUserController($repo);
        $response = $controller->create($this->makeRequest([
            'username' => 'ab', // too short
            'email' => 'alice@example.com',
            'password' => 'securepassword123',
        ]));

        $this->assertSame(400, $response->statusCode);
        /** @var array{error: mixed, field_errors: array<string, mixed>} $body */
        $body = json_decode($response->body, true);
        $this->assertSame('Invalid username', $body['error']);
        $this->assertArrayHasKey('field_errors', $body);
        $this->assertArrayHasKey('username', $body['field_errors']);
    }

    public function testCreateValidationEmailTaken(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->once())
            ->method('emailExists')
            ->with('alice@example.com')
            ->willReturn(true); // email already taken

        $controller = new AdminUserController($repo);
        $response = $controller->create($this->makeRequest([
            'username' => 'alice',
            'email' => 'alice@example.com',
            'password' => 'securepassword123',
        ]));

        $this->assertSame(400, $response->statusCode);
        /** @var array{error: mixed, field_errors: array<string, mixed>} $body */
        $body = json_decode($response->body, true);
        $this->assertSame('That email address is already in use', $body['error']);
        $this->assertArrayHasKey('field_errors', $body);
        $this->assertArrayHasKey('email', $body['field_errors']);
    }

    public function testCreateValidationWeakPassword(): void
    {
        $repo = $this->createMock(UserRepository::class);
        // emailExists should NOT be called because validation fails first
        $repo->expects($this->never())->method('emailExists');

        $controller = new AdminUserController($repo);
        $response = $controller->create($this->makeRequest([
            'username' => 'alice',
            'email' => 'alice@example.com',
            'password' => 'short', // too short
        ]));

        $this->assertSame(400, $response->statusCode);
        /** @var array{error: mixed, field_errors: array<string, mixed>} $body */
        $body = json_decode($response->body, true);
        $this->assertSame('Invalid password', $body['error']);
        $this->assertArrayHasKey('field_errors', $body);
        $this->assertArrayHasKey('password', $body['field_errors']);
    }

    // ─────────────────────────────────────────────────────────────────
    // update()
    // ─────────────────────────────────────────────────────────────────

    public function testUpdateHappyPath(): void
    {
        $existingUser = ['id' => '1', 'username' => 'alice', 'email' => 'alice@example.com', 'is_admin' => 1];

        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->once())
            ->method('findById')
            ->with('1')
            ->willReturn($existingUser);
        // No email uniqueness conflict (email not changed)
        $repo->expects($this->never())->method('emailExists');
        $repo->expects($this->once())
            ->method('update')
            ->with('1', ['username' => 'alice_updated']);

        $controller = new AdminUserController($repo);
        $response = $controller->update($this->makeRequest([
            'username' => 'alice_updated',
        ]), ['id' => '1']);

        $this->assertSame(200, $response->statusCode);
        /** @var array<string, mixed> */
        $body = json_decode($response->body, true);
        $this->assertSame('User updated successfully.', $body['message']);
    }

    public function testUpdateNotFound(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->once())
            ->method('findById')
            ->with('999')
            ->willReturn(null);

        $controller = new AdminUserController($repo);
        $response = $controller->update($this->makeRequest(['username' => 'newname']), ['id' => '999']);

        $this->assertSame(404, $response->statusCode);
    }

    public function testUpdateEmailTakenOnChange(): void
    {
        $existingUser = ['id' => '1', 'username' => 'alice', 'email' => 'alice@example.com', 'is_admin' => 1];

        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->once())
            ->method('findById')
            ->with('1')
            ->willReturn($existingUser);
        $repo->expects($this->once())
            ->method('emailExists')
            ->with('bob@example.com', '1') // excludeId = current user id (UUID string)
            ->willReturn(true); // email already taken by another user

        $controller = new AdminUserController($repo);
        $response = $controller->update($this->makeRequest([
            'email' => 'bob@example.com',
        ]), ['id' => '1']);

        $this->assertSame(400, $response->statusCode);
        /** @var array<string, mixed> */
        $body = json_decode($response->body, true);
        $this->assertSame('That email address is already in use', $body['error']);
    }

    public function testUpdatePasswordUpdated(): void
    {
        $existingUser = ['id' => '1', 'username' => 'alice', 'email' => 'alice@example.com', 'is_admin' => 1];

        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->once())
            ->method('findById')
            ->with('1')
            ->willReturn($existingUser);
        // HASH-ONCE law: update() receives the PLAINTEXT — hashing belongs to
        // the repository (UserRepository::update() runs password_hash() and
        // stamps M-1 revocation itself). Pre-hashing here stored
        // argon2(argon2(plaintext)) and the user could never log in again.
        // The prior version of this test asserted password_verify() on the
        // captured argument — i.e. it pinned the WRONG contract; that is the
        // encoded bug the 2026-11-03 review (server__srphp, Critical) named.
        $repo->expects($this->once())
            ->method('update')
            ->with('1', $this->callback(fn (array $data): bool => ($data['password'] ?? null) === 'newpassword123'));

        $controller = new AdminUserController($repo);
        $response = $controller->update($this->makeRequest([
            'password' => 'newpassword123',
        ]), ['id' => '1']);

        $this->assertSame(200, $response->statusCode);
    }

    // ─────────────────────────────────────────────────────────────────
    // delete()
    // ─────────────────────────────────────────────────────────────────

    public function testDeleteHappyPath(): void
    {
        $user = ['id' => '2', 'username' => 'bob', 'email' => 'bob@example.com', 'is_admin' => 0];
        $this->setCurrentUser('1'); // admin 1 is deleting user 2

        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->once())
            ->method('findById')
            ->with('2')
            ->willReturn($user);
        // Not an admin, so no last-admin check
        $repo->expects($this->never())->method('countUsers');
        $repo->expects($this->once())
            ->method('delete')
            ->with('2');

        $controller = new AdminUserController($repo);
        $response = $controller->delete($this->makeRequest(), ['id' => '2']);

        $this->assertSame(200, $response->statusCode);
        /** @var array<string, mixed> */
        $body = json_decode($response->body, true);
        $this->assertSame('User deleted successfully.', $body['message']);

        $this->clearCurrentUser();
    }

    public function testDeleteNotFound(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->once())
            ->method('findById')
            ->with('999')
            ->willReturn(null);

        $controller = new AdminUserController($repo);
        $response = $controller->delete($this->makeRequest(), ['id' => '999']);

        $this->assertSame(404, $response->statusCode);
    }

    public function testDeleteCannotDeleteOwnAccount(): void
    {
        $this->setCurrentUser('1');

        $user = ['id' => '1', 'username' => 'admin', 'email' => 'admin@example.com', 'is_admin' => 1];

        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->once())
            ->method('findById')
            ->with('1')
            ->willReturn($user);
        // delete() should NOT be called
        $repo->expects($this->never())->method('delete');

        $controller = new AdminUserController($repo);
        $response = $controller->delete($this->makeRequest(), ['id' => '1']);

        $this->assertSame(400, $response->statusCode);
        /** @var array<string, mixed> */
        $body = json_decode($response->body, true);
        $this->assertSame('Cannot delete your own account', $body['error']);

        $this->clearCurrentUser();
    }

    public function testDeleteCannotDeleteLastAdmin(): void
    {
        $this->setCurrentUser('1');

        $user = ['id' => '2', 'username' => 'admin2', 'email' => 'admin2@example.com', 'is_admin' => 1];

        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->once())
            ->method('findById')
            ->with('2')
            ->willReturn($user);
        $repo->expects($this->once())
            ->method('countUsers')
            ->with('is_admin = 1')
            ->willReturn(1); // only 1 admin (the one being deleted)
        // delete() should NOT be called
        $repo->expects($this->never())->method('delete');

        $controller = new AdminUserController($repo);
        $response = $controller->delete($this->makeRequest(), ['id' => '2']);

        $this->assertSame(400, $response->statusCode);
        /** @var array<string, mixed> */
        $body = json_decode($response->body, true);
        $this->assertSame('Cannot delete the last admin', $body['error']);

        $this->clearCurrentUser();
    }

    // ─────────────────────────────────────────────────────────────────
    // setAdmin()
    // ─────────────────────────────────────────────────────────────────

    public function testSetAdminPromoteHappyPath(): void
    {
        $user = ['id' => '2', 'username' => 'bob', 'email' => 'bob@example.com', 'is_admin' => 0];

        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->once())
            ->method('findById')
            ->with('2')
            ->willReturn($user);
        $repo->expects($this->once())
            ->method('setAdmin')
            ->with('2', true);

        $controller = new AdminUserController($repo);
        $response = $controller->setAdmin($this->makeRequest(['is_admin' => true]), ['id' => '2']);

        $this->assertSame(200, $response->statusCode);
        /** @var array<string, mixed> */
        $body = json_decode($response->body, true);
        $this->assertSame('User admin status updated successfully.', $body['message']);
    }

    public function testSetAdminDemoteHappyPath(): void
    {
        $this->setCurrentUser('1');

        $user = ['id' => '2', 'username' => 'admin2', 'email' => 'admin2@example.com', 'is_admin' => 1];

        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->once())
            ->method('findById')
            ->with('2')
            ->willReturn($user);
        // countUsers should be called when demoting an admin
        $repo->expects($this->once())
            ->method('countUsers')
            ->with('is_admin = 1')
            ->willReturn(2); // 2 admins, so demoting one leaves 1
        $repo->expects($this->once())
            ->method('setAdmin')
            ->with('2', false);

        $controller = new AdminUserController($repo);
        $response = $controller->setAdmin($this->makeRequest(['is_admin' => false]), ['id' => '2']);

        $this->assertSame(200, $response->statusCode);

        $this->clearCurrentUser();
    }

    public function testSetAdminCannotDemoteLastAdmin(): void
    {
        $this->setCurrentUser('1');

        $user = ['id' => '2', 'username' => 'admin2', 'email' => 'admin2@example.com', 'is_admin' => 1];

        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->once())
            ->method('findById')
            ->with('2')
            ->willReturn($user);
        $repo->expects($this->once())
            ->method('countUsers')
            ->with('is_admin = 1')
            ->willReturn(1); // only 1 admin
        // setAdmin() should NOT be called
        $repo->expects($this->never())->method('setAdmin');

        $controller = new AdminUserController($repo);
        $response = $controller->setAdmin($this->makeRequest(['is_admin' => false]), ['id' => '2']);

        $this->assertSame(400, $response->statusCode);
        /** @var array<string, mixed> */
        $body = json_decode($response->body, true);
        $this->assertSame('Cannot demote the last admin', $body['error']);

        $this->clearCurrentUser();
    }

    public function testSetAdminCannotDemoteSelf(): void
    {
        $this->setCurrentUser('1');

        $user = ['id' => '1', 'username' => 'admin', 'email' => 'admin@example.com', 'is_admin' => 1];

        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->once())
            ->method('findById')
            ->with('1')
            ->willReturn($user);
        // setAdmin() should NOT be called
        $repo->expects($this->never())->method('setAdmin');

        $controller = new AdminUserController($repo);
        $response = $controller->setAdmin($this->makeRequest(['is_admin' => false]), ['id' => '1']);

        $this->assertSame(400, $response->statusCode);
        /** @var array<string, mixed> */
        $body = json_decode($response->body, true);
        $this->assertSame('Cannot demote yourself', $body['error']);

        $this->clearCurrentUser();
    }

    public function testSetAdminNotFound(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->once())
            ->method('findById')
            ->with('999')
            ->willReturn(null);

        $controller = new AdminUserController($repo);
        $response = $controller->setAdmin($this->makeRequest(['is_admin' => true]), ['id' => '999']);

        $this->assertSame(404, $response->statusCode);
    }

    // ─────────────────────────────────────────────────────────────────
    // resetPassword()
    // ─────────────────────────────────────────────────────────────────

    /**
     * S-server-once-33 (finding phlix-server-once-002): the happy path now
     * EMAILS the single-use token. The pre-33 era pinned the dead state —
     * 'reset token issued' as the whole story with the plaintext token never
     * leaving the process — which was a lockout trap and is gone. This pins
     * the shipped truth: hashed token + ~15-min expiry + latch at rest, the
     * SAME plaintext token inside the delivered wire (hash-to-wire verified),
     * revocation deferred until after confirmed delivery, message-only body.
     */
    public function testResetPasswordEmailsTheTokenAndLatchesTheAccount(): void
    {
        $user = ['id' => '1', 'username' => 'alice', 'email' => 'alice@example.com', 'is_admin' => 1];
        $wires = [];
        $storedHash = null;

        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->once())->method('findById')->with('1')->willReturn($user);
        $repo->expects($this->once())
            ->method('setPasswordResetToken')
            ->with(
                '1',
                $this->callback(function (string $hashedToken) use (&$storedHash): bool {
                    $storedHash = $hashedToken;
                    return str_starts_with($hashedToken, '$argon2id$');
                }),
                $this->callback(function (int $expiresAt): bool {
                    return $expiresAt > time() + 800 && $expiresAt <= time() + 900;
                })
            );
        $repo->expects($this->once())->method('setMustChangePassword')->with('1', true);
        // Delivery succeeded: there is nothing to unwind.
        $repo->expects($this->never())->method('clearPasswordResetToken');

        $authManager = $this->createMock(AuthManager::class);
        $authManager->expects($this->once())
            ->method('revokeUserTokens')
            ->with('1', 'password_reset_issued');

        $controller = new AdminUserController($repo, $authManager, $this->mailer($wires, true, true));
        $response = $controller->resetPassword($this->makeRequest(), ['id' => '1']);

        $this->assertSame(200, $response->statusCode);
        /** @var array{message: string} $body */
        $body = json_decode($response->body, true);
        $this->assertArrayHasKey('message', $body);
        $this->assertArrayNotHasKey('new_password', $body);
        $this->assertStringContainsString('Password reset email sent', $body['message']);

        $this->assertCount(1, $wires, 'the token must reach exactly one delivered wire');
        $this->assertSame('alice@example.com', $wires[0]['envelope_to']);
        $sections = explode("\r\n\r\n", (string) $wires[0]['body']);
        $section = (string) ($sections[1] ?? '');
        $cut = strpos($section, "\r\n--");
        if ($cut !== false) {
            $section = substr($section, 0, $cut);
        }
        $plain = (string) base64_decode(str_replace(["\r\n", "\n", ' ', "\t"], '', $section), true);
        $this->assertNotSame('', $plain, 'the plain MIME part must strict-decode');
        $this->assertStringContainsString('/api/v1/auth/reset-password', $plain, 'the email must name the redeem endpoint');
        $this->assertSame(1, preg_match('/^ {4}(\S+)$/m', $plain, $tokenMatch), 'the plain part must carry the token line');
        $this->assertTrue(
            PasswordHasher::verify($tokenMatch[1], (string) $storedHash),
            'the emailed token must be exactly the secret that was hashed at rest'
        );
    }

    /**
     * S-server-once-33 fail-closed law, arm 1: an unconfigured sender makes
     * the endpoint REFUSE before any state change — no latch, no token, no
     * revocation. This is the structural end of the lockout trap.
     */
    public function testResetPasswordRefusesWithoutLatchingWhenSenderUnconfigured(): void
    {
        $user = ['id' => '1', 'username' => 'alice', 'email' => 'alice@example.com'];
        $wires = [];

        $repo = $this->createMock(UserRepository::class);
        $repo->method('findById')->willReturn($user);
        $repo->expects($this->never())->method('setPasswordResetToken');
        $repo->expects($this->never())->method('setMustChangePassword');

        $authManager = $this->createMock(AuthManager::class);
        $authManager->expects($this->never())->method('revokeUserTokens');

        $controller = new AdminUserController($repo, $authManager, $this->mailer($wires, false, true));
        $response = $controller->resetPassword($this->makeRequest(), ['id' => '1']);

        $this->assertSame(500, $response->statusCode);
        /** @var array{error: string} $body */
        $body = json_decode($response->body, true);
        $this->assertStringContainsString('newsletter.from_email', $body['error']);
        $this->assertStringContainsString('bin/phlix user:reset-password', $body['error']);
        $this->assertSame([], $wires);
    }

    /**
     * Same refuse law with the mailer entirely absent (no-container fallback
     * shape — PHP-DI skips the optional parameter): the answer still names
     * the fix, and still changes nothing.
     */
    public function testResetPasswordRefusesWithoutMailerBound(): void
    {
        $user = ['id' => '1', 'username' => 'alice', 'email' => 'alice@example.com'];

        $repo = $this->createMock(UserRepository::class);
        $repo->method('findById')->willReturn($user);
        $repo->expects($this->never())->method('setPasswordResetToken');
        $repo->expects($this->never())->method('setMustChangePassword');

        $controller = new AdminUserController($repo);
        $response = $controller->resetPassword($this->makeRequest(), ['id' => '1']);

        $this->assertSame(500, $response->statusCode);
        /** @var array{error: string} $body */
        $body = json_decode($response->body, true);
        $this->assertStringContainsString('newsletter.from_email', $body['error']);
    }

    /**
     * Fail-closed law, arm 2: a configured sender but no address ON FILE is
     * equally undeliverable — refuse with the CLI pointer, persist nothing.
     */
    public function testResetPasswordRefusesWhenUserHasNoEmailOnFile(): void
    {
        $user = ['id' => '1', 'username' => 'alice', 'email' => null];
        $wires = [];

        $repo = $this->createMock(UserRepository::class);
        $repo->method('findById')->willReturn($user);
        $repo->expects($this->never())->method('setPasswordResetToken');
        $repo->expects($this->never())->method('setMustChangePassword');

        $controller = new AdminUserController($repo, null, $this->mailer($wires, true, true));
        $response = $controller->resetPassword($this->makeRequest(), ['id' => '1']);

        $this->assertSame(500, $response->statusCode);
        /** @var array{error: string} $body */
        $body = json_decode($response->body, true);
        $this->assertStringContainsString('no email address on file', $body['error']);
        $this->assertSame([], $wires);
    }

    /**
     * Fail-closed law, arm 3 (the unwind): the transport refused the wire
     * AFTER the latch writes ran — both writes must be reversed, the answer
     * is 500, and session revocation must NOT have fired (a reset that did
     * not happen never kills live sessions).
     */
    public function testResetPasswordUnwindsWhenDeliveryFails(): void
    {
        $user = ['id' => '1', 'username' => 'alice', 'email' => 'alice@example.com'];
        $wires = [];
        $latchWrites = [];

        $repo = $this->createMock(UserRepository::class);
        $repo->method('findById')->willReturn($user);
        $repo->expects($this->once())->method('setPasswordResetToken');
        $repo->expects($this->exactly(2))
            ->method('setMustChangePassword')
            ->willReturnCallback(function (string $id, bool $value) use (&$latchWrites): void {
                $latchWrites[] = [$id, $value];
            });
        $repo->expects($this->once())->method('clearPasswordResetToken')->with('1');

        $authManager = $this->createMock(AuthManager::class);
        $authManager->expects($this->never())->method('revokeUserTokens');

        $controller = new AdminUserController($repo, $authManager, $this->mailer($wires, true, false));
        $response = $controller->resetPassword($this->makeRequest(), ['id' => '1']);

        $this->assertSame(500, $response->statusCode);
        /** @var array{error: string} $body */
        $body = json_decode($response->body, true);
        $this->assertStringContainsString('could not be delivered', $body['error']);
        $this->assertStringContainsString('bin/phlix user:reset-password alice', $body['error']);
        $this->assertSame(
            [['1', true], ['1', false]],
            $latchWrites,
            'the latch must be set for the send and unwound after the failure, in that order'
        );
        $this->assertCount(1, $wires, 'the failed transport attempt is itself the evidence');
    }

    public function testResetPasswordNotFound(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->once())
            ->method('findById')
            ->with('999')
            ->willReturn(null);

        $controller = new AdminUserController($repo);
        $response = $controller->resetPassword($this->makeRequest(), ['id' => '999']);

        $this->assertSame(404, $response->statusCode);
    }

    // ─────────────────────────────────────────────────────────────────
    // list(?status=) filter (S1)
    // ─────────────────────────────────────────────────────────────────

    public function testListFiltersByPendingStatus(): void
    {
        $pending = [
            ['id' => '3', 'username' => 'nina', 'email' => 'nina@example.com', 'status' => 'pending'],
        ];

        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->once())
            ->method('listByStatus')
            ->with('pending')
            ->willReturn($pending);
        // The unfiltered findAll() must NOT be used when a valid status is given.
        $repo->expects($this->never())->method('findAll');

        $request = new Request();
        $request->query = ['status' => 'pending'];

        $controller = new AdminUserController($repo);
        $response = $controller->list($request);

        $this->assertSame(200, $response->statusCode);
        /** @var array{users: list<array<string, mixed>>} $body */
        $body = json_decode($response->body, true);
        $this->assertCount(1, $body['users']);
        $this->assertSame('pending', $body['users'][0]['status']);
    }

    public function testListIgnoresInvalidStatusAndReturnsAll(): void
    {
        $all = [
            ['id' => '1', 'username' => 'alice', 'status' => 'active'],
            ['id' => '2', 'username' => 'bob', 'status' => 'disabled'],
        ];

        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->once())->method('findAll')->willReturn($all);
        $repo->expects($this->never())->method('listByStatus');

        $request = new Request();
        $request->query = ['status' => 'banana'];

        $controller = new AdminUserController($repo);
        $response = $controller->list($request);

        $this->assertSame(200, $response->statusCode);
        /** @var array{users: list<array<string, mixed>>} $body */
        $body = json_decode($response->body, true);
        $this->assertCount(2, $body['users']);
    }

    // ─────────────────────────────────────────────────────────────────
    // list() server-side pagination (S-ui-admin-28 server leg)
    // ─────────────────────────────────────────────────────────────────

    public function testListPaginatedModeQueriesWindowAndReportsTotal(): void
    {
        $page = [
            ['id' => '1', 'username' => 'alice', 'status' => 'active'],
            ['id' => '2', 'username' => 'bob', 'status' => 'active'],
        ];

        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->once())
            ->method('countForList')
            ->with(null)
            ->willReturn(11);
        $repo->expects($this->once())
            ->method('listPage')
            ->with(null, 2, 4)
            ->willReturn($page);
        $repo->expects($this->never())->method('findAll');
        $repo->expects($this->never())->method('listByStatus');

        $request = new Request();
        $request->query = ['limit' => '2', 'offset' => '4'];

        $controller = new AdminUserController($repo);
        $response = $controller->list($request);

        $this->assertSame(200, $response->statusCode);
        /** @var array{users: list<array<string, mixed>>, pagination: array<string, int>} $body */
        $body = json_decode($response->body, true);
        $this->assertSame($page, $body['users']);
        $this->assertSame(['limit' => 2, 'offset' => 4, 'total' => 11, 'count' => 2], $body['pagination']);
    }

    public function testListPaginatedModeHonoursStatusFilter(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->once())
            ->method('countForList')
            ->with('pending')
            ->willReturn(1);
        $repo->expects($this->once())
            ->method('listPage')
            ->with('pending', 5, 0)
            ->willReturn([['id' => '3', 'username' => 'nina', 'status' => 'pending']]);

        $request = new Request();
        $request->query = ['status' => 'pending', 'limit' => '5'];

        $controller = new AdminUserController($repo);
        $body = json_decode($controller->list($request)->body, true);

        $this->assertSame(['limit' => 5, 'offset' => 0, 'total' => 1, 'count' => 1], $body['pagination']);
    }

    public function testListPaginatedModeIgnoresInvalidStatusFilter(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->once())->method('countForList')->with(null)->willReturn(0);
        // Only `offset` given: limit falls back to PageLimit::DEFAULT (50).
        $repo->expects($this->once())->method('listPage')->with(null, 50, 3)->willReturn([]);

        $request = new Request();
        $request->query = ['status' => 'banana', 'offset' => '3'];

        $controller = new AdminUserController($repo);
        $body = json_decode($controller->list($request)->body, true);

        $this->assertSame([], $body['users']);
        $this->assertSame(['limit' => 50, 'offset' => 3, 'total' => 0, 'count' => 0], $body['pagination']);
    }

    public function testListPaginatedModeClampsOversizedLimitAtTheBoundary(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->once())->method('countForList')->willReturn(0);
        $repo->expects($this->once())
            ->method('listPage')
            // queryPageSize clamps to PageLimit::MAX (100) before the repo sees it.
            ->with(null, 100, 0)
            ->willReturn([]);

        $request = new Request();
        $request->query = ['limit' => '100000'];

        $controller = new AdminUserController($repo);
        $body = json_decode($controller->list($request)->body, true);

        $this->assertSame(100, $body['pagination']['limit']);
    }

    public function testListLegacyModeKeepsFullFetchAndMirrorsPagination(): void
    {
        $all = [
            ['id' => '1', 'username' => 'alice', 'status' => 'active'],
            ['id' => '2', 'username' => 'bob', 'status' => 'disabled'],
        ];

        $repo = $this->createMock(UserRepository::class);
        // Back-compat law (admin-046): no limit/offset keys => the pre-existing
        // seam is used verbatim; the new query methods are never touched.
        $repo->expects($this->once())->method('findAll')->willReturn($all);
        $repo->expects($this->never())->method('listPage');
        $repo->expects($this->never())->method('countForList');

        $request = new Request();
        $request->query = [];

        $controller = new AdminUserController($repo);
        $body = json_decode($controller->list($request)->body, true);

        $this->assertSame($all, $body['users']);
        $this->assertSame(['limit' => 2, 'offset' => 0, 'total' => 2, 'count' => 2], $body['pagination']);
    }

    // ─────────────────────────────────────────────────────────────────
    // approve() (S1)
    // ─────────────────────────────────────────────────────────────────

    public function testApproveSetsStatusActive(): void
    {
        $user = ['id' => '3', 'username' => 'nina', 'status' => 'pending'];

        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->once())->method('findById')->with('3')->willReturn($user);
        $repo->expects($this->once())->method('setStatus')->with('3', 'active');

        $controller = new AdminUserController($repo);
        $response = $controller->approve($this->makeRequest(), ['id' => '3']);

        $this->assertSame(200, $response->statusCode);
        /** @var array<string, mixed> */
        $body = json_decode($response->body, true);
        $this->assertSame('User approved successfully', $body['message']);
    }

    public function testApproveNotFound(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->once())->method('findById')->with('999')->willReturn(null);
        $repo->expects($this->never())->method('setStatus');

        $controller = new AdminUserController($repo);
        $response = $controller->approve($this->makeRequest(), ['id' => '999']);

        $this->assertSame(404, $response->statusCode);
    }

    // ─────────────────────────────────────────────────────────────────
    // disable() (S1)
    // ─────────────────────────────────────────────────────────────────

    public function testDisableSetsStatusDisabled(): void
    {
        $this->setCurrentUser('1');
        $user = ['id' => '3', 'username' => 'nina', 'status' => 'active', 'is_admin' => 0];

        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->once())->method('findById')->with('3')->willReturn($user);
        $repo->expects($this->once())->method('setStatus')->with('3', 'disabled');

        $controller = new AdminUserController($repo);
        $response = $controller->disable($this->makeRequest(), ['id' => '3']);

        $this->assertSame(200, $response->statusCode);
        /** @var array<string, mixed> */
        $body = json_decode($response->body, true);
        $this->assertSame('User disabled successfully.', $body['message']);

        $this->clearCurrentUser();
    }

    public function testDisableNotFound(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->once())->method('findById')->with('999')->willReturn(null);
        $repo->expects($this->never())->method('setStatus');

        $controller = new AdminUserController($repo);
        $response = $controller->disable($this->makeRequest(), ['id' => '999']);

        $this->assertSame(404, $response->statusCode);
    }

    public function testDisableCannotDisableOwnAccount(): void
    {
        $this->setCurrentUser('1');
        $user = ['id' => '1', 'username' => 'admin', 'status' => 'active', 'is_admin' => 1];

        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->once())->method('findById')->with('1')->willReturn($user);
        $repo->expects($this->never())->method('setStatus');

        $controller = new AdminUserController($repo);
        $response = $controller->disable($this->makeRequest(), ['id' => '1']);

        $this->assertSame(400, $response->statusCode);
        /** @var array<string, mixed> */
        $body = json_decode($response->body, true);
        $this->assertSame('Cannot disable your own account', $body['error']);

        $this->clearCurrentUser();
    }

    public function testDisableCannotDisableLastAdmin(): void
    {
        $this->setCurrentUser('1');
        $user = ['id' => '2', 'username' => 'admin2', 'status' => 'active', 'is_admin' => 1];

        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->once())->method('findById')->with('2')->willReturn($user);
        $repo->expects($this->once())->method('countUsers')->with('is_admin = 1')->willReturn(1);
        $repo->expects($this->never())->method('setStatus');

        $controller = new AdminUserController($repo);
        $response = $controller->disable($this->makeRequest(), ['id' => '2']);

        $this->assertSame(400, $response->statusCode);
        /** @var array<string, mixed> */
        $body = json_decode($response->body, true);
        $this->assertSame('Cannot disable the last admin', $body['error']);

        $this->clearCurrentUser();
    }

    // ─────────────────────────────────────────────────────────────────
    // reject() (S1)
    // ─────────────────────────────────────────────────────────────────

    public function testRejectDeletesPendingUser(): void
    {
        $user = ['id' => '3', 'username' => 'nina', 'status' => 'pending'];

        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->once())->method('findById')->with('3')->willReturn($user);
        $repo->expects($this->once())->method('delete')->with('3');

        $controller = new AdminUserController($repo);
        $response = $controller->reject($this->makeRequest(), ['id' => '3']);

        $this->assertSame(200, $response->statusCode);
        /** @var array<string, mixed> */
        $body = json_decode($response->body, true);
        $this->assertSame('Request declined.', $body['message']);
    }

    public function testRejectNotFound(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->once())->method('findById')->with('999')->willReturn(null);
        $repo->expects($this->never())->method('delete');

        $controller = new AdminUserController($repo);
        $response = $controller->reject($this->makeRequest(), ['id' => '999']);

        $this->assertSame(404, $response->statusCode);
    }

    public function testRejectRefusesNonPendingUser(): void
    {
        $user = ['id' => '3', 'username' => 'nina', 'status' => 'active'];

        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->once())->method('findById')->with('3')->willReturn($user);
        $repo->expects($this->never())->method('delete');

        $controller = new AdminUserController($repo);
        $response = $controller->reject($this->makeRequest(), ['id' => '3']);

        $this->assertSame(400, $response->statusCode);
        /** @var array{error: string} $body */
        $body = json_decode($response->body, true);
        $this->assertStringContainsString('pending', $body['error']);
    }

    // ─────────────────────────────────────────────────────────────────
    // SV-2.7: AuthManager user-status cache invalidation wiring
    //
    // Every action here that mutates a user's `status` column must
    // immediately invalidate AuthManager's in-worker status cache so a
    // status change takes effect on THIS worker's very next request for
    // that user, instead of waiting out the cache TTL. All other tests in
    // this file construct the controller with no AuthManager (the default
    // null) and already prove that omission is a harmless no-op (the
    // nullsafe `?->` call), so these tests only need to cover the
    // "AuthManager IS wired" side.
    // ─────────────────────────────────────────────────────────────────

    public function testApproveInvalidatesAuthManagerUserStatusCache(): void
    {
        $user = ['id' => '3', 'username' => 'nina', 'status' => 'pending'];

        $repo = $this->createMock(UserRepository::class);
        $repo->method('findById')->with('3')->willReturn($user);
        $repo->expects($this->once())->method('setStatus')->with('3', 'active');

        $authManager = $this->createMock(AuthManager::class);
        $authManager->expects($this->once())
            ->method('invalidateUserStatusCache')
            ->with('3');

        $controller = new AdminUserController($repo, $authManager);
        $response = $controller->approve($this->makeRequest(), ['id' => '3']);

        $this->assertSame(200, $response->statusCode);
    }

    public function testDisableInvalidatesAuthManagerUserStatusCache(): void
    {
        $this->setCurrentUser('1');
        $user = ['id' => '3', 'username' => 'nina', 'status' => 'active', 'is_admin' => 0];

        $repo = $this->createMock(UserRepository::class);
        $repo->method('findById')->with('3')->willReturn($user);
        $repo->expects($this->once())->method('setStatus')->with('3', 'disabled');

        $authManager = $this->createMock(AuthManager::class);
        $authManager->expects($this->once())
            ->method('invalidateUserStatusCache')
            ->with('3');

        $controller = new AdminUserController($repo, $authManager);
        $response = $controller->disable($this->makeRequest(), ['id' => '3']);

        $this->assertSame(200, $response->statusCode);
        $this->clearCurrentUser();
    }

    public function testDisableDoesNotInvalidateWhenBlockedByLastAdminGuard(): void
    {
        $this->setCurrentUser('1');
        $user = ['id' => '2', 'username' => 'admin2', 'status' => 'active', 'is_admin' => 1];

        $repo = $this->createMock(UserRepository::class);
        $repo->method('findById')->with('2')->willReturn($user);
        $repo->method('countUsers')->with('is_admin = 1')->willReturn(1);
        $repo->expects($this->never())->method('setStatus');

        $authManager = $this->createMock(AuthManager::class);
        $authManager->expects($this->never())->method('invalidateUserStatusCache');

        $controller = new AdminUserController($repo, $authManager);
        $response = $controller->disable($this->makeRequest(), ['id' => '2']);

        $this->assertSame(400, $response->statusCode);
        $this->clearCurrentUser();
    }

    public function testRejectInvalidatesAuthManagerUserStatusCache(): void
    {
        $user = ['id' => '3', 'username' => 'nina', 'status' => 'pending'];

        $repo = $this->createMock(UserRepository::class);
        $repo->method('findById')->with('3')->willReturn($user);
        $repo->expects($this->once())->method('delete')->with('3');

        $authManager = $this->createMock(AuthManager::class);
        $authManager->expects($this->once())
            ->method('invalidateUserStatusCache')
            ->with('3');

        $controller = new AdminUserController($repo, $authManager);
        $response = $controller->reject($this->makeRequest(), ['id' => '3']);

        $this->assertSame(200, $response->statusCode);
    }

    public function testDeleteInvalidatesAuthManagerUserStatusCache(): void
    {
        $user = ['id' => '2', 'username' => 'bob', 'email' => 'bob@example.com', 'is_admin' => 0];
        $this->setCurrentUser('1');

        $repo = $this->createMock(UserRepository::class);
        $repo->method('findById')->with('2')->willReturn($user);
        $repo->expects($this->once())->method('delete')->with('2');

        $authManager = $this->createMock(AuthManager::class);
        $authManager->expects($this->once())
            ->method('invalidateUserStatusCache')
            ->with('2');

        $controller = new AdminUserController($repo, $authManager);
        $response = $controller->delete($this->makeRequest(), ['id' => '2']);

        $this->assertSame(200, $response->statusCode);
        $this->clearCurrentUser();
    }
}
