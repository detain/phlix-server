<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Integrations\Trakt;

use Phlix\Server\Integrations\Trakt\SodiumTokenCipher;
use Phlix\Server\Integrations\Trakt\TraktSettings;
use PHPUnit\Framework\TestCase;

final class TraktSettingsTest extends TestCase
{
    public function testConstructorStoresAllValues(): void
    {
        $settings = new TraktSettings(
            accessToken: 'test-access-token',
            refreshToken: 'test-refresh-token',
            expiresAt: 1699999999,
            syncEnabled: true,
            syncIntervalMinutes: 60,
            scrobbleEnabled: false,
            username: 'testuser'
        );

        $this->assertSame('test-access-token', $settings->accessToken);
        $this->assertSame('test-refresh-token', $settings->refreshToken);
        $this->assertSame(1699999999, $settings->expiresAt);
        $this->assertTrue($settings->syncEnabled);
        $this->assertSame(60, $settings->syncIntervalMinutes);
        $this->assertFalse($settings->scrobbleEnabled);
        $this->assertSame('testuser', $settings->username);
    }

    public function testDefaultValues(): void
    {
        $settings = new TraktSettings();

        $this->assertNull($settings->accessToken);
        $this->assertNull($settings->refreshToken);
        $this->assertNull($settings->expiresAt);
        $this->assertTrue($settings->syncEnabled);
        $this->assertSame(30, $settings->syncIntervalMinutes);
        $this->assertTrue($settings->scrobbleEnabled);
        $this->assertSame('', $settings->username);
    }

    public function testFromArray(): void
    {
        $data = [
            'access_token' => 'array-access',
            'refresh_token' => 'array-refresh',
            'expires_at' => 1700000000,
            'sync_enabled' => false,
            'sync_interval_minutes' => 45,
            'scrobble_enabled' => false,
            'username' => 'arrayuser',
        ];

        $settings = TraktSettings::fromArray($data);

        $this->assertSame('array-access', $settings->accessToken);
        $this->assertSame('array-refresh', $settings->refreshToken);
        $this->assertSame(1700000000, $settings->expiresAt);
        $this->assertFalse($settings->syncEnabled);
        $this->assertSame(45, $settings->syncIntervalMinutes);
        $this->assertFalse($settings->scrobbleEnabled);
        $this->assertSame('arrayuser', $settings->username);
    }

    public function testToArray(): void
    {
        $settings = new TraktSettings(
            accessToken: 'toarray-access',
            refreshToken: 'toarray-refresh',
            expiresAt: 1700000000,
            syncEnabled: true,
            syncIntervalMinutes: 30,
            scrobbleEnabled: true,
            username: 'toarrayuser'
        );

        $array = $settings->toArray();

        $this->assertSame('toarray-access', $array['access_token']);
        $this->assertSame('toarray-refresh', $array['refresh_token']);
        $this->assertSame(1700000000, $array['expires_at']);
        $this->assertTrue($array['sync_enabled']);
        $this->assertSame(30, $array['sync_interval_minutes']);
        $this->assertTrue($array['scrobble_enabled']);
        $this->assertSame('toarrayuser', $array['username']);
    }

    public function testHasTokens(): void
    {
        $settingsWithTokens = new TraktSettings(
            accessToken: 'access',
            refreshToken: 'refresh'
        );
        $settingsWithoutAccess = new TraktSettings(
            accessToken: null,
            refreshToken: 'refresh'
        );
        $settingsWithoutRefresh = new TraktSettings(
            accessToken: 'access',
            refreshToken: null
        );
        $settingsWithoutTokens = new TraktSettings();

        $this->assertTrue($settingsWithTokens->hasTokens());
        $this->assertFalse($settingsWithoutAccess->hasTokens());
        $this->assertFalse($settingsWithoutRefresh->hasTokens());
        $this->assertFalse($settingsWithoutTokens->hasTokens());
    }

    public function testIsConfigured(): void
    {
        $configured = new TraktSettings(
            accessToken: 'access',
            refreshToken: 'refresh',
            username: 'testuser'
        );
        $noUsername = new TraktSettings(
            accessToken: 'access',
            refreshToken: 'refresh',
            username: ''
        );
        $noTokens = new TraktSettings(username: 'testuser');

        $this->assertTrue($configured->isConfigured());
        $this->assertFalse($noUsername->isConfigured());
        $this->assertFalse($noTokens->isConfigured());
    }

    public function testIsTokenExpiredWhenNoToken(): void
    {
        $settings = new TraktSettings();
        $this->assertTrue($settings->isTokenExpired());
    }

    public function testIsTokenExpiredWhenExpired(): void
    {
        $settings = new TraktSettings(
            accessToken: 'test',
            expiresAt: time() - 3600
        );
        $this->assertTrue($settings->isTokenExpired());
    }

