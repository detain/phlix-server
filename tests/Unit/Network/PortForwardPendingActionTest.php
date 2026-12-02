<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Network;

use PHPUnit\Framework\TestCase;
use Phlix\Network\NatPmpClient;
use Phlix\Network\PortForwardService;
use Phlix\Network\StunClient;
use Phlix\Network\UpnpIgdClient;
use Psr\Log\NullLogger;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * S-server-devices-15 (phlix-server-devices-006): the admin port-forward chain
 * (STUN probe + UPnP/NAT-PMP mapping) must never run on an HTTP worker. The
 * endpoints queue a pending action into the persisted state; the §4f-bis
 * maintenance worker drains it. These tests pin the queue semantics and prove
 * queuing touches ZERO network.
 */
class PortForwardPendingActionTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/phlix-pf-test-' . uniqid();
        mkdir($this->tmpDir, 0755, true);
    }

    protected function tearDown(): void
    {
        // S457 sweep idiom (same as PortForwardServiceTest): the service mints a
        // config/ subtree; a bare rmdir records "Directory not empty" warnings.
        $walker = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->tmpDir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($walker as $entry) {
            $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }

        if (is_dir($this->tmpDir)) {
            @rmdir($this->tmpDir);
        }
    }

    /** @return array<string, mixed>|null */
    private function readState(): ?array
    {
        $file = $this->tmpDir . '/config/port-forward.json';
        if (!file_exists($file)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true);
        return is_array($data) ? $data : null;
    }

    /**
     * Queuing must be a pure state write — no gateway discovery, no STUN,
     * no mapping calls, nothing blocking on the request worker.
     */
    private function networkRefusingDoubles(): array
    {
        $upnp = $this->createMock(UpnpIgdClient::class);
        $stun = $this->createMock(StunClient::class);
        $natpmp = $this->createMock(NatPmpClient::class);

        $upnp->expects($this->never())->method('discoverGateway');
        $upnp->expects($this->never())->method('getExternalIp');
        $upnp->expects($this->never())->method('addPortMapping');
        $upnp->expects($this->never())->method('removePortMapping');
        $stun->expects($this->never())->method('getPublicIp');
        $stun->expects($this->never())->method('testPortAccessibility');
        $natpmp->expects($this->never())->method('discoverGateway');
        $natpmp->expects($this->never())->method('addPortMapping');
        $natpmp->expects($this->never())->method('removePortMapping');

        return [$upnp, $stun, $natpmp];
    }

    public function testRequestEnableQueuesWithoutTouchingNetwork(): void
    {
        [$upnp, $stun, $natpmp] = $this->networkRefusingDoubles();
        $service = new PortForwardService($upnp, $stun, $natpmp, new NullLogger(), 32400, true, $this->tmpDir);

        $this->assertTrue($service->requestEnable());

        $state = $this->readState();
        $this->assertIsArray($state);
        $this->assertSame(PortForwardService::PENDING_ENABLE, $state['pending_action']);
        $this->assertIsInt($state['pending_action_at']);
    }

    public function testRequestDisableQueuesWithoutTouchingNetwork(): void
    {
        [$upnp, $stun, $natpmp] = $this->networkRefusingDoubles();
        $service = new PortForwardService($upnp, $stun, $natpmp, new NullLogger(), 32400, true, $this->tmpDir);

        $this->assertTrue($service->requestDisable());

        $state = $this->readState();
        $this->assertIsArray($state);
        $this->assertSame(PortForwardService::PENDING_DISABLE, $state['pending_action']);
    }

    public function testOperatorActionOverwritesAnyPendingAction(): void
    {
        [$upnp, $stun, $natpmp] = $this->networkRefusingDoubles();
        $service = new PortForwardService($upnp, $stun, $natpmp, new NullLogger(), 32400, true, $this->tmpDir);

        // coalescing law: last operator intent wins, candidates subsumed.
        $this->assertTrue($service->requestCandidateRefresh());
        $this->assertTrue($service->requestEnable());
        $this->assertTrue($service->requestDisable());

        $state = $this->readState();
        $this->assertIsArray($state);
        $this->assertSame(PortForwardService::PENDING_DISABLE, $state['pending_action']);
    }

    public function testCandidateRefreshNeverDowngradesQueuedOperatorAction(): void
    {
        [$upnp, $stun, $natpmp] = $this->networkRefusingDoubles();
        $service = new PortForwardService($upnp, $stun, $natpmp, new NullLogger(), 32400, true, $this->tmpDir);

        $this->assertTrue($service->requestEnable());
        // Subsumed: returns true, writes NOTHING (no timestamp churn either).
        $before = $this->readState();
        $this->assertTrue($service->requestCandidateRefresh());
        $after = $this->readState();

        $this->assertIsArray($before);
        $this->assertIsArray($after);
        $this->assertSame(PortForwardService::PENDING_ENABLE, $after['pending_action']);
        $this->assertSame($before['pending_action_at'], $after['pending_action_at']);
    }

    public function testRepeatedCandidateRefreshesCoalesce(): void
    {
        [$upnp, $stun, $natpmp] = $this->networkRefusingDoubles();
        $service = new PortForwardService($upnp, $stun, $natpmp, new NullLogger(), 32400, true, $this->tmpDir);

        $this->assertTrue($service->requestCandidateRefresh());
        $this->assertTrue($service->requestCandidateRefresh());

        $state = $this->readState();
        $this->assertIsArray($state);
        $this->assertSame(PortForwardService::PENDING_CANDIDATES, $state['pending_action']);
    }

    public function testRunPendingActionReturnsNullWhenNothingQueued(): void
    {
        [$upnp, $stun, $natpmp] = $this->networkRefusingDoubles();
        $service = new PortForwardService($upnp, $stun, $natpmp, new NullLogger(), 32400, true, $this->tmpDir);

        $this->assertNull($service->runPendingAction());
        // And still null on a second drain — never a hot loop.
        $this->assertNull($service->runPendingAction());
    }

    public function testRunPendingActionEnableRunsChainAndClearsQueueAtMostOnce(): void
    {
        $upnp = $this->createMock(UpnpIgdClient::class);
        $stun = $this->createMock(StunClient::class);
        $natpmp = $this->createMock(NatPmpClient::class);

        $upnp->method('discoverGateway')->willReturn('http://192.168.1.1:1900/gateway.xml');
        $upnp->method('getExternalIp')->willReturn('203.0.113.7');
        $upnp->method('addPortMapping')->willReturn(true);
        $stun->method('getPublicIp')->willReturn(null);

        $service = new PortForwardService($upnp, $stun, $natpmp, new NullLogger(), 32400, true, $this->tmpDir);
        $this->assertTrue($service->requestEnable());

        $drained = $service->runPendingAction();
        if (is_array($drained) && $drained['method'] === 'no-local-ip') {
            // Same venue marker as PortForwardServiceTest: no local IP in a
            // network-isolated container, chain stopped before the UPnP leg.
            $this->markTestSkipped('autoConfigure() could not determine a local IP here; CI runs it for real.');
        }

        $this->assertIsArray($drained);
        $this->assertSame(PortForwardService::PENDING_ENABLE, $drained['action']);
        $this->assertTrue($drained['success']);
        $this->assertSame('upnp', $drained['method']);

        // At-most-once: queue cleared BEFORE execution, so a second drain is idle.
        $state = $this->readState();
        $this->assertIsArray($state);
        $this->assertNull($state['pending_action']);
        $this->assertTrue($state['enabled']);
        $this->assertSame($drained['candidates'], count($state['hostname_candidates']));
        $this->assertNotEmpty($state['hostname_candidates']);

        $this->assertNull($service->runPendingAction());
    }

    public function testRunPendingActionCandidatesRefreshesSnapshotOnly(): void
    {
        $upnp = $this->createMock(UpnpIgdClient::class);
        $stun = $this->createMock(StunClient::class);
        $natpmp = $this->createMock(NatPmpClient::class);
        // The candidate chain is read-only discovery; allow the real legs but
        // no mapping mutations:
        $upnp->expects($this->never())->method('addPortMapping');
        $stun->method('getPublicIp')->willReturn(null);

        $service = new PortForwardService($upnp, $stun, $natpmp, new NullLogger(), 32400, true, $this->tmpDir);
        $this->assertTrue($service->requestCandidateRefresh());

        $drained = $service->runPendingAction();

        $this->assertIsArray($drained);
        $this->assertSame(PortForwardService::PENDING_CANDIDATES, $drained['action']);
        $this->assertNull($drained['success']);
        $this->assertNull($drained['method']);
        $this->assertIsInt($drained['candidates']);

        $state = $this->readState();
        $this->assertIsArray($state);
        $this->assertNull($state['pending_action']);
        $this->assertIsArray($state['hostname_candidates']);
        $this->assertIsInt($state['hostname_candidates_at']);
        // 'enable'/'disable' outcome keys must not leak into a candidates drain.
        $this->assertArrayNotHasKey('enabled', $state);
    }

    public function testRunPendingActionDisableTearsDownAndClearsQueue(): void
    {
        $upnp = $this->createMock(UpnpIgdClient::class);
        $stun = $this->createMock(StunClient::class);
        $natpmp = $this->createMock(NatPmpClient::class);

        $upnp->method('discoverGateway')->willReturn('http://192.168.1.1:1900/gateway.xml');
        $upnp->expects($this->once())->method('removePortMapping')->willReturn(true);
        $natpmp->expects($this->once())->method('removePortMapping');

        // Same venue seam as NatPmpMaintenanceWorkerTest: pin the default-gateway
        // discovery so disable() does not read the host routing table.
        $service = new class (
            $upnp,
            $stun,
            $natpmp,
            new NullLogger(),
            32400,
            true,
            $this->tmpDir
        ) extends PortForwardService {
            /** Covariant narrowing: this seam always pins a concrete gateway. */
            protected function discoverDefaultGateway(): string
            {
                return '192.168.1.1';
            }
        };

        $this->assertTrue($service->requestDisable());
        $drained = $service->runPendingAction();

        $this->assertIsArray($drained);
        $this->assertSame(PortForwardService::PENDING_DISABLE, $drained['action']);
        $this->assertTrue($drained['success']);

        $state = $this->readState();
        $this->assertIsArray($state);
        $this->assertNull($state['pending_action']);
        $this->assertFalse($state['enabled']);
        $this->assertNull($state['gateway_ip']);
    }

    public function testReadPersistedCandidatesReturnsNullBeforeAnyState(): void
    {
        [$upnp, $stun, $natpmp] = $this->networkRefusingDoubles();
        $service = new PortForwardService($upnp, $stun, $natpmp, new NullLogger(), 32400, true, $this->tmpDir);

        // Absent file → null (endpoint renders empty list).
        $this->assertNull($service->readPersistedCandidates());
    }

    public function testReadPersistedCandidatesFiltersJunkEntries(): void
    {
        [$upnp, $stun, $natpmp] = $this->networkRefusingDoubles();
        $service = new PortForwardService($upnp, $stun, $natpmp, new NullLogger(), 32400, true, $this->tmpDir);

        // Seed a snapshot with one junk entry; only well-formed pairs survive.
        mkdir($this->tmpDir . '/config', 0755, true);
        file_put_contents(
            $this->tmpDir . '/config/port-forward.json',
            json_encode([
                'hostname_candidates' => [
                    ['type' => 'public', 'url' => 'http://203.0.113.9:32400'],
                    ['type' => 42, 'url' => 'http://bad.example'],
                    ['url' => 'http://no-type.example'],
                    'not-an-array-entry',
                ],
                'hostname_candidates_at' => time(),
            ])
        );

        $candidates = $service->readPersistedCandidates();
        $this->assertIsArray($candidates);
        $this->assertCount(1, $candidates);
        $this->assertSame('public', $candidates[0]['type']);
        $this->assertSame('http://203.0.113.9:32400', $candidates[0]['url']);
    }
}
