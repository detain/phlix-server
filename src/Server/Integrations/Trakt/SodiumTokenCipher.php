<?php

declare(strict_types=1);

namespace Phlix\Server\Integrations\Trakt;

use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;

/**
 * libsodium-backed {@see TokenCipher} for encrypting OAuth tokens at rest
 * (step S1).
 *
 * Uses authenticated symmetric encryption ({@see \sodium_crypto_secretbox()},
 * XSalsa20-Poly1305) with a fresh random 24-byte nonce per call. The stored
 * value is `"v1:" . base64( nonce || ciphertext )` so:
 *  - the version tag lets {@see SodiumTokenCipher::decrypt()} distinguish its
 *    own ciphertext from a legacy plaintext token (written before encryption
 *    was enabled) and pass the latter through unchanged, and
 *  - the random nonce is recovered from the head of the payload on decrypt.
 *
 * The 32-byte secret key is supplied by the host (resolved from plugin config)
 * or, when none is usable, auto-derived into a 0600 key file passed to
 * {@see SodiumTokenCipher::fromConfig()} as `$keyFile`. Construct via
 * {@see SodiumTokenCipher::fromConfig()} which accepts the key as base64, hex,
 * or raw 32 bytes.
 *
 * Failure posture (S-server-metadata-25, findings -013/-043):
 *  - decrypt() returns NULL (never the stored envelope) when a `v1:`-tagged
 *    value fails authentication, so a corrupt or key-rotated row can never be
 *    forwarded upstream as a bearer token;
 *  - untagged values still pass through byte-identical (legacy plaintext), with
 *    a one-shot info note per worker so the migration path is visible;
 *  - fromConfig() degrading to "no cipher" logs a ONE-TIME warning instead of
 *    falling to silent plaintext at rest.
 *
 * @package Phlix\Server\Integrations\Trakt
 * @since   0.14.0
 */
final class SodiumTokenCipher implements TokenCipher
{
    /**
     * Marker prefix identifying a value encrypted by this cipher. A stored
     * token lacking this prefix is treated as legacy plaintext on decrypt.
     */
    private const PREFIX = 'v1:';

    /**
     * One-shot latch: the "encryption is OFF, tokens stored in plaintext"
     * warning is logged at most once per worker process, mirroring how the
     * other boot-time posture warnings in this codebase avoid resident-worker
     * log flooding while still never being silent.
     */
    private static bool $plaintextDegradeWarned = false;

    /** One-shot latch for key-file posture warnings (unreadable/loose modes). */
    private static bool $keyFileWarned = false;

    /** One-shot info latch for the legacy-plaintext passthrough branch. */
    private static bool $legacyPassthroughNoted = false;

