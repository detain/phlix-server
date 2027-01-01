<?php

/**
 * Phlix media server component: Hub.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub;

use Phlix\Common\Env\EnvConfig;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Network\PortForwardService;
use Phlix\Shared\Hub\ClaimRequest;
use Phlix\Shared\Hub\ClaimResponse;
use Phlix\Shared\Hub\HeartbeatDto;
use Phlix\Shared\Hub\LibraryRef;
use Phlix\Shared\Security\Base64Url;
use Throwable;

/**
 * Main orchestrator for server-to-hub communication.
 *
 * Handles the complete lifecycle:
 * 1. **Pairing** — initiates a claim request and polls for claim status.
 * 2. **Enrollment** — stores the enrollment JWT after successful claim.
 * 3. **Heartbeat** — sends periodic heartbeats to the hub.
 * 4. **JWKS** — exposes the server's public keys for hub JWT validation.
 * 5. **Re-enrollment** — automatically re-enrolls when the enrollment JWT expires.
 *
 * Heartbeat loop is managed by a Workerman timer and runs every 60 seconds.
 *
 * Trust posture (phlix-server-devices-012): hub-reported endpoints are
 * persisted-and-used values, so they are accepted ONLY when the host matches
 * the operator-dialed pairing origin (`persist-and-use` pinning); the
 * hub-assigned server ID is shape-gated before it reaches any URL path; and
 * cleartext pairing to a non-loopback hub fails closed (mirroring the
 * `PHLIX_HUB_JWKS_REQUIRE_TLS` opt-out posture of the JWKS fetch, here as
 * `PHLIX_HUB_PAIRING_REQUIRE_TLS`).
 *
 * @package Phlix\Hub
 * @since 0.11.0
 */
class HubClient
{
    private const PROTOCOL_VERSION = 'v1';
    private const HEARTBEAT_INTERVAL = 60;

    /**
     * Seconds after {@see startHeartbeatLoop()} before the FIRST heartbeat tick
     * (S40). Long enough for the fork's event loop to start turning, short
     * enough that a booted/restarted box reports live latency almost at once
     * instead of "no successful heartbeat recorded yet" for a whole interval.
     */
    private const FIRST_HEARTBEAT_DELAY = 2;
    private const ENROLLMENT_FILE = 'hub-enrollment.json';

    /**
     * Shape gate for hub-issued claim IDs before they reach a URL path.
     * Claim IDs are UUID-shaped opaque tokens; anything else (slashes, dot
     * segments, whitespace, control bytes) must never be interpolated into
     * the claim-poll path.
     */
    private const CLAIM_ID_PATTERN = '/^[A-Za-z0-9_-]+$/';

    /**
     * Shape gate for the hub-assigned server ID before it reaches a URL path.
     * Server IDs are UUID-shaped opaque tokens handed out by the hub; the
     * heartbeat and renew paths interpolate the stored value directly into
     * `/api/v1/servers/{id}/...`, so anything with slashes, dot segments,
     * whitespace, or control bytes must never reach the request line
     * (phlix-server-devices-012 — mirrors the claim-ID gate above).
     */
    private const SERVER_ID_PATTERN = '/^[A-Za-z0-9_-]+$/';

    /**
     * Claim-code validity window (seconds) the pairing flow assumes when the
     * hub reply omits it. The hub's own ClaimResponse mints 600 (master plan
     * §6); this is the server-side tolerance for the absent field, applied
     * BEFORE the shared parse so the one deliberate leniency stays visible.
     *
     * @see self::initiatePairing()
     */
    private const DEFAULT_CLAIM_EXPIRES_IN = 600;

    /** @var int Enrollment JWT lifetime in seconds (7 days). */
    private const ENROLLMENT_TTL = 604800;

    /**
     * TTL for the memoized hostname-candidate list (S-server-devices-15,
     * phlix-server-devices-006).
     *
     * Heartbeats fire every {@see self::HEARTBEAT_INTERVAL} seconds and the
     * claim path calls the same getter; recomputing candidates per beat re-ran
     * the STUN probe chain on every beat. The memo only costs up to this TTL of
     * staleness in what we advertise to the hub.
     */
    private const HOSTNAME_CANDIDATES_TTL_SECONDS = 300.0;

    /** @var Ed25519KeyManager Key manager instance. */
    private Ed25519KeyManager $keyManager;

    /** @var HttpClientInterface HTTP client for hub communication. */
    private HttpClientInterface $httpClient;

    /** @var StructuredLogger Logger instance. */
    private StructuredLogger $logger;

    /** @var string Directory where enrollment JSON is stored. */
    private string $configDir;

    /** @var int|null Workerman timer ID. */
    private ?int $heartbeatTimer = null;

    /** @var int|null Workerman timer ID of the armed (not yet fired) first tick. */
    private ?int $firstHeartbeatTimer = null;

    /** @var \DateTimeImmutable|null Last heartbeat attempt timestamp. */
    private ?\DateTimeImmutable $lastHeartbeatAttempt = null;

    /** @var \DateTimeImmutable|null Last successful heartbeat timestamp. */
    private ?\DateTimeImmutable $lastSuccessfulHeartbeat = null;

    /** @var int Number of consecutive heartbeat failures. */
    private int $consecutiveFailures = 0;

    /** @var int|null Round-trip latency (ms) of the last successful heartbeat. */
    private ?int $lastLatencyMs = null;

    /** @var int Monotonic hrtime nanoseconds at process start (for uptime calculation). */
    private int $processStartHrtimeNanos;

    /** @var string Server software version. */
    private string $serverVersion;

    /** @var PortForwardService|null Port forward service for hostname discovery. */
    private ?PortForwardService $portForwardService = null;

    /**
     * @var array<int, string>|null Memoized candidate list (S-server-devices-15);
     *                              null until first computation.
     */
    private ?array $hostnameCandidatesMemo = null;

    /** @var float|null Monotonic hrtime seconds at the last candidate computation. */
    private ?float $hostnameCandidatesMemoAt = null;

    /** @var string Configured public base URL (scheme+host); '' when no domain is set. */
    private string $publicUrl = '';

    /** @var int Renewal threshold in seconds (extracted from config in R5). */
    private int $renewalThreshold;

