<?php

/**
 * Phlix media server component: Network.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Network;

use Phlix\Common\Runtime\WorkerContext;
use Phlix\Hub\HostnameCandidateSanitizer;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Orchestrates port-forward configuration using UPnP-IGD, NAT-PMP, and STUN.
 *
 * Tries automatic discovery (UPnP first, then NAT-PMP), falls back to manual
 * instructions, and persists the result to config/port-forward.json.
 *
 * @package Phlix\Network
 * @since 0.11.0
 */
class PortForwardService
{
    private const PORT = 32400;
    private const CONFIG_FILE = 'config/port-forward.json';

    /**
     * Pending-action vocabulary (S-server-devices-15, phlix-server-devices-006).
     *
     * The admin port-forward endpoints no longer run the blocking STUN +
     * port-probe + UPnP/NAT-PMP chain on an HTTP worker; they queue one of
     * these actions into the persisted state file and the port-forward
     * maintenance worker (start.php §4f-bis — the Exception-8 blocking-IO
     * home) drains it on its tick.
     */
    public const PENDING_ENABLE = 'enable';
    public const PENDING_DISABLE = 'disable';
    public const PENDING_CANDIDATES = 'candidates';

    /** Drain tick for the maintenance worker (seconds). */
    public const PENDING_ACTION_DRAIN_SECONDS = 5.0;

    private const PENDING_ACTION_KEY = 'pending_action';
    private const PENDING_ACTION_AT_KEY = 'pending_action_at';
    private const CANDIDATES_KEY = 'hostname_candidates';
    private const CANDIDATES_AT_KEY = 'hostname_candidates_at';

    private UpnpIgdClient $upnp;
    private StunClient $stun;
    private NatPmpClient $natpmp;
    private LoggerInterface $logger;
    private int $port;
    private bool $autoEnabled;
    /**
     * Whether UPnP IGD discovery may be attempted.
     *
     * Backs the `port-forward.port_forwarding.upnp_enabled` admin setting.
     * Distinct from {@see self::$autoEnabled}: `auto` off disables automatic
     * forwarding entirely, whereas this only skips the UPnP leg so
     * autoConfigure() falls through to NAT-PMP. An operator who distrusts UPnP
     * (it is unauthenticated on most consumer routers) still wants NAT-PMP.
     */
    private bool $upnpEnabled;
    private string $configPath;

