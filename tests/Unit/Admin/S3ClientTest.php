<?php

namespace Phlix\Tests\Unit\Admin;

use PHPUnit\Framework\TestCase;
use Phlix\Admin\S3Client;
use ReflectionMethod;
use Workerman\Http\Response;

/**
 * SigV4 correctness law (phlix-server-platform-002/-008/-011):
 *
 * The known-answer tests below pin the exact signatures produced for a fixed
 * credential/timestamp pair over HAND-AUTHORISED canonical requests written
 * from the AWS SigV4 spec. They are the regression fence for the three drifts
 * this lane cured: (002) object keys were signed with a wholesale
 * rawurlencode — '/' became '%2F' and every slashed key mismatched the wire,
 * and the bucket segment was missing from path-style canonical URIs entirely;
 * (008) list queries were signed rawurlencode/insertion-order but sent
 * http_build_query RFC1738, so '+'/'*' prefixes failed; (011) a non-default
 * endpoint port was dropped from the signed Host while the URL carried it.
 *
 * The pinned Signature literals were computed once, out-of-band, from the
 * spec chain over the literals below (mirroring the test's own
 * referenceSignature, never the class) — re-deriving them with the class
 * would make the fence tautological. The referenceSignature recomputation in
 * the sign-equals-sent tests reads ONLY the captured wire URL/headers, so a
 * signer/sender divergence reddens them even when the KATs stay green.
 *
 * Dead-server hygiene (phlix-server-platform-056): the refusal tests bind an
 * ephemeral loopback port then release it, so 'this port has no listener' is
 * structurally true instead of a localhost:9000/:9999 prayer. They are NOT
 * tagged @group network: that group is excluded wholesale by phpunit.xml and
 * no CI leg runs it, so tagging would silently delete working error-path
 * coverage. Loopback refusals need no external network; bind-then-release is
 * the durable cure, the group tag was the fallback.
 */
class S3ClientTest extends TestCase
{
    // AWS docs-example credentials (SigV4 test lore), deliberately not real.
    private const KAT_ACCESS_KEY = 'AKIAIOSFODNN7EXAMPLE';
    private const KAT_SECRET_KEY = 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY';
    private const KAT_DATE_TIME = '20260524T000000Z';
    private const KAT_DATE = '20260524';
    private const KAT_REGION = 'us-east-1';
    private const KAT_BUCKET = 'phlix-backups';
    private const KAT_SLASHED_KEY = 'dumps/2026/cluster db.tar.gz';

    /** sha256('phlix-cluster-backup-payload-bytes') — pinned literal, see kat note above. */
    private const KAT_PUT_PAYLOAD_HASH = 'a74a4916df5a570c40be616ec3268e13b9403eeb049ba065b09e8156d70c6898';
    private const EMPTY_PAYLOAD_HASH = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

    /** KAT signatures computed out-of-band over the hand-authored canonical requests. */
    private const SIG_PATH_STYLE_PUT = '16581924bf0442a8dc6654b3dc272e850a4ff847df92886b5ae1fe6371719817';
    private const SIG_PATH_STYLE_LIST_SLASH_PREFIX = 'e407ab92beba8734e8b0fa471fb5e7e9078dbdb94f709558f92a67eb664e31a4';
    private const SIG_AWS_VIRTUAL_HOST_PUT = '9035d49ff02650bf9b494db1ee10a6e3166cd74d3a8f75b8714900bbe74bcf3c';
    private const SIG_DEFAULT_PORT_OMITTED = '61839689a3386ad55c513d40272e4fc122ae2ee3b258275a3db7884d5809ec6c';

    public function testCanCreateS3Client(): void
    {
        $client = new S3Client(
            'us-east-1',
            'test-access-key',
            'test-secret-key',
            'http://localhost:9000'
        );

        $this->assertInstanceOf(S3Client::class, $client);
    }

    public function testUploadReturnsFalseForMissingFile(): void
    {
        $client = new S3Client(
            'us-east-1',
            'test-access-key',
            'test-secret-key'
        );

        $result = $client->upload('test-bucket', 'test-key', '/non/existent/file', 'abc123');

        $this->assertFalse($result);
    }

    public function testUploadVerifiesChecksumMismatch(): void
    {
        $tempFile = tempnam(sys_get_temp_dir(), 's3test_');
        file_put_contents($tempFile, 'test content');

        $client = new S3Client(
            'us-east-1',
            'test-access-key',
            'test-secret-key'
        );

        $result = $client->upload('test-bucket', 'test-key', $tempFile, 'wrong-checksum');

        $this->assertFalse($result);

        unlink($tempFile);
    }

