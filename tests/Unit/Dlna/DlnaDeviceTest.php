<?php

namespace Phlix\Tests\Unit\Dlna;

use PHPUnit\Framework\TestCase;
use Phlix\Dlna\DlnaDevice;

class DlnaDeviceTest extends TestCase
{
    /**
     * SRV-2.2 (D-07): the device serial identifier must not draw from
     * mt_rand(). PHPUnit's executionOrder=random lets sibling suites re-seed
     * mt_srand() mid-run, and consecutive mt_rand() draws then reproduce
     * byte-for-byte across processes — the hazard documented in the
     * Phlix\Common\Uuid S443 note. A known seed must not be able to
     * regenerate this device's identifier.
     */
    public function testSerialIsNotReproducibleUnderPinnedMtRandSeed(): void
    {
        $make = static fn(): string => (new DlnaDevice(
            'uuid:serial-seed-test',
            DlnaDevice::TYPE_SERVER,
            'Serial Seed Test',
            '192.168.1.200',
            8200
        ))->getSerialNumber();

        mt_srand(20261119);
        $first = $make();
        mt_srand(20261119);
        $second = $make();

        $reason = 'Device serials derive from mt_rand(), whose stream is steerable via '
            . 'mt_srand() — a known seed regenerates the same device identifier';

        $this->assertNotSame($first, $second, $reason);
    }

