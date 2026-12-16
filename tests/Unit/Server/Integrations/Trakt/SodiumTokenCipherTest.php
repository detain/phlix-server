<?php

/**
 * Phlix media server component: Trakt.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Integrations\Trakt;

use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Shared\Security\SodiumTokenCipher;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * M-4b (security audit 2026-09-30): the server wires `token_encryption_key`
 * into {@see \Phlix\Server\Http\Controllers\TraktOAuthController}, so tokens
 * encrypt at rest for every install that has a key configured — including
 * installs whose `plugins.settings_json` already carries LEGACY PLAINTEXT
 * tokens from the pre-wiring era.
 *
 * Posture law (S-server-metadata-25, findings -013/-043) — these tests pin:
 *  - encrypt() output is version-tagged (`v1:`) and round-trips;
 *  - decrypt() of a legacy plaintext token (anything without the prefix)
 *    returns the input byte-identical, with a one-shot info note per worker;
 *  - decrypt() returns NULL (never the stored envelope) on corrupt /
 *    truncated / wrong-key `v1:` material — a raw 'v1:…' string must never
 *    reach Trakt as a bearer, and nothing throws inside a resident worker;
 *  - fromConfig() accepts raw 32-byte, 64-char hex, and base64 keys;
 *  - degrading to "no cipher" logs a ONE-TIME warning per worker instead of
 *    falling to silent plaintext at rest (-013);
 *  - fromConfig()'s optional $keyFile leg reads — or first-use atomically
 *    derives — a 0600 at-rest key, preferring encryption-on over silence,
 *    and degrades fail-safe (null, warned once) on file-system trouble;
 *  - first-use publication is an EXCLUSIVE create (link, not rename): a path
 *    a racing worker already occupies is never clobbered, so every racer
 *    converges on the winner's bytes or degrades loudly (r1 of -25).
 *
 * PLATE-12b (shared v0.60.0 cipher promotion): the server-side family
 * RETIRED onto {@see \Phlix\Shared\Security\SodiumTokenCipher} — no shim.
 * This suite now pins the SAME laws against the shared class, plus the
 * server posture duty the shared kernel deliberately leaves to the host:
 * notices only reach the AUTH channel when the host injects its logger
 * (the shared class logs through its seam and stays silent without one).
 * Wire compatibility with pre-rewire ciphertext is pinned separately in
 * CipherSharedDelegationTest.
 *
 * @package Phlix\Tests\Unit\Server\Integrations\Trakt
 */