    public function testListObjectsReturnsEmptyAgainstDeadServer(): void
    {
        // Port hygiene (phlix-server-platform-056): bind-then-release an
        // ephemeral port instead of praying :9000 is unclaimed on the runner.
        $client = new S3Client(
            'us-east-1',
            'test-access-key',
            'test-secret-key',
            $this->unusedLocalEndpoint(),
            true
        );

        $this->assertSame([], $client->listObjects('test-bucket', 'prefix/'));
    }

    public function testDeleteObjectReturnsFalseAgainstDeadServer(): void
    {
        $client = new S3Client(
            'us-east-1',
            'test-access-key',
            'test-secret-key',
            $this->unusedLocalEndpoint(),
            true
        );

        $this->assertFalse($client->deleteObject('test-bucket', 'test-key'));
    }

    public function testDownloadReturnsFalseAgainstDeadServerWithoutCreatingDestination(): void
    {
        $client = new S3Client(
            'us-east-1',
            'test-access-key',
            'test-secret-key',
            $this->unusedLocalEndpoint(),
            true
        );

        $destFile = sys_get_temp_dir() . '/s3test_' . uniqid() . '/subdir/test.txt';

        $this->assertFalse($client->download('test-bucket', 'test-key', $destFile));
        $this->assertFileDoesNotExist(dirname($destFile));
    }

    public function testS3ClientWithEmptyEndpointUsesAwsDefault(): void
    {
        $client = new S3Client(
            'eu-west-1',
            'access-key',
            'secret-key',
            ''  // Empty endpoint = use AWS default
        );

        $this->assertInstanceOf(S3Client::class, $client);
    }

    public function testS3ClientWithCustomEndpoint(): void
    {
        $client = new S3Client(
            'us-east-1',
            'access-key',
            'secret-key',
            'https://minio.example.com:9000'
        );

        $this->assertInstanceOf(S3Client::class, $client);
    }

    public function testUploadWithValidChecksumFailsAgainstDeadServer(): void
    {
        $tempFile = tempnam(sys_get_temp_dir(), 's3test_');
        $content = 'test content for checksum';
        file_put_contents($tempFile, $content);

        $actualChecksum = hash('sha256', $content);

        $client = new S3Client(
            'us-east-1',
            'test-access-key',
            'test-secret-key',
            $this->unusedLocalEndpoint(),
            true
        );

        $this->assertFalse($client->upload('test-bucket', 'test-key', $tempFile, $actualChecksum));

        unlink($tempFile);
    }

    public function testListObjectsWithEmptyPrefixAgainstDeadServer(): void
    {
        $client = new S3Client(
            'us-east-1',
            'test-access-key',
            'test-secret-key',
            $this->unusedLocalEndpoint(),
            true
        );

        $this->assertSame([], $client->listObjects('test-bucket'));
    }

    // ---------------------------------------------------------------- known answers

    /**
     * KAT A (002 + 011): path-style MinIO with a non-default port and a
     * slashed key. The canonical URI must carry the bucket SEGMENT and the
     * key's '/' separators literally (%20 for the space, never %2F), and the
     * signed Host must carry ':9000' — all three disagreed with the old code.
     */
    public function testKnownAnswerPathStylePutWithPortAndSlashedKey(): void
    {
        $client = new S3Client(
            self::KAT_REGION,
            self::KAT_ACCESS_KEY,
            self::KAT_SECRET_KEY,
            'https://minio.example.com:9000'
        );

        $headers = $this->sign($client, 'PUT', self::KAT_BUCKET, self::KAT_SLASHED_KEY, self::KAT_PUT_PAYLOAD_HASH);

        $this->assertSame('minio.example.com:9000', $headers['Host']);
        $this->assertStringContainsString(
            'Credential=' . self::KAT_ACCESS_KEY . '/' . self::KAT_DATE . '/' . self::KAT_REGION . '/s3/aws4_request',
            $headers['Authorization']
        );
        $this->assertStringContainsString('SignedHeaders=host;x-amz-content-sha256;x-amz-date', $headers['Authorization']);
        $this->assertStringContainsString('Signature=' . self::SIG_PATH_STYLE_PUT, $headers['Authorization']);
    }

