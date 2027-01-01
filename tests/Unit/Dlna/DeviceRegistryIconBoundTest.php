<?php

/**
 * Phlix media server component: tests for the Dlna device icon bound.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Dlna;

use PHPUnit\Framework\TestCase;
use Phlix\Common\Net\LanEndpointGuard;
use Phlix\Dlna\DeviceRegistry;
use Phlix\Dlna\DlnaDevice;
use ReflectionMethod;

/**
 * Icon-list bound tests (finding phlix-server-devices-031, step S-devices-027).
 *
 * A LAN-served device description is attacker-chosen XML. Before this step
 * `DeviceRegistry::parseDeviceDescription()` appended EVERY `<icon>` element to
 * the device model with no maximum count, and `DlnaDevice::addIcon()` accepted
 * an unbounded `url` string, so one hostile advertisement inflated the registry
 * model once per discovery cycle — and because a description is re-fetched and
 * re-registered every cycle (the devices-014 no-cache finding), the inflation
 * compounded across cycles.
 *
 * Two layers now hold the line: the parse site stops after the first
 * `DlnaDevice::MAX_ICONS` icons (so the surplus elements are never even read
 * out of the document), and the model itself refuses to grow past that count
 * and caps every stored url at `DlnaDevice::MAX_ICON_URL_LENGTH` characters —
 * a CHARACTER budget cut with `mb_substr`, per this repo's character-wise
 * truncation law, so a cap can never end mid-sequence.
 *
 * The count and url-byte assertions are the failing-before/passing-after
 * discriminators; the memory assertion is the same peak-vs-read-bound shape
 * `LocalNfoProviderTest` uses, kept generous so allocator noise cannot redden
 * it while a pre-fix 500-icon model still blows straight through it.
 */
class DeviceRegistryIconBoundTest extends TestCase
{
    private const SOURCE_IP = '192.168.1.50';
    private const LOCATION = 'http://192.168.1.50:8200/description.xml';

    /** Icon elements in the hostile fixture — "hundreds", per the finding. */
    private const HOSTILE_ICON_COUNT = 500;

    /** Padding of each hostile icon url, keeping the whole body under MAX_RESPONSE_BYTES. */
    private const HOSTILE_URL_PADDING = 1024;

    /** Discovery cycles replayed against the same hostile advertisement. */
    private const CYCLES = 20;

    private function registryForBody(string $body): DeviceRegistry
    {
        return new DeviceRegistry(
            DeviceRegistry::DEFAULT_CACHE_TTL,
            null,
            static fn (string $url): array => ['status' => 200, 'body' => $body]
        );
    }

    /**
     * Drive the private fetch seam exactly as an inbound SSDP reply does.
     */
    private function fetchDevice(DeviceRegistry $registry): ?DlnaDevice
    {
        $method = new ReflectionMethod($registry, 'fetchDeviceDescription');

        /** @var DlnaDevice|null $device */
        $device = $method->invoke(
            $registry,
            'uuid:icon-bound-1',
            'urn:schemas-upnp-org:device:MediaRenderer:1',
            self::LOCATION,
            self::SOURCE_IP,
            'test/1.0'
        );

        return $device;
    }

    /**
     * Start a fresh cycle, the way every M-SEARCH round does, so a replay loop
     * is a run of independent cycles rather than one cycle's budget.
     */
    private function resetCycle(DeviceRegistry $registry): void
    {
        $method = new ReflectionMethod($registry, 'resetDiscoveryCycle');
        $method->invoke($registry);
    }

    /**
     * A UPnP device description carrying $count `<icon>` elements, each url
     * padded to $urlPadding characters and tagged with its index so the
     * retained subset is identifiable.
     */
    private function hostileDescription(int $count, int $urlPadding): string
    {
        $icons = '';
        for ($i = 0; $i < $count; $i++) {
            $icons .= '<icon><mimetype>image/png</mimetype>'
                . '<width>' . ($i + 1) . '</width>'
                . '<height>48</height><depth>32</depth>'
                . '<url>/icon-' . $i . '-' . str_repeat('a', $urlPadding) . '.png</url></icon>';
        }

        return '<?xml version="1.0"?>'
            . '<root xmlns="urn:schemas-upnp-org:device-1-0">'
            . '<device><deviceType>urn:schemas-upnp-org:device:MediaRenderer:1</deviceType>'
            . '<friendlyName>Hostile Panel</friendlyName><UDN>uuid:icon-bound-1</UDN>'
            . '<iconList>' . $icons . '</iconList>'
            . '</device></root>';
    }

