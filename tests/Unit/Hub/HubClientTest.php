<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Hub;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Phlix\Hub\ClaimInitiateResult;
use Phlix\Hub\ClaimStatusResult;
use Phlix\Hub\Ed25519KeyManager;
use Phlix\Hub\HeartbeatResult;
use Phlix\Hub\HubClient;
use Phlix\Hub\HttpClient;
use Phlix\Hub\HttpClientInterface;
use Phlix\Hub\HttpResponse;
use Phlix\Hub\HubClientException;
use Phlix\Hub\HubJwtValidatorInterface;
use Phlix\Hub\HubUserClaims;
use Phlix\Hub\RelayStateStore;
use Phlix\Hub\StoredEnrollment;
use Phlix\Shared\Hub\HeartbeatDto;
use Phlix\Common\Logger\StructuredLogger;

class HubClientTest extends TestCase
{
    private string $tmpDir;
    private string $keyPath;

    #[\Override]
    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/phlix-hub-client-test-' . uniqid();
        mkdir($this->tmpDir, 0755, true);
        $this->keyPath = $this->tmpDir . '/key.pem';
    }

    #[\Override]
    protected function tearDown(): void
    {
        if (is_dir($this->tmpDir)) {
            $files = glob($this->tmpDir . '/*') ?: [];
            foreach ($files as $file) {
                @unlink($file);
            }
            @rmdir($this->tmpDir);
        }
    }

    public function test_initiatePairing_returns_claim_code_and_id(): void
    {
        $keyManager = new Ed25519KeyManager($this->keyPath);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $logger = new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]);

        // The hub replies in the shared ClaimResponse wire format (camelCase).
        $httpClient->method('post')->willReturn(new HttpResponse(200, [], [
            'claimCode' => 'ABCD-1234',
            'expiresIn' => 600,
            'claimId' => 'claim-uuid-123',
            'hubBaseUrl' => 'https://hub.example.com',
        ]));

        $client = new HubClient($keyManager, $httpClient, $logger, $this->tmpDir);
        $result = $client->initiatePairing('https://hub.example.com', 'Test Server');

        $this->assertInstanceOf(ClaimInitiateResult::class, $result);
        $this->assertEquals('ABCD-1234', $result->claimCode);
        $this->assertEquals(600, $result->expiresIn);
        $this->assertEquals('claim-uuid-123', $result->claimId);
    }

    public function test_initiatePairing_advertises_configured_public_url_as_hostname_candidate(): void
    {
        // Under the Workerman daemon $_SERVER is empty, so the configured public
        // URL (from PHLIX_DOMAIN via config/hub.php) is what tells the hub a
        // reachable hostname. It must appear in the claim's hostnameCandidates.
        $keyManager = new Ed25519KeyManager($this->keyPath);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $logger = new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]);

        $capturedPayload = null;
        $httpClient->method('post')->willReturnCallback(
            function (string $url, array $payload) use (&$capturedPayload): HttpResponse {
                $capturedPayload = $payload;
                return new HttpResponse(200, [], [
                    'claimCode' => 'ABCD-1234',
                    'expiresIn' => 600,
                    'claimId' => 'claim-uuid-123',
                    'hubBaseUrl' => 'https://hub.example.com',
                ]);
            }
        );

        $client = new HubClient(
            $keyManager,
            $httpClient,
            $logger,
            $this->tmpDir,
            '0.11.0',
            null,
            'https://intertainer.phlix.interserver.net',
        );
        $client->initiatePairing('https://hub.example.com', 'Test Server');

        $this->assertIsArray($capturedPayload);
        $candidates = $capturedPayload['hostnameCandidates'] ?? null;
        $this->assertIsArray($candidates);
        $this->assertContains('https://intertainer.phlix.interserver.net', $candidates);
    }

    public function test_initiatePairing_posts_to_the_absolute_hub_url(): void
    {
        // Regression: the pre-enrollment client has an empty placeholder base, so
        // a bare path made cURL fail with "URL rejected: No host part in the URL".
        // The call must carry the operator-supplied hub URL (trailing slash trimmed).
        $keyManager = new Ed25519KeyManager($this->keyPath);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $logger = new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]);

        $httpClient->expects($this->once())
            ->method('post')
            ->with('https://hub.example.com/api/v1/server-claims/new', $this->anything())
            ->willReturn(new HttpResponse(200, [], [
                'claimCode' => 'X', 'expiresIn' => 1, 'claimId' => 'c', 'hubBaseUrl' => 'https://hub.example.com',
            ]));

        (new HubClient($keyManager, $httpClient, $logger, $this->tmpDir))
            ->initiatePairing('https://hub.example.com/', 'Test Server');
    }

    public function test_initiatePairing_defaults_an_absent_expires_in_to_the_pairing_window(): void
    {
        // LW-078 preservation pin: the pairing UX has always tolerated a hub
        // reply without expiresIn by falling back to the 600s claim window.
        // The leniency now lives AROUND the shared ClaimResponse parse, so it
        // must behave exactly as before for the absent field — AND for the
        // present-but-null field the old `is_int(...) ?: 600` also tolerated
        // (that's why the pre-fill is isset, not array_key_exists).
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('post')->willReturn(new HttpResponse(200, [], [
            'claimCode' => 'ABCD-1234',
            'claimId' => 'claim-uuid-123',
            'hubBaseUrl' => 'https://hub.example.com',
        ]));

        $client = new HubClient(
            new Ed25519KeyManager($this->keyPath),
            $httpClient,
            new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]),
            $this->tmpDir,
        );
        $result = $client->initiatePairing('https://hub.example.com', 'Test Server');

        $this->assertSame(600, $result->expiresIn);

        $httpClientNull = $this->createMock(HttpClientInterface::class);
        $httpClientNull->method('post')->willReturn(new HttpResponse(200, [], [
            'claimCode' => 'ABCD-1234',
            'expiresIn' => null,
            'claimId' => 'claim-uuid-123',
            'hubBaseUrl' => 'https://hub.example.com',
        ]));

        $clientNull = new HubClient(
            new Ed25519KeyManager($this->keyPath),
            $httpClientNull,
            new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]),
            $this->tmpDir,
        );
        $resultNull = $clientNull->initiatePairing('https://hub.example.com', 'Test Server');

        $this->assertSame(600, $resultNull->expiresIn);
    }

    public function test_initiatePairing_falls_back_to_the_dialed_url_for_a_null_hub_base_url(): void
    {
        // LW-078 preservation pin: a null (or absent) hubBaseUrl falls back to
        // the URL we dialed — isset covers both shapes, matching the old
        // `is_string(...) ?: $hubUrl` behavior for absent AND null.
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('post')->willReturn(new HttpResponse(200, [], [
            'claimCode' => 'ABCD-1234',
            'expiresIn' => 600,
            'claimId' => 'claim-uuid-123',
            'hubBaseUrl' => null,
        ]));

        $client = new HubClient(
            new Ed25519KeyManager($this->keyPath),
            $httpClient,
            new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]),
            $this->tmpDir,
        );
        $result = $client->initiatePairing('https://hub.example.com', 'Test Server');

        $this->assertSame('https://hub.example.com', $result->hubBaseUrl);
    }

    public function test_initiatePairing_rejects_a_wrong_typed_claim_code(): void
    {
        // LW-078 fail-loud pin: the shared ClaimResponse parser rejects a
        // non-string claimCode. The old hand-parse silently produced '' and
        // the pairing flow limped on with an unclaimable code — the exact
        // theater this item removes.
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('post')->willReturn(new HttpResponse(200, [], [
            'claimCode' => 12345,
            'expiresIn' => 600,
            'claimId' => 'claim-uuid-123',
            'hubBaseUrl' => 'https://hub.example.com',
        ]));

        $client = new HubClient(
            new Ed25519KeyManager($this->keyPath),
            $httpClient,
            new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]),
            $this->tmpDir,
        );

        $this->expectException(\InvalidArgumentException::class);
        $client->initiatePairing('https://hub.example.com', 'Test Server');
    }

    public function test_initiatePairing_rejects_a_missing_claim_code(): void
    {
        // LW-078 fail-loud pin (see wrong-typed sibling): absent claimCode used
        // to yield the same '' fail-late path; it must throw at the boundary.
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('post')->willReturn(new HttpResponse(200, [], [
            'expiresIn' => 600,
            'claimId' => 'claim-uuid-123',
            'hubBaseUrl' => 'https://hub.example.com',
        ]));

        $client = new HubClient(
            new Ed25519KeyManager($this->keyPath),
            $httpClient,
            new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]),
            $this->tmpDir,
        );

        $this->expectException(\InvalidArgumentException::class);
        $client->initiatePairing('https://hub.example.com', 'Test Server');
    }

    public function test_initiatePairing_rejects_a_missing_claim_id(): void
    {
        // LW-078 fail-loud pin: claimId is what every later poll/redeem call
        // needs; '' only deferred the failure into pollClaimStatus's
        // INVALID_CLAIM_ID shape gate. Fail at the parse instead.
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('post')->willReturn(new HttpResponse(200, [], [
            'claimCode' => 'ABCD-1234',
            'expiresIn' => 600,
            'hubBaseUrl' => 'https://hub.example.com',
        ]));

        $client = new HubClient(
            new Ed25519KeyManager($this->keyPath),
            $httpClient,
            new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]),
            $this->tmpDir,
        );

        $this->expectException(\InvalidArgumentException::class);
        $client->initiatePairing('https://hub.example.com', 'Test Server');
    }

    public function test_pollClaimStatus_gets_the_absolute_hub_url(): void
    {
        $keyManager = new Ed25519KeyManager($this->keyPath);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $logger = new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]);

        $httpClient->expects($this->once())
            ->method('get')
            ->with('https://hub.example.com/api/v1/server-claims/claim-7')
            ->willReturn(new HttpResponse(200, [], ['status' => 'pending']));

        (new HubClient($keyManager, $httpClient, $logger, $this->tmpDir))
            ->pollClaimStatus('claim-7', 'https://hub.example.com/');
    }

    public function test_pollClaimStatus_refuses_cleartext_non_loopback_hub(): void
    {
        $keyManager = new Ed25519KeyManager($this->keyPath);
        $httpClient = $this->createMock(HttpClientInterface::class);
        // Fail-closed posture (phlix-server-devices-012): the poll must not
        // even dial a cleartext non-loopback hub.
        $httpClient->expects($this->never())->method('get');
        $logger = $this->createMock(StructuredLogger::class);

        $client = new HubClient($keyManager, $httpClient, $logger, $this->tmpDir);

        try {
            $client->pollClaimStatus('claim-7', 'http://hub.example.com');
            $this->fail('Expected cleartext non-loopback polling to be refused');
        } catch (HubClientException $e) {
            $this->assertStringContainsString('cleartext', $e->getMessage());
            $this->assertSame('CLEARTEXT_PAIRING_REFUSED', $e->getErrorCode());
        }
    }

    public function test_pollClaimStatus_cleartext_opt_out_warns_and_proceeds(): void
    {
        $keyManager = new Ed25519KeyManager($this->keyPath);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('get')
            ->willReturn(new HttpResponse(200, [], ['status' => 'pending']));
        $logger = $this->createMock(StructuredLogger::class);
        // phlix-server-devices-053: this posture (pairing opted out, JWKS still
        // defaulted) is a SPLIT, so the gate may log the cross-knob line beside
        // its own. The pin here is the per-leg record, so count that word and
        // not every warning() call — the opt-out must still earn exactly one.
        $records = [];
        $logger->method('warning')->willReturnCallback(
            static function (string|\Stringable $message) use (&$records): void {
                $records[] = (string) $message;
            }
        );

        putenv('PHLIX_HUB_PAIRING_REQUIRE_TLS=0');
        try {
            $client = new HubClient($keyManager, $httpClient, $logger, $this->tmpDir);
            $result = $client->pollClaimStatus('claim-7', 'http://hub.example.com');
        } finally {
            putenv('PHLIX_HUB_PAIRING_REQUIRE_TLS');
        }

        $this->assertEquals(ClaimStatusResult::STATUS_PENDING, $result->status);
        $this->assertCount(1, array_filter(
            $records,
            static fn (string $message): bool => str_contains($message, 'cleartext'),
        ));
    }

    public function test_pollClaimStatus_rejects_malformed_server_id(): void
    {
        $keyManager = new Ed25519KeyManager($this->keyPath);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $logger = new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]);

        // A hub (or an opted-out on-path attacker) must not be able to hand us
        // a path-traversal server_id that later reaches the heartbeat/renew URL.
        $httpClient->method('get')->willReturn(new HttpResponse(200, [], [
            'status' => 'claimed',
            'enrollment_jwt' => 'eyJ.enrollment.jwt',
            'hub_jwks_url' => 'https://hub.example.com/.well-known/jwks.json',
            'server_id' => '../evil',
        ]));

        $client = new HubClient($keyManager, $httpClient, $logger, $this->tmpDir);

        try {
            $client->pollClaimStatus('claim-uuid', 'https://hub.example.com');
            $this->fail('Expected malformed server_id to be rejected');
        } catch (HubClientException $e) {
            $this->assertStringContainsString('Invalid server ID', $e->getMessage());
            $this->assertSame('INVALID_SERVER_ID', $e->getErrorCode());
        }
    }

    public function test_pollClaimStatus_rejects_off_origin_hub_jwks_url(): void
    {
        $keyManager = new Ed25519KeyManager($this->keyPath);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $logger = new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]);

        // JWKS URL on a foreign host would move the trust anchor off the
        // operator-dialed pairing origin (persist-and-use pinning).
        $httpClient->method('get')->willReturn(new HttpResponse(200, [], [
            'status' => 'claimed',
            'enrollment_jwt' => 'eyJ.enrollment.jwt',
            'hub_jwks_url' => 'https://evil.example.com/.well-known/jwks.json',
            'server_id' => 'server-uuid-456',
        ]));

        $client = new HubClient($keyManager, $httpClient, $logger, $this->tmpDir);

        try {
            $client->pollClaimStatus('claim-uuid', 'https://hub.example.com');
            $this->fail('Expected off-origin hub_jwks_url to be refused');
        } catch (HubClientException $e) {
            $this->assertStringContainsString('off the pairing origin', $e->getMessage());
            $this->assertSame('HUB_ORIGIN_MISMATCH', $e->getErrorCode());
        }
    }

    public function test_pollClaimStatus_accepts_same_origin_hub_jwks_url(): void
    {
        $keyManager = new Ed25519KeyManager($this->keyPath);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $logger = new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]);

        // Control: host match with a different port still passes (host-only pin).
        $httpClient->method('get')->willReturn(new HttpResponse(200, [], [
            'status' => 'claimed',
            'enrollment_jwt' => 'eyJ.enrollment.jwt',
            'hub_jwks_url' => 'https://hub.example.com:8443/.well-known/jwks.json',
            'server_id' => 'server-uuid-456',
        ]));

        $client = new HubClient($keyManager, $httpClient, $logger, $this->tmpDir);
        $result = $client->pollClaimStatus('claim-uuid', 'https://hub.example.com');

        $this->assertEquals(ClaimStatusResult::STATUS_CLAIMED, $result->status);
        $this->assertEquals('server-uuid-456', $result->serverId);
    }

    public function test_pollClaimStatus_pending_when_not_yet_claimed(): void
    {
        $keyManager = new Ed25519KeyManager($this->keyPath);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $logger = new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]);

        $httpClient->method('get')->willReturn(new HttpResponse(200, [], [
            'status' => 'pending',
        ]));

        $client = new HubClient($keyManager, $httpClient, $logger, $this->tmpDir);
        $result = $client->pollClaimStatus('claim-uuid', 'https://hub.example.com');

        $this->assertInstanceOf(ClaimStatusResult::class, $result);
        $this->assertEquals(ClaimStatusResult::STATUS_PENDING, $result->status);
        $this->assertNull($result->enrollmentJwt);
    }

    public function test_pollClaimStatus_claimed_stores_enrollment(): void
    {
        $keyManager = new Ed25519KeyManager($this->keyPath);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $logger = new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]);

        $httpClient->method('get')->willReturn(new HttpResponse(200, [], [
            'status' => 'claimed',
            'enrollment_jwt' => 'eyJ.enrollment.jwt',
            'hub_jwks_url' => 'https://hub.example.com/.well-known/jwks.json',
            'server_id' => 'server-uuid-456',
        ]));

        $client = new HubClient($keyManager, $httpClient, $logger, $this->tmpDir);
        $result = $client->pollClaimStatus('claim-uuid', 'https://hub.example.com');

        $this->assertEquals(ClaimStatusResult::STATUS_CLAIMED, $result->status);
        $this->assertEquals('eyJ.enrollment.jwt', $result->enrollmentJwt);
        $this->assertEquals('https://hub.example.com/.well-known/jwks.json', $result->hubJwksUrl);
        $this->assertEquals('server-uuid-456', $result->serverId);
    }

    public function test_pollClaimStatus_expired_returns_expired_status(): void
    {
        $keyManager = new Ed25519KeyManager($this->keyPath);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $logger = new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]);

        $httpClient->method('get')->willReturn(new HttpResponse(200, [], [
            'status' => 'expired',
        ]));

        $client = new HubClient($keyManager, $httpClient, $logger, $this->tmpDir);
        $result = $client->pollClaimStatus('claim-uuid', 'https://hub.example.com');

        $this->assertEquals(ClaimStatusResult::STATUS_EXPIRED, $result->status);
    }

    public function test_storeEnrollment_writes_json_file(): void
    {
        $keyManager = new Ed25519KeyManager($this->keyPath);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $logger = new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]);

        $client = new HubClient($keyManager, $httpClient, $logger, $this->tmpDir);
        $client->storeEnrollment(
            'jwt-token',
            'https://hub.example.com/.well-known/jwks.json',
            'server-uuid',
            'https://hub.example.com',
        );

        $enrollmentPath = $this->tmpDir . '/hub-enrollment.json';
        $this->assertFileExists($enrollmentPath);

        $json = file_get_contents($enrollmentPath);
        $this->assertIsString($json);
        $data = json_decode($json, true);
        $this->assertIsArray($data);
        $this->assertEquals('jwt-token', $data['enrollment_jwt']);
        $this->assertEquals('https://hub.example.com/.well-known/jwks.json', $data['hub_jwks_url']);
        $this->assertEquals('server-uuid', $data['server_id']);
    }

    /**
     * L4: when the enrollment directory does not exist yet it is created 0700
     * and the enrollment JWT file is 0600 from birth (tempnam + rename) —
     * never group/other-readable.
     */
    public function test_storeEnrollment_creates_private_dir_and_0600_file(): void
    {
        $keyManager = new Ed25519KeyManager($this->keyPath);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $logger = new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]);

        $configDir = $this->tmpDir . '/hub-state';
        $client = new HubClient($keyManager, $httpClient, $logger, $configDir);
        $client->storeEnrollment(
            'jwt-token',
            'https://hub.example.com/.well-known/jwks.json',
            'server-uuid',
            'https://hub.example.com',
        );

        $dirPerms = fileperms($configDir) & 0777;
        $filePerms = fileperms($configDir . '/hub-enrollment.json') & 0777;

        $this->assertSame(0, $dirPerms & 0077, 'enrollment dir must not grant group/other access');
        $this->assertSame(0, $filePerms & 0077, 'enrollment file must not grant group/other access');
        $this->assertSame(0600, $filePerms);

        @unlink($configDir . '/hub-enrollment.json');
        @rmdir($configDir);
    }

    /**
     * L5: a hub-provided claim ID is interpolated into the poll URL path, so
     * anything beyond the opaque-token charset must be rejected before the
     * request is built (no traversal, no path injection, no redirect tricks).
     */
    public function test_pollClaimStatus_rejects_malformed_claim_id(): void
    {
        $keyManager = new Ed25519KeyManager($this->keyPath);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->expects($this->never())->method('get');
        $logger = new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]);

        $client = new HubClient($keyManager, $httpClient, $logger, $this->tmpDir);

        $this->expectException(HubClientException::class);
        $this->expectExceptionMessage('Invalid claim ID');
        $client->pollClaimStatus('../../evil', 'https://hub.example.com');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('provideUnsafeClaimIds')]
    public function test_pollClaimStatus_rejects_every_unsafe_shape(string $claimId): void
    {
        $keyManager = new Ed25519KeyManager($this->keyPath);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->expects($this->never())->method('get');
        $logger = new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]);

        $client = new HubClient($keyManager, $httpClient, $logger, $this->tmpDir);

        $this->expectException(HubClientException::class);
        $client->pollClaimStatus($claimId, 'https://hub.example.com');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function provideUnsafeClaimIds(): array
    {
        return [
            'empty' => [''],
            'path traversal' => ['../x'],
            'query smuggle' => ['abc?x=1'],
            'fragment smuggle' => ['abc#x'],
            'space' => ['a b'],
            'control byte' => ["a\nb"],
            'percent' => ['a%2fb'],
        ];
    }

    public function test_loadEnrollment_returns_null_when_not_enrolled(): void
    {
        $keyManager = new Ed25519KeyManager($this->keyPath);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $logger = new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]);

        $client = new HubClient($keyManager, $httpClient, $logger, $this->tmpDir);
        $result = $client->loadEnrollment();

        $this->assertNull($result);
    }

    public function test_loadEnrollment_returns_stored_enrollment(): void
    {
        $keyManager = new Ed25519KeyManager($this->keyPath);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $logger = new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]);

        $client = new HubClient($keyManager, $httpClient, $logger, $this->tmpDir);
        $client->storeEnrollment(
            'jwt-token',
            'https://hub.example.com/.well-known/jwks.json',
            'server-uuid',
            'https://hub.example.com',
        );

        $result = $client->loadEnrollment();

        $this->assertInstanceOf(StoredEnrollment::class, $result);
        $this->assertEquals('jwt-token', $result->enrollmentJwt);
        $this->assertEquals('https://hub.example.com/.well-known/jwks.json', $result->hubJwksUrl);
        $this->assertEquals('server-uuid', $result->serverId);
        $this->assertEquals('https://hub.example.com', $result->hubBaseUrl);
    }

    /**
     * Invokes the private per-tick heartbeat routine (armed by the timer in the
     * `phlix-hub-heartbeat` fork) without needing a live Workerman event loop.
     */
    private function invokeHeartbeatTick(HubClient $client): void
    {
        $method = new \ReflectionMethod($client, 'performHeartbeatTick');
        $method->invoke($client);
    }

    public function test_heartbeat_tick_persists_success_state_to_hub_heartbeat_file(): void
    {
        // S40: the heartbeat fork writes its live state to hub-heartbeat.state.json
        // so the HTTP-worker health endpoints can read it cross-process.
        $keyManager = new Ed25519KeyManager($this->keyPath);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $logger = new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]);
        $stateStore = new RelayStateStore($this->tmpDir);

        $client = new HubClient(
            $keyManager,
            $httpClient,
            $logger,
            $this->tmpDir,
            '0.11.0',
            null,
            '',
            null,
            518400,
            $stateStore,
        );
        $client->storeEnrollment(
            'jwt-token',
            'https://hub.example.com/.well-known/jwks.json',
            'server-uuid',
            'https://hub.example.com',
        );
        $httpClient->method('post')->willReturn(new HttpResponse(200, [], []));

        $this->invokeHeartbeatTick($client);

        $state = $stateStore->readHeartbeatState();
        $this->assertArrayHasKey('lastHeartbeatAttempt', $state);
        $this->assertArrayHasKey('lastSuccessfulHeartbeat', $state);
        $this->assertArrayHasKey('consecutiveFailures', $state);
        $this->assertArrayHasKey('lastLatencyMs', $state);
        $this->assertArrayHasKey('updatedAt', $state);

        $this->assertSame(0, $state['consecutiveFailures']);
        $this->assertNotNull($state['lastSuccessfulHeartbeat']);
        $this->assertNotNull($state['lastHeartbeatAttempt']);
        $this->assertIsInt($state['lastLatencyMs']);
        $this->assertGreaterThanOrEqual(0, $state['lastLatencyMs']);
    }

    public function test_heartbeat_tick_persists_failure_state_to_hub_heartbeat_file(): void
    {
        $keyManager = new Ed25519KeyManager($this->keyPath);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $logger = new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]);
        $stateStore = new RelayStateStore($this->tmpDir);

        $client = new HubClient(
            $keyManager,
            $httpClient,
            $logger,
            $this->tmpDir,
            '0.11.0',
            null,
            '',
            null,
            518400,
            $stateStore,
        );
        $client->storeEnrollment(
            'jwt-token',
            'https://hub.example.com/.well-known/jwks.json',
            'server-uuid',
            'https://hub.example.com',
        );
        // A failing heartbeat (500) increments the failure counter and clears latency.
        $httpClient->method('post')->willReturn(new HttpResponse(500, [], []));

        $this->invokeHeartbeatTick($client);

        $state = $stateStore->readHeartbeatState();
        $this->assertSame(1, $state['consecutiveFailures']);
        $this->assertNull($state['lastSuccessfulHeartbeat']);
        $this->assertNull($state['lastLatencyMs']);
        $this->assertNotNull($state['lastHeartbeatAttempt']);
    }

    public function test_heartbeat_tick_without_state_store_is_a_noop_writer(): void
    {
        // No RelayStateStore injected → the writer must be a no-op, and the tick
        // itself must still run without throwing.
        $keyManager = new Ed25519KeyManager($this->keyPath);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $logger = new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]);

        $client = new HubClient($keyManager, $httpClient, $logger, $this->tmpDir);
        $client->storeEnrollment(
            'jwt-token',
            'https://hub.example.com/.well-known/jwks.json',
            'server-uuid',
            'https://hub.example.com',
        );
        $httpClient->method('post')->willReturn(new HttpResponse(200, [], []));

        $this->invokeHeartbeatTick($client);

        // No file was written.
        $this->assertSame([], (new RelayStateStore($this->tmpDir))->readHeartbeatState());
        // getStatus() reflects the successful tick in-memory.
        $this->assertSame(0, $client->getStatus()['consecutiveFailures']);
        $this->assertIsInt($client->getStatus()['lastLatencyMs']);
    }

    public function test_sendHeartbeat_success(): void
    {
        $keyManager = new Ed25519KeyManager($this->keyPath);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $logger = new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]);

        $client = new HubClient($keyManager, $httpClient, $logger, $this->tmpDir);
        $client->storeEnrollment(
            'jwt-token',
            'https://hub.example.com/.well-known/jwks.json',
            'server-uuid',
            'https://hub.example.com',
        );

        $httpClient->method('post')->willReturn(new HttpResponse(200, [], []));

        $result = $client->sendHeartbeat();

        $this->assertInstanceOf(HeartbeatResult::class, $result);
        $this->assertTrue($result->ok);
        $this->assertNull($result->error);
    }

    public function test_sendHeartbeat_advertises_libraries_from_provider(): void
    {
        // The hub caches heartbeat-reported libraries in server_libraries so the
        // owner's dashboard can list them; the payload must carry them.
        $keyManager = new Ed25519KeyManager($this->keyPath);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $logger = new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]);

        $capturedPayload = null;
        $httpClient->method('post')->willReturnCallback(
            function (string $url, array $payload) use (&$capturedPayload): HttpResponse {
                $capturedPayload = $payload;
                return new HttpResponse(200, [], []);
            }
        );

        $client = new HubClient(
            $keyManager,
            $httpClient,
            $logger,
            $this->tmpDir,
            '0.11.0',
            null,
            '',
            static fn (): array => [
                ['library_id' => 'lib-1', 'library_name' => 'Movies'],
                ['library_id' => 'lib-2', 'library_name' => 'TV'],
            ],
        );
        $client->storeEnrollment(
            'jwt-token',
            'https://hub.example.com/.well-known/jwks.json',
            'server-uuid',
            'https://hub.example.com',
        );

        $result = $client->sendHeartbeat();

        $this->assertTrue($result->ok);
        $this->assertIsArray($capturedPayload);
        $this->assertSame(
            [
                ['library_id' => 'lib-1', 'library_name' => 'Movies'],
                ['library_id' => 'lib-2', 'library_name' => 'TV'],
            ],
            $capturedPayload['libraries'] ?? null,
        );
    }

    public function test_sendHeartbeat_payload_round_trips_through_the_strict_hub_parser(): void
    {
        // LW-064-a pin: the hub has parsed heartbeats with strictLibraries=true
        // since LW-067 (phlix-hub ServerController::fromPayload($request->body,
        // true)) — every library entry must carry a non-empty library_id AND
        // library_name or the parse throws. This producer satisfies that
        // contract by construction (collectLibraries maps each entry through
        // LibraryRef::fromPayload, which throws on the same shape, and the
        // whole list degrades to [] on any error), so the strict re-parse of
        // the captured wire payload must round-trip with libraries intact.
        $httpClient = $this->createMock(HttpClientInterface::class);
        $capturedPayload = null;
        $httpClient->method('post')->willReturnCallback(
            function (string $url, array $payload) use (&$capturedPayload): HttpResponse {
                $capturedPayload = $payload;
                return new HttpResponse(200, [], []);
            }
        );

        $client = new HubClient(
            new Ed25519KeyManager($this->keyPath),
            $httpClient,
            new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]),
            $this->tmpDir,
            '0.11.0',
            null,
            '',
            static fn (): array => [
                ['library_id' => 'lib-1', 'library_name' => 'Movies'],
                ['library_id' => 'lib-2', 'library_name' => 'TV'],
            ],
        );
        $client->storeEnrollment(
            'jwt-token',
            'https://hub.example.com/.well-known/jwks.json',
            'server-uuid',
            'https://hub.example.com',
        );

        $result = $client->sendHeartbeat();
        $this->assertTrue($result->ok);
        $this->assertIsArray($capturedPayload);

        $dto = HeartbeatDto::fromPayload($capturedPayload, true);
        $this->assertCount(2, $dto->libraries);
        $this->assertSame('lib-1', $dto->libraries[0]->libraryId);
        $this->assertSame('Movies', $dto->libraries[0]->libraryName);
        $this->assertSame('lib-2', $dto->libraries[1]->libraryId);
        $this->assertSame('TV', $dto->libraries[1]->libraryName);
    }

    public function test_sendHeartbeat_survives_a_failing_libraries_provider(): void
    {
        // A library-collection failure must never break the heartbeat itself.
        $keyManager = new Ed25519KeyManager($this->keyPath);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $logger = new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]);

        $capturedPayload = null;
        $httpClient->method('post')->willReturnCallback(
            function (string $url, array $payload) use (&$capturedPayload): HttpResponse {
                $capturedPayload = $payload;
                return new HttpResponse(200, [], []);
            }
        );

        $client = new HubClient(
            $keyManager,
            $httpClient,
            $logger,
            $this->tmpDir,
            '0.11.0',
            null,
            '',
            static function (): array {
                throw new \RuntimeException('db down');
            },
        );
        $client->storeEnrollment(
            'jwt-token',
            'https://hub.example.com/.well-known/jwks.json',
            'server-uuid',
            'https://hub.example.com',
        );

        $result = $client->sendHeartbeat();

        $this->assertTrue($result->ok);
        $this->assertSame([], $capturedPayload['libraries'] ?? null);
    }

    public function test_sendHeartbeat_unauthorized_re_enrolls(): void
    {
        $keyManager = new Ed25519KeyManager($this->keyPath);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $logger = new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]);

        $client = new HubClient($keyManager, $httpClient, $logger, $this->tmpDir);
        $client->storeEnrollment(
            'jwt-token',
            'https://hub.example.com/.well-known/jwks.json',
            'server-uuid',
            'https://hub.example.com',
        );

        $httpClient->method('post')->willReturn(new HttpResponse(401, [], [
            'error' => 'ENROLLMENT_TOKEN_EXPIRED',
        ]));

        $result = $client->sendHeartbeat();

        $this->assertFalse($result->ok);
        $this->assertEquals('ENROLLMENT_TOKEN_EXPIRED', $result->errorCode);
    }

    public function test_reEnrollIfNeeded_noops_when_not_expired(): void
    {
        $keyManager = new Ed25519KeyManager($this->keyPath);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $logger = new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]);

        // A fresh enrollment (enrolled_at = now) is well inside the 6-day
        // window, so no renew call must be made.
        $httpClient->expects($this->never())->method('post');

        $client = new HubClient($keyManager, $httpClient, $logger, $this->tmpDir);
        $client->storeEnrollment(
            'jwt-token',
            'https://hub.example.com/.well-known/jwks.json',
            'server-uuid',
            'https://hub.example.com',
        );

        $reEnrolled = $client->reEnrollIfNeeded();

        $this->assertFalse($reEnrolled);
    }

    public function test_reEnrollIfNeeded_renews_within_six_to_seven_day_window(): void
    {
        $keyManager = new Ed25519KeyManager($this->keyPath);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $logger = new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]);

        // Enrollment is 6.5 days old: inside the renewal window but the
        // current JWT is still valid (< 7 days), so renew should fire.
        $enrollmentPath = $this->tmpDir . '/hub-enrollment.json';
        $renewableData = [
            'enrollment_jwt' => 'old-jwt',
            'hub_jwks_url' => 'https://hub.example.com/.well-known/jwks.json',
            'server_id' => 'server-uuid',
            'hub_base_url' => 'https://hub.example.com',
            'enrolled_at' => time() - (int) (6.5 * 86400),
        ];
        file_put_contents($enrollmentPath, json_encode($renewableData));

        $httpClient->expects($this->once())
            ->method('post')
            ->with('/api/v1/servers/server-uuid/renew', [])
            ->willReturn(new HttpResponse(200, [], [
                'enrollment_jwt' => 'fresh-jwt',
                'expires_in' => 604800,
            ]));

        $client = new HubClient($keyManager, $httpClient, $logger, $this->tmpDir);
        $reEnrolled = $client->reEnrollIfNeeded();

        $this->assertTrue($reEnrolled);

        // The fresh enrollment must be persisted with the new JWT and a
        // reset enrolled_at timestamp.
        $json = file_get_contents($enrollmentPath);
        $this->assertIsString($json);
        $data = json_decode($json, true);
        $this->assertIsArray($data);
        $this->assertEquals('fresh-jwt', $data['enrollment_jwt']);
        $this->assertEquals('server-uuid', $data['server_id']);
        $this->assertEquals('https://hub.example.com', $data['hub_base_url']);
        $this->assertGreaterThanOrEqual(time() - 5, $data['enrolled_at']);
    }

    public function test_reEnrollIfNeeded_returns_false_when_renew_fails(): void
    {
        $keyManager = new Ed25519KeyManager($this->keyPath);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $logger = new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]);

        $enrollmentPath = $this->tmpDir . '/hub-enrollment.json';
        $renewableData = [
            'enrollment_jwt' => 'old-jwt',
            'hub_jwks_url' => 'https://hub.example.com/.well-known/jwks.json',
            'server_id' => 'server-uuid',
            'hub_base_url' => 'https://hub.example.com',
            'enrolled_at' => time() - (int) (6.5 * 86400),
        ];
        file_put_contents($enrollmentPath, json_encode($renewableData));

        $httpClient->expects($this->once())
            ->method('post')
            ->willReturn(new HttpResponse(401, [], [
                'error_code' => 'ENROLLMENT_TOKEN_EXPIRED',
            ]));

        $client = new HubClient($keyManager, $httpClient, $logger, $this->tmpDir);
        $reEnrolled = $client->reEnrollIfNeeded();

        $this->assertFalse($reEnrolled);

        // The stored enrollment must be untouched on failure.
        $json = file_get_contents($enrollmentPath);
        $this->assertIsString($json);
        $data = json_decode($json, true);
        $this->assertIsArray($data);
        $this->assertEquals('old-jwt', $data['enrollment_jwt']);
    }

    public function test_reEnrollIfNeeded_does_not_renew_when_already_expired(): void
    {
        $keyManager = new Ed25519KeyManager($this->keyPath);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $logger = new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]);

        // Already fully expired (8 days): the JWT can no longer authenticate
        // a renew, so no renew call must be made and the method returns false.
        $httpClient->expects($this->never())->method('post');

        $enrollmentPath = $this->tmpDir . '/hub-enrollment.json';
        $expiredData = [
            'enrollment_jwt' => 'old-jwt',
            'hub_jwks_url' => 'https://hub.example.com/.well-known/jwks.json',
            'server_id' => 'server-uuid',
            'hub_base_url' => 'https://hub.example.com',
            'enrolled_at' => time() - (8 * 86400),
        ];
        file_put_contents($enrollmentPath, json_encode($expiredData));

        $client = new HubClient($keyManager, $httpClient, $logger, $this->tmpDir);
        $reEnrolled = $client->reEnrollIfNeeded();

        $this->assertFalse($reEnrolled);
    }

    public function test_getPublicKeysJwk_returns_array_of_jwk(): void
    {
        $keyManager = new Ed25519KeyManager($this->keyPath);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $logger = new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]);

        $client = new HubClient($keyManager, $httpClient, $logger, $this->tmpDir);
        $keys = $client->getPublicKeysJwk();

        $this->assertNotEmpty($keys);
        $this->assertEquals('OKP', $keys[0]['kty']);
        $this->assertEquals('EdDSA', $keys[0]['alg']);
    }

    public function test_getPublicKeysJwk_degrades_to_empty_keyset_and_logs_error_on_load_failure(): void
    {
        // SV-4.16 graceful degrade: a malformed/unreadable signing key must
        // never take down the public /.well-known/jwks.json surface with an
        // unhandled 500. getPublicKeysJwk() catches the load failure, logs at
        // ERROR, and returns an empty keyset so the controller can still serve
        // a valid RFC 7517 {"keys":[]} at HTTP 200.
        file_put_contents(
            $this->keyPath,
            "-----BEGIN PRIVATE KEY-----\n!!garbage!!\n-----END PRIVATE KEY-----\n"
        );

        $logFile = $this->tmpDir . '/hub-error.log';
        $keyManager = new Ed25519KeyManager($this->keyPath);
        $httpClient = $this->createMock(HttpClientInterface::class);
        // Route the logger to a temp stream so the ERROR record can be asserted.
        $logger = new StructuredLogger('hub', [
            'handlers' => [
                'err' => ['type' => 'stream', 'path' => $logFile, 'level' => 'error'],
            ],
        ]);

        $client = new HubClient($keyManager, $httpClient, $logger, $this->tmpDir);
        $keys = $client->getPublicKeysJwk();

        $this->assertSame([], $keys);

        $logged = file_get_contents($logFile);
        if ($logged === false) {
            self::fail('Expected an ERROR log record but the log file was not written');
        }
        $this->assertStringContainsString('hub.ERROR', $logged);
        $this->assertStringContainsString('serving empty keyset', $logged);
    }

    // ---------------------------------------------------------------------
    // S40: the heartbeat loop must record a measurement IMMEDIATELY, not one
    // interval later. `Timer::add()` only ever armed a repeating 60 s timer, so
    // a freshly booted box reported `offline` / "No successful heartbeat
    // recorded yet" for up to a minute, and a RESTARTED box served the
    // pre-restart snapshot until the first tick landed.
    // ---------------------------------------------------------------------

    public function test_heartbeat_loop_arms_a_repeating_timer_and_an_immediate_first_tick(): void
    {
        $stateStore = new RelayStateStore($this->tmpDir);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('post')->willReturn(new HttpResponse(200, [], []));

        $client = new RecordingTimerHubClient(
            new Ed25519KeyManager($this->keyPath),
            $httpClient,
            new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]),
            $this->tmpDir,
            '0.11.0',
            null,
            '',
            null,
            518400,
            $stateStore,
        );
        $client->storeEnrollment(
            'jwt-token',
            'https://hub.example.com/.well-known/jwks.json',
            'server-uuid',
            'https://hub.example.com',
        );

        $client->startHeartbeatLoop();

        $this->assertCount(2, $client->scheduled, 'the repeating loop AND a first-tick timer');

        $this->assertSame(60, $client->scheduled[0]['interval']);
        $this->assertTrue($client->scheduled[0]['persistent'], 'the 60s loop repeats');

        $this->assertFalse($client->scheduled[1]['persistent'], 'the first tick fires once');
        $this->assertGreaterThan(0, $client->scheduled[1]['interval']);
        $this->assertLessThanOrEqual(
            5,
            $client->scheduled[1]['interval'],
            'the first tick must land in seconds, not after a whole 60s interval'
        );

        // startHeartbeatLoop() swaps in a real enrollment-scoped HttpClient;
        // restore the mock so driving the callback touches no network.
        (new \ReflectionProperty(HubClient::class, 'httpClient'))->setValue($client, $httpClient);

        // S186: the floor assertion used to inline the call, i.e. the SAME expression
        // the post-tick read below performs — PHPStan keys method-call narrowing on the
        // expression itself, so `assertSame([], readHeartbeatState())` silently pinned
        // every later `readHeartbeatState()` to array{} and the post-tick offset then
        // looked impossible. Reading into a local first keeps both assertions exactly
        // as strict and as live as they were.
        $stateBeforeTick = $stateStore->readHeartbeatState();
        $this->assertSame([], $stateBeforeTick, 'nothing recorded before the first tick');

        ($client->scheduled[1]['callback'])();

        $state = $stateStore->readHeartbeatState();
        $this->assertNotNull($state['lastSuccessfulHeartbeat'], 'the first tick records a measurement');
        $this->assertSame(0, $state['consecutiveFailures']);
    }

    /**
     * SH-002 (review server__asphp #5): the FIRST_HEARTBEAT_DELAY one-shot was
     * armed without its id being tracked anywhere, so stopHeartbeatLoop()
     * could only ever cancel the repeating loop — a stop inside the first-tick
     * window left a live one-shot ticking heartbeats after the client was
     * stopped. Both ids now ride the tracked cancelTimer() seam.
     */
    public function test_stopping_the_heartbeat_loop_cancels_both_armed_timers(): void
    {
        [$client] = $this->enrolledRecordingClient();

        $client->startHeartbeatLoop();
        $this->assertCount(2, $client->scheduled);

        $client->stopHeartbeatLoop();
        $this->assertSame(
            [1, 2],
            $client->canceled,
            'stop must cancel BOTH the repeating loop and the first-tick one-shot'
        );

        $client->stopHeartbeatLoop();
        $this->assertCount(
            2,
            $client->canceled,
            'stop is idempotent: nulled slots are never cancelled twice'
        );
    }

    public function test_the_fired_first_tick_retires_its_slot_before_a_later_stop(): void
    {
        [$client, $httpClient] = $this->enrolledRecordingClient();

        $client->startHeartbeatLoop();

        // Swap the enrollment-scoped real client back out for the mock so the
        // tick lands on the in-memory test state (same ritual as the
        // arms-and-first-tick test).
        (new \ReflectionProperty(HubClient::class, 'httpClient'))->setValue($client, $httpClient);

        ($client->scheduled[1]['callback'])();

        $client->stopHeartbeatLoop();
        $this->assertSame(
            [1],
            $client->canceled,
            'a one-shot that already fired must not be cancelled again'
        );
    }

    /**
     * @return array{0: RecordingTimerHubClient, 1: HttpClientInterface&MockObject}
     */
    private function enrolledRecordingClient(): array
    {
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('post')->willReturn(new HttpResponse(200, [], []));

        $client = new RecordingTimerHubClient(
            new Ed25519KeyManager($this->keyPath),
            $httpClient,
            new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]),
            $this->tmpDir,
            '0.11.0',
            null,
            '',
            null,
            518400,
            new RelayStateStore($this->tmpDir),
        );
        $client->storeEnrollment(
            'jwt-token',
            'https://hub.example.com/.well-known/jwks.json',
            'server-uuid',
            'https://hub.example.com'
        );

        return [$client, $httpClient];
    }

    public function test_heartbeat_state_declares_its_refresh_cadence_for_the_staleness_gate(): void
    {
        $stateStore = new RelayStateStore($this->tmpDir);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('post')->willReturn(new HttpResponse(200, [], []));

        $client = new HubClient(
            new Ed25519KeyManager($this->keyPath),
            $httpClient,
            new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]),
            $this->tmpDir,
            '0.11.0',
            null,
            '',
            null,
            518400,
            $stateStore,
        );
        $client->storeEnrollment(
            'jwt-token',
            'https://hub.example.com/.well-known/jwks.json',
            'server-uuid',
            'https://hub.example.com',
        );

        $this->invokeHeartbeatTick($client);

        $state = $stateStore->readHeartbeatState();
        $this->assertSame(180, $state['staleAfterSeconds'], '3x the 60s heartbeat cadence');
        $this->assertFalse(
            RelayStateStore::isStateStale($state),
            'a snapshot the fork just wrote is not stale'
        );
    }

    /**
     * @param array<int, array{0: string, 1: string}> $records
     * @return array{0: HubClient, 1: StructuredLogger}
     */
    private function clientWithCapturingLogger(array &$records): array
    {
        $logger = $this->createMock(StructuredLogger::class);
        $logger->method('warning')->willReturnCallback(
            static function (string|\Stringable $message) use (&$records): void {
                $records[] = ['warning', (string) $message];
            }
        );
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('post')->willReturn(new HttpResponse(200, [], [
            'claimCode' => 'ABCD-1234',
            'expiresIn' => 600,
            'claimId' => 'claim-uuid-123',
            'hubBaseUrl' => 'https://hub.example.com',
        ]));

        return [new HubClient(new Ed25519KeyManager($this->keyPath), $httpClient, $logger, $this->tmpDir), $logger];
    }

    public function test_initiatePairing_refuses_cleartext_non_loopback_hub(): void
    {
        $records = [];
        [$client] = $this->clientWithCapturingLogger($records);

        // Behavior change (phlix-server-devices-012): cleartext pairing to a
        // non-loopback hub now FAILS instead of warning — the exchange carries
        // our public key and later defines the trust anchor.
        try {
            $client->initiatePairing('http://hub.example.com', 'Test Server');
            $this->fail('Expected cleartext non-loopback pairing to be refused');
        } catch (HubClientException $e) {
            $this->assertStringContainsString('cleartext', $e->getMessage());
            $this->assertSame('CLEARTEXT_PAIRING_REFUSED', $e->getErrorCode());
        }

        $warnings = array_filter($records, static fn(array $r): bool => $r[0] === 'warning');
        $this->assertCount(0, $warnings);
    }

    public function test_initiatePairing_cleartext_opt_out_warns_and_proceeds(): void
    {
        $records = [];
        [$client] = $this->clientWithCapturingLogger($records);

        putenv('PHLIX_HUB_PAIRING_REQUIRE_TLS=0');
        try {
            $result = $client->initiatePairing('http://hub.example.com', 'Test Server');
        } finally {
            putenv('PHLIX_HUB_PAIRING_REQUIRE_TLS');
        }

        $this->assertSame('ABCD-1234', $result->claimCode);
        $warnings = array_filter(
            $records,
            static fn(array $r): bool => $r[0] === 'warning' && str_contains($r[1], 'cleartext')
        );
        $this->assertCount(1, $warnings);
    }

    public function test_initiatePairing_refuses_off_origin_hub_base_url(): void
    {
        $keyManager = new Ed25519KeyManager($this->keyPath);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $logger = new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]);

        // The claim reply's hubBaseUrl is persisted-and-used (heartbeat/renew
        // target); a foreign host would redirect enrollment traffic off the
        // origin the operator dialed.
        $httpClient->method('post')->willReturn(new HttpResponse(200, [], [
            'claimCode' => 'ABCD-1234',
            'expiresIn' => 600,
            'claimId' => 'claim-uuid-123',
            'hubBaseUrl' => 'https://evil.example.com',
        ]));

        $client = new HubClient($keyManager, $httpClient, $logger, $this->tmpDir);

        try {
            $client->initiatePairing('https://hub.example.com', 'Test Server');
            $this->fail('Expected off-origin hubBaseUrl to be refused');
        } catch (HubClientException $e) {
            $this->assertStringContainsString('off the pairing origin', $e->getMessage());
            $this->assertSame('HUB_ORIGIN_MISMATCH', $e->getErrorCode());
        }
    }

    public function test_initiatePairing_accepts_same_host_different_port_base_url(): void
    {
        $keyManager = new Ed25519KeyManager($this->keyPath);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $logger = new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]);

        // Control: the pin compares hosts only, so reverse-proxied hubs that
        // advertise another port keep working.
        $httpClient->method('post')->willReturn(new HttpResponse(200, [], [
            'claimCode' => 'ABCD-1234',
            'expiresIn' => 600,
            'claimId' => 'claim-uuid-123',
            'hubBaseUrl' => 'https://hub.example.com:8443',
        ]));

        $client = new HubClient($keyManager, $httpClient, $logger, $this->tmpDir);
        $result = $client->initiatePairing('https://hub.example.com', 'Test Server');

        $this->assertSame('ABCD-1234', $result->claimCode);
    }

    public function test_initiatePairing_does_not_warn_for_https_or_loopback_hub(): void
    {
        $records = [];
        [$client] = $this->clientWithCapturingLogger($records);
        $client->initiatePairing('https://hub.example.com', 'Test Server');

        // Loopback leg gets its own client: the reply below omits hubBaseUrl,
        // so the dialed-URL fallback keeps the origin pin satisfied.
        $loopbackLogger = $this->createMock(StructuredLogger::class);
        $loopbackLogger->method('warning')->willReturnCallback(
            static function (string|\Stringable $message) use (&$records): void {
                $records[] = ['warning', (string) $message];
            }
        );
        $loopbackHttp = $this->createMock(HttpClientInterface::class);
        $loopbackHttp->method('post')->willReturn(new HttpResponse(200, [], [
            'claimCode' => 'ABCD-1234',
            'expiresIn' => 600,
            'claimId' => 'claim-uuid-123',
        ]));
        $loopbackClient = new HubClient(
            new Ed25519KeyManager($this->keyPath),
            $loopbackHttp,
            $loopbackLogger,
            $this->tmpDir
        );
        $loopbackClient->initiatePairing('http://127.0.0.1:8080', 'Test Server');

        $warnings = array_filter($records, static fn(array $r): bool => $r[0] === 'warning');
        $this->assertCount(0, $warnings);
    }

    public function test_storeEnrollment_refuses_off_origin_jwks_and_never_persists(): void
    {
        $keyManager = new Ed25519KeyManager($this->keyPath);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $logger = new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]);
        $validator = new PersistCountingJwtValidator();

        // Never-persist boundary: the hub-complete admin route and CLI script
        // can hand us raw values that never passed through pollClaimStatus.
        $client = new HubClient($keyManager, $httpClient, $logger, $this->tmpDir, jwtValidator: $validator);

        try {
            $client->storeEnrollment(
                'eyJ.enrollment.jwt',
                'https://evil.example.com/.well-known/jwks.json',
                'server-uuid',
                'https://hub.example.com',
            );
            $this->fail('Expected off-origin hub_jwks_url to be refused at the persist boundary');
        } catch (HubClientException $e) {
            $this->assertSame('HUB_ORIGIN_MISMATCH', $e->getErrorCode());
        }

        $this->assertFileDoesNotExist($this->tmpDir . '/hub-enrollment.json');
        $this->assertSame(0, $validator->invalidations);
    }

    public function test_storeEnrollment_refuses_malformed_server_id_and_never_persists(): void
    {
        $keyManager = new Ed25519KeyManager($this->keyPath);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $logger = new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]);

        $client = new HubClient($keyManager, $httpClient, $logger, $this->tmpDir);

        try {
            $client->storeEnrollment(
                'eyJ.enrollment.jwt',
                'https://hub.example.com/.well-known/jwks.json',
                '../evil',
                'https://hub.example.com',
            );
            $this->fail('Expected malformed server_id to be rejected at the persist boundary');
        } catch (HubClientException $e) {
            $this->assertStringContainsString('Invalid server ID', $e->getMessage());
            $this->assertSame('INVALID_SERVER_ID', $e->getErrorCode());
        }

        $this->assertFileDoesNotExist($this->tmpDir . '/hub-enrollment.json');
    }

    public function test_storeEnrollment_persists_same_origin_triple_and_invalidates_jwks(): void
    {
        $keyManager = new Ed25519KeyManager($this->keyPath);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $logger = new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]);
        $validator = new PersistCountingJwtValidator();

        $client = new HubClient($keyManager, $httpClient, $logger, $this->tmpDir, jwtValidator: $validator);
        $client->storeEnrollment(
            'eyJ.enrollment.jwt',
            'https://hub.example.com/.well-known/jwks.json',
            'server-uuid_456-abc',
            'https://hub.example.com',
        );

        $this->assertFileExists($this->tmpDir . '/hub-enrollment.json');
        // devices-013 deferred this wiring leg to devices-014: a fresh
        // enrollment must invalidate cached hub keys exactly once.
        $this->assertSame(1, $validator->invalidations);
    }

    public function test_storeEnrollment_survives_validator_refusal_best_effort(): void
    {
        $keyManager = new Ed25519KeyManager($this->keyPath);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $records = [];
        $logger = $this->createMock(StructuredLogger::class);
        $logger->method('warning')->willReturnCallback(
            static function (string|\Stringable $message) use (&$records): void {
                $records[] = (string) $message;
            }
        );
        $validator = new PersistCountingJwtValidator();
        $validator->throws = true;

        $client = new HubClient($keyManager, $httpClient, $logger, $this->tmpDir, jwtValidator: $validator);
        $client->storeEnrollment(
            'eyJ.enrollment.jwt',
            'https://hub.example.com/.well-known/jwks.json',
            'server-uuid',
            'https://hub.example.com',
        );

        // A JWKS hiccup must never undo a successfully persisted enrollment.
        $this->assertFileExists($this->tmpDir . '/hub-enrollment.json');
        $this->assertCount(
            1,
            array_filter($records, static fn(string $m): bool => str_contains($m, 'JWKS invalidation'))
        );
    }

    public function test_storeEnrollment_without_validator_seam_stays_inert(): void
    {
        $keyManager = new Ed25519KeyManager($this->keyPath);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $logger = new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]);

        $client = new HubClient($keyManager, $httpClient, $logger, $this->tmpDir);
        $client->storeEnrollment(
            'eyJ.enrollment.jwt',
            'https://hub.example.com/.well-known/jwks.json',
            'server-uuid',
            'https://hub.example.com',
        );

        $this->assertFileExists($this->tmpDir . '/hub-enrollment.json');
    }

    public function test_sendHeartbeat_refuses_invalid_server_id_on_disk(): void
    {
        $keyManager = new Ed25519KeyManager($this->keyPath);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->expects($this->never())->method('post');
        $logger = new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]);

        // Enrollment files predate the persist-gate (or can be edited); the
        // heartbeat dialer must re-check before path interpolation.
        file_put_contents($this->tmpDir . '/hub-enrollment.json', json_encode([
            'enrollment_jwt' => 'eyJ.enrollment.jwt',
            'hub_jwks_url' => 'https://hub.example.com/.well-known/jwks.json',
            'server_id' => '../evil',
            'hub_base_url' => 'https://hub.example.com',
            'enrolled_at' => time(),
        ]));

        $client = new HubClient($keyManager, $httpClient, $logger, $this->tmpDir);
        $result = $client->sendHeartbeat();

        $this->assertFalse($result->ok);
        $this->assertSame('INVALID_SERVER_ID', $result->errorCode);
    }

    public function test_reEnrollIfNeeded_refuses_invalid_server_id_on_disk(): void
    {
        $keyManager = new Ed25519KeyManager($this->keyPath);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->expects($this->never())->method('post');
        $records = [];
        $logger = $this->createMock(StructuredLogger::class);
        $logger->method('warning')->willReturnCallback(
            static function (string|\Stringable $message) use (&$records): void {
                $records[] = (string) $message;
            }
        );

        // Age inside the renewal window so the guard is the deciding gate.
        file_put_contents($this->tmpDir . '/hub-enrollment.json', json_encode([
            'enrollment_jwt' => 'eyJ.enrollment.jwt',
            'hub_jwks_url' => 'https://hub.example.com/.well-known/jwks.json',
            'server_id' => '../evil',
            'hub_base_url' => 'https://hub.example.com',
            'enrolled_at' => time() - 561600, // 6.5 days: inside the renewal window
        ]));

        $client = new HubClient($keyManager, $httpClient, $logger, $this->tmpDir);
        $renewed = $client->reEnrollIfNeeded();

        $this->assertFalse($renewed);
        $this->assertCount(
            1,
            array_filter($records, static fn(string $m): bool => str_contains($m, 'invalid server_id'))
        );
    }
}

