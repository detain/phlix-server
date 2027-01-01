<?php

/**
 * Phlix media server component: Dlna.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Dlna;

use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Common\Net\LanEndpointGuard;
use Phlix\Common\Net\SsrfGuard;

/**
 * Device Registry for DLNA/UPnP Device Discovery and Management.
 *
 * Handles network device discovery via SSDP (Simple Service Discovery Protocol)
 * multicast and maintains a cache of discovered devices. Supports both
 * MediaServer and MediaRenderer device types.
 *
 * SSDP Discovery:
 * - Sends M-SEARCH multicast to discover devices on the local network
 * - Parses device descriptions from HTTP/XML responses
 * - Maintains device cache with TTL-based expiration
 *
 * @see SSDP Protocol For discovery mechanism details
 * @see DlnaDevice For device representation
 */
class DeviceRegistry
{
    /** SSDP multicast address for device discovery (UPnP standard) */
    public const SSDP_MULTICAST_ADDRESS = '239.255.255.250';

    /** SSDP port for device discovery (UPnP standard) */
    public const SSDP_PORT = 1900;

    /** Default discovery timeout in seconds */
    public const DEFAULT_TIMEOUT = 5;

    /** Default cache expiration in seconds (5 minutes) */
    public const DEFAULT_CACHE_TTL = 300;

    /**
     * Upper bound on device-description fetches in a single discovery cycle
     * (devices-021): a flood of well-formed, source-consistent replies must
     * not turn one blocking LAN fetch per datagram into an unbounded stall.
     */
    public const MAX_DESCRIPTION_FETCHES_PER_CYCLE = 32;

    /**
     * Per-datagram-source share of the cycle budget: one host must not be
     * able to exhaust the whole cycle with distinct USN/LOCATION pairs.
     */
    public const MAX_DEVICE_FETCHES_PER_SOURCE = 4;

    /**
     * Upper bound for SSDP Cache-Control max-age (devices-029): unbounded
     * digits saturate the int cast to PHP_INT_MAX and the device becomes
     * immortal (its expiry can never pass). 24 h already outlives every
     * realistic advertisement interval.
     */
    public const MAX_AGE_CLAMP_SECONDS = 86400;

    /** @var array<string, DlnaDevice> Device cache keyed by UDN */
    private array $devices = [];

    /** @var array<string, float> Monotonic hrtime seconds for device cache expiration */
    private array $discoveryTimestamps = [];

    /** @var StructuredLogger Logger instance for debugging and diagnostics */
    private StructuredLogger $logger;

    /** @var int Cache TTL in seconds before devices are considered stale */
    private int $cacheTtl;

    /** @var bool Flag indicating if discovery is currently in progress */
    private bool $isDiscovering = false;

    /**
     * @var array<int, string>|null Local IP addresses available on this host.
     *      Lazily probed and memoized (devices-038): construction must not
     *      pay for a blocking `ip route` exec + hostname resolution.
     */
    private ?array $localAddresses = null;

    /** @var int Device-description fetches performed in the current discovery cycle */
    private int $cycleFetchCount = 0;

    /** @var array<string, int> Device-description fetches per datagram source this cycle */
    private array $cycleSourceFetchCounts = [];

    /** @var array<string, string|null> LOCATION URL -> fetched body, deduped within the cycle */
    private array $cycleDescriptionCache = [];

    /** @var bool Whether this cycle's budget exhaustion has been announced (once, not per-rejection) */
    private bool $cycleBudgetAnnounced = false;

    /** @var array<string, bool> Sources whose per-source cap was already announced this cycle */
    private array $cycleSourcesAnnounced = [];

    /**
     * @var (callable(string): (array{status: int, body: string}|null))|null Test seam.
     *      Null uses the bounded, redirect-free LAN fetcher. Injecting it opens zero sockets.
     */
    private $fetcher = null;

