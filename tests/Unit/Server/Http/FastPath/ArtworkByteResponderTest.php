<?php

/**
 * Phlix media server component: Tests\Unit\Server\Http\FastPath.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Http\FastPath;

use Phlix\Server\Http\FastPath\ArtworkByteResponder;
use Phlix\Server\Http\Request;
use PHPUnit\Framework\TestCase;

use function file_put_contents;
use function sprintf;
use function stat;
use function sys_get_temp_dir;
use function touch;
use function unlink;

/**
 * S-http-043 (finding phlix-server-http-061) — the cache-tag arms of the shared
 * artwork byte-responder, pinned at the responder itself (its rail tests cover
 * the same law end-to-end; this file is the unit contract).
 *
 * Both auth arms keep `max-age=31536000, immutable` — the variant file's
 * identity is (key, size) and it is only ever rewritten whole — but they scope
 * differently:
 *
 *  - session arm (resolved non-empty userId): `private, ...`. A shared
 *    intermediary must not hold session-gated posters for a year without
 *    re-reaching the rail gates (DBA-02).
 *  - signed-URL arm (no session; the caller verified the minted token, which
 *    IS the capability an intermediary caches against): `public, ...`, the
 *    pre-existing tag, unchanged.
 *
 * The discriminator is the same one ArtworkByteResponder::rejectUnlessSigned()
 * accepts on, including its `'' === userId` → no-session branch: an empty
 * string must tag `public` here exactly as it falls back to signed-URL auth
 * there, or the two halves of the gate would disagree about who is a session.
 *
 * Both tags are pinned on 200 AND 304 — the 304 refreshes the cache entry's
 * freshness, so a wrong-scope tag there is as load-bearing as on the body.
 */
final class ArtworkByteResponderTest extends TestCase
{
    private const PRIVATE_TAG = 'private, max-age=31536000, immutable';
    private const PUBLIC_TAG = 'public, max-age=31536000, immutable';

    private string $artworkPath = '';

    #[\Override]
    protected function setUp(): void
    {
        $this->artworkPath = sys_get_temp_dir() . '/phlix-responder-' . bin2hex(random_bytes(6)) . '.jpg';
        file_put_contents($this->artworkPath, 'JPEGDATA-RESPONDER-BYTES');
        // Pin a stable mtime so the validators are deterministic.
        touch($this->artworkPath, 1_700_000_000);
    }

    #[\Override]
    protected function tearDown(): void
    {
        if ($this->artworkPath !== '' && is_file($this->artworkPath)) {
            @unlink($this->artworkPath);
        }
    }

    private function request(?string $userId): Request
    {
        $request = new Request();
        $request->method = 'GET';
        $request->path = '/api/v1/artwork/item-1';
        $request->userId = $userId;

        return $request;
    }

    private function expectedEtag(): string
    {
        $stat = stat($this->artworkPath);
        self::assertNotFalse($stat);

        return sprintf('"%x-%x"', $stat['size'], $stat['mtime']);
    }

    public function testSessionArm200CarriesPrivateImmutableTag(): void
    {
        $response = ArtworkByteResponder::serve($this->request('user-abc-123'), $this->artworkPath, 'w500');

        self::assertSame(200, $response->statusCode);
        self::assertSame($this->artworkPath, $response->filePath);
        self::assertSame(self::PRIVATE_TAG, $response->headers['Cache-Control'] ?? null);
        // The validators are unchanged by the scope split — only the tag arms.
        self::assertSame($this->expectedEtag(), $response->headers['ETag'] ?? null);
    }

    public function testSessionArm304CarriesPrivateImmutableTag(): void
    {
        $request = $this->request('user-abc-123');
        $request->headers = ['If-None-Match' => $this->expectedEtag()];

        $response = ArtworkByteResponder::serve($request, $this->artworkPath, 'w500');

        self::assertSame(304, $response->statusCode);
        self::assertNull($response->filePath, 'a 304 must not attach the file');
        self::assertSame('', $response->body);
        self::assertSame(self::PRIVATE_TAG, $response->headers['Cache-Control'] ?? null);
        self::assertSame($this->expectedEtag(), $response->headers['ETag'] ?? null);
    }

    public function testSignedUrlArm200KeepsPublicImmutableTag(): void
    {
        // No session by the time serve() runs → the caller verified a signed
        // URL; the minted token is the cacheable capability, so `public` stays.
        $response = ArtworkByteResponder::serve($this->request(null), $this->artworkPath, 'w500');

        self::assertSame(200, $response->statusCode);
        self::assertSame($this->artworkPath, $response->filePath);
        self::assertSame(self::PUBLIC_TAG, $response->headers['Cache-Control'] ?? null);
    }

    public function testSignedUrlArm304KeepsPublicImmutableTag(): void
    {
        $request = $this->request(null);
        $request->headers = ['If-None-Match' => $this->expectedEtag()];

        $response = ArtworkByteResponder::serve($request, $this->artworkPath, 'w500');

        self::assertSame(304, $response->statusCode);
        self::assertSame(self::PUBLIC_TAG, $response->headers['Cache-Control'] ?? null);
    }

    public function testEmptyStringUserIdTagsPublicLikeTheAuthGateTreatsItAsNoSession(): void
    {
        // Mirrors rejectUnlessSigned()'s `'' === userId` → signed-URL fallback:
        // an empty string is NOT a session on either half of the gate, so the
        // byte-serve must not hand it the private arm.
        $response = ArtworkByteResponder::serve($this->request(''), $this->artworkPath, 'w500');

        self::assertSame(200, $response->statusCode);
        self::assertSame(self::PUBLIC_TAG, $response->headers['Cache-Control'] ?? null);
    }
}
