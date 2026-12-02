<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Ldap;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Phlix\Plugins\Ldap\LdapUserInfo;
use Phlix\Shared\Auth\UserInfo;

/**
 * Hostile-boundary parser family for LdapUserInfo::fromLdapEntry()
 * (finding phlix-server-auth-013 — the class previously had zero direct tests).
 *
 * Pins the shapes the parser exists to absorb: case-insensitive AD attribute
 * keys, the uid > samaccountname > userprincipalname priority chain, the email
 * fallback to userprincipalname, POSIX-shape OpenLDAP entries including the
 * real ldap_get_entries() value lists (count + numeric index keys), the
 * degraded empty-externalId path, malformed non-list/non-string attribute
 * shapes, and binary photo -> base64 data-URL encoding.
 */
final class LdapUserInfoTest extends TestCase
{
    private const JPEG_PREFIX = 'data:image/jpeg;base64,';

    private const BASE_DN = 'dc=example,dc=com';

    /**
     * Raw JPEG-ish bytes incl. NULs and high-bit bytes — the base64 data URL
     * must round-trip them byte-faithfully.
     */
    private const PHOTO_BYTES =
        "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00" .
        "\xFF\xDB\x00\x02\x01\x02\x00\x03\xFC\xFF\xD9";

    public function test_ad_shaped_entry_maps_identity_fields_case_insensitively(): void
    {
        $entry = [
            'dn' => 'CN=Test User,OU=Users,DC=example,DC=com',
            'objectClass' => ['person', 'user'],
            'sAMAccountName' => ['testuser'],
            'displayName' => ['Test User'],
            'userPrincipalName' => ['testuser@example.com'],
            'thumbnailPhoto' => [self::PHOTO_BYTES],
        ];

        $info = LdapUserInfo::fromLdapEntry($entry, self::BASE_DN);

        $this->assertSame('CN=Test User,OU=Users,DC=example,DC=com', $info->getExternalId());
        $this->assertSame('testuser', $info->getUsername());
        $this->assertSame('testuser@example.com', $info->getEmail());
        $this->assertSame('Test User', $info->getDisplayName());
        $this->assertSame(self::JPEG_PREFIX . base64_encode(self::PHOTO_BYTES), $info->getAvatarUrl());
        $this->assertTrue($info->hasEmail());
        $this->assertTrue($info->hasDisplayName());
        $this->assertTrue($info->hasAvatarUrl());
        $this->assertFalse($info->isAdmin());
        $this->assertSame($entry, $info->getRawAttributes());
    }