    /**
     * @param int                    $cacheTtl Seconds before cached devices go stale.
     * @param StructuredLogger|null  $logger   Optional injected logger.
     * @param (callable(string): (array{status: int, body: string}|null))|null $fetcher URL fetch seam (see $fetcher).
     */
    public function __construct(
        int $cacheTtl = self::DEFAULT_CACHE_TTL,
        ?StructuredLogger $logger = null,
        ?callable $fetcher = null
    ) {
        $this->logger = $logger ?? $this->createDefaultLogger();
        $this->cacheTtl = $cacheTtl;
        $this->fetcher = $fetcher;
        // devices-038: no address probe here — getLocalAddresses() probes on first use.
    }

    /**
     * The shared DLNA-channel logger — not a private one in a temp directory.
     *
     * The old body `mkdir()`ed a `sys_get_temp_dir()/phlix_dlna_reg_<uniqid>`
     * directory on every construction and pointed a private `StructuredLogger`
     * at a log file inside it — a per-instance leak that survived for the life
     * of the worker. `LoggerFactory::get()` returns one cached instance per
     * channel, so the whole family shares a single logger.
     *
     * @return StructuredLogger The shared DLNA channel logger, routed by
     *         `config/logger.php` to `.logs/app.log` and `.logs/error.log` —
     *         an install-dir destination that creates no directory.
     */
    private function createDefaultLogger(): StructuredLogger
    {
        return LoggerFactory::get(LogChannels::DLNA);
    }

