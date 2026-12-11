<?php

/**
 * Phlix media server component: Trakt.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Server\Integrations\Trakt;

/**
 * Per-user settings for the Trakt scrobbler plugin.
 *
 * Stores OAuth tokens, sync preferences, and user identity.
 * Settings are serialized to JSON and stored in the plugins.settings_json
 * column, loaded via Plugin::configure() on enable.
 *
 * @package Phlix\Server\Integrations\Trakt
 * @since 0.14.0
 */
final class TraktSettings
{
    /**
     * @param string|null $accessToken OAuth access token (null when not authenticated)
     * @param string|null $refreshToken OAuth refresh token (null when not authenticated)
     * @param int|null $expiresAt Unix timestamp when access token expires (null when not set)
     * @param bool $syncEnabled Whether two-way history sync is enabled
     * @param int $syncIntervalMinutes How often to run Trakt→Phlix sync (in minutes)
     * @param bool $scrobbleEnabled Whether scrobbling on playback events is enabled
     * @param string $username Trakt username for attribution
     * @param bool $needsReauth Process-local flag: at-rest tokens were present
     *                          but could not be decrypted (corrupt/rotated v1
     *                          envelope), so the stored authorization needs the
     *                          user to re-authorize. Never serialized — the
     *                          settings_json shape stays the documented 7 keys.
     */
    public function __construct(
        public readonly ?string $accessToken = null,
        public readonly ?string $refreshToken = null,
        public readonly ?int $expiresAt = null,
        public readonly bool $syncEnabled = true,
        public readonly int $syncIntervalMinutes = 30,
        public readonly bool $scrobbleEnabled = true,
        public readonly string $username = '',
        public readonly bool $needsReauth = false,
    ) {
    }

    /**
     * Create settings from an array (as loaded from DB settings JSON).
     *
     * @param array<string, mixed> $data Key-value array from settings_json
     *
     * @return self
     *
     * @since 0.14.0
     */
    public static function fromArray(array $data): self
    {
        return new self(
            accessToken: is_string($data['access_token'] ?? null) ? $data['access_token'] : null,
            refreshToken: is_string($data['refresh_token'] ?? null) ? $data['refresh_token'] : null,
            expiresAt: is_int($data['expires_at'] ?? null) ? $data['expires_at'] : null,
            syncEnabled: is_bool($data['sync_enabled'] ?? null) ? $data['sync_enabled'] : true,
            syncIntervalMinutes: is_int($data['sync_interval_minutes'] ?? null) ? $data['sync_interval_minutes'] : 30,
            scrobbleEnabled: is_bool($data['scrobble_enabled'] ?? null) ? $data['scrobble_enabled'] : true,
            username: is_string($data['username'] ?? null) ? $data['username'] : '',
        );
    }

    /**
     * Convert settings to an array for JSON serialization.
     *
     * @return array<string, mixed>
     *
     * @since 0.14.0
     */
    public function toArray(): array
    {
        return [
            'access_token' => $this->accessToken,
            'refresh_token' => $this->refreshToken,
            'expires_at' => $this->expiresAt,
            'sync_enabled' => $this->syncEnabled,
            'sync_interval_minutes' => $this->syncIntervalMinutes,
            'scrobble_enabled' => $this->scrobbleEnabled,
            'username' => $this->username,
        ];
    }

    /**
     * Convert settings to the AT-REST storage array (tokens encrypted).
     *
     * Identical to {@see toArray()} except the `access_token`
     * and `refresh_token` fields are encrypted with the supplied
     * cipher when provided, so the OAuth credentials never land in
     * `plugins.settings_json` as plaintext.
     *
     * Graceful degrade: when no cipher is supplied the tokens
     * are stored as-is.
     *
     * @param mixed $cipher Optional encryptor (null, or a Phlix\Shared\Security\TokenCipherInterface)
     *
     * @return array<string, mixed>
     *
     * @since 1.4c
     */
    public function toStorageArray(mixed $cipher = null): array
    {
        $data = $this->toArray();

        if ($cipher === null) {
            return $data;
        }

        // Only encrypt if the cipher exposes encrypt() — the shared
        // TokenCipherInterface contract. This allows the method to accept
        // mixed values while degrading gracefully when passed an invalid cipher.
        if (is_object($cipher) && method_exists($cipher, 'encrypt')) {
            if ($this->accessToken !== null) {
                $data['access_token'] = $cipher->encrypt($this->accessToken);
            }
            if ($this->refreshToken !== null) {
                $data['refresh_token'] = $cipher->encrypt($this->refreshToken);
            }
        }

        return $data;
    }

