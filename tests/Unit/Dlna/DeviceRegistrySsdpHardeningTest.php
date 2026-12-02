<?php

/**
 * DeviceRegistry SSDP hardening tests (S-server-devices-08):
 *
 * - devices-021: per-cycle description-fetch budget + per-source share and
 *   LOCATION URL dedupe, so a flood of source-consistent 200 replies cannot
 *   buy one blocking fetch each.
 * - devices-029: Cache-Control max-age is clamped; unbounded digits must not
 *   saturate the int cast into an immortal expiry.
 * - devices-030: LF-only (and CR-only) line endings still parse and register.
 * - devices-038: construction performs no blocking local-address probe; the
 *   `ip route` exec + hostname resolution is lazy and memoized.
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Dlna;

use PHPUnit\Framework\TestCase;
use Phlix\Dlna\DeviceRegistry;

class DeviceRegistrySsdpHardeningTest extends TestCase
{
    /** @var list<string> */
    private array $fetched = [];

    private const DEVICE_XML = '<?xml version="1.0"?>'
        . '<root xmlns="urn:schemas-upnp-org:device-1-0">'
        . '<device><deviceType>urn:schemas-upnp-org:device:MediaRenderer:1</deviceType>'
        . '<friendlyName>Bounding Box</friendlyName><UDN>uuid:flood-1</UDN>'
        . '</device></root>';

    private function registryWithFetcher(): DeviceRegistry
    {
        $this->fetched = [];

        return new DeviceRegistry(
            DeviceRegistry::DEFAULT_CACHE_TTL,
            null,
            function (string $url): array {
                $this->fetched[] = $url;

                return ['status' => 200, 'body' => self::DEVICE_XML];
            }
        );
    }

    /**
     * @param non-empty-string $location
     * @param non-empty-string $source
     */
    private function callFetch(DeviceRegistry $registry, string $usn, string $location, string $source): ?object
    {
        $method = new \ReflectionMethod($registry, 'fetchDeviceDescription');

        /** @var object|null $result */
        $result = $method->invoke($registry, $usn, 'urn:test', $location, $source, 'test/1.0');

        return $result;
    }

    private function callParse(DeviceRegistry $registry, string $response, string $source): void
    {
        $method = new \ReflectionMethod($registry, 'parseSsdpResponse');
        $method->invoke($registry, $response, $source);
    }

    public function testFloodOfSourceConsistentRepliesIsCappedPerCycle(): void
    {
        $registry = $this->registryWithFetcher();

        for ($i = 0; $i < 200; $i++) {
            // Distinct USN/LOCATION pairs from one source — exactly the flood
            // shape that previously bought 200 blocking fetches per cycle.
            $this->callFetch(
                $registry,
                'uuid:flood-' . $i,
                'http://192.168.1.50:8200/d' . $i . '.xml',
                '192.168.1.50'
            );
        }

        $this->assertLessThanOrEqual(
            DeviceRegistry::MAX_DEVICE_FETCHES_PER_SOURCE,
            count($this->fetched),
            'one source must not exceed its share of the fetch budget'
        );
        $this->assertLessThanOrEqual(
            DeviceRegistry::MAX_DESCRIPTION_FETCHES_PER_CYCLE,
            count($this->fetched),
            'the per-cycle fetch count must stay bounded'
        );
    }

    public function testRepeatedLocationUrlsAreDedupedToASingleFetch(): void
    {
        $registry = $this->registryWithFetcher();

        $first = $this->callFetch($registry, 'uuid:dup-1', 'http://192.168.1.50:8200/dup.xml', '192.168.1.50');

        $this->assertNotNull($first);
        $this->assertCount(1, $this->fetched);

        $second = $this->callFetch($registry, 'uuid:dup-2', 'http://192.168.1.50:8200/dup.xml', '192.168.1.50');

        $this->assertNotNull($second, 'the deduped reply must still register off the cached body');
        $this->assertCount(1, $this->fetched, 'the repeated LOCATION must not be fetched again this cycle');
    }

    public function testUnboundedMaxAgeIsClampedAndNeverInvertsExpiry(): void
    {
        $registry = $this->registryWithFetcher();

        $parse = new \ReflectionMethod($registry, 'parseMaxAge');

        $clamped = (int)$parse->invoke($registry, 'max-age=99999999999999999999');

        $this->assertGreaterThan(0, $clamped, 'a huge age must never wrap non-positive');
        $this->assertLessThanOrEqual(
            DeviceRegistry::MAX_AGE_CLAMP_SECONDS,
            $clamped,
            'a huge age must clamp, not saturate into immortality'
        );
        $this->assertSame(
            DeviceRegistry::MAX_AGE_CLAMP_SECONDS,
            (int)$parse->invoke($registry, 'max-age=86401'),
            'the clamp bites one second above the bound'
        );
        $this->assertSame(1800, (int)$parse->invoke($registry, 'max-age=1800'), 'ordinary ages pass through');

        // End-to-end: the registered device's expiry is bounded, not immortal.
        $this->callParse(
            $registry,
            "HTTP/1.1 200 OK\r\n"
            . "CACHE-CONTROL: max-age=99999999999999999999\r\n"
            . "LOCATION: http://192.168.1.50:8200/huge.xml\r\n"
            . "ST: urn:schemas-upnp-org:device:MediaRenderer:1\r\n"
            . "USN: uuid:huge-1\r\n"
            . "SERVER: test/1.0\r\n\r\n",
            '192.168.1.50'
        );

        $timestamps = (new \ReflectionProperty($registry, 'discoveryTimestamps'))->getValue($registry);

        $this->assertIsArray($timestamps);
        $this->assertArrayHasKey('uuid:huge-1', $timestamps);
        $expiry = $timestamps['uuid:huge-1'];
        // S-server-devices-16: expiry bookkeeping lives on the monotonic
        // hrtime-seconds clock now — the clamp bounds are asserted in that
        // domain, which is the only one the registry itself uses.
        $nowMonotonic = hrtime(true) / 1_000_000_000;
        $this->assertGreaterThan($nowMonotonic, $expiry, 'expiry must sit in the future');
        $this->assertLessThanOrEqual(
            $nowMonotonic + DeviceRegistry::MAX_AGE_CLAMP_SECONDS + 5,
            $expiry,
            'a huge advertised age must land on the clamp, not PHP_INT_MAX'
        );
    }

    public function testLfOnlyResponseRegisters(): void
    {
        $registry = $this->registryWithFetcher();

        $this->callParse(
            $registry,
            "HTTP/1.1 200 OK\n"
            . "CACHE-CONTROL: max-age=1800\n"
            . "LOCATION: http://192.168.1.50:8200/lf.xml\n"
            . "ST: urn:schemas-upnp-org:device:MediaRenderer:1\n"
            . "USN: uuid:lf-1\n"
            . "SERVER: test/1.0\n\n",
            '192.168.1.50'
        );

        $this->assertTrue(
            $registry->hasDevice('uuid:lf-1'),
            'a bare-LF responder must register, not be dropped as unparseable'
        );
        $this->assertCount(1, $this->fetched);
    }

    public function testConstructionPerformsNoBlockingAddressProbe(): void
    {
        $registry = $this->registryWithFetcher();

        $property = new \ReflectionProperty($registry, 'localAddresses');

        $this->assertNull(
            $property->getValue($registry),
            'devices-038: the route exec + hostname resolution must not run during construction'
        );
    }
}
