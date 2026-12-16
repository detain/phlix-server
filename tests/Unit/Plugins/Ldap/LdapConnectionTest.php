<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Ldap;

use PHPUnit\Framework\TestCase;
use Phlix\Plugins\Ldap\LdapConnection;
use ReflectionClass;

final class LdapConnectionTest extends TestCase
{
    #[\Override]
    protected function tearDown(): void
    {
        parent::tearDown();
        LdapConnection::clearCache();
    }

    public function test_cached_connection_same_instance(): void
    {
        $connection1 = new LdapConnection(
            host: 'ldap.example.com',
            port: 389,
            ssl: false,
            baseDn: 'dc=example,dc=com',
            bindDn: null,
            bindPw: null,
            userFilter: '(uid={{username}})',
        );

        $connection2 = new LdapConnection(
            host: 'ldap.example.com',
            port: 389,
            ssl: false,
            baseDn: 'dc=example,dc=com',
            bindDn: null,
            bindPw: null,
            userFilter: '(uid={{username}})',
        );

        $this->assertSame($connection1->getConnection(), $connection2->getConnection());
    }

    public function test_different_connection_for_different_host(): void
    {
        $connection1 = new LdapConnection(
            host: 'ldap1.example.com',
            port: 389,
            ssl: false,
            baseDn: 'dc=example,dc=com',
            bindDn: null,
            bindPw: null,
            userFilter: '(uid={{username}})',
        );

        $connection2 = new LdapConnection(
            host: 'ldap2.example.com',
            port: 389,
            ssl: false,
            baseDn: 'dc=example,dc=com',
            bindDn: null,
            bindPw: null,
            userFilter: '(uid={{username}})',
        );

        $this->assertNotSame($connection1, $connection2);
    }

    public function test_different_connection_for_different_port(): void
    {
        $connection1 = new LdapConnection(
            host: 'ldap.example.com',
            port: 389,
            ssl: false,
            baseDn: 'dc=example,dc=com',
            bindDn: null,
            bindPw: null,
            userFilter: '(uid={{username}})',
        );

        $connection2 = new LdapConnection(
            host: 'ldap.example.com',
            port: 636,
            ssl: false,
            baseDn: 'dc=example,dc=com',
            bindDn: null,
            bindPw: null,
            userFilter: '(uid={{username}})',
        );

        $this->assertNotSame($connection1, $connection2);
    }

    public function test_different_connection_for_ssl_vs_plain(): void
    {
        $connection1 = new LdapConnection(
            host: 'ldap.example.com',
            port: 389,
            ssl: false,
            baseDn: 'dc=example,dc=com',
            bindDn: null,
            bindPw: null,
            userFilter: '(uid={{username}})',
        );

        $connection2 = new LdapConnection(
            host: 'ldap.example.com',
            port: 636,
            ssl: true,
            baseDn: 'dc=example,dc=com',
            bindDn: null,
            bindPw: null,
            userFilter: '(uid={{username}})',
        );

        $this->assertNotSame($connection1, $connection2);
    }

    public function test_get_host(): void
    {
        $connection = new LdapConnection(
            host: 'ldap.example.com',
            port: 389,
            ssl: false,
            baseDn: 'dc=example,dc=com',
            bindDn: null,
            bindPw: null,
            userFilter: '(uid={{username}})',
        );

        $this->assertSame('ldap.example.com', $connection->getHost());
    }

    public function test_get_port(): void
    {
        $connection = new LdapConnection(
            host: 'ldap.example.com',
            port: 636,
            ssl: true,
            baseDn: 'dc=example,dc=com',
            bindDn: null,
            bindPw: null,
            userFilter: '(uid={{username}})',
        );

        $this->assertSame(636, $connection->getPort());
    }

    public function test_is_ssl(): void
    {
        $connectionNoSsl = new LdapConnection(
            host: 'ldap.example.com',
            port: 389,
            ssl: false,
            baseDn: 'dc=example,dc=com',
            bindDn: null,
            bindPw: null,
            userFilter: '(uid={{username}})',
        );

        $connectionWithSsl = new LdapConnection(
            host: 'ldap.example.com',
            port: 636,
            ssl: true,
            baseDn: 'dc=example,dc=com',
            bindDn: null,
            bindPw: null,
            userFilter: '(uid={{username}})',
        );

        $this->assertFalse($connectionNoSsl->isSsl());
        $this->assertTrue($connectionWithSsl->isSsl());
    }