    public function __construct(
        ?UpnpIgdClient $upnp = null,
        ?StunClient $stun = null,
        ?NatPmpClient $natpmp = null,
        ?LoggerInterface $logger = null,
        int $port = self::PORT,
        bool $autoEnabled = true,
        string $configPath = '',
        bool $upnpEnabled = true
    ) {
        $this->upnp = $upnp ?? new UpnpIgdClient();
        $this->stun = $stun ?? new StunClient();
        $this->natpmp = $natpmp ?? new NatPmpClient();
        $this->logger = $logger ?? new NullLogger();
        $this->port = $port;
        $this->autoEnabled = $autoEnabled;
        $this->upnpEnabled = $upnpEnabled;
        $this->configPath = $configPath !== '' ? $configPath : dirname(__DIR__, 2) . '/' . self::CONFIG_FILE;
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
     * Attempts automatic port forwarding via UPnP-IGD.
     *
     * First tries UPnP-IGD AddPortMapping, then NAT-PMP as fallback.
     * If successful, returns the public IP:port string and stores result
     * in config/port-forward.json.
     *
     * @return array{success: bool, public_endpoint: string|null, method: string|null, external_ip: string|null}
     */
    public function autoConfigure(): array
    {
        if (!$this->autoEnabled) {
            return $this->result(false, null, 'disabled', null);
        }

        $localIp = $this->getLocalIpAddress();
        if ($localIp === null) {
            $this->logger->warning('Cannot determine local IP address for port forwarding');
            return $this->result(false, null, 'no-local-ip', null);
        }

        // `port-forward.port_forwarding.upnp_enabled` off skips the UPnP leg and
        // falls through to NAT-PMP below — it does not disable forwarding, which
        // is what `auto` already does.
        $gateway = $this->upnpEnabled ? $this->upnp->discoverGateway() : null;
        if ($gateway === null && !$this->upnpEnabled) {
            $this->logger->info('UPnP disabled by setting; trying NAT-PMP');
        }
        if ($gateway !== null) {
            $this->logger->info('UPnP IGD discovered', ['gateway' => $gateway]);

            $externalIp = $this->upnp->getExternalIp($gateway);
            if ($externalIp !== null) {
                $success = $this->upnp->addPortMapping($gateway, (string) $this->port, $localIp, (string) $this->port);
                if ($success) {
                    $endpoint = $externalIp . ':' . $this->port;
                    $this->logger->info('UPnP port mapping added', [
                        'endpoint' => $endpoint,
                        'local_ip' => $localIp,
                        'port' => $this->port,
                    ]);
                    $this->persistOrWarn([
                        'method' => 'upnp',
                        'external_ip' => $externalIp,
                        'port' => $this->port,
                        'enabled' => true,
                    ]);
                    return $this->result(true, $endpoint, 'upnp', $externalIp);
                }
            }

            $this->logger->info('UPnP GetExternalIP failed, trying NAT-PMP', ['gateway' => $gateway]);
        }

        $gatewayIp = $this->discoverDefaultGateway();
        if ($gatewayIp !== null) {
            $externalIp = $this->natpmp->discoverGateway($gatewayIp);
            if ($externalIp !== null) {
                $mapping = $this->natpmp->addPortMapping($gatewayIp, $this->port, $this->port);
                if ($mapping !== null) {
                    $assignedPort = $mapping['external_port'];
                    $grantedLifetime = $mapping['granted_lifetime'];
                    // RFC 6886 §3.3 (lines 679-681): "The client SHOULD
                    // begin trying to renew the mapping halfway to expiry
                    // time, like DHCP." Half of the GRANTED lifetime — not
                    // the requested one, which §3.3 (lines 664-666) lets
                    // the gateway reduce — is the renewal deadline.
                    $renewAt = time() + intdiv($grantedLifetime, 2);
                    $endpoint = $externalIp . ':' . $assignedPort;
                    $this->logger->info('NAT-PMP port mapping added', [
                        'endpoint' => $endpoint,
                        'local_ip' => $localIp,
                        'port' => $assignedPort,
                        'granted_lifetime' => $grantedLifetime,
                        'renew_at' => $renewAt,
                    ]);
                    $this->persistOrWarn([
                        'method' => 'natpmp',
                        'external_ip' => $externalIp,
                        'port' => $assignedPort,
                        'enabled' => true,
                        // Source-pin for the §3.2.1 announcement listener:
                        // replies are only honored from THIS address (the LAN
                        // gateway the grant was negotiated with). See
                        // \Phlix\Network\NatPmpMaintenanceWorker::handleAnnouncement().
                        'gateway_ip' => $gatewayIp,
                        'mapping_granted_lifetime' => $grantedLifetime,
                        'mapping_renew_at' => $renewAt,
                        // A fresh grant ends any previous failure ledger.
                        'mapping_retry_at' => null,
                        'mapping_failed_attempts' => 0,
                    ]);
                    // RENEWAL OWNERSHIP — CLOSED (owner decision 2026-10-01).
                    // `mapping_renew_at` is acted on by the dedicated count=1
                    // \Phlix\Network\NatPmpMaintenanceWorker (start.php §4f-bis):
                    // it ticks every TICK_SECONDS, asks
                    // \Phlix\Network\NatPmpMaintenance::plan() whether the
                    // persisted deadline passed, and calls renewOnce() below —
                    // the same §3.3 renewal packet this leg just sent, with
                    // Suggested External Port = the previously-MAPPED port per
                    // RFC 6886 lines 680-681. The same worker also listens on
                    // UDP 224.0.0.1:5350 for §3.2.1 gratuitous announcements
                    // (gateway reboot detection). CLI-equivalent:
                    // `php scripts/port-forward.php renew`. Blocking-IO bounds
                    // of the whole chain: docs/dev/BLOCKING_IO_EXCEPTIONS.md
                    // Exception 8.
                    return $this->result(true, $endpoint, 'natpmp', $externalIp);
                }
            }
        }

        $publicIp = $this->stun->getPublicIp();
        if ($publicIp !== null) {
            $portOpen = $this->stun->testPortAccessibility($publicIp, $this->port);
            if ($portOpen) {
                $endpoint = $publicIp . ':' . $this->port;
                $this->logger->info('STUN detected port is already open', [
                    'public_ip' => $publicIp,
                    'port' => $this->port,
                ]);
                $this->persistOrWarn([
                    'method' => 'stun-already-open',
                    'external_ip' => $publicIp,
                    'port' => $this->port,
                    'enabled' => true,
                ]);
                return $this->result(true, $endpoint, 'stun-open', $publicIp);
            }
        }

        $this->logger->info('Automatic port forwarding failed, falling back to manual instructions');
        return $this->result(false, null, 'failed', $publicIp);
    }

    /**
     * Returns platform-specific manual port-forward instructions.
     *
     * @return array{instructions: string, router_detection: string, external_port: int, internal_port: int}
     */
    public function getManualInstructions(): array
    {
        $localIp = $this->getLocalIpAddress() ?? '192.168.1.100';
        $routerIp = $this->discoverDefaultGateway() ?? '192.168.1.1';

        $instructions = <<<TEXT
Open your router's admin panel (typically http://{$routerIp}) and navigate to:
  Port Forwarding / NAT / Firewall settings

Create a new port forwarding rule:
  Protocol:     TCP
  External Port: {$this->port}
  Internal Port: {$this->port}
  Internal IP:  {$localIp}
  Description:  Phlix Media Server

Save and apply the settings. Your router may require a reboot.

After configuring, verify the port is open at: https://www.yougetsignal.com/tools/open-ports/
TEXT;

        return [
            'instructions' => $instructions,
            'router_detection' => "Router IP: {$routerIp}\nServer IP: {$localIp}",
            'external_port' => $this->port,
            'internal_port' => $this->port,
        ];
    }

    /**
     * Returns a list of hostname/IP candidates the server believes it is reachable at.
     *
     * Includes:
     * - LAN IP:port
     * - mDNS hostname.local:port
     * - Public IP:port (if STUN or UPnP succeeded)
     *
     * @return array<int, array{type: string, url: string}>
     */
    public function discoverHostnameCandidates(): array
    {
        $candidates = [];
        $localIp = $this->getLocalIpAddress();

        if ($localIp !== null) {
            $candidates[] = [
                'type' => 'lan',
                'url' => 'http://' . $localIp . ':' . $this->port,
            ];
            $candidates[] = [
                'type' => 'lan-mdns',
                'url' => 'http://phlix.local:' . $this->port,
            ];
        }

        // gethostname() may carry '_' etc.; map it onto the hub's RFC 1123 grammar.
        $hostname = HostnameCandidateSanitizer::sanitizeHostname((string) gethostname());
        if ($hostname !== '') {
            $candidates[] = [
                'type' => 'lan-hostname',
                'url' => 'http://' . $hostname . '.local:' . $this->port,
            ];
        }

        $publicIp = $this->stun->getPublicIp();
        if ($publicIp !== null) {
            $portOpen = $this->stun->testPortAccessibility($publicIp, $this->port);
            if ($portOpen) {
                $candidates[] = [
                    'type' => 'public',
                    'url' => 'http://' . $publicIp . ':' . $this->port,
                ];
            }
        }

        $savedConfig = $this->loadConfig();
        if ($savedConfig !== null && (bool)($savedConfig['enabled'] ?? false)) {
            $externalIp = $savedConfig['external_ip'] ?? null;
            if (is_string($externalIp) && $externalIp !== '') {
                $savedPort = $savedConfig['port'] ?? $this->port;
                if (!is_int($savedPort)) {
                    $savedPort = $this->port;
                }
                $candidates[] = [
                    'type' => 'upnp-mapped',
                    'url' => 'http://' . $externalIp . ':' . $savedPort,
                ];
            }
        }

        return $candidates;
    }

    /**
     * Queues an enable on the maintenance worker (S-server-devices-15).
     *
     * COALESCING LAW: an operator action OVERWRITES any pending action
     * (including the other operator action) — last operator intent wins; the
     * drain executes exactly what is stored when it fires.
     *
     * CAVEAT: an install with `port-forward.auto = false` spawns no maintenance
     * worker, so the queue is never drained. On such installs the chain would
     * short-circuit to method 'disabled' even when run inline, so the operator
     * outcome is unchanged — only the persistence timing is.
     *
     * @return bool true when the pending action was durably stored.
     */
    public function requestEnable(): bool
    {
        return $this->mergeState([
            self::PENDING_ACTION_KEY => self::PENDING_ENABLE,
            self::PENDING_ACTION_AT_KEY => time(),
        ]);
    }

    /**
     * Queues a disable on the maintenance worker. Same law as requestEnable().
     *
     * @return bool true when the pending action was durably stored.
     */
    public function requestDisable(): bool
    {
        return $this->mergeState([
            self::PENDING_ACTION_KEY => self::PENDING_DISABLE,
            self::PENDING_ACTION_AT_KEY => time(),
        ]);
    }

    /**
     * Queues a hostname-candidate snapshot refresh (best-effort).
     *
     * Never downgrades a queued operator action: if enable/disable is pending,
     * its drain already refreshes the snapshot, so this returns true without
     * writing. Repeated candidate refreshes coalesce into the single pending
     * 'candidates' action.
     *
     * @return bool true when a refresh is queued (or an operator action already
     *              pending, which subsumes it).
     */
    public function requestCandidateRefresh(): bool
    {
        $config = $this->loadConfig();
        $pending = $config[self::PENDING_ACTION_KEY] ?? null;
        if ($pending === self::PENDING_ENABLE || $pending === self::PENDING_DISABLE) {
            return true;
        }

        return $this->mergeState([
            self::PENDING_ACTION_KEY => self::PENDING_CANDIDATES,
            self::PENDING_ACTION_AT_KEY => time(),
        ]);
    }

    /**
     * Reads the last persisted hostname-candidate snapshot.
     *
     * @return list<array{type: string, url: string}>|null null until the worker
     *         has produced a snapshot (endpoint renders that as an empty list).
     */
    public function readPersistedCandidates(): ?array
    {
        $config = $this->loadConfig();
        $stored = $config[self::CANDIDATES_KEY] ?? null;
        if (!is_array($stored)) {
            return null;
        }

        $valid = [];
        foreach ($stored as $entry) {
            if (
                is_array($entry)
                && isset($entry['type'], $entry['url'])
                && is_string($entry['type'])
                && is_string($entry['url'])
            ) {
                $valid[] = ['type' => $entry['type'], 'url' => $entry['url']];
            }
        }

        return $valid;
    }

    /**
     * Drains the pending action — call ONLY from the maintenance worker fork.
     *
     * AT-MOST-ONCE: the pending marker is cleared BEFORE the chain executes, so
     * a crash mid-drain drops that one action (operator re-queues by pressing
     * the button again) rather than hot-looping a failing chain. The enable/
     * disable/candidate chains are blocking network I/O — this is their off-HTTP
     * home (Exception 8: the §4f-bis maintenance worker).
     *
     * @return array{action: string, success: bool|null, method: string|null, candidates: int}|null
     *         null when nothing was queued; otherwise a summary of the drained
     *         action (safe for the worker's log line — no secrets, only state).
     */
    public function runPendingAction(): ?array
    {
        $action = $this->consumePendingAction();
        if ($action === null) {
            return null;
        }

        if ($action === self::PENDING_CANDIDATES) {
            return [
                'action' => $action,
                'success' => null,
                'method' => null,
                'candidates' => count($this->refreshCandidateSnapshot()),
            ];
        }

        if ($action === self::PENDING_ENABLE) {
            $result = $this->autoConfigure();
            $snapshot = $this->refreshCandidateSnapshot();

            return [
                'action' => $action,
                'success' => (bool) ($result['success'] ?? false),
                'method' => isset($result['method']) && is_string($result['method']) ? $result['method'] : null,
                'candidates' => count($snapshot),
            ];
        }

        // PENDING_DISABLE — teardown always reports what happened, not a 500:
        // the worker cannot answer the operator's HTTP request, the state file is
        // the channel (next status poll shows enabled:false).
        $this->disable();
        $snapshot = $this->refreshCandidateSnapshot();

        return [
            'action' => $action,
            'success' => true,
            'method' => null,
            'candidates' => count($snapshot),
        ];
    }

    /**
     * Reads + validates + CLEARS the pending action (at-most-once law).
     */
    private function consumePendingAction(): ?string
    {
        $config = $this->loadConfig();
        $pending = $config[self::PENDING_ACTION_KEY] ?? null;
        $knownActions = [self::PENDING_ENABLE, self::PENDING_DISABLE, self::PENDING_CANDIDATES];
        if (!is_string($pending) || !in_array($pending, $knownActions, true)) {
            return null;
        }

        // Clear BEFORE executing: a poisoned action can never hot-loop the tick.
        if (!$this->mergeState([self::PENDING_ACTION_KEY => null, self::PENDING_ACTION_AT_KEY => null])) {
            $this->logger->warning('Could not clear pending port-forward action; skipping this drain');
            return null;
        }

        return $pending;
    }

    /**
     * Runs the candidate chain and persists the snapshot for HTTP readers.
     *
     * @return list<array{type: string, url: string}>
     */
    private function refreshCandidateSnapshot(): array
    {
        // array_values: the discovery builds by appends; re-indexing proves the
        // list shape to the type checker and keeps the persisted JSON a list.
        $candidates = array_values($this->discoverHostnameCandidates());
        $persisted = $this->mergeState([
            self::CANDIDATES_KEY => $candidates,
            self::CANDIDATES_AT_KEY => time(),
        ]);

        if (!$persisted) {
            $this->logger->warning('Port-forward candidate snapshot not persisted (state write refused)');
        }

        return $candidates;
    }

    /**
     * Whether port-forward automation is enabled for this wiring (the ctor's
     * autoEnabled value). S-server-devices-15 r2-m2: the admin endpoints must
     * not answer queued:true when no drain timer can ever consume the queue —
     * the §4f-bis worker (and its drain tick) only spawns when auto is on, and
     * the container-bound service is the instance that carries the configured
     * value (NetworkServicesProvider binds constructorParameter 'autoEnabled'
     * from config).
     */
    public function isAutoEnabled(): bool
    {
        return $this->autoEnabled;
    }

    /**
     * Returns the current port forwarding status.
     *
     * @return array{enabled: bool, method: string|null, external_ip: string|null, port: int, endpoint: string|null}
     */
    public function getStatus(): array
    {
        $config = $this->loadConfig();
        if ($config === null) {
            return [
                'enabled' => false,
                'method' => null,
                'external_ip' => null,
                'port' => $this->port,
                'endpoint' => null,
            ];
        }

        $enabled = (bool)($config['enabled'] ?? false);
        $externalIpRaw = $config['external_ip'] ?? null;
        $externalIp = is_string($externalIpRaw) ? $externalIpRaw : null;
        $portRaw = $config['port'] ?? $this->port;
        $port = is_int($portRaw) ? $portRaw : $this->port;
        $methodRaw = $config['method'] ?? null;
        $method = is_string($methodRaw) ? $methodRaw : null;

        return [
            'enabled' => $enabled,
            'method' => $method,
            'external_ip' => $externalIp,
            'port' => $port,
            'endpoint' => $enabled && $externalIp !== null ? $externalIp . ':' . $port : null,
        ];
    }

    /**
     * Reads the persisted port-forward state (config/port-forward.json).
     *
     * The public door onto the state the maintenance worker plans from — the
     * file format's owner stays this class ({@see self::persistConfig()}).
     *
     * @return array<string,mixed>|null Null when absent or unreadable.
     *
     * @since 1.8.0
     */
    public function getState(): ?array
    {
        return $this->loadConfig();
    }

    /**
     * Merges a patch into the persisted state (same merge semantics as the
     * internal persist path: array union on top of existing keys, LOCK_EX).
     *
     * Exposed for the announcement listener's observation ledger
     * (`mapping_last_sssoe`, `mapping_last_announcement_at`, adopted
     * `external_ip`) — bookkeeping keys only; renewal deadlines should be
     * written by {@see self::renewOnce()} so the grant response stays the
     * single source of `mapping_renew_at`.
     *
     * @param array<string,mixed> $patch
     *
     * @return bool True when the merge was durably written.
     *
     * @since 1.8.0
     */
    public function mergeState(array $patch): bool
    {
        return $this->persistOrWarn($patch);
    }

    /**
     * Attempts one RFC 6886 §3.3 renewal of the NAT-PMP mapping.
     *
     * Mirrors autoConfigure()'s NAT-PMP leg EXACTLY in discovery order and
     * packet shape (gateway discovery → §3.2 address request → §3.3 mapping
     * request) with two renewal-specific differences:
     *
     *  - the UPnP leg is not re-run — a lease granted over NAT-PMP is renewed
     *    over NAT-PMP; a full re-cascade happens only on announcement-driven
     *    reconfiguration (see NatPmpMaintenanceWorker::handleAnnouncement());
     *  - Suggested External Port is the PREVIOUSLY-MAPPED port from persisted
     *    state, per §3.3 lines 679-681 ("The Suggested External Port ... the
     *    port number ... which the mapping was previously allocated"), so a
     *    gateway that reassigned a port keeps the same assignment renewed.
     *
     * Success re-persists the grant and rolls `mapping_renew_at` to half the
     * newly-GRANTED lifetime (a shortened grant therefore shortens the next
     * renewal cycle automatically). Failure records the exponential backoff
     * ledger ({@see NatPmpMaintenance::nextRetryDelay()}) and keeps the old
     * state — the mapping may still be alive; only its renewal was refused.
     *
     * Every branch is bounded by NatPmpClient's per-exchange timeout; the
     * whole call is two exchanges plus one ≤1s gateway probe. Registered as
     * Exception 8 in docs/dev/BLOCKING_IO_EXCEPTIONS.md.
     *
     * @return array{renewed: bool, reason: string, external_ip: string|null, granted_lifetime: int|null}
     *
     * @since 1.8.0
     */
    public function renewOnce(): array
    {
        if (!$this->autoEnabled) {
            return $this->renewalResult(false, 'disabled', null, null);
        }

        $gatewayIp = $this->discoverDefaultGateway();
        if ($gatewayIp === null) {
            return $this->recordRenewalFailure('no-gateway', null);
        }

        $externalIp = $this->natpmp->discoverGateway($gatewayIp);
        if ($externalIp === null) {
            return $this->recordRenewalFailure('gateway-silent', $gatewayIp);
        }

        $state = $this->loadConfig();
        $previousExternalPort = $this->port;
        if (is_array($state) && is_int($state['port'] ?? null)) {
            $previousExternalPort = (int) $state['port'];
        }

        $mapping = $this->natpmp->addPortMapping($gatewayIp, $previousExternalPort, $this->port);
        if ($mapping === null) {
            return $this->recordRenewalFailure('mapping-refused', $gatewayIp);
        }

        $grantedLifetime = (int) $mapping['granted_lifetime'];
        $renewAt = time() + intdiv($grantedLifetime, 2);
        $persisted = $this->persistConfig([
            'method' => 'natpmp',
            'external_ip' => $externalIp,
            'port' => $mapping['external_port'],
            'enabled' => true,
            'gateway_ip' => $gatewayIp,
            'mapping_granted_lifetime' => $grantedLifetime,
            'mapping_renew_at' => $renewAt,
            'mapping_retry_at' => null,
            'mapping_failed_attempts' => 0,
        ]);
        if (!$persisted) {
            $this->logger->error('NAT-PMP mapping renewed but renewal deadline could not be persisted', [
                'gateway' => $gatewayIp,
                'renew_at' => $renewAt,
            ]);
        }
        $this->logger->info('NAT-PMP mapping renewed', [
            'gateway' => $gatewayIp,
            'external_ip' => $externalIp,
            'port' => $mapping['external_port'],
            'granted_lifetime' => $grantedLifetime,
            'renew_at' => $renewAt,
        ]);

        return $this->renewalResult(true, 'renewed', $externalIp, $grantedLifetime);
    }

    /**
     * Records a failed renewal: increments the consecutive-failure ledger and
     * parks `mapping_retry_at` at the next backoff slot so the tick stops
     * hot-looping. A resolved gateway (even when the exchange then failed) is
     * pinned into state so the announcement source filter keeps working while
     * the gateway is unreachable.
     *
     * @return array{renewed: bool, reason: string, external_ip: string|null, granted_lifetime: int|null}
     */
    private function recordRenewalFailure(string $reason, ?string $gatewayIp): array
    {
        $state = $this->loadConfig();
        $previousAttempts = is_array($state) && is_int($state['mapping_failed_attempts'] ?? null)
            ? (int) $state['mapping_failed_attempts']
            : 0;
        $attempts = $previousAttempts + 1;
        $delay = NatPmpMaintenance::nextRetryDelay($attempts);

        $patch = [
            'mapping_retry_at' => time() + $delay,
            'mapping_failed_attempts' => $attempts,
        ];
        if ($gatewayIp !== null) {
            $patch['gateway_ip'] = $gatewayIp;
        }
        $parked = $this->persistConfig($patch);

        $this->logger->warning('NAT-PMP renewal failed, backing off', [
            'ledger_persisted' => $parked,
            'reason' => $reason,
            'consecutive_failures' => $attempts,
            'retry_in_seconds' => $delay,
        ]);

        return $this->renewalResult(false, $reason, null, null);
    }

    /**
     * @return array{renewed: bool, reason: string, external_ip: string|null, granted_lifetime: int|null}
     */
    private function renewalResult(
        bool $renewed,
        string $reason,
        ?string $externalIp,
        ?int $grantedLifetime
    ): array {
        return [
            'renewed' => $renewed,
            'reason' => $reason,
            'external_ip' => $externalIp,
            'granted_lifetime' => $grantedLifetime,
        ];
    }

    /**
     * Disables port forwarding by removing mappings and clearing config.
     *
     * @return bool True on success, false on failure.
     */
    public function disable(): bool
    {
        // Deliberately NOT gated on $upnpEnabled: this is teardown. An operator
        // who turns UPnP off after a mapping was already created still needs
        // that mapping removed, so gating here would leak it on the router.
        $gateway = $this->upnp->discoverGateway();
        if ($gateway !== null) {
            $this->upnp->removePortMapping($gateway, (string) $this->port);
        }

        $gatewayIp = $this->discoverDefaultGateway();
        if ($gatewayIp !== null) {
            $this->natpmp->removePortMapping($gatewayIp, $this->port);
        }

        // Teardown also clears the §3.3 renewal bookkeeping AND the
        // maintenance worker's ledger: a dead mapping's granted-lifetime,
        // renew-at deadline, failure backoff, gateway source-pin and
        // announcement observations must not linger in the config for the
        // resident NatPmpMaintenanceWorker (or any future owner) to act on.
        $this->persistOrWarn([
            'enabled' => false,
            'mapping_granted_lifetime' => null,
            'mapping_renew_at' => null,
            'mapping_retry_at' => null,
            'mapping_failed_attempts' => 0,
            'gateway_ip' => null,
            'mapping_last_sssoe' => null,
            'mapping_last_announcement_at' => null,
        ]);
        return true;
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
     * Discovers the default gateway IP address.
     *
     * Protected, not private: this is the class's only venue-dependent probe
     * (net_get_interfaces + LAN gateway TCP probe + '192.168.1.1' fallback),
     * and the NAT-PMP maintenance tests must pin it deterministically — a
     * development host with no LAN interface falls to the fallback while a CI
     * runner's 10.x/172.x fabric returns a real gateway, which would make
     * gateway-pin assertions venue-dependent (the §3.2.1 retransmit-storm test
     * reddened exactly that way on the first CI run). Production visibility
     * is unchanged: nothing outside the class or its test subclasses calls it.
     */
    protected function discoverDefaultGateway(): ?string
    {
        $connections = @net_get_interfaces();
        if (!is_array($connections)) {
            return null;
        }

        foreach ($connections as $info) {
            if (!is_array($info) || !isset($info['unicast']) || !is_array($info['unicast'])) {
                continue;
            }
            foreach ($info['unicast'] as $addr) {
                if (!is_array($addr) || !isset($addr['address']) || !is_string($addr['address'])) {
                    continue;
                }
                $ip = $addr['address'];
                if (str_starts_with($ip, '192.168.') || str_starts_with($ip, '10.') || str_starts_with($ip, '172.')) {
                    $gateway = $this->findGatewayForIp($ip);
                    if ($gateway !== null) {
                        return $gateway;
                    }
                }
            }
        }

        return '192.168.1.1';
    }

    /**
     * Finds the gateway IP for a given local IP by checking common gateway patterns.
     */
    private function findGatewayForIp(string $localIp): ?string
    {
        $parts = explode('.', $localIp);
        if (count($parts) !== 4) {
            return null;
        }

        $gateway = $parts[0] . '.' . $parts[1] . '.' . $parts[2] . '.1';

        if (self::inCoroutine() && class_exists(\Swoole\Coroutine\Socket::class)) {
            try {
                $sock = $this->createCoroutineSocket(SOCK_STREAM);
                // S146: Swoole\Coroutine\Socket has NO setTimeout() — verified
                // absent from the class in swoole 6.2.2. The old call raised an
                // \Error ("Call to undefined method"). The timeout is connect()'s
                // third argument.
                $connected = $sock->connect($gateway, 80, 1.0);
                $sock->close();

                if ($connected) {
                    return $gateway;
                }
            } catch (\Throwable $e) {
                // \Throwable, not RuntimeException — see the note in
                // getLocalIpViaUdpSocket() above: Swoole\Exception extends
                // \Exception directly and an \Error is not an Exception at all, so
                // the old narrow catch could contain neither. The probe is
                // best-effort; the gateway guess below is returned either way, so
                // a swoole failure must not escape this method. S197.
            }
        } else {
            // Blocking fallback
            $sock = @fsockopen('tcp://' . $gateway, 80, $errno, $errstr, 1);
            if ($sock !== false) {
                fclose($sock);
                return $gateway;
            }
        }

        return $gateway;
    }

    /**
     * Constructs the coroutine socket used by {@see self::getLocalIpViaUdpSocket()}
     * and {@see self::findGatewayForIp()}.
     *
     * ⚠ A SEAM, measured rather than assumed (S197): on swoole 6.2.1 / PHP 8.3.6 —
     * the dev box and the CI runner — nothing inside those try blocks can be
     * provoked into throwing. `connect()`, `getsockname()` and `close()` all
     * return false and set `errCode`; a double `close()` returns false; cancelling
     * the coroutine mid-connect returns false. And a genuinely failing `socket(2)`
     * (reproduced with `setrlimit(RLIMIT_NOFILE, 16)` via FFI, and again with an
     * invalid socket type) does not raise `Swoole\Coroutine\Socket\Exception` on
     * this build — it SIGSEGVs inside `new`, through an enclosing
     * `catch (\Throwable)`. So the widened catches could not otherwise be pinned by
     * any test, and an unpinned catch clause is exactly how the narrow ones
     * survived. Overriding this method is how the test throws a real
     * `Swoole\Exception` at the line production throws it from.
     *
     * @param int $type Socket type, e.g. SOCK_DGRAM or SOCK_STREAM.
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

    /**
     * Persist after a mapping/teardown that already took effect on the network.
     *
     * The mapping outcome stands either way, but a failed write leaves the
     * on-disk record (and so the renewal worker's view) out of step with the
     * router — persistConfig() only logs the low-level cause, so name the
     * consequence here instead of silently dropping the bool.
     *
     * @param array<string, mixed> $config
     */
    private function persistOrWarn(array $config): bool
    {
        $ok = $this->persistConfig($config);
        if (!$ok) {
            $this->logger->warning('Port-forward state could not be persisted; the on-disk record is stale', [
                'operation' => is_string($config['method'] ?? null) ? $config['method'] : 'teardown',
            ]);
        }

        return $ok;
    }

    /**
     * Persists the port-forward configuration to disk.
     *
     * @param array<string, mixed> $config
     *
     * @return bool True when the config was durably written; false (and a
     *              warning logged) when the directory or file write failed.
     */
    private function persistConfig(array $config): bool
    {
        $configFile = $this->getConfigFilePath();
        $dir = dirname($configFile);
        // A non-directory squatting on the path can never become one; bail before
        // mkdir() raises a (suppressed-but-still-recorded) warning for it.
        if (!is_dir($dir) && (file_exists($dir) || (!@mkdir($dir, 0755, true) && !is_dir($dir)))) {
            $this->logger->warning('Port-forward config directory could not be created', ['dir' => $dir]);
            return false;
        }

        // r1-m1 (S-server-devices-15): the read, merge and write happen under ONE
        // exclusive flock on a single handle. The previous loadConfig() (unlocked)
        // → array_merge → file_put_contents(LOCK_EX) sequence let a queue write
        // landing between the read and the write vanish: the HTTP worker answered
        // 200 {queued:true} for an action the merged snapshot silently dropped.
        // LOCK_EX on the write alone serialized bytes, not the read-modify-write.
        $handle = @fopen($configFile, 'c+');
        if ($handle === false) {
            $this->logger->warning('Port-forward config write failed', ['file' => $configFile]);
            return false;
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                $this->logger->warning('Port-forward config write failed (lock refused)', ['file' => $configFile]);
                return false;
            }

            $existing = [];
            $stat = fstat($handle);
            $size = $stat !== false ? (int) ($stat['size'] ?? 0) : 0;
            if ($size > 0) {
                $raw = fread($handle, $size);
                $decoded = json_decode($raw === false ? '' : $raw, true);
                if (is_array($decoded)) {
                    foreach ($decoded as $key => $value) {
                        if (is_string($key)) {
                            $existing[$key] = $value;
                        }
                    }
                }
            }

            $merged = array_merge($existing, $config);
            $payload = json_encode($merged, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            if (!is_string($payload)) {
                $this->logger->warning('Port-forward config encode failed', ['file' => $configFile]);
                return false;
            }

            if (!ftruncate($handle, 0) || !rewind($handle)) {
                $this->logger->warning('Port-forward config write failed', ['file' => $configFile]);
                return false;
            }

            $written = fwrite($handle, $payload);
            fflush($handle);
            flock($handle, LOCK_UN);

            if ($written === false || $written !== strlen($payload)) {
                $this->logger->warning('Port-forward config write failed', ['file' => $configFile]);
                return false;
            }

            return true;
        } finally {
            fclose($handle);
        }
    }

    /**
     * Loads the port-forward configuration from disk.
     *
     * @return array<string, mixed>|null
     */
    private function loadConfig(): ?array
    {
        $configFile = $this->getConfigFilePath();
        if (!file_exists($configFile)) {
            return null;
        }

        $content = @file_get_contents($configFile);
        if ($content === false) {
            return null;
        }

        $data = json_decode($content, true);
        if (!is_array($data)) {
            return null;
        }

        $normalized = [];
        foreach ($data as $key => $value) {
            if (is_string($key)) {
                $normalized[$key] = $value;
            }
        }

        return $normalized;
    }

    /**
     * Returns the resolved config file path.
     */
    private function getConfigFilePath(): string
    {
        if (is_file($this->configPath)) {
            return $this->configPath;
        }
        return rtrim($this->configPath, '/') . '/' . self::CONFIG_FILE;
    }

    /**
     * Builds a standardized result array.
     *
     * @return array{success: bool, public_endpoint: string|null, method: string|null, external_ip: string|null}
     */
    private function result(bool $success, ?string $endpoint, ?string $method, ?string $externalIp): array
    {
        return [
            'success' => $success,
            'public_endpoint' => $endpoint,
            'method' => $method,
            'external_ip' => $externalIp,
        ];
    }
}