    /**
     * Discover devices on the local network via SSDP.
     *
     * @param int $timeout Timeout in seconds
     * @param bool $force Force fresh discovery (ignore cache)
     * @return array<string, DlnaDevice> Discovered devices
     */
    public function discover(int $timeout = self::DEFAULT_TIMEOUT, bool $force = false): array
    {
        if ($this->isDiscovering) {
            $this->logger->debug('Discovery already in progress');
            return $this->devices;
        }

        // Check if cache is still valid
        if (!$force && $this->isCacheValid()) {
            $this->logger->debug('Using cached device list', [
                'count' => count($this->devices),
                'age' => (int) ($this->monotonicNowSeconds() - ($this->discoveryTimestamps['last'] ?? 0)) . 's',
            ]);
            return $this->devices;
        }

        $this->isDiscovering = true;
        $this->logger->info('Starting SSDP device discovery');

        try {
            $this->sendSsdpSearch($timeout);
            $this->discoveryTimestamps['last'] = $this->monotonicNowSeconds();

            // Clean up stale devices
            $this->removeStaleDevices();

            $this->logger->info('Discovery complete', [
                'devices_found' => count($this->devices),
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('Discovery failed', [
                'error' => $e->getMessage(),
            ]);
        } finally {
            $this->isDiscovering = false;
        }

        return $this->devices;
    }

    /**
     * Send SSDP M-SEARCH broadcast to discover devices.
     */
    private function sendSsdpSearch(int $timeout): void
    {
        $this->resetDiscoveryCycle();
        $socket = $this->createSsdpSocket();

        if ($socket === null) {
            $this->logger->warning('Could not create SSDP socket');
            return;
        }

        // Set receive timeout
        socket_set_option($socket, SOL_SOCKET, SO_RCVTIMEO, ['sec' => $timeout, 'usec' => 0]);

        // Build SSDP M-SEARCH request
        $searchRequest = implode("\r\n", [
            'M-SEARCH * HTTP/1.1',
            'HOST: ' . self::SSDP_MULTICAST_ADDRESS . ':' . self::SSDP_PORT,
            'MAN: "ssdp:discover"',
            'MX: ' . $timeout,
            'ST: ssdp:all',
            'USER-AGENT: Phlix/1.0',
            '',
            '',
        ]);

        // Send multicast request
        $sent = @socket_sendto(
            $socket,
            $searchRequest,
            strlen($searchRequest),
            0,
            self::SSDP_MULTICAST_ADDRESS,
            self::SSDP_PORT
        );
        if ($sent === false) {
            $this->logger->error('Failed to send SSDP search request');
            socket_close($socket);
            return;
        }

        // Receive responses
        $this->receiveSsdpResponses($socket);

        socket_close($socket);
    }

    /**
     * Create UDP socket for SSDP communication.
     *
     * Uses the `socket_*` API. The IP_MULTICAST_TTL / IP_MULTICAST_LOOP
     * constants are part of the `ext-sockets` extension; PHPStan's symbol
     * discovery cannot always see them on environments that build without
     * sockets, so we resolve them via `defined()` guards and the
     * `getprotobyname('ip')` protocol level for portability.
     */
    private function createSsdpSocket(): ?\Socket
    {
        $protoIp = getprotobyname('ip');
        if ($protoIp === false) {
            $protoIp = 0;
        }

        // Try each local address
        foreach ($this->getLocalAddresses() as $address) {
            $socket = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
            if (!($socket instanceof \Socket)) {
                continue;
            }

            // Set socket options
            socket_set_option($socket, SOL_SOCKET, SO_REUSEADDR, 1);
            if (defined('IP_MULTICAST_TTL')) {
                @socket_set_option($socket, $protoIp, IP_MULTICAST_TTL, 4);
            }
            if (defined('IP_MULTICAST_LOOP')) {
                @socket_set_option($socket, $protoIp, IP_MULTICAST_LOOP, 0);
            }

            // Bind to local address
            if (@socket_bind($socket, $address, 0)) {
                $this->logger->debug('SSDP socket bound', [
                    'address' => $address,
                ]);
                return $socket;
            }

            socket_close($socket);
        }

        // Fallback: create unbound socket
        $socket = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
        if ($socket instanceof \Socket) {
            socket_set_option($socket, SOL_SOCKET, SO_REUSEADDR, 1);
            if (defined('IP_MULTICAST_TTL')) {
                @socket_set_option($socket, $protoIp, IP_MULTICAST_TTL, 4);
            }
            return $socket;
        }

        return null;
    }

    /**
     * Receive SSDP responses from the socket.
     */
    private function receiveSsdpResponses(\Socket $socket): void
    {
        $buffer = '';
        $from = '';
        $port = 0;

        while (@socket_recvfrom($socket, $buffer, 4096, 0, $from, $port) !== false) {
            if (strlen($buffer) > 0) {
                $this->parseSsdpResponse($buffer, $from);
            }
            $buffer = '';
        }
    }

    /**
     * Parse an SSDP response and add device to registry.
     */
    private function parseSsdpResponse(string $response, string $sourceAddress): void
    {
        $this->logger->debug('Received SSDP response', [
            'from' => $sourceAddress,
            'length' => strlen($response),
        ]);

        // Parse HTTP-style headers. Responders emit CRLF, bare LF, or bare CR
        // line endings (devices-030); all three must register, not just CRLF.
        $lines = preg_split('/\r\n|\r|\n/', $response);
        if ($lines === false || empty($lines)) {
            return;
        }

        // Check response status
        if (!preg_match('/^HTTP\/1\.\d\s+(\d+)/', $lines[0], $matches)) {
            return;
        }

        $statusCode = (int)$matches[1];
        if ($statusCode !== 200) {
            return;
        }

        // Parse headers
        $headers = [];
        foreach ($lines as $line) {
            if (strpos($line, ':') !== false) {
                [$key, $value] = explode(':', $line, 2);
                $headers[strtolower(trim($key))] = trim($value);
            }
        }

        // Extract device information
        $usn = $headers['usn'] ?? '';
        $st = $headers['st'] ?? '';
        $location = $headers['location'] ?? '';
        $cacheControl = $headers['cache-control'] ?? '';
        $server = $headers['server'] ?? '';

        if (empty($usn) || empty($location)) {
            return;
        }

        // Skip if we've already seen this device recently
        if (isset($this->devices[$usn])) {
            $this->devices[$usn]->touch();
            return;
        }

        // Parse cache control for max-age
        $maxAge = $this->parseMaxAge($cacheControl);

        // Fetch device description
        $device = $this->fetchDeviceDescription($usn, $st, $location, $sourceAddress, $server);

        if ($device !== null) {
            $this->devices[$usn] = $device;
            $this->discoveryTimestamps[$usn] = $this->monotonicNowSeconds() + $maxAge;

            $this->logger->info('Discovered device', [
                'udn' => $device->getUdn(),
                'name' => $device->getFriendlyName(),
                'type' => $device->getDeviceType(),
                'location' => $location,
            ]);
        }
    }

    /**
     * Parse max-age from Cache-Control header.
     *
     * devices-029: `(int)` on an unbounded digit string saturates to
     * PHP_INT_MAX, which makes the device immortal (its expiry can never
     * pass). Clamp to MAX_AGE_CLAMP_SECONDS before anything touches the
     * expiry math.
     */
    private function parseMaxAge(string $cacheControl): int
    {
        if (preg_match('/max-age=(\d+)/', $cacheControl, $matches)) {
            if (strlen($matches[1]) > strlen((string) self::MAX_AGE_CLAMP_SECONDS)) {
                return self::MAX_AGE_CLAMP_SECONDS;
            }

            return min((int)$matches[1], self::MAX_AGE_CLAMP_SECONDS);
        }

        return $this->cacheTtl;
    }

    /**
     * Fetch device description XML from location URL.
     */
    private function fetchDeviceDescription(
        string $usn,
        string $st,
        string $location,
        string $sourceAddress,
        string $server
    ): ?DlnaDevice {
        // Boundary law: the LOCATION host MUST be a literal IP equal to the datagram
        // source. A spoofed/unsolicited reply pointing elsewhere (metadata, another
        // host, a resolvable name) is refused here, BEFORE any socket is opened.
        $url = LanEndpointGuard::normalizeHttpUrl($location);

        if ($url === null) {
            $this->logger->warning('Rejected malformed SSDP LOCATION', ['location' => $location]);
            return null;
        }

        $host = LanEndpointGuard::hostOf($url);

        if (
            $host === null
            || !LanEndpointGuard::literalIpEqualsSource($host, $sourceAddress)
            || LanEndpointGuard::isRefusedAddress($host)
        ) {
            $this->logger->warning('Rejected SSDP LOCATION not pinned to datagram source', [
                'location' => $location,
                'source' => $sourceAddress,
            ]);
            return null;
        }

        $port = $this->locationPort($url);

        // Budget gate (devices-021): a flood of source-consistent replies must
        // not buy one blocking fetch each. Checked AFTER the boundary guards so
        // a refused LOCATION never consumes budget (existing pins).
        if (!$this->allowDiscoveryFetch($sourceAddress)) {
            return null;
        }

        // Fetch device description from the pinned origin only; a URL already
        // fetched this cycle is served from the dedupe cache (devices-021).
        $xml = $this->descriptionFor($url, $sourceAddress);

        if ($xml === null) {
            // Fallback: the root of the SAME pinned host (never a different authority).
            $xml = $this->descriptionFor($this->originUrl($host, $port) . '/', $sourceAddress);
        }

        if ($xml === null) {
            $this->logger->warning('Could not fetch device description', [
                'location' => $location,
            ]);
            return null;
        }

        return $this->parseDeviceDescription($xml, $usn, $host, $port, $url);
    }

    /**
     * Port advertised by a LOCATION URL, defaulting per scheme.
     */
    private function locationPort(string $url): int
    {
        $port = parse_url($url, PHP_URL_PORT);

        if (is_int($port)) {
            return $port;
        }

        return (parse_url($url, PHP_URL_SCHEME) === 'https') ? 443 : 80;
    }

    /**
     * Origin (scheme://host[:port]) for a pinned LAN host, IPv6 bracketed.
     */
    private function originUrl(string $host, int $port): string
    {
        $authority = str_contains($host, ':') ? "[$host]" : $host;

        return "http://{$authority}:{$port}";
    }

    /**
     * Perform a bounded, redirect-free LAN GET. follow_location=0 means a 3xx is a
     * failure (no redirect laundering to an ungated host); the body is capped at
     * MAX_RESPONSE_BYTES. Route goes through the injected seam when present.
     */
    private function fetchBounded(string $url): ?string
    {
        if ($this->fetcher !== null) {
            $result = ($this->fetcher)($url);

            if (!is_array($result)) {
                return null;
            }

            $status = (int)($result['status'] ?? 0);
            $body = (string)($result['body'] ?? '');

            if ($status < 200 || $status >= 300 || strlen($body) > LanEndpointGuard::MAX_RESPONSE_BYTES) {
                return null;
            }

            return $body;
        }

        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => 3,
                'follow_location' => 0,
                'max_redirects' => 1,
                'ignore_errors' => true,
                'header' => "User-Agent: Phlix/1.0\r\nConnection: close\r\n",
            ],
        ]);

