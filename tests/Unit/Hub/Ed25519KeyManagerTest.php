<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Hub;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Phlix\Hub\Ed25519KeyManager;
use Phlix\Hub\KeyPair;
use RuntimeException;
use Throwable;

class Ed25519KeyManagerTest extends TestCase
{
    private string $tmpDir;
    private string $keyPath;

    #[\Override]
    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/phlix-hub-test-' . uniqid();
        mkdir($this->tmpDir, 0755, true);
        $this->keyPath = $this->tmpDir . '/ed25519-test-key.pem';
    }

    #[\Override]
    protected function tearDown(): void
    {
        if (is_dir($this->tmpDir)) {
            self::removeTree($this->tmpDir);
        }
    }

    private static function removeTree(string $path): void
    {
        if (is_dir($path)) {
            foreach (glob($path . '/*') ?: [] as $child) {
                self::removeTree($child);
            }
            @rmdir($path);
            return;
        }

        @unlink($path);
    }

    /**
     * L4: the key directory must be created 0700 and the private key file must
     * be 0600 from birth (tempnam + rename), never world/group-readable at any
     * point — assert no group/other permission bits on either.
     */
    public function test_creates_private_dir_0700_and_key_file_0600(): void
    {
        $dir = $this->tmpDir . '/hub-keys';
        $manager = new Ed25519KeyManager($dir . '/signing.pem');

        $manager->getOrCreateKeyPair();

        $dirPerms = fileperms($dir) & 0777;
        $filePerms = fileperms($dir . '/signing.pem') & 0777;

        // Umask may only remove bits, so assert the security-relevant bound
        // (no group/other access) plus the exact intent for the file.
        $this->assertSame(0, $dirPerms & 0077, 'keys dir must not grant group/other access');
        $this->assertSame(0, $filePerms & 0077, 'private key must not grant group/other access');
        $this->assertSame(0600, $filePerms);
    }

    public function test_generates_keypair_when_not_exists(): void
    {
        $manager = new Ed25519KeyManager($this->keyPath);
        $keyPair = $manager->getOrCreateKeyPair();

        $this->assertInstanceOf(KeyPair::class, $keyPair);
        $this->assertEquals(64, strlen($keyPair->secretKey));
        $this->assertEquals(32, strlen($keyPair->publicKey));
        $this->assertFileExists($this->keyPath);
    }

    public function test_loads_existing_keypair(): void
    {
        $manager1 = new Ed25519KeyManager($this->keyPath);
        $keyPair1 = $manager1->getOrCreateKeyPair();

        $manager2 = new Ed25519KeyManager($this->keyPath);
        $keyPair2 = $manager2->getOrCreateKeyPair();

        $this->assertEquals($keyPair1->secretKey, $keyPair2->secretKey);
        $this->assertEquals($keyPair1->publicKey, $keyPair2->publicKey);
    }

    public function test_rotate_keeps_old_key(): void
    {
        $manager = new Ed25519KeyManager($this->keyPath);
        $original = $manager->getOrCreateKeyPair();

        $rotated = $manager->rotate();

        $this->assertNotEquals($original->secretKey, $rotated->secretKey);
        $this->assertNotEquals($original->publicKey, $rotated->publicKey);
        $this->assertEquals(64, strlen($rotated->secretKey));
        $this->assertEquals(32, strlen($rotated->publicKey));
    }

    // ---------------------------------------------------------------------
    // devices-010 — TOCTOU close: the check-create-load sequence and the
    // rotate overwrite run under an exclusive flock on <key-path>.lock, with
    // the existence re-check inside the lock. The holdout pins below reddened
    // against the pre-cure manager (it neither took the lock nor failed loud:
    // it created/overwrote the key file straight through a foreign lock
    // holder), and green against the locked one.
    // ---------------------------------------------------------------------

    /**
     * Holdout pin, create path: while a foreign process holds the key lock, a
     * manager must queue behind it — waiting out its ceiling and failing
     * loud — and must NOT leave a key file behind. Pre-cure, the manager
     * ignored the lock entirely: it checked existence, generated, and renamed
     * the key into place right through the holder (the exact double-create
     * race that clobbers a sibling's freshly stored key).
     */
    public function test_get_or_create_waits_behind_the_key_lock_instead_of_racing_it(): void
    {
        $manager = new Ed25519KeyManager($this->keyPath, 0.2);

        $lockHandle = @fopen($this->keyPath . '.lock', 'c');
        $this->assertIsResource($lockHandle, 'test must be able to open the lock file first');
        $this->assertTrue(flock($lockHandle, LOCK_EX | LOCK_NB), 'test must win the lock before the manager runs');

        $thrown = null;
        try {
            $manager->getOrCreateKeyPair();
        } catch (RuntimeException $e) {
            $thrown = $e;
        } finally {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }

        clearstatcache(false, $this->keyPath);
        $this->assertNotNull($thrown, 'a locked-out create must fail loud, not act unsynchronized');
        $this->assertStringContainsString('Ed25519 key lock', $thrown->getMessage());
        $this->assertFileDoesNotExist(
            $this->keyPath,
            'a manager that never held the key lock must never touch the key file (the TOCTOU close)'
        );
    }

    /**
     * Holdout pin, rotate path: rotation is a whole-key overwrite, so it is
     * serialized by the same lock. With a foreign holder active, rotate must
     * fail loud and leave the stored key bytes untouched; pre-cure it
     * rename-clobbered an existing key while another writer held the lock.
     */
    public function test_rotate_refuses_to_replace_the_key_while_the_lock_is_held(): void
    {
        $manager = new Ed25519KeyManager($this->keyPath);
        $original = $manager->getOrCreateKeyPair();
        $originalPem = (string) file_get_contents($this->keyPath);

        $lockHandle = @fopen($this->keyPath . '.lock', 'c');
        $this->assertIsResource($lockHandle, 'test must be able to open the lock file');
        $this->assertTrue(
            flock($lockHandle, LOCK_EX | LOCK_NB),
            'test must win the lock (held by the just-finished create, so this is uncontended)'
        );

        $thrown = null;
        try {
            (new Ed25519KeyManager($this->keyPath, 0.2))->rotate();
        } catch (RuntimeException $e) {
            $thrown = $e;
        } finally {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }

        clearstatcache(false, $this->keyPath);
        $this->assertNotNull($thrown, 'a locked-out rotation must fail loud, not overwrite unsynchronized');
        $this->assertStringContainsString('Ed25519 key lock', $thrown->getMessage());
        $this->assertSame(
            $originalPem,
            (string) file_get_contents($this->keyPath),
            'a held-out rotation must leave the stored key bytes untouched'
        );
        $this->assertSame($original->secretKey, $manager->getCurrentPrivateKey());
    }

    /**
     * The two-process race pin: three managers in separate OS processes boot
     * against an ABSENT key file and must converge on one key and one kid —
     * the served kid equal to the independent fingerprint of the key on disk.
     * Children park on a start-file so they cross into the create path within
     * the same microsecond window (the pre-cure overlap where each generated
     * its own pair and rename-clobbered the loser's). This pin demonstrates
     * convergence; the deterministic serialization law is pinned red-first by
     * the two holdout pins above (a free-running race cannot be measured from
     * red reliably on this machine's scheduler).
     */
    public function test_concurrent_managers_converge_on_the_disk_key(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->markTestSkipped('pcntl/posix are required for the forked-manager race harness.');
        }

        $childCount = 3;
        $pids = [];
        $readyFiles = [];
        $resultFiles = [];
        $startFile = $this->tmpDir . '/start-gun';

        for ($i = 0; $i < $childCount; $i++) {
            $readyFiles[$i] = $this->tmpDir . '/ready-' . $i;
            $resultFiles[$i] = $this->tmpDir . '/kid-' . $i;

            $pid = pcntl_fork();
            if ($pid === -1) {
                self::fail('pcntl_fork failed for the race harness');
            }

            if ($pid === 0) {
                // Child: announce readiness, spin for the gun, then race into
                // kid resolution. Never return to PHPUnit state.
                file_put_contents($readyFiles[$i], '1');
                while (true) {
                    clearstatcache(false, $startFile);
                    if (file_exists($startFile)) {
                        break;
                    }
                    usleep(50);
                }

                try {
                    $kid = (new Ed25519KeyManager($this->keyPath))->getKid();
                    file_put_contents($resultFiles[$i], $kid);
                } catch (Throwable $t) {
                    file_put_contents($resultFiles[$i], 'ERR-' . $t->getMessage());
                }
                posix_kill(posix_getpid(), SIGKILL);
            }

            $pids[] = $pid;
        }

        try {
            foreach ($readyFiles as $ready) {
                $deadline = hrtime(true) + 10_000_000_000; // 10 s, monotonic ns
                while (true) {
                    clearstatcache(false, $ready);
                    if (file_exists($ready)) {
                        break;
                    }
                    $this->assertLessThan(
                        $deadline,
                        hrtime(true),
                        'a child never reached its ready barrier: ' . $ready
                            . ' (' . sprintf('%.2f', (hrtime(true) - $deadline) / 1e9) . 's past the deadline)'
                    );
                    usleep(500);
                }
            }

            // Gun: every child is parked on the start-file check.
            touch($startFile);

            $status = 0;
            foreach ($pids as $pid) {
                pcntl_waitpid($pid, $status);
            }

            $kids = [];
            foreach ($resultFiles as $file) {
                $this->assertFileExists($file, 'every child must record an outcome');
                $kids[] = (string) file_get_contents($file);
            }
            foreach ($kids as $kid) {
                $this->assertStringStartsNotWith('ERR-', $kid, 'a racing manager errored: ' . $kid);
            }

            $this->assertCount(
                1,
                array_unique($kids),
                'every manager process must serve the SAME kid, not its own generation'
            );

            $diskKid = self::fingerprintKid(
                sodium_crypto_sign_publickey_from_secretkey(
                    self::secretFromNativePem((string) file_get_contents($this->keyPath))
                )
            );
            $this->assertSame(
                $diskKid,
                $kids[0],
                'the served kid must be the fingerprint of the key that is actually on disk'
            );
        } finally {
            $status = 0;
            foreach ($pids as $pid) {
                posix_kill($pid, SIGKILL);
                pcntl_waitpid($pid, $status);
            }
        }
    }

    public function test_getPublicKeyJwk_returns_valid_structure(): void
    {
        $manager = new Ed25519KeyManager($this->keyPath);
        $manager->getOrCreateKeyPair();
        $jwk = $manager->getPublicKeyJwk();

        $this->assertEquals('OKP', $jwk['kty']);
        $this->assertEquals('Ed25519', $jwk['crv']);
        $this->assertArrayHasKey('x', $jwk);
        $this->assertArrayHasKey('kid', $jwk);
        $this->assertEquals('sig', $jwk['use']);
        $this->assertEquals('EdDSA', $jwk['alg']);
        $this->assertEquals(32, strlen(base64_decode(strtr($jwk['x'], '-_', '+/'))));
    }

    public function test_invalid_pem_throws(): void
    {
        file_put_contents($this->keyPath, "-----BEGIN ED25519 PRIVATE KEY-----\nINVALID\n-----END ED25519 PRIVATE KEY-----\n");

        $manager = new Ed25519KeyManager($this->keyPath);

        $this->expectException(InvalidArgumentException::class);
        $manager->getOrCreateKeyPair();
    }

    public function test_kid_is_deterministic(): void
    {
        $manager = new Ed25519KeyManager($this->keyPath);
        $manager->getOrCreateKeyPair();
        $kid1 = $manager->getKid();
        $kid2 = $manager->getKid();

        $this->assertEquals($kid1, $kid2);
        $this->assertNotEmpty($kid1);
    }

    /**
     * B-07 divergence 1 (bug SRV-2.1): the server carried a wall-clock fallback —
     * getKid() on a path whose key file does not (yet) exist minted
     * `gmdate('Y-m-d\TH:i:s\Z')` and memoized it. The hub fixed this law long
     * ago (its class header narrates the production symptom: every restart
     * re-labelled the same persisted key, spurging ENROLLMENT_TOKEN_EXPIRED);
     * this test pins the ported law server-side: the kid is ALWAYS the
     * deterministic fingerprint base64url(SHA-256(raw public key)[0:8]) —
     * resolving it before keygen materializes (and persists) the key, so the
     * stamp can never be minted or served.
     */
    public function test_kid_resolved_before_keygen_is_the_fingerprint_not_a_wall_clock_stamp(): void
    {
        $manager = new Ed25519KeyManager($this->keyPath);
        $kid = $manager->getKid();

        // (1) The old-law shape must not appear: an ISO-8601 second-stamp.
        $this->assertDoesNotMatchRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/',
            $kid,
            'kid must never be a wall-clock timestamp (hub-stable-kid law)'
        );

        // (2) Lazy repair: resolving the kid persists the keypair to disk.
        $this->assertFileExists($this->keyPath, 'kid resolution must materialize the key file');

        // (3) The returned kid equals the fingerprint of the NOW-PERSISTED key,
        //     computed independently here — not via the class under test.
        $publicKey = sodium_crypto_sign_publickey_from_secretkey(
            $this->secretFromNativePem((string) file_get_contents($this->keyPath))
        );
        $this->assertSame(self::fingerprintKid($publicKey), $kid);

        // (4) Mutation proof: the equality actually bites — the kid for a
        //     different public key must differ (kid is bound to THIS key).
        $otherKey = sodium_crypto_sign_keypair();
        $this->assertNotSame(
            self::fingerprintKid(substr($otherKey, 64)),
            $kid
        );
    }

    /**
     * Restart stability (the ported hub law verbatim in behavior): two manager
     * instances on the same key file — simulating a process restart — must
     * resolve the identical kid, and that kid must be the byte-identical
     * fingerprint already handed to pairing/JWKS consumers before this change.
     * This is the transition evidence that no existing pairing re-keys.
     */
    public function test_kid_is_stable_across_two_load_instances_and_matches_independent_fingerprint(): void
    {
        $boot1 = new Ed25519KeyManager($this->keyPath);
        $keyPair = $boot1->getOrCreateKeyPair();
        $kid1 = $boot1->getKid();

        $boot2 = new Ed25519KeyManager($this->keyPath);
        $kid2 = $boot2->getKid();
        $kid3 = $boot2->getPublicKeyJwk()['kid'];

        $expected = self::fingerprintKid($keyPair->publicKey);
        $this->assertSame($expected, $kid1, 'first-boot kid must equal the independent fingerprint');
        $this->assertSame($expected, $kid2, 'reloaded kid must equal the same fingerprint (no re-stamping)');
        $this->assertSame($expected, $kid3, 'JWK kid must carry the same fingerprint');
    }

    /**
     * Source-level pin for "no date() in the kid path": the wall-clock minter
     * is deleted, not merely unreached — a future edit must not resurrect a
     * time-derived kid on any path of this class.
     */
    public function test_key_manager_source_carries_no_wall_clock_kid_minter(): void
    {
        $src = file_get_contents(dirname(__DIR__, 3) . '/src/Hub/Ed25519KeyManager.php');
        $this->assertIsString($src);
        $this->assertStringNotContainsString('gmdate(', $src, 'no gmdate anywhere in the key manager');
        $this->assertStringNotContainsString('date(', $src, 'no wall-clock call in the kid path');
        $this->assertStringNotContainsString('generateKidForNow', $src, 'the timestamp-kid minter must stay deleted');
    }

    /**
     * Extracts the 64-byte native secret from this application's own PEM label
     * (same decode the manager does), for independent fingerprint verification.
     */
    private static function secretFromNativePem(string $pem): string
    {
        if (!preg_match('/-----BEGIN ED25519 PRIVATE KEY-----(.*?)-----END ED25519 PRIVATE KEY-----/s', $pem, $m)) {
            self::fail('key file is not in the native format: ' . $pem);
        }
        $b64 = preg_replace('/\s+/', '', $m[1]);
        $decoded = base64_decode(strtr((string) $b64, '-_', '+/'), true);
        if ($decoded === false || strlen($decoded) < 64) {
            self::fail('native PEM body did not decode to a 64-byte secret');
        }

        return substr($decoded, 0, 64);
    }

    /**
     * The server kid form: base64url of the FIRST 8 BYTES of SHA-256 over the
     * raw 32-byte public key — computed here independently of the class under
     * test so the pin cannot drift with an implementation rewrite.
     */
    private static function fingerprintKid(string $publicKey): string
    {
        return self::base64UrlEncode(substr(hash('sha256', $publicKey, true), 0, 8));
    }

    public function test_getCurrentPrivateKey_returns_64_bytes(): void
    {
        $manager = new Ed25519KeyManager($this->keyPath);
        $keyPair = $manager->getOrCreateKeyPair();

        $privateKey = $manager->getCurrentPrivateKey();

        $this->assertEquals($keyPair->secretKey, $privateKey);
        $this->assertEquals(64, strlen($privateKey));
    }

    // ---------------------------------------------------------------------
    // SV-4.16 — PKCS#8 Ed25519 tolerance (reader accepts the standard
    // `-----BEGIN PRIVATE KEY-----` label) + rejection of non-Ed25519 /
    // malformed keys. Every key fixture is generated at runtime; no real
    // or production private-key material is committed.
    // ---------------------------------------------------------------------

    /**
     * Case 1 — a standard PKCS#8 v1 Ed25519 key (the shape produced by
     * `openssl genpkey -algorithm Ed25519`, 48-byte DER) loads and yields the
     * public key independently derived from the very same seed. Self-consistent:
     * the expected `x` is computed from the seed via sodium, not hardcoded.
     */
    public function test_loads_standard_pkcs8_v1_ed25519_key(): void
    {
        $seed = random_bytes(32);
        $publicKey = sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed));
        $expectedX = self::base64UrlEncode($publicKey);

        file_put_contents($this->keyPath, self::pkcs8V1Pem($seed));

        $manager = new Ed25519KeyManager($this->keyPath);
        $keyPair = $manager->getOrCreateKeyPair();
        $jwk = $manager->getPublicKeyJwk();

        // The seed expands to the full 64-byte libsodium secret, and the parsed
        // public key equals the one derived from the same seed.
        $this->assertEquals(64, strlen($keyPair->secretKey));
        $this->assertSame($publicKey, $keyPair->publicKey);
        $this->assertSame($expectedX, $jwk['x']);

        // Mutation proof: the assertion actually bites — a public key that does
        // NOT come from this seed must never compare equal.
        $wrongX = self::base64UrlEncode(str_repeat("\x00", 32));
        $this->assertNotSame($wrongX, $jwk['x']);
    }

    /**
     * Case 2 — a PKCS#8 v2 `OneAsymmetricKey` (RFC 5958) that additionally
     * carries the `[1]` public-key attribute (~83-byte DER) parses to the same
     * public key. The seed precedes attributes per RFC 5958, so the first
     * `04 22 04 20` framing is the private key and the trailing public key is
     * ignored by the reader.
     */
    public function test_loads_pkcs8_v2_oneAsymmetricKey_ignoring_trailing_public_key(): void
    {
        $seed = random_bytes(32);
        $publicKey = sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed));
        $expectedX = self::base64UrlEncode($publicKey);

        file_put_contents($this->keyPath, self::pkcs8V2Pem($seed, $publicKey));

        $manager = new Ed25519KeyManager($this->keyPath);
        $keyPair = $manager->getOrCreateKeyPair();
        $jwk = $manager->getPublicKeyJwk();

        $this->assertEquals(64, strlen($keyPair->secretKey));
        $this->assertSame($publicKey, $keyPair->publicKey);
        $this->assertSame($expectedX, $jwk['x']);
    }

    /**
     * Case 3 — backward-compat guard: a key generated by this application
     * (written by `buildPem()` in the native `-----BEGIN ED25519 PRIVATE KEY-----`
     * format) still round-trips through the refactored `parsePem()` dispatcher to
     * a valid 64-byte secret and the correct public JWK.
     */
    public function test_native_format_roundtrip_still_parses(): void
    {
        $writer = new Ed25519KeyManager($this->keyPath);
        $generated = $writer->getOrCreateKeyPair();
        $expectedX = self::base64UrlEncode($generated->publicKey);

        // The on-disk file must be the native label (writer is unchanged).
        $pem = file_get_contents($this->keyPath);
        $this->assertIsString($pem);
        $this->assertStringContainsString('-----BEGIN ED25519 PRIVATE KEY-----', $pem);

        $reader = new Ed25519KeyManager($this->keyPath);
        $reloaded = $reader->getOrCreateKeyPair();

        $this->assertEquals(64, strlen($reloaded->secretKey));
        $this->assertSame($generated->secretKey, $reloaded->secretKey);
        $this->assertSame($generated->publicKey, $reloaded->publicKey);
        $this->assertSame($expectedX, $reader->getPublicKeyJwk()['x']);
    }

    /**
     * Case 4 — an RSA-2048 PKCS#8 key wears the same `-----BEGIN PRIVATE KEY-----`
     * label but is rejected at the OID gate (no `06 03 2b 65 70`, no
     * `04 22 04 20` seed framing), so `loadKeyPair()` throws instead of
     * mis-reading arbitrary bytes as an Ed25519 seed.
     */
    public function test_rejects_rsa_pkcs8_key(): void
    {
        $res = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'private_key_bits' => 2048,
        ]);
        if ($res === false) {
            self::fail('openssl_pkey_new failed to generate an RSA key fixture');
        }
        $rsaPem = '';
        if (!openssl_pkey_export($res, $rsaPem)) {
            self::fail('openssl_pkey_export failed for the RSA key fixture');
        }
        // Sanity: it is a PKCS#8 key (same label) yet contains no Ed25519 markers.
        $this->assertStringContainsString('-----BEGIN PRIVATE KEY-----', $rsaPem);

        file_put_contents($this->keyPath, $rsaPem);
        $manager = new Ed25519KeyManager($this->keyPath);

        $this->expectException(InvalidArgumentException::class);
        $manager->getOrCreateKeyPair();
    }

    /**
     * Cases 5 & 6 — malformed / truncated / garbage DER and a well-formed
     * PKCS#8 structure carrying a non-Ed25519 OID are all rejected (parse
     * returns null → `loadKeyPair()` throws). No fatal, no out-of-bounds read.
     *
     * @param string $pem A PKCS#8-labelled PEM that must not load.
     */
    #[DataProvider('provideRejectedPkcs8Pems')]
    public function test_rejects_malformed_or_wrong_oid_pkcs8(string $pem): void
    {
        file_put_contents($this->keyPath, $pem);
        $manager = new Ed25519KeyManager($this->keyPath);

        $this->expectException(InvalidArgumentException::class);
        $manager->getOrCreateKeyPair();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function provideRejectedPkcs8Pems(): array
    {
        // A well-formed PKCS#8 frame but with the X25519 OID (1.3.101.110 =>
        // 06 03 2b 65 6e) instead of Ed25519 (…70). The seed framing is present
        // but the OID gate rejects it.
        $wrongOid = self::wrapPkcs8Pem(
            self::derBytes('302e020100300506032b656e04220420') . str_repeat("\x01", 32)
        );

        // The Ed25519 OID is present but the inner `04 22 04 20` seed framing is
        // absent (>= 48 bytes so it clears the length floor) — the seed anchor
        // is not found, so extraction returns null.
        $oidNoSeedFraming = self::wrapPkcs8Pem(
            self::derBytes('06032b6570') . str_repeat("\x00", 45)
        );

        // The Ed25519 OID and the `04 22 04 20` framing are both present, but
        // fewer than 32 seed bytes follow, so the substring length check rejects.
        $truncatedSeed = self::wrapPkcs8Pem(
            str_repeat("\x00", 40) . self::derBytes('06032b6570')
            . self::derBytes('04220420') . str_repeat("\x11", 10)
        );

        return [
            'wrong OID (X25519, not Ed25519)' => [$wrongOid],
            'ed25519 OID but no 04 22 04 20 seed framing' => [$oidNoSeedFraming],
            'ed25519 OID + framing but truncated seed (< 32 bytes)' => [$truncatedSeed],
            // "QUJDRA==" decodes to "ABCD" (4 bytes) — far below the 48-byte floor.
            'truncated DER (< 48 bytes)' => [
                "-----BEGIN PRIVATE KEY-----\nQUJDRA==\n-----END PRIVATE KEY-----\n",
            ],
            'garbage non-base64 body' => [
                "-----BEGIN PRIVATE KEY-----\n!!!not base64!!!\n-----END PRIVATE KEY-----\n",
            ],
            'empty PKCS#8 body' => [
                "-----BEGIN PRIVATE KEY-----\n\n-----END PRIVATE KEY-----\n",
            ],
        ];
    }

    /**
     * Builds a standard PKCS#8 v1 Ed25519 PEM (48-byte DER) wrapping the given
     * 32-byte seed: SEQUENCE { INTEGER 0, AlgorithmIdentifier { OID 1.3.101.112 },
     * OCTET STRING { OCTET STRING seed } }.
     */
    private static function pkcs8V1Pem(string $seed): string
    {
        $der = self::derBytes('302e020100300506032b657004220420') . $seed;

        return self::wrapPkcs8Pem($der);
    }

    /**
     * Builds a PKCS#8 v2 `OneAsymmetricKey` PEM (RFC 5958) carrying the `[1]`
     * IMPLICIT public-key attribute after the private key, so the reader must
     * locate the seed from the leading `04 22 04 20` framing and ignore the
     * trailing public key.
     */
    private static function pkcs8V2Pem(string $seed, string $publicKey): string
    {
        // [1] IMPLICIT public-key attribute is a BIT STRING: a 00 "unused bits"
        // byte followed by the 32-byte public key.
        $publicKeyAttr = self::derBytes('8121') . "\x00" . $publicKey;
        $body = self::derBytes('020101')            // version v2 (1)
            . self::derBytes('300506032b6570')       // AlgorithmIdentifier: Ed25519 OID
            . self::derBytes('04220420') . $seed     // privateKey OCTET STRING framing + 32-byte seed
            . $publicKeyAttr;
        $der = "\x30" . chr(strlen($body)) . $body;

        return self::wrapPkcs8Pem($der);
    }

    /**
     * Wraps raw DER bytes in a standard (non-URL-safe) base64 PKCS#8 PEM.
     */
    private static function wrapPkcs8Pem(string $der): string
    {
        return "-----BEGIN PRIVATE KEY-----\n"
            . implode("\n", str_split(base64_encode($der), 64)) . "\n"
            . "-----END PRIVATE KEY-----\n";
    }

    /**
     * Decodes a fixed hex fixture into raw bytes, failing the test if the
     * literal is not valid hex (keeps the DER builders phpstan-clean).
     */
    private static function derBytes(string $hex): string
    {
        $bytes = hex2bin($hex);
        if ($bytes === false) {
            self::fail('Invalid hex fixture: ' . $hex);
        }

        return $bytes;
    }

    /**
     * Encodes binary data as base64url (no padding), mirroring the JWK `x`
     * encoding used by the key manager.
     */
    private static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