    /**
     * KAT B (002 + 008): bucket-level list against path-style MinIO where the
     * prefix carries '/', ' ' and '+'. Canonical query is strict RFC 3986 in
     * sorted order ('list-type' before 'prefix' bytewise); canonical URI is
     * the bucket segment with one trailing slash.
     */
    public function testKnownAnswerPathStyleListWithSlashSpaceAndPlusPrefix(): void
    {
        $client = new S3Client(
            self::KAT_REGION,
            self::KAT_ACCESS_KEY,
            self::KAT_SECRET_KEY,
            'https://minio.example.com:9000'
        );

        $headers = $this->sign(
            $client,
            'GET',
            self::KAT_BUCKET,
            '/',
            self::EMPTY_PAYLOAD_HASH,
            ['list-type' => '2', 'prefix' => 'dumps/20 26/nightly+report.tar.gz']
        );

        $this->assertSame('minio.example.com:9000', $headers['Host']);
        $this->assertStringContainsString('Signature=' . self::SIG_PATH_STYLE_LIST_SLASH_PREFIX, $headers['Authorization']);
    }

    /**
     * KAT C (002): AWS virtual-host style — bucket lives in the host, the
     * canonical URI is the per-segment-encoded key only.
     */
    public function testKnownAnswerAwsVirtualHostPut(): void
    {
        $client = new S3Client(
            self::KAT_REGION,
            self::KAT_ACCESS_KEY,
            self::KAT_SECRET_KEY,
            ''
        );

        $headers = $this->sign($client, 'PUT', self::KAT_BUCKET, self::KAT_SLASHED_KEY, self::KAT_PUT_PAYLOAD_HASH);

        $this->assertSame('phlix-backups.s3.us-east-1.amazonaws.com', $headers['Host']);
        $this->assertStringContainsString('Signature=' . self::SIG_AWS_VIRTUAL_HOST_PUT, $headers['Authorization']);
    }

    /**
     * KAT D (011 half): an EXPLICIT default port is not a signature carry —
     * 'https://host:443' hosts canonicalise to bare 'host', matching the
     * rebuilt wire URL (both come from the same endpoint parse).
     */
    public function testKnownAnswerDefaultHttpsPortOmittedFromSignedHost(): void
    {
        $client = new S3Client(
            self::KAT_REGION,
            self::KAT_ACCESS_KEY,
            self::KAT_SECRET_KEY,
            'https://minio.example.com:443'
        );

        $headers = $this->sign($client, 'GET', self::KAT_BUCKET, '/', self::EMPTY_PAYLOAD_HASH, ['list-type' => '2']);

        $this->assertSame('minio.example.com', $headers['Host']);
        $this->assertStringContainsString('Signature=' . self::SIG_DEFAULT_PORT_OMITTED, $headers['Authorization']);
    }

    // ---------------------------------------------------------------- sign == sent

    /**
     * The structural fence: run the REAL upload() against a capture seam and
     * recompute the signature using ONLY what was put on the wire (path and
     * query exactly as sent, Host exactly as sent, payload as the hash of the
     * exact body). The old class failed this on three counts at once: signed
     * URI '/cluster%20db.tar.gz'-style wholesale encoding without the bucket
     * segment, Host without the port.
     */
    public function testUploadSignsExactlyWhatTheWireCarries(): void
    {
        $content = 'phlix-cluster-backup-payload-bytes';
        $tempFile = tempnam(sys_get_temp_dir(), 's3kat_');
        file_put_contents($tempFile, $content);

        $captured = null;
        $client = new S3Client(
            self::KAT_REGION,
            self::KAT_ACCESS_KEY,
            self::KAT_SECRET_KEY,
            'https://minio.example.com:9000',
            transport: $this->captureTransport($captured, $content)
        );

        $this->assertTrue(
            $client->upload(self::KAT_BUCKET, self::KAT_SLASHED_KEY, $tempFile, hash('sha256', $content))
        );

        $this->assertSame(
            'https://minio.example.com:9000/phlix-backups/dumps/2026/cluster%20db.tar.gz',
            $captured['url'],
            'Wire URL must carry the bucket segment, per-segment encoding and the port.'
        );
        $this->assertSame('PUT', $captured['method']);
        $this->assertSame($content, $captured['body']);

        // Payload header is the hash of the EXACT bytes sent.
        $this->assertSame(hash('sha256', $captured['body']), $captured['headers']['x-amz-content-sha256']);

        $this->assertSignatureMatchesWire($captured);

        unlink($tempFile);
    }

