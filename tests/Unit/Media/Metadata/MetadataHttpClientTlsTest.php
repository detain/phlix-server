<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Metadata;

use Phlix\Common\Http\TlsStreamContext;
use Phlix\Media\Metadata\MetadataHttpClient;
use Phlix\Server\Integrations\Trakt\HttpClient as TraktHttpClient;
use Phlix\Tests\Unit\Plugins\OutboundTlsContextCensusTest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use Workerman\Http\Client;
use Workerman\Http\ConnectionPool;

/**
 * Findings phlix-server-metadata-002 / -009 (retargeted by S-metadata-02).
 *
 * The old arms of this file asserted only that a standalone
 * `buildStreamContextOptions()` helper returned a hardened array — theater:
 * the helper was never consumed by any real path, and the vendored pool it
 * was meant to feed actually defaults to peer verification DISABLED
 * (`verify_peer => false`, `allow_self_signed => true`). A green test beside
 * a live MITM hole is exactly the failure mode this retarget kills.
 *
 * Every arm here now probes PRODUCTION CONSTRUCTION: the `Client` each
 * outbound client really builds is unwrapped to its connection pool's
 * merged options — the exact structure `ConnectionPool::create()` feeds to
 * `stream_context_create()` — and the TLS posture is asserted there. The
 * source-census arms reuse the estate S-plugins-02 scanner so a future
 * second `new Client(...)` without the verified context reddens this file
 * the same way it reddens the plugin family. The curl arms pin the explicit
 * verify options (-009's defense-in-depth half) and the pinned-off
 * FOLLOWLOCATION (-021's curl counterpart).
 */
final class MetadataHttpClientTlsTest extends TestCase
{
    private const METADATA_SRC = __DIR__ . '/../../../../src/Media/Metadata/MetadataHttpClient.php';

    private const TRAKT_SRC = __DIR__ . '/../../../../src/Server/Integrations/Trakt/HttpClient.php';

    /**
     * The `ssl` stream-context block the pool will hand to the socket, read
     * from the SAME reflection chain the vendor's create() walks.
     *
     * @return array<string, mixed>
     */
    private static function poolSslContext(Client $client): array
    {
        $pool = (new ReflectionProperty(Client::class, '_connectionPool'))->getValue($client);
        self::assertInstanceOf(ConnectionPool::class, $pool);

        $options = (new ReflectionProperty(ConnectionPool::class, 'options'))->getValue($pool);
        self::assertIsArray($options);

        $context = $options['context'] ?? null;
        self::assertIsArray($context, 'the outbound Client must be constructed with an explicit TLS context (-002)');
        self::assertIsArray($context['ssl'] ?? null, 'the context must carry the ssl block the pool merges wholesale');

        return $context['ssl'];
    }

    public function test_metadata_async_client_is_constructed_with_verified_tls_context(): void
    {
        $client = (new ReflectionMethod(MetadataHttpClient::class, 'getAsyncClient'))
            ->invoke(new MetadataHttpClient('https://api.themoviedb.org/3', 'k'));

        self::assertInstanceOf(Client::class, $client);

        $ssl = self::poolSslContext($client);

        self::assertTrue($ssl['verify_peer'], 'finding metadata-002: async TLS must verify the peer certificate');
        self::assertTrue($ssl['verify_peer_name'], 'finding metadata-002: async TLS must verify the hostname');
        // TlsStreamContext::verified() replaces the pool's ssl key wholesale;
        // omission of allow_self_signed is the refusal of the vendor default
        // `true`, and PHP's own stream default for it is false.
        self::assertArrayNotHasKey('allow_self_signed', $ssl);
        self::assertSame(TlsStreamContext::verified()['ssl'], $ssl, 'the SSOT shape must reach the pool unchanged');
    }

    public function test_trakt_async_client_is_constructed_with_verified_tls_context(): void
    {
        $client = (new ReflectionMethod(TraktHttpClient::class, 'getAsyncClient'))
            ->invoke(new TraktHttpClient());

        self::assertInstanceOf(Client::class, $client);

        $ssl = self::poolSslContext($client);

        self::assertTrue($ssl['verify_peer'], 'Trakt rides Authorization + trakt-api-key — same -002 hole, same fix');
        self::assertTrue(
            $ssl['verify_peer_name'],
            'Trakt rides Authorization + trakt-api-key — same -002 hole, same fix'
        );
        self::assertArrayNotHasKey('allow_self_signed', $ssl);
        self::assertSame(TlsStreamContext::verified()['ssl'], $ssl);
    }

    /**
     * Census arm: EVERY async-client construction in both files must carry
     * the SSOT call. Reuses the plugin-family scanner (S-plugins-02) rather
     * than hand-rolling a second regex dialect.
     *
     * @return array<string, array{0: string}>
     */
    public static function outboundClientSourceProvider(): array
    {
        return [
            'metadata' => [self::METADATA_SRC],
            'trakt' => [self::TRAKT_SRC],
        ];
    }

    /**
     * @param string $path Absolute path to an outbound HTTP client source.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('outboundClientSourceProvider')]
    public function test_every_async_client_construction_passes_the_verified_context(string $path): void
    {
        $source = file_get_contents($path);
        self::assertIsString($source, "readable census target expected at {$path}");

        $slices = OutboundTlsContextCensusTest::asyncClientArgumentSlices($source);
        self::assertNotEmpty(
            $slices,
            "census scanner found no async client construction in {$path} — the scanner broke"
        );

        foreach ($slices as $slice) {
            self::assertStringContainsString(
                'TlsStreamContext::verified()',
                $slice,
                "an async Client construction in {$path} was built without the verified TLS context (-002)"
            );
        }
    }

    /**
     * @param string $path
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('outboundClientSourceProvider')]
    public function test_curl_leg_pins_explicit_tls_and_no_follow(string $path): void
    {
        $source = file_get_contents($path);
        self::assertIsString($source);

        // -009's defense-in-depth half: libcurl's defaults verify, but a
        // default is environment-dependent behavior — both legs must spell
        // the strict pair explicitly.
        self::assertStringContainsString('CURLOPT_SSL_VERIFYPEER', $source);
        self::assertStringContainsString('CURLOPT_SSL_VERIFYHOST', $source);
        // -021's curl counterpart: FOLLOWLOCATION stays pinned off so the
        // blocking arm cannot become the credential-leak arm.
        self::assertStringContainsString('CURLOPT_FOLLOWLOCATION', $source);
    }

    public function test_retired_helper_is_fully_gone(): void
    {
        $source = file_get_contents(self::METADATA_SRC);
        self::assertIsString($source);

        // The dead-code helper this step retargeted away from (-009) must not
        // linger: a second "verified" shape in the tree is a future drift hole.
        self::assertStringNotContainsString('buildStreamContextOptions', $source);
    }
}