    /**
     * @var (\Closure(): list<array{library_id: string, library_name: string}>)|null
     *      Lazily returns this server's libraries to advertise in each heartbeat
     *      so the hub can cache them (server_libraries) and show them to the owner.
     *      Null leaves the heartbeat's `libraries` empty (backward compatible).
     */
    private ?\Closure $librariesProvider = null;

    /**
     * @var RelayStateStore|null Cross-process state store. When set, the
     *      heartbeat loop (running in the dedicated `phlix-hub-heartbeat` fork)
     *      persists its live state to `hub-heartbeat.state.json` after each tick
     *      so the HTTP worker's health endpoints can read it without touching
     *      this fork's memory or firing their own side-effecting heartbeat (S40).
     */
    private ?RelayStateStore $stateStore = null;

    /**
     * @var HubJwtValidatorInterface|null JWKS trust anchor bound to the stored
     *      enrollment. When supplied, {@see storeEnrollment()} invalidates the
     *      cached hub keys after persisting fresh enrollment material (the
     *      renewal-success wiring leg deferred by phlix-server-devices-013):
     *      enrollment rotation and JWKS cache state must not diverge, or the
     *      next hub JWT is verified against a key set the hub may already have
     *      rotated away. Null keeps the client inert (default construction,
     *      tests, and callers outside the DI wiring).
     */
    private ?HubJwtValidatorInterface $jwtValidator = null;

    /**
     * Creates a new HubClient.
     *
     * @param Ed25519KeyManager    $keyManager  Key manager for Ed25519 operations.
     * @param HttpClientInterface  $httpClient  HTTP client for hub API calls.
     * @param StructuredLogger $logger     Logger instance.
     * @param string                $configDir   Directory for enrollment storage.
     * @param string                $serverVersion Server software version string.
     * @param PortForwardService|null $portForwardService Port forward service for hostname discovery.
     * @param string                $publicUrl   Configured public base URL (scheme+host) advertised
     *                                            to the hub as a hostname candidate; '' when unset.
     * @param (\Closure(): list<array{library_id: string, library_name: string}>)|null $librariesProvider
     *                                            Returns the libraries to advertise in heartbeats; null = none.
     * @param int                   $renewalThreshold Seconds before expiry to trigger proactive
     *                                            enrollment renewal (R5: extracted from config).
     * @param RelayStateStore|null  $stateStore  Cross-process state store; when supplied, the
     *                                            heartbeat loop persists its state to
     *                                            `hub-heartbeat.state.json` for the health
     *                                            endpoints to read (S40). Optional — omitting it
     *                                            (e.g. in tests) simply disables the state write.
     * @param HubJwtValidatorInterface|null $jwtValidator
     *                                            JWKS trust anchor whose cached hub keys are
     *                                            invalidated after each successful enrollment
     *                                            store (phlix-server-devices-012/-013 wiring leg);
     *                                            null (default) disables the invalidation call.
     */
    public function __construct(
        Ed25519KeyManager $keyManager,
        HttpClientInterface $httpClient,
        StructuredLogger $logger,
        string $configDir,
        string $serverVersion = '0.11.0',
        ?PortForwardService $portForwardService = null,
        string $publicUrl = '',
        ?\Closure $librariesProvider = null,
        int $renewalThreshold = 518400,
        ?RelayStateStore $stateStore = null,
        ?HubJwtValidatorInterface $jwtValidator = null,
    ) {
        $this->keyManager = $keyManager;
        $this->httpClient = $httpClient;
        $this->logger = $logger;
        $this->configDir = $configDir;
        $this->serverVersion = $serverVersion;
        $this->portForwardService = $portForwardService;
        $this->publicUrl = $publicUrl;
        $this->librariesProvider = $librariesProvider;
        $this->processStartHrtimeNanos = hrtime(true);
        $this->renewalThreshold = $renewalThreshold;
        $this->stateStore = $stateStore;
        $this->jwtValidator = $jwtValidator;
    }

