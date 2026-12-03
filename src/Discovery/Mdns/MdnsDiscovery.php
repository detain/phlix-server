<?php

/**
 * Phlix media server component: Mdns.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Discovery\Mdns;

use Phlix\Common\Net\LanEndpointGuard;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * mDNS discovery service for finding Chromecast, AirPlay, Roku devices.
 *
 * Provides methods to discover services via mDNS queries. mDNS uses
 * UDP multicast address 224.0.0.251 port 5353.
 *
 * mDNS answers are unauthenticated, so every resolved SRV target is
 * pin-or-refused through {@see LanEndpointGuard} before it is handed out as
 * the host consumers dial (devices-001); scan results are memoized with a
 * short TTL and their sub-queries bounded so a silent segment cannot stack
 * blocking 5-second timeouts on the HTTP worker (devices-005).
 *
 * @since 0.12.0
 */
class MdnsDiscovery
{
    /** Google Cast / Chromecast service type */
    public const SERVICE_CHROMECAST = '_googlecast._tcp.local.';

    /** AirPlay 2 service type */
    public const SERVICE_AIRPLAY = '_airplay._tcp.local.';

    /** AirPlay audio-only (Remote Audio Output Protocol) */
    public const SERVICE_RAOP = '_raop._tcp.local.';

    /** Roku Entertainment Control Protocol */
    public const SERVICE_ROKU = '_roku-ecnp._tcp.local.';

    /**
     * How long a completed scan (positive or negative) is memoized.
     * Monotonically compared via hrtime(); the wall clock is irrelevant.
     */
    private const SCAN_CACHE_TTL_SECONDS = 15;

    /** Cap on SRV/TXT sub-query fan-out per PTR scan (devices-005). */
    public const MAX_INSTANCES_PER_SCAN = 12;

    /** Shortened socket bound for per-instance SRV/TXT resolution sub-queries. */
    private const RESOLVE_TIMEOUT_SECONDS = 2;

    /** @var MdnsSocket */
    private MdnsSocket $socket;

    /** @var LoggerInterface */
    private LoggerInterface $logger;

    /**
     * Memoized scan results keyed by service type.
     *
     * @var array<string, array{services: list<MdnsService>, expiresNs: int}>
     */
    private array $scanCache = [];

