<?php

/**
 * Phlix media server component: Network.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Network;

use Phlix\Common\Env\EnvConfig;
use Phlix\Common\Net\LanEndpointGuard;
use Phlix\Common\Runtime\WorkerContext;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use SimpleXMLElement;
use Socket;

/**
 * UPnP Internet Gateway Device client using raw sockets.
 *
 * Implements SSDP M-SEARCH discovery and SOAP AddPortMapping / GetExternalIPAddress
 * actions to automatically configure port forwarding on compatible routers.
 *
 * @package Phlix\Network
 * @since 0.11.0
 */
class UpnpIgdClient
{
    private const SSDP_MULTICAST_ADDR = '239.255.255.250';
    private const SSDP_PORT = 1900;
    private const SSDP_SEARCH_TARGET =
        'urn:schemas-upnp-org:device:InternetGatewayDevice:1';
    private const SSDP_MSEARCH = "M-SEARCH * HTTP/1.1\r\nHOST: %s:%d\r\n"
        . "MAN: \"ssdp:discover\"\r\nMX: 3\r\nST: %s\r\n\r\n";

    /**
     * Ceiling on silence between response bytes on the IGD HTTP/SOAP sockets —
     * the same per-request budget the capped fetch paths use, so a stalled or
     * slow-drip gateway bounds the worker exactly like a refused one.
     */
    private const RESPONSE_IDLE_TIMEOUT_SECONDS = LanEndpointGuard::FETCH_TIMEOUT_SECONDS;

    /**
     * devices-014: the Swoole GET branch shipped a verify-disabled TLS pair
     * unconditionally. Today the branch requests plain HTTP ($ssl = false), so the
     * pair is inert — a loaded gun for any future TLS leg. Disabling peer
     * verification now requires an explicit operator opt-in (estate env-bool law,
     * {@see EnvConfig::bool()}); the default stays secure.
     */
    private const ALLOW_INSECURE_TLS_ENV = 'PHLIX_UPNP_ALLOW_INSECURE_TLS';

    /** The AddPortMapping/DeletePortMapping protocol enum (UPnP IGEF, case per spec). */
    private const MAPPING_PROTOCOLS = ['TCP', 'UDP'];

    /** URNs compared case-folded, mirroring the old /i regexes (devices-025). */
    private const WAN_IP_SERVICE_TYPE = 'urn:schemas-upnp-org:service:wanipconnection:1';
    private const WAN_CONNECTION_DEVICE_TYPE = 'urn:schemas-upnp-org:device:wanconnectiondevice:1';

    private LoggerInterface $logger;
    private int $timeout;

    public function __construct(
        ?LoggerInterface $logger = null,
        int $timeout = 3000
    ) {
        $this->logger = $logger ?? new NullLogger();
        $this->timeout = $timeout;
    }

    /**
     * Returns true if Swoole coroutine context is active.
     *
     * SH-007: delegates to {@see WorkerContext::inCoroutine()} — the one
     * settled predicate (E-18: the old hop through LocalAddressProbe now reads
     * the SSOT directly).
     */
    private static function inCoroutine(): bool
    {
        return WorkerContext::inCoroutine();
    }

    /**
     * Discovers a UPnP IGD on the LAN via SSDP M-SEARCH.
     *
     * Sends a UDP multicast search request and waits up to $timeout ms
     * for a HTTP 200 response containing a LOCATION header pointing to
     * the device's control URL.
     *
     * @return string|null The gateway's control URL (e.g. http://192.168.1.1:1900/xml/gateway.xml)
     *                     or null if no gateway responds within the timeout.
     */
    public function discoverGateway(): ?string
    {
        $socket = $this->createUdpSocket();
        if ($socket === null) {
            $this->logger->debug('UPnP: failed to create UDP socket');
            return null;
        }

        $searchReq = sprintf(
            self::SSDP_MSEARCH,
            self::SSDP_MULTICAST_ADDR,
            self::SSDP_PORT,
            self::SSDP_SEARCH_TARGET
        );

        $sent = @socket_sendto($socket, $searchReq, strlen($searchReq), 0, self::SSDP_MULTICAST_ADDR, self::SSDP_PORT);
        if ($sent === false) {
            socket_close($socket);
            return null;
        }

        $gatewayUrl = null;
        // Monotonic clock in milliseconds (single unit end to end). The previous code
        // mixed ms and µs so $remaining went negative, socket_select() was handed a
        // negative timeout that returns immediately, and the loop busy-spun for the whole
        // timeout window at 100% CPU inside a count=1-relevant worker. See finding H3.
        $startMs = intdiv(hrtime(true), 1_000_000);

        while ($gatewayUrl === null) {
            $elapsedMs = intdiv(hrtime(true), 1_000_000) - $startMs;
            if ($elapsedMs >= $this->timeout) {
                break;
            }

            $remainingMs = $this->timeout - $elapsedMs;
            // Wait in slices of at most 500 ms so a stray/ignored reply cannot wedge the
            // loop past the deadline (mirrors NatPmpClient's bounded select slices).
            $sliceMs = min(500, $remainingMs);
            $sec = intdiv($sliceMs, 1000);
            $usec = ($sliceMs % 1000) * 1000;

            $write = null;
            $except = null;
            $r = [$socket];

            $modified = @socket_select($r, $write, $except, $sec, $usec);
            if ($modified === false || $modified === 0) {
                continue;
            }

            $resp = '';
            $fromAddr = '';
            $fromPort = 0;

            $recvLen = @socket_recvfrom($socket, $resp, 65536, 0, $fromAddr, $fromPort);
            if ($recvLen === false || $recvLen === 0) {
                continue;
            }

            // Pin the advertised LOCATION to whoever actually sent the datagram.
            $gatewayUrl = $this->parseSsdpResponse($resp, $fromAddr);
        }

        socket_close($socket);
        return $gatewayUrl;
    }