    /**
     * @param string $key Raw 32-byte (SODIUM_CRYPTO_SECRETBOX_KEYBYTES) secret key
     *
     * @throws \InvalidArgumentException When the key is not exactly 32 bytes.
     */
    public function __construct(private readonly string $key)
    {
        if (strlen($this->key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new \InvalidArgumentException(
                sprintf(
                    'Trakt token encryption key must be exactly %d bytes, got %d.',
                    SODIUM_CRYPTO_SECRETBOX_KEYBYTES,
                    strlen($this->key),
                )
            );
        }
    }

    /**
     * Build a cipher from a host-config key string, or return null when no
     * usable key could be established (so the caller can degrade to
     * store-as-is — now loudly, once per worker, never silently).
     *
     * Accepts the key as:
     *  - raw 32 bytes,
     *  - base64 (standard) of 32 bytes, or
     *  - 64-char hex of 32 bytes.
     *
     * When `$rawKey` yields no usable key and `$keyFile` names a path, the
     * cipher is read from (or, on first use, atomically derived into) that
     * file — a 0600 secret created with the same birth-mode discipline as the
     * TLS/Ed25519 key material elsewhere in the estate (finding -013: prefer
     * zero-config encryption-on over silent plaintext). File-system trouble
     * never throws in a resident worker: it degrades to null with a one-time
     * warning.
     *
     * @param mixed       $rawKey  The `token_encryption_key` config value (any type)
     * @param string|null $keyFile Optional path to a 0600 at-rest key file
     *
     * @return self|null A cipher when a valid 32-byte key was decoded or the
     *                   key file succeeded, else null (plaintext at rest,
     *                   warned once)
     *
     * @since 0.14.0
     */
    public static function fromConfig(mixed $rawKey, ?string $keyFile = null): ?self
    {
        $configured = is_string($rawKey) && $rawKey !== '';
        if ($configured) {
            $key = self::decodeKey($rawKey);
            if ($key !== null) {
                return new self($key);
            }
        }

        // No usable configured key: prefer an auto-derived 0600 key file over
        // silent plaintext (S-server-metadata-25).
        if ($keyFile !== null && $keyFile !== '') {
            $fromFile = self::fromKeyFile($keyFile);
            if ($fromFile !== null) {
                return $fromFile;
            }
        }

        self::warnPlaintextDegrade($configured);
        return null;
    }

    /**
     * Read (or first-use derive) the cipher's key from a 0600 file.
     *
     * Fail-safe by design: every file-system outcome degrades to null with a
     * one-time warning — nothing here throws inside a resident worker, and no
     * key material is ever written to a log line.
     */
    private static function fromKeyFile(string $keyFile): ?self
    {
        if (is_file($keyFile)) {
            return self::cipherFromKeyFileContents($keyFile);
        }

        $dir = dirname($keyFile);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            self::warnKeyFile('directory for it could not be created');
            return null;
        }

        // tempnam() is 0600-from-birth regardless of umask, so the freshly
        // generated secret is world-readable at no point between creation and
        // publication (same discipline as Ed25519KeyManager::writePrivateKeyAtomically).
        $tmp = @tempnam($dir, 'trakt-token-key-');
        if ($tmp === false) {
            self::warnKeyFile('temp file could not be created');
            return null;
        }

        $written = @file_put_contents($tmp, base64_encode(sodium_crypto_secretbox_keygen()));
        if ($written === false) {
            @unlink($tmp);
            self::warnKeyFile('key could not be written');
            return null;
        }
        // Belt-and-suspenders: tempnam is already 0600; chmod keeps the
        // guarantee explicit if that ever changes.
        @chmod($tmp, 0600);

        // EXCLUSIVE create, never clobber: link() fails EEXIST when a racing
        // worker already published its key at this path, where rename() would
        // silently REPLACE that winner and leave the racers holding different
        // resident keys (S-server-metadata-25 r1). The unlink retires our temp
        // name on either outcome; the read-back below then converges on the
        // file that actually owns the path.
        if (!@link($tmp, $keyFile)) {
            @unlink($tmp);
            // A concurrent worker may have won the race — its file is just as
            // good, so fall through to the read path before giving up.
            if (is_file($keyFile)) {
                return self::cipherFromKeyFileContents($keyFile);
            }
            self::warnKeyFile('key could not be moved into place');
            return null;
        }
        @unlink($tmp);

        // Read the FINAL bytes back rather than trusting the in-memory
        // candidate: concurrent derivations converge on the file that ends up
        // in place, not on whatever this worker happened to generate.
        return self::cipherFromKeyFileContents($keyFile);
    }

    /**
     * Decode an existing key file's contents into a cipher, warning (once) and
     * degrading to null when the file is unreadable, malformed, or looser
     * than 0600.
     */
    private static function cipherFromKeyFileContents(string $keyFile): ?self
    {
        $contents = @file_get_contents($keyFile);
        if (!is_string($contents)) {
            self::warnKeyFile('it is unreadable');
            return null;
        }

        $key = self::decodeKey(trim($contents));
        if ($key === null) {
            self::warnKeyFile('its contents are not a decodable 32-byte key');
            return null;
        }

        $mode = @fileperms($keyFile);
        if (is_int($mode) && ($mode & 077) !== 0) {
            self::warnKeyFile('its permissions are group/world-accessible');
        }

        return new self($key);
    }

    /** One-shot operator warning for the key-file leg (never names the path's contents). */
    private static function warnKeyFile(string $reason): void
    {
        if (self::$keyFileWarned) {
            return;
        }
        self::$keyFileWarned = true;
        LoggerFactory::get(LogChannels::AUTH)->warning(
            'trakt: token encryption key file is unusable because ' . $reason
            . '; continuing without it (logged once per worker).',
        );
    }