    /**
     * Build settings from the AT-REST storage array (tokens decrypted).
     *
     * Inverse of {@see toStorageArray()}: when a cipher is supplied the
     * `access_token` / `refresh_token` fields are run through
     * {@see \Phlix\Shared\Security\TokenCipherInterface::decrypt()} — legacy untagged plaintext rows pass
     * through unchanged (drop-in upgrade path), while a recognised `v1:`
     * envelope that fails authentication yields null. In that case the token
     * is dropped and {@see self::$needsReauth} is set so callers surface a
     * re-authorization prompt instead of forwarding raw ciphertext as a
     * bearer token (finding -043: silent permanent 401s otherwise).
     *
     * Without a cipher this behaves exactly like {@see fromArray()}.
     *
     * @param array<string, mixed> $data  Key-value array from settings_json
     * @param mixed                $cipher Optional decryptor (null or an
     *                                     object exposing decrypt())
     *
     * @return self
     *
     * @since 1.4c (posture rework in S-server-metadata-25)
     */
    public static function fromStorageArray(array $data, mixed $cipher = null): self
    {
        [$accessToken, $accessReauth] = self::decodeStoredToken($data['access_token'] ?? null, $cipher);
        [$refreshToken, $refreshReauth] = self::decodeStoredToken($data['refresh_token'] ?? null, $cipher);

        return new self(
            accessToken: $accessToken,
            refreshToken: $refreshToken,
            expiresAt: is_int($data['expires_at'] ?? null) ? $data['expires_at'] : null,
            syncEnabled: is_bool($data['sync_enabled'] ?? null) ? $data['sync_enabled'] : true,
            syncIntervalMinutes: is_int($data['sync_interval_minutes'] ?? null) ? $data['sync_interval_minutes'] : 30,
            scrobbleEnabled: is_bool($data['scrobble_enabled'] ?? null) ? $data['scrobble_enabled'] : true,
            username: is_string($data['username'] ?? null) ? $data['username'] : '',
            needsReauth: $accessReauth || $refreshReauth,
        );
    }

    /**
     * Decode one stored token field through the cipher.
     *
     * @return array{0: ?string, 1: bool} [plaintext-or-null, needs-reauth]
     */
    private static function decodeStoredToken(mixed $stored, mixed $cipher): array
    {
        if (!is_string($stored)) {
            return [null, false];
        }

        // Mirror toStorageArray()'s mixed-cipher posture: without a usable
        // decryptor the row is read as-is, exactly as fromArray() would.
        if (!(is_object($cipher) && method_exists($cipher, 'decrypt'))) {
            return [$stored, false];
        }

        $plain = $cipher->decrypt($stored);

        return is_string($plain) ? [$plain, false] : [null, true];
    }

    /**
     * Whether the OAuth tokens are present and potentially valid.
     *
     * Note: This does not validate token expiration. Use isTokenExpired()
     * for that check.
     *
     * @return bool True when both access and refresh tokens are present
     *
     * @since 0.14.0
     */
    public function hasTokens(): bool
    {
        return $this->accessToken !== null && $this->refreshToken !== null;
    }

    /**
     * Whether the access token has expired.
     *
     * @return bool True when expired or no token exists
     *
     * @since 0.14.0
     */
    public function isTokenExpired(): bool
    {
        if ($this->expiresAt === null) {
            return $this->accessToken === null;
        }

        return time() >= $this->expiresAt;
    }

    /**
     * Whether the plugin is fully configured and ready to scrobble.
     *
     * @return bool True when hasTokens() and username is non-empty
     *
     * @since 0.14.0
     */
    public function isConfigured(): bool
    {
        return $this->hasTokens() && $this->username !== '';
    }
}