/**
 * HubClient test double that records what {@see HubClient::startHeartbeatLoop()}
 * schedules instead of arming real Workerman timers (which throw outside a
 * running Workerman environment, i.e. everywhere in PHPUnit).
 */
final class RecordingTimerHubClient extends HubClient
{
    /** @var list<array{interval: float|int, callback: callable, persistent: bool}> */
    public array $scheduled = [];

    /** @var list<int> Timer ids passed to the cancel seam, in cancel order. */
    public array $canceled = [];

    #[\Override]
    protected function scheduleTimer(float|int $interval, callable $callback, bool $persistent): int
    {
        $this->scheduled[] = [
            'interval' => $interval,
            'callback' => $callback,
            'persistent' => $persistent,
        ];

        return count($this->scheduled);
    }

    #[\Override]
    protected function cancelTimer(int $timerId): void
    {
        $this->canceled[] = $timerId;
    }
}

/**
 * HubJwtValidator test double for the enrollment-persist seam
 * (phlix-server-devices-012/-013): counts refreshJwks() calls and can simulate
 * an unreliable JWKS backend to pin the best-effort contract.
 */
final class PersistCountingJwtValidator implements HubJwtValidatorInterface
{
    public int $invalidations = 0;

    public bool $throws = false;

    #[\Override]
    public function validate(string $jwt): ?HubUserClaims
    {
        return null;
    }

    #[\Override]
    public function refreshJwks(): void
    {
        if ($this->throws) {
            throw new \RuntimeException('simulated JWKS refresh failure');
        }

        $this->invalidations++;
    }
}