    /**
     * Same fence for listObjects, the -008 victim: the wire query and the
     * signed canonical query must be the identical string (sorted, RFC 3986),
     * and the object decoding still works end-to-end.
     */
    public function testListObjectsSignsExactlyWhatTheWireCarries(): void
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<ListBucketResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">'
            . '<Contents><Key>dumps/20 26/nightly+report.tar.gz</Key><Size>123</Size>'
            . '<LastModified>2026-05-24T00:00:00.000Z</LastModified><ETag>"deadbeef"</ETag></Contents>'
            . '</ListBucketResult>';

        $captured = null;
        $client = new S3Client(
            self::KAT_REGION,
            self::KAT_ACCESS_KEY,
            self::KAT_SECRET_KEY,
            'https://minio.example.com:9000',
            transport: $this->captureTransport($captured, $xml)
        );

        $objects = $client->listObjects(self::KAT_BUCKET, 'dumps/20 26/nightly+report.tar.gz');

        $this->assertCount(1, $objects);
        $this->assertSame('dumps/20 26/nightly+report.tar.gz', $objects[0]->key);
        $this->assertSame(123, $objects[0]->size);
        $this->assertSame('deadbeef', $objects[0]->etag);

        $expectedQuery = 'list-type=2&prefix=dumps%2F20%2026%2Fnightly%2Breport.tar.gz';
        $this->assertSame(
            'https://minio.example.com:9000/phlix-backups/?' . $expectedQuery,
            $captured['url'],
            'Wire query must be the strict RFC3986 sorted form the signature covers — never http_build_query.'
        );

