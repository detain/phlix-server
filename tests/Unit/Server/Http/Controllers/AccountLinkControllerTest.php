<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Http\Controllers;

use PHPUnit\Framework\TestCase;
use Phlix\Auth\AuthProviderRegistry;
use Phlix\Auth\UserIdentityRepository;
use Phlix\Auth\UserRepository;
use Phlix\Hub\HubJwtValidatorInterface;
use Phlix\Hub\HubUserClaims;
use Phlix\Plugins\Ldap\LdapConnection;
use Phlix\Plugins\Ldap\LdapProvider;
use Phlix\Server\Http\Controllers\AccountLinkController;
use Phlix\Server\Http\Request;

/**
 * S45 — the authenticated account-linking endpoints (list + LDAP link).
 */
final class AccountLinkControllerTest extends TestCase
{
    // -----------------------------------------------------------------------
    // GET /auth/identities
    // -----------------------------------------------------------------------

    public function test_list_requires_authentication(): void
    {
        $identities = $this->createMock(UserIdentityRepository::class);
        $identities->expects($this->never())->method('findByUserId');

        $controller = new AccountLinkController($identities, new AuthProviderRegistry());

        $request = new Request();
        // No userId set → unauthenticated.

        $response = $controller->listIdentities($request, []);

        $this->assertSame(401, $response->statusCode);
        /** @var array<string, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertSame('auth.required', $body['code']);
    }

    public function test_list_returns_identities_without_leaking_provider_data(): void
    {
        $identities = $this->createMock(UserIdentityRepository::class);
        $identities->expects($this->once())
            ->method('findByUserId')
            ->with('user-1')
            ->willReturn([
                [
                    'id' => 'id-1',
                    'user_id' => 'user-1',
                    'provider' => 'oidc',
                    'provider_instance' => '',
                    'external_id' => 'oidc.sub-123',
                    // A secret the client must NEVER see.
                    'provider_data' => '{"access_token":"super-secret"}',
                    'created_at' => '2026-07-24 10:00:00',
                ],
            ]);

        $controller = new AccountLinkController($identities, new AuthProviderRegistry());

        $request = new Request();
        $request->userId = 'user-1';

        $response = $controller->listIdentities($request, []);

        $this->assertSame(200, $response->statusCode);
        // The secret provider_data must not appear anywhere in the payload.
        $this->assertStringNotContainsString('super-secret', $response->body);
        $this->assertStringNotContainsString('provider_data', $response->body);

        /** @var array{identities: list<array<string, mixed>>} $body */
        $body = json_decode($response->body, true);
        $this->assertCount(1, $body['identities']);
        $identity = $body['identities'][0];
        $this->assertSame('id-1', $identity['id']);
        $this->assertSame('oidc', $identity['provider']);
        $this->assertSame('', $identity['provider_instance']);
        $this->assertSame('oidc.sub-123', $identity['external_id']);
        $this->assertSame('2026-07-24 10:00:00', $identity['linked_at']);
        $this->assertArrayNotHasKey('provider_data', $identity);
    }

    // -----------------------------------------------------------------------
    // DELETE /auth/identities/{id}  (S47 unlink)
    // -----------------------------------------------------------------------

