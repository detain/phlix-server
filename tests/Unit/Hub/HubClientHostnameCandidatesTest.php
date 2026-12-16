<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Hub;

use PHPUnit\Framework\TestCase;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Hub\Ed25519KeyManager;
use Phlix\Hub\HttpClientInterface;
use Phlix\Hub\HttpResponse;
use Phlix\Hub\HubClient;
use Phlix\Network\PortForwardService;

/**
 * S-server-devices-15 (phlix-server-devices-006): heartbeats fire every 60s and
 * each one used to recompute the hostname-candidate list — re-running the STUN
 * port-probe chain via PortForwardService on EVERY beat. The list is now
 * memoized with a TTL far above the heartbeat interval; these pins prove the
 * within-TTL coalescing and the after-TTL recompute.
 */
final class HubClientHostnameCandidatesTest extends TestCase
{
    private string $tmpDir;
    private string $keyPath;

    #[\Override]
    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/phlix-hub-candidates-test-' . uniqid();
        mkdir($this->tmpDir, 0755, true);
        $this->keyPath = $this->tmpDir . '/key.pem';
    }

    #[\Override]
    protected function tearDown(): void
    {
        if (is_dir($this->tmpDir)) {
            foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->tmpDir);
        }
    }

    /**
     * @return array{HubClient, PortForwardService&\PHPUnit\Framework\MockObject\MockObject}
     */
    private function enrolledClientWithPortForwardService(): array
    {
        $keyManager = new Ed25519KeyManager($this->keyPath);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('post')->willReturn(new HttpResponse(200, [], []));
        $portForward = $this->createMock(PortForwardService::class);

        $client = new HubClient(
            $keyManager,
            $httpClient,
            new StructuredLogger('hub', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]),
            $this->tmpDir,
            '0.11.0',
            $portForward,
        );
        $client->storeEnrollment(
            'jwt-token',
            'https://hub.example.com/.well-known/jwks.json',
            'server-uuid',
            'https://hub.example.com',
        );

        return [$client, $portForward];
    }

    private function invokeHeartbeatTick(HubClient $client): void
    {
        $method = new \ReflectionMethod($client, 'performHeartbeatTick');
        $method->invoke($client);
    }

    public function test_two_beats_within_ttl_compute_candidates_once(): void
    {
        [$client, $portForward] = $this->enrolledClientWithPortForwardService();

        $portForward
            ->expects($this->exactly(1))
            ->method('discoverHostnameCandidates')
            ->willReturn([['type' => 'lan', 'url' => 'http://10.0.0.5:32400']]);

        $this->invokeHeartbeatTick($client);
        $this->invokeHeartbeatTick($client);
    }

    public function test_candidates_recomputed_after_ttl_expiry(): void
    {
        [$client, $portForward] = $this->enrolledClientWithPortForwardService();

        $portForward
            ->expects($this->exactly(2))
            ->method('discoverHostnameCandidates')
            ->willReturn([['type' => 'lan', 'url' => 'http://10.0.0.5:32400']]);

        $this->invokeHeartbeatTick($client);

        // Age the memo past its TTL via the monotonic stamp (no sleeps).
        $property = new \ReflectionProperty($client, 'hostnameCandidatesMemoAt');
        $property->setAccessible(true);
        $property->setValue($client, (hrtime(true) / 1e9) - 301.0);

        $this->invokeHeartbeatTick($client);
    }
}