final class SodiumTokenCipherTest extends TestCase
{
    private const TOKEN = 'trakt-access-token-0f3d9a';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // The one-shot latches are process-scoped; every test starts from a
        // known-flat state so log assertions never depend on test order.
        SodiumTokenCipher::resetWarningLatchesForTesting();
    }

    private function cipher(?LoggerInterface $logger = null): SodiumTokenCipher
    {
        return new SodiumTokenCipher(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES), $logger);
    }

    public function test_encrypt_tags_output_with_version_prefix(): void
    {
        $encrypted = $this->cipher()->encrypt(self::TOKEN);

        $this->assertStringStartsWith('v1:', $encrypted);
        $this->assertNotSame(self::TOKEN, $encrypted, 'plaintext must not be stored verbatim');
    }

    public function test_round_trip_recovers_plaintext(): void
    {
        $cipher = $this->cipher();

        $this->assertSame(self::TOKEN, $cipher->decrypt($cipher->encrypt(self::TOKEN)));
    }

    public function test_each_encryption_uses_a_fresh_nonce(): void
    {
        $cipher = $this->cipher();

        $this->assertNotSame($cipher->encrypt(self::TOKEN), $cipher->encrypt(self::TOKEN));
    }

    /**
     * THE load-bearing M-4b pin: a token stored BEFORE encryption was wired
     * has no `v1:` prefix; decrypt() must hand it back untouched so existing
     * installs keep working the moment a key is configured.
     */
    public function test_decrypt_passes_legacy_plaintthrough_unchanged(): void
    {
        $legacyPlaintext = 'ghp_LikeStoredTokenBeforeEncryptionWasWired_1234567890';

        $this->assertSame(
            $legacyPlaintext,
            $this->cipher()->decrypt($legacyPlaintext),
            'legacy plaintext must round-trip through decrypt() byte-identical'
        );
    }

    public function test_decrypt_returns_null_on_corrupt_base64_payload(): void
    {
        $corrupt = 'v1:!!!not-valid-base64!!!';

        $this->assertNull(
            $this->cipher()->decrypt($corrupt),
            'a corrupt v1: envelope must read as "credential invalid" (null), never as the stored string (-043)'
        );
    }

    public function test_decrypt_returns_null_on_truncated_payload(): void
    {
        // Valid base64 but shorter than the 24-byte nonce -> cannot decrypt.
        $truncated = 'v1:' . base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES - 1));

        $this->assertNull(
            $this->cipher()->decrypt($truncated),
            'a truncated v1: envelope must yield null so the row is flagged for re-auth'
        );
    }

    public function test_decrypt_returns_null_under_wrong_key(): void
    {
        $writer = $this->cipher();
        $reader = $this->cipher();

        $encrypted = $writer->encrypt(self::TOKEN);

        $this->assertNull(
            $reader->decrypt($encrypted),
            'a failed secretbox_open must return null (re-auth signal) without throwing inside a resident worker'
        );
    }

    public function test_from_config_accepts_raw_hex_and_base64_encodings(): void
    {
        $raw = random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);

        foreach (['raw' => $raw, 'hex' => bin2hex($raw), 'base64' => base64_encode($raw)] as $label => $candidate) {
            $cipher = SodiumTokenCipher::fromConfig($candidate);

            $this->assertInstanceOf(SodiumTokenCipher::class, $cipher, "{$label}-encoded key must build a cipher");
            $this->assertSame(self::TOKEN, $cipher->decrypt($cipher->encrypt(self::TOKEN)));
        }
    }

    public function test_from_config_returns_null_for_unusable_values(): void
    {
        $this->assertNull(SodiumTokenCipher::fromConfig(null));
        $this->assertNull(SodiumTokenCipher::fromConfig(''));
        $this->assertNull(SodiumTokenCipher::fromConfig(42));
        $this->assertNull(SodiumTokenCipher::fromConfig('too-short'), 'undecodable key must degrade to plaintext storage, not crash');
    }

    public function test_constructor_rejects_non_thirty_two_byte_keys(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new SodiumTokenCipher(str_repeat('k', 16));
    }

    // -----------------------------------------------------------------
    //  -013 posture pins: loud degrade, auto-derived 0600 key file.
    // -----------------------------------------------------------------

    public function test_plaintext_degrade_is_warned_exactly_once_per_worker(): void
    {
        $log = self::capturedErrorLog(static function (): void {
            // Same worker, several degrade opportunities, mixed reasons
            // (no key configured vs configured-but-unusable): one line total.
            // The host injects its AUTH-channel logger — the shared class
            // keeps the latches but stays silent without that seam (PLATE-12b).
            $logger = LoggerFactory::get(LogChannels::AUTH);
            SodiumTokenCipher::fromConfig(null, null, $logger);
            SodiumTokenCipher::fromConfig('', null, $logger);
            SodiumTokenCipher::fromConfig('too-short', null, $logger);
        });

        $this->assertSame(
            1,
            substr_count($log, 'token encryption is OFF'),
            'the silent-plaintext boot must warn once, never zero times and never per call'
        );
        $this->assertStringContainsString('PLAINTEXT', $log);
        $this->assertStringContainsString('token_encryption_key setting', $log);
    }

    public function test_from_config_derives_a_0600_key_file_and_stays_stable_across_instances(): void
    {
        $dir = self::makeScratchDir();
        $keyFile = $dir . '/trakt.key';

        try {
            $first = SodiumTokenCipher::fromConfig(null, $keyFile);
            $this->assertInstanceOf(SodiumTokenCipher::class, $first, 'an absent configured key must prefer the auto-derived key file over plaintext');
            $this->assertFileExists($keyFile);

            clearstatcache(true, $keyFile);
            $mode = fileperms($keyFile);
            $this->assertIsInt($mode);
            $this->assertSame(0, $mode & 077, 'the derived at-rest key must be 0600 from birth — group/world-accessible secret material is the -013 defect');

            // A second "boot" (fresh worker-equivalent) must converge on the
            // SAME key: envelopes from one instance open in the other.
            $second = SodiumTokenCipher::fromConfig('', $keyFile);
            $this->assertInstanceOf(SodiumTokenCipher::class, $second);
            $this->assertSame(self::TOKEN, $second->decrypt($first->encrypt(self::TOKEN)));
            $this->assertSame(self::TOKEN, $first->decrypt($second->encrypt(self::TOKEN)));
        } finally {
            self::removeScratchDir($dir);
        }
    }

    public function test_from_config_key_file_leg_recovers_from_unusable_configured_key(): void
    {
        $dir = self::makeScratchDir();
        $keyFile = $dir . '/trakt.key';

        try {
            // A configured-but-undecodable key must NOT silently disable
            // encryption while a key file can still save the posture.
            $cipher = SodiumTokenCipher::fromConfig('not-a-32-byte-key', $keyFile);

            $this->assertInstanceOf(SodiumTokenCipher::class, $cipher);
            $this->assertSame(self::TOKEN, $cipher->decrypt($cipher->encrypt(self::TOKEN)));
        } finally {
            self::removeScratchDir($dir);
        }
    }

    public function test_from_config_key_file_failure_degrades_fail_safe(): void
    {
        // '/dev/null/trakt.key': its "directory" cannot exist as a directory,
        // so the derive path must return null — no throw in a resident worker.
        $this->assertNull(SodiumTokenCipher::fromConfig(null, '/dev/null/trakt.key'));
    }

    /**
     * S-server-metadata-25 r1: first-use key publication must be an EXCLUSIVE
     * create. POSIX rename() silently replaces whatever owns the target path,
     * so two racing workers could each end up resident with a DIFFERENT key;
     * link() refuses with EEXIST instead and the leg converges on the winner
     * (or degrades loudly). A broken symlink is the one single-threaded state
     * that drives the derivation leg against an already-occupied path:
     * is_file() reads "no key yet" while the NAME itself is taken.
     */
    public function test_first_use_derivation_never_clobbers_an_occupied_key_path(): void
    {
        $dir = self::makeScratchDir();
        $keyFile = $dir . '/trakt.key';
        $ghost = $dir . '/never-derives-here';

        try {
            self::assertTrue(symlink($ghost, $keyFile));

            $log = self::capturedErrorLog(function () use ($keyFile): void {
                $this->assertNull(
                    SodiumTokenCipher::fromConfig(null, $keyFile, LoggerFactory::get(LogChannels::AUTH)),
                    'a derivation whose path is already taken must degrade to null, never overwrite-and-adopt'
                );
            });

            $this->assertSame(
                1,
                substr_count($log, 'key could not be moved into place'),
                'the exclusive-create refusal warns through the existing key-file posture channel'
            );
            $this->assertTrue(
                is_link($keyFile),
                'the race path must never replace the occupant of the key path'
            );
            $this->assertSame(
                $ghost,
                readlink($keyFile),
                'the surviving entry stays the original file, not a freshly derived key'
            );
            $this->assertFalse(
                is_file($keyFile),
                'no fresh key material may materialize at the occupied name'
            );
            $this->assertSame(
                [],
                glob($dir . '/phlix-token-cipher-key-*') ?: [],
                'the losing temp candidate is unlinked, never leaked beside the winner'
            );
        } finally {
            self::removeScratchDir($dir);
        }
    }

    /**
     * S-server-metadata-25 r1, the surviving-bytes half of the same law: an
     * already-published key file is READ, never re-derived over — a second
     * "boot" onto the occupied path converges on the winner's key.
     */
    public function test_first_use_derivation_on_an_existing_key_file_keeps_the_original_bytes(): void
    {
        $dir = self::makeScratchDir();
        $keyFile = $dir . '/trakt.key';
        $originalKey = base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));

        try {
            file_put_contents($keyFile, $originalKey);
            chmod($keyFile, 0600);

            $cipher = SodiumTokenCipher::fromConfig(null, $keyFile);

            $this->assertInstanceOf(SodiumTokenCipher::class, $cipher);
            $this->assertSame(
                $originalKey,
                (string) file_get_contents($keyFile),
                'the key file bytes survive every derivation leg — no clobber victim'
            );

            // The resident cipher holds the file's key, not a fresh candidate:
            // envelopes open under a cipher built directly from the original.
            $original = new SodiumTokenCipher((string) base64_decode($originalKey, true));
            $this->assertSame(self::TOKEN, $original->decrypt($cipher->encrypt(self::TOKEN)));
        } finally {
            self::removeScratchDir($dir);
        }
    }

    public function test_key_file_failure_is_warned_exactly_once_per_worker(): void
    {
        $log = self::capturedErrorLog(static function (): void {
            $logger = LoggerFactory::get(LogChannels::AUTH);
            SodiumTokenCipher::fromConfig(null, '/dev/null/trakt.key', $logger);
            SodiumTokenCipher::fromConfig(null, '/dev/null/trakt.key', $logger);
        });

        $this->assertSame(
            1,
            substr_count($log, 'token encryption key file is unusable'),
            'key-file posture trouble warns once per worker, not per attempt'
        );
    }

    public function test_legacy_passthrough_is_noted_exactly_once_per_worker(): void
    {
        $log = self::capturedErrorLog(function (): void {
            // Built inside the capture window so the shared class's note
            // lands on the AUTH channel the harness is reading (PLATE-12b).
            $cipher = $this->cipher(LoggerFactory::get(LogChannels::AUTH));
            $this->assertSame('legacy-one', $cipher->decrypt('legacy-one'));
            $this->assertSame('legacy-two', $cipher->decrypt('legacy-two'));
            // A recognised envelope must not churn the note either way.
            $this->assertSame(self::TOKEN, $cipher->decrypt($cipher->encrypt(self::TOKEN)));
        });

        $this->assertSame(
            1,
            substr_count($log, 'untagged value'),
            'the migration-window passthrough is a one-shot info note, visible but never a flood'
        );
    }

    // -----------------------------------------------------------------
    //  Helpers
    // -----------------------------------------------------------------

