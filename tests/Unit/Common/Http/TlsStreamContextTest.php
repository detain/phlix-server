<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Common\Http;

use Phlix\Admin\S3Client;
use Phlix\Common\Http\TlsStreamContext;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Workerman\Http\Client;
use Workerman\Http\ConnectionPool;

/**
 * Pins the verified-TLS context factory (phlix-server-platform-001) and the
 * endpoint scheme law its consumers inherit (phlix-server-platform-038).
 *
 * The factory content tests are literal-shape tests on purpose: the point of
 * the class is that these specific flags exist in ONE place, so the test
 * spells them exactly — a loosened `verify_peer`, a reintroduced
 * `allow_self_signed`, or an added top-level key all redden here.
 *
 * The consumer-law section lives in this file (rather than a new one) because
 * the step's lock set names only these test files; it exercises the S3Client
 * endpoint normalization and the context the async client is actually built
 * with, which is the whole observable surface of the scheme law.
 *
 * @package Phlix\Tests\Unit\Common\Http
 */
final class TlsStreamContextTest extends TestCase
{
    private const CA_ENV = 'PHLIX_CA_BUNDLE';

    /** @var string|false */
    private string|false $originalCaBundle = false;

    private ?string $tempBundle = null;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->originalCaBundle = getenv(self::CA_ENV);
        putenv(self::CA_ENV);
    }

    #[\Override]
    protected function tearDown(): void
    {
        if ($this->tempBundle !== null && file_exists($this->tempBundle)) {
            unlink($this->tempBundle);
        }
        $this->tempBundle = null;

        if ($this->originalCaBundle === false) {
            putenv(self::CA_ENV);
        } else {
            putenv(self::CA_ENV . '=' . $this->originalCaBundle);
        }

        parent::tearDown();
    }

    public function testTheVerifiedContextTurnsEveryVendorDisabledFlagBackOn(): void
    {
        $context = TlsStreamContext::verified();

        self::assertSame(
            ['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'SNI' => true]],
            $context,
            'The factory must ship exactly the three verification flags; the vendor default it '
            . 'replaces disables peer AND name verification and allows self-signed.',
        );
        self::assertArrayNotHasKey(
            'allow_self_signed',
            $context['ssl'],
            'The wholesale ssl-array replacement is what drops the vendor allow_self_signed => true; '
            . 'adding the key back here silently re-admits self-signed chains.',
        );
    }

    public function testTheCaBundleEnvAddsTrustMaterialWithoutLooseningVerification(): void
    {
        $this->tempBundle = tempnam(sys_get_temp_dir(), 'phlix-ca-');
        self::assertIsString($this->tempBundle);
        putenv(self::CA_ENV . '=' . $this->tempBundle);

        $ssl = TlsStreamContext::verified()['ssl'];

        self::assertSame($this->tempBundle, $ssl['cafile']);
        self::assertTrue($ssl['capture_peer_cert']);
        self::assertTrue($ssl['verify_peer']);
        self::assertTrue($ssl['verify_peer_name']);
    }

    public function testAnUnreadableCaBundleFailsLoudNamingThePath(): void
    {
        $missing = sys_get_temp_dir() . '/phlix-ca-definitely-not-here-' . bin2hex(random_bytes(6));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($missing);

        putenv(self::CA_ENV . '=' . $missing);
        TlsStreamContext::verified();
    }

    // ------------------------------------------------------------------
    // Consumer law: the S3Client endpoint scheme (phlix-server-platform-038)
    // and the context the async client is built with.
    // ------------------------------------------------------------------

    private static function endpointOf(S3Client $client): string
    {
        return (new ReflectionProperty(S3Client::class, 'endpoint'))->getValue($client);
    }

    public function testTheEmptyEndpointStaysEmptyForAwsS3(): void
    {
        self::assertSame(
            '',
            self::endpointOf(new S3Client('us-east-1', 'a', 'b')),
        );
    }

    public function testAnEndpointWithoutSchemeDefaultsToHttps(): void
    {
        // `minio:9000` carries a colon but NOT a scheme — the `://` test is
        // what keeps it from being misparsed as scheme `minio`.
        self::assertSame(
            'https://minio:9000',
            self::endpointOf(new S3Client('us-east-1', 'a', 'b', 'minio:9000/')),
        );
    }

    public function testAnExplicitHttpsEndpointIsKeptVerbatim(): void
    {
        self::assertSame(
            'https://minio.example.com:9000',
            self::endpointOf(new S3Client('us-east-1', 'a', 'b', 'https://minio.example.com:9000')),
        );
    }

    public function testCleartextHttpIsUpgradedToHttpsWithoutTheFlag(): void
    {
        self::assertSame(
            'https://localhost:9000',
            self::endpointOf(new S3Client('us-east-1', 'a', 'b', 'http://localhost:9000')),
            'The scheme law: cleartext is impossible unless the operator opts in — '
            . 'upgrading in place is what makes an un-migrated config safe.',
        );
    }

    public function testCleartextHttpIsHonouredOnlyUnderTheExplicitFlag(): void
    {
        self::assertSame(
            'http://localhost:9000',
            self::endpointOf(new S3Client('us-east-1', 'a', 'b', 'http://localhost:9000', true)),
        );

        self::assertSame(
            'https://minio:9000',
            self::endpointOf(new S3Client('us-east-1', 'a', 'b', 'minio:9000', true)),
            'The flag permits cleartext; it does not create it — a scheme-less host '
            . 'still gets the https default.',
        );
    }

    public function testAForeignSchemeFailsLoud(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('s3://bucket.example');

        new S3Client('us-east-1', 'a', 'b', 's3://bucket.example');
    }

    public function testTheAsyncClientIsBuiltWithTheVerifiedContext(): void
    {
        $asyncClient = (new ReflectionMethod(S3Client::class, 'getAsyncClient'))
            ->invoke(new S3Client('us-east-1', 'a', 'b', 'https://minio.example.com'));

        self::assertInstanceOf(Client::class, $asyncClient);

        $pool = (new ReflectionProperty(Client::class, '_connectionPool'))->getValue($asyncClient);
        self::assertInstanceOf(ConnectionPool::class, $pool);

        $options = (new ReflectionProperty(ConnectionPool::class, 'options'))->getValue($pool);

        self::assertSame(
            TlsStreamContext::verified(),
            $options['context'],
            'The async S3 leg must dial with the factory context — any other value here means '
            . 'verification is whatever the vendor default says (off).',
        );
    }

    public function testTheFactoryIsTheOnlyPlaceTheVerificationFlagsAreSpelled(): void
    {
        // Structural pin of the grep-acceptance: consumers reference the
        // factory; they do not hand-roll ssl option arrays (which would drift
        // away from the single source).
        $root = dirname(__DIR__, 4);
        $sources = [
            $root . '/src/Admin/S3Client.php',
            $root . '/src/Server/Updates/AsyncVersionMarkerFetcher.php',
        ];

        foreach ($sources as $source) {
            $code = file_get_contents($source);
            self::assertIsString($code);
            self::assertStringNotContainsString(
                'verify_peer',
                $code,
                $source . ' must reference TlsStreamContext::verified() instead of spelling '
                . 'ssl verification options itself.',
            );
            self::assertStringContainsString('TlsStreamContext::verified()', $code);
        }
    }
}