    #[DataProvider('samAccountNameCasingProvider')]
    public function test_samaccountname_key_matches_across_casing_variants(string $key): void
    {
        $entry = [
            'dn' => 'CN=Test User,OU=Users,DC=example,DC=com',
            $key => ['testuser'],
        ];

        $info = LdapUserInfo::fromLdapEntry($entry, self::BASE_DN);

        $this->assertSame('testuser', $info->getUsername());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function samAccountNameCasingProvider(): array
    {
        return [
            'canonical lowercase' => ['samaccountname'],
            'AD mixed case' => ['sAMAccountName'],
            'all uppercase' => ['SAMACCOUNTNAME'],
            'title case' => ['SamAccountName'],
        ];
    }

    public function test_username_priority_prefers_uid_over_samaccountname(): void
    {
        $entry = [
            'dn' => 'uid=posixname,ou=people,dc=example,dc=com',
            'uid' => ['posixname'],
            'sAMAccountName' => ['samname'],
            'userPrincipalName' => ['upn@example.com'],
        ];

        $info = LdapUserInfo::fromLdapEntry($entry, self::BASE_DN);

        $this->assertSame('posixname', $info->getUsername());
    }

    public function test_username_falls_through_chain_to_userprincipalname(): void
    {
        $entry = [
            'dn' => 'CN=Only Upn,OU=Users,DC=example,DC=com',
            'userPrincipalName' => ['upnuser@example.com'],
        ];

        $info = LdapUserInfo::fromLdapEntry($entry, self::BASE_DN);

        // Third chain member: no uid, no samaccountname -> the UPN supplies
        // the username, and the email chain resolves from the same attribute.
        $this->assertSame('upnuser@example.com', $info->getUsername());
        $this->assertSame('upnuser@example.com', $info->getEmail());
    }

    public function test_malformed_uid_list_falls_through_chain_to_samaccountname(): void
    {
        $entry = [
            'dn' => 'CN=Broken Uid,OU=Users,DC=example,DC=com',
            'uid' => [123],
            'sAMAccountName' => ['samname'],
        ];

        $info = LdapUserInfo::fromLdapEntry($entry, self::BASE_DN);

        // A non-string first element is rejected and the chain keeps walking.
        $this->assertSame('samname', $info->getUsername());
    }

    public function test_email_prefers_mail_over_userprincipalname(): void
    {
        $entry = [
            'dn' => 'uid=testuser,ou=people,dc=example,dc=com',
            'uid' => ['testuser'],
            'mail' => ['real@example.com'],
            'userPrincipalName' => ['upn@example.com'],
        ];

        $info = LdapUserInfo::fromLdapEntry($entry, self::BASE_DN);

        $this->assertSame('real@example.com', $info->getEmail());
    }

    public function test_malformed_empty_mail_list_still_falls_back_to_userprincipalname(): void
    {
        $entry = [
            'dn' => 'uid=testuser,ou=people,dc=example,dc=com',
            'uid' => ['testuser'],
            'mail' => [],
            'userPrincipalName' => ['upn@example.com'],
        ];

        $info = LdapUserInfo::fromLdapEntry($entry, self::BASE_DN);

        // An empty value list must not stop the candidate chain.
        $this->assertSame('upn@example.com', $info->getEmail());
    }

    public function test_display_name_prefers_displayname_over_cn(): void
    {
        $entry = [
            'dn' => 'CN=Test User,OU=Users,DC=example,DC=com',
            'cn' => ['CN Name'],
            'displayName' => ['Display Name'],
        ];

        $info = LdapUserInfo::fromLdapEntry($entry, self::BASE_DN);

        $this->assertSame('Display Name', $info->getDisplayName());
    }

    public function test_display_name_falls_back_to_cn_when_displayname_absent(): void
    {
        $entry = [
            'dn' => 'uid=puser,ou=people,dc=example,dc=com',
            'uid' => ['puser'],
            'cn' => ['Posix User'],
        ];

        $info = LdapUserInfo::fromLdapEntry($entry, self::BASE_DN);

        $this->assertSame('Posix User', $info->getDisplayName());
    }

    public function test_posix_shaped_openldap_entry_maps_all_fields(): void
    {
        // Real ldap_get_entries() attribute lists carry a 'count' pseudo key
        // beside the numeric value indexes — the parser must read index 0
        // regardless of the extra keys.
        $entry = [
            'dn' => 'uid=puser,ou=people,dc=example,dc=com',
            'uid' => ['count' => 1, 0 => 'puser'],
            'cn' => ['count' => 1, 0 => 'Posix User'],
            'mail' => ['count' => 1, 0 => 'puser@example.com'],
            'objectclass' => ['count' => 2, 0 => 'inetOrgPerson', 1 => 'person'],
        ];

        $info = LdapUserInfo::fromLdapEntry($entry, self::BASE_DN);

        $this->assertSame('uid=puser,ou=people,dc=example,dc=com', $info->getExternalId());
        $this->assertSame('puser', $info->getUsername());
        $this->assertSame('puser@example.com', $info->getEmail());
        $this->assertSame('Posix User', $info->getDisplayName());
        $this->assertNull($info->getAvatarUrl());
        $this->assertFalse($info->hasAvatarUrl());
    }

    public function test_numeric_index_before_count_key_is_parsed(): void
    {
        $entry = [
            'dn' => 'uid=puser,ou=people,dc=example,dc=com',
            'uid' => [0 => 'puser', 'count' => 1],
        ];

        $info = LdapUserInfo::fromLdapEntry($entry, self::BASE_DN);

        $this->assertSame('puser', $info->getUsername());
    }

    public function test_multi_valued_attribute_reads_first_element_only(): void
    {
        $entry = [
            'dn' => 'uid=testuser,ou=people,dc=example,dc=com',
            'uid' => ['testuser'],
            'mail' => ['first@example.com', 'second@example.com'],
        ];

        $info = LdapUserInfo::fromLdapEntry($entry, self::BASE_DN);

        $this->assertSame('first@example.com', $info->getEmail());
    }

    public function test_degraded_empty_entry_yields_empty_external_id_and_nulls(): void
    {
        $info = LdapUserInfo::fromLdapEntry([], self::BASE_DN);

        $this->assertSame('', $info->getExternalId());
        $this->assertNull($info->getUsername());
        $this->assertNull($info->getEmail());
        $this->assertNull($info->getDisplayName());
        $this->assertNull($info->getAvatarUrl());
        $this->assertFalse($info->hasEmail());
        $this->assertFalse($info->hasDisplayName());
        $this->assertFalse($info->hasAvatarUrl());
        $this->assertFalse($info->isAdmin());
        $this->assertSame([], $info->getRawAttributes());
    }

    public function test_degraded_entry_with_only_objectclass_stays_degraded(): void
    {
        $info = LdapUserInfo::fromLdapEntry(
            ['objectclass' => ['count' => 1, 0 => 'top']],
            self::BASE_DN,
        );

        $this->assertSame('', $info->getExternalId());
        $this->assertNull($info->getUsername());
        $this->assertNull($info->getEmail());
    }

    public function test_absent_dn_falls_back_to_username_for_external_id(): void
    {
        $entry = ['uid' => ['testuser']];

        $info = LdapUserInfo::fromLdapEntry($entry, self::BASE_DN);

        $this->assertSame('testuser', $info->getExternalId());
    }

    public function test_empty_string_dn_is_treated_as_absent(): void
    {
        $entry = ['dn' => '', 'uid' => ['testuser']];

        $info = LdapUserInfo::fromLdapEntry($entry, self::BASE_DN);

        $this->assertSame('testuser', $info->getExternalId());
    }

    public function test_non_string_dn_is_treated_as_absent(): void
    {
        $entry = ['dn' => ['CN=sneaky,DC=evil,DC=com'], 'uid' => ['testuser']];

        $info = LdapUserInfo::fromLdapEntry($entry, self::BASE_DN);

        $this->assertSame('testuser', $info->getExternalId());
    }

    public function test_uppercase_dn_key_does_not_supply_external_id(): void
    {
        // The parser reads the 'dn' key exact-lowercase only. A 'DN'-keyed
        // entry must degrade to the username fallback rather than adopt an
        // unvalidated 'DN' value as identity.
        $entry = ['DN' => 'CN=Not A Real Dn,DC=evil,DC=com', 'uid' => ['testuser']];

        $info = LdapUserInfo::fromLdapEntry($entry, self::BASE_DN);

        $this->assertSame('testuser', $info->getExternalId());
    }

    public function test_empty_string_username_yields_empty_external_id(): void
    {
        $entry = ['uid' => ['']];

        $info = LdapUserInfo::fromLdapEntry($entry, self::BASE_DN);

        // '' is a string, so it passes the shape gate; with no dn the
        // external id degrades to the empty-string fallback.
        $this->assertSame('', $info->getUsername());
        $this->assertSame('', $info->getExternalId());
    }

    public function test_scalar_attribute_value_is_rejected_as_malformed(): void
    {
        // A bare string where a directory value list is required.
        $entry = ['dn' => 'CN=x', 'uid' => 'testuser', 'mail' => 'plain@example.com'];

        $info = LdapUserInfo::fromLdapEntry($entry, self::BASE_DN);

        $this->assertNull($info->getUsername());
        $this->assertNull($info->getEmail());
    }

    public function test_non_string_first_element_is_rejected_as_malformed(): void
    {
        $entry = ['dn' => 'CN=x', 'mail' => [['nested']]];

        $info = LdapUserInfo::fromLdapEntry($entry, self::BASE_DN);

        $this->assertNull($info->getEmail());
    }

    public function test_empty_attribute_list_is_rejected_as_malformed(): void
    {
        $entry = ['dn' => 'CN=x', 'uid' => []];

        $info = LdapUserInfo::fromLdapEntry($entry, self::BASE_DN);

        $this->assertNull($info->getUsername());
    }

    public function test_exact_lowercase_key_wins_over_mixed_case_sibling(): void
    {
        $entry = [
            'dn' => 'CN=x',
            'mail' => ['lower@example.com'],
            'MAIL' => ['upper@example.com'],
        ];

        $info = LdapUserInfo::fromLdapEntry($entry, self::BASE_DN);

        $this->assertSame('lower@example.com', $info->getEmail());
    }

    public function test_first_mixed_case_key_wins_when_no_exact_match_exists(): void
    {
        $entry = [
            'dn' => 'CN=x',
            'MAIL' => ['upper@example.com'],
            'Mail' => ['title@example.com'],
        ];

        $info = LdapUserInfo::fromLdapEntry($entry, self::BASE_DN);

        // No exact 'mail' key: the case-insensitive scan returns the first
        // matching key in insertion order.
        $this->assertSame('upper@example.com', $info->getEmail());
    }

    public function test_exact_malformed_key_shadows_wellformed_mixed_case_sibling(): void
    {
        // Honest current-parser lock: the isset() exact-key probe commits to
        // the exact key before any shape validation, so a malformed scalar
        // 'mail' suppresses a well-formed 'MAIL' list. The candidate chain
        // still advances to the NEXT name (userprincipalname), not the
        // mixed-case sibling of the current one.
        $entry = [
            'dn' => 'CN=x',
            'mail' => 'scalar',
            'MAIL' => ['good@example.com'],
        ];

        $info = LdapUserInfo::fromLdapEntry($entry, self::BASE_DN);

        $this->assertNull($info->getEmail());
    }

    public function test_empty_string_mail_degrades_to_empty_email(): void
    {
        $entry = ['dn' => 'CN=x', 'uid' => ['testuser'], 'mail' => ['']];

        $info = LdapUserInfo::fromLdapEntry($entry, self::BASE_DN);

        // '' passes the string-shape gate and becomes the email value. The
        // provider VO's hasEmail() is a null-check (so '' counts), while the
        // shared kernel VO's non-empty law rejects '' — the two diverge here
        // by design of each layer.
        $this->assertSame('', $info->getEmail());
        $this->assertTrue($info->hasEmail());
        $this->assertFalse($info->toUserInfo()->hasEmail());
    }

    public function test_binary_jpeg_photo_becomes_base64_data_url(): void
    {
        $entry = [
            'dn' => 'uid=testuser,ou=people,dc=example,dc=com',
            'uid' => ['testuser'],
            'jpegPhoto' => [self::PHOTO_BYTES],
        ];

        $info = LdapUserInfo::fromLdapEntry($entry, self::BASE_DN);
        $avatarUrl = $info->getAvatarUrl();

        $this->assertIsString($avatarUrl);
        $this->assertSame(self::JPEG_PREFIX . base64_encode(self::PHOTO_BYTES), $avatarUrl);
        $this->assertSame(
            self::PHOTO_BYTES,
            base64_decode(substr($avatarUrl, strlen(self::JPEG_PREFIX)), true),
        );
    }

    public function test_thumbnail_photo_used_when_jpegphoto_absent(): void
    {
        $entry = [
            'dn' => 'CN=x',
            'sAMAccountName' => ['testuser'],
            'thumbnailPhoto' => [self::PHOTO_BYTES],
        ];

        $info = LdapUserInfo::fromLdapEntry($entry, self::BASE_DN);

        $this->assertSame(self::JPEG_PREFIX . base64_encode(self::PHOTO_BYTES), $info->getAvatarUrl());
    }

    public function test_jpegphoto_wins_over_thumbnailphoto(): void
    {
        $entry = [
            'dn' => 'CN=x',
            'sAMAccountName' => ['testuser'],
            'jpegphoto' => ['jpeg-bytes'],
            'thumbnailphoto' => ['thumb-bytes'],
        ];

        $info = LdapUserInfo::fromLdapEntry($entry, self::BASE_DN);

        $this->assertSame(self::JPEG_PREFIX . base64_encode('jpeg-bytes'), $info->getAvatarUrl());
    }

    public function test_malformed_jpegphoto_falls_through_to_thumbnailphoto(): void
    {
        $entry = [
            'dn' => 'CN=x',
            'sAMAccountName' => ['testuser'],
            'jpegphoto' => [9],
            'thumbnailphoto' => ['thumb-bytes'],
        ];

        $info = LdapUserInfo::fromLdapEntry($entry, self::BASE_DN);

        $this->assertSame(self::JPEG_PREFIX . base64_encode('thumb-bytes'), $info->getAvatarUrl());
    }

    public function test_empty_string_photo_degrades_to_prefix_only_data_url(): void
    {
        $entry = [
            'dn' => 'CN=x',
            'sAMAccountName' => ['testuser'],
            'jpegphoto' => [''],
        ];

        $info = LdapUserInfo::fromLdapEntry($entry, self::BASE_DN);

        // base64_encode('') === '' — the URL carries no payload but the
        // prefix gate still classifies it as an avatar.
        $this->assertSame(self::JPEG_PREFIX, $info->getAvatarUrl());
        $this->assertTrue($info->hasAvatarUrl());
    }

    public function test_is_admin_flag_defaults_false_and_passes_through(): void
    {
        $entry = ['dn' => 'CN=Admin,OU=Admins,DC=example,DC=com'];

        $this->assertFalse(LdapUserInfo::fromLdapEntry($entry, self::BASE_DN)->isAdmin());
        $this->assertTrue(LdapUserInfo::fromLdapEntry($entry, self::BASE_DN, true)->isAdmin());
    }

    public function test_to_user_info_carries_identity_fields_and_preserves_raw_entry(): void
    {
        $entry = [
            'dn' => 'CN=Test User,OU=Users,DC=example,DC=com',
            'sAMAccountName' => ['testuser'],
            'displayName' => ['Test User'],
            'userPrincipalName' => ['testuser@example.com'],
        ];

        $info = LdapUserInfo::fromLdapEntry($entry, self::BASE_DN, true);
        $shared = $info->toUserInfo();

        $this->assertInstanceOf(UserInfo::class, $shared);
        $this->assertSame('CN=Test User,OU=Users,DC=example,DC=com', $shared->externalId);
        $this->assertSame('testuser@example.com', $shared->email);
        $this->assertSame('Test User', $shared->displayName);
        $this->assertNull($shared->avatarUrl);
        $this->assertSame($entry, $shared->rawAttributes);

        // The shared kernel VO has no username slot — the provider keeps the
        // resolved username only on its own getter; the raw entry preserves
        // the AD attribute for any later reconciliation.
        $this->assertSame('testuser', $info->getUsername());
        $this->assertSame(['testuser'], $shared->rawAttributes['sAMAccountName']);
    }

    public function test_base_dn_argument_does_not_influence_parsing(): void
    {
        // Honest current-parser lock: fromLdapEntry() never reads $baseDn —
        // a dn-less entry falls back to the username, NOT to a baseDn-joined
        // construction. Changing the base DN must not move any parsed value.
        $entry = ['uid' => ['testuser'], 'cn' => ['Test User']];

        $first = LdapUserInfo::fromLdapEntry($entry, 'dc=one,dc=tld');
        $second = LdapUserInfo::fromLdapEntry($entry, 'dc=two,dc=tld');

        $this->assertSame('testuser', $first->getExternalId());
        $this->assertSame($first->getExternalId(), $second->getExternalId());
        $this->assertSame($first->getUsername(), $second->getUsername());
        $this->assertSame($first->getDisplayName(), $second->getDisplayName());
    }
}