        // Pre-declared empty: PHP 8.5 deprecates the implicitly created
        // predefined local $http_response_header the fopen below populates
        // (HttpInstaller-proven idiom). [PHP 8.5 wave]
        /** @var list<string>|null $http_response_header */
        $http_response_header = [];
        $handle = @fopen($url, 'rb', false, $context);

        if ($handle === false) {
            return null;
        }

        $body = @stream_get_contents($handle, LanEndpointGuard::MAX_RESPONSE_BYTES + 1);
        $statusLine = $http_response_header[0] ?? '';
        @fclose($handle);

        if (!is_string($body) || strlen($body) > LanEndpointGuard::MAX_RESPONSE_BYTES) {
            return null;
        }

        if (preg_match('#^HTTP/\d(?:\.\d)?\s+(\d{3})#i', (string)$statusLine, $m) !== 1) {
            return null;
        }

        $status = (int)$m[1];

        return ($status >= 200 && $status < 300) ? $body : null;
    }

    /**
     * Budget gate for one device-description fetch in the current discovery
     * cycle (devices-021). Exhaustion is announced at most once per cycle and
     * once per source so a flood stays loud without becoming log-flooding.
     */
    private function allowDiscoveryFetch(string $sourceAddress): bool
    {
        if ($this->cycleFetchCount >= self::MAX_DESCRIPTION_FETCHES_PER_CYCLE) {
            if (!$this->cycleBudgetAnnounced) {
                $this->cycleBudgetAnnounced = true;

                $this->logger->warning('SSDP description fetch budget exhausted for this discovery cycle', [
                    'limit' => self::MAX_DESCRIPTION_FETCHES_PER_CYCLE,
                ]);
            }

            return false;
        }

        $used = $this->cycleSourceFetchCounts[$sourceAddress] ?? 0;

        if ($used >= self::MAX_DEVICE_FETCHES_PER_SOURCE) {
            if (!isset($this->cycleSourcesAnnounced[$sourceAddress])) {
                $this->cycleSourcesAnnounced[$sourceAddress] = true;

                $this->logger->warning('SSDP description fetch cap reached for one source', [
                    'source' => $sourceAddress,
                    'limit' => self::MAX_DEVICE_FETCHES_PER_SOURCE,
                ]);
            }

            return false;
        }

        return true;
    }

    /**
     * Description body for a pinned LOCATION URL, deduplicated within the
     * cycle (devices-021): a URL already fetched — successfully or not — is
     * never re-fetched before the next discovery cycle resets. Failed fetches
     * are cached too, so a dead LOCATION cannot burn budget on every datagram.
     */
    private function descriptionFor(string $url, string $sourceAddress): ?string
    {
        if (array_key_exists($url, $this->cycleDescriptionCache)) {
            return $this->cycleDescriptionCache[$url];
        }

        $this->cycleFetchCount++;
        $this->cycleSourceFetchCounts[$sourceAddress] = ($this->cycleSourceFetchCounts[$sourceAddress] ?? 0) + 1;

        $body = $this->fetchBounded($url);
        $this->cycleDescriptionCache[$url] = $body;

        return $body;
    }

    /**
     * Clear the per-cycle fetch budget, per-source counters, and URL cache.
     * Called at the top of every M-SEARCH round (devices-021).
     */
    private function resetDiscoveryCycle(): void
    {
        $this->cycleFetchCount = 0;
        $this->cycleSourceFetchCounts = [];
        $this->cycleDescriptionCache = [];
        $this->cycleBudgetAnnounced = false;
        $this->cycleSourcesAnnounced = [];
    }

    /**
     * Parse device description XML.
     */
    private function parseDeviceDescription(
        string $xml,
        string $usn,
        string $host,
        int $port,
        string $baseUrl = ''
    ): ?DlnaDevice {
        libxml_use_internal_errors(true);
        $doc = @simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET);

        if ($doc === false) {
            $this->logger->warning('Failed to parse device description XML');
            return null;
        }

        // Register namespaces
        $namespaces = $doc->getNamespaces(true);

        // Extract device info
        $deviceXml = $doc->device ?? $doc;

        if (!$deviceXml) {
            return null;
        }

        $deviceType = (string)($deviceXml->deviceType ?? '');
        $friendlyName = (string)($deviceXml->friendlyName ?? 'Unknown Device');
        $manufacturer = (string)($deviceXml->manufacturer ?? 'Unknown');
        $modelDescription = (string)($deviceXml->modelDescription ?? '');
        $modelName = (string)($deviceXml->modelName ?? '');
        $modelNumber = (string)($deviceXml->modelNumber ?? '');
        $serialNumber = (string)($deviceXml->serialNumber ?? '');
        $udn = (string)($deviceXml->UDN ?? $usn);
        $presentationUrl = (string)($deviceXml->presentationURL ?? '');

        // Determine device type
        $type = DlnaDevice::TYPE_SERVER;
        if (stripos($deviceType, 'MediaRenderer') !== false) {
            $type = DlnaDevice::TYPE_RENDERER;
        }

        $device = new DlnaDevice($udn, $type, $friendlyName, $host, $port);
        $device->setManufacturer($manufacturer);
        $device->setModelDescription($modelDescription);
        $device->setModelName($modelName);
        $device->setModelNumber($modelNumber);

        if (!empty($presentationUrl) && $baseUrl !== '') {
            // Secondary law: presentationURL must stay on the pinned host — a document
            // that advertises an off-host presentation page is truncated to nothing.
            $safePresentation = LanEndpointGuard::sameHostAbsolute($baseUrl, $presentationUrl);

            if ($safePresentation !== null) {
                $device->setPresentationUrl($safePresentation);
            }
        }

        // Add icons if present — bounded at the parse site (devices-031):
        // stop after the first MAX_ICONS <icon> elements so a hostile
        // description's icon list never reaches the model at scale. The
        // remaining entries are not even read out of the document.
        $iconList = $deviceXml->iconList ?? null;
        if ($iconList instanceof \SimpleXMLElement) {
            $iconCount = 0;
            foreach ($iconList->icon ?? [] as $icon) {
                if ($iconCount >= DlnaDevice::MAX_ICONS) {
                    break;
                }

                $device->addIcon([
                    'mimetype' => (string)($icon->mimetype ?? 'image/png'),
                    'width' => (int)($icon->width ?? 48),
                    'height' => (int)($icon->height ?? 48),
                    'depth' => (int)($icon->depth ?? 32),
                    'url' => (string)($icon->url ?? '/icon.png'),
                ]);
                $iconCount++;
            }
        }

        return $device;
    }

    /**
     * Get all discovered devices.
     *
     * @return array<string, DlnaDevice>
     */
    public function getDevices(): array
    {
        return $this->devices;
    }

    /**
     * Get all devices of a specific type.
     *
     * @return array<string, DlnaDevice>
     */
    public function getDevicesByType(string $type): array
    {
        return array_filter(
            $this->devices,
            fn(DlnaDevice $device) => $device->getDeviceType() === $type
        );
    }

    /**
     * Get all media servers.
     *
     * @return array<string, DlnaDevice>
     */
    public function getServers(): array
    {
        return $this->getDevicesByType(DlnaDevice::TYPE_SERVER);
    }

    /**
     * Get all media renderers.
     *
     * @return array<string, DlnaDevice>
     */
    public function getRenderers(): array
    {
        return $this->getDevicesByType(DlnaDevice::TYPE_RENDERER);
    }

    /**
     * Get a specific device by UDN.
     */
    public function getDevice(string $udn): ?DlnaDevice
    {
        return $this->devices[$udn] ?? null;
    }

    /**
     * Register a device manually.
     */
    public function registerDevice(DlnaDevice $device): void
    {
        $this->devices[$device->getUdn()] = $device;
        $this->discoveryTimestamps[$device->getUdn()] = $this->monotonicNowSeconds();

        $this->logger->info('Device registered manually', [
            'udn' => $device->getUdn(),
            'name' => $device->getFriendlyName(),
        ]);
    }

    /**
     * Unregister a device.
     */
    public function unregisterDevice(string $udn): bool
    {
        if (isset($this->devices[$udn])) {
            unset($this->devices[$udn]);
            unset($this->discoveryTimestamps[$udn]);

            $this->logger->info('Device unregistered', ['udn' => $udn]);
            return true;
        }

        return false;
    }

    /**
     * Current monotonic time in seconds (hrtime domain).
     *
     * Cache-expiration bookkeeping is process-local, so elapsed-time math uses
     * the monotonic clock per the estate rule (S-server-devices-16): wall-clock
     * steps can neither fake cache validity nor expire fresh entries early.
     */
    private function monotonicNowSeconds(): float
    {
        return hrtime(true) / 1_000_000_000;
    }

    /**
     * Check if cache is still valid.
     */
    private function isCacheValid(): bool
    {
        if (empty($this->discoveryTimestamps)) {
            return false;
        }

        $lastDiscovery = $this->discoveryTimestamps['last'] ?? null;
        if ($lastDiscovery === null) {
            return false;
        }

        return ($this->monotonicNowSeconds() - $lastDiscovery) < $this->cacheTtl;
    }

    /**
     * Remove stale devices from cache.
     */
    private function removeStaleDevices(): void
    {
        $now = $this->monotonicNowSeconds();

        foreach ($this->devices as $udn => $device) {
            $expiry = $this->discoveryTimestamps[$udn] ?? 0;

            if ($expiry > 0 && $now > $expiry) {
                $this->logger->debug('Removing stale device', [
                    'udn' => $udn,
                    'name' => $device->getFriendlyName(),
                ]);
                unset($this->devices[$udn], $this->discoveryTimestamps[$udn]);
            } elseif ($device->hasTimedOut($this->cacheTtl)) {
                $this->logger->debug('Removing timed-out device', [
                    'udn' => $udn,
                ]);
                unset($this->devices[$udn], $this->discoveryTimestamps[$udn]);
            }
        }
    }

    /**
     * Clear all devices from cache.
     */
    public function clear(): void
    {
        $this->devices = [];
        $this->discoveryTimestamps = [];

        $this->logger->debug('Device registry cleared');
    }

    /**
     * The host's local addresses, probed once on first use and memoized
     * (devices-038): the probe is a blocking `ip route` exec plus a hostname
     * resolution, so it no longer runs during construction.
     *
     * @return array<int, string>
     */
    private function getLocalAddresses(): array
    {
        if ($this->localAddresses === null) {
            $this->localAddresses = $this->discoverLocalAddresses();
        }

        return $this->localAddresses;
    }

    /**
     * Discover local network addresses.
     *
     * The result feeds the SSDP bind set and the fallback allow-filter, so a
     * failed probe is announced, not swallowed (devices-038).
     *
     * @return array<int, string>
     */
    private function discoverLocalAddresses(): array
    {
        $localAddresses = [];

        // Try to get local IP from system routes
        $output = [];
        @exec('ip route get 1 | head -1', $output, $result);

        if (
            $result === 0
            && !empty($output[0])
            && preg_match('/src\s+(\d+\.\d+\.\d+\.\d+)/', $output[0], $matches)
        ) {
            $localAddresses[] = $matches[1];
        } else {
            $this->logger->warning('Local address route probe failed; falling back to hostname resolution', [
                'exit' => $result,
            ]);
        }

        // Fallback: get from hostname
        if (empty($localAddresses)) {
            $hostname = gethostname();
            if (is_string($hostname)) {
                $addresses = gethostbynamel($hostname);
                if (is_array($addresses)) {
                    $localAddresses = array_values(array_filter(
                        $addresses,
                        static fn(string $addr): bool => self::advertisedAddressAllowed($addr)
                    ));
                }
            }

            if (empty($localAddresses)) {
                $this->logger->warning(
                    'Hostname resolution produced no admissible address;'
                    . ' SSDP bind falls back to the wildcard'
                );
            }
        }

        // Last resort: use 0.0.0.0
        if (empty($localAddresses)) {
            $localAddresses[] = '0.0.0.0';
        }

        $this->logger->debug('Local addresses discovered', [
            'addresses' => $localAddresses,
        ]);

        return $localAddresses;
    }

    /**
     * SRV-3.2 (bug #13): the hostname-fallback selection rule.
     *
     * ## SITE SEMANTICS (read before "tightening" this)
     * Branch 1 of discoverLocalAddresses() — the machine's own route source
     * from `ip route get` — is INTENTIONALLY unfiltered: DLNA/SSDP is a
     * LAN-serving protocol and the route source IS the address SSDP
     * responses advertise. Filtering it would break legitimate LAN serving,
     * the opposite of this fix. Branch 3's `0.0.0.0` sentinel is a bind
     * wildcard, not an advertised unicast. Only this branch-2 fallback ever
     * consulted a private-range filter, and it keeps its raw verdicts
     * byte-identical — with ONE addition: an address PHP's filter refuses as
     * private/reserved is re-asked of SsrfGuard, so the operator's
     * PHLIX_SSRF_ALLOW_CIDRS override (env, or the setAllowedCidrs() seam)
     * is honored here exactly as it is at every other estate SSRF site.
     * Valid literals PHP refuses for MALFORMEDNESS reasons (never a
     * gethostbynamel output today, pinned anyway) stay refused — the knob
     * widens range selection, never literal acceptance. One deny vocabulary
     * (SsrfGuard); zero env parsing duplicated here.
     */
    private static function advertisedAddressAllowed(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false) {
            return true;
        }

        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        $url = str_contains($address, ':') ? "http://[{$address}]/" : "http://{$address}/";

        return SsrfGuard::isPublicUrl($url);
    }

    /**
     * Get device count.
     */
    public function getDeviceCount(): int
    {
        return count($this->devices);
    }

    /**
     * Get servers count.
     */
    public function getServerCount(): int
    {
        return count($this->getServers());
    }

    /**
     * Get renderers count.
     */
    public function getRendererCount(): int
    {
        return count($this->getRenderers());
    }

    /**
     * Check if a device with given UDN exists.
     */
    public function hasDevice(string $udn): bool
    {
        return isset($this->devices[$udn]);
    }

    /**
     * Get devices as array.
     *
     * @return array<string, array<string, mixed>>
     */
    public function toArray(): array
    {
        $result = [];
        foreach ($this->devices as $udn => $device) {
            $result[$udn] = $device->toArray();
        }
        return $result;
    }
}