    public function test_unlink_requires_authentication(): void
    {
        $identities = $this->createMock(UserIdentityRepository::class);
        $identities->expects($this->never())->method('findByUserId');
        $identities->expects($this->never())->method('delete');
        $identities->expects($this->never())->method('deleteById');

        $controller = new AccountLinkController($identities, new AuthProviderRegistry());

        $request = new Request(); // no userId

        $response = $controller->unlink($request, ['id' => 'id-1']);

        $this->assertSame(401, $response->statusCode);
        /** @var array<string, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertSame('auth.required', $body['code']);
    }

    public function test_unlink_missing_id_returns_400(): void
    {
        $identities = $this->createMock(UserIdentityRepository::class);
        $identities->expects($this->never())->method('delete');
        $identities->expects($this->never())->method('deleteById');

        $controller = new AccountLinkController($identities, new AuthProviderRegistry());

        $request = new Request();
        $request->userId = 'user-1';

        $response = $controller->unlink($request, []); // no id param

        $this->assertSame(400, $response->statusCode);
        /** @var array<string, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertSame('identity.missing_id', $body['code']);
        $this->assertSame('An identity ID is required', $body['error']);
    }

    /**
     * OWN-IDENTITY-ONLY: an id that is not in the CALLER's own identity list
     * (another user's identity, or a non-existent one) yields a 404 and NEVER a
     * cross-account delete.
     */
    public function test_unlink_foreign_or_unknown_id_returns_404_and_never_deletes(): void
    {
        $identities = $this->createMock(UserIdentityRepository::class);
        // The caller owns ONE identity — but requests a DIFFERENT id.
        $identities->method('findByUserId')->with('user-1')->willReturn([
            [
                'id' => 'mine',
                'user_id' => 'user-1',
                'provider' => 'oidc',
                'provider_instance' => '',
                'external_id' => 'oidc.mine',
            ],
        ]);
        $identities->expects($this->never())->method('delete');
        $identities->expects($this->never())->method('deleteById');

        $controller = new AccountLinkController($identities, new AuthProviderRegistry());

        $request = new Request();
        $request->userId = 'user-1';

        $response = $controller->unlink($request, ['id' => 'someone-elses']);

        $this->assertSame(404, $response->statusCode);
        /** @var array<string, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertSame('identity.not_found', $body['code']);
        $this->assertSame('No such linked identity', $body['error']);
    }

    /**
     * LAST-SIGN-IN-METHOD GUARD: removing the only identity when the account has
     * NO local password would lock the user out — refuse with 409, delete nothing.
     */
    public function test_unlink_refuses_last_sign_in_method(): void
    {
        $identities = $this->createMock(UserIdentityRepository::class);
        $identities->method('findByUserId')->with('user-1')->willReturn([
            [
                'id' => 'only-one',
                'user_id' => 'user-1',
                'provider' => 'oidc',
                'provider_instance' => '',
                'external_id' => 'oidc.only',
            ],
        ]);
        $identities->expects($this->never())->method('delete');
        $identities->expects($this->never())->method('deleteById');

        // No local password → this identity is the account's ONLY sign-in method.
        $userRepo = $this->createMock(UserRepository::class);
        $userRepo->method('hasLocalPassword')->with('user-1')->willReturn(false);

        $controller = new AccountLinkController($identities, new AuthProviderRegistry(), null, $userRepo);

        $request = new Request();
        $request->userId = 'user-1';

        $response = $controller->unlink($request, ['id' => 'only-one']);

        $this->assertSame(409, $response->statusCode);
        /** @var array<string, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertSame('identity.last_sign_in_method', $body['code']);
        $this->assertSame('Cannot remove your only sign-in method', $body['error']);
    }

    /**
     * When the account keeps a LOCAL password, the sole external identity may be
     * removed — the delete is scoped by user_id + the full identity key, so only
     * that one row is affected (password + any others left intact).
     */
    public function test_unlink_succeeds_when_local_password_remains(): void
    {
        $identities = $this->createMock(UserIdentityRepository::class);
        $identities->method('findByUserId')->with('user-1')->willReturn([
            [
                'id' => 'the-id',
                'user_id' => 'user-1',
                'provider' => 'oidc',
                'provider_instance' => '',
                'external_id' => 'oidc.sub-1',
            ],
        ]);
        // Delete by the target's own row id — ownership was already established by
        // resolving `the-id` from within this user's own findByUserId list.
        $identities->expects($this->never())->method('delete');
        $identities->expects($this->once())
            ->method('deleteById')
            ->with('the-id');

        $userRepo = $this->createMock(UserRepository::class);
        $userRepo->method('hasLocalPassword')->with('user-1')->willReturn(true);

        $controller = new AccountLinkController($identities, new AuthProviderRegistry(), null, $userRepo);

        $request = new Request();
        $request->userId = 'user-1';

        $response = $controller->unlink($request, ['id' => 'the-id']);

        $this->assertSame(200, $response->statusCode);
        /** @var array<string, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertTrue($body['success']);
    }

    /**
     * With NO local password but ANOTHER identity still linked, removing one
     * identity is safe (the other remains a sign-in method) — it succeeds and the
     * delete targets exactly the requested identity.
     */
    public function test_unlink_succeeds_when_other_identity_remains_even_without_password(): void
    {
        $identities = $this->createMock(UserIdentityRepository::class);
        $identities->method('findByUserId')->with('user-1')->willReturn([
            [
                'id' => 'github-id',
                'user_id' => 'user-1',
                'provider' => 'github',
                'provider_instance' => '',
                'external_id' => 'github.42',
            ],
            [
                'id' => 'oidc-id',
                'user_id' => 'user-1',
                'provider' => 'oidc',
                'provider_instance' => '',
                'external_id' => 'oidc.sub-2',
            ],
        ]);
        $identities->expects($this->never())->method('delete');
        $identities->expects($this->once())
            ->method('deleteById')
            ->with('github-id');

        // No password — but there is a second identity, so removal is safe.
        $userRepo = $this->createMock(UserRepository::class);
        $userRepo->method('hasLocalPassword')->with('user-1')->willReturn(false);

        $controller = new AccountLinkController($identities, new AuthProviderRegistry(), null, $userRepo);

        $request = new Request();
        $request->userId = 'user-1';

        $response = $controller->unlink($request, ['id' => 'github-id']);

        $this->assertSame(200, $response->statusCode);
        /** @var array<string, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertTrue($body['success']);
    }

    // -----------------------------------------------------------------------
    // POST /auth/identities/link/ldap
    // -----------------------------------------------------------------------

    public function test_link_ldap_requires_authentication(): void
    {
        $identities = $this->createMock(UserIdentityRepository::class);
        $identities->expects($this->never())->method('create');

        $controller = new AccountLinkController($identities, new AuthProviderRegistry(), null, $this->existingUser());

        $request = new Request();
        $request->body = ['username' => 'alice', 'password' => 'pw'];

        $response = $controller->linkLdap($request, []);

        $this->assertSame(401, $response->statusCode);
    }

    public function test_link_ldap_missing_credentials_returns_400(): void
    {
        $identities = $this->createMock(UserIdentityRepository::class);
        $identities->expects($this->never())->method('create');

        $controller = new AccountLinkController($identities, new AuthProviderRegistry(), null, $this->existingUser());

        $request = new Request();
        $request->userId = 'user-1';
        $request->body = ['username' => 'alice']; // no password

        $response = $controller->linkLdap($request, []);

        $this->assertSame(400, $response->statusCode);
        /** @var array<string, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertSame('auth.missing_credentials', $body['code']);
        $this->assertSame('Username and password are required', $body['error']);
    }

    public function test_link_ldap_provider_not_registered_returns_503(): void
    {
        $identities = $this->createMock(UserIdentityRepository::class);
        $identities->expects($this->never())->method('create');

        // Empty registry — LDAP not enabled/registered.
        $controller = new AccountLinkController($identities, new AuthProviderRegistry(), null, $this->existingUser());

        $request = new Request();
        $request->userId = 'user-1';
        $request->body = ['username' => 'alice', 'password' => 'pw'];

        $response = $controller->linkLdap($request, []);

        $this->assertSame(503, $response->statusCode);
        /** @var array<string, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertSame('provider_unavailable', $body['code']);
        $this->assertSame('LDAP provider is not available', $body['error']);
    }

    public function test_link_ldap_links_verified_identity_on_successful_bind(): void
    {
        $identities = $this->createMock(UserIdentityRepository::class);
        $identities->method('findByProviderExternalId')->willReturn(null);
        // The linked identity MUST be the provider-verified `ldap.<dn>`, linked to
        // the CURRENT user — never login tokens, never a mutation of `users`.
        $identities->expects($this->once())
            ->method('create')
            ->with(
                'user-1',
                'ldap',
                '',
                'ldap.uid=alice,ou=users,dc=example,dc=com',
                $this->anything(),
            )
            ->willReturn('new-id');

        $registry = new AuthProviderRegistry();
        $registry->registerProvider($this->ldapProviderWithSuccessfulBind());

        $controller = new AccountLinkController($identities, $registry, null, $this->existingUser());

        $request = new Request();
        $request->userId = 'user-1';
        $request->body = ['username' => 'alice', 'password' => 'correct'];

        $response = $controller->linkLdap($request, []);

        $this->assertSame(200, $response->statusCode);
        /** @var array<string, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertTrue($body['success']);
        $this->assertSame('ldap', $body['provider']);
        $this->assertTrue($body['created']);
    }

    public function test_link_ldap_failed_bind_does_not_link(): void
    {
        $identities = $this->createMock(UserIdentityRepository::class);
        $identities->expects($this->never())->method('create');

        $registry = new AuthProviderRegistry();
        $registry->registerProvider($this->ldapProviderWithFailedBind());

        $controller = new AccountLinkController($identities, $registry, null, $this->existingUser());

        $request = new Request();
        $request->userId = 'user-1';
        $request->body = ['username' => 'alice', 'password' => 'wrong'];

        $response = $controller->linkLdap($request, []);

        // A single generic 401 — no linking, no user-enumeration oracle.
        $this->assertSame(401, $response->statusCode);
        /** @var array<string, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertSame('auth.invalid_credentials', $body['code']);
        $this->assertSame('Invalid credentials', $body['error']);
    }

    public function test_link_ldap_conflict_when_identity_owned_by_another_user(): void
    {
        $identities = $this->createMock(UserIdentityRepository::class);
        // The verified identity already belongs to a DIFFERENT account.
        $identities->method('findByProviderExternalId')->willReturn([
            'id' => 'existing',
            'user_id' => 'someone-else',
            'provider' => 'ldap',
            'provider_instance' => '',
            'external_id' => 'ldap.uid=alice,ou=users,dc=example,dc=com',
        ]);
        $identities->expects($this->never())->method('create');

        $registry = new AuthProviderRegistry();
        $registry->registerProvider($this->ldapProviderWithSuccessfulBind());

        $controller = new AccountLinkController($identities, $registry, null, $this->existingUser());

        $request = new Request();
        $request->userId = 'user-1';
        $request->body = ['username' => 'alice', 'password' => 'correct'];

        $response = $controller->linkLdap($request, []);

        $this->assertSame(409, $response->statusCode);
        /** @var array<string, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertSame('identity.already_linked', $body['code']);
        $this->assertSame('This external identity is already linked to another account', $body['error']);
    }

    public function test_link_ldap_idempotent_when_already_linked_to_same_user(): void
    {
        $identities = $this->createMock(UserIdentityRepository::class);
        $identities->method('findByProviderExternalId')->willReturn([
            'id' => 'existing',
            'user_id' => 'user-1',
            'provider' => 'ldap',
            'provider_instance' => '',
            'external_id' => 'ldap.uid=alice,ou=users,dc=example,dc=com',
        ]);
        $identities->expects($this->never())->method('create');

        $registry = new AuthProviderRegistry();
        $registry->registerProvider($this->ldapProviderWithSuccessfulBind());

        $controller = new AccountLinkController($identities, $registry, null, $this->existingUser());

        $request = new Request();
        $request->userId = 'user-1';
        $request->body = ['username' => 'alice', 'password' => 'correct'];

        $response = $controller->linkLdap($request, []);

        $this->assertSame(200, $response->statusCode);
        /** @var array<string, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertTrue($body['success']);
        $this->assertFalse($body['created']);
    }

    /**
     * SECURITY LINCHPIN: a client-supplied `external_id` (or `provider`) in the
     * request body is NEVER trusted. The identity that gets linked is the one the
     * LDAP bind verified, not anything the caller claimed.
     */
    public function test_link_ldap_never_trusts_client_supplied_external_id(): void
    {
        $identities = $this->createMock(UserIdentityRepository::class);
        $identities->method('findByProviderExternalId')->willReturn(null);
        $identities->expects($this->once())
            ->method('create')
            ->with(
                'user-1',
                'ldap',
                '',
                // The VERIFIED dn — NOT the attacker-supplied 'ldap.victim'.
                'ldap.uid=alice,ou=users,dc=example,dc=com',
                $this->anything(),
            )
            ->willReturn('new-id');

        $registry = new AuthProviderRegistry();
        $registry->registerProvider($this->ldapProviderWithSuccessfulBind());

        $controller = new AccountLinkController($identities, $registry, null, $this->existingUser());

        $request = new Request();
        $request->userId = 'user-1';
        $request->body = [
            'username' => 'alice',
            'password' => 'correct',
            // Hostile fields that must be ignored entirely.
            'external_id' => 'ldap.victim',
            'provider' => 'github',
            'user_id' => 'victim-user',
        ];

        $response = $controller->linkLdap($request, []);

        $this->assertSame(200, $response->statusCode);
    }

    public function test_link_ldap_conflict_maps_db_duplicate_to_409_not_500(): void
    {
        $identities = $this->createMock(UserIdentityRepository::class);
        // No pre-existing row on the first check → we attempt create().
        $identities->method('findByProviderExternalId')->willReturnOnConsecutiveCalls(
            null,
            // Post-create re-read: a concurrent link by ANOTHER user won the race.
            [
                'id' => 'raced',
                'user_id' => 'someone-else',
                'external_id' => 'ldap.uid=alice,ou=users,dc=example,dc=com',
            ],
        );
        // create() throws the DB UNIQUE (1062) violation.
        $identities->method('create')->willThrowException(
            new \RuntimeException('Duplicate entry for key idx_identity (1062)'),
        );

        $registry = new AuthProviderRegistry();
        $registry->registerProvider($this->ldapProviderWithSuccessfulBind());

        $controller = new AccountLinkController($identities, $registry, null, $this->existingUser());

        $request = new Request();
        $request->userId = 'user-1';
        $request->body = ['username' => 'alice', 'password' => 'correct'];

        $response = $controller->linkLdap($request, []);

        // The duplicate-key throw is mapped to 409, never surfaced as a 500.
        $this->assertSame(409, $response->statusCode);
        /** @var array<string, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertSame('identity.already_linked', $body['code']);
        $this->assertSame('This external identity is already linked to another account', $body['error']);
    }

    /**
     * Round-1 Finding 1 (MEDIUM) — a NON-duplicate create() failure must NOT be
     * mislabeled as a 409 conflict. When create() throws AND the post-throw
     * re-read STILL returns null (the INSERT did not land for a non-duplicate
     * reason — transient DB fault, FK/constraint, connection drop), the original
     * exception is re-thrown so the central error mapper surfaces a 5xx.
     *
     * This is RED against the pre-fix broad-409 logic: that logic returned a 409
     * `identity_already_linked` here (no exception), so `expectException` failed.
     */
    public function test_link_ldap_create_failure_with_empty_reread_rethrows_not_409(): void
    {
        $identities = $this->createMock(UserIdentityRepository::class);
        // Pre-check AND the post-throw re-read both return null: nothing exists,
        // so the create() failure was NOT a duplicate-key race.
        $identities->method('findByProviderExternalId')->willReturn(null);
        $identities->method('create')->willThrowException(
            new \RuntimeException('SQLSTATE[HY000] [2002] transient connection error'),
        );

        $registry = new AuthProviderRegistry();
        $registry->registerProvider($this->ldapProviderWithSuccessfulBind());

        $controller = new AccountLinkController($identities, $registry, null, $this->existingUser());

        $request = new Request();
        $request->userId = 'user-1';
        $request->body = ['username' => 'alice', 'password' => 'correct'];

        // A genuine server error must surface (re-throw), NOT be masked as a 409.
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('transient connection error');
        $controller->linkLdap($request, []);
    }

    // -----------------------------------------------------------------------
    // Fixtures
    // -----------------------------------------------------------------------

    private function ldapProviderWithSuccessfulBind(): LdapProvider
    {
        $connection = $this->createMock(LdapConnection::class);
        $connection->method('authenticate')->willReturn(true);
        $connection->method('findUserDn')->willReturn('uid=alice,ou=users,dc=example,dc=com');
        $connection->method('getUserAttributes')->willReturn([
            'dn' => 'uid=alice,ou=users,dc=example,dc=com',
            'uid' => ['alice'],
            'cn' => ['Alice Example'],
            'mail' => ['alice@example.com'],
        ]);
        $connection->method('isAdmin')->willReturn(false);

        $provider = $this->newLdapProvider();
        $provider->setConnection($connection);

        return $provider;
    }

    private function ldapProviderWithFailedBind(): LdapProvider
    {
        $connection = $this->createMock(LdapConnection::class);
        $connection->method('authenticate')->willReturn(false);

        $provider = $this->newLdapProvider();
        $provider->setConnection($connection);

        return $provider;
    }

    private function newLdapProvider(): LdapProvider
    {
        return new LdapProvider(
            host: 'ldap.example.com',
            port: 389,
            ssl: false,
            baseDn: 'dc=example,dc=com',
            bindDn: null,
            bindPw: null,
            userFilter: '(uid={{username}})',
            adminGroup: null,
        );
    }

    // -----------------------------------------------------------------------
    // S301: POST /auth/identities/link/hub — link the authenticated relay
    // principal (hub user UUID) to this server account via a VERIFIED hub JWT.
    // -----------------------------------------------------------------------

    private function hubValidator(?HubUserClaims $claims): HubJwtValidatorInterface
    {
        $validator = $this->createMock(HubJwtValidatorInterface::class);
        $validator->method('validate')->willReturn($claims);

        return $validator;
    }

    /**
     * A UserRepository whose findById resolves the test's 'user-1' account —
     * the link endpoints require the principal to be a REAL server account
     * (S301 review r1 Finding 2).
     */
    private function existingUser(): UserRepository
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('findById')->willReturn(['id' => 'user-1', 'username' => 'user-1']);

        return $repo;
    }

    private function hubLinkController(
        UserIdentityRepository $identities,
        ?HubJwtValidatorInterface $validator = null,
        ?UserRepository $userRepository = null
    ): AccountLinkController {
        return new AccountLinkController(
            $identities,
            new AuthProviderRegistry(),
            null,
            $userRepository ?? $this->existingUser(),
            $validator,
        );
    }

    private function hubLinkRequest(string $hubToken, array $extraBody = []): Request
    {
        $request = new Request();
        $request->userId = 'user-1';
        $request->body = ['hub_token' => $hubToken] + $extraBody;

        return $request;
    }

    public function test_link_hub_requires_authentication(): void
    {
        $identities = $this->createMock(UserIdentityRepository::class);
        $identities->expects($this->never())->method('create');

        $controller = $this->hubLinkController($identities, $this->hubValidator(null));

        $request = new Request();
        $request->body = ['hub_token' => 'eyJ...'];

        $response = $controller->linkHub($request, []);

        $this->assertSame(401, $response->statusCode);
    }

    /**
     * S301 review r1 Finding 2 (the relayed-unmapped case): a principal that is
     * NOT a real server account (a relayed hub UUID with no linkage) must be
     * refused before anything links — the user_identities FK would otherwise
     * turn the attempt into a 500.
     */
    public function test_link_hub_refuses_principal_that_is_not_a_real_server_account(): void
    {
        $identities = $this->createMock(UserIdentityRepository::class);
        $identities->expects($this->never())->method('create');
        $identities->expects($this->never())->method('findByProviderExternalId');

        $missing = $this->createMock(UserRepository::class);
        $missing->method('findById')->willReturn(null);

        $claims = new HubUserClaims(
            userId: 'hub-uuid-1',
            serverId: 'srv-1',
            subject: 'hub-uuid-1',
            issuer: 'phlix-hub',
            expiresAt: time() + 3600,
        );
        $controller = $this->hubLinkController($identities, $this->hubValidator($claims), $missing);

        $response = $controller->linkHub($this->hubLinkRequest('verified-jwt'), []);

        $this->assertSame(401, $response->statusCode);
    }

    public function test_link_hub_missing_token_returns_400(): void
    {
        $identities = $this->createMock(UserIdentityRepository::class);
        $identities->expects($this->never())->method('create');

        $controller = $this->hubLinkController($identities, $this->hubValidator(null));

        $request = new Request();
        $request->userId = 'user-1';
        $request->body = [];

        $response = $controller->linkHub($request, []);

        $this->assertSame(400, $response->statusCode);
        /** @var array<string, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertSame('hub.token_required', $body['code']);
    }

    public function test_link_hub_unenrolled_server_returns_503(): void
    {
        $identities = $this->createMock(UserIdentityRepository::class);
        $identities->expects($this->never())->method('create');

        // No validator wired → the server cannot verify any hub JWT.
        $controller = $this->hubLinkController($identities);

        $response = $controller->linkHub($this->hubLinkRequest('eyJ...'), []);

        $this->assertSame(503, $response->statusCode);
        /** @var array<string, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertSame('hub.not_enrolled', $body['code']);
    }

    public function test_link_hub_invalid_token_returns_401_and_links_nothing(): void
    {
        $identities = $this->createMock(UserIdentityRepository::class);
        $identities->expects($this->never())->method('findByProviderExternalId');
        $identities->expects($this->never())->method('create');

        $controller = $this->hubLinkController($identities, $this->hubValidator(null));

        $response = $controller->linkHub($this->hubLinkRequest('forged-token'), []);

        $this->assertSame(401, $response->statusCode);
        /** @var array<string, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertSame('hub.jwt_invalid', $body['code']);
    }

    /**
     * THE LINCHPIN: the linked identity is the VERIFIED hub user UUID from the
     * claims — a client-supplied external_id in the body is NEVER trusted (no
     * route ever reads one).
     */
    public function test_link_hub_links_the_verified_hub_uuid_and_never_client_input(): void
    {
        $identities = $this->createMock(UserIdentityRepository::class);
        $identities->method('findByProviderExternalId')->willReturn(null);
        $identities->expects($this->once())
            ->method('create')
            ->with('user-1', 'hub', '', 'hub-uuid-1', null);

        $claims = new HubUserClaims(
            userId: 'hub-uuid-1',
            serverId: 'srv-1',
            subject: 'hub-uuid-1',
            issuer: 'phlix-hub',
            expiresAt: time() + 3600,
        );
        $controller = $this->hubLinkController($identities, $this->hubValidator($claims));

        // The body carries a bogus external_id the flow must ignore entirely.
        $response = $controller->linkHub(
            $this->hubLinkRequest('verified-jwt', ['external_id' => 'client-claimed-id']),
            [],
        );

        $this->assertSame(200, $response->statusCode);
        /** @var array<string, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertSame(true, $body['created']);
        $this->assertSame('hub', $body['provider']);
    }

    public function test_link_hub_idempotent_when_already_linked_to_same_user(): void
    {
        $identities = $this->createMock(UserIdentityRepository::class);
        $identities->method('findByProviderExternalId')->willReturn([
            'id' => 'identity-1',
            'user_id' => 'user-1',
            'provider' => 'hub',
            'external_id' => 'hub-uuid-1',
        ]);
        $identities->expects($this->never())->method('create');

        $claims = new HubUserClaims(
            userId: 'hub-uuid-1',
            serverId: 'srv-1',
            subject: 'hub-uuid-1',
            issuer: 'phlix-hub',
            expiresAt: time() + 3600,
        );
        $controller = $this->hubLinkController($identities, $this->hubValidator($claims));

        $response = $controller->linkHub($this->hubLinkRequest('verified-jwt'), []);

        $this->assertSame(200, $response->statusCode);
        /** @var array<string, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertSame(false, $body['created']);
    }

    public function test_link_hub_conflict_when_identity_owned_by_another_user(): void
    {
        $identities = $this->createMock(UserIdentityRepository::class);
        $identities->method('findByProviderExternalId')->willReturn([
            'id' => 'identity-1',
            'user_id' => 'other-user',
            'provider' => 'hub',
            'external_id' => 'hub-uuid-1',
        ]);
        $identities->expects($this->never())->method('create');

        $claims = new HubUserClaims(
            userId: 'hub-uuid-1',
            serverId: 'srv-1',
            subject: 'hub-uuid-1',
            issuer: 'phlix-hub',
            expiresAt: time() + 3600,
        );
        $controller = $this->hubLinkController($identities, $this->hubValidator($claims));

        $response = $controller->linkHub($this->hubLinkRequest('verified-jwt'), []);

        $this->assertSame(409, $response->statusCode);
    }

    /**
     * F7 regression pin: linkLdap reconciles the per-worker registry through
     * ensureProviderRegistered(LDAP) before the hasProvider gate — flag OFF
     * (false) against an empty registry yields the stable 503
     * provider_unavailable envelope, never a bind attempt.
     */
    public function test_link_ldap_reconciles_registry_before_provider_gate(): void
    {
        $bootstrapper = $this->createMock(\Phlix\Auth\AuthProviderBootstrapper::class);
        $bootstrapper->expects($this->once())
            ->method('ensureProviderRegistered')
            ->with(\Phlix\Auth\AuthProviderBootstrapper::LDAP)
            ->willReturn(false);

        $controller = new AccountLinkController(
            $this->createMock(UserIdentityRepository::class),
            new AuthProviderRegistry(),
            $bootstrapper,
            $this->existingUser(),
        );

        $request = new Request();
        $request->userId = 'user-1';
        $request->body = ['username' => 'alice', 'password' => 'secretpw'];

        $response = $controller->linkLdap($request, []);

        $this->assertSame(503, $response->statusCode);
        /** @var array<string, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertSame('provider_unavailable', $body['code']);
        $this->assertSame('LDAP provider is not available', $body['error']);
    }

    /**
     * E-09 cohort 5a: pins the RowMap fold of AccountLinkController::
     * listIdentities() row shaping against a verbatim transcription of the
     * pre-fold ??-guarded strict ternaries (ca91c293 shape). provider_data
     * stays omitted on both sides by construction.
     */
    public function testListIdentitiesRowShapingIsByteIdenticalToLegacyAcrossVectors(): void
    {
        /** @var list<array<string, mixed>> $vectors */
        $vectors = [
            [
                'id' => 'i-1', 'provider' => 'github', 'provider_instance' => '',
                'external_id' => 'e-1', 'created_at' => '2026-01-01 00:00:00', 'provider_data' => '{"secret":"x"}',
            ],
            ['id' => null, 'provider' => 7, 'provider_instance' => 1.5, 'external_id' => true, 'created_at' => null],
            ['id' => '', 'provider' => '', 'external_id' => ''],
            [],
            ['provider' => 'oidc', 'created_at' => 'y'],
            ['provider_instance' => null, 'external_id' => '  '],
        ];

        foreach ($vectors as $row) {
            // Verbatim from the ca91c293 tree.
            $legacy = [
                'id' => is_string($row['id'] ?? null) ? $row['id'] : '',
                'provider' => is_string($row['provider'] ?? null) ? $row['provider'] : '',
                'provider_instance' => is_string($row['provider_instance'] ?? null)
                    ? $row['provider_instance']
                    : '',
                'external_id' => is_string($row['external_id'] ?? null) ? $row['external_id'] : '',
                'linked_at' => is_string($row['created_at'] ?? null) ? $row['created_at'] : null,
            ];

            $identities = $this->createMock(UserIdentityRepository::class);
            $identities->method('findByUserId')->with('user-1')->willReturn([$row]);
            $controller = new AccountLinkController($identities, new AuthProviderRegistry());
            $request = new Request();
            $request->userId = 'user-1';

            $response = $controller->listIdentities($request, []);
            $body = json_decode($response->body, true);

            $this->assertSame([$legacy], $body['identities']);
        }
    }
}
