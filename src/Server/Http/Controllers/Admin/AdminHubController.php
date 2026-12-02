<?php

/**
 * Phlix media server component: Admin.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Server\Http\Controllers\Admin;

use Phlix\Common\Env\EnvConfig;
use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Hub\HubApplication;
use Phlix\Hub\HubClient;
use Phlix\Hub\RelayStateStore;
use Phlix\Hub\SubdomainClient;
use Phlix\Network\PortForwardService;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\Response;
use Psr\Container\ContainerInterface;
use Throwable;

/**
 * Admin JSON API for remote access management (hub pairing, subdomain, relay tunnel, port-forward).
 *
 * All 16 endpoints are gated by {@see \Phlix\Server\Http\Middleware\AdminMiddleware}
 * (registered in {@see \Phlix\Server\Core\Application::loadHubAdminRoutes()});
 * non-admin callers receive a JSON 401/403 from the middleware. This controller assumes
 * it only runs for authenticated admins.
 *
 * Route group prefix: /api/v1/admin/remote
 *
 * @package Phlix\Server\Http\Controllers\Admin
 * @since 2.3
 */
final class AdminHubController
{
    /** @var ContainerInterface|null PSR-11 container. */
    private ?ContainerInterface $container;

    /** @var string Config directory for JSON state files. */
    private string $configDir;

    /**
     * Port-forward service seam (S-server-devices-15 / outside-group finding R-006
     * folded here WITH DISCLOSURE): an injected instance wins over the raw-`new`
     * default built in {@see self::makePortForwardService()}. The http lane's DI
     * provider wiring for this service had not landed when this step ran, so all
     * four port-forward endpoints were consolidated into that single seam
     * instead of each carrying its own `new PortForwardService(...)`; when DI
     * wiring lands it targets this seam (inject here, delete the raw-new branch).
     */
    private ?PortForwardService $injectedPortForwardService;

