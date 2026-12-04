<?php

/**
 * Phlix media server component: Auth.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Auth;

use Phlix\Auth\PasswordHasher;
use Phlix\Auth\UserRepository;
use Phlix\Server\Http\Controllers\Auth\PasswordResetController;
use Phlix\Server\Http\Request;
use PHPUnit\Framework\TestCase;

/**
 * S-server-once-33 (finding phlix-server-once-002): unit pins for the public
 * redemption leg and the authenticated self-change leg.
 *
 * The redemption contract this locks in:
 * - every unauthenticated failure arm (unknown account, no token on file,
 *   expired, wrong token, lost consume race) answers the SAME generic 400
 *   body — the endpoint is not an account/token oracle;
 * - the password-policy rejection only ever fires AFTER the token verifies,
 *   so a wrong token can never probe password rules either;
 * - success routes through UserRepository::completePasswordReset(), the one
 *   atomic write (hash + latch clear + session revocation + token NULL in a
 *   single UPDATE) — the redeem leg must not re-issue token columns or
 *   clear the latch through separate writes.
 *
 * The self-change contract: it proves the current password before writing,
 * answers a bare 401 for a bad one, and success goes through
 * UserRepository::update() (the estate's revocation choke point) while
 * clearing any outstanding reset latch alongside.
 *
 * @package Phlix\Tests\Unit\Auth
 * @since   2026-12-04
 */
final class PasswordResetRedemptionTest extends TestCase
{
    private const GENERIC_400 = '{"error":"Invalid or expired reset token"}';

    private function request(array $body): Request
    {
        $request = new Request();
        $request->body = $body;
        return $request;
    }

    /**
     * @return array<string, string> A raw user row shaped like findById output.
     */
    private function userRow(): array
    {
        return ['id' => 'u-1', 'username' => 'alice', 'email' => 'alice@example.com'];
    }

    public function testRedeemRejectsUnknownAccountWithoutTouchingResetState(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->once())->method('findByUsername')->with('ghost')->willReturn(null);
        $repo->expects($this->once())->method('findByEmail')->with('ghost')->willReturn(null);
        $repo->expects($this->never())->method('getPasswordResetData');
        $repo->expects($this->never())->method('completePasswordReset');

        $response = (new PasswordResetController($repo))->redeem(
            $this->request(['identifier' => 'ghost', 'token' => 'whatever', 'password' => 'GoodPassword123']),
            []
        );