    /**
     * Fetches the gateway's external (WAN) IP address via SOAP GetExternalIPAddress.
     *
     * @param string $gatewayUrl The control URL from discoverGateway().
     *
     * @return string|null The external IP address or null on failure.
     */
    public function getExternalIp(string $gatewayUrl): ?string
    {
        $descUrl = $this->fetchDeviceDescription($gatewayUrl);
        if ($descUrl === null) {
            return null;
        }

        $controlUrl = $this->findWanIpConnectionService($descUrl);
        if ($controlUrl === null) {
            $controlUrl = $this->findWanConnectionDevice($descUrl);
            if ($controlUrl === null) {
                return null;
            }
        }

        $soapBody = '<?xml version="1.0" encoding="utf-8"?>' .
            '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" ' .
            's:encodingStyle="http://schemas.xmlsoap.org/soap/encoding/">' .
            '<s:Body><u:GetExternalIPAddress xmlns:u="urn:schemas-upnp-org:service:WANIPConnection:1" /></s:Body>' .
            '</s:Envelope>';

        $response = $this->soapRequest($controlUrl, 'GetExternalIPAddress', $soapBody);
        if ($response === null) {
            return null;
        }

        return $this->extractExternalIp($response);
    }

    /**
     * Adds a port mapping via SOAP AddPortMapping.
     *
     * @param string $gatewayUrl  The control URL from discoverGateway().
     * @param string $externalPort External port to open on the gateway.
     * @param string $internalIp   Internal server IP address.
     * @param string $internalPort Internal port on the server.
     * @param string $protocol     Protocol (TCP or UDP).
     * @param int    $leaseDuration Lease duration in seconds (0 = permanent).
     *
     * @return bool True on success, false on failure.
     */
    public function addPortMapping(
        string $gatewayUrl,
        string $externalPort,
        string $internalIp,
        string $internalPort,
        string $protocol = 'TCP',
        int $leaseDuration = 0
    ): bool {
        self::assertPortMappingArgs($externalPort, $internalIp, $internalPort, $protocol);

        $descUrl = $this->fetchDeviceDescription($gatewayUrl);
        if ($descUrl === null) {
            return false;
        }

        $controlUrl = $this->findWanIpConnectionService($descUrl);
        if ($controlUrl === null) {
            $controlUrl = $this->findWanConnectionDevice($descUrl);
            if ($controlUrl === null) {
                return false;
            }
        }

        $soapBody = '<?xml version="1.0" encoding="utf-8"?>' .
            '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" ' .
            's:encodingStyle="http://schemas.xmlsoap.org/soap/encoding/">' .
            '<s:Body>' .
            '<u:AddPortMapping xmlns:u="urn:schemas-upnp-org:service:WANIPConnection:1">' .
            '<NewRemoteHost></NewRemoteHost>' .
            '<NewExternalPort>' . htmlspecialchars($externalPort, ENT_XML1) . '</NewExternalPort>' .
            '<NewProtocol>' . htmlspecialchars($protocol, ENT_XML1) . '</NewProtocol>' .
            '<NewInternalPort>' . htmlspecialchars($internalPort, ENT_XML1) . '</NewInternalPort>' .
            '<NewInternalClient>' . htmlspecialchars($internalIp, ENT_XML1) . '</NewInternalClient>' .
            '<NewEnabled>1</NewEnabled>' .
            '<NewPortMappingDescription>Phlix Media Server</NewPortMappingDescription>' .
            '<NewLeaseDuration>' . $leaseDuration . '</NewLeaseDuration>' .
            '</u:AddPortMapping>' .
            '</s:Body>' .
            '</s:Envelope>';

        $response = $this->soapRequest($controlUrl, 'AddPortMapping', $soapBody);
        return $response !== null;
    }