    private function bareDevice(): DlnaDevice
    {
        return new DlnaDevice(
            'uuid:icon-model-1',
            DlnaDevice::TYPE_RENDERER,
            'Model',
            self::SOURCE_IP,
            8200
        );
    }

    /**
     * @param array<int, array{mimetype: string, width: int, height: int, depth: int, url: string}> $icons
     */
    private function storedUrlBytes(array $icons): int
    {
        $bytes = 0;
        foreach ($icons as $icon) {
            $bytes += strlen($icon['url']);
        }

        return $bytes;
    }

    public function testHostileDescriptionWithHundredsOfIconsYieldsTheBoundedModel(): void
    {
        $body = $this->hostileDescription(self::HOSTILE_ICON_COUNT, self::HOSTILE_URL_PADDING);

        $this->assertLessThan(
            LanEndpointGuard::MAX_RESPONSE_BYTES,
            strlen($body),
            'the fixture must stay inside the fetch cap, so this proves the ICON bound and not the body cap'
        );

        $device = $this->fetchDevice($this->registryForBody($body));

        $this->assertNotNull($device, 'a hostile icon list must not void the whole description');

        $icons = $device->getIcons();

        $this->assertCount(
            DlnaDevice::MAX_ICONS,
            $icons,
            'parsing must stop at the first few icons, not append every element the document carries'
        );

        // The kept icons are the FIRST ones in document order — the bound is a
        // stop, not a selection, so no later element can displace an earlier one.
        $this->assertSame([1, 2, 3, 4], array_column($icons, 'width'));
        foreach ($icons as $index => $icon) {
            $this->assertStringContainsString('/icon-' . $index . '-', $icon['url']);
        }

        $surplus = implode('', array_column($icons, 'url'));
        for ($i = DlnaDevice::MAX_ICONS; $i < self::HOSTILE_ICON_COUNT; $i++) {
            $this->assertStringNotContainsString('/icon-' . $i . '-', $surplus);
        }
    }

    public function testAddIconCapsAnOverlongUrlToTheCharacterBudget(): void
    {
        $device = $this->bareDevice();
        $hostile = '/' . str_repeat('a', 300_000);

        $device->addIcon([
            'mimetype' => 'image/png',
            'width' => 48,
            'height' => 48,
            'depth' => 32,
            'url' => $hostile,
        ]);

        $icons = $device->getIcons();
        $this->assertCount(1, $icons);

        $stored = $icons[0]['url'];

        $this->assertSame(
            DlnaDevice::MAX_ICON_URL_LENGTH,
            mb_strlen($stored, 'UTF-8'),
            'an over-long url must be capped, not stored whole'
        );
        $this->assertSame(
            mb_substr($hostile, 0, DlnaDevice::MAX_ICON_URL_LENGTH, 'UTF-8'),
            $stored,
            'the cap keeps the prefix'
        );
    }

    public function testAddIconTruncatesMultiByteUrlsCharacterWise(): void
    {
        // A byte-wise cut would end mid-sequence and store invalid UTF-8; the
        // cap is a CHARACTER budget, so the stored url stays well-formed.
        $device = $this->bareDevice();
        $multibyte = '/' . str_repeat('é', DlnaDevice::MAX_ICON_URL_LENGTH + 500);

        $device->addIcon(['url' => $multibyte]);

        $stored = $device->getIcons()[0]['url'];

        $this->assertSame(DlnaDevice::MAX_ICON_URL_LENGTH, mb_strlen($stored, 'UTF-8'));
        $this->assertTrue(
            mb_check_encoding($stored, 'UTF-8'),
            'a character-wise cap can never leave a truncated sequence in the model'
        );
    }

