<?php

declare(strict_types=1);

namespace Phlix\Server\Integrations\Trakt;

/**
 * Encryptor seam for OAuth tokens at rest (step S1).
 *
 * The plugin uses this to encrypt the Trakt access/refresh tokens before they
 * are written to the {@see TraktSettingsRepository} (i.e. the
 * `plugins.settings_json` column) and to decrypt them again on load. Keeping
 * this as a tiny injectable interface lets the host provide a libsodium-backed
 * default (see {@see SodiumTokenCipher}) while unit tests pass a deterministic
 * fake, and lets the plugin degrade gracefully (store as-is) when no cipher is
 * available.
 *
 * Implementations MUST round-trip: `decrypt(encrypt($plain)) === $plain` for
 * any UTF-8 token string.
 *
 * @package Phlix\Server\Integrations\Trakt
 * @since 0.14.0
 */
interface TokenCipher
{
    /**
     * Encrypt a plaintext token for storage.
     *
     * @param string $plain Plaintext token value
     *
     * @return string Opaque ciphertext suitable for storage in settings_json
     *
     * @since 0.14.0
     */
    public function encrypt(string $plain): string;

    /**
     * Decrypt a previously-encrypted token.
     *
     * Implementations should tolerate a value that is NOT recognised as their
     * own ciphertext (e.g. a legacy plaintext token written before encryption
     * was enabled) by returning it unchanged, so an upgrade does not lock the
     * user out of their stored credentials.
     *
     * A value that IS recognised as the implementation's own envelope but
     * cannot be authenticated (corrupt payload, rotated key) must return
     * null — never the stored envelope. Callers treat null as "credential
     * invalid": the row is flagged for re-authorization instead of the raw
     * ciphertext being sent upstream as a bearer token, which would fail
     * with silent permanent 401s (S-server-metadata-25, finding -043).
     *
     * @param string $cipher Ciphertext produced by {@see TokenCipher::encrypt()}
     *
     * @return string|null The decrypted plaintext token, the input unchanged
     *                     for unrecognised (legacy plaintext) values, or null
     *                     when a recognised envelope fails authentication
     *
     * @since 0.14.0
     */
    public function decrypt(string $cipher): ?string;
}