    /**
     * Removes a port mapping via SOAP DeletePortMapping.
     *
     * @param string $gatewayUrl  The control URL from discoverGateway().
     * @param string $externalPort External port to remove.
     * @param string $protocol     Protocol (TCP or UDP).
     *
     * @return bool True on success, false on failure.
     */
    public function removePortMapping(
        string $gatewayUrl,
        string $externalPort,
        string $protocol = 'TCP'
    ): bool {
        self::assertRemovePortMappingArgs($externalPort, $protocol);

        $descUrl = $this->fetchDeviceDescription($gatewayUrl);
        if ($descUrl === null) {
            return false;
        }

        $controlUrl = $this->findWanIpConnectionService($descUrl);
        if ($controlUrl === null) {
            $controlUrl = $this->findWanConnectionDevice($descUrl);
            if ($controlUrl === null) {
                return false;
            }
        }

        $soapBody = '<?xml version="1.0" encoding="utf-8"?>' .
            '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" ' .
            's:encodingStyle="http://schemas.xmlsoap.org/soap/encoding/">' .
            '<s:Body>' .
            '<u:DeletePortMapping xmlns:u="urn:schemas-upnp-org:service:WANIPConnection:1">' .
            '<NewRemoteHost></NewRemoteHost>' .
            '<NewExternalPort>' . htmlspecialchars($externalPort, ENT_XML1) . '</NewExternalPort>' .
            '<NewProtocol>' . htmlspecialchars($protocol, ENT_XML1) . '</NewProtocol>' .
            '</u:DeletePortMapping>' .
            '</s:Body>' .
            '</s:Envelope>';

        $response = $this->soapRequest($controlUrl, 'DeletePortMapping', $soapBody);
        return $response !== null;
    }

    /**
     * devices-014: parse the SOAP port-mapping arguments at the public boundary.
     *
     * Every value is spliced into the AddPortMapping body AND onto sockets aimed at
     * the gateway, so an illegal shape must die HERE, before anything is built or
     * any socket opens. Survivors are still XML-escaped at the splice sites —
     * belt, never fence.
     *
     * @throws \InvalidArgumentException on a malformed port, internal IP or protocol
     */
    private static function assertPortMappingArgs(
        string $externalPort,
        string $internalIp,
        string $internalPort,
        string $protocol
    ): void {
        self::assertPort('externalPort', $externalPort);
        self::assertPort('internalPort', $internalPort);

        if (filter_var($internalIp, FILTER_VALIDATE_IP) === false) {
            throw new \InvalidArgumentException(
                'UPnP mapping internal IP must be an IPv4 or IPv6 literal: ' . self::quoteRejected($internalIp)
            );
        }

        self::assertProtocol($protocol);
    }

    /**
     * DeletePortMapping carries only the external port and the protocol enum.
     *
     * @throws \InvalidArgumentException on a malformed port or protocol
     */
    private static function assertRemovePortMappingArgs(string $externalPort, string $protocol): void
    {
        self::assertPort('externalPort', $externalPort);
        self::assertProtocol($protocol);
    }