    /**
     * One-shot operator warning when no cipher could be established, so the
     * plaintext-at-rest degrade is loud exactly once per worker instead of
     * silent (finding -013).
     *
     * @param bool $keyWasBad True when a non-empty key was configured but could
     *                        not be decoded (vs no key configured at all).
     */
    private static function warnPlaintextDegrade(bool $keyWasBad): void
    {
        if (self::$plaintextDegradeWarned) {
            return;
        }
        self::$plaintextDegradeWarned = true;
        LoggerFactory::get(LogChannels::AUTH)->warning(sprintf(
            'trakt: token encryption is OFF because %s; OAuth tokens will be stored in PLAINTEXT at rest '
            . '(logged once per worker). Set TRAKT_TOKEN_ENCRYPTION_KEY to a raw 32-byte, 64-char hex, '
            . 'or base64-of-32-bytes value to enable it.',
            $keyWasBad ? 'the configured key is unusable' : 'no usable key is configured',
        ));
    }

    /**
     * Reset the one-shot warning/info latches. Test seam only (mirrors the
     * repo's reset*ForTesting convention, e.g.
     * {@see \Phlix\Server\Http\Middleware\CorsManager::resetFromEnvMemoForTesting()}).
     */
    public static function resetWarningLatchesForTesting(): void
    {
        self::$plaintextDegradeWarned = false;
        self::$keyFileWarned = false;
        self::$legacyPassthroughNoted = false;
    }

    /**
     * Decode a config key string into raw 32 bytes.
     *
     * @param string $rawKey The configured key (raw/base64/hex)
     *
     * @return string|null Raw 32-byte key, or null when it cannot be decoded
     */
    private static function decodeKey(string $rawKey): ?string
    {
        // Already raw 32 bytes.
        if (strlen($rawKey) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            return $rawKey;
        }

        // 64-char hex.
        if (
            strlen($rawKey) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES * 2
            && ctype_xdigit($rawKey)
        ) {
            $bin = @hex2bin($rawKey);
            if (is_string($bin) && strlen($bin) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
                return $bin;
            }
        }

        // Standard base64.
        $decoded = base64_decode($rawKey, true);
        if (is_string($decoded) && strlen($decoded) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            return $decoded;
        }

        return null;
    }

    /**
     * @inheritDoc
     */
    public function encrypt(string $plain): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = sodium_crypto_secretbox($plain, $nonce, $this->key);

        return self::PREFIX . base64_encode($nonce . $cipher);
    }

    /**
     * @inheritDoc
     */
    public function decrypt(string $cipher): ?string
    {
        // Legacy plaintext (or anything not produced by this cipher): pass
        // through so an upgrade does not lock the user out of existing stored
        // tokens. Noted once per worker — a configured cipher seeing untagged
        // rows is expected only during the migration window (finding -043).
        if (!str_starts_with($cipher, self::PREFIX)) {
            if (!self::$legacyPassthroughNoted) {
                self::$legacyPassthroughNoted = true;
                LoggerFactory::get(LogChannels::AUTH)->notice(
                    'trakt: decrypt() received an untagged value and is passing it through as '
                    . 'legacy plaintext (logged once per worker).',
                );
            }
            return $cipher;
        }

        $payload = base64_decode(substr($cipher, strlen(self::PREFIX)), true);
        if (!is_string($payload) || strlen($payload) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            // Corrupt/truncated v1 envelope: the stored value cannot be a
            // usable credential. Returning null lets callers mark the row for
            // re-authorization; handing the raw 'v1:...' envelope back would
            // make it a permanently-401ing bearer token (finding -043).
            return null;
        }

        $nonce = substr($payload, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $body = substr($payload, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        $plain = sodium_crypto_secretbox_open($body, $nonce, $this->key);
        if ($plain === false) {
            // Wrong key (rotation) or tampered ciphertext: null, not the
            // envelope — and still no throw inside a resident worker.
            return null;
        }

        return $plain;
    }
}