        $this->assertSignatureMatchesWire($captured);
    }

    // ---------------------------------------------------------------- url building

    public function testBuildUrlCarriesEndpointPathPrefix(): void
    {
        $client = new S3Client('us-east-1', 'a', 'b', 'https://gateway.example.com:8443/s3');

        $this->assertSame(
            'https://gateway.example.com:8443/s3/b/x/y.bin',
            $this->invokePrivate($client, 'buildUrl', ['b', 'x/y.bin'])
        );
    }

    public function testBuildUrlAwsVirtualHostEncodesKeyPerSegment(): void
    {
        $client = new S3Client(self::KAT_REGION, 'a', 'b', '');

        $this->assertSame(
            'https://phlix-backups.s3.us-east-1.amazonaws.com/dumps/2026/cluster%20db.tar.gz',
            $this->invokePrivate($client, 'buildUrl', [self::KAT_BUCKET, self::KAT_SLASHED_KEY])
        );
    }

    public function testBucketLevelKeyYieldsSingleTrailingSlashPath(): void
    {
        $this->assertSame(
            'https://minio.example.com:9000/phlix-backups/',
            $this->invokePrivate(
                new S3Client(self::KAT_REGION, 'a', 'b', 'https://minio.example.com:9000'),
                'buildUrl',
                [self::KAT_BUCKET, '/']
            )
        );
        $this->assertSame(
            'https://phlix-backups.s3.us-east-1.amazonaws.com/',
            $this->invokePrivate(
                new S3Client(self::KAT_REGION, 'a', 'b', ''),
                'buildUrl',
                [self::KAT_BUCKET, '/']
            )
        );
    }

    public function testPseudoDirectoryKeyKeepsTrailingSlash(): void
    {
        $client = new S3Client('us-east-1', 'a', 'b', 'https://minio.example.com:9000');

        $this->assertSame(
            'https://minio.example.com:9000/b/prefix/',
            $this->invokePrivate($client, 'buildUrl', ['b', 'prefix/'])
        );
    }

    public function testCanonicalQuerySortsAndEncodesStrictly(): void
    {
        $client = new S3Client('us-east-1', 'a', 'b', '');

        $canonical = $this->invokePrivate($client, 'canonicalQuery', [
            ['prefix' => 'a b+c/', 'list-type' => '2'],
        ]);

        $this->assertSame('list-type=2&prefix=a%20b%2Bc%2F', $canonical);
    }

    public function testUnparseableEndpointFailsLoudOnFirstUse(): void
    {
        // normalizeEndpoint admits any https-scheme string; the deeper parse
        // gate fires at request-build time with a descriptive error instead of
        // silently dropping the host (phlix-server-platform-011 fail-loud law).
        // An out-of-range port is exactly the shape parse_url rejects.
        $client = new S3Client('us-east-1', 'a', 'b', 'https://minio.example.com:99999');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not a parseable absolute URL');

        $this->invokePrivate($client, 'buildUrl', ['b', 'k']);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Call the private signer with the fixed KAT timestamp so the credential
     * scope date is derived from it (no UTC-midnight straddle nondeterminism).
     *
     * @param array<string, string> $queryParams
     * @return array<string, string>
     */
    private function sign(
        S3Client $client,
        string $method,
        string $bucket,
        string $key,
        string $payloadHash,
        array $queryParams = []
    ): array {
        return $this->invokePrivate($client, 'buildAuthHeaders', [
            $method,
            $bucket,
            $key,
            $payloadHash,
            $queryParams,
            self::KAT_DATE_TIME,
        ]);
    }

    /**
     * Transport capture closure for the constructor's determinism seam:
     * records exactly what would go on the wire and answers 200 with $body.
     */
    private function captureTransport(?array &$captured, string $body): callable
    {
        return function (string $method, string $url, ?string $reqBody, array $headers) use (&$captured, $body): Response {
            $captured = ['method' => $method, 'url' => $url, 'body' => $reqBody, 'headers' => $headers];

            return new Response(200, [], $body);
        };
    }

    /**
     * Re-derive the SigV4 signature from the CAPTURED WIRE ONLY — path and
     * query exactly as sent, Host header exactly as sent — using the spec
     * chain implemented here, independent of the class. The class's own
     * Authorization header must then carry that exact signature.
     *
     * @param array{method: string, url: string, body: string|null, headers: array<string, string>} $captured
     */
    private function assertSignatureMatchesWire(array $captured): void
    {
        $path = parse_url($captured['url'], PHP_URL_PATH);
        $wireQuery = parse_url($captured['url'], PHP_URL_QUERY) ?? '';

        $queryPairs = $wireQuery === '' ? [] : explode('&', $wireQuery);
        sort($queryPairs, SORT_STRING);

        $payloadHash = $captured['headers']['x-amz-content-sha256'];
        $dateTime = $captured['headers']['x-amz-date'];

        $canonicalRequest = implode("\n", [
            $captured['method'],
            $path,
            implode('&', $queryPairs),
            "host:{$captured['headers']['Host']}\n"
            . "x-amz-content-sha256:{$payloadHash}\n"
            . "x-amz-date:{$dateTime}\n",
            'host;x-amz-content-sha256;x-amz-date',
            $payloadHash,
        ]);

        $expected = $this->referenceSignature($canonicalRequest, $dateTime);

        $this->assertStringContainsString(
            'Signature=' . $expected,
            $captured['headers']['Authorization'],
            'Signature must be recomputable from the wire alone (signed == sent).'
        );
    }

    /**
     * The four-step SigV4 derivation written from the AWS spec — deliberately
     * a test-local copy so the fence does not vouch for itself.
     */
    private function referenceSignature(string $canonicalRequest, string $dateTime): string
    {
        $stringToSign = "AWS4-HMAC-SHA256\n"
            . $dateTime . "\n"
            . substr($dateTime, 0, 8) . '/' . self::KAT_REGION . "/s3/aws4_request\n"
            . hash('sha256', $canonicalRequest);

        $kDate = hash_hmac('sha256', substr($dateTime, 0, 8), 'AWS4' . self::KAT_SECRET_KEY, true);
        $kRegion = hash_hmac('sha256', self::KAT_REGION, $kDate, true);
        $kService = hash_hmac('sha256', 's3', $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);

        return hash_hmac('sha256', $stringToSign, $kSigning);
    }

    /**
     * Bind an ephemeral loopback port, release it, and hand back its URL.
     * The race window is the accepted idiom for "this port refuses connections"
     * without squatting a well-known S3 dev port (phlix-server-platform-056).
     */
    private function unusedLocalEndpoint(): string
    {
        $server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($server === false) {
            $this->markTestSkipped('cannot bind an ephemeral loopback port: ' . $errstr);
        }
        $name = (string) stream_socket_get_name($server, false);
        fclose($server);

        $port = (int) substr($name, strrpos($name, ':') + 1);
        $this->assertGreaterThan(0, $port);

        return 'http://127.0.0.1:' . $port;
    }

    /**
     * @param array<int, mixed> $args
     * @return mixed
     */
    private function invokePrivate(object $target, string $method, array $args = [])
    {
        $reflection = new ReflectionMethod($target, $method);
        $reflection->setAccessible(true);

        return $reflection->invokeArgs($target, $args);
    }
}