    /**
     * @param ContainerInterface|null $container PSR-11 container (optional for testing).
     * @param string                  $configDir ABSOLUTE config directory for JSON
     *                                           state files; `''` selects the repo
     *                                           `config/` derived from this file's
     *                                           location (S211). A relative or
     *                                           all-slashes value throws.
     * @param PortForwardService|null $portForwardService optional service seam for
     *                                                    tests/DI (R-006); `null`
     *                                                    keeps the raw-new default
     *                                                    of {@see self::makePortForwardService()}.
     */
    public function __construct(
        ?ContainerInterface $container = null,
        string $configDir = '',
        ?PortForwardService $portForwardService = null
    ) {
        $this->container = $container;
        $this->injectedPortForwardService = $portForwardService;
        // S211: this controller is the SOLE writer of the operator relay
        // kill-switch (relay-control.json). A relative dir would @mkdir a stray
        // ./config/ wherever the process started and the relay fork would never
        // see the toggle. Empty → documented absolute default (repo config/,
        // derived from this file's location — same trick as HealthController);
        // a non-empty RELATIVE value is refused loudly, never resolved CWD-wise,
        // and so is the filesystem root itself — it is never this dir.
        if ($configDir === '') {
            $configDir = dirname(__DIR__, 5) . '/config';
        } elseif (!str_starts_with($configDir, '/')) {
            throw new \InvalidArgumentException(
                "AdminHubController \$configDir must be an absolute path; got relative '{$configDir}'."
            );
        } elseif (rtrim($configDir, '/') === '') {
            throw new \InvalidArgumentException(
                "AdminHubController \$configDir must name a directory, not the filesystem root; got '{$configDir}'."
            );
        }

        $this->configDir = $configDir;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Hub pairing (6 endpoints)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Returns current hub enrollment status.
     *
     * GET /api/v1/admin/remote/hub/status
     *
     * @param Request              $request The HTTP request (unused).
     * @param array<string, string> $params  Path parameters (unused).
     *
     * @return Response JSON {paired, serverId, hubUrl, enrolledAt, lastHeartbeat,
     *   consecutiveFailures, enrollmentExpiresAt, isEnrolled}.
     */
    public function hubStatus(Request $request, array $params): Response
    {
        try {
            $enrollment = $this->getHubEnrollment();
            if ($enrollment === null) {
                return (new Response())->json([
                    'paired' => false,
                ]);
            }

            $heartbeatStatus = $this->getHeartbeatStatus();

            return (new Response())->json([
                'paired' => true,
                'serverId' => $enrollment['server_id'] ?? null,
                'hubUrl' => $enrollment['hub_base_url'] ?? null,
                'enrolledAt' => isset($enrollment['enrolled_at']) && is_int($enrollment['enrolled_at'])
                    ? date('c', $enrollment['enrolled_at'])
                    : null,
                'lastHeartbeat' => $heartbeatStatus['lastSuccessfulHeartbeat'],
                'consecutiveFailures' => $heartbeatStatus['consecutiveFailures'],
                'enrollmentExpiresAt' => $heartbeatStatus['enrollmentExpiresAt'],
                'isEnrolled' => $heartbeatStatus['isEnrolled'],
            ]);
        } catch (Throwable $e) {
            return (new Response())->status(500)->json([
                'success' => false,
                'message' => 'Failed to load hub status.',
            ]);
        }
    }

    /**
     * Initiates hub pairing.
     *
     * POST /api/v1/admin/remote/hub/pair
     *
     * @param Request              $request The HTTP request.
     * @param array<string, string> $params  Path parameters (unused).
     *
     * @return Response JSON { success: true, serverId, hubUrl } or error.
     */
    public function hubPair(Request $request, array $params): Response
    {
        try {
            $hubClient = $this->getHubClient();
            $body = $request->body;
            $hubUrl = is_string($body['hubUrl'] ?? null) ? $body['hubUrl'] : '';
            $serverName = is_string($body['serverName'] ?? null) ? $body['serverName'] : 'Phlix Server';

            if ($hubUrl === '') {
                // Try to get hub URL from existing config
                $enrollment = $this->getHubEnrollment();
                $configHubUrl = $enrollment['hub_base_url'] ?? null;
                if ($enrollment !== null && is_string($configHubUrl) && $configHubUrl !== '') {
                    $hubUrl = $configHubUrl;
                }
            }

            if ($hubUrl === '') {
                return (new Response())->status(400)->json([
                    'success' => false,
                    'message' => 'Hub URL is required.',
                ]);
            }

            if (!\Phlix\Hub\HubUrlPolicy::isHttpScheme($hubUrl)) {
                return (new Response())->status(400)->json([
                    'success' => false,
                    'message' => 'Hub URL must be an http:// or https:// URL.',
                ]);
            }

            $result = $hubClient->initiatePairing($hubUrl, $serverName);

            return (new Response())->json([
                'success' => true,
                'serverId' => '', // Not available until claim is complete
                'hubUrl' => $hubUrl,
                'claimCode' => $result->claimCode,
                'claimId' => $result->claimId,
                'expiresIn' => $result->expiresIn,
            ]);
        } catch (Throwable $e) {
            return $this->internalFailure('hub pair', 'Failed to start hub pairing.', $e);
        }
    }

    /**
     * Polls for claim completion.
     *
     * POST /api/v1/admin/remote/hub/poll
     *
     * @param Request              $request The HTTP request.
     * @param array<string, string> $params  Path parameters (unused).
     *
     * @return Response JSON { success: true, token } or { success: false, message }.
     */
    public function hubPoll(Request $request, array $params): Response
    {
        try {
            $hubClient = $this->getHubClient();
            $body = $request->body;
            $claimId = is_string($body['claimId'] ?? null) ? $body['claimId'] : '';
            $hubUrl = is_string($body['hubUrl'] ?? null) ? $body['hubUrl'] : '';

            if ($claimId === '') {
                return (new Response())->status(400)->json([
                    'success' => false,
                    'message' => 'Claim ID is required.',
                ]);
            }

            if ($hubUrl === '') {
                $enrollment = $this->getHubEnrollment();
                $configHubUrl = $enrollment['hub_base_url'] ?? null;
                if (is_string($configHubUrl) && $configHubUrl !== '') {
                    $hubUrl = $configHubUrl;
                }
            }

            if ($hubUrl === '') {
                return (new Response())->status(400)->json([
                    'success' => false,
                    'message' => 'Hub URL is required.',
                ]);
            }

            $result = $hubClient->pollClaimStatus($claimId, $hubUrl);

            if ($result->status === 'claimed') {
                // Persist the enrollment server-side NOW. The hub deletes the
                // one-time claim the instant it returns the JWT, so relying on a
                // separate client `/complete` call is lossy (a missing field or
                // closed tab strands the pairing — the claim is already gone and
                // cannot be re-polled). Storing here makes the poll atomic and
                // robust for any client; `/complete` remains for back-compat and
                // is now idempotent.
                $enrollmentJwt = $result->enrollmentJwt ?? '';
                $resultJwksUrl = $result->hubJwksUrl ?? '';
                $resultServerId = $result->serverId ?? '';

                // The JWKS URL comes from the hub's response: refuse to persist a
                // non-http(s) value (an empty one is tolerated — older hubs omit
                // it), mirroring hubComplete()'s scheme gate. HubJwtValidator also
                // refuses such a URL at fetch time; this keeps it off disk at all.
                if ($resultJwksUrl !== '' && !\Phlix\Hub\HubUrlPolicy::isHttpScheme($resultJwksUrl)) {
                    return (new Response())->status(502)->json([
                        'success' => false,
                        'message' => 'Hub returned an invalid JWKS URL; it must be an http:// or https:// URL.',
                    ]);
                }

                $hubClient->storeEnrollment($enrollmentJwt, $resultJwksUrl, $resultServerId, $hubUrl);

                return (new Response())->json([
                    'success' => true,
                    'paired' => true,
                    'token' => $enrollmentJwt,
                    'hubJwksUrl' => $resultJwksUrl,
                    'serverId' => $resultServerId,
                ]);
            }

            if ($result->status === 'expired') {
                return (new Response())->json([
                    'success' => false,
                    'message' => 'Claim has expired.',
                ]);
            }

            return (new Response())->json([
                'success' => false,
                'message' => 'Claim is still pending.',
            ]);
        } catch (Throwable $e) {
            return $this->internalFailure('hub poll', 'Failed to poll claim status.', $e);
        }
    }

    /**
     * Completes hub pairing by storing enrollment.
     *
     * POST /api/v1/admin/remote/hub/complete
     *
     * @param Request              $request The HTTP request.
     * @param array<string, string> $params  Path parameters (unused).
     *
     * @return Response JSON { success: true }.
     */
    public function hubComplete(Request $request, array $params): Response
    {
        try {
            $hubClient = $this->getHubClient();
            $body = $request->body;
            $enrollmentJwt = is_string($body['enrollmentJwt'] ?? null) ? $body['enrollmentJwt'] : '';
            $hubJwksUrl = is_string($body['hubJwksUrl'] ?? null) ? $body['hubJwksUrl'] : '';
            $serverId = is_string($body['serverId'] ?? null) ? $body['serverId'] : '';
            $hubUrl = is_string($body['hubUrl'] ?? null) ? $body['hubUrl'] : '';

            // Idempotent: hubPoll() now stores the enrollment as soon as the
            // claim is consumed, so by the time a (possibly older) client calls
            // /complete the server may already be enrolled. Older clients also
            // send an empty hubJwksUrl (the poll response historically omitted
            // it). In either case, if we are already enrolled, report success
            // rather than 400 on the missing field.
            if ($hubClient->loadEnrollment() !== null) {
                return (new Response())->json(['success' => true]);
            }

            if ($enrollmentJwt === '' || $hubJwksUrl === '' || $serverId === '' || $hubUrl === '') {
                return (new Response())->status(400)->json([
                    'success' => false,
                    'message' => 'Enrollment JWT, hub JWKS URL, server ID, and hub URL are required.',
                ]);
            }

            if (
                !\Phlix\Hub\HubUrlPolicy::isHttpScheme($hubUrl)
                || !\Phlix\Hub\HubUrlPolicy::isHttpScheme($hubJwksUrl)
            ) {
                return (new Response())->status(400)->json([
                    'success' => false,
                    'message' => 'Hub URL and hub JWKS URL must be http:// or https:// URLs.',
                ]);
            }

            $hubClient->storeEnrollment($enrollmentJwt, $hubJwksUrl, $serverId, $hubUrl);

            return (new Response())->json([
                'success' => true,
            ]);
        } catch (Throwable $e) {
            return $this->internalFailure('hub complete', 'Failed to complete hub pairing.', $e);
        }
    }

    /**
     * Unenrolls from the hub.
     *
     * POST /api/v1/admin/remote/hub/unenroll
     *
     * @param Request              $request The HTTP request (unused).
     * @param array<string, string> $params  Path parameters (unused).
     *
     * @return Response JSON { success: true } (also when nothing was enrolled),
     *   or the fixed-copy 500 { success: false } when an enrollment file is in
     *   place but could not be removed.
     */
    public function hubUnenroll(Request $request, array $params): Response
    {
        try {
            $enrollmentPath = $this->configDir . '/hub-enrollment.json';
            // Honest unlink: a REFUSED removal must not report success. The
            // re-stat after the false return keeps concurrent-deletion benign
            // (absent now == already unenrolled) while a real refusal (locked
            // directory, read-only mount, a non-file in the file's place)
            // throws — routed by the existing catch through internalFailure():
            // fixed-copy 500 on the wire, cause incl. error_get_last() in the
            // HTTP channel log only (zero new wire codes).
            if (file_exists($enrollmentPath) && @unlink($enrollmentPath) === false && file_exists($enrollmentPath)) {
                $lastError = error_get_last();
                throw new \RuntimeException(
                    'Hub enrollment file could not be removed at ' . $enrollmentPath
                    . (is_array($lastError) ? ': ' . $lastError['message'] : '')
                );
            }

            return (new Response())->json([
                'success' => true,
            ]);
        } catch (Throwable $e) {
            return $this->internalFailure('hub unenroll', 'Failed to unenroll from the hub.', $e);
        }
    }

    /**
     * Sends a hub heartbeat.
     *
     * POST /api/v1/admin/remote/hub/heartbeat
     *
     * @param Request              $request The HTTP request (unused).
     * @param array<string, string> $params  Path parameters (unused).
     *
     * @return Response JSON { success: true, receivedAt }.
     */
    public function hubHeartbeat(Request $request, array $params): Response
    {
        try {
            $hubClient = $this->getHubClient();
            $result = $hubClient->sendHeartbeat();

            if (!$result->ok) {
                return (new Response())->status(409)->json([
                    'success' => false,
                    'message' => $result->error ?? 'Heartbeat failed.',
                ]);
            }

            return (new Response())->json([
                'success' => true,
                'receivedAt' => date('c'),
            ]);
        } catch (Throwable $e) {
            return $this->internalFailure('hub heartbeat', 'Failed to send hub heartbeat.', $e);
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Subdomain (3 endpoints)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Returns current subdomain status.
     *
     * GET /api/v1/admin/remote/subdomain/status
     *
     * @param Request              $request The HTTP request (unused).
     * @param array<string, string> $params  Path parameters (unused).
     *
     * @return Response JSON { claimed, subdomain, fqdn, certPath, keyPath }.
     */
    public function subdomainStatus(Request $request, array $params): Response
    {
        try {
            $config = $this->getSubdomainConfig();
            if ($config === null) {
                return (new Response())->json([
                    'claimed' => false,
                ]);
            }

            return (new Response())->json([
                'claimed' => true,
                'subdomain' => $config['subdomain'] ?? null,
                'fqdn' => $config['fqdn'] ?? null,
                'certPath' => $config['cert_path'] ?? null,
                'keyPath' => $config['key_path'] ?? null,
            ]);
        } catch (Throwable $e) {
            return (new Response())->status(500)->json([
                'success' => false,
                'message' => 'Failed to load subdomain status.',
            ]);
        }
    }

    /**
     * Claims a subdomain.
     *
     * POST /api/v1/admin/remote/subdomain/claim
     *
     * @param Request              $request The HTTP request (unused).
     * @param array<string, string> $params  Path parameters (unused).
     *
     * @return Response JSON { success: true, subdomain, fqdn } or 409 if already claimed.
     */
    public function subdomainClaim(Request $request, array $params): Response
    {
        try {
            // Check if already claimed
            $existingConfig = $this->getSubdomainConfig();
            if ($existingConfig !== null) {
                return (new Response())->status(409)->json([
                    'success' => false,
                    'message' => 'Subdomain already claimed.',
                ]);
            }

            $subdomainClient = $this->getSubdomainClient();
            $result = $subdomainClient->claimSubdomain();

            if ($result === null) {
                return (new Response())->status(500)->json([
                    'success' => false,
                    'message' => 'Failed to claim subdomain.',
                ]);
            }

            return (new Response())->json([
                'success' => true,
                'subdomain' => $result->subdomain,
                'fqdn' => $result->fqdn,
            ]);
        } catch (Throwable $e) {
            return $this->internalFailure('subdomain claim', 'Failed to claim subdomain.', $e);
        }
    }

    /**
     * Releases the subdomain.
     *
     * POST /api/v1/admin/remote/subdomain/release
     *
     * @param Request              $request The HTTP request (unused).
     * @param array<string, string> $params  Path parameters (unused).
     *
     * @return Response JSON { success: true } or 409 if not claimed.
     */
    public function subdomainRelease(Request $request, array $params): Response
    {
        try {
            // Check if not claimed
            $existingConfig = $this->getSubdomainConfig();
            if ($existingConfig === null) {
                return (new Response())->status(409)->json([
                    'success' => false,
                    'message' => 'Subdomain not claimed.',
                ]);
            }

            $subdomainClient = $this->getSubdomainClient();
            $released = $subdomainClient->releaseSubdomain();

            if (!$released) {
                return (new Response())->status(500)->json([
                    'success' => false,
                    'message' => 'Failed to release subdomain.',
                ]);
            }

            return (new Response())->json([
                'success' => true,
            ]);
        } catch (Throwable $e) {
            return $this->internalFailure('subdomain release', 'Failed to release subdomain.', $e);
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Relay tunnel (4 endpoints)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Returns current relay tunnel status.
     *
     * GET /api/v1/admin/remote/relay/status
     *
     * The real tunnel runs in a SEPARATE forked process (`phlix-relay-tunnel`),
     * which is the sole writer of `relay-tunnel.state.json` (S38). This HTTP
     * worker reads that file — the honest, cross-process live status — instead
     * of the never-started container-local relay consumer copy, and without the
     * blocking process-probe / log-scrape the previous implementation ran in the
     * event loop (S39).
     *
     * @param Request              $request The HTTP request (unused).
     * @param array<string, string> $params  Path parameters (unused).
     *
     * @return Response JSON { connected, active, reconnectAttempts, activeSessions,
     *   lastDisconnectTime, lastConnectError, lastConnectErrorAt, disabled,
     *   enrolled, stale, updatedAt, endpoint, establishedAt }.
     */
    public function relayStatus(Request $request, array $params): Response
    {
        try {
            // Staleness-gated read (S40): the relay fork's state file survives a
            // crash/SIGKILL, so a raw read would keep reporting `connected: true`
            // forever after the fork died. The gate only ever downgrades.
            $state = $this->getRelayStateStore()->readLiveRelayState();

            // `disabled` reflects what will actually take effect on reload: the
            // persisted operator kill-switch OR the env var. `enrolled` and the
            // kill-switch are the REAL levers the UI reframe surfaces.
            $disabled = $this->relayEnvDisabled() || $this->getRelayStateStore()->isRelayDisabled();
            $enrolled = $this->getHubEnrollment() !== null;

            $updatedAt = isset($state['updatedAt']) && is_string($state['updatedAt'])
                ? $state['updatedAt'] : null;

            return (new Response())->json([
                'connected' => ($state['connected'] ?? false) === true,
                'active' => ($state['active'] ?? false) === true,
                'reconnectAttempts' => isset($state['reconnectAttempts']) && is_int($state['reconnectAttempts'])
                    ? $state['reconnectAttempts'] : 0,
                'activeSessions' => isset($state['activeSessions']) && is_int($state['activeSessions'])
                    ? $state['activeSessions'] : 0,
                'lastDisconnectTime' => isset($state['lastDisconnectTime']) && is_string($state['lastDisconnectTime'])
                    ? $state['lastDisconnectTime'] : null,
                'lastConnectError' => isset($state['lastConnectError']) && is_string($state['lastConnectError'])
                    ? $state['lastConnectError'] : null,
                'lastConnectErrorAt' => isset($state['lastConnectErrorAt']) && is_string($state['lastConnectErrorAt'])
                    ? $state['lastConnectErrorAt'] : null,
                'disabled' => $disabled,
                'enrolled' => $enrolled,
                // True when `updatedAt` is older than the relay fork's declared
                // refresh cadence: the fork is not running, and the liveness
                // fields above have been forced down accordingly.
                'stale' => ($state['stale'] ?? false) === true,
                // When the relay fork last wrote state (staleness signal); null
                // if the fork has never run / never written.
                'updatedAt' => $updatedAt,
                // Back-compat keys retained for the current UI; the state file
                // does not carry them.
                'endpoint' => null,
                'establishedAt' => $updatedAt,
            ]);
        } catch (Throwable $e) {
            return (new Response())->status(500)->json([
                'success' => false,
                'message' => 'Failed to load relay status.',
            ]);
        }
    }

    /**
     * Enables the relay tunnel (clears the persisted operator kill-switch).
     *
     * POST /api/v1/admin/remote/relay/enable
     *
     * HONEST lever (S39): the real tunnel runs in a separate fork with no live
     * control channel, so "Enable" clears the persisted `relay-control.json`
     * kill-switch that the relay fork reads at boot. It takes effect on the next
     * server reload — reported via `takesEffectOnReload`. This is NOT a fake
     * `{success:true}` no-op: it persists a real state change and returns the
     * resolved levers. If `PHLIX_RELAY_DISABLED` is set in the environment it
     * still wins (this endpoint cannot unset an env var), so `disabled` may stay
     * `true` even after a successful enable.
     *
     * @param Request              $request The HTTP request (unused).
     * @param array<string, string> $params  Path parameters (unused).
     *
     * @return Response JSON { success, disabled, enrolled, takesEffectOnReload, message }.
     */
    public function relayEnable(Request $request, array $params): Response
    {
        try {
            if (!$this->getRelayStateStore()->setRelayDisabled(false)) {
                return (new Response())->status(500)->json([
                    'success' => false,
                    'message' => 'Failed to persist relay enable state.',
                ]);
            }

            $envDisabled = $this->relayEnvDisabled();
            $enrolled = $this->getHubEnrollment() !== null;

            if ($envDisabled) {
                $message = 'Relay kill-switch cleared, but PHLIX_RELAY_DISABLED is set in the '
                    . 'environment; the tunnel stays disabled until that is removed and the '
                    . 'server reloads.';
            } elseif (!$enrolled) {
                $message = 'Relay enabled, but this server is not paired with a hub; pair with a '
                    . 'hub for the tunnel to connect on the next reload.';
            } else {
                $message = 'Relay enabled; the tunnel will (re)connect on the next server reload.';
            }

            return (new Response())->json([
                'success' => true,
                'disabled' => $envDisabled,
                'enrolled' => $enrolled,
                'takesEffectOnReload' => true,
                'message' => $message,
            ]);
        } catch (Throwable $e) {
            return $this->internalFailure('relay enable', 'Failed to enable relay tunnel.', $e);
        }
    }

    /**
     * Disables the relay tunnel (persists the operator kill-switch).
     *
     * POST /api/v1/admin/remote/relay/disable
     *
     * HONEST lever (S39): persists `disabled:true` to `relay-control.json`, which
     * the relay fork honors at boot IN ADDITION to `PHLIX_RELAY_DISABLED`. It
     * does NOT tear down the already-running fork in-process (cross-process, no
     * live channel), so it takes effect on the next server reload — reported via
     * `takesEffectOnReload`. Stops the previous fake `{success:true}` no-op.
     *
     * @param Request              $request The HTTP request (unused).
     * @param array<string, string> $params  Path parameters (unused).
     *
     * @return Response JSON { success, disabled, enrolled, takesEffectOnReload, message }.
     */
    public function relayDisable(Request $request, array $params): Response
    {
        try {
            if (!$this->getRelayStateStore()->setRelayDisabled(true)) {
                return (new Response())->status(500)->json([
                    'success' => false,
                    'message' => 'Failed to persist relay disable state.',
                ]);
            }

            return (new Response())->json([
                'success' => true,
                'disabled' => true,
                'enrolled' => $this->getHubEnrollment() !== null,
                'takesEffectOnReload' => true,
                'message' => 'Relay disabled; the tunnel will disconnect on the next server reload.',
            ]);
        } catch (Throwable $e) {
            return $this->internalFailure('relay disable', 'Failed to disable relay tunnel.', $e);
        }
    }

    /**
     * Pings the relay tunnel (reports persisted connection state + latency).
     *
     * POST /api/v1/admin/remote/relay/ping
     *
     * HONEST report (S39): the old implementation timed `isConnected()` on the
     * never-started container-local `RelayConsumer` — a meaningless boolean-getter
     * duration, not a network round-trip. This reads the relay fork's persisted
     * connection state (`relay-tunnel.state.json`) and the last persisted hub
     * round-trip latency (`hub-heartbeat.state.json`, written by the heartbeat
     * fork in S40). `latencyMs` is `null` until a heartbeat has been recorded —
     * honest "no measurement yet" rather than a fabricated timing.
     *
     * @param Request              $request The HTTP request (unused).
     * @param array<string, string> $params  Path parameters (unused).
     *
     * @return Response JSON { success, connected, active, latencyMs,
     *   lastHeartbeatAt, heartbeatStale, latencySource } or 409 when the tunnel
     *   is not connected (including when its state snapshot has gone stale).
     */
    public function relayPing(Request $request, array $params): Response
    {
        try {
            $store = $this->getRelayStateStore();
            // Staleness-gated read (S40): never answer "pong, connected" out of
            // a frozen file left behind by a relay fork that is no longer alive.
            $relayState = $store->readLiveRelayState();

            $connected = ($relayState['connected'] ?? false) === true;
            $active = ($relayState['active'] ?? false) === true;

            if (!$connected) {
                return (new Response())->status(409)->json([
                    'success' => false,
                    'connected' => false,
                    'active' => $active,
                    'message' => 'Relay not connected.',
                    'lastConnectError' =>
                        isset($relayState['lastConnectError']) && is_string($relayState['lastConnectError'])
                            ? $relayState['lastConnectError'] : null,
                    'lastConnectErrorAt' =>
                        isset($relayState['lastConnectErrorAt']) && is_string($relayState['lastConnectErrorAt'])
                            ? $relayState['lastConnectErrorAt'] : null,
                ]);
            }

            // Staleness-gated (S40) so the caller can tell "42 ms, measured a
            // moment ago" from "42 ms, measured before the heartbeat fork died".
            $heartbeat = $store->readLiveHeartbeatState();
            $latencyMs = isset($heartbeat['lastLatencyMs']) && is_int($heartbeat['lastLatencyMs'])
                ? $heartbeat['lastLatencyMs'] : null;
            $lastHeartbeatAt =
                isset($heartbeat['lastSuccessfulHeartbeat']) && is_string($heartbeat['lastSuccessfulHeartbeat'])
                    ? $heartbeat['lastSuccessfulHeartbeat'] : null;

            return (new Response())->json([
                'success' => true,
                'connected' => true,
                'active' => $active,
                'latencyMs' => $latencyMs,
                'lastHeartbeatAt' => $lastHeartbeatAt,
                // True when the heartbeat fork stopped refreshing its snapshot:
                // `latencyMs` is then a historical fact, not a current one.
                'heartbeatStale' => ($heartbeat['stale'] ?? false) === true,
                // Signals the value is the last persisted measurement, not a
                // live probe fired by this request.
                'latencySource' => 'persisted',
            ]);
        } catch (Throwable $e) {
            return $this->internalFailure('relay ping', 'Failed to ping relay tunnel.', $e);
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Port forward (4 endpoints)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Returns current port-forward status.
     *
     * GET /api/v1/admin/remote/portforward/status
     *
     * Pure persisted-state read (S-server-devices-15): getStatus() only reads the
     * port-forward.json state file — zero STUN/probe/SSDP work runs on this HTTP
     * worker (phlix-server-devices-006: a slow or black-holing gateway used to
     * stall the admin request for the full timeout chain).
     *
     * @param Request              $request The HTTP request (unused).
     * @param array<string, string> $params  Path parameters (unused).
     *
     * @return Response JSON { enabled, method, externalIp, externalPort, hostname }.
     */
    public function portForwardStatus(Request $request, array $params): Response
    {
        try {
            $service = $this->makePortForwardService();
            $status = $service->getStatus();

            return (new Response())->json([
                'enabled' => $status['enabled'],
                'method' => $status['method'],
                'externalIp' => $status['external_ip'],
                'externalPort' => $status['port'],
                'hostname' => $status['endpoint'],
            ]);
        } catch (Throwable $e) {
            return (new Response())->status(500)->json([
                'success' => false,
                'message' => 'Failed to load port-forward status.',
            ]);
        }
    }

    /**
     * Queues enabling port forwarding.
     *
     * POST /api/v1/admin/remote/portforward/enable
     *
     * OFF-WORKER CHAIN (S-server-devices-15, phlix-server-devices-006): the
     * blocking STUN + port-probe + UPnP/NAT-PMP mapping sequence must NEVER run
     * on an HTTP worker; it takes seconds and, under a dead gateway, the full
     * client timeouts. This endpoint only queues a pending action into the
     * persisted state (durable handoff file) and returns immediately; the
     * port-forward maintenance worker (start.php §4f-bis, the Exception-8
     * blocking-IO home) drains the queue on its tick and runs autoConfigure()
     * there. The operator sees the outcome via portForwardStatus() on next poll.
     *
     * @param Request              $request The HTTP request (unused).
     * @param array<string, string> $params  Path parameters (unused).
     *
     * @return Response JSON { success: true, queued: true }.
     */
    public function portForwardEnable(Request $request, array $params): Response
    {
        try {
            $service = $this->makePortForwardService();

            if (!$service->requestEnable()) {
                return (new Response())->status(500)->json([
                    'success' => false,
                    'message' => 'Failed to enable port forwarding: pending-action state write refused.',
                ]);
            }

            // r2-m2: queued:true is only the truth while a drain timer exists;
            // the §4f-bis worker never spawns under auto=false, so the wire says
            // so — action recorded, not scheduled. Existing keys keep their
            // meaning; no new error codes, failure envelope untouched.
            $autoEnabled = $service->isAutoEnabled();
            $payload = [
                'success' => true,
                'queued' => $autoEnabled,
            ];
            if (!$autoEnabled) {
                $payload['message'] = 'port_forwarding.auto is disabled: the action is recorded '
                    . 'and will run when auto is re-enabled.';
            }

            return (new Response())->json($payload);
        } catch (Throwable $e) {
            return $this->internalFailure('port-forward enable', 'Failed to enable port forwarding.', $e);
        }
    }

    /**
     * Queues disabling port forwarding.
     *
     * POST /api/v1/admin/remote/portforward/disable
     *
     * Same off-worker law as {@see self::portForwardEnable()} (S-server-devices-15):
     * disable() performs gateway teardown (UPnP removePortMapping and NAT-PMP
     * requests) which is blocking network I/O — queued here, drained by the
     * maintenance worker, never inline on this HTTP worker.
     *
     * @param Request              $request The HTTP request (unused).
     * @param array<string, string> $params  Path parameters (unused).
     *
     * @return Response JSON { success: true, queued: true }.
     */
    public function portForwardDisable(Request $request, array $params): Response
    {
        try {
            $service = $this->makePortForwardService();

            if (!$service->requestDisable()) {
                return (new Response())->status(500)->json([
                    'success' => false,
                    'message' => 'Failed to disable port forwarding: pending-action state write refused.',
                ]);
            }

            // r2-m2 mirror of the enable arm — see its comment.
            $autoEnabled = $service->isAutoEnabled();
            $payload = [
                'success' => true,
                'queued' => $autoEnabled,
            ];
            if (!$autoEnabled) {
                $payload['message'] = 'port_forwarding.auto is disabled: the action is recorded '
                    . 'and will run when auto is re-enabled.';
            }

            return (new Response())->json($payload);
        } catch (Throwable $e) {
            return $this->internalFailure('port-forward disable', 'Failed to disable port forwarding.', $e);
        }
    }

    /**
     * Returns port-forward hostname candidates from the persisted snapshot.
     *
     * GET /api/v1/admin/remote/portforward/candidates
     *
     * Read-from-snapshot + trigger (S-server-devices-15, phlix-server-devices-006):
     * discoverHostnameCandidates() probes STUN and tests port accessibility —
     * blocking I/O that used to run inline here. Instead this request reads the
     * last snapshot the maintenance worker persisted and (best-effort) queues a
     * refresh for the worker's next drain; a refused queue write is not an error,
     * it just means the next poll re-queues. The first-ever call returns an empty
     * list until the worker has produced a snapshot.
     *
     * @param Request              $request The HTTP request (unused).
     * @param array<string, string> $params  Path parameters (unused).
     *
     * @return Response JSON { candidates: [{ hostname, externalIp, port }] }.
     */
    public function portForwardCandidates(Request $request, array $params): Response
    {
        try {
            $service = $this->makePortForwardService();
            // Best-effort trigger: mergeState() itself warns on failure and the
            // return is advisory here — stale snapshot + re-queue next poll.
            $service->requestCandidateRefresh();
            $candidates = $service->readPersistedCandidates() ?? [];

            $formatted = array_map(function (array $candidate): array {
                // Extract hostname/IP and port from URL like "http://192.168.1.100:32400"
                $url = $candidate['url'];
                $parsed = parse_url($url);
                $host = $parsed['host'] ?? '';
                $port = $parsed['port'] ?? 32400;

                return [
                    'hostname' => $candidate['url'],
                    'externalIp' => $host,
                    'port' => $port,
                ];
            }, $candidates);

            return (new Response())->json([
                'candidates' => $formatted,
            ]);
        } catch (Throwable $e) {
            return (new Response())->status(500)->json([
                'success' => false,
                'message' => 'Failed to load candidates.',
            ]);
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Private helpers
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Single seam for the port-forward service (R-006 fold, S-server-devices-15).
     *
     * Resolution order: injected instance (tests / DI wiring) → container-owned
     * service → ctor-default instance. r1-C1: the pre-cure fallback raw-news
     * `new PortForwardService(..., $this->configDir)`, and production
     * `$configDir` (ROOT/config) resolves through getConfigFilePath() to
     * ROOT/config/config/port-forward.json while the §4f-bis maintenance worker
     * drains the CONTAINER-bound service (autowired ctor default) — two
     * different files in EVERY filesystem state, so the queue handoff this step
     * ships would have been a permanent silent no-op in production. The queue
     * only works when both sides poll the SAME path, hence: take the container
     * service when present (it is the very instance the worker pattern builds),
     * and fall back to the ctor default (the same path resolution), never the
     * bare config dir.
     */
    private function makePortForwardService(): PortForwardService
    {
        if ($this->injectedPortForwardService !== null) {
            return $this->injectedPortForwardService;
        }

        if ($this->container !== null && $this->container->has(PortForwardService::class)) {
            $service = $this->container->get(PortForwardService::class);
            if ($service instanceof PortForwardService) {
                return $service;
            }
        }

        return new PortForwardService();
    }

    /**
     * Single-source failure answer for EVERY raw-`Throwable` catch arm in this
     * controller (INFO-SERVER-51, R17-03 law extended to HTTP): the wire keeps
     * the unchanged 500 envelope `{success:false, message:<fixed copy>}` and
     * carries NO exception text — the real cause (class + message, which for a
     * filesystem/HTTP failure embeds server paths and upstream URLs) goes to the
     * server-side log only. A raw-Throwable arm that echoes `$e->getMessage()`
     * here would ship internal state to any authenticated admin client body.
     *
     * @param string    $context Endpoint label for the log line (no user data).
     * @param string    $copy    The fixed, curated operator copy for the wire.
     * @param Throwable $e       The caught failure; logged, never quoted.
     *
     * @return Response 500 JSON {success:false, message:$copy}.
     */
    private function internalFailure(string $context, string $copy, Throwable $e): Response
    {
        LoggerFactory::get(LogChannels::HTTP)->error(
            'Admin hub endpoint failed: ' . $context,
            ['exception' => get_class($e), 'message' => $e->getMessage()]
        );

        return (new Response())->status(500)->json([
            'success' => false,
            'message' => $copy,
        ]);
    }

    /**
     * Returns the hub enrollment data from the JSON config file.
     *
     * @return array<string, mixed>|null The enrollment data, or null when the
     *   file is absent or holds malformed JSON.
     *
     * @throws \RuntimeException when the file is present but unreadable — an
     *   I/O failure must surface as the endpoint's fixed-copy 500, never as a
     *   confident "not enrolled" answer. Every call site runs in a try/catch.
     */
    private function getHubEnrollment(): ?array
    {
        $path = rtrim($this->configDir, '/') . '/hub-enrollment.json';
        if (!file_exists($path)) {
            return null;
        }

        // Present-but-unreadable is an error, never a confident "not enrolled":
        // a directory (or other non-regular file) in the config's place reads
        // back as an EMPTY STRING (PHP 8: read error surfaces via the warning,
        // not the return), and a permission/device failure reads back as false.
        // Both must surface; only absence is null.
        if (!is_file($path)) {
            throw new \RuntimeException(
                'Hub enrollment file is present but unreadable at ' . $path . ': not a regular file'
            );
        }

        $content = @file_get_contents($path);
        if ($content === false) {
            $lastError = error_get_last();
            throw new \RuntimeException(
                'Hub enrollment file is present but unreadable at ' . $path
                . (is_array($lastError) ? ': ' . $lastError['message'] : '')
            );
        }

        /** @var array<string, mixed>|null $data */
        $data = json_decode($content, true);
        return is_array($data) ? $data : null;
    }

    /**
     * Returns the subdomain config data from the JSON config file.
     *
     * @return array<string, mixed>|null The subdomain config, or null when the
     *   file is absent or holds malformed JSON.
     *
     * @throws \RuntimeException when the file is present but unreadable — an
     *   I/O failure must surface as the endpoint's fixed-copy 500, never as a
     *   confident "not claimed" answer. Every call site runs in a try/catch.
     */
    private function getSubdomainConfig(): ?array
    {
        $path = rtrim($this->configDir, '/') . '/hub-subdomain.json';
        if (!file_exists($path)) {
            return null;
        }

        // Mirror of the enrollment reader: non-regular file → empty-string read,
        // I/O failure → false; both are present-but-unreadable errors, never a
        // confident "not claimed". Only absence is null.
        if (!is_file($path)) {
            throw new \RuntimeException(
                'Hub subdomain config file is present but unreadable at ' . $path . ': not a regular file'
            );
        }

        $content = @file_get_contents($path);
        if ($content === false) {
            $lastError = error_get_last();
            throw new \RuntimeException(
                'Hub subdomain config file is present but unreadable at ' . $path
                . (is_array($lastError) ? ': ' . $lastError['message'] : '')
            );
        }

        /** @var array<string, mixed>|null $data */
        $data = json_decode($content, true);
        return is_array($data) ? $data : null;
    }

    /**
     * Returns a HubClient instance from the container or a new instance.
     *
     * @return HubClient The HubClient instance.
     */
    private function getHubClient(): HubClient
    {
        if ($this->container !== null) {
            try {
                /** @var HubClient */
                return $this->container->get(HubClient::class);
            } catch (Throwable) {
                // Fall through to manual construction
            }
        }

        // Manual fallback (testing / minimal scenario)
        return new HubClient(
            new \Phlix\Hub\Ed25519KeyManager(\Phlix\Hub\Ed25519KeyManager::resolveKeyPath(null, $this->configDir)),
            new \Phlix\Hub\HttpClient('https://hub.example.com'),
            new \Phlix\Common\Logger\StructuredLogger('hub', []),
            $this->configDir,
        );
    }

    /**
     * Returns a SubdomainClient instance from the container or a new instance.
     *
     * @return SubdomainClient The SubdomainClient instance.
     */
    private function getSubdomainClient(): SubdomainClient
    {
        if ($this->container !== null) {
            try {
                /** @var SubdomainClient */
                return $this->container->get(SubdomainClient::class);
            } catch (Throwable) {
                // Fall through to manual construction
            }
        }

        // Manual fallback (testing / minimal scenario)
        $hubClient = $this->getHubClient();
        $enrollment = $hubClient->loadEnrollment();
        $serverId = $enrollment !== null ? $enrollment->serverId : '';

        return new SubdomainClient(
            $hubClient,
            $serverId,
            new \Phlix\Common\Logger\StructuredLogger('hub', []),
            $this->configDir,
        );
    }

    /**
     * Returns a RelayStateStore bound to this controller's config dir.
     *
     * The relay tunnel + heartbeat forks write their live state to single-writer
     * JSON files under `$configDir`; this HTTP-worker controller reads them (and
     * writes the operator kill-switch to `relay-control.json`). Constructed from
     * `$this->configDir` for the same reason {@see getHubEnrollment()} reads the
     * enrollment file directly — so seeded-config unit tests need no container.
     *
     * @return RelayStateStore The state store for the relay control surface.
     */
    private function getRelayStateStore(): RelayStateStore
    {
        return new RelayStateStore($this->configDir);
    }

    /**
     * Whether the `PHLIX_RELAY_DISABLED` env kill-switch is set.
     *
     * The env var is an operator lever this endpoint cannot unset; it wins over
     * the persisted `relay-control.json` flag when reporting effective state.
     * The read goes through {@see EnvConfig::bool()} — the single E-04 bool
     * grammar (trim + case fold, true/false word sets, junk answers the default
     * and is loud). It replaces this site's former untrimmed accept-list and
     * with it drift #6: `PHLIX_RELAY_DISABLED=" true"` no longer answers OFF
     * here while RelayTunnelBoot answers ON.
     *
     * @return bool `true` when the env var disables the relay tunnel.
     */
    private function relayEnvDisabled(): bool
    {
        return EnvConfig::bool('PHLIX_RELAY_DISABLED', false);
    }

    /**
     * Returns a HubApplication instance from the container or null.
     *
     * @return HubApplication|null The HubApplication instance or null.
     */
    private function getHubApplication(): ?HubApplication
    {
        if ($this->container === null) {
            return null;
        }

        try {
            /** @var HubApplication */
            return $this->container->get(HubApplication::class);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Returns the heartbeat status from HubApplication.
     *
     * @return array{
     *     lastHeartbeatAttempt: string|null,
     *     lastSuccessfulHeartbeat: string|null,
     *     consecutiveFailures: int,
     *     enrollmentExpiresAt: string|null,
     *     isEnrolled: bool,
     *     lastLatencyMs: int|null
     * }
     *         `lastLatencyMs` is emitted by both sources this method delegates to
     *         (HubApplication::getHeartbeatStatus() and HubClient::getStatus());
     *         it was missing from the declared shape.
     */
    private function getHeartbeatStatus(): array
    {
        $hubApp = $this->getHubApplication();
        if ($hubApp !== null) {
            return $hubApp->getHeartbeatStatus();
        }

        // Fallback: construct HubClient directly to get status
        $hubClient = $this->getHubClient();
        return $hubClient->getStatus();
    }
}
