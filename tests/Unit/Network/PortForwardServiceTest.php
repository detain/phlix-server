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

class PortForwardServiceTest extends TestCase
{
    private string $tmpDir;

    #[\Override]
    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/phlix-pf-test-' . uniqid();
        mkdir($this->tmpDir, 0755, true);
    }

    #[\Override]
    protected function tearDown(): void
    {
        // S457: the service may leave the config/ subdirectory (or other
        // artifacts) behind; a bare rmdir then records a "Directory not empty"
        // warning under paraunit. Sweep the tree we minted in setUp.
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

    /**
     * `autoConfigure()` short-circuits before the STUN leg when it cannot work
     * out a local IP, so in that environment there is nothing for the STUN
     * assertions to observe.
     *
     * The prerequisite is real and pre-existing: `getLocalIpAddress()` accepts
     * only a NON-private, non-reserved interface address, then falls back to
     * `fsockopen('8.8.8.8', 53)`. A GitHub runner has private interfaces but open
     * outbound, so the fallback succeeds and CI reaches the branch (the four
     * pre-existing autoConfigure tests in this file prove that — they assert
     * post-STUN outcomes and are green in CI). A network-isolated container
     * satisfies neither, and there measured 6 of the tests in this file — 4 of
     * them pre-existing — fail with `method => 'no-local-ip'`.
     *
     * Skipping on exactly that marker is narrow enough that it cannot mask a
     * real failure: it is the method's own name for "I stopped before the code
     * under test", and every assertion still runs wherever the branch is
     * reached. It is a `markTestSkipped`, i.e. counted and printed, not a
     * silent `return`.
     *
     * @param array{success: bool, public_endpoint: string|null, method: string|null, external_ip: string|null} $result
     */
    private function skipIfNoLocalIp(array $result): void
    {
        if ($result['method'] === 'no-local-ip') {
            $this->markTestSkipped(
                'autoConfigure() could not determine a local IP in this environment, so it never '
                . 'reached the STUN leg under test (no routable interface address and no reachable '
                . '8.8.8.8:53). This runs for real in CI.'
            );
        }
    }

    public function testAutoConfigureReturnsFailedWhenDisabled(): void
    {
        $upnp = $this->createMock(UpnpIgdClient::class);
        $stun = $this->createMock(StunClient::class);
        $natpmp = $this->createMock(NatPmpClient::class);

        $service = new PortForwardService($upnp, $stun, $natpmp, new NullLogger(), 32400, false, $this->tmpDir);
        $result = $service->autoConfigure();

        $this->assertFalse($result['success']);
        $this->assertNull($result['public_endpoint']);
        $this->assertEquals('disabled', $result['method']);
    }

    public function testAutoConfigureReturnsFailedWithMockedClients(): void
    {
        $upnp = $this->createMock(UpnpIgdClient::class);
        $stun = $this->createMock(StunClient::class);
        $natpmp = $this->createMock(NatPmpClient::class);

        $upnp->method('discoverGateway')->willReturn(null);
        $stun->method('getPublicIp')->willReturn(null);

        $service = new PortForwardService($upnp, $stun, $natpmp, new NullLogger(), 32400, true, $this->tmpDir);
        $result = $service->autoConfigure();

        $this->assertFalse($result['success']);
        $this->assertEquals('failed', $result['method']);
    }

    public function testAutoConfigureSucceedsWithUpnpWhenPortAlreadyOpen(): void
    {
        $upnp = $this->createMock(UpnpIgdClient::class);
        $stun = $this->createMock(StunClient::class);
        $natpmp = $this->createMock(NatPmpClient::class);

        $upnp->method('discoverGateway')->willReturn('http://192.168.1.1:1900/gateway.xml');
        $upnp->method('getExternalIp')->willReturn('203.0.113.42');
        $upnp->method('addPortMapping')->willReturn(true);

        $stun->method('getPublicIp')->willReturn('203.0.113.42');
        $stun->method('testPortAccessibility')->willReturn(true);

        $service = new PortForwardService($upnp, $stun, $natpmp, new NullLogger(), 32400, true, $this->tmpDir);
        $result = $service->autoConfigure();

        $this->assertTrue($result['success']);
        $this->assertEquals('upnp', $result['method']);
        $this->assertEquals('203.0.113.42', $result['external_ip']);
        $this->assertNotNull($result['public_endpoint']);
    }

    // ---------------------------------------------------------------------
    // S169 — the `stun-already-open` shortcut, both ways.
    //
    // These two tests are the reason the STUN mocks in this file are no longer
    // all `willReturn(true)`. `testPortAccessibility()` could not return false
    // on its production path, and the only two doubles of it hard-coded `true`
    // — so the mock and the bug agreed and nothing here could notice that a
    // user behind a NAT with a CLOSED port was being told remote access works.
    // ---------------------------------------------------------------------

    public function testAutoConfigureDoesNotClaimStunOpenWhenThePortIsClosed(): void
    {
        $upnp = $this->createMock(UpnpIgdClient::class);
        $stun = $this->createMock(StunClient::class);
        $natpmp = $this->createMock(NatPmpClient::class);

        $upnp->method('discoverGateway')->willReturn(null);
        $natpmp->method('discoverGateway')->willReturn(null);
        $stun->method('getPublicIp')->willReturn('198.51.100.42');
        // A genuinely closed / unforwarded port. Before S169 this value was
        // unreachable in production: both arms of the coroutine path returned true.
        $stun->method('testPortAccessibility')->willReturn(false);

        $service = new PortForwardService($upnp, $stun, $natpmp, new NullLogger(), 32400, true, $this->tmpDir);
        $result = $service->autoConfigure();
        $this->skipIfNoLocalIp($result);

        $this->assertFalse($result['success'], 'a closed port must not be reported as configured');
        $this->assertSame('failed', $result['method'], 'must fall through to the manual-instructions path');
        $this->assertNull($result['public_endpoint']);

        // Nothing may have been persisted as "already open", because a later
        // getStatus() would then advertise remote access that does not work.
        $status = $service->getStatus();
        $this->assertFalse($status['enabled']);
        $this->assertNotSame('stun-already-open', $status['method']);
    }

    public function testAutoConfigurePersistsStunAlreadyOpenOnlyWhenThePortIsOpen(): void
    {
        $upnp = $this->createMock(UpnpIgdClient::class);
        $stun = $this->createMock(StunClient::class);
        $natpmp = $this->createMock(NatPmpClient::class);

        $upnp->method('discoverGateway')->willReturn(null);
        $natpmp->method('discoverGateway')->willReturn(null);
        $stun->method('getPublicIp')->willReturn('198.51.100.42');
        $stun->method('testPortAccessibility')->willReturn(true);

        $service = new PortForwardService($upnp, $stun, $natpmp, new NullLogger(), 32400, true, $this->tmpDir);
        $result = $service->autoConfigure();
        $this->skipIfNoLocalIp($result);

        // The counterweight: the fix must not turn into "never claim open", or
        // the test above would pass for the wrong reason.
        $this->assertTrue($result['success']);
        $this->assertSame('stun-open', $result['method']);
        $this->assertSame('198.51.100.42:32400', $result['public_endpoint']);

        $status = $service->getStatus();
        $this->assertTrue($status['enabled']);
        $this->assertSame('stun-already-open', $status['method']);
    }

    public function testDiscoverHostnameCandidatesIncludesLanIp(): void
    {
        $upnp = $this->createMock(UpnpIgdClient::class);
        $stun = $this->createMock(StunClient::class);
        $natpmp = $this->createMock(NatPmpClient::class);

        $stun->method('getPublicIp')->willReturn(null);

        $service = new PortForwardService($upnp, $stun, $natpmp, new NullLogger(), 32400, true, $this->tmpDir);
        $candidates = $service->discoverHostnameCandidates();

        $this->assertNotEmpty($candidates);
    }

    public function testDiscoverHostnameCandidatesIncludesPublicIpWhenPortOpen(): void
    {
        $upnp = $this->createMock(UpnpIgdClient::class);
        $stun = $this->createMock(StunClient::class);
        $natpmp = $this->createMock(NatPmpClient::class);

        $stun->method('getPublicIp')->willReturn('198.51.100.42');
        $stun->method('testPortAccessibility')->willReturn(true);

        $service = new PortForwardService($upnp, $stun, $natpmp, new NullLogger(), 32400, true, $this->tmpDir);
        $candidates = $service->discoverHostnameCandidates();

        $publicCandidates = array_filter($candidates, fn($c) => $c['type'] === 'public');
        $this->assertNotEmpty($publicCandidates);
    }

    public function testDiscoverHostnameCandidatesOmitsPublicIpWhenPortClosed(): void
    {
        $upnp = $this->createMock(UpnpIgdClient::class);
        $stun = $this->createMock(StunClient::class);
        $natpmp = $this->createMock(NatPmpClient::class);

        $stun->method('getPublicIp')->willReturn('198.51.100.42');
        // S169 — a public IP is not a reachable URL. Advertising
        // http://198.51.100.42:32400 to clients when the port is closed hands
        // them an endpoint that cannot connect.
        $stun->method('testPortAccessibility')->willReturn(false);

        $service = new PortForwardService($upnp, $stun, $natpmp, new NullLogger(), 32400, true, $this->tmpDir);
        $candidates = $service->discoverHostnameCandidates();

        $publicCandidates = array_filter($candidates, fn($c) => $c['type'] === 'public');
        $this->assertEmpty($publicCandidates, 'a closed port must not be advertised as a public URL');
        // The LAN candidates are still there, so this is not passing because the
        // whole list came back empty.
        $this->assertNotEmpty($candidates);
    }

    public function testGetManualInstructionsReturnsValidStructure(): void
    {
        $upnp = $this->createMock(UpnpIgdClient::class);
        $stun = $this->createMock(StunClient::class);
        $natpmp = $this->createMock(NatPmpClient::class);

        $service = new PortForwardService($upnp, $stun, $natpmp, new NullLogger(), 32400, true, $this->tmpDir);
        $instructions = $service->getManualInstructions();

        $this->assertArrayHasKey('instructions', $instructions);
        $this->assertArrayHasKey('router_detection', $instructions);
        $this->assertArrayHasKey('external_port', $instructions);
        $this->assertArrayHasKey('internal_port', $instructions);
        $this->assertEquals(32400, $instructions['external_port']);
        $this->assertEquals(32400, $instructions['internal_port']);
    }

    public function testGetStatusReturnsDisabledWhenNoConfig(): void
    {
        $upnp = $this->createMock(UpnpIgdClient::class);
        $stun = $this->createMock(StunClient::class);
        $natpmp = $this->createMock(NatPmpClient::class);

        $service = new PortForwardService($upnp, $stun, $natpmp, new NullLogger(), 32400, true, $this->tmpDir);
        $status = $service->getStatus();

        $this->assertFalse($status['enabled']);
        $this->assertNull($status['method']);
        $this->assertNull($status['endpoint']);
    }

    public function testGetStatusReturnsStoredConfig(): void
    {
        $configFile = $this->tmpDir . '/config/port-forward.json';
        $configDir = dirname($configFile);
        if (!is_dir($configDir)) {
            mkdir($configDir, 0755, true);
        }
        file_put_contents($configFile, json_encode([
            'enabled' => true,
            'method' => 'upnp',
            'external_ip' => '203.0.113.42',
            'port' => 32400,
        ]));

        $upnp = $this->createMock(UpnpIgdClient::class);
        $stun = $this->createMock(StunClient::class);
        $natpmp = $this->createMock(NatPmpClient::class);

        $service = new PortForwardService($upnp, $stun, $natpmp, new NullLogger(), 32400, true, $this->tmpDir);
        $status = $service->getStatus();

        $this->assertTrue($status['enabled']);
        $this->assertEquals('upnp', $status['method']);
        $this->assertEquals('203.0.113.42', $status['external_ip']);
        $this->assertEquals('203.0.113.42:32400', $status['endpoint']);
    }

    public function testPersistConfigReportsWriteFailureAndLogsWarning(): void
    {
        // A regular FILE where the config/ directory must go: mkdir fails.
        file_put_contents($this->tmpDir . '/config', 'blocker');
        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        $logger->expects($this->atLeastOnce())->method('warning');

        $service = new PortForwardService(
            $this->createMock(UpnpIgdClient::class),
            $this->createMock(StunClient::class),
            $this->createMock(NatPmpClient::class),
            $logger,
            32400,
            true,
            $this->tmpDir
        );
        $m = new \ReflectionMethod($service, 'persistConfig');
        $this->assertFalse($m->invoke($service, ['enabled' => true]));
        @unlink($this->tmpDir . '/config');

        $this->assertTrue($m->invoke($service, ['enabled' => true]));
        $this->assertFileExists($this->tmpDir . '/config/port-forward.json');
    }

    public function testMergeStateReturnsPersistOutcomeAndNamesStaleRecord(): void
    {
        file_put_contents($this->tmpDir . '/config', 'blocker');
        $messages = [];
        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(function (string $m) use (&$messages): void {
            $messages[] = $m;
        });

        $service = new PortForwardService(
            $this->createMock(UpnpIgdClient::class),
            $this->createMock(StunClient::class),
            $this->createMock(NatPmpClient::class),
            $logger,
            32400,
            true,
            $this->tmpDir
        );

        $this->assertFalse($service->mergeState(['mapping_last_sssoe' => 1]));
        $this->assertContains('Port-forward state could not be persisted; the on-disk record is stale', $messages);

        @unlink($this->tmpDir . '/config');
        $this->assertTrue($service->mergeState(['mapping_last_sssoe' => 2]));
    }

    public function testDisableRemovesConfig(): void
    {
        $upnp = $this->createMock(UpnpIgdClient::class);
        $stun = $this->createMock(StunClient::class);
        $natpmp = $this->createMock(NatPmpClient::class);

        $upnp->method('discoverGateway')->willReturn(null);

        $service = new PortForwardService($upnp, $stun, $natpmp, new NullLogger(), 32400, true, $this->tmpDir);
        $result = $service->disable();

        $this->assertTrue($result);
        $status = $service->getStatus();
        $this->assertFalse($status['enabled']);
    }

    // ---------------------------------------------------------------------
    // `port-forward.port_forwarding.upnp_enabled` — CONSEQUENCE tests.
    //
    // The setting was shipped, resolvable and overlaid correctly, and still
    // inert: NetworkServicesProvider computed the value into a local it never
    // passed to any definition, and this class had no UPnP switch at all, so
    // UPnP discovery ran unconditionally. These assert the OBSERVABLE EFFECT
    // (was the UPnP client actually consulted?), not that a flag is stored.
    // ---------------------------------------------------------------------

    public function testUpnpDisabledSkipsUpnpDiscoveryEntirely(): void
    {
        $upnp = $this->createMock(UpnpIgdClient::class);
        $stun = $this->createMock(StunClient::class);
        $natpmp = $this->createMock(NatPmpClient::class);

        // THE assertion: with the setting off, the UPnP client must never be
        // consulted. Before the wiring this ran regardless of the setting.
        $upnp->expects($this->never())->method('discoverGateway');
        $stun->method('getPublicIp')->willReturn(null);

        $service = new PortForwardService(
            $upnp,
            $stun,
            $natpmp,
            new NullLogger(),
            32400,
            true,
            $this->tmpDir,
            false // upnpEnabled
        );

        $service->autoConfigure();
    }

    public function testUpnpDisabledStillFallsThroughToNatPmp(): void
    {
        $upnp = $this->createMock(UpnpIgdClient::class);
        $stun = $this->createMock(StunClient::class);
        $natpmp = $this->createMock(NatPmpClient::class);

        $upnp->expects($this->never())->method('discoverGateway');
        // Turning UPnP off must not disable forwarding wholesale — that is what
        // `auto` does. NAT-PMP is still attempted.
        $natpmp->expects($this->atLeastOnce())->method('discoverGateway');
        $stun->method('getPublicIp')->willReturn(null);

        $service = new PortForwardService(
            $upnp,
            $stun,
            $natpmp,
            new NullLogger(),
            32400,
            true,
            $this->tmpDir,
            false // upnpEnabled
        );

        $result = $service->autoConfigure();

        // Distinct from the `auto` off path, which short-circuits to 'disabled'.
        $this->assertNotSame('disabled', $result['method']);
    }

    public function testUpnpEnabledByDefaultStillDiscovers(): void
    {
        $upnp = $this->createMock(UpnpIgdClient::class);
        $stun = $this->createMock(StunClient::class);
        $natpmp = $this->createMock(NatPmpClient::class);

        // Guard against over-correcting the fix into "UPnP is always skipped":
        // the default must remain enabled.
        $upnp->expects($this->atLeastOnce())->method('discoverGateway')->willReturn(null);
        $stun->method('getPublicIp')->willReturn(null);

        $service = new PortForwardService($upnp, $stun, $natpmp, new NullLogger(), 32400, true, $this->tmpDir);

        $service->autoConfigure();
    }

    public function testDisableStillTearsDownUpnpMappingWhenSettingIsOff(): void
    {
        $upnp = $this->createMock(UpnpIgdClient::class);
        $stun = $this->createMock(StunClient::class);
        $natpmp = $this->createMock(NatPmpClient::class);

        // Teardown is deliberately NOT gated: a mapping created while UPnP was
        // enabled must still be removable after the setting is turned off,
        // otherwise it leaks on the router.
        $upnp->expects($this->atLeastOnce())->method('discoverGateway')->willReturn('192.168.1.1');
        $upnp->expects($this->once())->method('removePortMapping');

        $service = new PortForwardService(
            $upnp,
            $stun,
            $natpmp,
            new NullLogger(),
            32400,
            true,
            $this->tmpDir,
            false // upnpEnabled
        );

        $this->assertTrue($service->disable());
    }

    // ---------------------------------------------------------------------
    // RFC 6886 §3.3 renewal bookkeeping on the NAT-PMP leg.
    //
    // addPortMapping() now returns the GRANTED lifetime (reply bytes 12-15),
    // not just the port — because §3.3 (lines 664-666) lets the gateway
    // reduce the lease below what was requested, and §3.3 (lines 679-681)
    // makes the client renew "halfway to expiry time, like DHCP". These pin
    // what autoConfigure()/disable() persist around that deadline. The
    // renewal TIMER itself is deliberately absent: no resident worker owns
    // port-forward state yet (see the TODO(arch) block on the natpmp leg in
    // PortForwardService::autoConfigure()), so the half-life deadline is
    // recorded in config/port-forward.json for whichever owner decision
    // eventually arms it.
    // ---------------------------------------------------------------------

    public function testAutoConfigurePersistsGrantedLifetimeAndHalfLifeRenewalDeadline(): void
    {
        $upnp = $this->createMock(UpnpIgdClient::class);
        $stun = $this->createMock(StunClient::class);
        $natpmp = $this->createMock(NatPmpClient::class);

        $upnp->method('discoverGateway')->willReturn(null);
        $natpmp->method('discoverGateway')->willReturn('203.0.113.7');
        // The gateway REDUCED the requested 7200 s lease to 1800 (§3.3
        // lines 664-666) — the persisted deadline must be half of THIS.
        $natpmp->method('addPortMapping')->willReturn(['external_port' => 32400, 'granted_lifetime' => 1800]);
        $stun->method('getPublicIp')->willReturn(null);

        $service = new PortForwardService($upnp, $stun, $natpmp, new NullLogger(), 32400, true, $this->tmpDir);
        $result = $service->autoConfigure();
        $this->skipIfNoLocalIp($result);

        $this->assertTrue($result['success']);
        $this->assertSame('natpmp', $result['method']);
        $this->assertSame('203.0.113.7:32400', $result['public_endpoint']);

        $configFile = $this->tmpDir . '/config/port-forward.json';
        $this->assertFileExists($configFile);
        $persisted = json_decode((string) file_get_contents($configFile), true);
        $this->assertIsArray($persisted);
        $this->assertSame(1800, $persisted['mapping_granted_lifetime'], 'the GRANTED lifetime is persisted, not the requested one');
        $this->assertIsInt($persisted['mapping_renew_at']);
        $this->assertGreaterThanOrEqual(time() + 900 - 5, $persisted['mapping_renew_at'], 'renewal deadline is half the granted lifetime (§3.3 lines 679-681)');
        $this->assertLessThanOrEqual(time() + 900 + 5, $persisted['mapping_renew_at']);
    }

    public function testDisableClearsRenewalBookkeeping(): void
    {
        $configFile = $this->tmpDir . '/config/port-forward.json';
        $configDir = dirname($configFile);
        if (!is_dir($configDir)) {
            mkdir($configDir, 0755, true);
        }
        file_put_contents($configFile, json_encode([
            'enabled' => true,
            'method' => 'natpmp',
            'external_ip' => '203.0.113.7',
            'port' => 32400,
            'mapping_granted_lifetime' => 1800,
            'mapping_renew_at' => time() + 900,
        ]));

        $upnp = $this->createMock(UpnpIgdClient::class);
        $stun = $this->createMock(StunClient::class);
        $natpmp = $this->createMock(NatPmpClient::class);

        $upnp->method('discoverGateway')->willReturn(null);

        $service = new PortForwardService($upnp, $stun, $natpmp, new NullLogger(), 32400, true, $this->tmpDir);
        $this->assertTrue($service->disable());

        // A dead mapping's deadline must not linger for a future renewal
        // owner to act on.
        $persisted = json_decode((string) file_get_contents($configFile), true);
        $this->assertIsArray($persisted);
        $this->assertFalse($persisted['enabled']);
        $this->assertNull($persisted['mapping_granted_lifetime']);
        $this->assertNull($persisted['mapping_renew_at']);
    }
}