    /**
     * Initiates pairing by sending a claim request to the hub.
     *
     * Generates (or loads) the server's Ed25519 keypair and sends a
     * claim request. The returned claim code should be displayed to the
     * operator for entry on the hub's web portal.
     *
     * @param string $hubUrl     The hub's base URL (e.g. `https://hub.example.com`).
     * @param string $serverName Human-readable server name for the hub dashboard.
     *
     * @return ClaimInitiateResult The claim code, expiry, and claim ID.
     */
    public function initiatePairing(string $hubUrl, string $serverName): ClaimInitiateResult
    {
        $keyPair = $this->keyManager->getOrCreateKeyPair();
        $publicKeyJwk = $this->keyManager->getPublicKeyJwk();

        // Build the wire payload from the shared ClaimRequest DTO so the
        // server emits exactly the camelCase keys the hub parses with
        // ClaimRequest::fromPayload(). A hand-rolled snake_case array here
        // (server_name/public_keys/…) makes the hub reject the request with
        // 400 "Bad Request" ("serverName is required").
        $payload = (new ClaimRequest(
            serverName: $serverName,
            version: $this->serverVersion,
            publicKeysJwk: $publicKeyJwk,
            hostnameCandidates: array_values($this->getHostnameCandidates()),
            protocolVersion: self::PROTOCOL_VERSION,
        ))->toPayload();

        // Cleartext pairing to a non-loopback hub fails closed (the claim flow
        // hands the hub our public key and later accepts its enrollment JWT —
        // an on-path attacker could pair against its own hub and become our
        // trust anchor). Operator opt-out mirrors the JWKS-fetch posture from
        // phlix-server-devices-013; see requireTlsForPairing().
        $this->requireTlsForPairing($hubUrl, 'pairing');

        $this->logger->info('Initiating pairing with hub', [
            'hub_url' => $hubUrl,
            'server_name' => $serverName,
        ]);

        // Target the operator-supplied hub explicitly: the injected client is an
        // empty-base placeholder (PHLIX_HUB_URL is usually unset), so a bare path
        // would hit cURL with "No host part in the URL". Pass the absolute URL.
        $response = $this->httpClient->post(
            rtrim($hubUrl, '/') . '/api/v1/server-claims/new',
            $payload,
        );

        if (!$response->isSuccess()) {
            $errorCode = $response->getErrorCode() ?? 'UNKNOWN';
            $this->logger->error('Pairing initiation failed', [
                'hub_url' => $hubUrl,
                'status' => $response->statusCode,
                'error_code' => $errorCode,
            ]);
            throw new HubClientException(
                "Hub returned error: {$errorCode}",
                $response->statusCode,
                $errorCode,
            );
        }

        $body = $response->body;

        // LW-078: consume the shared ClaimResponse DTO instead of hand-parsing.
        // fromPayload() IS the wire contract — camelCase claimCode/claimId/
        // hubBaseUrl strings plus an int expiresIn, all required. The two
        // leniencies the pairing UX has always carried are expressed AROUND
        // the parse as pre-fill defaults (isset covers absent AND null, the
        // exact old behavior): a missing expiresIn assumes the 600s claim
        // window, a missing hubBaseUrl falls back to the URL we dialed. Every
        // other shape violation — absent or wrong-typed required field — now
        // throws instead of silently yielding '' claim codes; the old '' path
        // only deferred the failure into pollClaimStatus's INVALID_CLAIM_ID
        // gate (and the UI's unclaimable-code dead end). Callers already wrap
        // this in catch(Throwable) (AdminHubController pairing action,
        // scripts/pair-with-hub.php), so the failure lands in their error
        // envelope — no new wire codes.
        if (!isset($body['expiresIn'])) {
            $body['expiresIn'] = self::DEFAULT_CLAIM_EXPIRES_IN;
        }
        if (!isset($body['hubBaseUrl'])) {
            $body['hubBaseUrl'] = $hubUrl;
        }

        $claim = ClaimResponse::fromPayload($body);

        // Persist-and-use pinning: the claim reply's hub base URL is stored and
        // later dialed (heartbeat/renew), so a hub — or an on-path attacker on
        // an opted-out cleartext leg — advertising a different origin would
        // redirect enrollment traffic. Accept it only when the host matches the
        // operator-dialed pairing origin (phlix-server-devices-012). A reply
        // that omits the field keeps the pre-filled fallback above, which is
        // the dialed URL itself.
        if ($claim->hubBaseUrl !== '' && !self::sameHubHostAs($claim->hubBaseUrl, $hubUrl)) {
            throw new HubClientException(
                'Hub returned a base URL off the pairing origin: ' . substr($claim->hubBaseUrl, 0, 128),
                0,
                'HUB_ORIGIN_MISMATCH',
            );
        }

        return new ClaimInitiateResult(
            claimCode: $claim->claimCode,
            expiresIn: $claim->expiresIn,
            claimId: $claim->claimId,
            hubBaseUrl: $claim->hubBaseUrl,
        );
    }

    /**
     * Polls the hub for the current claim status.
     *
     * Used by the CLI pairing script to wait for the user to complete
     * the claim flow on the hub's web portal.
     *
     * @param string $claimId The claim ID from initiatePairing.
     * @param string $hubUrl  The hub base URL.
     *
     * @return ClaimStatusResult Current status (pending / claimed / expired).
     */
    public function pollClaimStatus(string $claimId, string $hubUrl): ClaimStatusResult
    {
        // The claim ID arrives from a (potentially hostile) hub response and is
        // interpolated into the poll URL path — parse it at this boundary so
        // only an opaque token-shaped ID can ever steer the request.
        if (preg_match(self::CLAIM_ID_PATTERN, $claimId) !== 1) {
            throw new HubClientException(
                'Invalid claim ID: must match [A-Za-z0-9_-]+, got: ' . substr($claimId, 0, 64),
                0,
                'INVALID_CLAIM_ID',
            );
        }

        // Cleartext claim-status polls hand us the enrollment JWT, so they fail
        // closed on non-loopback hubs exactly like pairing initiation does
        // (phlix-server-devices-012; see requireTlsForPairing()).
        $this->requireTlsForPairing($hubUrl, 'claim-status poll');

        // Absolute URL — the injected client has an empty placeholder base.
        $response = $this->httpClient->get(
            rtrim($hubUrl, '/') . "/api/v1/server-claims/{$claimId}",
        );

        $body = $response->body;
        $status = is_string($body['status'] ?? null) ? $body['status'] : 'unknown';

        if ($status === ClaimStatusResult::STATUS_CLAIMED) {
            $enrollmentJwt = is_string($body['enrollment_jwt'] ?? null) ? $body['enrollment_jwt'] : '';
            $hubJwksUrl = is_string($body['hub_jwks_url'] ?? null) ? $body['hub_jwks_url'] : '';
            $serverId = is_string($body['server_id'] ?? null) ? $body['server_id'] : '';

            // Shape-gate the hub-assigned server ID at this parse boundary —
            // callers persist it and it is interpolated into the heartbeat/renew
            // URL paths (phlix-server-devices-012; mirrors the claim-ID gate
            // above). Strict: a claimed reply without an opaque-token-shaped ID
            // is a hub misbehaving, not a state to propagate.
            if (preg_match(self::SERVER_ID_PATTERN, $serverId) !== 1) {
                throw new HubClientException(
                    'Invalid server ID: must match [A-Za-z0-9_-]+, got: ' . substr($serverId, 0, 64),
                    0,
                    'INVALID_SERVER_ID',
                );
            }

            // Persist-and-use pinning: the JWKS URL becomes the trust anchor's
            // fetch target, so it may only live on the pairing origin the
            // operator dialed (phlix-server-devices-012). An absent/empty field
            // stays tolerated here — AdminHubController already refuses bad
            // schemes and older hubs omit the field; the guards in
            // storeEnrollment() re-check at the persist boundary.
            if ($hubJwksUrl !== '' && !self::sameHubHostAs($hubJwksUrl, $hubUrl)) {
                throw new HubClientException(
                    'Hub returned a JWKS URL off the pairing origin: ' . substr($hubJwksUrl, 0, 128),
                    0,
                    'HUB_ORIGIN_MISMATCH',
                );
            }

            return new ClaimStatusResult(
                status: ClaimStatusResult::STATUS_CLAIMED,
                enrollmentJwt: $enrollmentJwt,
                hubJwksUrl: $hubJwksUrl,
                serverId: $serverId,
            );
        }

        if ($status === ClaimStatusResult::STATUS_EXPIRED) {
            return new ClaimStatusResult(
                status: ClaimStatusResult::STATUS_EXPIRED,
            );
        }

        return new ClaimStatusResult(
            status: ClaimStatusResult::STATUS_PENDING,
        );
    }