/**
     * Run $read with the shared LoggerFactory pointed at a scratch stream
     * handler and return what the channel logged (S-server-once-26: cipher
     * notices moved from raw stderr to the AUTH channel; same temp logger.php
     * shape as DashControllerTest::captureHttpLog).
     */
    private static function capturedErrorLog(callable $read): string
    {
        $dir = sys_get_temp_dir() . '/phlix-once26-sodium-' . uniqid('', true);
        mkdir($dir, 0775, true);
        $file = $dir . '/channel.log';
        file_put_contents(
            $dir . '/logger.php',
            "<?php\nreturn [\n"
            . "    'default' => 'file',\n"
            . "    'handlers' => [\n"
            . "        'file' => [\n"
            . "            'type' => 'stream',\n"
            . "            'path' => " . var_export($file, true) . ",\n"
            . "            'level' => 'debug',\n"
            . "        ],\n"
            . "    ],\n"
            . "];\n",
        );
        LoggerFactory::reset();
        LoggerFactory::init($dir . '/logger.php');

        try {
            $read();

            return (string) file_get_contents($file);
        } finally {
            LoggerFactory::reset();
            foreach ([$file, $dir . '/logger.php'] as $scratch) {
                if (is_file($scratch)) {
                    unlink($scratch);
                }
            }
            @rmdir($dir);
        }
    }

    private static function makeScratchDir(): string
    {
        $dir = sys_get_temp_dir() . '/phlix-traktcipher-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($dir, 0700));

        return $dir;
    }

    private static function removeScratchDir(string $dir): void
    {
        foreach ((array) glob($dir . '/*') as $leftover) {
            if (is_string($leftover)) {
                @unlink($leftover);
            }
        }
        @rmdir($dir);
    }

    #[\Override]
    protected function tearDown(): void
    {
        parent::tearDown();
        // 2026-12-16 (PHPUnit 12, CI-serial Server corpus): this file points the logging
        // factory at a temp config; restore the shipped config at every test exit so the
        // next file in the one-process run never resolves a deleted path and belts its
        // zero-handler announcement into an innocent test.
        LoggerFactory::reset();
        LoggerFactory::init(dirname(__DIR__, 5) . '/config/logger.php');
    }
}