    /**
     * @param MdnsSocket $socket mDNS socket instance
     * @param LoggerInterface|null $logger Optional logger
     */
    public function __construct(
        MdnsSocket $socket,
        ?LoggerInterface $logger = null
    ) {
        $this->socket = $socket;
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * Discover Chromecast / Google Cast devices.
     *
     * @return MdnsService[] Array of discovered Chromecast devices
     *
     * @since 0.12.0
     */
    public function discoverChromecast(): array
    {
        return $this->discoverService(self::SERVICE_CHROMECAST);
    }

    /**
     * Discover AirPlay 2 devices.
     *
     * Queries both _airplay._tcp.local. and _raop._tcp.local. to find
     * all AirPlay-compatible devices including audio-only devices.
     *
     * @return MdnsService[] Array of discovered AirPlay devices
     *
     * @since 0.12.0
     */
    public function discoverAirPlay(): array
    {
        $airplayServices = $this->discoverService(self::SERVICE_AIRPLAY);
        $raopServices = $this->discoverService(self::SERVICE_RAOP);

        return array_merge($airplayServices, $raopServices);
    }

    /**
     * Discover Roku devices via mDNS.
     *
     * @return MdnsService[] Array of discovered Roku devices
     *
     * @since 0.12.0
     */
    public function discoverRoku(): array
    {
        return $this->discoverService(self::SERVICE_ROKU);
    }

    /**
     * Announce the Phlix server via mDNS.
     *
     * Registers the Phlix server as an available service on the network
     * using avahi-publish-service when available.
     *
     * @param string $name Service name to announce
     * @param string $type Service type (e.g., '_phlix._tcp.local.')
     * @param int $port Port number
     * @param array<string, string> $txt TXT record key-value pairs
     *
     * @return bool True if announcement was successful (or avahi not available but gracefully skipped)
     *
     * @since 0.12.0
     */
    public function announceServer(string $name, string $type, int $port, array $txt = []): bool
    {
        $this->logger->info('mDNS: Announcing server', [
            'name' => $name,
            'type' => $type,
            'port' => $port,
        ]);

        // Check if avahi-publish-service is available
        $avahiPath = trim((string) shell_exec('which avahi-publish-service 2>/dev/null'));

        if ($avahiPath === '') {
            $this->logger->warning('mDNS: avahi-publish-service not found, skipping announcement', [
                'service' => $name,
                'port' => $port,
            ]);
            return false;
        }

        // Build the command. avahi-publish-service takes each TXT record as a
        // SEPARATE trailing argument of the form `key=value`, so we must NOT
        // join them into one string — that would corrupt any value containing
        // `&` or `=`. Each argument is escaped individually below.
        $cmd = $this->buildAnnounceCommand($avahiPath, $name, $type, $port, $txt);

        exec($cmd, $output, $returnCode);

        if ($returnCode !== 0) {
            $this->logger->error('mDNS: avahi-publish-service failed', [
                'service' => $name,
                'port' => $port,
                'returnCode' => $returnCode,
            ]);
            return false;
        }

        $this->logger->info('mDNS: Server announced successfully', [
            'service' => $name,
            'port' => $port,
        ]);

        return true;
    }

    /**
     * Build the ordered argument list for `avahi-publish-service`.
     *
     * Layout: NAME SERVICE_TYPE PORT [key=value]... — where each TXT record is
     * its own element. Keeping the TXT pairs as discrete arguments (rather than
     * one `&`-joined blob) is what makes values containing `&` or `=` safe;
     * avahi receives `version=1.0&beta=2` as a single intact TXT record instead
     * of two corrupted ones.
     *
     * @param string                $name Service instance name
     * @param string                $type Service type
     * @param int                   $port Port number
     * @param array<string, string> $txt  TXT record key/value pairs
     *
     * @return list<string> Ordered, un-escaped argument values
     *
     * @internal Exposed (private) for unit testing via reflection.
     */
    private function buildAnnounceArgs(string $name, string $type, int $port, array $txt): array
    {
        $args = [$name, $type, (string) $port];

        foreach ($txt as $key => $value) {
            $args[] = $key . '=' . $value;
        }

        return $args;
    }

    /**
     * Build the full shell command string for `avahi-publish-service`.
     *
     * Every argument (including each individual `key=value` TXT record) is
     * escaped separately with {@see escapeshellarg()} before being joined,
     * preserving values that contain shell metacharacters or `&`/`=`.
     *
     * @param string                $avahiPath Absolute path to avahi-publish-service
     * @param string                $name      Service instance name
     * @param string                $type      Service type
     * @param int                   $port      Port number
     * @param array<string, string> $txt       TXT record key/value pairs
     *
     * @return string Shell command (backgrounded, output discarded)
     */
    private function buildAnnounceCommand(
        string $avahiPath,
        string $name,
        string $type,
        int $port,
        array $txt
    ): string {
        $parts = [escapeshellarg($avahiPath)];
        foreach ($this->buildAnnounceArgs($name, $type, $port, $txt) as $arg) {
            $parts[] = escapeshellarg($arg);
        }

        return implode(' ', $parts) . ' >/dev/null 2>&1 &';
    }

    /**
     * Discover services of a given type, memoized for {@see SCAN_CACHE_TTL_SECONDS}.
     *
     * @param string $serviceType Service type to query (e.g., '_googlecast._tcp.local.')
     * @return MdnsService[] Array of discovered services
     */
    private function discoverService(string $serviceType): array
    {
        $nowNs = hrtime(true);
        $cached = $this->scanCache[$serviceType] ?? null;
        if ($cached !== null && $cached['expiresNs'] > $nowNs) {
            $this->logger->debug('mDNS: Serving memoized scan', [
                'type' => $serviceType,
                'count' => count($cached['services']),
            ]);
            return $cached['services'];
        }

        $services = $this->scanService($serviceType);

        // Positive and negative results are both memoized: an idle or hostile
        // segment that answers nothing is exactly the case that used to park
        // the worker on every session start (devices-005).
        $this->scanCache[$serviceType] = [
            'services' => $services,
            'expiresNs' => $nowNs + self::SCAN_CACHE_TTL_SECONDS * 1_000_000_000,
        ];

        return $services;
    }

    /**
     * Run one full PTR → SRV/TXT scan for a service type.
     *
     * @param string $serviceType Service type to query
     * @return list<MdnsService> Discovered (policy-guarded) services
     */
    private function scanService(string $serviceType): array
    {
        // First query for PTR records (service discovery)
        $responses = $this->socket->query($serviceType, MdnsSocket::QTYPE_PTR);

        if (empty($responses)) {
            $this->logger->debug('mDNS: No services discovered', ['type' => $serviceType]);
            return [];
        }

        $services = [];
        /** @var array<string> $serviceInstances */
        $serviceInstances = [];

        // Parse PTR responses to get individual service instances
        foreach ($responses as $response) {
            $parsed = $this->socket->parseResponse($response);
            if (!is_array($parsed)) {
                continue;
            }

            /** @var mixed $rawRecords */
            $rawRecords = $parsed['records'] ?? null;
            if (!is_array($rawRecords)) {
                continue;
            }

            /** @var array<mixed> $records */
            $records = $rawRecords;

            foreach ($records as $record) {
                if (!is_array($record)) {
                    continue;
                }
                if (($record['type'] ?? 0) !== MdnsSocket::QTYPE_PTR) {
                    continue;
                }

                /** @var mixed $ptrData */
                $ptrData = $record['data'] ?? null;
                if (!is_array($ptrData)) {
                    continue;
                }
                /** @var mixed $ptrValue */
                $ptrValue = $ptrData['ptr'] ?? null;
                if (is_string($ptrValue)) {
                    $serviceInstances[] = $ptrValue;
                }
            }
        }

        // Resolve each service instance to get SRV and TXT records. The
        // per-scan sub-query fan-out is capped: one flooding (or spoofed)
        // responder must not turn a single scan into N blocking round-trips
        // (devices-005).
        /** @var list<string> $allInstances */
        $allInstances = array_values(array_unique($serviceInstances));
        if (count($allInstances) > self::MAX_INSTANCES_PER_SCAN) {
            $this->logger->debug('mDNS: Capping scan sub-queries', [
                'type' => $serviceType,
                'seen' => count($allInstances),
                'cap' => self::MAX_INSTANCES_PER_SCAN,
            ]);
            $allInstances = array_slice($allInstances, 0, self::MAX_INSTANCES_PER_SCAN);
        }
        foreach ($allInstances as $instanceName) {
            $service = $this->resolveService($instanceName, $serviceType);
            if ($service !== null) {
                $services[] = $service;
            }
        }

        $this->logger->debug('mDNS: Discovered {count} services', [
            'count' => count($services),
            'type' => $serviceType,
        ]);

        return $services;
    }

    /**
     * Resolve a specific service instance.
     *
     * Queries for SRV and TXT records to get full service information. The SRV
     * target is only trusted as a fetch host after pin-or-refuse through
     * {@see LanEndpointGuard} (devices-001).
     *
     * @param string $instanceName Instance name to resolve
     * @param string $serviceType Service type (for extracting device ID)
     * @return MdnsService|null Resolved service or null on failure
     */
    private function resolveService(string $instanceName, string $serviceType): ?MdnsService
    {
        // Query SRV record (shortened interactive bound: this leg runs inside
        // the worker-side scan loop, devices-005)
        $srvResponses = $this->socket->query($instanceName, MdnsSocket::QTYPE_SRV, self::RESOLVE_TIMEOUT_SECONDS);
        $srvRecord = $this->findSrvRecord($srvResponses);

        if ($srvRecord === null) {
            $this->logger->debug('mDNS: No SRV record for service', ['name' => $instanceName]);
            return null;
        }

        /** @var mixed $srvTarget */
        $srvTarget = $srvRecord['target'] ?? '';
        /** @var mixed $srvPort */
        $srvPort = $srvRecord['port'] ?? 0;

        if (!is_string($srvTarget) || $srvTarget === '') {
            return null;
        }
        if (!is_int($srvPort) || $srvPort === 0) {
            return null;
        }

        // The raw SRV target is attacker-chosen (mDNS replies are gated only
        // by source port, not identity): resolve it from A/AAAA records seen
        // in the SAME response window and policy-check whatever host we
        // settle on before it becomes the address consumers dial.
        $host = $this->guardedHost(
            $instanceName,
            $srvTarget,
            $this->collectWindowAddresses($srvResponses, $srvTarget)
        );
        if ($host === null) {
            return null;
        }
        $port = $srvPort;

        // Query TXT record (same shortened interactive bound)
        $txtResponses = $this->socket->query($instanceName, MdnsSocket::QTYPE_TXT, self::RESOLVE_TIMEOUT_SECONDS);
        $txtRecords = $this->findTxtRecords($txtResponses);

        // Extract device ID from instance name or TXT records
        $deviceId = $this->extractDeviceId($instanceName, $txtRecords);

        return new MdnsService(
            $instanceName,
            $serviceType,
            $port,
            $host,
            $txtRecords,
            $deviceId
        );
    }

    /**
     * Collect A/AAAA answer strings for the SRV target from the same
     * response window the SRV record arrived in.
     *
     * @param array<string> $responses Raw mDNS responses from the SRV query
     * @param string $srvTarget SRV target name to match
     * @return list<string> Address records seen for the target (may be empty)
     *
     * @phpstan-return list<string>
     */
    private function collectWindowAddresses(array $responses, string $srvTarget): array
    {
        $wanted = strtolower(rtrim($srvTarget, '.'));
        /** @var list<string> $addresses */
        $addresses = [];

        foreach ($responses as $response) {
            $parsed = $this->socket->parseResponse($response);
            if (!is_array($parsed)) {
                continue;
            }

            /** @var mixed $rawRecords */
            $rawRecords = $parsed['records'] ?? null;
            if (!is_array($rawRecords)) {
                continue;
            }

            /** @var array<mixed> $records */
            $records = $rawRecords;

            foreach ($records as $record) {
                if (!is_array($record)) {
                    continue;
                }
                $type = $record['type'] ?? 0;
                if ($type !== MdnsSocket::QTYPE_A && $type !== MdnsSocket::QTYPE_AAAA) {
                    continue;
                }

                /** @var mixed $name */
                $name = $record['name'] ?? null;
                if (!is_string($name) || strtolower(rtrim($name, '.')) !== $wanted) {
                    continue;
                }

                /** @var mixed $data */
                $data = $record['data'] ?? null;
                if (is_string($data) && $data !== '') {
                    $addresses[] = $data;
                }
            }
        }

        return $addresses;
    }

    /**
     * Pin-or-refuse the resolved SRV target (devices-001).
     *
     * An IP-literal target is accepted only when it is a usable LAN address;
     * a hostname target is accepted only via an A/AAAA address seen in the
     * same response window that is itself LAN-allowed. mDNS carries no
     * trust anchor for the target, so a hostname WITHOUT a usable same-window
     * address is refused outright rather than being name-resolved later at
     * dial time (which would re-open the spoofing window).
     *
     * @param string $instanceName Service instance name (log context)
     * @param string $srvTarget Raw SRV target as reported
     * @param list<string> $windowAddresses A/AAAA answers seen in the same window
     * @return string|null Host to store on the service, or null to refuse it
     */
    private function guardedHost(string $instanceName, string $srvTarget, array $windowAddresses): ?string
    {
        if (LanEndpointGuard::isIpLiteral($srvTarget)) {
            if (LanEndpointGuard::isLanAddress($srvTarget) && !LanEndpointGuard::isRefusedAddress($srvTarget)) {
                return $srvTarget;
            }
            $this->logger->warning('mDNS: Refusing service with out-of-policy SRV address', [
                'name' => $instanceName,
                'target' => $srvTarget,
            ]);
            return null;
        }

        foreach ($windowAddresses as $address) {
            if (
                LanEndpointGuard::isIpLiteral($address)
                && LanEndpointGuard::isLanAddress($address)
                && !LanEndpointGuard::isRefusedAddress($address)
            ) {
                return $address;
            }
        }

        $this->logger->warning('mDNS: Refusing service: SRV target has no usable same-window LAN address', [
            'name' => $instanceName,
            'target' => $srvTarget,
        ]);
        return null;
    }

    /**
     * Find SRV record from responses.
     *
     * @param array<string> $responses Raw mDNS responses
     * @return array<string, mixed>|null SRV record data
     *
     * @phpstan-return array<string, mixed>|null
     */
    private function findSrvRecord(array $responses): ?array
    {
        foreach ($responses as $response) {
            $parsed = $this->socket->parseResponse($response);
            if (!is_array($parsed)) {
                continue;
            }

            /** @var mixed $rawRecords */
            $rawRecords = $parsed['records'] ?? null;
            if (!is_array($rawRecords)) {
                continue;
            }

            /** @var array<mixed> $records */
            $records = $rawRecords;

            foreach ($records as $record) {
                if (!is_array($record)) {
                    continue;
                }
                if (($record['type'] ?? 0) === MdnsSocket::QTYPE_SRV) {
                    /** @var mixed $data */
                    $data = $record['data'] ?? null;
                    if (is_array($data)) {
                        /** @var array<string, mixed> $data */
                        return $data;
                    }
                    return null;
                }
            }
        }

        return null;
    }

    /**
     * Find TXT records from responses.
     *
     * @param array<string> $responses Raw mDNS responses
     * @return array<string> TXT record values
     */
    private function findTxtRecords(array $responses): array
    {
        foreach ($responses as $response) {
            $parsed = $this->socket->parseResponse($response);
            if (!is_array($parsed)) {
                continue;
            }

            /** @var mixed $rawRecords */
            $rawRecords = $parsed['records'] ?? null;
            if (!is_array($rawRecords)) {
                continue;
            }

            /** @var array<mixed> $records */
            $records = $rawRecords;

            foreach ($records as $record) {
                if (!is_array($record)) {
                    continue;
                }
                if (($record['type'] ?? 0) === MdnsSocket::QTYPE_TXT) {
                    /** @var mixed $txtData */
                    $txtData = $record['data'] ?? null;
                    if (!is_array($txtData)) {
                        continue;
                    }
                    /** @var mixed $txtValue */
                    $txtValue = $txtData['txt'] ?? null;
                    if (is_array($txtValue)) {
                        /** @var array<string> */
                        return $txtValue;
                    }
                }
            }
        }

        return [];
    }

    /**
     * Extract device ID from instance name or TXT records.
     *
     * @param string $instanceName Service instance name
     * @param array<string> $txtRecords TXT record values
     * @return string Device ID
     */
    private function extractDeviceId(string $instanceName, array $txtRecords): string
    {
        // Try to extract from instance name format: DeviceName-xxxx.serial._service._type.local.
        // Common pattern: Chromecast-xxxx._googlecast._tcp.local.
        if (preg_match('/^([^-]+)-([^-]+)/', $instanceName, $matches)) {
            return $matches[2];
        }

        // Check TXT records for id= or uuid= fields
        foreach ($txtRecords as $txt) {
            if (strpos($txt, 'id=') === 0) {
                return substr($txt, 3);
            }
            if (strpos($txt, 'uuid=') === 0) {
                return substr($txt, 5);
            }
        }

        // Fall back to using the instance name as the device ID
        return $instanceName;
    }
}
