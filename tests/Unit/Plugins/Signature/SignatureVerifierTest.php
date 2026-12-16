<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Signature;

use Phlix\Plugins\Manifest;
use Phlix\Plugins\Signature\SignatureVerifier;
use Phlix\Plugins\Signature\TrustedSignaturesConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SignatureVerifierTest extends TestCase
{
    /**
     * Sample bytes used as the on-disk plugin.json for content-hash
     * checks. The signature value below is `hash('sha256', self::MANIFEST_BYTES)`
     * with the `sha256:` prefix applied.
     */
    private const MANIFEST_BYTES = '{"name":"phlix-plugin-sigtest","version":"1.0.0"}';

    private string $tmpDir = '';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir() . '/phlix_sigtest_' . uniqid('', true);
        mkdir($this->tmpDir, 0775, true);
    }

    #[\Override]
    protected function tearDown(): void
    {
        parent::tearDown();
        if (is_dir($this->tmpDir)) {
            if (is_file($this->tmpDir . '/plugin.json')) {  // S457: extraction paths move it away (recorded unlink warning)
                @unlink($this->tmpDir . '/plugin.json');
            }
            @rmdir($this->tmpDir);
        }
    }

    /**
     * Both "absent signature" shapes — a null field and an empty
     * string — must resolve identically in each direction of
     * `requireSignature`. phlix-server-plugins-048: the shared
     * `null || ''` arm in SignatureVerifier::verify() only had null
     * dataset rows; the empty-string arm is convicted in both
     * directions here.
     *
     * @return array<string, array{0: ?string, 1: bool, 2: string}>
     */
    public static function absentSignatureCases(): array
    {
        return [
            'null signature, not required -> unsigned' => [null, false, SignatureVerifier::RESULT_UNSIGNED],
            'null signature, required -> invalid' => [null, true, SignatureVerifier::RESULT_INVALID],
            'empty signature, not required -> unsigned' => ['', false, SignatureVerifier::RESULT_UNSIGNED],
            'empty signature, required -> invalid' => ['', true, SignatureVerifier::RESULT_INVALID],
        ];
    }

    #[DataProvider('absentSignatureCases')]
    public function test_absent_signature_resolves_by_require_signature(
        ?string $signature,
        bool $requireSignature,
        string $expected,
    ): void {
        $this->writeManifestBytes();
        $verifier = new SignatureVerifier(trustedSignatures: [], requireSignature: $requireSignature);
        $result = $verifier->verify($this->buildManifest(signature: $signature), $this->tmpDir);

        $this->assertSame($expected, $result);
    }

    public function test_signed_manifest_is_valid_when_signature_matches_allowlist_and_content(): void
    {
        $this->writeManifestBytes();
        $signature = $this->expectedSignature();

        $verifier = new SignatureVerifier(trustedSignatures: [$signature]);
        $result = $verifier->verify($this->buildManifest(signature: $signature), $this->tmpDir);

        $this->assertSame(SignatureVerifier::RESULT_VALID, $result);
    }

    public function test_signed_manifest_is_invalid_when_signature_not_in_allowlist(): void
    {
        $this->writeManifestBytes();
        $contentMatching = $this->expectedSignature();
        $otherTrusted = 'sha256:' . str_repeat('a', 64);

        $verifier = new SignatureVerifier(trustedSignatures: [$otherTrusted]);
        $result = $verifier->verify(
            $this->buildManifest(signature: $contentMatching),
            $this->tmpDir,
        );

        $this->assertSame(SignatureVerifier::RESULT_INVALID, $result);
    }

    public function test_empty_allowlist_with_signed_manifest_returns_valid_when_not_required(): void
    {
        $this->writeManifestBytes();
        $verifier = new SignatureVerifier(trustedSignatures: [], requireSignature: false);
        $result = $verifier->verify(
            $this->buildManifest(signature: $this->expectedSignature()),
            $this->tmpDir,
        );

        $this->assertSame(SignatureVerifier::RESULT_VALID, $result);
    }

    public function test_empty_allowlist_with_signed_manifest_returns_invalid_when_required(): void
    {
        $this->writeManifestBytes();
        $verifier = new SignatureVerifier(trustedSignatures: [], requireSignature: true);
        $result = $verifier->verify(
            $this->buildManifest(signature: $this->expectedSignature()),
            $this->tmpDir,
        );

        $this->assertSame(SignatureVerifier::RESULT_INVALID, $result);
    }

    public function test_tampered_manifest_disk_content_returns_invalid_even_with_allowlist_match(): void
    {
        // Disk bytes differ from what the signature describes: the
        // verifier must reject the install even though the signature
        // matches the trusted allowlist.
        $declaredSignature = $this->expectedSignature();
        file_put_contents(
            $this->tmpDir . '/plugin.json',
            '{"name":"phlix-plugin-sigtest","version":"9.9.9-tampered"}',
        );

        $verifier = new SignatureVerifier(trustedSignatures: [$declaredSignature]);
        $result = $verifier->verify(
            $this->buildManifest(signature: $declaredSignature),
            $this->tmpDir,
        );

        $this->assertSame(SignatureVerifier::RESULT_INVALID, $result);
    }

    public function test_missing_manifest_file_returns_invalid_for_signed_plugin(): void
    {
        // No plugin.json on disk -> cannot prove integrity -> invalid.
        $verifier = new SignatureVerifier(trustedSignatures: [$this->expectedSignature()]);
        $result = $verifier->verify(
            $this->buildManifest(signature: $this->expectedSignature()),
            $this->tmpDir, // contains nothing
        );

        $this->assertSame(SignatureVerifier::RESULT_INVALID, $result);
    }

    public function test_malformed_signature_prefix_returns_invalid(): void
    {
        $this->writeManifestBytes();
        $verifier = new SignatureVerifier(trustedSignatures: []);
        $result = $verifier->verify(
            $this->buildManifest(signature: 'md5:0123456789abcdef0123456789abcdef'),
            $this->tmpDir,
        );

        $this->assertSame(SignatureVerifier::RESULT_INVALID, $result);
    }

    public function test_allowlist_matching_ignores_hex_case(): void
    {
        $this->writeManifestBytes();
        $signature = $this->expectedSignature();
        $upperTrusted = 'sha256:' . strtoupper(substr($signature, strlen(SignatureVerifier::SIGNATURE_PREFIX)));

        $verifier = new SignatureVerifier(trustedSignatures: [$upperTrusted]);
        $result = $verifier->verify(
            $this->buildManifest(signature: $signature),
            $this->tmpDir,
        );

        $this->assertSame(SignatureVerifier::RESULT_VALID, $result);
    }

    /**
     * Composed happy path (phlix-server-plugins-048): a digest computed
     * over real manifest bytes, seeded through the operator's config
     * parser, verified end-to-end into the loader's go-ahead. The
     * staged bytes deliberately EXCLUDE the `signature` field — a
     * digest cannot cover a file that embeds it — mirroring how the
     * declared digest describes the bytes the verifier hashes. That is
     * the whole strength of this layer: tamper detection against an
     * out-of-band pinned digest, never publisher identity (the digest
     * is self-asserted; see SignatureVerifier's class docblock,
     * phlix-server-plugins-015).
     */
    public function test_seeded_content_digest_composes_through_to_install_acceptance(): void
    {
        $payload = [
            'name' => 'phlix-plugin-sigtest',
            'version' => '1.0.0',
            'phlix_min_server_version' => '0.10.0',
            'type' => 'notifier',
            'entry' => 'Phlix\\Tests\\Sig\\Plugin',
        ];
        $manifestPath = $this->tmpDir . '/plugin.json';
        file_put_contents(
            $manifestPath,
            (string) json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
        );

        $digest = SignatureVerifier::SIGNATURE_PREFIX . hash_file('sha256', $manifestPath);

        // Seed the allowlist exactly as the JSON-file env seam delivers it.
        $allowlist = TrustedSignaturesConfig::parseJsonList((string) json_encode([$digest]), 'test');
        $manifest = Manifest::fromArray($payload + ['signature' => $digest]);

        $pinned = new SignatureVerifier(trustedSignatures: $allowlist, requireSignature: false);
        $this->assertSame(SignatureVerifier::RESULT_VALID, $pinned->verify($manifest, $this->tmpDir));

        // Same bytes without an operator pin still return VALID, but the
        // acceptance is only the self-asserted digest matching its own
        // content — integrity, not trust. Enforcing with an empty
        // allowlist refuses it outright (pinned-digests-only posture).
        $unpinned = new SignatureVerifier(trustedSignatures: [], requireSignature: false);
        $this->assertSame(SignatureVerifier::RESULT_VALID, $unpinned->verify($manifest, $this->tmpDir));

        $enforced = new SignatureVerifier(trustedSignatures: [], requireSignature: true);
        $this->assertSame(SignatureVerifier::RESULT_INVALID, $enforced->verify($manifest, $this->tmpDir));
    }

    private function writeManifestBytes(): void
    {
        file_put_contents($this->tmpDir . '/plugin.json', self::MANIFEST_BYTES);
    }

    private function expectedSignature(): string
    {
        return SignatureVerifier::SIGNATURE_PREFIX . hash('sha256', self::MANIFEST_BYTES);
    }

    private function buildManifest(?string $signature): Manifest
    {
        $payload = [
            'name' => 'phlix-plugin-sigtest',
            'version' => '1.0.0',
            'phlix_min_server_version' => '0.10.0',
            'type' => 'notifier',
            'entry' => 'Phlix\\Tests\\Sig\\Plugin',
        ];
        if ($signature !== null) {
            $payload['signature'] = $signature;
        }
        return Manifest::fromArray($payload);
    }
}