        $this->assertSame(400, $response->statusCode);
        $this->assertSame(self::GENERIC_400, $response->body);
    }

    public function testRedeemRejectsWhenNoTokenIsOnFile(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('findByUsername')->willReturn($this->userRow());
        $repo->method('getPasswordResetData')->with('u-1')->willReturn(null);
        $repo->expects($this->never())->method('completePasswordReset');

        $response = (new PasswordResetController($repo))->redeem(
            $this->request(['identifier' => 'alice', 'token' => 'whatever', 'password' => 'GoodPassword123']),
            []
        );

        $this->assertSame(400, $response->statusCode);
        $this->assertSame(self::GENERIC_400, $response->body);
    }

    public function testRedeemRejectsExpiredTokenBeforeAnyVerification(): void
    {
        $plain = 'a-real-token-value';
        $repo = $this->createMock(UserRepository::class);
        $repo->method('findByUsername')->willReturn($this->userRow());
        $repo->method('getPasswordResetData')->willReturn([
            'token' => PasswordHasher::hash($plain),
            'expires_at' => time() - 1,
        ]);
        $repo->expects($this->never())->method('completePasswordReset');

        $response = (new PasswordResetController($repo))->redeem(
            $this->request(['identifier' => 'alice', 'token' => $plain, 'password' => 'GoodPassword123']),
            []
        );

        $this->assertSame(400, $response->statusCode);
        $this->assertSame(self::GENERIC_400, $response->body);
    }

    public function testRedeemRejectsWrongToken(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('findByUsername')->willReturn($this->userRow());
        $repo->method('getPasswordResetData')->willReturn([
            'token' => PasswordHasher::hash('the-issued-token'),
            'expires_at' => time() + 900,
        ]);
        $repo->expects($this->never())->method('completePasswordReset');

        $response = (new PasswordResetController($repo))->redeem(
            $this->request(['identifier' => 'alice', 'token' => 'the-wrong-token', 'password' => 'GoodPassword123']),
            []
        );

        $this->assertSame(400, $response->statusCode);
        $this->assertSame(self::GENERIC_400, $response->body);
    }

    public function testPolicyRejectionOnlyEverFollowsAVerifiedToken(): void
    {
        $plain = 'the-issued-token';
        $repo = $this->createMock(UserRepository::class);
        $repo->method('findByUsername')->willReturn($this->userRow());
        $repo->method('getPasswordResetData')->willReturn([
            'token' => PasswordHasher::hash($plain),
            'expires_at' => time() + 900,
        ]);
        $repo->expects($this->never())->method('completePasswordReset');

        $response = (new PasswordResetController($repo))->redeem(
            $this->request(['identifier' => 'alice', 'token' => $plain, 'password' => 'short']),
            []
        );

        $this->assertSame(400, $response->statusCode);
        /** @var array{error: string, field_errors: array<string, string>} $body */
        $body = json_decode($response->body, true);
        $this->assertSame('Invalid password', $body['error']);
        $this->assertArrayHasKey('password', $body['field_errors']);
        // The generic refusal copy must not leak into the policy arm either —
        // at this point the caller HAS proven token custody.
        $this->assertNotSame(self::GENERIC_400, $response->body);
    }

    public function testRedeemSuccessRoutesThroughTheSingleAtomicWrite(): void
    {
        $plain = 'the-issued-token';
        $repo = $this->createMock(UserRepository::class);
        $repo->method('findByUsername')->willReturn($this->userRow());
        $repo->method('getPasswordResetData')->willReturn([
            'token' => PasswordHasher::hash($plain),
            'expires_at' => time() + 900,
        ]);
        $repo->expects($this->once())
            ->method('completePasswordReset')
            ->with('u-1', 'GoodPassword123')
            ->willReturn(true);
        // The consume is one statement — no side-channel clear/re-mint.
        $repo->expects($this->never())->method('clearPasswordResetToken');
        $repo->expects($this->never())->method('setMustChangePassword');
        $repo->expects($this->never())->method('setPasswordResetToken');

        $response = (new PasswordResetController($repo))->redeem(
            $this->request(['identifier' => 'alice', 'token' => $plain, 'password' => 'GoodPassword123']),
            []
        );

        $this->assertSame(200, $response->statusCode);
        /** @var array{message: string} $body */
        $body = json_decode($response->body, true);
        $this->assertStringContainsString('Password reset complete', $body['message']);
        $this->assertStringNotContainsString('token', strtolower($response->body));
    }

    public function testLostConsumeRaceYieldsTheSameGenericRefusal(): void
    {
        $plain = 'the-issued-token';
        $repo = $this->createMock(UserRepository::class);
        $repo->method('findByUsername')->willReturn($this->userRow());
        $repo->method('getPasswordResetData')->willReturn([
            'token' => PasswordHasher::hash($plain),
            'expires_at' => time() + 900,
        ]);
        // A concurrent redemption won the conditional UPDATE; row count 0.
        $repo->expects($this->once())->method('completePasswordReset')->willReturn(false);

        $response = (new PasswordResetController($repo))->redeem(
            $this->request(['identifier' => 'alice', 'token' => $plain, 'password' => 'GoodPassword123']),
            []
        );

        $this->assertSame(400, $response->statusCode);
        $this->assertSame(self::GENERIC_400, $response->body);
    }

    public function testEveryUnauthenticatedFailureArmIsByteIdentical(): void
    {
        $goodHash = PasswordHasher::hash('the-issued-token');
        $bodies = [];

        // unknown account
        $ghost = $this->createMock(UserRepository::class);
        $ghost->method('findByUsername')->willReturn(null);
        $ghost->method('findByEmail')->willReturn(null);
        $bodies[] = (new PasswordResetController($ghost))->redeem(
            $this->request(['identifier' => 'ghost', 'token' => 't', 'password' => 'GoodPassword123']),
            []
        )->body;

        // no token on file
        $none = $this->createMock(UserRepository::class);
        $none->method('findByUsername')->willReturn($this->userRow());
        $none->method('getPasswordResetData')->willReturn(null);
        $bodies[] = (new PasswordResetController($none))->redeem(
            $this->request(['identifier' => 'alice', 'token' => 't', 'password' => 'GoodPassword123']),
            []
        )->body;

        // expired
        $expired = $this->createMock(UserRepository::class);
        $expired->method('findByUsername')->willReturn($this->userRow());
        $expired->method('getPasswordResetData')->willReturn(['token' => $goodHash, 'expires_at' => time() - 5]);
        $bodies[] = (new PasswordResetController($expired))->redeem(
            $this->request(['identifier' => 'alice', 'token' => 'the-issued-token', 'password' => 'GoodPassword123']),
            []
        )->body;

        // wrong token
        $wrong = $this->createMock(UserRepository::class);
        $wrong->method('findByUsername')->willReturn($this->userRow());
        $wrong->method('getPasswordResetData')->willReturn(['token' => $goodHash, 'expires_at' => time() + 900]);
        $bodies[] = (new PasswordResetController($wrong))->redeem(
            $this->request(['identifier' => 'alice', 'token' => 'nope', 'password' => 'GoodPassword123']),
            []
        )->body;

        // lost consume race
        $race = $this->createMock(UserRepository::class);
        $race->method('findByUsername')->willReturn($this->userRow());
        $race->method('getPasswordResetData')->willReturn(['token' => $goodHash, 'expires_at' => time() + 900]);
        $race->method('completePasswordReset')->willReturn(false);
        $bodies[] = (new PasswordResetController($race))->redeem(
            $this->request(['identifier' => 'alice', 'token' => 'the-issued-token', 'password' => 'GoodPassword123']),
            []
        )->body;

        foreach ($bodies as $index => $body) {
            $this->assertSame(self::GENERIC_400, $body, "failure arm {$index} must match the generic refusal byte-for-byte");
        }
    }

    public function testChangePasswordRequiresAnAuthenticatedCaller(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $request = $this->request(['current_password' => 'whatever', 'password' => 'GoodPassword123']);

        $response = (new PasswordResetController($repo))->changePassword($request, []);

        $this->assertSame(401, $response->statusCode);
    }

    public function testChangePasswordRejectsMissingFields(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->never())->method('findById');
        $request = $this->request(['password' => 'GoodPassword123']);
        $request->userId = 'u-1';

        $response = (new PasswordResetController($repo))->changePassword($request, []);

        $this->assertSame(400, $response->statusCode);
        /** @var array{error: string} $body */
        $body = json_decode($response->body, true);
        $this->assertSame('Missing required fields: current_password, password', $body['error']);
    }

    public function testChangePasswordAnswers401ForAWrongCurrentPassword(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('findById')->willReturn([
            'id' => 'u-1',
            'username' => 'alice',
            'password_hash' => PasswordHasher::hash('right-current-password'),
        ]);
        $repo->expects($this->never())->method('update');
        $request = $this->request(['current_password' => 'wrong-current-password', 'password' => 'GoodPassword123']);
        $request->userId = 'u-1';

        $response = (new PasswordResetController($repo))->changePassword($request, []);

        $this->assertSame(401, $response->statusCode);
        /** @var array{error: string} $body */
        $body = json_decode($response->body, true);
        $this->assertSame('Invalid credentials', $body['error']);
    }

    public function testChangePasswordEnforcesThePolicyOnTheNewPassword(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('findById')->willReturn([
            'id' => 'u-1',
            'username' => 'alice',
            'password_hash' => PasswordHasher::hash('right-current-password'),
        ]);
        $repo->expects($this->never())->method('update');
        $request = $this->request(['current_password' => 'right-current-password', 'password' => 'short']);
        $request->userId = 'u-1';

        $response = (new PasswordResetController($repo))->changePassword($request, []);

        $this->assertSame(400, $response->statusCode);
        /** @var array{error: string, field_errors: array<string, string>} $body */
        $body = json_decode($response->body, true);
        $this->assertSame('Invalid password', $body['error']);
        $this->assertArrayHasKey('password', $body['field_errors']);
    }

    public function testChangePasswordSuccessGoesThroughTheRevocationChokePoint(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('findById')->willReturn([
            'id' => 'u-1',
            'username' => 'alice',
            'password_hash' => PasswordHasher::hash('right-current-password'),
        ]);
        // update() is the single choke point: its password arm stamps
        // tokens_not_valid_after in the same write (M-1 law), so the caller's
        // own session dies with everyone else's — documented by the copy.
        $repo->expects($this->once())->method('update')->with('u-1', ['password' => 'GoodPassword123']);
        $repo->expects($this->once())->method('setMustChangePassword')->with('u-1', false);
        $repo->expects($this->once())->method('clearPasswordResetToken')->with('u-1');

        $request = $this->request(['current_password' => 'right-current-password', 'password' => 'GoodPassword123']);
        $request->userId = 'u-1';
        $response = (new PasswordResetController($repo))->changePassword($request, []);

        $this->assertSame(200, $response->statusCode);
        /** @var array{message: string} $body */
        $body = json_decode($response->body, true);
        $this->assertStringContainsString('signed out', $body['message']);
    }
}