    private static function assertPort(string $name, string $value): void
    {
        // ctype_digit kills '+80', ' 80', '80x' and every CRLF shape; the range
        // filter kills the digit strings that overflow 1..65535.
        if (
            ctype_digit($value) === false
            || filter_var(
                $value,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1, 'max_range' => 65535]]
            ) === false
        ) {
            throw new \InvalidArgumentException(
                'UPnP mapping ' . $name . ' must be a decimal port in 1..65535: ' . self::quoteRejected($value)
            );
        }
    }

    private static function assertProtocol(string $protocol): void
    {
        if (!in_array($protocol, self::MAPPING_PROTOCOLS, true)) {
            throw new \InvalidArgumentException(
                'UPnP mapping protocol must be TCP or UDP: ' . self::quoteRejected($protocol)
            );
        }
    }

    /** Quote a rejected value for the throw message with control bytes escaped (no log or header inject). */
    private static function quoteRejected(string $value): string
    {
        return "'" . addcslashes($value, "\0..\37'\"") . "'";
    }

    /**
     * Creates a UDP socket for SSDP communication.
     */
    private function createUdpSocket(): ?Socket
    {
        $socket = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
        if ($socket === false) {
            return null;
        }

        socket_set_option($socket, SOL_SOCKET, SO_RCVTIMEO, [
            'sec' => 3,
            'usec' => 0,
        ]);
        socket_set_option($socket, SOL_SOCKET, SO_SNDTIMEO, [
            'sec' => 3,
            'usec' => 0,
        ]);

        $bindAddr = $this->getLocalIpAddress();
        if ($bindAddr !== null) {
            @socket_bind($socket, $bindAddr, 0);
        }

        @socket_set_option($socket, IPPROTO_IP, IP_MULTICAST_TTL, 2);

        return $socket;
    }

    /**
     * Parses an SSDP HTTP 200 or unsolicited NOTIFY response for its LOCATION header.
     *
     * SSRF defence: the LOCATION must be an http(s) URL whose host is a literal IP EQUAL
     * to the datagram source and is not a refused (metadata/loopback/etc.) address. This
     * runs for BOTH 200 replies and NOTIFY — an unsolicited NOTIFY is exactly how a
     * spoofed gateway advertises an attacker host.
     *
     * @param string $response  Raw SSDP datagram.
     * @param string $sourceAddr Source address reported by recvfrom.
     */
    private function parseSsdpResponse(string $response, string $sourceAddr): ?string
    {
        $isReply = preg_match('/^HTTP\/1\.\d\s+200/is', $response) === 1;
        $isNotify = preg_match('/^NOTIFY\s+/is', $response) === 1;

        if (!$isReply && !$isNotify) {
            return null;
        }

        if (preg_match('/^LOCATION:\s*(.+)$/mi', $response, $matches) !== 1) {
            return null;
        }

        $url = LanEndpointGuard::normalizeHttpUrl(trim($matches[1]));
        $host = $url !== null ? LanEndpointGuard::hostOf($url) : null;

        if (
            $url === null
            || $host === null
            || !LanEndpointGuard::literalIpEqualsSource($host, $sourceAddr)
            || LanEndpointGuard::isRefusedAddress($host)
        ) {
            $this->logger->warning('UPnP: rejected SSDP LOCATION not pinned to source', [
                'source' => $sourceAddr,
            ]);
            return null;
        }

        return $url;
    }

    /**
     * Fetches the device description XML from the LOCATION URL.
     *
     * The gateway URL is LAN-gated here (its host must be a private, non-refused literal)
     * so a stored/misconfigured or spoofed control URL can never open a socket to a
     * metadata/public host.
     *
     * @return string|null URL to the device description XML.
     *
     * S-server-devices-17 r2: visibility relaxed to protected as a test seam —
     * the zero-socket doubles override this leg; production callers unchanged.
     */
    protected function fetchDeviceDescription(string $locationUrl): ?string
    {
        $normalized = LanEndpointGuard::normalizeHttpUrl($locationUrl);
        $host = $normalized !== null ? LanEndpointGuard::hostOf($normalized) : null;

        if (
            $normalized === null
            || $host === null
            || LanEndpointGuard::isRefusedAddress($host)
            || !LanEndpointGuard::isLanAddress($host)
        ) {
            $this->logger->warning('UPnP: refused gateway description fetch for a non-LAN host');
            return null;
        }

        $parsed = @parse_url($normalized);
        if (!is_array($parsed) || !isset($parsed['host']) || !is_string($parsed['host'])) {
            return null;
        }

        $host = $parsed['host'];
        $port = isset($parsed['port']) && is_int($parsed['port']) ? $parsed['port'] : 80;
        $path = isset($parsed['path']) && is_string($parsed['path']) ? $parsed['path'] : '/';

        $body = $this->asyncHttpGet($host, $port, $path);
        if ($body === null) {
            return null;
        }

        $picked = self::descriptionControlUrl($body);

        if ($picked !== null) {
            return $this->resolveUrl($normalized, $picked);
        }

        return $normalized;
    }

    /**
     * devices-025: structural edition of the old deviceDescriptionURL / URLBase walk.
     * Priority kept (declared URL wins; otherwise the IGDevice→WANDevice walk, gated
     * on a present non-empty URLBase whose VALUE was never used). An unparseable body
     * yields null where the old regexes could still match garbage — strictly narrowing.
     */
    private static function descriptionControlUrl(string $body): ?string
    {
        $doc = self::parseDeviceXml($body);

        if ($doc === null) {
            return null;
        }

        $declared = self::firstDescendantValue($doc, 'devicedescriptionurl');

        if ($declared !== null) {
            return $declared;
        }

        if (self::firstDescendantValue($doc, 'urlbase') === null) {
            return null;
        }

        return self::walkCanonicalControlUrl($doc);
    }

    /**
     * Legacy IGDevice → WANDevice → serviceList controlURL walk, structural edition.
     * The deviceType tests stay substring matches (the old regexes named unversioned
     * shapes too); each hop requires its element to be a DIRECT child — the boundary
     * the old `.*?` chains bled across. First device carrying a serviceList wins,
     * first controlURL inside it is returned.
     */
    private static function walkCanonicalControlUrl(SimpleXMLElement $doc): ?string
    {
        $igDevice = self::findDeviceTyping($doc, 'internetgatewaydevice');
        $igList = $igDevice !== null ? self::childByName($igDevice, 'devicelist') : null;
        $wanDevice = $igList !== null ? self::findDeviceTyping($igList, 'wandevice') : null;
        $wanList = $wanDevice !== null ? self::childByName($wanDevice, 'devicelist') : null;

        if ($wanList === null) {
            return null;
        }

        foreach ($wanList->children() as $device) {
            if (strtolower($device->getName()) !== 'device') {
                continue;
            }

            $serviceList = self::childByName($device, 'servicelist');

            if ($serviceList === null) {
                continue;
            }

            $control = self::firstDescendantValue($serviceList, 'controlurl');

            if ($control !== null) {
                return $control;
            }
        }

        return null;
    }

    /**
     * Single structural parse for untrusted device documents (devices-025), replacing
     * three nested-`.*?` regex chains whose cross-tag bleed let crafted XML steer the
     * controlURL and whose backtracking went quadratic on attacker bytes. Mirrors
     * CdsControlHandler::parseSoapEnvelope: internal libxml errors, LIBXML_NONET
     * (external entities never resolve), null on any failure, no re-serialize.
     */
    private static function parseDeviceXml(string $body): ?SimpleXMLElement
    {
        libxml_use_internal_errors(true);
        $doc = simplexml_load_string($body, 'SimpleXMLElement', LIBXML_NONET);

        return $doc === false ? null : $doc;
    }

    /** Direct child by lowercased local name, first in document order. Tag names are case-sensitive in XML; the old regexes were /i, so names fold here. */
    private static function childByName(SimpleXMLElement $node, string $lowerName): ?SimpleXMLElement
    {
        foreach ($node->children() as $child) {
            if (strtolower($child->getName()) === $lowerName) {
                return $child;
            }
        }

        return null;
    }

    /** First element with this lowercased local name anywhere below, document order. */
    private static function firstDescendant(SimpleXMLElement $node, string $lowerName): ?SimpleXMLElement
    {
        foreach ($node->children() as $child) {
            if (strtolower($child->getName()) === $lowerName) {
                return $child;
            }

            $found = self::firstDescendant($child, $lowerName);

            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /** Trimmed text of firstDescendant; null when absent or whitespace-only. */
    private static function firstDescendantValue(SimpleXMLElement $node, string $lowerName): ?string
    {
        $element = self::firstDescendant($node, $lowerName);

        if ($element === null) {
            return null;
        }

        $value = trim((string) $element);

        return $value === '' ? null : $value;
    }

    /** First <device> (doc order, any depth) whose DIRECT-child deviceType text contains the needle — the legacy walk's substring test, containment fixed. */
    private static function findDeviceTyping(SimpleXMLElement $node, string $lowerNeedle): ?SimpleXMLElement
    {
        foreach ($node->children() as $child) {
            if (strtolower($child->getName()) === 'device') {
                $type = self::childByName($child, 'devicetype');

                if ($type !== null && str_contains(strtolower(trim((string) $type)), $lowerNeedle)) {
                    return $child;
                }
            }

            $found = self::findDeviceTyping($child, $lowerNeedle);

            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /** @return list<SimpleXMLElement> every element with this lowercased local name, document order, any depth */
    private static function elementsNamed(SimpleXMLElement $node, string $lowerName): array
    {
        $found = [];

        foreach ($node->children() as $child) {
            if (strtolower($child->getName()) === $lowerName) {
                $found[] = $child;
            }

            foreach (self::elementsNamed($child, $lowerName) as $deeper) {
                $found[] = $deeper;
            }
        }

        return $found;
    }

    /**
     * Reads a full HTTP response off an already-requested socket, bounded on
     * BOTH axes a hostile/throttling LAN gateway can attack: total bytes and
     * idle silence.
     *
     * The raw `while (!feof) { fgets }` loops this replaces pinned an HTTP
     * worker with ever-growing memory against a slow-drip device (no cap) and
     * stalled it forever against a silent one (no read timeout) — the exact
     * threat model docs/dev/BLOCKING_IO_EXCEPTIONS.md Exception 5 accepts only
     * for BOUNDED reads. A reply over LanEndpointGuard::MAX_RESPONSE_BYTES or
     * any gap over $idleTimeoutSeconds now fails loud (null), mirroring the
     * capped fetch paths.
     *
     * @param resource $stream            Socket/stream already sent its request.
     * @param int      $idleTimeoutSeconds Ceiling on silence between chunks.
     *
     * @return string|null The raw response, or null when the read was aborted.
     */
    private function readResponseBounded(
        $stream,
        int $idleTimeoutSeconds = self::RESPONSE_IDLE_TIMEOUT_SECONDS
    ): ?string {
        stream_set_timeout($stream, $idleTimeoutSeconds);

        $response = '';
        while (!feof($stream)) {
            $chunk = @fgets($stream, 4096);
            // A timed-out blocking read surfaces as false OR '' depending on the
            // stream layer; only real EOF may end the read successfully.
            if ($chunk === false || $chunk === '') {
                $meta = stream_get_meta_data($stream);
                if (!empty($meta['timed_out'])) {
                    $this->logger->warning('UPnP: device response stalled past the idle read timeout, aborting');
                    return null;
                }
                if ($chunk === false) {
                    break;
                }
                continue;
            }
            $response .= $chunk;
            if (strlen($response) > LanEndpointGuard::MAX_RESPONSE_BYTES) {
                $this->logger->warning('UPnP: device response exceeded the size cap, aborting');
                return null;
            }
        }

        return $response;
    }

    /**
     * Performs an HTTP GET request using Swoole coroutine when available,
     * falling back to blocking fsockopen.
     *
     * @return string|null The response body or null on failure.
     */
    private function asyncHttpGet(string $host, int $port, string $path): ?string
    {
        if (self::inCoroutine() && class_exists(\Swoole\Coroutine\Http\Client::class)) {
            $ssl = false;
            $client = new \Swoole\Coroutine\Http\Client($host, $port, $ssl);
            // devices-014: the verify-disabled pair used to be unconditional. This
            // branch speaks plain HTTP ($ssl above), so the keys are inert today —
            // they only take effect if the leg moves to TLS, and then only with an
            // explicit operator opt-in. Default: pair absent, verification stays on.
            $settings = ['timeout' => 5];

            if (EnvConfig::bool(self::ALLOW_INSECURE_TLS_ENV)) {
                $this->logger->warning(
                    'UPnP: TLS peer verification disabled by operator opt-in ('
                    . self::ALLOW_INSECURE_TLS_ENV . ')'
                );
                $settings['ssl_verify_peer'] = false;
                $settings['ssl_verify_peer_name'] = false;
            }

            $client->set($settings);
            $client->setHeaders([
                'Host' => $host . ':' . $port,
                'Accept' => '*/*',
                'Connection' => 'close',
            ]);
            $ok = $client->execute($path);
            $body = $client->body;
            $client->close();

            if ($ok === false || $body === false || $body === null) {
                return null;
            }

            // Same byte ceiling as readResponseBounded(): Swoole buffers the body
            // itself, so an oversize reply is dropped here rather than handed on.
            if (is_string($body) && strlen($body) > LanEndpointGuard::MAX_RESPONSE_BYTES) {
                $this->logger->warning('UPnP: device response exceeded the size cap, dropping');
                return null;
            }

            return is_string($body) ? $body : null;
        }

        // Fallback to blocking fsockopen
        $sock = @fsockopen($host, $port, $errno, $errstr, 5);
        if ($sock === false) {
            return null;
        }

        $request = sprintf(
            "GET %s HTTP/1.1\r\nHost: %s:%d\r\nAccept: */*\r\nConnection: close\r\n\r\n",
            $path,
            $host,
            $port
        );
        @fwrite($sock, $request);

        $response = $this->readResponseBounded($sock);
        @fclose($sock);

        if ($response === null) {
            return null;
        }

        if (preg_match('/\r\n\r\n(.*)$/s', $response, $matches)) {
            return $matches[1];
        }

        return preg_replace('/^[^\r\n]*\r\n/', '', $response, 1);
    }

    /**
     * Resolves a controlURL against the pinned base URL.
     *
     * Secondary SSRF law: an <controlURL> read from the (already LAN-gated) description
     * must stay on the SAME host as that description. Relative values are joined onto the
     * base authority; an absolute value naming a different host (or a non-http(s) scheme)
     * is refused (null) rather than followed — a hostile gateway cannot aim the port-map
     * SOAP POST at an arbitrary host.
     */
    private function resolveUrl(string $base, string $relative): ?string
    {
        $sameHost = LanEndpointGuard::sameHostAbsolute($base, $relative);

        if ($sameHost !== null) {
            return $sameHost;
        }

        // A cross-host or non-http(s) absolute URL is dropped; only a scheme-less relative
        // path may be joined onto the base authority.
        if (LanEndpointGuard::normalizeHttpUrl($relative) !== null) {
            $this->logger->warning('UPnP: dropped controlURL on a foreign host');
            return null;
        }

        $parsed = @parse_url($base);
        if (!is_array($parsed) || !isset($parsed['host']) || !is_string($parsed['host'])) {
            return null;
        }

        $scheme = $parsed['scheme'] ?? 'http';
        $host = $parsed['host'];
        $port = isset($parsed['port']) && is_int($parsed['port']) ? ':' . $parsed['port'] : '';
        $path = $parsed['path'] ?? '/';

        if (str_starts_with($relative, '/')) {
            return $scheme . '://' . $host . $port . $relative;
        }

        $dir = dirname($path);
        if (!str_ends_with($dir, '/')) {
            $dir .= '/';
        }

        return $scheme . '://' . $host . $port . $dir . $relative;
    }

    /**
     * Finds the WAN IP connection service control URL from the device description.
     *
     * S-server-devices-17 r2: protected test seam (see fetchDeviceDescription).
     */
    protected function findWanIpConnectionService(string $descUrl): ?string
    {
        $parsed = @parse_url($descUrl);
        if (!is_array($parsed) || !isset($parsed['host']) || !is_string($parsed['host'])) {
            return null;
        }

        $port = isset($parsed['port']) && is_int($parsed['port']) ? $parsed['port'] : 80;
        $path = isset($parsed['path']) && is_string($parsed['path']) ? $parsed['path'] : '/';

        $content = $this->httpGet($parsed['host'], $port, $path);
        if ($content === null) {
            return null;
        }

        $control = self::extractWanIpControlUrl($content);

        return $control !== null ? $this->resolveUrl($descUrl, $control) : null;
    }

    /**
     * devices-025: controlURL of a structurally real WANIPConnection:1 service —
     * LAST match wins (the legacy chain preferred the gateway's final declaration).
     * The old regex bled across </service>, so a controlURL sitting outside any
     * WANIPConnection <service> could be harvested; here <serviceType> and
     * <controlURL> must both be DIRECT children of the same <service> element, and
     * the type must equal the URN (old /i → case-folded compare).
     */
    private static function extractWanIpControlUrl(string $body): ?string
    {
        $doc = self::parseDeviceXml($body);

        if ($doc === null) {
            return null;
        }

        $found = null;

        foreach (self::elementsNamed($doc, 'service') as $service) {
            $type = self::childByName($service, 'servicetype');

            if ($type === null || strtolower(trim((string) $type)) !== self::WAN_IP_SERVICE_TYPE) {
                continue;
            }

            $control = self::childByName($service, 'controlurl');

            if ($control === null) {
                continue;
            }

            $value = trim((string) $control);

            if ($value !== '') {
                $found = $value;
            }
        }

        return $found;
    }

    /**
     * Finds the WAN connection device control URL as fallback.
     *
     * S-server-devices-17 r2: protected test seam (see fetchDeviceDescription).
     */
    protected function findWanConnectionDevice(string $descUrl): ?string
    {
        $parsed = @parse_url($descUrl);
        if (!is_array($parsed) || !isset($parsed['host']) || !is_string($parsed['host'])) {
            return null;
        }

        $port = isset($parsed['port']) && is_int($parsed['port']) ? $parsed['port'] : 80;
        $path = isset($parsed['path']) && is_string($parsed['path']) ? $parsed['path'] : '/';

        $content = $this->httpGet($parsed['host'], $port, $path);
        if ($content === null) {
            return null;
        }

        $control = self::extractWanConnectionControlUrl($content);

        return $control !== null ? $this->resolveUrl($descUrl, $control) : null;
    }

    /**
     * devices-025: first <device> whose direct-child deviceType equals the exact
     * WANConnectionDevice:1 URN and whose direct-child serviceList holds a controlURL
     * (devices without one were skipped before and are skipped now). The old regex let
     * the serviceList bleed out of the device element; here both hops must be direct
     * children of the same device.
     */
    private static function extractWanConnectionControlUrl(string $body): ?string
    {
        $doc = self::parseDeviceXml($body);

        if ($doc === null) {
            return null;
        }

        foreach (self::elementsNamed($doc, 'device') as $device) {
            $type = self::childByName($device, 'devicetype');

            if ($type === null || strtolower(trim((string) $type)) !== self::WAN_CONNECTION_DEVICE_TYPE) {
                continue;
            }

            $serviceList = self::childByName($device, 'servicelist');

            if ($serviceList === null) {
                continue;
            }

            $control = self::firstDescendantValue($serviceList, 'controlurl');

            if ($control !== null) {
                return $control;
            }
        }

        return null;
    }

    /**
     * Performs an HTTP GET request and returns the body.
     */
    private function httpGet(string $host, int $port, string $path): ?string
    {
        return $this->asyncHttpGet($host, $port, $path);
    }

    /**
     * Sends a SOAP request over HTTP and returns the response body.
     *
     * S-server-devices-17 r2: protected test seam (see fetchDeviceDescription).
     */
    protected function soapRequest(string $url, string $action, string $body): ?string
    {
        $normalized = LanEndpointGuard::normalizeHttpUrl($url);
        $targetHost = $normalized !== null ? LanEndpointGuard::hostOf($normalized) : null;

        // The port-mapping SOAP POST must aim at a private LAN gateway host only.
        if (
            $normalized === null
            || $targetHost === null
            || LanEndpointGuard::isRefusedAddress($targetHost)
            || !LanEndpointGuard::isLanAddress($targetHost)
        ) {
            $this->logger->warning('UPnP: refused SOAP control request to a non-LAN host');
            return null;
        }

        $parsed = @parse_url($normalized);
        if (!is_array($parsed) || !isset($parsed['host'], $parsed['scheme'])) {
            return null;
        }

        $port = $parsed['port'] ?? ($parsed['scheme'] === 'https' ? 443 : 80);
        $path = $parsed['path'] ?? '/';

        $hostHeader = $parsed['host'];
        if ($port !== ($parsed['scheme'] === 'https' ? 443 : 80)) {
            $hostHeader .= ':' . $port;
        }

        $soapAction = 'urn:schemas-upnp-org:service:WANIPConnection:1#' . $action;

        $httpBody = 'POST ' . $path . ' HTTP/1.1' . "\r\n" .
            'Host: ' . $hostHeader . "\r\n" .
            'Content-Type: text/xml; charset="utf-8"' . "\r\n" .
            'SOAPACTION: "' . $soapAction . '"' . "\r\n" .
            'Content-Length: ' . strlen($body) . "\r\n" .
            'Connection: close' . "\r\n\r\n" . $body;

        $context = null;
        if ($parsed['scheme'] === 'https') {
            // M4: TLS to the gateway is peer- and name-verified against the system CA.
            // An IGD with a self-signed certificate will FAIL this and the mapping is
            // refused (PortForwardService then falls back to NAT-PMP) rather than the
            // port-forward POST being sent over an unauthenticated channel — the exact
            // host-header forgery / MITM the old verify_peer=false allowed on a control
            // path that mutates router config.
            $context = stream_context_create([
                'ssl' => [
                    'verify_peer' => true,
                    'verify_peer_name' => true,
                    'peer_name' => $parsed['host'],
                    'SNI_enabled' => true,
                ],
            ]);
        }

        $sock = @stream_socket_client(
            ($parsed['scheme'] === 'https' ? 'ssl://' : 'tcp://') . $parsed['host'] . ':' . $port,
            $errno,
            $errstr,
            5,
            STREAM_CLIENT_CONNECT,
            $context
        );

        if ($sock === false) {
            return null;
        }

        @fwrite($sock, $httpBody);

        $response = $this->readResponseBounded($sock);
        @fclose($sock);

        if ($response === null) {
            return null;
        }

        if (preg_match('/\r\n\r\n(.*)$/s', $response, $matches)) {
            return $matches[1];
        }

        return preg_replace('/^[^\r\n]*\r\n/', '', $response, 1);
    }

    /**
     * Extracts the external IP address from a GetExternalIPAddress SOAP response.
     */
    private function extractExternalIp(string $responseBody): ?string
    {
        $ipPattern = '/<NewExternalIPAddress>(\d+\.\d+\.\d+\.\d+)<\/NewExternalIPAddress>/i';
        if (preg_match($ipPattern, $responseBody, $matches)) {
            return $matches[1];
        }
        return null;
    }

    /**
     * Returns the local IP address of this machine.
     *
     * SH-007: the decision table lives in {@see LocalAddressProbe} — the four
     * byte-identical copies consolidated into one home. The two-step order
     * (scan, then this class's own probe) is kept, with one disclosed
     * error-path divergence (SH-007 R2): where an original returned null
     * without probing when the interface scan itself failed, this delegate
     * probes on — see the {@see LocalAddressProbe} class header for why. This
     * method remains as the surface the S197 containment family reflects into.
     */
    private function getLocalIpAddress(): ?string
    {
        $address = LocalAddressProbe::localInterfaceAddress();
        if ($address !== null) {
            return $address;
        }

        return $this->getLocalIpViaUdpSocket();
    }

    /**
     * Determines local IP by opening a UDP socket to 8.8.8.8:53.
     *
     * Delegates to {@see LocalAddressProbe::udpProbeAddress()} (SH-007); the
     * coroutine-branch socket construction still goes through this class's
     * {@see self::createCoroutineSocket()} seam.
     */
    private function getLocalIpViaUdpSocket(): ?string
    {
        return LocalAddressProbe::udpProbeAddress(
            fn (int $type): \Swoole\Coroutine\Socket => $this->createCoroutineSocket($type)
        );
    }

    /**
     * Constructs the coroutine socket used by {@see self::getLocalIpViaUdpSocket()}.
     *
     * ⚠ A SEAM, measured rather than assumed (S197): on swoole 6.2.1 / PHP 8.3.6 —
     * the dev box and the CI runner — nothing inside that try block can be
     * provoked into throwing. `connect()`, `getsockname()` and `close()` all
     * return false and set `errCode`; a double `close()` returns false; cancelling
     * the coroutine mid-connect returns false. And a genuinely failing `socket(2)`
     * (reproduced with `setrlimit(RLIMIT_NOFILE, 16)` via FFI, and again with an
     * invalid socket type) does not raise `Swoole\Coroutine\Socket\Exception` on
     * this build — it SIGSEGVs inside `new`, through an enclosing
     * `catch (\Throwable)`. So the widened catch could not otherwise be pinned by
     * any test, and an unpinned catch clause is exactly how the narrow one
     * survived. Overriding this method is how the test throws a real
     * `Swoole\Exception` at the line production throws it from.
     *
     * @param int $type Socket type, e.g. SOCK_DGRAM.
     */
    protected function createCoroutineSocket(int $type): \Swoole\Coroutine\Socket
    {
        // S434: routed through the construction guard — the two entry states S207
        // measured faulting inside `new` (invalid arguments, socket(2) EMFILE) are
        // refused as a typed CoroutineSocketConstructionRefused BEFORE any `new`.
        // Overriding this method remains the test seam: an override never reaches
        // the guard, exactly as it never reached the old bare construction.
        return CoroutineSocketGuard::create(AF_INET, $type, 0);
    }
}