    public function testAddIconRefusesToGrowTheModelPastTheCountCap(): void
    {
        // The model is the last line of defense: even a caller that ignores the
        // parse-site bound cannot append past MAX_ICONS.
        $device = $this->bareDevice();

        for ($i = 0; $i < 50; $i++) {
            $device->addIcon(['url' => '/icons/' . $i . '.png']);
        }

        $this->assertCount(DlnaDevice::MAX_ICONS, $device->getIcons());

        $kept = [];
        foreach ($device->getIcons() as $icon) {
            $kept[] = (int) explode('/', trim($icon['url'], '/'))[1];
        }

        $this->assertSame([0, 1, 2, 3], $kept, 'the cap keeps the first icons and refuses the rest');
    }

    public function testAnHonestFourIconDeviceIsNeverTrimmed(): void
    {
        // MAX_ICONS is exactly what DlnaServer registers for itself, so the cap
        // trims hostile documents and nothing else.
        $device = $this->bareDevice();

        $device->addIcon([
            'mimetype' => 'image/png',
            'width' => 48,
            'height' => 48,
            'depth' => 32,
            'url' => '/icons/small.png',
        ]);
        $device->addIcon([
            'mimetype' => 'image/png',
            'width' => 120,
            'height' => 120,
            'depth' => 32,
            'url' => '/icons/large.png',
        ]);
        $device->addIcon([
            'mimetype' => 'image/jpeg',
            'width' => 48,
            'height' => 48,
            'depth' => 24,
            'url' => '/icons/small.jpg',
        ]);
        $device->addIcon([
            'mimetype' => 'image/jpeg',
            'width' => 120,
            'height' => 120,
            'depth' => 24,
            'url' => '/icons/large.jpg',
        ]);

        $this->assertCount(4, $device->getIcons());
        $this->assertSame('/icons/large.png', $device->getPrimaryIconUrl());
    }

    public function testRepeatedHostileCyclesDoNotInflateRetainedMemory(): void
    {
        $body = $this->hostileDescription(self::HOSTILE_ICON_COUNT, self::HOSTILE_URL_PADDING);
        $registry = $this->registryForBody($body);

        // Warm the cycle: first-parse costs (lazy autoloads, logger plumbing)
        // are not what this measures.
        $this->assertNotNull($this->fetchDevice($registry));
        $this->resetCycle($registry);
        gc_collect_cycles();

        $before = memory_get_usage();
        $models = [];

        for ($cycle = 0; $cycle < self::CYCLES; $cycle++) {
            $this->resetCycle($registry);
            $device = $this->fetchDevice($registry);
            $this->assertNotNull($device);

            // Held across the cycle, exactly as the registry holds a device it
            // re-registers on every advertisement — the compounding the
            // finding describes.
            $models[] = $device;
        }

        $retained = memory_get_usage() - $before;

        $this->assertCount(self::CYCLES, $models);

        foreach ($models as $device) {
            $this->assertLessThanOrEqual(DlnaDevice::MAX_ICONS, count($device->getIcons()));
        }

        $urlBytes = 0;
        foreach ($models as $device) {
            $urlBytes += $this->storedUrlBytes($device->getIcons());
        }

        $this->assertLessThanOrEqual(
            self::CYCLES * DlnaDevice::MAX_ICONS * DlnaDevice::MAX_ICON_URL_LENGTH,
            $urlBytes,
            'total icon-url bytes held across cycles must be bounded by count cap x url cap x cycles'
        );

        // Pre-fix this loop retained ~CYCLES x HOSTILE_ICON_COUNT urls (tens of
        // megabytes); the bounded model costs a small multiple of one document.
        $this->assertLessThan(
            LanEndpointGuard::MAX_RESPONSE_BYTES * 4,
            $retained,
            sprintf('replaying %d hostile cycles retained %d bytes', self::CYCLES, $retained)
        );

        unset($models);
        gc_collect_cycles();
    }
}