    /**
     * Stores the enrollment data after successful claim.
     *
     * Writes `hub-enrollment.json` to the config directory containing
     * the enrollment JWT, hub JWKS URL, server ID, and hub base URL.
     *
     * @param string $enrollmentJwt JWT from the hub's claim response.
     * @param string $hubJwksUrl    URL of the hub's JWKS document.
     * @param string $serverId     Hub-assigned server UUID.
     * @param string $hubBaseUrl    Hub's base URL for heartbeat.
     *
     * @return void
     *
     * @throws HubClientException If the server ID is not token-shaped, or the
     *                            JWKS URL lives on a different host than the
     *                            hub base URL it is persisted beside
     *                            (never-persist boundary for callers that take
     *                            the triple from a client, not from
     *                            pollClaimStatus — phlix-server-devices-012).
     */
    public function storeEnrollment(
        string $enrollmentJwt,
        string $hubJwksUrl,
        string $serverId,
        string $hubBaseUrl,
    ): void {
        // Never-persist boundary: the stored triple is what every later
        // heartbeat/renew request is built from, so re-check both the ID shape
        // and the origin pin here regardless of which call path arrived
        // (pollClaimStatus gates the same properties; the hub-complete admin
        // route and the CLI script can hand us raw client-supplied values).
        if (preg_match(self::SERVER_ID_PATTERN, $serverId) !== 1) {
            throw new HubClientException(
                'Invalid server ID: must match [A-Za-z0-9_-]+, got: ' . substr($serverId, 0, 64),
                0,
                'INVALID_SERVER_ID',
            );
        }

        if ($hubJwksUrl !== '' && !self::sameHubHostAs($hubJwksUrl, $hubBaseUrl)) {
            throw new HubClientException(
                'Hub returned a JWKS URL off the pairing origin: ' . substr($hubJwksUrl, 0, 128),
                0,
                'HUB_ORIGIN_MISMATCH',
            );
        }

        $data = [
            'enrollment_jwt' => $enrollmentJwt,
            'hub_jwks_url' => $hubJwksUrl,
            'server_id' => $serverId,
            'hub_base_url' => $hubBaseUrl,
            'enrolled_at' => time(),
        ];

        $path = $this->getEnrollmentPath();
        $dir = dirname($path);
        if (!is_dir($dir)) {
            // 0700: this directory holds the enrollment JWT (hub bearer token)
            // and the Ed25519 signing key sibling state — never world-readable.
            @mkdir($dir, 0700, true);
        }

        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            throw new \RuntimeException('Failed to encode enrollment JSON for: ' . $path);
        }

        $this->writeEnrollmentAtomically($json, $path, $dir);

        $this->logger->info('Enrollment stored', [
            'server_id' => $serverId,
            'hub_base_url' => $hubBaseUrl,
        ]);