    /** The wire shape consumers already see: 8 hex + '-' + 4 hex (UPnP serialNumber budget is 32 chars). */
    public function testSerialKeepsAdvertisedHexShape(): void
    {
        $serial = (new DlnaDevice(
            'uuid:serial-shape-test',
            DlnaDevice::TYPE_SERVER,
            'Serial Shape Test',
            '192.168.1.201',
            8200
        ))->getSerialNumber();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}$/', $serial);
        $this->assertLessThanOrEqual(32, strlen($serial));
    }

    public function testCanCreateServerDevice(): void
    {
        $device = new DlnaDevice(
            'uuid:test-server-123',
            DlnaDevice::TYPE_SERVER,
            'Test Media Server',
            '192.168.1.100',
            8200
        );

        $this->assertInstanceOf(DlnaDevice::class, $device);
        $this->assertEquals('uuid:test-server-123', $device->getUdn());
        $this->assertEquals(DlnaDevice::TYPE_SERVER, $device->getDeviceType());
        $this->assertEquals('Test Media Server', $device->getFriendlyName());
        $this->assertEquals('192.168.1.100', $device->getBaseUrl());
        $this->assertEquals(8200, $device->getPort());
    }

    public function testCanCreateRendererDevice(): void
    {
        $device = new DlnaDevice(
            'uuid:test-renderer-456',
            DlnaDevice::TYPE_RENDERER,
            'Test DLNA Renderer',
            '192.168.1.101',
            80
        );

        $this->assertEquals(DlnaDevice::TYPE_RENDERER, $device->getDeviceType());
        $this->assertTrue($device->hasService(DlnaDevice::SERVICE_AV_TRANSPORT));
        $this->assertTrue($device->hasCapability('Play'));
        $this->assertTrue($device->hasCapability('Pause'));
    }

    public function testServerHasCorrectServices(): void
    {
        $device = new DlnaDevice(
            'uuid:test-server',
            DlnaDevice::TYPE_SERVER,
            'Test Server',
            '127.0.0.1',
            80
        );

        $this->assertTrue($device->hasService(DlnaDevice::SERVICE_CONTENT_DIRECTORY));
        $this->assertTrue($device->hasService(DlnaDevice::SERVICE_CONNECTION_MANAGER));
        $this->assertFalse($device->hasService(DlnaDevice::SERVICE_AV_TRANSPORT));
    }

    public function testDeviceIcons(): void
    {
        $device = new DlnaDevice(
            'uuid:test-device',
            DlnaDevice::TYPE_SERVER,
            'Test Device',
            '127.0.0.1',
            80
        );

        $this->assertEmpty($device->getIcons());

        $device->addIcon([
            'mimetype' => 'image/png',
            'width' => 48,
            'height' => 48,
            'depth' => 32,
            'url' => '/icons/icon48.png',
        ]);

        $icons = $device->getIcons();
        $this->assertCount(1, $icons);
        $this->assertEquals('image/png', $icons[0]['mimetype']);
        $this->assertEquals(48, $icons[0]['width']);
    }

    public function testDeviceCapabilities(): void
    {
        $serverDevice = new DlnaDevice(
            'uuid:test-server',
            DlnaDevice::TYPE_SERVER,
            'Test Server',
            '127.0.0.1',
            80
        );

        $this->assertTrue($serverDevice->hasCapability('Browse'));
        $this->assertTrue($serverDevice->hasCapability('Search'));
        $this->assertFalse($serverDevice->hasCapability('Play'));
    }

    public function testDeviceUrlGeneration(): void
    {
        $device = new DlnaDevice(
            'uuid:test-device',
            DlnaDevice::TYPE_SERVER,
            'Test Device',
            '192.168.1.100',
            8200
        );

        $this->assertEquals('http://192.168.1.100:8200/', $device->getUrl());
        $this->assertEquals('http://192.168.1.100:8200/ctl/ContentDirectory', $device->getUrl('/ctl/ContentDirectory'));
    }

    public function testDeviceDescriptionXml(): void
    {
        $device = new DlnaDevice(
            'uuid:test-device',
            DlnaDevice::TYPE_SERVER,
            'Test Device',
            '127.0.0.1',
            80
        );

        $xml = $device->toDeviceDescriptionXml();

        $this->assertStringContainsString('uuid:test-device', $xml);
        $this->assertStringContainsString('Test Device', $xml);
        $this->assertStringContainsString('urn:schemas-upnp-org:device:MediaServer:1', $xml);
        $this->assertStringContainsString('<deviceType>', $xml);
        $this->assertStringContainsString('<friendlyName>', $xml);
        $this->assertStringContainsString('<UDN>', $xml);
    }

    public function testDeviceTimeout(): void
    {
        $device = new DlnaDevice(
            'uuid:test-device',
            DlnaDevice::TYPE_SERVER,
            'Test Device',
            '127.0.0.1',
            80
        );

        $this->assertFalse($device->hasTimedOut(300));

        // Simulate old last seen time
        $device->touch();
        $this->assertFalse($device->hasTimedOut(300));
    }

    public function testDeviceActiveStatus(): void
    {
        $device = new DlnaDevice(
            'uuid:test-device',
            DlnaDevice::TYPE_SERVER,
            'Test Device',
            '127.0.0.1',
            80
        );

        $this->assertTrue($device->isActive());

        $device->setActive(false);
        $this->assertFalse($device->isActive());

        $device->setActive(true);
        $this->assertTrue($device->isActive());
    }

    public function testDeviceToArray(): void
    {
        $device = new DlnaDevice(
            'uuid:test-device',
            DlnaDevice::TYPE_SERVER,
            'Test Device',
            '192.168.1.100',
            8200
        );

        $array = $device->toArray();

        $this->assertArrayHasKey('udn', $array);
        $this->assertEquals('uuid:test-device', $array['udn']);
        $this->assertEquals(DlnaDevice::TYPE_SERVER, $array['device_type']);
        $this->assertEquals('Test Device', $array['friendly_name']);
        $this->assertEquals('192.168.1.100', $array['base_url']);
        $this->assertEquals(8200, $array['port']);
    }

    public function testDeviceFromArray(): void
    {
        $data = [
            'udn' => 'uuid:test-from-array',
            'device_type' => DlnaDevice::TYPE_RENDERER,
            'friendly_name' => 'Restored Device',
            'base_url' => '192.168.1.200',
            'port' => 8080,
        ];

        $device = DlnaDevice::fromArray($data);

        $this->assertEquals('uuid:test-from-array', $device->getUdn());
        $this->assertEquals(DlnaDevice::TYPE_RENDERER, $device->getDeviceType());
        $this->assertEquals('Restored Device', $device->getFriendlyName());
        $this->assertEquals('192.168.1.200', $device->getBaseUrl());
        $this->assertEquals(8080, $device->getPort());
    }

    public function testSetManufacturer(): void
    {
        $device = new DlnaDevice(
            'uuid:test-device',
            DlnaDevice::TYPE_SERVER,
            'Test Device',
            '127.0.0.1',
            80
        );

        $this->assertEquals('Phlix', $device->getManufacturer());

        $device->setManufacturer('Test Corp');
        $this->assertEquals('Test Corp', $device->getManufacturer());
    }

    public function testSetFriendlyName(): void
    {
        $device = new DlnaDevice(
            'uuid:test-device',
            DlnaDevice::TYPE_SERVER,
            'Original Name',
            '127.0.0.1',
            80
        );

        $device->setFriendlyName('New Name');
        $this->assertEquals('New Name', $device->getFriendlyName());
    }

    /**
     * S-server-devices-16: the timeout math runs on the monotonic hrtime
     * nanosecond domain — a wall-clock step (backward: NTP correction, DST-
     * free re-sync) can neither resurrect an expired device nor expire a live
     * one early, because the wall clock is never read at all. The seam also
     * reaches the previously untestable true branch.
     */
    public function testTimeoutMathIsMonotonicAndSeamDriven(): void
    {
        $nanosPerSecond = 1_000_000_000;

        $before = hrtime(true);
        $device = new DlnaDevice(
            'uuid:monotonic-test',
            DlnaDevice::TYPE_SERVER,
            'Monotonic Test',
            '127.0.0.1',
            80
        );
        $after = hrtime(true);

        $stamp = $device->getDiscoveredAt();
        $this->assertIsInt($stamp);
        $this->assertGreaterThanOrEqual($before, $stamp);
        $this->assertLessThanOrEqual($after, $stamp);
        // Monotonic domain: process-uptime nanoseconds sit far below the epoch
        // wall clock. A regression to time()-scale stamps flips this guard.
        $this->assertLessThan(time() * $nanosPerSecond, $stamp);

        $this->assertFalse($device->hasTimedOut(300));

        // Seam one second shy of the boundary: still alive.
        $this->assertFalse($device->hasTimedOut(300, $stamp + (299 * $nanosPerSecond)));
        // Exactly at the boundary: strict > preserves the old comparison.
        $this->assertFalse($device->hasTimedOut(300, $stamp + (300 * $nanosPerSecond)));
        // One second past it: expired — no wall-clock input can soften this.
        $this->assertTrue($device->hasTimedOut(300, $stamp + (301 * $nanosPerSecond)));

        // touch() re-stamps monotonically; the same seam math applies there.
        $device->touch();
        $touched = $device->getLastSeenAt();
        $this->assertIsInt($touched);
        $this->assertGreaterThanOrEqual($stamp, $touched);

        $this->assertFalse($device->hasTimedOut(300, $touched + (299 * $nanosPerSecond)));
        $this->assertTrue($device->hasTimedOut(300, $touched + (301 * $nanosPerSecond)));
    }
}