    public function test_get_base_dn(): void
    {
        $connection = new LdapConnection(
            host: 'ldap.example.com',
            port: 389,
            ssl: false,
            baseDn: 'dc=example,dc=com',
            bindDn: null,
            bindPw: null,
            userFilter: '(uid={{username}})',
        );

        $this->assertSame('dc=example,dc=com', $connection->getBaseDn());
    }

    public function test_get_user_filter(): void
    {
        $connection = new LdapConnection(
            host: 'ldap.example.com',
            port: 389,
            ssl: false,
            baseDn: 'dc=example,dc=com',
            bindDn: null,
            bindPw: null,
            userFilter: '(&(objectClass=user)(sAMAccountName={{username}}))',
        );

        $this->assertSame('(&(objectClass=user)(sAMAccountName={{username}}))', $connection->getUserFilter());
    }

    public function test_clear_cache(): void
    {
        $connection1 = new LdapConnection(
            host: 'ldap.example.com',
            port: 389,
            ssl: false,
            baseDn: 'dc=example,dc=com',
            bindDn: null,
            bindPw: null,
            userFilter: '(uid={{username}})',
        );

        LdapConnection::clearCache();

        $connection2 = new LdapConnection(
            host: 'ldap.example.com',
            port: 389,
            ssl: false,
            baseDn: 'dc=example,dc=com',
            bindDn: null,
            bindPw: null,
            userFilter: '(uid={{username}})',
        );

        $this->assertNotSame($connection1, $connection2);
    }

    /**
     * The wrapper objects are always distinct; the finding is about the UNDER-
     * LYING cached vendor connection. clearCache() must drop it so a fresh
     * wrapper builds a new one (S-auth-09: strengthened from the trivial
     * wrapper comparison above).
     */
    public function test_clear_cache_drops_the_underlying_vendor_connection(): void
    {
        $first = $this->makeWith();
        $warm = $this->makeWith();

        // Pre-condition: without a clear the cache really is shared.
        $this->assertSame($first->getConnection(), $warm->getConnection());

        LdapConnection::clearCache();

        $after = $this->makeWith();

        $this->assertNotSame($first->getConnection(), $after->getConnection());
    }

    public function test_underlying_connection_identity_requires_matching_base_dn(): void
    {
        $original = $this->makeWith();
        $moved = $this->makeWith(['baseDn' => 'ou=staff,dc=example,dc=com']);

        $this->assertNotSame($original->getConnection(), $moved->getConnection());
    }

    public function test_underlying_connection_identity_requires_matching_bind_dn(): void
    {
        $anonymous = $this->makeWith();
        $service = $this->makeWith([
            'bindDn' => 'cn=svc,dc=example,dc=com',
            'bindPw' => 'pw',
        ]);

        $this->assertNotSame($anonymous->getConnection(), $service->getConnection());
    }

    public function test_underlying_connection_identity_requires_matching_bind_password(): void
    {
        // Password rotation (auth-010): identical everything except the secret
        // MUST produce a fresh connection — the old key let the pre-rotation
        // bind ride the cache forever.
        $before = $this->makeWith([
            'bindDn' => 'cn=svc,dc=example,dc=com',
            'bindPw' => 'old-secret',
        ]);
        $afterRotation = $this->makeWith([
            'bindDn' => 'cn=svc,dc=example,dc=com',
            'bindPw' => 'new-secret',
        ]);

        $this->assertNotSame($before->getConnection(), $afterRotation->getConnection());
    }

    public function test_cache_key_carries_password_digest_not_plaintext(): void
    {
        $secret = 'sup3r-s3cr3t-bind-pw';
        $this->makeWith([
            'bindDn' => 'cn=svc,dc=example,dc=com',
            'bindPw' => $secret,
        ]);

        $property = (new ReflectionClass(LdapConnection::class))->getStaticPropertyValue('instances');

        $keys = array_keys($property);
        $this->assertNotEmpty($keys);

        foreach ($keys as $key) {
            $this->assertStringNotContainsString($secret, $key, 'plaintext secret must never enter a cache key');
            $this->assertStringContainsString(hash('sha256', $secret), $key, 'the digest is part of the identity');
        }
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function makeWith(array $overrides = []): LdapConnection
    {
        return new LdapConnection(...$overrides + [
            'host' => 'ldap.example.com',
            'port' => 389,
            'ssl' => false,
            'baseDn' => 'dc=example,dc=com',
            'bindDn' => null,
            'bindPw' => null,
            'userFilter' => '(uid={{username}})',
        ]);
    }
}