        // Renewal-success wiring leg deferred by phlix-server-devices-013:
        // fresh enrollment material means the trust anchor may move with it, so
        // invalidate the cached hub keys (bounded ceiling + forced refetch on
        // next use). Best-effort by contract — a JWKS hiccup must never undo a
        // successfully persisted enrollment, so every Throwable degrades to a
        // warning and the old cache simply ages out under its own ceiling.
        if ($this->jwtValidator !== null) {
            try {
                $this->jwtValidator->refreshJwks();
            } catch (Throwable $e) {
                $this->logger->warning('JWKS invalidation after enrollment store failed', [
                    'exception' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Enforces the TLS posture for the pairing exchange (phlix-server-devices-012).
     *
     * Pairing is where the server hands the hub its public key and later trusts
     * the hub's enrollment JWT and its advertised endpoints; an http:// leg to a
     * non-loopback host exposes all of that to an on-path attacker. This FAILS
     * CLOSED (behavior change from the previous warn-only posture) unless the
     * operator opts out via `PHLIX_HUB_PAIRING_REQUIRE_TLS=0`, mirroring the
     * `PHLIX_HUB_JWKS_REQUIRE_TLS` knob shipped by phlix-server-devices-013 —
     * the opt-out downgrades to a warning and proceeds.
     *
     * @param string $hubUrl The operator-dialed hub URL.
     * @param string $action Human label for the refused action (log/message).
     *
     * @throws HubClientException With code CLEARTEXT_PAIRING_REFUSED when the
     *                            cleartext non-loopback leg is not opted out.
     */
    private function requireTlsForPairing(string $hubUrl, string $action): void
    {
        if (!HubUrlPolicy::isCleartextNonLoopback($hubUrl)) {
            return;
        }

        // phlix-server-devices-053: this knob and PHLIX_HUB_JWKS_REQUIRE_TLS
        // gate the two legs of ONE pairing, and each gate only ever named its
        // own. On a cleartext-exposed leg, read the pair together (the latch
        // makes it once per process) before answering for this leg, so a split
        // opt-out says so out loud. No verdict changes here — the throw and
        // proceed arms below are untouched, and so is their own warning.
        HubTlsPosture::warnIfSplit($this->logger);

        if (EnvConfig::boolOptOut('PHLIX_HUB_PAIRING_REQUIRE_TLS')) {
            throw new HubClientException(
                'Refusing ' . $action . ' over cleartext http:// to a non-loopback host'
                    . ' (set PHLIX_HUB_PAIRING_REQUIRE_TLS=0 to allow - not recommended)',
                0,
                'CLEARTEXT_PAIRING_REFUSED',
            );
        }

        $this->logger->warning(
            'Hub ' . $action . ' over cleartext http:// to a non-loopback host'
                . ' (allowed by PHLIX_HUB_PAIRING_REQUIRE_TLS=0 opt-out)',
            ['hub_url' => $hubUrl],
        );
    }

    /**
     * Host-only origin comparison for the persist-and-use pin above.
     *
     * Compares parsed hosts (brackets stripped, lower-cased) only — scheme and
     * port stay operator-chosen so reverse-proxied hubs (different port or
     * scheme advertised) keep working while a different HOST never passes. A URL
     * without a parseable host fails.
     */
    private static function sameHubHostAs(string $url, string $origin): bool
    {
        $host = parse_url($url, PHP_URL_HOST);
        $originHost = parse_url($origin, PHP_URL_HOST);
        if (!is_string($host) || $host === '' || !is_string($originHost) || $originHost === '') {
            return false;
        }

        return strtolower(trim($host, '[]')) === strtolower(trim($originHost, '[]'));
    }

    /**
     * Writes the enrollment JSON through a 0600-from-birth temp file, then
     * renames it into place.
     *
     * Mirrors {@see Ed25519KeyManager::writePrivateKeyAtomically()}:
     * `tempnam()` creates the file mode-0600 regardless of umask, so the
     * enrollment JWT is never world-readable between write and chmod —
     * closing the TOCTOU window the old file_put_contents()+chmod() pair left.
     *
     * @param string $json Serialized enrollment payload.
     * @param string $path Final enrollment file path.
     * @param string $dir  Directory of the final path (temp shares its fs).
     *
     * @throws \RuntimeException If the temp file cannot be created, written, or moved.
     */
    private function writeEnrollmentAtomically(string $json, string $path, string $dir): void
    {
        $tmp = @tempnam($dir, 'hub-enrollment-');
        if ($tmp === false) {
            throw new \RuntimeException('Failed to create temp enrollment file in: ' . $dir);
        }

        if (@file_put_contents($tmp, $json) === false) {
            @unlink($tmp);
            throw new \RuntimeException('Failed to write enrollment file: ' . $path);
        }

        @chmod($tmp, 0600);

        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException('Failed to move enrollment file into place: ' . $path);
        }
    }

    /**
     * Loads the stored enrollment, if any.
     *
     * @return StoredEnrollment|null The stored enrollment, or null if not enrolled.
     */
    public function loadEnrollment(): ?StoredEnrollment
    {
        $path = $this->getEnrollmentPath();
        if (!file_exists($path)) {
            return null;
        }

        $content = @file_get_contents($path);
        if ($content === false) {
            return null;
        }

        $data = json_decode($content, true);
        if (!is_array($data)) {
            return null;
        }

        /** @var array<string, mixed> $data */
        $data = $data;

        return new StoredEnrollment(
            enrollmentJwt: is_string($data['enrollment_jwt'] ?? null) ? $data['enrollment_jwt'] : '',
            hubJwksUrl: is_string($data['hub_jwks_url'] ?? null) ? $data['hub_jwks_url'] : '',
            serverId: is_string($data['server_id'] ?? null) ? $data['server_id'] : '',
            hubBaseUrl: is_string($data['hub_base_url'] ?? null) ? $data['hub_base_url'] : '',
            enrolledAt: is_int($data['enrolled_at'] ?? null) ? $data['enrolled_at'] : 0,
        );
    }

    /**
     * Returns the enrollment expiry date if the enrollment JWT can be decoded.
     *
     * @return \DateTimeImmutable|null The expiry DateTime or null if not enrolled or JWT invalid.
     */
    public function getEnrollmentExpiry(): ?\DateTimeImmutable
    {
        $enrollment = $this->loadEnrollment();
        if ($enrollment === null) {
            return null;
        }

        $parts = explode('.', $enrollment->enrollmentJwt);
        if (count($parts) !== 3) {
            return null;
        }

        $payload = $parts[1];
        $decoded = Base64Url::decode($payload, true);

        $data = json_decode($decoded, true);
        if (!is_array($data)) {
            return null;
        }

        $exp = is_int($data['exp'] ?? null) ? $data['exp'] : 0;
        if ($exp === 0) {
            return null;
        }

        return new \DateTimeImmutable('@' . $exp);
    }

    /**
     * Checks whether the enrollment JWT expires within the next 24 hours.
     *
     * Decodes the JWT payload (no signature validation — we trust the file)
     * and returns true when the 'exp' claim is less than 24 hours away.
     *
     * @return bool True if renewal is needed within 24 hours.
     */
    public function needsReEnrollment(): bool
    {
        $expiry = $this->getEnrollmentExpiry();
        if ($expiry === null) {
            return false;
        }

        $now = new \DateTimeImmutable();
        $threshold = $now->getTimestamp() + 86400;

        return $expiry->getTimestamp() < $threshold;
    }

    /**
     * Starts the background heartbeat loop.
     *
     * Registers a Workerman timer to call sendHeartbeat() every 60 seconds,
     * PLUS a one-shot {@see FIRST_HEARTBEAT_DELAY}-second timer for the very
     * first tick. Without that first tick the fork records nothing for a full
     * interval, so a freshly booted (or freshly restarted) box reported
     * `offline` / "No successful heartbeat recorded yet" for up to 60 s — and a
     * restarted box served the PRE-restart snapshot until the first tick landed.
     *
     * The first tick is scheduled rather than run inline because
     * `startHeartbeatLoop()` is called from the `phlix-hub-heartbeat` fork's
     * `onWorkerStart`, i.e. BEFORE that worker's event loop runs: an inline
     * {@see sendHeartbeat()} would cooperatively wait on a loop that is not
     * turning yet and record a spurious failure. A short delay puts the tick
     * inside the running loop.
     *
     * The heartbeat loop runs in the context of the Workerman worker.
     *
     * @return void
     */
    public function startHeartbeatLoop(): void
    {
        if ($this->heartbeatTimer !== null) {
            return;
        }

        $enrollment = $this->loadEnrollment();
        if ($enrollment === null) {
            $this->logger->warning('Cannot start heartbeat: not enrolled');
            return;
        }

        $this->httpClient = new HttpClient($enrollment->hubBaseUrl, $enrollment->enrollmentJwt);

        $this->heartbeatTimer = $this->scheduleTimer(
            self::HEARTBEAT_INTERVAL,
            function (): void {
                $this->performHeartbeatTick();
            },
            true,
        );

        // SH-002 (review server__asphp #5): the one-shot's id is tracked so a
        // stop() inside the first-tick window can cancel it; the callback
        // retires the slot first because Workerman deletes non-persistent
        // timers itself once they fire — cancelling the stale id afterwards
        // would be wrong.
        $this->firstHeartbeatTimer = $this->scheduleTimer(
            self::FIRST_HEARTBEAT_DELAY,
            function (): void {
                $this->firstHeartbeatTimer = null;
                $this->performHeartbeatTick();
            },
            false,
        );

        $this->logger->info('Heartbeat loop started', [
            'interval' => self::HEARTBEAT_INTERVAL,
            'first_tick_in' => self::FIRST_HEARTBEAT_DELAY,
        ]);
    }

    /**
     * Register a Workerman timer (seam: overridden in tests).
     *
     * `Workerman\Timer::add()` throws outside a running Workerman environment,
     * which is exactly where PHPUnit lives — so the heartbeat scheduling was
     * unreachable from the suite. Routing both timers through this one
     * protected method lets a test double record what was scheduled and drive
     * the callbacks, without changing production behaviour.
     *
     * @param float|int $interval   Seconds.
     * @param callable  $callback   Timer body.
     * @param bool      $persistent Whether the timer repeats.
     *
     * @return int|null The timer id, or null when no timer could be armed.
     */
    protected function scheduleTimer(float|int $interval, callable $callback, bool $persistent): ?int
    {
        return \Workerman\Timer::add($interval, $callback, [], $persistent);
    }

    /**
     * Cancel a Workerman timer (seam: overridden in tests).
     *
     * The counterpart of {@see scheduleTimer()}: every armed id is retired
     * through this one protected method so a test double can prove which
     * timers a stop actually cancelled (SH-002). `Workerman\Timer::del()`
     * tolerates unknown ids, matching the production behavior exactly.
     *
     * @param int $timerId Id previously returned by scheduleTimer().
     *
     * @return void
     */
    protected function cancelTimer(int $timerId): void
    {
        \Workerman\Timer::del($timerId);
    }

    /**
     * Runs one heartbeat tick: renew if due, send a heartbeat, update the
     * failure/latency counters, and persist the cross-process heartbeat state.
     *
     * Extracted from the {@see startHeartbeatLoop()} timer callback so the tick
     * can be exercised without a live Workerman event loop. Runs in the
     * dedicated `phlix-hub-heartbeat` fork. The round-trip latency is measured
     * with the monotonic `hrtime(true)` clock (never `microtime()`), and the
     * result is written to `hub-heartbeat.state.json` via {@see writeHeartbeatState()}
     * so the HTTP-worker health endpoints (S40) can read a fresh, side-effect-free
     * snapshot instead of firing their own heartbeat.
     *
     * @return void
     */
    private function performHeartbeatTick(): void
    {
        $this->lastHeartbeatAttempt = new \DateTimeImmutable();
        $this->reEnrollIfNeeded();

        $start = hrtime(true);
        $result = $this->sendHeartbeat();
        $elapsedMs = (int) round((hrtime(true) - $start) / 1_000_000);

        if ($result->ok) {
            $this->lastSuccessfulHeartbeat = $this->lastHeartbeatAttempt;
            $this->consecutiveFailures = 0;
            $this->lastLatencyMs = $elapsedMs;
        } else {
            ++$this->consecutiveFailures;
            // A failed request has no meaningful latency, so clear it rather
            // than report the time-to-error as if it were a healthy round-trip.
            $this->lastLatencyMs = null;
            // NOTE: HeartbeatResult carries no HTTP status — the former
            // 'http_status' key here logged the error-code string under a
            // wrong label; 'error_code' (and the message) already convey it.
            $this->logger->warning('Heartbeat failed', [
                'error' => $result->error,
                'error_code' => $result->errorCode,
                'consecutive_failures' => $this->consecutiveFailures,
            ]);
        }

        $this->writeHeartbeatState();
    }

    /**
     * Persist the current heartbeat state to the cross-process store (S40).
     *
     * No-op when no {@see RelayStateStore} was injected. The write is
     * best-effort (the store swallows I/O failures) so a state-write problem
     * can never disrupt the resident heartbeat fork.
     *
     * Emits exactly the keys the health endpoints expect:
     * `{lastHeartbeatAttempt, lastSuccessfulHeartbeat, consecutiveFailures,
     * lastLatencyMs}` (the store stamps `updatedAt`).
     *
     * @return void
     */
    private function writeHeartbeatState(): void
    {
        if ($this->stateStore === null) {
            return;
        }

        $this->stateStore->writeHeartbeatState([
            'lastHeartbeatAttempt' => $this->lastHeartbeatAttempt?->format('c'),
            'lastSuccessfulHeartbeat' => $this->lastSuccessfulHeartbeat?->format('c'),
            'consecutiveFailures' => $this->consecutiveFailures,
            'lastLatencyMs' => $this->lastLatencyMs,
            // S40 staleness gate: declare this fork's refresh cadence so a
            // reader can tell a frozen file (fork dead) from a fresh one
            // ({@see RelayStateStore::isStateStale()}). Without it a dead
            // heartbeat fork reads as `healthy` forever.
            'staleAfterSeconds' => self::HEARTBEAT_INTERVAL * 3,
        ]);
    }

    /**
     * Stops the background heartbeat loop.
     *
     * @return void
     */
    public function stopHeartbeatLoop(): void
    {
        $stopped = false;
        if ($this->heartbeatTimer !== null) {
            $this->cancelTimer($this->heartbeatTimer);
            $this->heartbeatTimer = null;
            $stopped = true;
        }
        if ($this->firstHeartbeatTimer !== null) {
            $this->cancelTimer($this->firstHeartbeatTimer);
            $this->firstHeartbeatTimer = null;
            $stopped = true;
        }
        if ($stopped) {
            $this->logger->info('Heartbeat loop stopped');
        }
    }

    /**
     * Get the HTTP client for hub communication.
     *
     * If not enrolled, returns the client without authentication.
     *
     * @return HttpClientInterface The HTTP client.
     */
    public function getHttpClient(): HttpClientInterface
    {
        return $this->httpClient;
    }

    /**
     * Sends a heartbeat to the hub.
     *
     * @return HeartbeatResult Success or failure with error details.
     */
    public function sendHeartbeat(): HeartbeatResult
    {
        $enrollment = $this->loadEnrollment();
        if ($enrollment === null) {
            return new HeartbeatResult(false, 'Not enrolled', 'NOT_ENROLLED');
        }

        // The enrollment file can predate this gate (or be edited by hand), and
        // server_id is interpolated straight into the heartbeat path below —
        // refuse to dial or to rebuild the enrollment-scoped client with a
        // non-token-shaped ID (phlix-server-devices-012).
        if (preg_match(self::SERVER_ID_PATTERN, $enrollment->serverId) !== 1) {
            return new HeartbeatResult(false, 'Enrollment file carries an invalid server_id', 'INVALID_SERVER_ID');
        }

        // Ensure the HTTP client targets the hub with the enrollment token.
        // The injected $this->httpClient is an empty-base placeholder; the
        // heartbeat LOOP swaps it for an enrollment-scoped client, but a DIRECT
        // call — e.g. the admin "Send heartbeat" button, which runs in the HTTP
        // worker where the loop never ran — would otherwise POST to the
        // base-less relative path below and fail with cURL "No host part in the
        // URL". Rebuild from the freshly-loaded enrollment (also picks up a
        // token renewed by reEnrollIfNeeded()). Only when the client is a real
        // HttpClient — a test-injected HttpClientInterface mock is left as-is.
        if ($this->httpClient instanceof HttpClient) {
            $this->httpClient = new HttpClient($enrollment->hubBaseUrl, $enrollment->enrollmentJwt);
        }

        // Build from the shared HeartbeatDto so the wire payload uses the
        // camelCase keys the hub parses with HeartbeatDto::fromPayload();
        // a snake_case array here is rejected with 400 "Bad Request"
        // ("serverId is required"). Since LW-067 the hub parses with
        // strictLibraries=true (phlix-hub ServerController: `fromPayload(
        // $request->body, true)`), which throws on any library entry lacking
        // a non-empty library_id/library_name. This producer satisfies that
        // contract by construction: collectLibraries() maps every entry
        // through LibraryRef::fromPayload() — the identical shape gate — and
        // degrades the WHOLE list to [] on any throw, so the hub never sees a
        // half-built entry. The pinned round-trip lives in HubClientTest::
        // test_sendHeartbeat_payload_round_trips_through_the_strict_hub_parser.
        $payload = (new HeartbeatDto(
            serverId: $enrollment->serverId,
            version: $this->serverVersion,
            timestamp: time(),
            uptimeSeconds: (int) round((hrtime(true) - $this->processStartHrtimeNanos) / 1_000_000_000),
            activeSessions: 0,
            activeTranscodes: 0,
            hostnameCandidates: array_values($this->getHostnameCandidates()),
            libraries: $this->collectLibraries(),
        ))->toPayload();

        try {
            $response = $this->httpClient->post("/api/v1/servers/{$enrollment->serverId}/heartbeat", $payload);

            if ($response->statusCode === 401) {
                $errorCode = $response->getErrorCode() ?? 'UNAUTHORIZED';
                return new HeartbeatResult(false, 'Enrollment token expired', $errorCode);
            }

            if (!$response->isSuccess()) {
                $errorCode = $response->getErrorCode() ?? 'HEARTBEAT_FAILED';
                return new HeartbeatResult(false, "Heartbeat failed: {$response->statusCode}", $errorCode);
            }

            return new HeartbeatResult(true);
        } catch (Throwable $e) {
            $this->logger->error('Heartbeat exception', ['exception' => $e->getMessage()]);
            return new HeartbeatResult(false, $e->getMessage(), 'NETWORK_ERROR');
        }
    }

    /**
     * Collects this server's libraries for the heartbeat payload (best-effort).
     *
     * The hub caches these in server_libraries so the owner's dashboard can list
     * them. A failure here must never break the heartbeat, so any error degrades
     * to an empty list.
     *
     * @return list<LibraryRef>
     */
    private function collectLibraries(): array
    {
        if ($this->librariesProvider === null) {
            return [];
        }
        try {
            return array_map(
                fn(array $item): LibraryRef => LibraryRef::fromPayload($item),
                ($this->librariesProvider)()
            );
        } catch (Throwable $e) {
            $this->logger->warning('Failed to collect libraries for heartbeat', ['exception' => $e->getMessage()]);
            return [];
        }
    }

    /**
     * Returns the server's public keys as JWK for the JWKS endpoint.
     *
     * Degrades gracefully (SV-4.16): a missing, unreadable, or malformed
     * signing key must never take down the public `/.well-known/jwks.json`
     * surface with an unhandled HTTP 500. If key loading throws, the failure is
     * logged at ERROR and an empty keyset is returned so the controller can
     * still serve a valid RFC 7517 `{"keys":[]}` with HTTP 200. A JWKS consumer
     * treats an empty set as "no keys published yet" and retries later.
     *
     * @return array<int, array<string, mixed>> Array of JWK maps (empty on key
     *                                          load failure).
     */
    public function getPublicKeysJwk(): array
    {
        try {
            return [$this->keyManager->getPublicKeyJwk()];
        } catch (Throwable $e) {
            $this->logger->error('Failed to build JWKS public key set; serving empty keyset', [
                'exception' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * Proactively renews the enrollment JWT before it expires.
     *
     * Called automatically before every heartbeat. The enrollment JWT has a
     * 7-day lifetime; once the enrollment is at least 6 days old (and thus
     * within ~1 day of expiry) this method renews it against the hub's
     * `POST /api/v1/servers/{serverId}/renew` endpoint. The renew call is
     * authenticated by the CURRENT (still-valid) JWT, which the active
     * {@see HttpClient} sends as a Bearer token, so renewal must succeed
     * BEFORE full expiry.
     *
     * If the enrollment is already fully expired the current JWT can no
     * longer authenticate a renew, so a one-time operator re-pair is
     * required; this method only logs a warning in that case.
     *
     * @return bool True if the enrollment was renewed; false otherwise.
     */
    public function reEnrollIfNeeded(): bool
    {
        $enrollment = $this->loadEnrollment();
        if ($enrollment === null) {
            return false;
        }

        // Proactively warn if enrollment is about to expire (within 24h).
        if ($this->needsReEnrollment()) {
            $expiry = $this->getEnrollmentExpiry();
            $this->logger->warning('Enrollment expiring soon; proactive renewal needed', [
                'server_id' => $enrollment->serverId,
                'expires_at' => $expiry?->format('c'),
            ]);
        }

        $age = time() - $enrollment->enrolledAt;

        // Already fully expired: the JWT can no longer authenticate the
        // renew call, so an operator re-pair is required.
        if ($age >= self::ENROLLMENT_TTL) {
            $this->logger->warning('Enrollment expired; re-enrollment required', [
                'server_id' => $enrollment->serverId,
                'enrolled_at' => $enrollment->enrolledAt,
            ]);

            return false;
        }

        // Not yet within the renewal window: nothing to do.
        if ($age < $this->renewalThreshold) {
            return false;
        }

        // Same path-shape law as sendHeartbeat(): a stored server_id that could
        // never be dialed safely must not reach the renew path either
        // (phlix-server-devices-012).
        if (preg_match(self::SERVER_ID_PATTERN, $enrollment->serverId) !== 1) {
            $this->logger->warning('Cannot renew enrollment: invalid server_id on disk', [
                'server_id' => substr($enrollment->serverId, 0, 64),
            ]);

            return false;
        }

        // Within ~1 day of expiry: renew while the current JWT is still valid.
        try {
            $response = $this->httpClient->post(
                "/api/v1/servers/{$enrollment->serverId}/renew",
                [],
            );

            if (!$response->isSuccess()) {
                $this->logger->warning('Enrollment renewal failed', [
                    'server_id' => $enrollment->serverId,
                    'status' => $response->statusCode,
                    'error_code' => $response->getErrorCode() ?? 'UNKNOWN',
                ]);

                return false;
            }

            $body = $response->body;
            // Mirror the claim flow's enrollment_jwt parsing (snake_case).
            $newJwt = is_string($body['enrollment_jwt'] ?? null) ? $body['enrollment_jwt'] : '';
            if ($newJwt === '') {
                $this->logger->warning('Enrollment renewal response missing enrollment_jwt', [
                    'server_id' => $enrollment->serverId,
                ]);

                return false;
            }

            // Persist the fresh enrollment via the same path storeEnrollment()
            // uses; storeEnrollment() resets enrolled_at to time().
            $this->storeEnrollment(
                $newJwt,
                $enrollment->hubJwksUrl,
                $enrollment->serverId,
                $enrollment->hubBaseUrl,
            );

            // Rebuild the HTTP client with the renewed JWT (mirrors the
            // heartbeat loop's construction in startHeartbeatLoop()).
            $this->httpClient = new HttpClient($enrollment->hubBaseUrl, $newJwt);

            $this->logger->info('Enrollment renewed', [
                'server_id' => $enrollment->serverId,
            ]);

            return true;
        } catch (Throwable $e) {
            $this->logger->warning('Enrollment renewal exception', [
                'server_id' => $enrollment->serverId,
                'exception' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Returns the current heartbeat status for admin visibility.
     *
     * @return array{
     *     lastHeartbeatAttempt: string|null,
     *     lastSuccessfulHeartbeat: string|null,
     *     consecutiveFailures: int,
     *     lastLatencyMs: int|null,
     *     enrollmentExpiresAt: string|null,
     *     isEnrolled: bool
     * }
     */
    public function getStatus(): array
    {
        return [
            'lastHeartbeatAttempt' => $this->lastHeartbeatAttempt?->format('c'),
            'lastSuccessfulHeartbeat' => $this->lastSuccessfulHeartbeat?->format('c'),
            'consecutiveFailures' => $this->consecutiveFailures,
            'lastLatencyMs' => $this->lastLatencyMs,
            'enrollmentExpiresAt' => $this->getEnrollmentExpiry()?->format('c'),
            'isEnrolled' => $this->loadEnrollment() !== null,
        ];
    }

    /**
     * Returns the enrollment file path.
     *
     * @return string Absolute path to hub-enrollment.json.
     */
    private function getEnrollmentPath(): string
    {
        return rtrim($this->configDir, '/') . '/' . self::ENROLLMENT_FILE;
    }

    /**
     * Returns a list of hostnames/IPs the server believes it is reachable at.
     *
     * @return array<int, string> List of candidate URLs.
     */
    private function getHostnameCandidates(): array
    {
        // Memoized across beats (S-server-devices-15, phlix-server-devices-006):
        // heartbeats fire every 60s and the port-forward leg of this list probes
        // STUN + tests port accessibility — blocking network I/O. Serve the last
        // computation until its TTL lapses; the hrtime clock is monotonic, so a
        // wall-clock jump can neither expire the memo early nor keep it fresh.
        $now = hrtime(true) / 1e9;
        if (
            $this->hostnameCandidatesMemo !== null
            && $this->hostnameCandidatesMemoAt !== null
            && ($now - $this->hostnameCandidatesMemoAt) < self::HOSTNAME_CANDIDATES_TTL_SECONDS
        ) {
            return $this->hostnameCandidatesMemo;
        }

        $candidates = [];

        // The configured public URL (from PHLIX_DOMAIN via config/hub.php) is the
        // most reliable candidate: under the Workerman daemon the $_SERVER vars
        // below are empty, so without this the hub records no reachable hostname.
        if ($this->publicUrl !== '') {
            $candidates[] = $this->publicUrl;
        }

        $serverName = $_SERVER['SERVER_NAME'] ?? null;
        if (!empty($serverName) && is_string($serverName)) {
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $serverPort = $_SERVER['SERVER_PORT'] ?? null;
            $defaultPort = $scheme === 'https' ? 443 : 80;
            $port = is_string($serverPort) ? (int) $serverPort : $defaultPort;
            $candidates[] = $scheme . '://' . $serverName . ':' . $port;
        }

        $serverAddr = $_SERVER['SERVER_ADDR'] ?? null;
        if (!empty($serverAddr) && is_string($serverAddr)) {
            $scheme = 'http';
            $port = is_string($_SERVER['SERVER_PORT'] ?? null) ? (int) $_SERVER['SERVER_PORT'] : 8096;
            $candidates[] = $scheme . '://' . $serverAddr . ':' . $port;
        }

        if ($this->portForwardService !== null) {
            $pfCandidates = $this->portForwardService->discoverHostnameCandidates();
            foreach ($pfCandidates as $candidate) {
                $candidates[] = $candidate['url'];
            }
        }

        // The hub rejects the whole payload on one malformed entry; drop them here.
        $filtered = array_values(array_unique(HostnameCandidateSanitizer::filter($candidates)));
        $this->hostnameCandidatesMemo = $filtered;
        $this->hostnameCandidatesMemoAt = $now;

        return $filtered;
    }
}