    public function testIsTokenValidWhenNotExpired(): void
    {
        $settings = new TraktSettings(
            accessToken: 'test',
            expiresAt: time() + 3600
        );
        $this->assertFalse($settings->isTokenExpired());
    }

    // -----------------------------------------------------------------
    //  fromStorageArray — at-rest decrypt + re-auth flagging (-043).
    // -----------------------------------------------------------------

    private function cipher(): SodiumTokenCipher
    {
        return new SodiumTokenCipher(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
    }

    public function test_from_storage_array_round_trips_through_cipher(): void
    {
        $cipher = $this->cipher();
        $settings = new TraktSettings(
            accessToken: 'stored-access',
            refreshToken: 'stored-refresh',
            expiresAt: 1700000000,
            username: 'roundtripuser'
        );

        $stored = $settings->toStorageArray($cipher);
        $this->assertStringStartsWith('v1:', $stored['access_token'], 'at-rest write must encrypt when a cipher is supplied');
        $this->assertStringStartsWith('v1:', $stored['refresh_token']);

        $restored = TraktSettings::fromStorageArray($stored, $cipher);

        $this->assertSame('stored-access', $restored->accessToken);
        $this->assertSame('stored-refresh', $restored->refreshToken);
        $this->assertSame(1700000000, $restored->expiresAt);
        $this->assertSame('roundtripuser', $restored->username);
        $this->assertFalse($restored->needsReauth);
        $this->assertTrue($restored->isConfigured(), 'a healthy cipher round-trip must leave the plugin ready to scrobble');
    }

    public function test_from_storage_array_flags_reauth_under_rotated_key(): void
    {
        $writer = $this->cipher();
        $reader = $this->cipher();

        $stored = (new TraktSettings(
            accessToken: 'old-access',
            refreshToken: 'old-refresh',
            username: 'rotateuser'
        ))->toStorageArray($writer);

        $restored = TraktSettings::fromStorageArray($stored, $reader);

        $this->assertNull($restored->accessToken, 'a v1: envelope that fails authentication must never surface as a token');
        $this->assertNull($restored->refreshToken);
        $this->assertTrue($restored->needsReauth, 'decrypt failure is precisely the re-authorization prompt condition');
        $this->assertFalse($restored->hasTokens());
    }

    public function test_from_storage_array_flags_only_the_failing_token(): void
    {
        $writer = $this->cipher();
        $reader = $this->cipher();

        $stored = [
            // Envelope this reader's key cannot open -> drops to null + flag.
            'access_token' => $writer->encrypt('doomed-access'),
            // Untagged legacy plaintext -> passthrough keeps the credential.
            'refresh_token' => 'legacy-plain-refresh',
            'username' => 'mixeduser',
        ];

        $restored = TraktSettings::fromStorageArray($stored, $reader);

        $this->assertNull($restored->accessToken);
        $this->assertSame('legacy-plain-refresh', $restored->refreshToken);
        $this->assertTrue($restored->needsReauth);
    }

    public function test_from_storage_array_without_cipher_matches_from_array_posture(): void
    {
        $data = [
            'access_token' => 'plain-access',
            'refresh_token' => 'plain-refresh',
            'expires_at' => 1700000001,
            'username' => 'nocipheruser',
        ];

        $restored = TraktSettings::fromStorageArray($data);

        $this->assertSame($data['access_token'], $restored->accessToken);
        $this->assertSame($data['refresh_token'], $restored->refreshToken);
        $this->assertSame(1700000001, $restored->expiresAt);
        $this->assertFalse($restored->needsReauth);
    }

    public function test_from_storage_array_keeps_legacy_plaintext_rows_under_a_cipher(): void
    {
        $cipher = $this->cipher();

        $restored = TraktSettings::fromStorageArray([
            'access_token' => 'pre-encryption-access',
            'refresh_token' => 'pre-encryption-refresh',
            'username' => 'legacyuser',
        ], $cipher);

        $this->assertSame('pre-encryption-access', $restored->accessToken, 'untagged rows must survive enabling a cipher (drop-in migration)');
        $this->assertSame('pre-encryption-refresh', $restored->refreshToken);
        $this->assertFalse($restored->needsReauth);
    }

    public function test_needs_reauth_defaults_false_and_never_serializes(): void
    {
        $settings = new TraktSettings(accessToken: 'a', refreshToken: 'r');

        $this->assertFalse($settings->needsReauth);

        $array = $settings->toArray();
        $this->assertCount(7, $array, 'settings_json shape stays the documented 7 keys');
        $this->assertArrayNotHasKey('needsReauth', $array);
        $this->assertArrayNotHasKey('needs_reauth', $array);
    }
}
