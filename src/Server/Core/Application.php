<?php

/**
 * Phlix media server component: Core.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Server\Core;

use Phlix\Common\Container\ContainerFactory;
use Phlix\Common\Database\ConnectionPool;
use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Common\Version;
use Phlix\Auth\RateLimitException;
use Phlix\Hub\HubClient;
use Phlix\Server\Http\Controllers\HubJwksController;
use Phlix\Server\Http\Controllers\MediaUserDataController;
use Phlix\Server\Http\Controllers\SyncPlayController;
use Phlix\Server\Http\Middleware\AccessScheduleMiddleware;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\RequestContext;
use Phlix\Server\Http\Response;
use Phlix\Server\Http\Router;
use Phlix\Server\Http\Routes\AdminRoutes;
use Phlix\Session\SyncPlay\SyncPlayManager;
use Phlix\Server\WebSocket\WebSocketServer;
use Psr\Container\ContainerInterface;

/**
 * Main application entry point for the Phlix Media Server.
 *
 * This class orchestrates HTTP request handling, middleware execution,
 * and route dispatching. It implements a singleton pattern to provide
 * global access to the application instance.
 *
 * @author Phlix Media Server Team
 * @version 1.0.0
 * @description Core application class that bootstraps the server, loads routes, and handles requests.
 * @see \Phlix\Server\Http\Router For route configuration
 * @see \Phlix\Server\Http\Request For request handling
 * @see \Phlix\Server\Http\Response For response generation
 */
class Application
{
    /**
     * S240 — Decision marker for the music detail *query-parameter* route shape.
     *
     * Entity names now travel on a decoded `name` query parameter
     * (`GET /api/v1/music/artist?name=` · `GET /api/v1/music/album?name=[&artist=]`,
     * registered in {@see self::loadMusicRoutes()}) because the relay hub's
     * path-traversal guard rejects percent-encoded slashes in the PATH (by design —
     * S108b pins it and it must stay), which made slash-bearing names like "AC/DC"
     * unreachable via `/api/v1/music/artists/{mbid}` through the relay. Query strings
     * cross the bridge byte-for-byte and every Request entry point percent-decodes
     * them ($_GET, Workerman `parse_str`, relay envelope `parse_str`), so the service
     * receives the literal name. Additive: the existing `{mbid}` path routes are
     * untouched — six shipped clients depend on them. The singular static segments
     * shadow nothing (Router resolves statics before `{param}` patterns; the plural
     * list routes never consume `name`).
     *
     * Mirrored as an executed assertion in
     * {@see \Phlix\Tests\Integration\Server\Http\MusicQueryParamRouteTest}.
     */
    public const MUSIC_QUERY_PARAM_ROUTE_TOKEN = 'S240QRYPARAMX9Q5';

    /** @var Router The router instance for handling request dispatching */
    private Router $router;

    /** @var array<callable> Stack of middleware to apply to requests */
    private array $middleware = [];

    /** @var array<string, mixed> Application configuration array */
    private array $config;

    /** @var ContainerInterface|null PSR-11 container backing this application. */
    private ?ContainerInterface $container = null;

    /** @var ConnectionPool Database connection pool (R5: injected, replacing static calls) */
    private ConnectionPool $connectionPool;

    /**
     * Readiness DB-probe memo (S-server-once-27): monotonic expiry instant and
     * the last verdict. Per-instance on purpose — the resident HTTP workers
     * each probe their OWN pool, and the tests build one Application per case
     * so no cross-test residue is possible.
     *
     * @var array{untilNs: int, database: bool}
     */
    private array $readinessMemo = ['untilNs' => 0, 'database' => false];

    /**
     * How long a readiness DB verdict is reused before re-probing
     * (S-server-once-27). A few seconds is the finding's bound: probe loops
     * run every 5-30 s, and a dead DB must not be re-hit on every request.
     *
     * @since 1.0.x (S-server-once-27)
     */
    private const READINESS_MEMO_SECONDS = 5;

    /** @var Application|null Singleton instance of the application */
    private static ?Application $instance = null;

    /**
     * Creates a new Application instance from an already-built PSR-11 container.
     *
     * This is the canonical entry point in Phase A onwards. The legacy
     * config-path constructor remains available through
     * {@see Application::fromConfigPath()} for backwards compatibility.
     *
     * @param ContainerInterface   $container PSR-11 container built by
     *                                         {@see ContainerFactory::create()}.
     * @param array<string, mixed> $config    Application config (the array
     *                                         returned by config/server.php
     *                                         plus any runtime additions).
     * @param ConnectionPool       $connectionPool Database connection pool (R5).
     *
     * @since 0.10.0
     */
    public function __construct(ContainerInterface $container, array $config, ConnectionPool $connectionPool)
    {
        $this->container = $container;
        $this->config = $config;
        $this->connectionPool = $connectionPool;
        $this->router = new Router($container);
        $this->loadRoutes();

        // S84: ThemeMiddleware used to be registered here as the FIRST global
        // middleware. It substituted the Smarty placeholders
        // `{$theme_css|raw}` / `{$theme_js|raw}` in an already-rendered HTML
        // body; no template has emitted either since the Smarty page renderer
        // was deleted (the `/app` SPA themes itself from @phlix/tokens), so
        // the substitution ran on every HTML response and never matched. It
        // was removed rather than left inert — see ThemeSourceRegistry for
        // the replacement, a validated token-map capability registry.

        // Register the global access-schedule gate from the container. It runs
        // before routing, on the identity the request already carries
        // (userId/profileId, set by RequestAuthenticator), not on RequestContext:
        // route-level AuthMiddleware has not run yet at this point. See scheduleGateFor().
        //
        // phlix-server-http-005: this used to be `if (has()) { register }` with
        // no else arm, so a container that could not supply the middleware
        // silently served with the whole parental schedule gate disabled — a
        // misconfiguration degrading a fail-closed law to fail-open. Same drift
        // class as the S282/S323 admin-gate cures below ("the guard was live
        // but always true"): a boot that cannot enforce schedules must name
        // itself on the error log and refuse to start, not serve ungated.
        if ($container->has(\Phlix\Server\Http\Middleware\AccessScheduleMiddleware::class)) {
            /** @var \Phlix\Server\Http\Middleware\AccessScheduleMiddleware */
            $accessScheduleMiddleware = $container->get(\Phlix\Server\Http\Middleware\AccessScheduleMiddleware::class);
            $this->middleware(function (Request $request, callable $next) use ($accessScheduleMiddleware): Response {
                $result = self::scheduleGateFor($request, $accessScheduleMiddleware);
                if ($result !== null) {
                    // S295: a global middleware short-circuit returns BEFORE
                    // Router::markHeadOnly() runs, so a HEAD refused here used to
                    // ship the refusal body. Flag the reply exactly where this
                    // chain returns (see dispatch()'s docblock).
                    return self::flagHeadShortCircuitReply($request, $result);
                }
                return $next($request);
            });
        } else {
            $message = 'FATAL: the container cannot supply '
                . \Phlix\Server\Http\Middleware\AccessScheduleMiddleware::class
                . '; refusing to start with the access-schedule (parental) gate disabled'
                . ' (phlix-server-http-005).';
            error_log($message);
            throw new \RuntimeException($message);
        }

        self::$instance = $this;
    }

    /**
     * Backwards-compatible factory that mirrors the pre-0.10.0 constructor
     * signature `new Application(string $configPath)`.
     *
     * @param string $configPath Absolute path to a PHP file returning the
     *                           server config array.
     *
     * @return self
     *
     * @throws \RuntimeException If the config file does not exist or does
     *                           not return an array.
     *
     * @since 0.10.0
     *
     * @example
     * ```php
     * $app = Application::fromConfigPath('/etc/phlix/server.php');
     * $app->run();
     * ```
     */
    public static function fromConfigPath(string $configPath): self
    {
        if (!file_exists($configPath)) {
            throw new \RuntimeException("Configuration file not found: {$configPath}");
        }

        /** @var mixed $config */
        $config = include $configPath;

        if (!is_array($config)) {
            throw new \RuntimeException('Configuration file must return an array');
        }

        $normalized = [];
        /** @var mixed $value */
        foreach ($config as $key => $value) {
            if (!is_string($key)) {
                throw new \RuntimeException('Configuration file must return a string-keyed array');
            }
            $normalized[$key] = $value;
        }

        $container = ContainerFactory::create($normalized);
        /** @var ConnectionPool $connectionPool */
        $connectionPool = $container->get(ConnectionPool::class);
        return new self($container, $normalized, $connectionPool);
    }

    /**
     * Gets the singleton Application instance.
     *
     * @return Application|null The singleton instance, or null if not yet constructed
     *
     * @description Returns the global application instance for access throughout the application.
     *
     * @deprecated 0.10.0 Resolve services through the PSR-11 container
     *             ({@see ContainerInterface::get()}) instead of reaching for
     *             this singleton. Slated for removal in Phase B once all
     *             callers are migrated.
     */
    public static function getInstance(): ?Application
    {
        return self::$instance;
    }

    /**
     * Get the PSR-11 container that backs this application.
     *
     * @return ContainerInterface|null Null only when the application was
     *                                  built without a container (legacy
     *                                  test helpers).
     *
     * @since 0.10.0
     */
    public function getContainer(): ?ContainerInterface
    {
        return $this->container;
    }

    /**
     * Loads all application routes.
     *
     * Registers health check, system info, and API v1 routes.
     * Override this method in subclasses to add custom routes.
     *
     * @return void
     *
     * @see loadApiRoutes() For API route loading
     */
    private function loadRoutes(): void
    {
        // Health check endpoint - verifies server is responsive
        $this->router->get('/health', function (Request $request): Response {
            return (new Response())->json([
                'status' => 'ok',
                'timestamp' => time(),
                'version' => Version::STRING,
            ]);
        });

        // S-server-once-27 (findings once-039 + once-040): dependency-aware
        // readiness, kept SEPARATE from the cheap liveness /health above so the
        // systemd/Docker/k8s liveness story (which MUST answer even while the
        // DB or the WS worker is down — that is the whole point of liveness) is
        // undisturbed. Once-039: /health answers status:ok without probing any
        // dependency; once-040: a persistent WS-listener failure (start.php
        // "The WS worker is best-effort" catch) is invisible to shipped probes.
        //
        // Both probes still run on every request; what changed under S-http-040
        // (finding http-056, AUTHZ-005) is that their individual verdicts no
        // longer ride the wire. The body used to carry `checks.database.ok`
        // and `checks.websocket.ok`/`listening`, so an unauthenticated scanner
        // could read WHICH dependency was down and from that infer the shape of
        // the deployment — an infrastructure oracle, which is exactly what a
        // public rail must not be. The aggregate is what every real consumer
        // already gates on: the HTTP code (200 only when EVERY checked
        // dependency is up, 503 otherwise) plus the single `status` token
        // beside it, ok/degraded — the key deploy.yaml greps and the shape the
        // k8s readinessProbe reads. Which probe failed is operator knowledge
        // and stays server-side: the DB verdict is still memoized a few seconds
        // (self::READINESS_MEMO_SECONDS) so a probe loop cannot stampede the
        // pool, the WebSocket verdict is still the cheap cross-process heartbeat
        // read (WebSocketServer::isLivenessFresh) and never a live socket
        // touch, and neither verdict is echoed to a caller who has not
        // authenticated. Monitoring that needs the per-dependency story belongs
        // behind auth, not on this open rail.
        $this->router->get('/readiness', function (Request $request): Response {
            $database = $this->probeDatabase();
            $websocket = WebSocketServer::isLivenessFresh();
            $ready = $database && $websocket;

            return (new Response())->status($ready ? 200 : 503)->json([
                'status' => $ready ? 'ok' : 'degraded',
                'timestamp' => time(),
                'version' => Version::STRING,
            ]);
        });

        // System info endpoint - returns server metadata.
        // L-3 (security scan): this route is registered with NO middleware
        // (openapi `x-phlix-middleware: []`), so every key here is anonymous
        // public. It used to also ship `php_version` (PHP_VERSION) and
        // `workerman_version` (Workerman\Worker::VERSION) — a free stack-
        // fingerprint telling any internet scanner exactly which published
        // CVEs apply to this host. The estate consumer sweep found ONE
        // reader (phlix-windows-client src/main/versionCheck.ts, re-targeted
        // in 992c7f0) and it reads only the top-level `version`, falling back
        // open on 404 — so the two extras are DROPPED outright rather than
        // admin-gated: gating keys nobody fetches adds surface, not safety.
        // `server` + `version` remain: that IS the update-check contract.
        $this->router->get('/system/info', function (Request $request): Response {
            $serverConfig = $this->config['server'] ?? [];
            $serverName = is_array($serverConfig) && isset($serverConfig['name']) && is_string($serverConfig['name'])
                ? $serverConfig['name']
                : 'Phlix Media Server';

            // SRV-49: the EFFECTIVE signup/password minimum length so a client
            // can show the real policy before submitting. Additive; value is
            // the clamped integer only (no secret material). Degrades to the
            // absolute floor when the settings store is unavailable.
            $passwordPolicy = new \Phlix\Auth\PasswordPolicy($this->optionalSettingsRepository());

            return (new Response())->json([
                'server' => $serverName,
                'version' => Version::STRING,
                'password_min_length' => $passwordPolicy->minLength(),
            ]);
        });

        // F6: Job health endpoint - reports stuck/running transcode + scan job
        // counts, oldest age, and the last reaper run time.
        // L-2 (security audit 2026-09-30): GATED. Despite living under the
        // `/admin` prefix this rail was registered with no middleware at all,
        // leaking job counts, oldest-job ages and reaper timing to anonymous
        // callers. Estate-wide grep found ZERO consumers of this path — only
        // generated route manifests (contracts TS, client/hub test fixtures);
        // infra probes use `/health`. Same-forearm parity: the sibling
        // `/api/v1/health/network` S437 flip (AuthMiddleware above).
        $this->router->group('', function (Router $r): void {
            $r->get('/admin/health/jobs', function (Request $request): Response {
                // The container is always set when loadRoutes() is called (from the
                // constructor), but PHPStan sees the property as ?ContainerInterface.
                // Guard against null to satisfy the type checker.
                if ($this->container === null) {
                    return (new Response())->status(500)->json(['error' => 'Server misconfiguration']);
                }

                /** @var \Phlix\Media\Transcoding\TranscodeManager $transcodeManager */
                $transcodeManager = $this->container->get(\Phlix\Media\Transcoding\TranscodeManager::class);
                /** @var \Phlix\Media\Library\ScanJobRepository $scanRepo */
                $scanRepo = $this->container->get(\Phlix\Media\Library\ScanJobRepository::class);

                $transcodeStats = $transcodeManager->getTranscodeJobStats();
                $scanStats = $scanRepo->getRunningJobStats();
                $lastReaperRun = $transcodeManager->getLastReaperRun();

                return (new Response())->json([
                    'transcode_jobs' => [
                        'running' => $transcodeStats['running'],
                        'oldest_age_seconds' => $transcodeStats['oldest_age_seconds'],
                        'oldest_started_at' => $transcodeStats['oldest_started_at'],
                    ],
                    'scan_jobs' => [
                        'running' => $scanStats['running'],
                        'oldest_age_seconds' => $scanStats['oldest_age_seconds'],
                        'oldest_started_at' => $scanStats['oldest_started_at'],
                    ],
                    'reaper' => [
                        'last_run_at' => $lastReaperRun !== null ? date('c', $lastReaperRun) : null,
                    ],
                ]);
            });
        }, [new \Phlix\Server\Http\Middleware\AuthMiddleware()]);

        // P3B-S7: Network health monitoring endpoints.
        // S211: resolves through {@see self::resolveConfigDir()} — in production
        // the same absolute `hub.config_dir` `HubServicesProvider` binds, so the
        // fallback `HubClient` in `HealthController::getHubClient()` still finds
        // enrollment files where the container-wired `HubClient` looks.
        $configDir = $this->resolveConfigDir();
        $healthController = new \Phlix\Server\Http\Controllers\Admin\HealthController(
            $this->container,
            $configDir,
        );

        // Relay + network health: S437 — auth-gated to match every sibling
        // `/api/v1/*` telemetry route. These two endpoints were the only health
        // routes registered WITHOUT AuthMiddleware while `relayHealth` returns
        // `relay.lastConnectError` / `lastConnectErrorAt`, whose raw text is
        // recorded by {@see \Phlix\Hub\RelayConsumer::recordConnectError()} as
        // `': ' . $e->getMessage()` — that leaks the hub host:port and socket
        // error string to any anonymous caller (info disclosure, widened by S40).
        // The sole consumers are the authenticated admin UI
        // (`@phlix/ui` `api/admin/networkHealth`), so gating behind the same
        // AuthMiddleware the siblings use (`:545`/`:591`) preserves parity and
        // needs no client change.
        //
        // Deliberate open liveness stays on the SEPARATE bare `/health` route
        // (status/timestamp/version only, Application.php:215). Docker
        // HEALTHCHECK, k8s probes and scripts/docker-boot-smoke.sh all target
        // `/health` — never `/api/v1/health/relay|network` — so this gate breaks
        // no infra probe. Registered inside a nested `''`-prefix group with the
        // full path so the METHOD+PATH tuples are byte-for-byte unchanged
        // (Router::addRoute keeps `$path` verbatim when the prefix is empty);
        // only middleware attachment moves.
        $this->router->group(
            '',
            function (Router $r) use ($healthController): void {
                // Relay health: tunnel status, hub heartbeat status, active sessions.
                $r->get(
                    '/api/v1/health/relay',
                    fn(Request $request, array $params): Response => $healthController->relayHealth($request, $params)
                );

                // Network health: hub heartbeat round-trip latency snapshot.
                $r->get(
                    '/api/v1/health/network',
                    fn(Request $request, array $params): Response => $healthController->networkHealth($request, $params)
                );
            },
            [new \Phlix\Server\Http\Middleware\AuthMiddleware()]
        );

        // JWKS endpoint for hub-to-server JWT verification
        $this->router->get('/.well-known/jwks.json', function (Request $request, array $params): Response {
            $controller = $this->getHubJwksController();
            return $controller->handle($request, $params);
        });

        // API v1 routes
        $this->loadApiRoutes();
    }

    /**
     * Loads API v1 routes.
     *
     * Registers the user-facing JSON API surface: authentication, sessions,
     * media playback, WebAuthn, DLNA renderer control, Chromecast, AirPlay,
     * Roku, and admin integrations. Override in subclasses to add additional
     * API routes.
     *
     * @return void
     */
    private function loadApiRoutes(): void
    {
        // API routes. Wire new routes here following the existing pattern;
        // controller responsibilities live under src/Server/Http/Controllers/.
        $this->router->get('/api/v1', function (Request $request): Response {
            return (new Response())->json([
                'api' => 'Phlix Media Server',
                'version' => 'v1',
                'endpoints' => '/health, /system/info',
            ]);
        });

        // Servers list endpoint — returns the local server info for the admin
        // "all servers" dropdown (Issue 1 fix)
        // L-1 (security audit 2026-09-30): GATED. Estate-wide grep found the
        // only consumer to be phlix-ui's AdminServersApi (MetricsPage /
        // ServerSelector), which authenticates via Bearer through ApiClient's
        // default LocalStorageTokenStore — no anonymous dependency. Hub relay
        // traffic reaches this rail with a populated $request->userId (the
        // 'hub-relay' sentinel fallback in RelayConsumer), so hub mode is
        // unaffected. Sibling parity: /api/v1/health/network (S437) gate flip.
        //
        // The generated-id fallback is memoised per process: before this, an
        // UNENROLLED server handed out a fresh random UUID on EVERY request,
        // so the dropdown's "server" identity churned with every poll (and the
        // endpoint made its cache/monitoring useless). Enrollment/config ids
        // still re-read per request — a live enrollment must take effect
        // without a restart; only the anonymous fallback is stabilised.
        /** @var string|null Process-stable fallback id for an unenrolled server. */
        $resolvedServerId = null;
        $this->router->group('', function (Router $r) use (&$resolvedServerId): void {
            $r->get('/api/v1/servers', function (Request $request) use (&$resolvedServerId): Response {
                return (new Response())->json([
                    'success' => true,
                    'data' => [$this->selfServerEntry($resolvedServerId)],
                ]);
            });

            // xrepo__server-ui (Major): the admin MetricsPage detail card fetches
            // GET /api/v1/servers/{id}; the route never existed server-side, so the
            // card 404s forever on a server host. The server answers ONLY its own
            // id — the same identity ladder the list publishes, plus the build
            // `version` — and 404s every other id (it must never impersonate a
            // fleet member). Fleet metrics fields (uptime/session/library/storage
            // counts) are deliberately omitted: no truthful request-time source
            // exists here, and the ui degrades absent numbers to 0 by design.
            $r->get(
                '/api/v1/servers/{id}',
                function (Request $request, array $params) use (&$resolvedServerId): Response {
                    $entry = $this->selfServerEntry($resolvedServerId);

                    $requested = $params['id'] ?? null;
                    if (!is_string($requested) || $requested !== $entry['id']) {
                        return (new Response())->status(404)->json(['error' => 'Server not found']);
                    }

                    return (new Response())->json([
                        'success' => true,
                        'data' => $entry + ['version' => \Phlix\Common\Version::STRING],
                    ]);
                },
            );
        }, [new \Phlix\Server\Http\Middleware\AuthMiddleware()]);

        // Username/password authentication endpoints. The controller validates
        // input and delegates to AuthManager; `me` enforces 401 internally by
        // checking $request->userId (set by upstream auth middleware), matching
        // the pattern used by /api/v1/me/continue-watching on SessionController.
        $authController = $this->getAuthController();
        $this->router->post('/api/v1/auth/register', [$authController, 'register']);
        $this->router->post('/api/v1/auth/login', [$authController, 'login']);
        $this->router->post('/api/v1/auth/refresh', [$authController, 'refresh']);
        // CP-004 (cookie design §2.2): the JSON twin of the form logout the
        // hosted SPA has been POSTing since @phlix/ui v0.99.26 — 204, jar
        // cleared on every accepted arm, watermark bump when attached.
        $this->router->post('/api/v1/auth/logout', [$authController, 'logoutJson']);
        $this->router->get('/api/v1/auth/me', [$authController, 'me']);

        // S-server-once-33: redemption of admin-issued reset tokens. Public by
        // necessity (the account is latched while the hold is set), and safe
        // because possession of the 256-bit token is the credential — it is
        // stored only as an argon2id hash and expires with the row. The
        // handler never mints a session; it swaps the token for a new password.
        $resetController = $this->getPasswordResetController();
        $this->router->post('/api/v1/auth/reset-password', [$resetController, 'redeem']);

        // Browser-form aliases for the login / register / refresh
        // endpoints. A browser page submits form-encoded data to
        // `/auth/login` and `/auth/register` without the `/api/v1` prefix —
        // without these aliases the browser flow 404s. AuthController detects
        // these path-prefixed hits via isBrowserRequest() and replies with a
        // 302 + session cookies instead of a JSON token blob; the failure
        // redirects target the legacy `/login`/`/auth/register` pages, whose
        // query-carrying mapping to the SPA lives in HttpHandler::legacyRedirect().
        $this->router->post('/auth/register', [$authController, 'register']);
        $this->router->post('/auth/login', [$authController, 'login']);
        $this->router->post('/auth/refresh', [$authController, 'refresh']);
        // GET so a plain `<a href="/auth/logout">` works without JS.
        $this->router->get('/auth/logout', [$authController, 'logout']);
        $this->router->post('/auth/logout', [$authController, 'logout']);

        // CP-029 / D-1a: the session-family surface. Guarded (AuthMiddleware)
        // where login/register/refresh cannot be — these act on the CURRENT
        // identity, which only an authenticated bearer or cookie carries. The
        // rows are the auth path's own login families (migration 127), NOT the
        // legacy `/api/v1/me/sessions` playback-device registry.
        $this->router->group(
            '',
            function (Router $r) use ($authController, $resetController): void {
                $r->get('/api/v1/auth/sessions', [$authController, 'listTokenSessions']);
                $r->delete('/api/v1/auth/sessions/{id}', [$authController, 'revokeTokenSession']);
                // S-server-once-33: authenticated self-service password change.
                // Guarded (AuthMiddleware) — it proves the CURRENT password and
                // rewrites the hash through the repository choke point, which
                // revokes every JWT/session family on the account, caller's own
                // credentials included.
                $r->post('/api/v1/auth/me/password', [$resetController, 'changePassword']);
            },
            [new \Phlix\Server\Http\Middleware\AuthMiddleware()]
        );

        // S44/S45/S47: every external-auth-provider route is wired in ONE place —
        // {@see \Phlix\Server\Http\AuthProviderRouteRegistrar} — so a provider can
        // never ship with its routes silently unregistered (the S44 dead-OIDC
        // root cause). It registers the unauthenticated OIDC authorize/callback
        // login flow AND the authenticated identity-management group (list, link
        // OIDC/LDAP, and the S47 DELETE unlink), all behind AuthMiddleware where
        // required. Controllers are `[Class, method]` handlers resolved lazily per
        // request from the container so their injected deps (UserIdentityRepository,
        // provider registry, DB-backed OIDC state store) are built once the pool
        // is ready.
        if ($this->container !== null) {
            (new \Phlix\Server\Http\AuthProviderRouteRegistrar())->register($this->router);
        }

        // S518 (AD-25): quick-connect device pairing — the server half of the
        // TV QR flow. Auth placement is decided per-leg and documented in full
        // on \Phlix\Server\Http\Controllers\Auth\QuickConnectController; in one
        // line: initiate/status/token are PUBLIC because the pairing device has
        // no credential yet (each leg's bearer proof is the pairing secret or
        // the limiter-bounded code), and approve is the ONLY route that sits
        // behind AuthMiddleware — approval is an act of an existing session,
        // mirroring the S45/S47 /auth/identities group registered just above.
        // Every leg is rate-limited through the standard RateLimitProfiles
        // seams (initiate/status+token per IP, approve per user).
        $quickConnectController = $this->getQuickConnectController();
        $this->router->post(
            '/api/v1/auth/quick-connect/initiate',
            [$quickConnectController, 'initiate']
        );
        $this->router->get(
            '/api/v1/auth/quick-connect/{code}/status',
            [$quickConnectController, 'status']
        );
        $this->router->post(
            '/api/v1/auth/quick-connect/{code}/token',
            [$quickConnectController, 'token']
        );
        $this->router->group(
            '',
            function (Router $r) use ($quickConnectController): void {
                $r->post('/api/v1/auth/quick-connect/{code}/approve', [$quickConnectController, 'approve']);
            },
            [new \Phlix\Server\Http\Middleware\AuthMiddleware()]
        );

        // S518 (AD-27): the consent-gated CLIENT telemetry tick. Public on
        // purpose — consenting clients heartbeat before (or without) pairing,
        // and the opt-in flag in the body is the gate the handler enforces
        // fail-fast; storage failures are swallowed into a 200 by contract.
        // The admin census read that survey-c pairs with it sits in the same
        // AdminMiddleware shape as every other /api/v1/admin surface.
        $this->router->post('/api/v1/telemetry/heartbeat', [$quickConnectController, 'heartbeat']);
        if ($this->container !== null) {
            try {
                /** @var \Phlix\Server\Http\Middleware\AdminMiddleware $telemetryAdminMiddleware */
                $telemetryAdminMiddleware = $this->container->get(\Phlix\Server\Http\Middleware\AdminMiddleware::class);
                $this->router->group(
                    '',
                    function (Router $r) use ($quickConnectController): void {
                        $r->get('/api/v1/admin/telemetry/clients', [$quickConnectController, 'adminClients']);
                    },
                    [$telemetryAdminMiddleware],
                );
            } catch (\Throwable $e) {
                LoggerFactory::get(LogChannels::APPLICATION)->error(
                    'routes: admin telemetry clients endpoint not registered: ' . $e->getMessage(),
                );
                // Admin middleware unavailable — route not registered (same
                // posture as every other admin loader in this class).
            }
        }

        // Hub JWT exchange endpoint
        $this->router->post('/api/v1/auth/hub-token', function (Request $request, array $params): Response {
            $controller = $this->getHubTokenController();
            return $controller->handle($request, $params);
        });

        // Media index endpoint (Step 8.3) — auth-gated, and since
        // S-server-once-24 the SOLE registration: the WebPortalRouter shadow
        // rail it mirrored is deleted (Application dispatches first and this
        // handler never 404s, so the portal copy was unreachable for every
        // wired construction). Returns bucket metadata for any indexable
        // field (name, year, rating, runtime, date_added), scoped to the same
        // filters as GET /api/v1/media — specifically the ten keys this
        // closure reads (search/yearFrom/yearTo/libraryId/field/order via
        // queryString + genres/ratings/actors/companies via $request->query);
        // openapi.yaml now documents exactly that surface.
        if ($this->container !== null) {
            $container = $this->container;
            $this->router->group(
                '',
                function (Router $r) use ($container): void {
                    $r->get('/api/v1/media/index', function (
                        Request $request,
                        array $params
                    ) use ($container): Response {
                        // Extract media query params (pattern from the legacy
                        // WebPortalRouter extractor — this closure reads only
                        // the ten keys below; the portal rail is gone per
                        // S-server-once-24.)
                        $paramsArr = [];
                        $search = $request->queryString('search');
                        if ($search !== null && $search !== '') {
                            $paramsArr['search'] = $search;
                        }
                        $genres = $request->query['genres'] ?? null;
                        if (is_array($genres) && count($genres) > 0) {
                            $paramsArr['genres'] = array_filter($genres, 'is_string');
                        }
                        $yearFrom = $request->queryString('yearFrom');
                        if ($yearFrom !== null && is_numeric($yearFrom)) {
                            $paramsArr['yearFrom'] = (int) $yearFrom;
                        }
                        $yearTo = $request->queryString('yearTo');
                        if ($yearTo !== null && is_numeric($yearTo)) {
                            $paramsArr['yearTo'] = (int) $yearTo;
                        }
                        $ratings = $request->query['ratings'] ?? null;
                        if (is_array($ratings) && count($ratings) > 0) {
                            $paramsArr['ratings'] = array_filter($ratings, 'is_string');
                        }
                        $actors = $request->query['actors'] ?? null;
                        if (is_array($actors) && count($actors) > 0) {
                            $paramsArr['actors'] = array_filter($actors, 'is_string');
                        }
                        $companies = $request->query['companies'] ?? null;
                        if (is_array($companies) && count($companies) > 0) {
                            $paramsArr['companies'] = array_filter($companies, 'is_string');
                        }

                        $libraryIdRaw = $request->queryString('libraryId');
                        $libraryId = ($libraryIdRaw !== null && $libraryIdRaw !== '') ? $libraryIdRaw : null;

                        $field = $request->queryString('field') ?? 'name';
                        $order = strtolower($request->queryString('order') ?? 'asc');

                        try {
                            /** @var \Phlix\Media\Library\ItemRepository $itemRepository */
                            $itemRepository = $container->get(\Phlix\Media\Library\ItemRepository::class);
                        } catch (\Throwable) {
                            return (new Response())->status(503)->json(['error' => 'Service unavailable']);
                        }

                        // Parental cap parity with WebPortalRouter's A-Z index: thread
                        // the ACTIVE profile's cap into the SAME bucket query so counts
                        // match the capped rows. No-op (null filter) for the owner
                        // and un-capped profiles; an unidentified request gets a
                        // deny-all cap (S235). This route is AuthMiddleware-gated,
                        // so that is a default, not a reachable state.
                        try {
                            /** @var \Phlix\Media\Library\RatingGate $ratingGate */
                            $ratingGate = $container->get(\Phlix\Media\Library\RatingGate::class);
                            $ratingFilter = $ratingGate->resolveFilterForUser($request->userId ?? '');
                            if ($ratingFilter !== null) {
                                $paramsArr['allowedRatings'] = $ratingFilter['allowedRatings'];
                                $paramsArr['allowUnrated'] = $ratingFilter['allowUnrated'];
                            }
                        } catch (\Throwable $e) {
                            // R18-01: the S235 docblock above promises a deny-all
                            // cap for unidentified requests — a broken gate must
                            // not hand back what a missing identity never gets.
                            // Degrade to RatingGate::denyAll() (the same array
                            // resolveFilterForUser() answers with), never to
                            // uncapped: storage layout of the parental filter is
                            // a safety property, not an optimization. denyAll()
                            // is static, so it resolves without the container.
                            LoggerFactory::get(LogChannels::APPLICATION)->error(
                                'routes: search gate unavailable; degrading to deny-all: ' . $e->getMessage(),
                            );
                            $denyAll = \Phlix\Media\Library\RatingGate::denyAll();
                            $paramsArr['allowedRatings'] = $denyAll['allowedRatings'];
                            $paramsArr['allowUnrated'] = $denyAll['allowUnrated'];
                        }

                        $rawBuckets = $itemRepository->valueBuckets($field, $paramsArr, $libraryId);

                        $indexBuckets = new \Phlix\Media\Library\IndexBuckets();
                        $buckets = $indexBuckets->build($field, $rawBuckets, $order);
                        $buckets = $indexBuckets->withOffsets($buckets);

                        $total = array_sum(array_column($buckets, 'count'));

                        return (new Response())->json([
                            'field' => $field,
                            'buckets' => $buckets,
                            'total' => $total,
                        ]);
                    });
                },
                [new \Phlix\Server\Http\Middleware\AuthMiddleware()]
            );
        }

        // Media item playback-info + download endpoints — REQUIRE a signed-in user.
        //
        // Playback-info was registered ungated. {@see \Phlix\Server\Workerman\HttpHandler} —
        // the Workerman daemon, and the ONLY entry point that dispatches THIS
        // router — runs it first and falls through to WebPortalRouter only when it
        // answers 404 (HttpHandler.php:241-269), so an anonymous caller got a 200
        // with the full playback plan (container/codec details, direct-play URL,
        // audio/subtitle track list). (The pre-S171 CGI front controller
        // never dispatched this router at all: it built its own Router,
        // registered only the admin group, and sent every other `/api/` path
        // straight to WebPortalRouter — deleted by S171.) Registered inside an
        // AuthMiddleware group using the same nested `''`-prefix + full-path
        // pattern as the marker/extras group below.
        //
        // NOT the same thing as the parental RatingGate the handler applies: that
        // one narrows what an AUTHENTICATED user may see (and deliberately answers
        // 404, never 403, so a refusal cannot confirm the item exists). This group
        // only establishes that there IS a user.
        //
        // Download URL/info endpoint — REQUIRES a signed-in user (S423).
        //
        // It used to be registered PUBLIC because it only mints a signed URL,
        // never bytes. That posture was load-bearing for nothing: the route has
        // no SignedUrlMiddleware (no signature is checked on it), so after S235
        // made the anonymous RatingGate case a deny-all cap, EVERY anonymous
        // request already got a 404 from the handler — a de-facto-authenticated
        // route whose posture lived only inside the gate, three layers away
        // from where a reader looks. The estate census at S423 confirmed no
        // client ever called it without a Bearer token (ui goes through the
        // shared authed ApiClient; console's `downloadMedia()` is `authed()`
        // in source and in the shipped phar; tizen/roku/windows/mobile never
        // call it — mobile's offline path resolves `stream_url` from the
        // authenticated item detail instead), so the deny now happens where it
        // should: at the middleware, before the handler. The handler-side
        // fail-closed gate stays as defence-in-depth for any other caller.
        $mediaItemController = $this->getMediaItemController();
        // S-http-03 (phlix-server-http-003): the trickplay advertisement and the
        // chapter-thumbnail rail joined this AuthMiddleware group. Their public
        // posture predated the legacy page-dispatch escape S-http-01b removed —
        // anonymous reachability was leftover routing, not a kept promise — and
        // both rails carry frame-accurate copies of rated media, so they inherit
        // playback's proof-of-session gate. The live consumers already attach
        // Bearer here (ui ApiClient.getTrickplay, console authed GET; the chapter
        // rail has no headerless caller). The M-2 handler-side cap check (scan
        // @9e765895) stays as defence-in-depth for relay/direct callers, with the
        // 404-never-403 shape unchanged. The BYTES the trickplay advertisement
        // points at (/trickplay/{jobId}/…) are loaded by <img>/raw fetches that
        // cannot attach a header, so they ride SignedUrlMiddleware with
        // profile-bound minted tokens — see loadTrickplayRoutes() and
        // MediaItemController::getTrickplay().
        $this->router->group(
            '',
            function (Router $r) use ($mediaItemController): void {
                $r->get('/api/v1/media/{id}/playback-info', [$mediaItemController, 'getPlaybackInfo']);
                $r->get('/api/v1/media/{id}/download', [$mediaItemController, 'getDownload']);
                $r->get('/api/v1/media/{id}/trickplay', [$mediaItemController, 'getTrickplay']);
                $r->get('/api/v1/media/{id}/chapters/{index}/thumbnail', [$mediaItemController,
                    'getChapterThumbnail']);
            },
            [new \Phlix\Server\Http\Middleware\AuthMiddleware()]
        );

        // Interactive per-item metadata match (S5). Admin-gated inside the
        // controller (same protection as the whole-library match endpoint).
        $mediaMatchController = $this->getMediaMatchController();
        $this->router->get('/api/v1/media/{id}/match/search', [$mediaMatchController, 'search']);
        $this->router->post('/api/v1/media/{id}/match/apply', [$mediaMatchController, 'apply']);

        // Candidate poster listing and poster selection (Step 15.1/15.2).
        // Admin-gated inside the controller.
        $mediaPosterController = $this->getMediaPosterController();
        $this->router->get('/api/v1/media/{id}/posters', [$mediaPosterController, 'listPosters']);
        $this->router->put('/api/v1/media/{id}/poster', [$mediaPosterController, 'setPoster']);

        // On-demand transcode: start (or reuse) an HLS job for a media item, and
        // poll its readiness. The web player calls these when a file can't be
        // direct-played; the master playlist URL is served by HlsController.
        //
        // BOTH routes REQUIRE a signed-in user.
        //
        // `start` ungated let an anonymous caller SPAWN a detached FFmpeg encode
        // (a resource-exhaustion vector) and receive the signed HLS
        // master/variant/subtitle URLs for the result.
        //
        // `status` ungated *appeared* safe because an anonymous probe with a
        // made-up job id gets a 401 — but that 401 was the HttpHandler
        // fall-through (this router 404s the unknown job, and WebPortalRouter's
        // then-live shadow copy of the path, inside its AuthMiddleware group,
        // answered the 401; S-server-once-24 deleted that copy, so the gate
        // registered here is now the only defence on every outcome). A REAL job id never
        // 404s here, so it was answered 200 to an anonymous caller, handing back
        // the signed `master_url`, `variants[].url` and subtitle URLs
        // ({@see \Phlix\Server\Http\Controllers\TranscodeController::status()}).
        // The parental branch there is no defence either: `resolveRatingFilter()`
        // returns null for an anonymous caller, so the cap check is skipped
        // entirely.
        //
        // Same nested `''`-prefix group pattern as playback-info above; gating all
        // three is safe because the web SPA and the native clients send
        // `Authorization: Bearer`, and the only callers that ever hold a job id are
        // the ones that just called `start()` (now gated). hls.js/<video> never
        // touch these routes — they fetch the SIGNED `/hls/...` URLs the response
        // hands back, which stay unauthenticated.
        $transcodeController = $this->getTranscodeController();
        $this->router->group(
            '',
            function (Router $r) use ($transcodeController): void {
                $r->post('/api/v1/media/{id}/transcode', [$transcodeController, 'start']);
                $r->get('/api/v1/transcode/{jobId}/status', [$transcodeController, 'status']);
            },
            [new \Phlix\Server\Http\Middleware\AuthMiddleware()]
        );

        // Marker + extras endpoints — per-item metadata from the DB (intro/outro
        // markers for the "skip intro" UI, bulk per-show export, trailers and
        // other extras). Require a signed-in user (same as the media listings).
        $markerController = $this->getMarkerController();
        $extrasController = $this->getExtrasController();
        $subtitleController = $this->getSubtitleController();
        $remoteSubtitleController = $this->getRemoteSubtitleController();
        $this->router->group(
            '',
            function (Router $r) use (
                $markerController,
                $extrasController,
                $subtitleController,
                $remoteSubtitleController
            ): void {
                $r->get('/api/v1/media/{id}/markers', [$markerController, 'getMarkers']);
                $r->get('/api/v1/media/{id}/markers/intro', [$markerController, 'getIntroMarker']);
                $r->get('/api/v1/media/{id}/markers/outro', [$markerController, 'getOutroMarker']);
                $r->get('/api/v1/shows/{id}/markers/bulk', [$markerController, 'getShowMarkers']);
                $r->get('/api/v1/media/{id}/extras', [$extrasController, 'getExtras']);
                $r->get('/api/v1/media/{id}/trailers', [$extrasController, 'getTrailers']);
                $r->get('/api/v1/media/{id}/extras/other', [$extrasController, 'getOtherExtras']);
                // On-demand REMOTE (provider-plugin) subtitle search + download
                // (F3). Registered BEFORE the embedded-track `/subtitles/{index}`
                // route below so `/subtitles/search` (a literal segment) is not
                // shadowed by the `{index}` placeholder. Download attaches the
                // fetched subtitle as an external track and returns it.
                $r->get('/api/v1/media/{id}/subtitles/search', [$remoteSubtitleController, 'search']);
                $r->post('/api/v1/media/{id}/subtitles/download', [$remoteSubtitleController, 'download']);
                // On-demand subtitle tracks for a direct-play client (no HLS
                // sidecars): list the embedded text tracks. (The per-track
                // extraction endpoint is registered below under the signed-URL
                // gate — a <track> element can't attach a Bearer header.)
                $r->get('/api/v1/media/{id}/subtitles', [$subtitleController, 'listTracks']);
            },
            [new \Phlix\Server\Http\Middleware\AuthMiddleware()]
        );

        // Subtitle extraction is fetched by a <track> element, which cannot
        // attach an Authorization header — so like /media/{id}/stream it
        // accepts an existing session OR the signed `?exp&sig` token that
        // playback-info's subtitle_tracks[].url carries (see StreamTrackShaper).
        $this->router->group(
            '',
            function (Router $r) use ($subtitleController, $remoteSubtitleController): void {
                // Downloaded external subtitle, served by row id as text/vtt.
                // Registered BEFORE `/subtitles/{index}` — its two-segment path
                // does not collide with the single-segment `{index}`, but keeping
                // it first is defensive and matches the search-route ordering.
                $r->get(
                    '/api/v1/media/{id}/subtitles/external/{streamId}',
                    [$remoteSubtitleController, 'serveExternal']
                );
                $r->get('/api/v1/media/{id}/subtitles/{index}', [$subtitleController, 'getTrack']);
            },
            [new \Phlix\Server\Http\Middleware\SignedUrlMiddleware()]
        );

        // Skip/intros marker CRUD (P3-S1) — user-editable markers stored in media_markers table.
        // Note: GET /api/v1/media/{id}/markers is handled by MarkerController (skip marker set).
        // MediaMarkerController handles user marker CREATE and DELETE only.
        $mediaMarkerController = $this->getMediaMarkerController();
        $this->router->group(
            '',
            function (Router $r) use ($mediaMarkerController): void {
                // Note: GET /api/v1/media/{id}/markers is NOT registered here to avoid
                // conflicting with MarkerController's skip marker set endpoint.
                // User marker creation and deletion:
                $r->post('/api/v1/media/{id}/markers', [$mediaMarkerController, 'createMarker']);
                $r->delete('/api/v1/media/{id}/markers/{markerId}', [$mediaMarkerController, 'deleteMarker']);
            },
            [new \Phlix\Server\Http\Middleware\AuthMiddleware()]
        );

        // Session management endpoints — auth-gated rails (S-http-05). The seven
        // registrations moved from bare into the [AuthMiddleware] group so an
        // anonymous request is refused at the gate (401 auth.required) instead of
        // reaching handler-side checks; inside the handlers, an ownership miss now
        // answers with the uniform 404 an absent session id produces (no 403
        // oracle — the CollectionController law applied to playback sessions).
        $sessionController = $this->getSessionController();
        $this->router->group(
            '',
            function (Router $r) use ($sessionController): void {
                $r->post('/api/v1/sessions', [$sessionController, 'createSession']);
                $r->get('/api/v1/sessions/{id}/progress', [$sessionController, 'getProgress']);
                $r->post('/api/v1/sessions/{id}/progress', [$sessionController, 'reportProgress']);
                // Explicit "playback finished" signal (S30). Finalizes watch-time stats
                // and removes the item from Continue Watching via markAsWatched/clearProgress.
                $r->post('/api/v1/sessions/{id}/complete', [$sessionController, 'completePlayback']);
                $r->get('/api/v1/me/continue-watching', [$sessionController, 'getContinueWatching']);
                $r->get('/api/v1/me/sessions', [$sessionController, 'listSessions']);
                $r->delete('/api/v1/sessions/{id}', [$sessionController, 'endSession']);
            },
            [new \Phlix\Server\Http\Middleware\AuthMiddleware()]
        );

        // Watch state endpoints (Step 11.6) — auth-gated, same as session routes.
        if ($this->container !== null) {
            try {
                /** @var MediaUserDataController $mediaUserDataController */
                $mediaUserDataController = $this->container->get(MediaUserDataController::class);
                $this->router->group(
                    '',
                    function (Router $r) use ($mediaUserDataController): void {
                        $r->post('/api/v1/media/{id}/watched', [$mediaUserDataController, 'markWatched']);
                        $r->post('/api/v1/media/{id}/unwatched', [$mediaUserDataController, 'markUnwatched']);
                    },
                    [new \Phlix\Server\Http\Middleware\AuthMiddleware()]
                );
            } catch (\Throwable $e) {
                LoggerFactory::get(LogChannels::APPLICATION)->error(
                    'routes: media watched/unwatched endpoints not registered: ' . $e->getMessage(),
                );
                // MediaUserDataController not available — routes not registered
            }
        }

        // Media item action endpoints — auth-gated.
        if ($this->container !== null) {
            try {
                $mediaItemController = $this->getMediaItemController();
                $this->router->group(
                    '',
                    function (Router $r) use ($mediaItemController): void {
                        $r->get('/api/v1/media/{id}/missing-episodes', [$mediaItemController, 'getMissingEpisodes']);
                        $r->patch('/api/v1/media/{id}/metadata', [$mediaItemController, 'updateMetadata']);
                        $r->post('/api/v1/shuffle', [$mediaItemController, 'shufflePlay']);
                    },
                    [new \Phlix\Server\Http\Middleware\AuthMiddleware()]
                );
            } catch (\Throwable $e) {
                LoggerFactory::get(LogChannels::APPLICATION)->error(
                    'routes: media item action endpoints not registered: ' . $e->getMessage(),
                );
                // Controller unavailable — routes not registered
            }
        }

        // DELETE /api/v1/media/{id} — admin only (Step 11.6)
        if ($this->container !== null) {
            try {
                /** @var \Phlix\Server\Http\Middleware\AdminMiddleware $adminMiddleware */
                $adminMiddleware = $this->container->get(\Phlix\Server\Http\Middleware\AdminMiddleware::class);
                $mediaItemController = $this->getMediaItemController();
                $this->router->group(
                    '',
                    function (Router $r) use ($mediaItemController): void {
                        $r->delete('/api/v1/media/{id}', [$mediaItemController, 'delete']);
                    },
                    [$adminMiddleware]
                );
            } catch (\Throwable $e) {
                LoggerFactory::get(LogChannels::APPLICATION)->error(
                    'routes: media delete endpoint not registered: ' . $e->getMessage(),
                );
                // AdminMiddleware or controller unavailable — route not registered
            }
        }

        // Most Watched rail (S31) — GLOBAL "trending" (most-watched across the
        // WHOLE server), fed by StatsCollector::getTopMedia(). Registered on THIS
        // shared router (the same one the /api/v1/media/* and session routes sit
        // on) so the Workerman HttpHandler path serves it exactly like its
        // siblings — and, being a literal segment tried before WebPortalRouter's
        // `/api/v1/media/{id}`, it is never swallowed as an item id. Auth-gated
        // with AuthMiddleware to match the audience of the other home-rail media
        // endpoints (GET /api/v1/media et al. all require a signed-in user).
        if ($this->container !== null) {
            try {
                /** @var \Phlix\Server\Http\Controllers\MostWatchedController $mostWatchedController */
                $mostWatchedController = $this->container->get(
                    \Phlix\Server\Http\Controllers\MostWatchedController::class
                );
                $this->router->group(
                    '',
                    function (Router $r) use ($mostWatchedController): void {
                        $r->get('/api/v1/media/most-watched', [$mostWatchedController, 'mostWatched']);
                    },
                    [new \Phlix\Server\Http\Middleware\AuthMiddleware()]
                );
            } catch (\Throwable $e) {
                LoggerFactory::get(LogChannels::APPLICATION)->error(
                    'routes: most-watched rail not registered: ' . $e->getMessage(),
                );
                // Controller unavailable — route not registered
            }
        }

        // WebAuthn / Passkey endpoints
        $webauthn = $this->getWebAuthnController();
        $this->router->post('/api/v1/auth/webauthn/register/options', [$webauthn, 'startRegistration']);
        $this->router->post('/api/v1/auth/webauthn/register/verify', [$webauthn, 'finishRegistration']);
        $this->router->post('/api/v1/auth/webauthn/login/options', [$webauthn, 'startAuthentication']);
        $this->router->post('/api/v1/auth/webauthn/login/verify', [$webauthn, 'finishAuthentication']);
        $this->router->get('/api/v1/me/webauthn/credentials', [$webauthn, 'listCredentials']);
        $this->router->delete('/api/v1/me/webauthn/credentials/{id}', [$webauthn, 'deleteCredential']);

        // DLNA Content Directory Service (CDS) HTTP endpoints
        $this->loadCdsRoutes();

        // DLNA renderer control API endpoints
        $this->loadDlnaRendererRoutes();

        // Chromecast API endpoints
        $this->loadChromecastRoutes();

        // AirPlay 2 API endpoints
        $this->loadAirPlayRoutes();

        // Roku API endpoints
        $this->loadRokuRoutes();

        // Last.fm admin connect routes (G.3).
        $this->loadLastfmRoutes();

        // Library management and theme media routes (1.6b).
        $this->loadLibraryRoutes();

        // Collection management routes (1.6d).
        $this->loadCollectionRoutes();

        // Streaming routes for HLS and DASH (1.6e).
        $this->loadStreamingRoutes();

        // Trickplay thumbnail seek routes (P2-S2) — must be registered before
        // the media-type routes so the /trickplay/ prefix doesn't conflict.
        $this->loadTrickplayRoutes();

        // Media-type routes: music, books, audiobooks, photos (1.6f).
        $this->loadMusicRoutes();
        $this->loadBookRoutes();
        $this->loadAudiobookRoutes();
        $this->loadPhotoRoutes();

        // Media request UI moved to phlix-hub in K.3 — no server routes here.

        // Webhook admin integration routes (1.6g).
        $this->loadWebhookAdminRoutes();

        // ARR/Sync integration routes (1.6g).
        $this->loadArrSyncRoutes();

        // Trakt.tv OAuth integration routes (1.6g).
        $this->loadTraktRoutes();

        // Services admin routes (Trakt/Last.fm status + disconnect) (1.4c).
        $this->loadServicesRoutes();

        // Backup admin routes (1.5).
        $this->loadBackupRoutes();

        // DLNA admin routes — server status/start/stop (2.2).
        $this->loadDlnaAdminRoutes();

        // Remote access admin routes — hub pairing/subdomain/relay/portforward (2.3).
        $this->loadHubAdminRoutes();

        // Live TV / DVR admin routes — tuners, channels, guide, recordings, series rules (2.4).
        $this->loadLiveTvAdminRoutes();

        // Live TV member read/play routes — guide/channels/recordings + play
        // (phlix-server-once-001). Mutations stay in the admin group above.
        $this->loadLiveTvMemberRoutes();

        // SyncPlay group watching routes (3.5).
        $this->loadSyncPlayRoutes();

        // Access schedule management routes (P5-S1)
        $this->loadAccessScheduleRoutes();

        // Profile tag management routes (P5-S2)
        $this->loadProfileTagRoutes();

        // Self-service profiles routes (S81) — end-user CRUD/PIN/switch/avatar
        $this->loadSelfServiceProfileRoutes();

        // Stream limit management routes (P5-S3)
        $this->loadStreamLimitRoutes();

        // Typed admin router (plugin admin, auth providers, OIDC/LDAP
        // config, stats). These were previously only wired in
        // public/index.php as a separate `Router` instance gated by
        // AdminMiddleware; registering them on the main router unifies
        // the dispatch path so HttpHandler doesn't need a second router.
        if ($this->container !== null) {
            AdminRoutes::register($this->router, $this->container);
        }
    }

    /**
     * Registers webhook admin integration API routes.
     *
     * Wires endpoints for:
     * - WebhookAdminController: index, create, update, delete, test (5 routes)
     *
     * @since 0.14.0
     */
    private function loadWebhookAdminRoutes(): void
    {
        $controller = $this->getWebhookAdminController();

        // Webhook admin CRUD routes
        // GET /api/v1/admin/webhooks — list all webhooks
        $this->router->get('/api/v1/admin/webhooks', [$controller, 'index']);
        // POST /api/v1/admin/webhooks — create a new webhook
        $this->router->post('/api/v1/admin/webhooks', [$controller, 'create']);
        // PUT /api/v1/admin/webhooks/{id} — update a webhook
        $this->router->put('/api/v1/admin/webhooks/{id}', [$controller, 'update']);
        // DELETE /api/v1/admin/webhooks/{id} — delete a webhook
        $this->router->delete('/api/v1/admin/webhooks/{id}', [$controller, 'delete']);
        // POST /api/v1/admin/webhooks/{id}/test — test a webhook
        $this->router->post('/api/v1/admin/webhooks/{id}/test', [$controller, 'test']);
    }

    /**
     * Registers TRaSH-Guides ARR sync API routes.
     *
     * Wires endpoints for:
     * - SyncController: triggerSync, getSyncStatus, setEnabled (3 routes)
     *
     * @since 0.12.0
     */
    private function loadArrSyncRoutes(): void
    {
        $controller = $this->getArrSyncController();

        // TRaSH-Guides sync endpoints
        // POST /api/v1/admin/sync/trash-guides — trigger a full sync
        $this->router->post('/api/v1/admin/sync/trash-guides', [$controller, 'triggerSync']);
        // GET /api/v1/admin/sync/status — get sync status
        $this->router->get('/api/v1/admin/sync/status', [$controller, 'getSyncStatus']);
        // PUT /api/v1/admin/sync/enable — enable/disable auto-sync
        $this->router->put('/api/v1/admin/sync/enable', [$controller, 'setEnabled']);
    }

    /**
     * Registers Trakt.tv OAuth integration routes.
     *
     * Wires endpoints for:
     * - TraktOAuthController: authorize, callback (2 routes)
     *
     * @since 0.14.0
     */
    private function loadTraktRoutes(): void
    {
        $controller = $this->getTraktOAuthController();

        // Trakt OAuth flow endpoints
        // GET /api/v1/oauth/trakt — initiate OAuth flow (redirect to Trakt)
        $this->router->get('/api/v1/oauth/trakt', [$controller, 'authorize']);
        // GET /api/v1/oauth/trakt/callback — OAuth callback handler
        $this->router->get('/api/v1/oauth/trakt/callback', [$controller, 'callback']);
    }

    /**
     * Registers the admin-side services JSON API routes (1.4c).
     *
     * Wires endpoints for Trakt and Last.fm status/disconnect.
     * These routes are gated by AdminMiddleware.
     *
     * @since 1.4c
     */
    private function loadServicesRoutes(): void
    {
        if ($this->container === null) {
            return;
        }

        try {
            /** @var \Phlix\Server\Http\Middleware\AdminMiddleware $adminMiddleware */
            $adminMiddleware = $this->container->get(\Phlix\Server\Http\Middleware\AdminMiddleware::class);

            $this->router->group(
                '/api/v1/admin/services',
                function (Router $r): void {
                    // Trakt status + disconnect
                    $traktController = $this->getTraktOAuthController();
                    $r->get('/trakt/status', [$traktController, 'status']);
                    $r->post('/trakt/disconnect', [$traktController, 'disconnect']);

                    // Last.fm status + disconnect
                    $lastfmController = $this->getLastfmController();
                    $r->get('/lastfm/status', [$lastfmController, 'status']);
                    $r->post('/lastfm/disconnect', [$lastfmController, 'apiDisconnect']);
                },
                [$adminMiddleware],
            );
        } catch (\Throwable $e) {
            LoggerFactory::get(LogChannels::APPLICATION)->error(
                'routes: admin services endpoints not registered: ' . $e->getMessage(),
            );
            // Services wiring failed — the endpoints are absent; logged, never silent (M8).
        }
    }

    /**
     * Registers backup administration JSON API routes (1.5).
     *
     * Wires endpoints for create, list, delete, restore, S3 upload, and
     * schedule management. These routes are gated by AdminMiddleware.
     *
     * @since 1.5
     */
    private function loadBackupRoutes(): void
    {
        if ($this->container === null) {
            return;
        }

        try {
            /** @var \Phlix\Server\Http\Middleware\AdminMiddleware $adminMiddleware */
            $adminMiddleware = $this->container->get(\Phlix\Server\Http\Middleware\AdminMiddleware::class);

            $this->router->group(
                '/api/v1/admin/backup',
                function (Router $r): void {
                    $controller = $this->getBackupController();

                    // GET /api/v1/admin/backup/list — list all backups
                    $r->get('/list', [$controller, 'list']);
                    // POST /api/v1/admin/backup/create — create a new backup
                    $r->post('/create', [$controller, 'create']);
                    // DELETE /api/v1/admin/backup/{id} — delete a backup
                    $r->delete('/{id}', [$controller, 'delete']);
                    // POST /api/v1/admin/backup/{id}/restore — restore from backup
                    $r->post('/{id}/restore', [$controller, 'restore']);
                    // POST /api/v1/admin/backup/{id}/upload-s3 — upload backup to S3
                    $r->post('/{id}/upload-s3', [$controller, 'uploadS3']);
                    // GET /api/v1/admin/backup/schedule — get schedule settings
                    $r->get('/schedule', [$controller, 'getSchedule']);
                    // PUT /api/v1/admin/backup/schedule — update schedule settings
                    $r->put('/schedule', [$controller, 'updateSchedule']);
                },
                [$adminMiddleware],
            );
        } catch (\Throwable $e) {
            LoggerFactory::get(LogChannels::APPLICATION)->error(
                'routes: admin backup endpoints not registered: ' . $e->getMessage(),
            );
            // Backup wiring failed — the endpoints are absent; logged, never silent (M8).
        }
    }

    /**
     * Registers DLNA CDS server admin JSON API routes (2.2).
     *
     * Wires endpoints for:
     * - GET /api/v1/admin/dlna/status — current server state
     * - POST /api/v1/admin/dlna/start — start the CDS server
     * - POST /api/v1/admin/dlna/stop — stop the CDS server
     *
     * These routes are gated by AdminMiddleware.
     *
     * @since 2.2
     */
    private function loadDlnaAdminRoutes(): void
    {
        if ($this->container === null) {
            return;
        }

        /** @var \Phlix\Server\Http\Middleware\AdminMiddleware $adminMiddleware */
        $adminMiddleware = $this->container->get(\Phlix\Server\Http\Middleware\AdminMiddleware::class);

        $controller = new \Phlix\Server\Http\Controllers\Dlna\AdminDlnaServerController();

        // Wiring the optional CdsServer is best-effort: if it is unbound or
        // fails to construct, the controller keeps a null server and its
        // status() reports {enabled:false} with a 200. A CdsServer failure
        // must NOT drop the route group (which would 404 the admin DLNA page),
        // so guard ONLY this wiring — never the group registration below.
        try {
            if ($this->container->has(\Phlix\Dlna\CdsServer::class)) {
                $cdsServer = $this->container->get(\Phlix\Dlna\CdsServer::class);
                if ($cdsServer instanceof \Phlix\Dlna\CdsServer) {
                    $controller->setCdsServer($cdsServer);
                }
            }
        } catch (\Throwable $e) {
            LoggerFactory::get(LogChannels::DLNA)->error(
                'dlna: CdsServer wiring failed; status reports disabled: ' . $e->getMessage(),
            );
            // CdsServer unavailable — controller stays null; status() reports disabled.
        }

        // Wire the settings store + restart controller so the Start/Stop toggle
        // can genuinely PERSIST `dlna.cds_enabled` and schedule a graceful
        // reload (the CDS routes are gated on that setting at worker start —
        // see loadCdsRoutes()). Best-effort, like the CdsServer wiring above:
        // a resolution failure must not drop the admin DLNA route group.
        try {
            if ($this->container->has(\Phlix\Admin\SettingsRepository::class)) {
                $settingsRepo = $this->container->get(\Phlix\Admin\SettingsRepository::class);
                if ($settingsRepo instanceof \Phlix\Admin\SettingsRepository) {
                    $controller->setSettingsRepository($settingsRepo);
                }
            }
        } catch (\Throwable $e) {
            LoggerFactory::get(LogChannels::DLNA)->error(
                'dlna: settings store wiring failed; toggle reports 503: ' . $e->getMessage(),
            );
            // Settings store unavailable — start()/stop() report 503.
        }

        try {
            if ($this->container->has(\Phlix\Server\Http\Controllers\Admin\AdminRestartController::class)) {
                $restartController = $this->container->get(
                    \Phlix\Server\Http\Controllers\Admin\AdminRestartController::class,
                );
                if ($restartController instanceof \Phlix\Server\Http\Controllers\Admin\AdminRestartController) {
                    $controller->setRestartController($restartController);
                }
            }
        } catch (\Throwable $e) {
            LoggerFactory::get(LogChannels::DLNA)->error(
                'dlna: restart wiring failed; toggle persists unscheduled: ' . $e->getMessage(),
            );
            // Restart controller unavailable — toggle still persists, reloadScheduled=false.
        }

        $this->router->group(
            '/api/v1/admin/dlna',
            function (Router $r) use ($controller): void {
                $r->get('/status', [$controller, 'status']);
                $r->post('/start', [$controller, 'start']);
                $r->post('/stop', [$controller, 'stop']);
            },
            [$adminMiddleware],
        );
    }

    /**
     * Registers remote access admin JSON API routes (2.3).
     *
     * Wires endpoints for hub pairing, subdomain management, relay tunnel
     * control, and port-forward configuration. These routes are gated by
     * AdminMiddleware.
     *
     * @since 2.3
     */
    private function loadHubAdminRoutes(): void
    {
        if ($this->container === null) {
            return;
        }

        try {
            /** @var \Phlix\Server\Http\Middleware\AdminMiddleware $adminMiddleware */
            $adminMiddleware = $this->container->get(\Phlix\Server\Http\Middleware\AdminMiddleware::class);

            $configDir = $this->resolveConfigDir();
            $controller = new \Phlix\Server\Http\Controllers\Admin\AdminHubController(
                $this->container,
                $configDir,
            );

            $this->router->group(
                '/api/v1/admin/remote',
                function (Router $r) use ($controller): void {
                    // Hub pairing (6 endpoints)
                    $r->get('/hub/status', [$controller, 'hubStatus']);
                    $r->post('/hub/pair', [$controller, 'hubPair']);
                    $r->post('/hub/poll', [$controller, 'hubPoll']);
                    $r->post('/hub/complete', [$controller, 'hubComplete']);
                    $r->post('/hub/unenroll', [$controller, 'hubUnenroll']);
                    $r->post('/hub/heartbeat', [$controller, 'hubHeartbeat']);

                    // Subdomain (3 endpoints)
                    $r->get('/subdomain/status', [$controller, 'subdomainStatus']);
                    $r->post('/subdomain/claim', [$controller, 'subdomainClaim']);
                    $r->post('/subdomain/release', [$controller, 'subdomainRelease']);

                    // Relay tunnel (4 endpoints)
                    $r->get('/relay/status', [$controller, 'relayStatus']);
                    $r->post('/relay/enable', [$controller, 'relayEnable']);
                    $r->post('/relay/disable', [$controller, 'relayDisable']);
                    $r->post('/relay/ping', [$controller, 'relayPing']);

                    // Port forward (4 endpoints)
                    $r->get('/portforward/status', [$controller, 'portForwardStatus']);
                    $r->post('/portforward/enable', [$controller, 'portForwardEnable']);
                    $r->post('/portforward/disable', [$controller, 'portForwardDisable']);
                    $r->get('/portforward/candidates', [$controller, 'portForwardCandidates']);
                },
                [$adminMiddleware],
            );
        } catch (\Throwable $e) {
            LoggerFactory::get(LogChannels::APPLICATION)->error(
                'routes: admin remote-access endpoints not registered: ' . $e->getMessage(),
            );
            // Remote access wiring failed — admin remote routes come up ABSENT (404s).
            // Post-S211 this catch also swallows resolveConfigDir()'s throw on a
            // misconfigured (relative or root) hub.config_dir, instead of the pre-S211
            // silently-CWD-dependent behavior. Logged, never silent (M8).
        }
    }

    /**
     * The server's own fleet entry — single source for the `/api/v1/servers`
     * list and the `/api/v1/servers/{id}` detail rail (xrepo__server-ui Major:
     * the MetricsPage detail card was 404ing because only the list existed).
     *
     * Identity ladder (unchanged from the original list closure, L-1):
     * hub-enrollment.json `server_id` → config `server.id` → process-memoised
     * `Uuid::v4()` fallback. The `&$resolvedServerId` memo is passed by
     * reference so BOTH rails resolve the same stable id — a detail lookup
     * for the id the list just handed out must never miss.
     *
     * @param string|null $resolvedServerId Process-stable fallback id carrier.
     * @return array<string, mixed> Wire entry: id/name/hostname/online/last_seen_at/hostname_candidates.
     */
    private function selfServerEntry(?string &$resolvedServerId): array
    {
        // Get server name from config
        $serverConfig = $this->config['server'] ?? [];
        $serverName = (
            is_array($serverConfig)
            && isset($serverConfig['name'])
            && is_string($serverConfig['name'])
        )
            ? $serverConfig['name']
            : 'Phlix Media Server';

        // Get server ID: try hub enrollment first, then config, then generate
        $serverId = null;
        $enrolledAt = null;

        $configDir = $this->resolveConfigDir();
        $enrollmentPath = rtrim($configDir, '/') . '/hub-enrollment.json';

        if (file_exists($enrollmentPath)) {
            $content = @file_get_contents($enrollmentPath);
            if ($content !== false) {
                $data = json_decode($content, true);
                if (is_array($data)) {
                    if (isset($data['server_id']) && is_string($data['server_id'])) {
                        $serverId = $data['server_id'];
                    }
                    if (isset($data['enrolled_at']) && is_int($data['enrolled_at'])) {
                        $enrolledAt = $data['enrolled_at'];
                    }
                }
            }
        }

        // Fall back to config server.id if not enrolled
        if ($serverId === null || $serverId === '') {
            if (is_array($serverConfig) && isset($serverConfig['id']) && is_string($serverConfig['id'])) {
                $serverId = $serverConfig['id'];
            }
        }

        // Generate a persistent ID if still missing (first run) — memoised
        // per process so repeated unenrolled requests report a STABLE id
        // (was a fresh Uuid::v4() per request: the dropdown's server id
        // churned on every poll).
        if ($serverId === null || $serverId === '') {
            if (!is_string($resolvedServerId) || $resolvedServerId === '') {
                $resolvedServerId = \Phlix\Common\Uuid::v4();
            }
            $serverId = $resolvedServerId;
        }

        // Build hostname from hub config
        $hubConfig = $this->config['hub'] ?? [];
        $publicUrl = (
            is_array($hubConfig)
            && isset($hubConfig['public_url'])
            && is_string($hubConfig['public_url'])
        )
            ? $hubConfig['public_url'] : '';

        if (
            $publicUrl === ''
            && is_array($hubConfig)
            && isset($hubConfig['domain'])
            && is_string($hubConfig['domain'])
        ) {
            $tlsEnabled = is_bool($hubConfig['tls_enabled'] ?? null)
                ? $hubConfig['tls_enabled']
                : true;
            $publicUrl = ($tlsEnabled ? 'https://' : 'http://') . $hubConfig['domain'];
        }

        $hostnameCandidates = [];
        if ($publicUrl !== '') {
            $hostnameCandidates[] = $publicUrl;
        }
        // Always include localhost as a fallback candidate
        $hostnameCandidates[] = 'http://localhost:8096';

        return [
            'id' => $serverId,
            'name' => $serverName,
            'hostname' => $publicUrl ?: 'http://localhost:8096',
            'online' => true,
            'last_seen_at' => $enrolledAt ?? time(),
            'hostname_candidates' => array_values(array_unique($hostnameCandidates)),
        ];
    }

    /**
     * Resolve the config directory shared by the hub/relay control surfaces.
     *
     * S211: production never sets `_config_dir`, so every former read site fell
     * through `?? 'config'` to a RELATIVE path resolved against the process CWD.
     * Started outside `WorkingDirectory=/var/www/phlix`, the operator relay
     * kill-switch wrote `relay-control.json` into a stray `./config/` that the
     * relay fork never reads — a silent success response for a dead lever
     * (hazard: {@see \Phlix\Hub\RelayStateStore::writeState()}'s `@mkdir`).
     * Resolution is now single-sourced and absolute by construction:
     *
     *  1. `$config['_config_dir']` — TEST SEAM ONLY (never set under `src/` or
     *     `start.php`; the three test files that use it functionally pass
     *     absolute paths, while the S211 guard test additionally pins that
     *     deliberately invalid values throw). A non-empty string; a relative
     *     value is a test bug and throws instead of silently resolving against
     *     the CWD.
     *  2. `$config['hub']['config_dir']` — the production source: when SET, the very
     *     value {@see \Phlix\Server\Http\Controllers\Admin\HealthController} receives
     *     and `HubServicesProvider` binds `RelayStateStore` on. `config/hub.php`
     *     sets it to `__DIR__`, so it is absolute; a relative value here is a
     *     misconfiguration and throws (loud-fail beats CWD dependence). KNOWN LIMIT
     *     of this contract: when the key is ABSENT the provider falls back on its own
     *     (out-of-fileset) chain while branch 3 below yields the repo `config/` — a
     *     divergence unreachable with shipped config (`config/hub.php` sets `__DIR__`).
     *  3. Documented ABSOLUTE default derived from this file's location — the
     *     repo's own `config/` — mirroring HealthController's
     *     `dirname(__DIR__, 5) . '/config'` ctor default. No branch can be
     *     influenced by the CWD.
     *
     * @return string Absolute config-dir path with any trailing slash trimmed.
     *                A value that is only slashes throws — the resolver never
     *                returns an empty string.
     *
     * @since S211
     */
    public function resolveConfigDir(): string
    {
        $seam = $this->config['_config_dir'] ?? null;
        if (is_string($seam) && $seam !== '') {
            if (!str_starts_with($seam, '/')) {
                throw new \InvalidArgumentException(
                    "Config '_config_dir' (test seam) must be an absolute path; got relative '{$seam}'."
                );
            }

            $trimmed = rtrim($seam, '/');
            if ($trimmed === '') {
                throw new \InvalidArgumentException(
                    "Config '_config_dir' (test seam) resolves to nothing after trimming slashes; got '{$seam}'."
                );
            }

            return $trimmed;
        }

        $hub = is_array($this->config['hub'] ?? null) ? $this->config['hub'] : [];
        $hubDir = $hub['config_dir'] ?? null;
        if (is_string($hubDir) && $hubDir !== '') {
            if (!str_starts_with($hubDir, '/')) {
                throw new \InvalidArgumentException(
                    "Config 'hub.config_dir' must be an absolute path; got relative '{$hubDir}'."
                );
            }

            $trimmed = rtrim($hubDir, '/');
            if ($trimmed === '') {
                throw new \InvalidArgumentException(
                    "Config 'hub.config_dir' must name a directory, not the filesystem root; got '{$hubDir}'."
                );
            }

            return $trimmed;
        }

        return dirname(__DIR__, 3) . '/config';
    }

    /**
     * Registers Live TV / DVR admin JSON API routes (2.4).
     *
     * Wires 20 endpoints for tuners, channels, EPG/guide, recordings, and
     * series rules. These routes are gated by AdminMiddleware.
     *
     * @since 2.4
     */
    private function loadLiveTvAdminRoutes(): void
    {
        if ($this->container === null) {
            return;
        }

        try {
            /** @var \Phlix\Server\Http\Middleware\AdminMiddleware $adminMiddleware */
            $adminMiddleware = $this->container->get(\Phlix\Server\Http\Middleware\AdminMiddleware::class);

            /** @var \Phlix\Server\Http\Controllers\Admin\AdminLiveTvController $controller */
            $controller = $this->container->get(\Phlix\Server\Http\Controllers\Admin\AdminLiveTvController::class);

            $this->router->group(
                '/api/v1/admin/livetv',
                function (Router $r) use ($controller): void {
                    // Tuners (5 endpoints)
                    $r->get('/tuners', [$controller, 'listTuners']);
                    $r->get('/tuners/scan', [$controller, 'scanTuners']);
                    $r->get('/tuners/{id}', [$controller, 'getTuner']);
                    $r->put('/tuners/{id}', [$controller, 'updateTuner']);
                    $r->delete('/tuners/{id}', [$controller, 'deleteTuner']);

                    // Channels (4 endpoints)
                    $r->get('/channels', [$controller, 'listChannels']);
                    $r->get('/channels/{id}', [$controller, 'getChannel']);
                    $r->put('/channels/{id}', [$controller, 'updateChannel']);
                    $r->get('/channels/{id}/stream', [$controller, 'streamChannel']);

                    // Guide / EPG (3 endpoints)
                    $r->get('/guide', [$controller, 'listGuide']);
                    $r->get('/guide/programs/{id}', [$controller, 'getProgram']);
                    $r->post('/guide/refresh', [$controller, 'refreshGuide']);

                    // Recordings (6 endpoints)
                    $r->get('/recordings', [$controller, 'listRecordings']);
                    $r->get('/recordings/upcoming', [$controller, 'listUpcomingRecordings']);
                    $r->get('/recordings/series/{seriesId}', [$controller, 'listBySeries']);
                    $r->get('/recordings/{id}', [$controller, 'getRecording']);
                    $r->post('/recordings', [$controller, 'createRecording']);
                    $r->delete('/recordings/{id}', [$controller, 'deleteRecording']);

                    // Series Rules (5 endpoints)
                    $r->get('/series-rules', [$controller, 'listSeriesRules']);
                    $r->get('/series-rules/{id}', [$controller, 'getSeriesRule']);
                    $r->post('/series-rules', [$controller, 'createSeriesRule']);
                    $r->put('/series-rules/{id}', [$controller, 'updateSeriesRule']);
                    $r->delete('/series-rules/{id}', [$controller, 'deleteSeriesRule']);
                },
                [$adminMiddleware],
            );
        } catch (\Throwable $e) {
            LoggerFactory::get(LogChannels::APPLICATION)->error(
                'routes: admin LiveTV endpoints not registered: ' . $e->getMessage(),
            );
            // LiveTV admin wiring failed — the endpoints are absent; logged, never silent (M8).
        }
    }

    /**
     * Registers Live TV / DVR member JSON API routes (phlix-server-once-001).
     *
     * Opens the READ and PLAY half of the LiveTV surface to authenticated
     * members behind {@see \Phlix\Server\Http\Middleware\AuthMiddleware}:
     * visible channels, the rating-capped guide, own + system recordings, and
     * a minted signed playback URL. Every mutation (tuners, channel edits,
     * guide refresh, create/delete recordings, series rules) stays in the
     * admin group above — the split IS the fix.
     *
     * Fail-closed and logged exactly like the admin loader: a wiring failure
     * leaves the member endpoints absent, never half-registered.
     *
     * @since 3.0 (phlix-server-once-001)
     */
    private function loadLiveTvMemberRoutes(): void
    {
        if ($this->container === null) {
            return;
        }

        try {
            /** @var \Phlix\Server\Http\Controllers\LiveTvController $controller */
            $controller = $this->container->get(\Phlix\Server\Http\Controllers\LiveTvController::class);

            $this->router->group(
                '/api/v1/livetv',
                function (Router $r) use ($controller): void {
                    // Channels (2 endpoints) — VISIBLE rows only.
                    $r->get('/channels', [$controller, 'listChannels']);
                    $r->get('/channels/{id}', [$controller, 'getChannel']);

                    // Guide / EPG (2 endpoints) — rating-capped reads.
                    $r->get('/guide', [$controller, 'listGuide']);
                    $r->get('/guide/programs/{id}', [$controller, 'getProgram']);

                    // Recordings (3 endpoints) — own + system, capped; play
                    // mints the signed URL (media link first, DVR bytes after).
                    $r->get('/recordings', [$controller, 'listRecordings']);
                    $r->get('/recordings/{id}', [$controller, 'getRecording']);
                    $r->get('/recordings/{id}/play', [$controller, 'playRecording']);

                    // Series rules (2 endpoints) — capped READ only; every rule
                    // mutation stays admin-only (capture templates are shared
                    // policy, not ownership).
                    $r->get('/series-rules', [$controller, 'listSeriesRules']);
                    $r->get('/series-rules/{id}', [$controller, 'getSeriesRule']);
                },
                [new \Phlix\Server\Http\Middleware\AuthMiddleware()],
            );
        } catch (\Throwable $e) {
            LoggerFactory::get(LogChannels::APPLICATION)->error(
                'routes: member LiveTV endpoints not registered: ' . $e->getMessage(),
            );
            // LiveTV member wiring failed — the endpoints are absent; logged, never silent (M8).
        }
    }

    /**
     * Registers SyncPlay group watching REST API routes (3.5).
     *
     * Wires endpoints for:
     * - GET /api/v1/syncplay/groups — list all groups
     * - POST /api/v1/syncplay/groups — create a new group
     * - GET /api/v1/syncplay/groups/{id} — get group state
     * - POST /api/v1/syncplay/groups/{id}/join — join a group
     * - POST /api/v1/syncplay/groups/{id}/leave — leave a group
     *
     * @since 3.5
     */
    private function loadSyncPlayRoutes(): void
    {
        $controller = $this->getSyncPlayController();
        $authMiddleware = new \Phlix\Server\Http\Middleware\AuthMiddleware();

        // All SyncPlay group operations require authentication
        $this->router->group('', function (Router $r) use ($controller): void {
            $r->get('/api/v1/syncplay/groups', [$controller, 'listGroups']);
            $r->post('/api/v1/syncplay/groups', [$controller, 'createGroup']);
            $r->get('/api/v1/syncplay/groups/{id}', [$controller, 'getGroup']);
            $r->post('/api/v1/syncplay/groups/{id}/join', [$controller, 'joinGroup']);
            $r->post('/api/v1/syncplay/groups/{id}/leave', [$controller, 'leaveGroup']);
        }, [$authMiddleware]);
    }

    /**
     * Returns a SyncPlayController instance.
     *
     * SP5/S289/S445 — the truth of the two transports:
     *  - The container's `SyncPlayManager` is NOT given a snapshot service on the
     *    HTTP path (only the single WebSocket worker calls `setSnapshotService()`,
     *    in start.php). The REST rails persist THROUGH THE CONTROLLER instead:
     *    S445 made create/join/leave a write-through read-modify-publish cycle —
     *    hydrate from the shared `syncplay_snapshots` store when this worker has
     *    never seen the group, mutate locally with the unchanged manager logic,
     *    durably persist, then publish one frame on the private unix-socket
     *    bridge ({@see \Phlix\Session\SyncPlay\SyncPlayBridgePublisher}) so the
     *    authoritative WS worker applies it live without a restart and without
     *    ever becoming a DB reader.
     *  - The read rails (`listGroups`, `getGroup`) come from the same shared store.
     *  - A null publisher (`syncplay_bridge.enabled => false`, or the legacy
     *    no-container fallback) leaves the rail persist-only; the WS worker
     *    self-heals that group on its next published mutation. Model and loss
     *    posture: docs/dev/SYNCPLAY_WRITE_THROUGH_BRIDGE.md.
     *
     * @return SyncPlayController The controller instance.
     *
     * @since 3.5
     */
    private function getSyncPlayController(): SyncPlayController
    {
        // SP5: Both services are now obtained from the container singleton,
        // rather than instantiating a new SyncPlayManager per request.
        if ($this->container === null) {
            // Fallback: create with null logger (for legacy/test scenarios)
            $syncPlayManager = new \Phlix\Session\SyncPlay\SyncPlayManager(null);
            $snapshotService = new \Phlix\Session\SyncPlay\SyncPlaySnapshotService();
            return new \Phlix\Server\Http\Controllers\SyncPlayController($syncPlayManager, $snapshotService);
        }

        /** @var \Phlix\Session\SyncPlay\SyncPlaySnapshotService */
        $snapshotService = $this->container->get(\Phlix\Session\SyncPlay\SyncPlaySnapshotService::class);
        /** @var \Phlix\Session\SyncPlay\SyncPlayManager */
        $syncPlayManager = $this->container->get(\Phlix\Session\SyncPlay\SyncPlayManager::class);
        /** @var \Phlix\Session\SyncPlay\SyncPlayBridgePublisher|null */
        $bridgePublisher = $this->container->get(\Phlix\Session\SyncPlay\SyncPlayBridgePublisher::class);
        // MED-2: active-admin predicate for the read-rail visibility filter
        // (the same UserRepository AdminMiddleware enforces with).
        /** @var \Phlix\Auth\UserRepository $adminUsers */
        $adminUsers = $this->container->get(\Phlix\Auth\UserRepository::class);

        return new SyncPlayController($syncPlayManager, $snapshotService, $bridgePublisher, $adminUsers);
    }

    /**
     * Registers access schedule management API routes (P5-S1).
     *
     * Wires endpoints for profile access schedules that define time-based
     * access control windows. These routes are auth-gated and enforce
     * schedule restrictions via AccessScheduleMiddleware.
     *
     * ## S208 decision: this NON-ADMIN registration is KEPT, not deleted
     *
     * The admin SPA calls the `/api/v1/admin/profiles/{id}/…` spelling, which
     * {@see \Phlix\Server\Http\Routes\AdminRoutes} now registers. Deleting the
     * un-prefixed set below would have been a breaking change for clients that
     * already ship against it — `phlix-console-client`
     * (`src/Api/Admin/AdminClient.php`), `phlix-mobile-client`
     * (`src/api/ParentalControlsManager.ts`) and `phlix-roku-client`
     * (`source/lib/ApiClient.brs`) all call the un-prefixed paths.
     *
     * Keeping them is only safe because the IDOR is closed in the HANDLERS
     * rather than by the route prefix: each handler runs
     * {@see \Phlix\Access\ProfileAccessPolicy::canManageProfile()} (own profile,
     * or server admin) and each by-id handler re-checks that the record belongs
     * to the `{profileId}` in the path. The group middleware below is plain
     * {@see \Phlix\Server\Http\Middleware\AuthMiddleware}, and that is
     * deliberately NOT the authorization gate.
     *
     * Endpoints:
     * - GET    /api/v1/profiles/{profileId}/schedules       — list all schedules
     * - POST   /api/v1/profiles/{profileId}/schedules       — create a new schedule
     * - GET    /api/v1/profiles/{profileId}/schedules/{id} — get a specific schedule
     * - PUT    /api/v1/profiles/{profileId}/schedules/{id} — update a schedule
     * - DELETE /api/v1/profiles/{profileId}/schedules/{id} — delete a schedule
     *
     * @since 0.15.0
     */
    private function loadAccessScheduleRoutes(): void
    {
        $controller = $this->getAccessScheduleController();

        // AuthMiddleware gates these routes; AccessScheduleMiddleware
        // runs globally after auth to enforce schedule restrictions.
        $this->router->group(
            '',
            function (Router $r) use ($controller): void {
                $r->get('/api/v1/profiles/{profileId}/schedules', [$controller, 'listForProfile']);
                $r->post('/api/v1/profiles/{profileId}/schedules', [$controller, 'createForProfile']);
                $r->get('/api/v1/profiles/{profileId}/schedules/{scheduleId}', [$controller, 'getSchedule']);
                $r->put('/api/v1/profiles/{profileId}/schedules/{scheduleId}', [$controller, 'updateSchedule']);
                $r->delete('/api/v1/profiles/{profileId}/schedules/{scheduleId}', [$controller, 'deleteSchedule']);
            },
            [new \Phlix\Server\Http\Middleware\AuthMiddleware()]
        );
    }

    /**
     * Wires endpoints for profile tag management that define content
     * filtering restrictions (blocked/allowed tags) per profile.
     *
     * Endpoints:
     * - GET    /api/v1/profiles/{profileId}/tags       — list all tags for a profile
     * - POST   /api/v1/profiles/{profileId}/tags       — add a tag
     * - DELETE /api/v1/profiles/{profileId}/tags/{id}  — remove a tag
     *
     * @since 0.15.0
     */
    private function loadProfileTagRoutes(): void
    {
        $controller = $this->getProfileTagController();

        // AuthMiddleware gates these routes; tag filtering is applied
        // in ItemRepository::query() based on RequestContext profileId.
        $this->router->group(
            '',
            function (Router $r) use ($controller): void {
                $r->get('/api/v1/profiles/{profileId}/tags', [$controller, 'listForProfile']);
                $r->post('/api/v1/profiles/{profileId}/tags', [$controller, 'createForProfile']);
                $r->delete('/api/v1/profiles/{profileId}/tags/{tagId}', [$controller, 'deleteTag']);
            },
            [new \Phlix\Server\Http\Middleware\AuthMiddleware()]
        );
    }

    /**
     * S81 — self-service profiles endpoints (end-user CRUD / PIN / switch /
     * avatar). Deliberately NOT under `/api/v1/admin` (AdminRoutes): the
     * caller is the authenticated account holder, ownership-checked inside
     * ProfilesController via ProfileAccessPolicy (404 for "not yours", never
     * a 403 existence oracle). Same self-service group shape as
     * loadProfileTagRoutes()/loadAccessScheduleRoutes().
     */
    private function loadSelfServiceProfileRoutes(): void
    {
        $controller = $this->getProfilesController();

        $this->router->group(
            '',
            function (Router $r) use ($controller): void {
                $r->get('/api/v1/profiles', [$controller, 'list']);
                $r->post('/api/v1/profiles', [$controller, 'create']);
                $r->get('/api/v1/profiles/{profileId}', [$controller, 'get']);
                $r->put('/api/v1/profiles/{profileId}', [$controller, 'update']);
                $r->delete('/api/v1/profiles/{profileId}', [$controller, 'delete']);
                $r->post('/api/v1/profiles/{profileId}/pin', [$controller, 'setPin']);
                $r->delete('/api/v1/profiles/{profileId}/pin', [$controller, 'removePin']);
                $r->post('/api/v1/profiles/{profileId}/pin/verify', [$controller, 'verifyPin']);
                $r->post('/api/v1/profiles/{profileId}/switch', [$controller, 'switchProfile']);
                $r->post('/api/v1/profiles/{profileId}/avatar', [$controller, 'uploadAvatar']);
            },
            [new \Phlix\Server\Http\Middleware\AuthMiddleware()]
        );
    }

    /**
     * Returns a ProfilesController instance.
     *
     * S81 — container path autowires all five required dependencies; the
     * pin-verify limiter is bound EXPLICITLY to `rate_limiter.pin_verify` in
     * AuthServicesProvider (required param, never silently skipped). The
     * no-container fallback mirrors getAuthController()'s legacy construction.
     *
     * @return \Phlix\Server\Http\Controllers\ProfilesController The controller instance.
     */
    private function getProfilesController(): \Phlix\Server\Http\Controllers\ProfilesController
    {
        if ($this->container === null) {
            // Fallback: create with direct DB connection
            $db = $this->connectionPool->getPooledConnection('mysql');
            $profileManager = new \Phlix\Auth\UserProfileManager($db);
            return new \Phlix\Server\Http\Controllers\ProfilesController(
                $profileManager,
                $this->profileAccessPolicy($db),
                new \Phlix\Auth\AuthManager(
                    new \Phlix\Auth\UserRepository($db),
                    new \Phlix\Auth\JwtHandler('fallback-secret-for-tests'),
                    new \Phlix\Common\Logger\AuditLogger(
                        LoggerFactory::get('audit')
                    ),
                ),
                new \Phlix\Media\Storage\AvatarStorage(),
                // In-memory fallback limiter with the pin_verify defaults;
                // production wires the shared DB-backed instance per
                // container id.
                new \Phlix\Common\RateLimit\RateLimiter(300, 5),
            );
        }

        /** @var \Phlix\Server\Http\Controllers\ProfilesController */
        return $this->container->get(\Phlix\Server\Http\Controllers\ProfilesController::class);
    }

    /**
     * Builds the parental-controls owner-or-admin gate for the no-container
     * fallback paths (S208).
     *
     * The container path resolves {@see \Phlix\Access\ProfileAccessPolicy} by
     * autowiring. This helper exists so the three hand-rolled fallbacks below
     * cannot accidentally construct a controller WITHOUT the gate — the
     * constructor parameter is required, so omitting it is a fatal error rather
     * than a silent fail-open.
     *
     * @param \Workerman\MySQL\Connection $db Connection the fallback already holds.
     */
    private function profileAccessPolicy(\Workerman\MySQL\Connection $db): \Phlix\Access\ProfileAccessPolicy
    {
        return new \Phlix\Access\ProfileAccessPolicy(
            new \Phlix\Auth\UserProfileManager($db),
            new \Phlix\Auth\UserRepository($db),
        );
    }

    /**
     * Returns an AccessScheduleController instance.
     *
     * @return \Phlix\Server\Http\Controllers\AccessScheduleController The controller instance.
     *
     * @since 0.15.0
     */
    private function getAccessScheduleController(): \Phlix\Server\Http\Controllers\AccessScheduleController
    {
        if ($this->container === null) {
            // Fallback: create with direct DB connection
            $db = $this->connectionPool->getPooledConnection('mysql');
            $accessScheduleService = new \Phlix\Access\AccessScheduleService($db);
            return new \Phlix\Server\Http\Controllers\AccessScheduleController(
                $accessScheduleService,
                $this->profileAccessPolicy($db),
            );
        }

        /** @var \Phlix\Server\Http\Controllers\AccessScheduleController */
        return $this->container->get(\Phlix\Server\Http\Controllers\AccessScheduleController::class);
    }

    /**
     * Returns a ProfileTagController instance.
     *
     * @return \Phlix\Server\Http\Controllers\ProfileTagController The controller instance.
     *
     * @since 0.15.0
     */
    private function getProfileTagController(): \Phlix\Server\Http\Controllers\ProfileTagController
    {
        if ($this->container === null) {
            // Fallback: create with direct DB connection
            $db = $this->connectionPool->getPooledConnection('mysql');
            $profileTagService = new \Phlix\Access\ProfileTagService($db);
            return new \Phlix\Server\Http\Controllers\ProfileTagController(
                $profileTagService,
                $this->profileAccessPolicy($db),
            );
        }

        /** @var \Phlix\Server\Http\Controllers\ProfileTagController */
        return $this->container->get(\Phlix\Server\Http\Controllers\ProfileTagController::class);
    }

    /**
     * Registers stream limit management API routes (P5-S3).
     *
     * Wires endpoints for per-profile concurrent stream limits:
     * - GET    /api/v1/profiles/{profileId}/stream-limits  — get stream limits
     * - PUT    /api/v1/profiles/{profileId}/stream-limits  — update stream limits
     * - GET    /api/v1/profiles/{profileId}/active-streams — list active streams
     *
     * @since 0.15.0
     */
    private function loadStreamLimitRoutes(): void
    {
        $controller = $this->getStreamLimitController();

        // AuthMiddleware gates these routes; StreamLimitMiddleware
        // runs globally after auth to enforce stream limits.
        $this->router->group(
            '',
            function (Router $r) use ($controller): void {
                $r->get('/api/v1/profiles/{profileId}/stream-limits', [$controller, 'getStreamLimits']);
                $r->put('/api/v1/profiles/{profileId}/stream-limits', [$controller, 'updateStreamLimits']);
                $r->get('/api/v1/profiles/{profileId}/active-streams', [$controller, 'getActiveStreams']);
            },
            [new \Phlix\Server\Http\Middleware\AuthMiddleware()]
        );
    }

    /**
     * Returns a StreamLimitController instance.
     *
     * @return \Phlix\Server\Http\Controllers\StreamLimitController The controller instance.
     *
     * @since 0.15.0
     */
    private function getStreamLimitController(): \Phlix\Server\Http\Controllers\StreamLimitController
    {
        if ($this->container === null) {
            // Fallback: create with direct DB connection
            $db = $this->connectionPool->getPooledConnection('mysql');
            // Pass the settings store here too. This fallback path is only
            // taken when there is no container, but it serves the same admin
            // routes — leaving it unwired would make
            // `access.default_concurrent_streams` apply on some requests and
            // not others, which is harder to diagnose than not shipping it.
            $streamSessionService = new \Phlix\Access\StreamSessionService(
                $db,
                new \Phlix\Admin\SettingsRepository($db),
            );
            return new \Phlix\Server\Http\Controllers\StreamLimitController(
                $streamSessionService,
                $this->profileAccessPolicy($db),
            );
        }

        /** @var \Phlix\Server\Http\Controllers\StreamLimitController */
        return $this->container->get(\Phlix\Server\Http\Controllers\StreamLimitController::class);
    }

    /**
     * Returns a BackupController instance.
     *
     * @return \Phlix\Server\Http\Controllers\Admin\BackupController The controller instance.
     */
    private function getBackupController(): \Phlix\Server\Http\Controllers\Admin\BackupController
    {
        if ($this->container === null) {
            return \Phlix\Server\Http\Controllers\Admin\BackupController::createDefault();
        }

        try {
            /** @var \Phlix\Server\Http\Controllers\Admin\BackupController */
            $controller = $this->container->get(\Phlix\Server\Http\Controllers\Admin\BackupController::class);
            return $controller;
        } catch (\Throwable $e) {
            LoggerFactory::get(LogChannels::APPLICATION)->error(
                'backup: container resolution failed; manual controller used: ' . $e->getMessage(),
            );
            // Fall back to manual construction
            return \Phlix\Server\Http\Controllers\Admin\BackupController::createDefault();
        }
    }

    /**
     * Returns the LastfmController instance (manually wired).
     *
     * @return \Phlix\Server\Http\Controllers\Admin\LastfmController
     */
    /**
     * Overlay the `lastfm.*` admin settings onto the raw `config/lastfm.php`
     * array before anything is constructed from it.
     *
     * ## Why this exists
     *
     * `LastfmController` already applied these overrides — but only inside
     * `buildOverrideAwareConfig()`, whose result fed exactly one thing: the
     * `api_key_set` boolean returned by `status()`. Both objects that actually
     * talk to Last.fm were built from the override-BLIND raw include: the
     * `LastfmConfig` gating `apiAuthorize()`/`apiCallback()`, and the
     * `LastfmApi` that signs the token exchange.
     *
     * So an operator who saved `lastfm.api_key` in the admin Settings page saw
     * the UI report "configured" while the handshake kept sending the key from
     * `config/lastfm.php`. The control reported its own success.
     *
     * Applying the overlay HERE fixes both objects at once, which patching the
     * controller's call sites could not: `LastfmApi` takes its credentials as
     * constructor-promoted readonly properties, and its `$http` transport is a
     * constructor-injected test seam, so rebuilding it per request would break
     * that seam.
     *
     * Semantics: this runs at route-build time (once per worker), so a changed
     * credential applies on the next reload, not mid-request. That is why the
     * `lastfm.*` schema keys carry `"restart": true` — plan §4 rule 2 option (b).
     * Compare `TraktOAuthController::loadConfig()`, which re-reads per request
     * and is genuinely live.
     *
     * @param array<string, mixed>     $rawConfig Raw `config/lastfm.php` array.
     * @param \Phlix\Admin\SettingsRepository|null $settings Null when the
     *        container could not supply one; the file values then stand.
     *
     * @return array<string, mixed> `$rawConfig` with any saved overrides applied.
     *
     * @since 1.6.0
     */
    private function applyLastfmOverrides(array $rawConfig, ?\Phlix\Admin\SettingsRepository $settings): array
    {
        if ($settings === null) {
            return $rawConfig;
        }

        // Mirrors LastfmController::SETTING_KEY_MAP. A non-empty string DB value
        // wins over the env/file literal; a boolean always wins.
        $map = [
            'lastfm.api_key'       => 'api_key',
            'lastfm.shared_secret' => 'shared_secret',
            'lastfm.enabled'       => 'enabled',
        ];

        foreach ($map as $settingKey => $configKey) {
            try {
                $override = $settings->getOverride($settingKey);
            } catch (\Throwable $e) {
                LoggerFactory::get(LogChannels::APPLICATION)->error(
                    'lastfm: settings override ' . $settingKey . ' unreadable: ' . $e->getMessage(),
                );
                // A settings-store failure must never stop Last.fm from loading
                // on its file config.
                continue;
            }

            $value = $override['value'] ?? null;
            if (is_string($value) && $value !== '') {
                $rawConfig[$configKey] = $value;
            } elseif (is_bool($value)) {
                $rawConfig[$configKey] = $value;
            }
        }

        return $rawConfig;
    }

    /**
     * Resolve the SettingsRepository, or null when the container cannot supply it.
     */
    private function optionalSettingsRepository(): ?\Phlix\Admin\SettingsRepository
    {
        if ($this->container === null) {
            return null;
        }

        try {
            /** @var \Phlix\Admin\SettingsRepository $settings */
            $settings = $this->container->get(\Phlix\Admin\SettingsRepository::class);

            return $settings;
        } catch (\Throwable $e) {
            LoggerFactory::get(LogChannels::APPLICATION)->error(
                'settings: SettingsRepository unavailable; env/file fallback: ' . $e->getMessage(),
            );
            // Settings repository not available — fall back to env/file config.
            return null;
        }
    }

    /**
     * Lease-from-pool + `SELECT 1` liveness verdict for GET /readiness
     * (S-server-once-27, finding once-039), memoized a few seconds.
     *
     * The probe rides the SAME pooled path every request handler already uses
     * ({@see ConnectionPool::getPooledConnection()} — under the shipping pool
     * config that is a per-coroutine lease with the lease-level gone-away
     * replay), so it adds no new blocking-IO class to the event loop beyond one
     * 1-round-trip statement per memo window, and the memo bound is what caps
     * re-probe pressure when the DB is unreachable. Any throwable — connect
     * failure, gone-away after replay, auth failure — is a DOWN verdict; the
     * exception text NEVER reaches the wire (S-http-040 collapsed the body to
     * the aggregate ok/degraded token, so no per-dependency verdict reaches it
     * at all), keeping the anonymous endpoint inside the info-disclosure law
     * that S437 established for the /api/v1/health/* rails.
     */
    private function probeDatabase(): bool
    {
        if (hrtime(true) < $this->readinessMemo['untilNs']) {
            return $this->readinessMemo['database'];
        }

        try {
            $this->connectionPool->getPooledConnection('mysql')->query('SELECT 1');
            $verdict = true;
        } catch (\Throwable) {
            $verdict = false;
        }

        $this->readinessMemo = [
            'untilNs' => hrtime(true) + self::READINESS_MEMO_SECONDS * 1_000_000_000,
            'database' => $verdict,
        ];

        return $verdict;
    }

    private function getLastfmController(): \Phlix\Server\Http\Controllers\Admin\LastfmController
    {
        $settings = $this->optionalSettingsRepository();

        $rawConfig = include __DIR__ . '/../../../config/lastfm.php';
        // Overlay BEFORE constructing, so $config and $api both see the override.
        $rawConfig = $this->applyLastfmOverrides(is_array($rawConfig) ? $rawConfig : [], $settings);

        $config = \Phlix\Server\Integrations\Lastfm\LastfmConfig::fromArray($rawConfig);
        $db = $this->connectionPool->getPooledConnection('mysql');
        $sessions = new \Phlix\Server\Integrations\Lastfm\LastfmSessionRepository($db);
        $api = new \Phlix\Server\Integrations\Lastfm\LastfmApi(
            $config->apiKey,
            $config->sharedSecret,
        );

        return new \Phlix\Server\Http\Controllers\Admin\LastfmController(
            $config,
            $sessions,
            $api,
            db: $db,
            settings: $settings,
        );
    }

    /**
     * Registers the admin-side "Connect Last.fm" flow routes.
     *
     * Wires the GET landing page, the OAuth-like token callback, and the
     * disconnect form post. The admin/auth middleware is configured at
     * the router level elsewhere; these routes only register the handlers.
     *
     * @since 0.15.0
     */
    private function loadLastfmRoutes(): void
    {
        $settings = $this->optionalSettingsRepository();

        try {
            $rawConfig = include __DIR__ . '/../../../config/lastfm.php';
            // Overlay BEFORE constructing — see applyLastfmOverrides().
            $rawConfig = $this->applyLastfmOverrides(is_array($rawConfig) ? $rawConfig : [], $settings);

            $config = \Phlix\Server\Integrations\Lastfm\LastfmConfig::fromArray($rawConfig);
            $db = $this->connectionPool->getPooledConnection('mysql');
            $sessions = new \Phlix\Server\Integrations\Lastfm\LastfmSessionRepository($db);
            $api = new \Phlix\Server\Integrations\Lastfm\LastfmApi(
                $config->apiKey,
                $config->sharedSecret,
            );
            $controller = new \Phlix\Server\Http\Controllers\Admin\LastfmController(
                $config,
                $sessions,
                $api,
                db: $db,
                settings: $settings,
            );

            // SPA-friendly "Connect Last.fm" flow (mirrors the Trakt OAuth
            // routes at /api/v1/oauth/trakt[/callback]). These issue top-level
            // browser redirects instead of rendering the legacy Smarty page:
            //  - authorize 302s straight to last.fm/api/auth (or back to the
            //    SPA Services page with ?lastfm=not_configured when unusable),
            //  - callback exchanges ?token= and 302s back to the SPA Services
            //    page with ?lastfm=connected|error.
            //
            // SECURITY (account-linking): these are admin-only operations, so
            // they MUST be gated by AdminMiddleware exactly like the sibling
            // /api/v1/admin/services/* routes. The session cookie is
            // SameSite=Lax, so it IS sent on the top-level GET navigation to
            // /api/v1/oauth/lastfm AND on the cross-site redirect back from
            // last.fm to /api/v1/oauth/lastfm/callback (Lax sends cookies on
            // top-level GET navigations), so AdminMiddleware can resolve
            // $request->userId for both. The container may be absent (e.g. some
            // bootstrap paths) — only then do we fall back to ungated
            // registration so the routes still exist.
            if ($this->container !== null) {
                /** @var \Phlix\Server\Http\Middleware\AdminMiddleware $adminMiddleware */
                $adminMiddleware = $this->container->get(
                    \Phlix\Server\Http\Middleware\AdminMiddleware::class
                );
                $this->router->group(
                    '/api/v1/oauth/lastfm',
                    function (Router $r) use ($controller): void {
                        $r->get('', [$controller, 'apiAuthorize']);
                        $r->get('/callback', [$controller, 'apiCallback']);
                    },
                    [$adminMiddleware],
                );
            } else {
                $this->router->get('/api/v1/oauth/lastfm', [$controller, 'apiAuthorize']);
                $this->router->get('/api/v1/oauth/lastfm/callback', [$controller, 'apiCallback']);
            }
        } catch (\Throwable $e) {
            LoggerFactory::get(LogChannels::APPLICATION)->error(
                'routes: Last.fm OAuth endpoints not registered: ' . $e->getMessage(),
            );
            // Last.fm wiring failed — the endpoints are absent; logged, never silent (M8).
        }
    }

    /**
     * Registers library management and theme media API routes.
     *
     * Wires endpoints for:
     * - LibraryController: index, show, create, update, delete, scan, rescan,
     *   matchMetadata, refreshMetadata, prune, clearMetadata, clearArtwork,
     *   deleteAll, scanStatus, scanHistory (15 routes)
     * - ThemeMediaController: getThemeMedia, scanThemeMedia, deleteThemeMedia (3 routes)
     * - ThemeMediaStreamController: streamAudio, streamVideo (2 routes)
     *
     * @since 0.14.0
     */
    private function loadLibraryRoutes(): void
    {
        $libraryController = $this->getLibraryController();
        $themeMediaController = $this->getThemeMediaController();
        $themeMediaStreamController = $this->getThemeMediaStreamController();

        // Library CRUD routes
        $this->router->get('/api/v1/libraries', [$libraryController, 'index']);
        $this->router->get('/api/v1/libraries/{id}', [$libraryController, 'show']);
        $this->router->post('/api/v1/libraries', [$libraryController, 'create']);
        $this->router->put('/api/v1/libraries/{id}', [$libraryController, 'update']);
        $this->router->delete('/api/v1/libraries/{id}', [$libraryController, 'delete']);
        $this->router->post('/api/v1/libraries/{id}/scan', [$libraryController, 'scan']);
        $this->router->post('/api/v1/libraries/{id}/rescan', [$libraryController, 'rescan']);

        // Async scan progress routes (1.1b). The Router compiles {id} to the
        // `[^/]+` capture group and anchors the pattern with `#^...$#`, so the
        // 2-segment `{id}` (show) route cannot match these 3-segment literal
        // paths and vice-versa — no shadowing in either direction regardless of
        // registration order.
        $this->router->get('/api/v1/libraries/{id}/scan-status', [$libraryController, 'scanStatus']);
        $this->router->get('/api/v1/libraries/{id}/scan-history', [$libraryController, 'scanHistory']);

        // Background metadata match (reuses the scan-job queue + status, so the
        // existing scan-status badge/polling shows its progress). 3-segment
        // literal path, so it cannot shadow / be shadowed by the {id} routes.
        $this->router->post('/api/v1/libraries/{id}/match-metadata', [$libraryController, 'matchMetadata']);

        // Force metadata re-match (metadata_refresh job): re-fetches metadata even
        // for already-matched items, unlike match-metadata which skips them. Same
        // 3-segment literal shape, so no shadowing with the {id} routes.
        $this->router->post('/api/v1/libraries/{id}/refresh-metadata', [$libraryController, 'refreshMetadata']);

        // Fine-grained library maintenance ops (migration 084) — each enqueues a
        // new scan-job type drained off the HTTP path by LibraryScanWorker, so
        // the existing scan-status badge/polling shows progress unchanged. All
        // are 3-segment literal paths, so no shadowing with the {id} routes.
        //   prune         — drop items whose files are gone (non-destructive)
        //   clear-metadata— reset items to filesystem basics (re-fetchable)
        //   clear-artwork — delete locally cached artwork (frees disk)
        //   delete-all    — DESTRUCTIVE remove every item (requires confirm=true)
        $this->router->post('/api/v1/libraries/{id}/prune', [$libraryController, 'prune']);
        $this->router->post('/api/v1/libraries/{id}/clear-metadata', [$libraryController, 'clearMetadata']);
        $this->router->post('/api/v1/libraries/{id}/clear-artwork', [$libraryController, 'clearArtwork']);
        $this->router->post('/api/v1/libraries/{id}/delete-all', [$libraryController, 'deleteAll']);

        // S284: re-prime the FILE-based media-asset queue (chapter thumbnails,
        // trickplay sprite, Roku BIF) for a library's EXISTING rows. That queue's
        // only other producer is the scanner, so before this route an install
        // scanned before S275 fixed the trickplay producer could never acquire a
        // sprite/BIF short of a full rescan. Same 3-segment literal shape as the
        // maintenance ops above, so no shadowing with the `{id}` routes, and the
        // same in-controller admin gate (S272) rather than route-level middleware.
        $this->router->post('/api/v1/libraries/{id}/regenerate-assets', [$libraryController, 'regenerateAssets']);

        // Theme media routes
        $this->router->get('/api/v1/libraries/{id}/theme-media', [$themeMediaController, 'getThemeMedia']);
        $this->router->post('/api/v1/libraries/{id}/theme-media/scan', [$themeMediaController, 'scanThemeMedia']);
        $this->router->delete('/api/v1/libraries/{id}/theme-media', [$themeMediaController, 'deleteThemeMedia']);

        // Item-level theme-audio stream (M3). Registered BEFORE the library-level
        // `{libraryId}/audio|video` routes so the literal `item` segment wins
        // (routes match in registration order). Serves the per-item theme
        // resolved at match time into `metadata_json.theme_audio_url`.
        $themeMusicStreamController = $this->getThemeMusicStreamController();
        $this->router->get('/stream/theme-media/item/{mediaItemId}', [$themeMusicStreamController, 'streamItemTheme']);

        // Theme media streaming routes
        $this->router->get('/stream/theme-media/{libraryId}/audio', [$themeMediaStreamController, 'streamAudio']);
        $this->router->get('/stream/theme-media/{libraryId}/video', [$themeMediaStreamController, 'streamVideo']);
    }

    /**
     * Registers collection management API routes.
     *
     * Wires endpoints for:
     * - CollectionController: index, create, show, update, delete,
     *   addItem, removeItem, bulkAdd, refresh, forLibrary, export, import
     *   (12 handlers, 13 registrations — `create` is also the
     *   `/playlists` alias)
     *
     * OWNERSHIP MODEL (shipped 2026-10-02, migration 112, Option A): all
     * thirteen registrations run under the member
     * {@see \Phlix\Server\Http\Middleware\AuthMiddleware} group; per-row
     * authorization lives inside CollectionController against the
     * `collections.created_by` column (migration 112) — members act on rows
     * they own, ACTIVE admins (UserRepository::findAdminById, never the soft
     * is_admin flag) act on everything, legacy NULL-owner rows stay visible
     * to every authenticated user but writable only by active admins, and
     * every ownership miss replays the byte-identical 404
     * "Collection not found" that genuine absence produces (no 403 oracle).
     * List reads are SQL-scoped (findAllVisibleTo / findVisibleByLibraryId);
     * single reads and writes resolve the unscoped row then run the predicate
     * in-handler. Pinned by tests/Unit/Server/Core/CollectionsOwnerGateTest.php.
     *
     * History: the interim posture of c53b1490 (2026-10-01) admin-gated the
     * eight write registrations while decision #6 was open — that gate, and
     * its documented member 403 regressions, are superseded by this model.
     *
     * @since 0.14.0
     */
    private function loadCollectionRoutes(): void
    {
        $controller = $this->getCollectionController();
        $authMiddleware = new \Phlix\Server\Http\Middleware\AuthMiddleware();

        // Collections CRUD — authentication at the gate, ownership in-handler.
        $this->router->group('', function (Router $r) use ($controller): void {
            // Collection reads
            $r->get('/api/v1/collections', [$controller, 'index']);
            $r->get('/api/v1/collections/{id}', [$controller, 'show']);

            // Library-scoped collections
            $r->get('/api/v1/libraries/{libraryId}/collections', [$controller, 'forLibrary']);

            // Collection CRUD routes
            $r->post('/api/v1/collections', [$controller, 'create']);
            $r->put('/api/v1/collections/{id}', [$controller, 'update']);
            $r->delete('/api/v1/collections/{id}', [$controller, 'delete']);

            // Playlist alias (UI-3.8) — creates a collection
            $r->post('/api/v1/playlists', [$controller, 'create']);

            // Collection item management
            $r->post('/api/v1/collections/{id}/items/{mediaItemId}', [$controller, 'addItem']);
            $r->delete('/api/v1/collections/{id}/items/{mediaItemId}', [$controller, 'removeItem']);

            // Bulk operations and smart collection refresh
            $r->post('/api/v1/collections/{id}/bulk-add', [$controller, 'bulkAdd']);
            $r->post('/api/v1/collections/{id}/refresh', [$controller, 'refresh']);

            // Playlist export/import (M3U + JSON) — ownership read/write
            // predicates in-handler, same as every other registration.
            $r->post('/api/v1/playlists/import', [$controller, 'import']);
            $r->post('/api/v1/playlists/{id}/export', [$controller, 'export']);
        }, [$authMiddleware]);
    }

    /**
     * Registers HLS and DASH streaming routes.
     *
     * The CMAF transcode pipeline writes one job directory per transcode holding
     * the DASH manifest, the HLS playlists and the shared fMP4 segments, all
     * cross-referenced by relative filename. Serving is therefore a generic
     * per-job file handler per protocol (plus a JSON info endpoint). The JSON
     * `playlist` / `manifest` routes are registered BEFORE the catch-all
     * `{file}` route so first-match dispatch resolves them.
     *
     * @since 0.14.0
     */
    private function loadStreamingRoutes(): void
    {
        $hlsController = $this->getHlsController();
        $dashController = $this->getDashController();

        // Streaming bytes require proof of an authenticated session. The player
        // can't attach a Bearer header to a bare manifest URL, so the gate
        // accepts a session (hls.js sends the Bearer token on every segment XHR
        // via xhrSetup; same-origin requests carry the session cookie) OR a
        // signed-URL token. The token is prefix-scoped to the per-job directory
        // (see SignedUrl::canonicalResource), so a single signature on the master
        // playlist URL authorises every variant playlist and segment under it.
        // StreamLimitMiddleware enforces per-profile concurrent stream limits (P5-S3).
        // S-server-stream-24: token-only requests that pass the signature check above
        // are counted against the profile their `pid` binding is verified for (shared
        // playlist signatures no longer fan uncounted concurrent segments).
        $middleware = [new \Phlix\Server\Http\Middleware\SignedUrlMiddleware()];
        $hasStreamLimit = $this->container !== null
            && $this->container->has(\Phlix\Server\Http\Middleware\StreamLimitMiddleware::class);
        if ($hasStreamLimit) {
            /** @var \Phlix\Server\Http\Middleware\StreamLimitMiddleware */
            $streamLimitMiddleware = $this->container->get(\Phlix\Server\Http\Middleware\StreamLimitMiddleware::class);
            $middleware[] = $streamLimitMiddleware;
        }
        $this->router->group('', function (Router $r) use ($hlsController, $dashController): void {
            // HLS: JSON info, then the generic file server (master.m3u8, media_N.m3u8,
            // init-N.m4s, chunk-*.m4s).
            $r->get('/hls/{job_id}/playlist', [$hlsController, 'getPlaylist']);
            $r->get('/hls/{job_id}/{file}', [$hlsController, 'serveFile']);

            // DASH: JSON info, then the generic file server (manifest.mpd + .m4s).
            $r->get('/dash/{job_id}/manifest', [$dashController, 'getManifest']);
            $r->get('/dash/{job_id}/{file}', [$dashController, 'serveFile']);

            // DVR recording stream: serves the .ts file via withFile().
            // Same auth middleware (SignedUrl + optional StreamLimit) as HLS/DASH.
            $liveTvStreamController = $this->getLiveTvStreamController();
            $r->get('/livetv/recording/{id}/stream', [$liveTvStreamController, 'streamRecording']);
            // Timeshift rolling-HLS buffer: playlist first, then the segment route.
            // BOTH routes are parametric (they carry {sessionId}), so neither lives
            // in the Router's O(1) static-route map — they are matched by regex in
            // REGISTRATION ORDER (first preg_match wins). The `.../stream` route MUST
            // therefore be registered before the `.../{segment}` route so a
            // `.../stream` request matches the playlist handler rather than being
            // captured as a segment name (same ordering the /hls/{job}/playlist ->
            // /hls/{job}/{file} pair relies on). Guarded by the route-ordering test.
            $r->get('/livetv/timeshift/{sessionId}/stream', [$liveTvStreamController, 'streamTimeShift']);
            $r->get('/livetv/timeshift/{sessionId}/{segment}', [$liveTvStreamController, 'streamTimeShiftSegment']);
        }, $middleware);
    }

    /**
     * Registers trickplay (thumbnail seek preview) HTTP routes.
     *
     * Serves pre-generated thumbnail grid images, BIF trick-mode archives and
     * timeline mappings for the scrubber UI. S-http-03 (phlix-server-http-003)
     * moved these byte routes out of the public space: a sprite sheet is a
     * frame-accurate copy of the title it previews and the BIF archive is a
     * downsampled copy of the whole thing, so "low-sensitivity assets, job ID
     * provides implicit scoping" never described them — the job ID is the media
     * item ID, and the posture predated the legacy page-dispatch escape that
     * S-http-01b removed. They now carry the same SignedUrlMiddleware gate as
     * the HLS/DASH bytes: proof of session, or a minted token — in practice
     * tokens, since the scrubber loads these through <img>/raw fetches that
     * cannot attach a Bearer header. MediaItemController::getTrickplay() mints
     * the advertised URLs bound to the profile that passed the item's parental
     * cap, and Application::scheduleGateFor() re-applies that profile's access
     * window to every token-only byte request, so the token carries the
     * rating decision instead of the route re-deriving it.
     * canonicalResource() does NOT collapse the /trickplay/ prefix, so each
     * artefact carries its own signed URL.
     *
     * Endpoints:
     * - GET /trickplay/{jobId}/sprite.jpg    — Sprite sheet image
     * - GET /trickplay/{jobId}/thumbs.bif    — Roku BIF trick-mode archive
     * - GET /trickplay/{jobId}/timeline.json — Timeline mapping JSON
     *
     * S275 removed `thumb-{index}.jpg` and `index.xml`. Only the deleted
     * `TrickplayGenerator` wrote the `bif_NN.jpg`/`index.xml` files behind them,
     * and a runtime probe proved that class was never even autoloaded during a
     * media-asset run — they were routes over files nothing produces.
     *
     * @since 0.11.0
     */
    private function loadTrickplayRoutes(): void
    {
        $controller = $this->getTrickplayController();

        // Session or signed token (S-http-03): the gate composes before the
        // handler, so an anonymous byte request never touches disk. Grouping
        // under the '' prefix keeps every path registered at its exact literal
        // — every one ends in a distinct segment, so none can absorb another;
        // `thumbs.bif` in particular is NOT matched by any sibling.
        $this->router->group(
            '',
            function (Router $r) use ($controller): void {
                $r->get('/trickplay/{jobId}/sprite.jpg', [$controller, 'getSprite']);
                $r->get('/trickplay/{jobId}/thumbs.bif', [$controller, 'getBif']);
                $r->get('/trickplay/{jobId}/timeline.json', [$controller, 'getTimeline']);
            },
            [new \Phlix\Server\Http\Middleware\SignedUrlMiddleware()]
        );
    }

    /**
     * Returns a TrickplayController instance.
     *
     * @return \Phlix\Media\Streaming\Trickplay\TrickplayController
     *
     * @since 0.11.0
     */
    private function getTrickplayController(): \Phlix\Media\Streaming\Trickplay\TrickplayController
    {
        // Load trickplay config (base_url only — see the storage note below).
        /** @var array<string, mixed> $trickplayConfig */
        $trickplayConfig = [];
        $configFile = dirname(__DIR__, 2) . '/config/trickplay.php';
        if (file_exists($configFile)) {
            /** @var mixed $config */
            $config = include $configFile;
            if (is_array($config)) {
                /** @var array<string, mixed> $trickplayConfig */
                $trickplayConfig = $config;
            }
        }

        $baseUrl = is_string($trickplayConfig['base_url'] ?? null) ? $trickplayConfig['base_url'] : '';

        return new \Phlix\Media\Streaming\Trickplay\TrickplayController(
            $this->resolveTrickplayStorageDir(),
            $baseUrl
        );
    }

    /**
     * Resolves the directory trickplay artefacts are served from.
     *
     * ⚠ This MUST be ffmpeg's `transcode_dir`, because that is where the only
     * producer writes: `MediaAssetGenerationJob` builds its output path from
     * `FfmpegRunner::getTranscodeDir() . '/trickplay/' . $itemId`, and
     * `TrickplayController` appends the same `'/trickplay/' . $jobId` suffix.
     *
     * Until S275 this read `config/trickplay.php`'s `storage_dir` (`/var/trickplay`)
     * while the producer wrote under `/var/transcodes`, so the two halves pointed
     * at different trees and every artefact would have 404'd. Deriving both from
     * one key removes the possibility of that drift instead of re-syncing two.
     *
     * @return string Absolute base directory (the `/trickplay/{id}` suffix is
     *                appended by the controller).
     */
    private function resolveTrickplayStorageDir(): string
    {
        $configFile = dirname(__DIR__, 2) . '/config/ffmpeg.php';
        if (file_exists($configFile)) {
            /** @var mixed $ffmpegConfig */
            $ffmpegConfig = include $configFile;
            if (is_array($ffmpegConfig) && is_string($ffmpegConfig['transcode_dir'] ?? null)) {
                return $ffmpegConfig['transcode_dir'];
            }
        }

        return '/var/transcodes';
    }

    /**
     * Registers music library API routes.
     *
     * Wires endpoints for:
     * - MusicController: listArtists, getArtist, getArtistByNameQuery, listAlbums,
     *   getAlbum, getAlbumByTitleQuery, listTracks, getTrack, getTrackLyrics,
     *   nowPlaying (10 routes)
     *
     * **S240 shape note.** Detail-by-name has two spellings: the historical
     * `{mbid}` path segment (kept — six clients depend on it) and the additive
     * singular `?name=` query-param routes, the only spelling that reaches a name
     * containing `/` through the relay. Rationale:
     * {@see self::MUSIC_QUERY_PARAM_ROUTE_TOKEN}.
     *
     * @since 0.14.0
     */
    private function loadMusicRoutes(): void
    {
        $controller = $this->getMusicController();

        // All music endpoints expose library/track data (or the user's
        // now-playing), so require a signed-in user.
        $this->router->group('', function (Router $r) use ($controller): void {
            // Music library browsing routes
            $r->get('/api/v1/music/artists', [$controller, 'listArtists']);
            $r->get('/api/v1/music/artists/{mbid}', [$controller, 'getArtist']);
            // S240 — name-on-query-param twins (see MUSIC_QUERY_PARAM_ROUTE_TOKEN):
            // the spelling that survives the relay's path-segment traversal guard.
            $r->get('/api/v1/music/artist', [$controller, 'getArtistByNameQuery']);
            $r->get('/api/v1/music/albums', [$controller, 'listAlbums']);
            $r->get('/api/v1/music/albums/{mbid}', [$controller, 'getAlbum']);
            $r->get('/api/v1/music/album', [$controller, 'getAlbumByTitleQuery']);
            $r->get('/api/v1/music/tracks', [$controller, 'listTracks']);
            $r->get('/api/v1/music/tracks/{id}', [$controller, 'getTrack']);
            // S035b — lyric TEXT on a dedicated surface; the track DTO carries
            // only `has_lyrics` (size ruling in MusicController::formatTrack()).
            $r->get('/api/v1/music/{id}/lyrics', [$controller, 'getTrackLyrics']);

            // Now playing for the current session
            $r->get('/api/v1/music/now-playing', [$controller, 'nowPlaying']);
        }, [new \Phlix\Server\Http\Middleware\AuthMiddleware()]);
    }

    /**
     * Registers book library and OPDS feed API routes.
     *
     * Wires endpoints for:
     * - BookController: opdsRoot, opdsLibraries, opdsLibraryBooks,
     *   opdsBookCover, listBooks, getBook, readBook, getCover,
     *   downloadBook (9 routes) + the per-user progress pair (2 routes, M-6)
     *
     * @since 0.17.0
     */
    private function loadBookRoutes(): void
    {
        $controller = $this->getBookController();

        // OPDS 1.2 feed endpoints. E-reader clients authenticate with HTTP Basic
        // (not a Bearer token) and re-send it on every feed/cover/download
        // request, so this group accepts Basic — as well as an existing session
        // or a signed-URL token — and challenges with `WWW-Authenticate: Basic`
        // on failure. The acquisition `download` link the feed emits
        // (`/opds/v1.2/books/{id}/download`) is registered here too so the whole
        // OPDS flow is both authenticated and functional.
        $this->router->group('', function (Router $r) use ($controller): void {
            $r->get('/opds/v1.2', [$controller, 'opdsRoot']);
            $r->get('/opds/v1.2/libraries', [$controller, 'opdsLibraries']);
            $r->get('/opds/v1.2/libraries/{id}', [$controller, 'opdsLibraryBooks']);
            $r->get('/opds/v1.2/books/{id}/cover', [$controller, 'opdsBookCover']);
            $r->get('/opds/v1.2/books/{id}/download', [$controller, 'downloadBook']);
        }, [\Phlix\Server\Http\Middleware\SignedUrlMiddleware::forOpds($this->opdsBasicValidator())]);

        // Book browsing JSON requires a signed-in user.
        $this->router->group('', function (Router $r) use ($controller): void {
            $r->get('/api/v1/books', [$controller, 'listBooks']);
            $r->get('/api/v1/books/{id}', [$controller, 'getBook']);
        }, [new \Phlix\Server\Http\Middleware\AuthMiddleware()]);

        // M-6: per-user reading progress. These rails existed only in the dead
        // Router::books() helper, so BookReaderPage's POST 404'd into its
        // silent-catch and progress never persisted. Same audience as the
        // browse group: a signed-in user (the SPA client always sends Bearer).
        $this->router->group('', function (Router $r) use ($controller): void {
            $r->get('/api/v1/books/{id}/progress', [$controller, 'getBookProgress']);
            $r->post('/api/v1/books/{id}/progress', [$controller, 'saveBookProgress']);
        }, [new \Phlix\Server\Http\Middleware\AuthMiddleware()]);

        // Binary serving (read/cover/download) can't attach a Bearer header from
        // an <img>/<a download>/reader, so it accepts an existing session or a
        // signed-URL token minted by the gated getBook detail endpoint above.
        $this->router->group('', function (Router $r) use ($controller): void {
            $r->get('/api/v1/books/{id}/read', [$controller, 'readBook']);
            $r->get('/api/v1/books/{id}/cover', [$controller, 'getCover']);
            $r->get('/api/v1/books/{id}/download', [$controller, 'downloadBook']);
        }, [new \Phlix\Server\Http\Middleware\SignedUrlMiddleware()]);
    }

    /**
     * Builds the HTTP Basic credential validator used by the OPDS feed group.
     *
     * Returns a closure that resolves a username/email + password to a user id
     * via {@see \Phlix\Auth\AuthManager::verifyCredentialsThrottled()} (no
     * session is created; failures consume the shared per-IP login budget,
     * M-5). When the container is unavailable (e.g. a bare test harness),
     * Basic auth is effectively disabled — the closure always rejects — leaving
     * the session/signed-URL paths intact.
     */
    private function opdsBasicValidator(): \Closure
    {
        $container = $this->container;
        if ($container === null) {
            return static fn (string $username, string $password): ?string => null;
        }

        return static function (string $username, string $password, string $ip = '') use ($container): ?string {
            /** @var \Phlix\Auth\AuthManager $authManager */
            $authManager = $container->get(\Phlix\Auth\AuthManager::class);

            // M-5 (security audit 2026-09-29): the plain verifyCredentials()
            // is deliberately un-throttled for internal callers, which made
            // this externally-reachable Basic-auth door an unlimited
            // Argon2-cost password oracle. Throttled variant charges
            // failures to the SAME per-IP budget as /auth/login (success
            // clears the window); exceeding it throws RateLimitException,
            // which the central dispatch mapper turns into a 429 — the
            // per-segment re-auth UX is untouched because only FAILURES
            // count against the budget.
            return $authManager->verifyCredentialsThrottled($username, $password, $ip);
        };
    }

    /**
     * Registers audiobook library API routes.
     *
     * Wires endpoints for:
     * - AudiobookController: listAudiobooks, getAudiobook, getChapters,
     *   getProgress, saveProgress, readAudiobook, streamAudiobook (7 routes)
     *
     * @since 0.18.0
     */
    private function loadAudiobookRoutes(): void
    {
        $controller = $this->getAudiobookController();

        // Browsing + per-user progress require a signed-in user.
        $this->router->group('', function (Router $r) use ($controller): void {
            $r->get('/api/v1/audiobooks', [$controller, 'listAudiobooks']);
            $r->get('/api/v1/audiobooks/{id}', [$controller, 'getAudiobook']);
            $r->get('/api/v1/audiobooks/{id}/chapters', [$controller, 'getChapters']);
            $r->get('/api/v1/audiobooks/{id}/progress', [$controller, 'getProgress']);
            $r->post('/api/v1/audiobooks/{id}/progress', [$controller, 'saveProgress']);
        }, [new \Phlix\Server\Http\Middleware\AuthMiddleware()]);

        // Audio byte serving can't attach a Bearer header from a Range/<audio>
        // request, so it accepts an existing session or a signed-URL token minted
        // by the gated getAudiobook detail endpoint above.
        $this->router->group('', function (Router $r) use ($controller): void {
            $r->get('/api/v1/audiobooks/{id}/read', [$controller, 'readAudiobook']);
            $r->get('/api/v1/audiobooks/{id}/stream', [$controller, 'streamAudiobook']);
        }, [new \Phlix\Server\Http\Middleware\SignedUrlMiddleware()]);
    }

    /**
     * Registers photo library API routes.
     *
     * Wires endpoints for:
     * - PhotoController: listAlbums, getAlbum, listPhotos, getPhoto,
     *   getThumbnail, getFull, slideshow (7 routes)
     *
     * @since 0.16.0
     */
    private function loadPhotoRoutes(): void
    {
        $controller = $this->getPhotoController();

        // Album/photo browsing JSON + slideshow listing require a signed-in user.
        $this->router->group('', function (Router $r) use ($controller): void {
            $r->get('/api/v1/photo/albums', [$controller, 'listAlbums']);
            $r->get('/api/v1/photo/albums/{id}', [$controller, 'getAlbum']);
            $r->get('/api/v1/photo/photos', [$controller, 'listPhotos']);
            $r->get('/api/v1/photo/photos/{id}', [$controller, 'getPhoto']);
            $r->get('/api/v1/photo/slideshow', [$controller, 'slideshow']);
        }, [new \Phlix\Server\Http\Middleware\AuthMiddleware()]);

        // Image byte serving can't attach a Bearer header from an <img>, so it
        // accepts an existing session or a signed-URL token minted by the gated
        // listing/detail endpoints above (which emit signed thumbnail_url/full_url).
        $this->router->group('', function (Router $r) use ($controller): void {
            $r->get('/api/v1/photo/photos/{id}/thumbnail', [$controller, 'getThumbnail']);
            $r->get('/api/v1/photo/photos/{id}/full', [$controller, 'getFull']);
        }, [new \Phlix\Server\Http\Middleware\SignedUrlMiddleware()]);
    }

    /**
     * Registers a global middleware handler.
     *
     * Middleware are executed in registration order before the request
     * is dispatched to the route handler.
     *
     * @param callable $middleware The middleware callback function
     * @return self For method chaining
     *
     * @example
     * ```php
     * $app->middleware(function($request) {
     *     // Authentication check
     *     if (!$request->bearerToken) {
     *         return (new Response())->status(401)->json(['error' => 'Unauthorized']);
     *     }
     *     // Continue to next handler
     * });
     * ```
     */
    public function middleware(callable $middleware): self
    {
        $this->middleware[] = $middleware;
        return $this;
    }

    /**
     * The global access-schedule gate: runs before routing, for every request that
     * reaches {@see self::dispatch()}.
     *
     * It reads the identity the request already carries, never {@see RequestContext}.
     * Route-level AuthMiddleware has not run yet at this point, so a gate built on
     * RequestContext checked nothing for routed requests (the finding this replaces).
     *
     *  - A session request (`userId` set by RequestAuthenticator, with its `profileId`)
     *    is checked against that profile. When the profile cannot be resolved the
     *    middleware fails closed (the AccessScheduled 403), EXCEPT for an unmapped
     *    relayed principal ({@see \Phlix\Server\Http\Request::$relayUnmapped}): it has
     *    no server account, so no profile or schedule exists for it, and it passes as
     *    master did. A mapped relayed principal carries no profile either, since the relay
     *    consumer sets none. The middleware tests it on its account's active profile, as it
     *    does a local session with no profile claim, and refuses it only when that account has
     *    no resolvable profile. The relay fork in start.php passes the resolver, so this is the
     *    production path for a linked hub user.
     *    RequestContext is published for the middleware's duration and restored afterwards.
     *    A request that passes has the profile the middleware tested published as
     *    {@see \Phlix\Server\Http\Request::$gatedProfileId} before that restore.
     *  - A request with no userId passes through unchanged, unless it carries a profile
     *    binding (`pid`) whose signature verifies: then that profile's window applies.
     *    An unverified binding is not trusted here; the route's own gate refuses it.
     *
     * Exempt (never refused here, see {@see self::isScheduleExempt()}) so that a
     * schedule-locked session can still sign in and out and load the app to see why.
     *
     * @param Request                  $request  The incoming request.
     * @param AccessScheduleMiddleware $schedule The schedule middleware instance.
     *
     * @return Response|null The 403 refusal, or null to continue routing.
     */
    public static function scheduleGateFor(Request $request, AccessScheduleMiddleware $schedule): ?Response
    {
        if (self::isScheduleExempt($request)) {
            return null;
        }

        $userId = $request->userId;
        if ($userId === null || $userId === '') {
            return $schedule->denyForSignedRequest($request);
        }

        $previousUserId = RequestContext::getUserId();
        $previousProfileId = RequestContext::getProfileId();
        RequestContext::setUserId($userId);
        RequestContext::setProfileId($request->profileId);
        try {
            $refusal = $schedule($request);
            if ($refusal === null) {
                // Publish the profile the schedule middleware tested, before the restore below
                // clears it. A route binds its signed URLs to it (Request::$gatedProfileId).
                $request->gatedProfileId = RequestContext::getProfileId();
            }

            return $refusal;
        } finally {
            RequestContext::setUserId($previousUserId);
            RequestContext::setProfileId($previousProfileId);
        }
    }

    /**
     * Requests the global schedule gate never refuses.
     *
     * The list is EXACT: method and path are compared as whole strings, with no prefix
     * matching. `/auth`, `/authorize`, `/apps`, `/health/`, `POST /app` and every
     * other `/api/v1/auth/*` route not named here (quick-connect approve, passkey
     * registration, identity link and unlink, register, OIDC/GitHub callbacks) are gated.
     * Those routes either mint a session or mutate a credential that later mints one, so
     * a schedule-locked session must not reach them.
     *
     *  - The session lifecycle, JSON and browser-form: `POST /api/v1/auth/login`,
     *    `POST /api/v1/auth/refresh`, `POST /api/v1/auth/logout`, `GET /api/v1/auth/me`,
     *    `GET /api/v1/auth/sessions`, `DELETE /api/v1/auth/sessions/{id}` (one segment),
     *    and `POST /auth/login`, `POST /auth/refresh`, `GET|POST /auth/logout`. A
     *    schedule-locked profile must still be able to end its session and sign in again.
     *  - The liveness probe `GET|HEAD /health`, and the dependency-aware
     *    readiness probe `GET|HEAD /readiness` (S-server-once-27): an
     *    orchestrator taking units out of rotation must never be gated by a
     *    user's access schedule, and both probes are anonymous by design.
     *  - The SPA shell: `GET|HEAD /` and `GET|HEAD /app`, plus `/app/...` deep links.
     *    The `/app/` subtree is a prefix on purpose, with its trailing slash, so `/apps`
     *    does not match. No route is registered under it, and the shell HTML renders the
     *    lock message; the API calls it makes are gated. Static bundles under
     *    `/assets/app/` are served before dispatch and never reach this gate.
     *
     * @param Request $request The incoming request.
     */
    public static function isScheduleExempt(Request $request): bool
    {
        $method = $request->method;
        $path = $request->path;

        if ($method === 'DELETE') {
            // Session revoke: exactly one non-empty segment after `/api/v1/auth/sessions/`.
            return preg_match('#\A/api/v1/auth/sessions/[^/]+\z#', $path) === 1;
        }

        if ($method === 'GET' || $method === 'HEAD') {
            return in_array($path, self::SCHEDULE_EXEMPT_READ_PATHS, true)
                || str_starts_with($path, '/app/');
        }

        return $method === 'POST' && in_array($path, self::SCHEDULE_EXEMPT_POST_PATHS, true);
    }

    /** GET and HEAD paths the schedule gate never refuses (see {@see self::isScheduleExempt()}). */
    private const SCHEDULE_EXEMPT_READ_PATHS = [
        '/',
        '/app',
        '/health',
        '/readiness',
        '/api/v1/auth/me',
        '/api/v1/auth/sessions',
        '/auth/logout',
    ];

    /** POST paths the schedule gate never refuses (see {@see self::isScheduleExempt()}). */
    private const SCHEDULE_EXEMPT_POST_PATHS = [
        '/api/v1/auth/login',
        '/api/v1/auth/refresh',
        '/api/v1/auth/logout',
        '/auth/login',
        '/auth/refresh',
        '/auth/logout',
    ];

    /**
     * Flag a GLOBAL middleware short-circuit reply head-only on a `HEAD`.
     *
     * `Application::dispatch()` runs the global chain BEFORE the router, so a
     * global middleware that short-circuits (returns a {@see Response} instead
     * of calling `$next`) never reaches {@see Router::markHeadOnly()}. Before
     * S295, a `HEAD` refused by {@see \Phlix\Server\Http\Middleware\AccessScheduleMiddleware}
     * therefore shipped the 403 envelope as a body — the recoverable RFC 9110
     * §9.3.2 shape (one self-consistent `Content-Length`), but still a
     * keep-alive desync for a header-only client. This is the seam where the
     * global chain returns; flagging here sends every CURRENT global
     * short-circuit through {@see Response::asHeadReply()}, with the router
     * never involved — today exactly one: `AccessScheduleMiddleware`, count-pinned
     * by `ApplicationHeadOnlyBoundaryTest`. A FUTURE registration is
     * test-guarded, not seam-covered (see {@see self::dispatch()}).
     *
     * A non-`HEAD` reply is returned untouched, so a `GET` still carries its
     * whole body — the discriminating control for this gate.
     *
     * @param Request  $request  The live request (only its method is read).
     * @param Response $response The short-circuit reply about to be returned.
     *
     * @return Response The same instance, for use in a `return` expression.
     */
    private static function flagHeadShortCircuitReply(Request $request, Response $response): Response
    {
        if ($request->method === 'HEAD') {
            return $response->asHeadReply();
        }

        return $response;
    }

    /**
     * Dispatch a Request through the registered middleware chain and
     * router, returning the resulting Response.
     *
     * Unlike {@see run()} this method does not read from PHP globals,
     * does not start the hub/relay/discovery/newsletter/backup timers,
     * and does not call `$response->send()`. It exists so the Workerman
     * entrypoint ({@see \Phlix\Server\Workerman\HttpHandler}) can reuse
     * the fully-populated router + middleware stack this class builds
     * during construction, instead of duplicating every route
     * registration.
     *
     * The caller is responsible for converting the Workerman request
     * into a {@see Request} (via {@see Request::fromWorkerman()}) and
     * sending the response back over the connection.
     *
     * ## `HEAD` replies: this layer is OUTSIDE the router's guarantee, and the
     * return seam is now flagged
     *
     * {@see Router::markHeadOnly()} flags every `HEAD` reply the router returns from
     * a matched route, which is what keeps a single `Content-Length` on the wire
     * (RFC 9110 §8.6). The middleware chain built here runs *before* the router, so a
     * global middleware that SHORT-CIRCUITS (returns a {@see Response} instead of
     * calling `$next`) never reaches that flag. **S295 closed the seam where this
     * chain returns**: the constructor's AccessScheduleMiddleware wrapper routes
     * every global short-circuit reply through {@see self::flagHeadShortCircuitReply()}
     * — {@see Response::asHeadReply()} on a `HEAD`, the reply untouched otherwise — so
     * the refusal body no longer ships on a `HEAD` (RFC 9110 §9.3.2) and the
     * `Content-Length` is the entity the equivalent `GET` would have returned, never
     * two fields (RFC 9110 §8.6: a caller-set length is authoritative in
     * {@see Response::asHeadReply()} and {@see \Phlix\Server\Workerman\BodylessResponse}
     * renders that single field). Because the flag lives at the chain-return seam
     * rather than inside any one middleware — and that seam is the constructor's
     * AccessSchedule wrapper, not the chain composed in this method — a FUTURE
     * global middleware registered anywhere else would not pass through this gate
     * on its own. What actually guards a future registration is the boundary
     * test's registration-count pin (`ApplicationHeadOnlyBoundaryTest`), which
     * fires on any count change: test-guarded, not by construction.
     *
     * The only global middleware that can short-circuit today is
     * {@see \Phlix\Server\Http\Middleware\AccessScheduleMiddleware}, whose three
     * refusals declare no `Content-Length` of their own — the recoverable "body on
     * a HEAD" shape that S295 just closed, never the unrecoverable two-length one
     * (a global middleware that declares its own `Content-Length` on a short-circuit
     * would still ship two on a GET, which is pre-existing and outside this HEAD
     * boundary).
     *
     * ⚠ **What `ApplicationHeadOnlyBoundaryTest` actually pins** — the earlier wording
     * here ("pins both halves so neither can drift silently") overstated it, and the
     * S105 AC audit reproduced the gap: an EXTRA global middleware short-circuiting with
     * its own `Content-Length` left the whole Unit suite green. Corrected, the alarm
     * now covers three concrete drifts: `AccessScheduleMiddleware` starting to declare
     * a `Content-Length`; the `$this->middleware(...)` registration COUNT below changing
     * at all (so it fires whatever the middleware is, and on a removal too); and a
     * registration smuggled in from another `src/` file via
     * {@see self::getInstance()}. Since S295 the two-length framing defect itself is
     * additionally unreachable on the global chain for a `HEAD` (the wrapper flags it
     * before the encoder runs), so the boundary test's alarm now pins that closure.
     *
     * S84 lowered that count from two to one: `ThemeMiddleware` — the pass-through half
     * of the original measurement — was retired along with the Smarty placeholders it
     * substituted, leaving `AccessScheduleMiddleware` as the only global middleware.
     * S295 re-measured the count at one; the wrapper gained the HEAD gate, the
     * registration count did not change.
     *
     * @param Request $request The HTTP request to dispatch.
     *
     * @return Response The response produced by the matching route's
     *                   handler (or the middleware chain).
     *
     * @since 0.15.0
     */
    public function dispatch(Request $request): Response
    {
        $finalHandler = function (Request $request): Response {
            return $this->router->dispatch($request);
        };

        $handler = $finalHandler;
        foreach (array_reverse($this->middleware) as $currentHandler) {
            $nextHandler = $handler;
            $handler = static function (Request $request) use ($currentHandler, $nextHandler): Response {
                return $currentHandler($request, $nextHandler);
            };
        }

        return $handler($request);
    }


    /**
     * Build the canonical HTTP 429 envelope for a {@see RateLimitException}
     * that bubbles out of dispatch: `status(429)` + a `Retry-After` header
     * (seconds until the window resets, never negative) + a JSON body of
     * `{error: 'Too Many Requests', code: 'rate_limited'}`.
     *
     * SV-4.15(c): shared by every LIVE dispatch entrypoint — the Workerman
     * {@see \Phlix\Server\Workerman\HttpHandler} central catch. (The other two
     * twins this sentence once named are gone: `public/index.php` was deleted in
     * S171 — pinned by `PublicFrontControllerRemovalGuardTest` — and this class's
     * CGI-era `run()`/`handleException()` path with it (review minor 5), so the
     * Workerman catch is now the whole map.) Static + side-effect-free so tests
     * exercise it directly. W4 PREP: the envelope bytes now come from the one
     * canonical seam, {@see Response::rateLimited()} — S1/S2 adoption of the
     * shared Envelope will re-point that seam, not this caller.
     */
    public static function rateLimitResponse(RateLimitException $e): Response
    {
        return Response::rateLimited($e->retryAfterSeconds());
    }

    /**
     * Gets the application router.
     *
     * @return Router The router instance for route management
     *
     * @description Provides access to the router for testing or custom route manipulation.
     */
    public function getRouter(): Router
    {
        return $this->router;
    }

    /**
     * Start the newsletter timer for weekly email delivery.
     *
     * If newsletter is enabled in config, registers a periodic timer to process
     * the newsletter queue and send emails to eligible users.
     *
     * @return void
     *
     * @since 0.19.0
     */
    private function startNewsletterTimerIfEnabled(): void
    {
        $newsletterRaw = $this->config['newsletter'] ?? [];
        if (!is_array($newsletterRaw)) {
            return;
        }
        /** @var array<string, mixed> $newsletterConfig */
        $newsletterConfig = $newsletterRaw;

        if (empty($newsletterConfig['enabled'])) {
            return;
        }

        // M-SERVER-02: newsletter links render only against a public base URL.
        // Operators may set newsletter.base_url directly; otherwise fall back
        // to hub.public_url — the same public hostname pairing/Quick-Connect
        // advertise. Still empty: the template omits anchors entirely rather
        // than mail dead `href="#"` buttons.
        $configuredBaseUrl = $newsletterConfig['base_url'] ?? '';
        if (!is_string($configuredBaseUrl) || $configuredBaseUrl === '') {
            $hubConfig = is_array($this->config['hub'] ?? null) ? $this->config['hub'] : [];
            $hubPublicUrl = $hubConfig['public_url'] ?? null;
            if (is_string($hubPublicUrl) && $hubPublicUrl !== '') {
                $newsletterConfig['base_url'] = $hubPublicUrl;
            }
        }

        if ($this->container === null) {
            return;
        }

        try {
            $sendDay = self::intConfig($newsletterConfig, 'send_day', 0);
            $sendHour = self::intConfig($newsletterConfig, 'send_hour', 9);
            $batchSize = self::intConfig($newsletterConfig, 'batch_size', 50);
            $templateDir = self::stringConfig($newsletterConfig, 'template_dir', 'public/templates');

            $db = $this->connectionPool->getPooledConnection('mysql');

            $sender = new \Phlix\Admin\NewsletterSender(
                $db,
                \Phlix\Common\Logger\LoggerFactory::get(\Phlix\Common\Logger\LogChannels::MEDIA),
                array_merge($newsletterConfig, ['template_dir' => $templateDir])
            );

            $musicScanner = new \Phlix\Media\Music\MusicLibraryScanner(
                $db,
                new \Phlix\Media\Transcoding\FfmpegRunner()
            );
            $musicLibraryService = new \Phlix\Media\Music\MusicLibraryService($db, $musicScanner);
            $generator = new \Phlix\Admin\NewsletterGenerator(
                new \Phlix\Stats\StatsCollector($db),
                new \Phlix\Media\Library\LibraryManager(
                    $db,
                    new \Phlix\Media\Library\MediaScanner(
                        $db,
                        new \Phlix\Media\Library\ItemRepository($db),
                    ),
                    new \Phlix\Media\Library\FolderWatcher(),
                    $musicLibraryService
                ),
                $db,
                $templateDir,
                $newsletterConfig
            );

            /** @var \Phlix\Admin\SettingsRepository $settingsRepository */
            $settingsRepository = $this->container->get(\Phlix\Admin\SettingsRepository::class);

            $this->registerNewsletterTimer(
                $sender,
                $generator,
                $settingsRepository,
                $sendDay,
                $sendHour,
                $batchSize
            );
        } catch (\Throwable $e) {
            $logger = \Phlix\Common\Logger\LoggerFactory::get(\Phlix\Common\Logger\LogChannels::MEDIA);
            $logger->error('Failed to start newsletter timer', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Read a string value out of an untyped config sub-array, with a
     * fallback when the key is missing or the value is the wrong type.
     *
     * @param array<string, mixed> $config
     */
    private static function stringConfig(array $config, string $key, string $default): string
    {
        $value = $config[$key] ?? $default;
        return is_string($value) ? $value : $default;
    }

    /**
     * Read an int value out of an untyped config sub-array, with a
     * fallback when the key is missing or the value is the wrong type.
     *
     * @param array<string, mixed> $config
     */
    private static function intConfig(array $config, string $key, int $default): int
    {
        $value = $config[$key] ?? $default;
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }
        return $default;
    }

    /**
     * Register the newsletter timer with Workerman.
     *
     * A due-gated 60-second sweep (the estate's S340 shape, shared with the
     * Trakt pull-sync and the hub's S308 core-update check): every tick asks
     * {@see \Phlix\Admin\NewsletterSchedule::runCampaign()}, which reads the
     * persisted last-run from `server_settings` and serves the weekly slot
     * exactly once — including catch-up when the box was down across it. The
     * pre-S340-rewrite body gated the whole campaign on a 1-second
     * day+hour-equality match (re-firing the full campaign every second of
     * the send hour, and skipping weeks the box slept through) and drained
     * the queue with an unbounded `while (getPendingCount() > 0)` (a single
     * pending row outside the selection predicate wedged this count=1 fork
     * permanently); see {@see \Phlix\Admin\NewsletterSchedule} for the
     * decision law and {@see \Phlix\Admin\NewsletterSchedule::drainBounded()}
     * for the drain bounds.
     *
     * @param \Phlix\Admin\NewsletterSender $sender Newsletter sender instance
     * @param \Phlix\Admin\NewsletterGenerator $generator Newsletter generator instance
     * @param \Phlix\Admin\SettingsRepository $settings Store the sweep's persisted last-run lives in
     * @param int $sendDay Day of week to send (0=Sunday)
     * @param int $sendHour Hour of day to send (0-23)
     * @param int $batchSize Number of emails per batch
     *
     * @return void
     */
    private function registerNewsletterTimer(
        \Phlix\Admin\NewsletterSender $sender,
        \Phlix\Admin\NewsletterGenerator $generator,
        \Phlix\Admin\SettingsRepository $settings,
        int $sendDay,
        int $sendHour,
        int $batchSize
    ): void {
        $logger = \Phlix\Common\Logger\LoggerFactory::get(\Phlix\Common\Logger\LogChannels::MEDIA);

        // Boot reap, the MaintenanceQueueWorker::start() precedent for this
        // queue: rows orphaned by a kill mid-attempt (or by the pre-rewrite
        // drain) get their terminal, honest state before any new work is
        // queued on top of them.
        $reaped = $sender->reapExhausted();
        if ($reaped > 0) {
            $logger->warning('Newsletter boot reaped exhausted-attempt pending rows', ['count' => $reaped]);
        }

        $sweep = static function () use (
            $sender,
            $generator,
            $settings,
            $sendDay,
            $sendHour,
            $batchSize,
            $logger,
        ): void {
            try {
                \Phlix\Admin\NewsletterSchedule::runCampaign(
                    $settings,
                    $sender,
                    $generator,
                    $sendDay,
                    $sendHour,
                    $batchSize,
                    null,
                    $logger
                );
            } catch (\Throwable $e) {
                // A campaign failure is logged, never allowed to bubble: an
                // uncaught throw in a timer callback takes the whole
                // background-timers worker down (the estate's S93 lesson).
                $logger->error('Newsletter sweep failed', ['error' => $e->getMessage()]);
            }
        };

        \Workerman\Timer::add(\Phlix\Admin\NewsletterSchedule::DEFAULT_SWEEP_SECONDS, $sweep);

        $logger->info('Newsletter sweep timer armed', [
            'sweep_seconds' => \Phlix\Admin\NewsletterSchedule::DEFAULT_SWEEP_SECONDS,
            'send_day' => $sendDay,
            'send_hour' => $sendHour,
        ]);
    }

    /**
     * Start the backup timer for automatic scheduled backups.
     *
     * If backup is enabled in config, registers a periodic timer to create
     * automatic backups at the configured interval.
     *
     * @return void
     *
     * @since 0.19.0
     */
    /**
     * Register the periodic background timers.
     *
     * ## Why this method exists
     *
     * These four timers were originally registered only inside `Application::run()`
     * — a **CGI-era entry point** (it ended in `Request::fromGlobals()` and dispatched
     * a single request) with **no caller anywhere in the tree**: `start.php`
     * constructs {@see Application} (`start.php:199`, `:760`) but never reached
     * `run()`, and the pre-S171 `public/index.php` dispatched through `Router`
     * directly. That dead path — `run()` and its `handleException()` companion — was
     * excised with the review's minor 5; this method is now their only survivor, and
     * the daemon's dedicated timer worker is the only caller.
     *
     * `start.php:191-196` records that the daemon "does NOT call boot() or run() and
     * therefore does not start hub/relay/discovery/newsletter/backup timers", and
     * re-wires the hub heartbeat (`start.php:670`) and relay tunnel separately. The
     * remaining timers were missed, so on every Workerman install:
     *
     *  - **automatic backups never ran** (`backups` was empty on production),
     *  - **`stats_storage` was never written**, leaving the admin dashboard's Storage
     *    card permanently blank — this method's initial snapshot is its only writer,
     *  - wedged transcodes never had their concurrency slot reclaimed,
     *  - the newsletter never sent.
     *
     * Nothing detected this because a timer that is never registered throws nothing.
     *
     * Calling the old `run()` from the daemon would have been wrong (it would
     * dispatch a bogus request from CLI globals into a resident worker), so the
     * timer block lives here and the daemon's timer worker calls it.
     *
     * ## Deliberately NOT started: discovery
     *
     * \Phlix\Discovery\DiscoveryServer is registered in no DI provider, its
     * `config/discovery.php` is loaded by nothing, and it advertises over SSDP
     * alongside the DLNA `SsdpAdvertiser` the daemon already starts
     * (`start.php:937`). Activating it here would risk an SSDP port conflict to
     * enable a subsystem with no configuration path — its one-time caller, the
     * private `startDiscoveryIfEnabled()`, was excised with `run()` (review
     * minor 5) and must not be resurrected as a side door.
     *
     * ## Concurrency
     *
     * Must be called from exactly ONE worker (the daemon uses a dedicated `count=1`
     * worker). Running it in every HTTP worker would multiply the backup and snapshot
     * writes by the worker count.
     *
     * @return void
     *
     * @since 1.6.0
     */
    public function startBackgroundTimers(): void
    {
        // Start newsletter timer if enabled
        $this->startNewsletterTimerIfEnabled();

        // Start backup timer if enabled
        $this->startBackupTimerIfEnabled();

        // Start the periodic storage-snapshot timer so the admin dashboard's
        // Storage card has data (nothing else writes stats_storage).
        $this->startStorageSnapshotTimer();

        // Start the transcode stale-job reaper so wedged encodes free their
        // concurrency slot promptly (default: checks every 45 s, kills jobs
        // older than 120 s or with no segment within 60 s). Only 'running' rows
        // are reaped; on-demand seek jobs are inserted as 'completed' precisely
        // so this cannot tear them down mid-playback.
        $this->startTranscodeReaperTimer();

        // Start the core (server application) update check — S74. Two arms: a
        // one-shot catch-up a few minutes after boot, plus the steady-state
        // daily poll. Registered LAST so a failure here cannot perturb the
        // timers above; it is guarded internally as well.
        $this->startCoreUpdateCheckTimer();

        // Drain the `maintenance_jobs` queue — S77. This fork is `count = 1`,
        // which is what makes "one maintenance job at a time" true; the HTTP
        // worker only ENQUEUES, because these tasks shell out to `du -sb` and
        // scan `media_items` whole.
        $this->startMaintenanceQueueTimer();

        // Sweep expired rows out of the two lifecycle-less stats tables (R19-10).
        // Hourly, batched, DB-clock cutoffs — registered with the other maintenance
        // timers so it shares their `count = 1` fork and never an HTTP worker.
        $this->startStatsRetentionSweepTimer();
    }

    /**
     * Seconds between stats retention sweeps (R19-10).
     *
     * An hour is deliberately coarser than the sweep's cost demands: the tables
     * take a few writes per event at most, so hourly batching keeps each DELETE
     * tiny while capping growth at ~1 sweep-worth of rows.
     */
    private const STATS_RETENTION_SWEEP_INTERVAL = 3600;

    /**
     * Arm the bounded stats retention sweeper (R19-10).
     *
     * `stats_library_changes` and `stats_user_activity` had NO lifecycle: every
     * library change and user activity row was kept forever. This timer calls
     * {@see \Phlix\Stats\StatsCollector::sweepRetention()} hourly, which drains
     * rows older than the fail-safe `config/stats.php` `retention_days` in
     * bounded batches.
     *
     * No immediate run at boot (unlike the storage snapshot's): a sweep is pure
     * maintenance with no reader waiting on it, and the first tick lands within
     * the hour.
     *
     * Fully guarded like every sibling: an uncaught throwable here would take
     * down the shared `count = 1` background-timers fork.
     *
     * @return void
     */
    private function startStatsRetentionSweepTimer(): void
    {
        $logger = \Phlix\Common\Logger\LoggerFactory::get(\Phlix\Common\Logger\LogChannels::APPLICATION);

        try {
            $db = $this->connectionPool->getPooledConnection('mysql');
            $collector = new \Phlix\Stats\StatsCollector($db);

            \Workerman\Timer::add(
                self::STATS_RETENTION_SWEEP_INTERVAL,
                static function () use ($collector, $logger): void {
                    try {
                        if (!$collector->isEnabled()) {
                            return; // Stats switched off — nothing to sweep.
                        }
                        $collector->sweepRetention();
                    } catch (\Throwable $e) {
                        $logger->error('Stats retention sweep failed; next tick resumes', [
                            'error' => $e->getMessage(),
                        ]);
                    }
                },
            );
        } catch (\Throwable $e) {
            $logger->error('Failed to start stats retention sweep timer', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Arm the maintenance-task queue drainer (S77 / updates.md #49).
     *
     * Two of the five admin maintenance tasks cannot run in an HTTP request:
     * `storage-snapshot` shells out to `du -sb` per vault bucket and
     * `dedupe-paths` scans `media_items` whole and then opens a transaction per
     * duplicate group. Both would stall every concurrent connection on the
     * worker that served the click, so the controller enqueues and
     * {@see \Phlix\Admin\Maintenance\MaintenanceQueueWorker} drains here.
     *
     * Fully guarded, like every sibling above: this runs inside the forked
     * `phlix-background-timers` process, where an uncaught throwable takes the
     * process down and systemd restarts it. Losing maintenance must never cost
     * the backup and snapshot timers that share the fork.
     *
     * @return void
     *
     * @since S77 (admin maintenance tasks)
     */
    private function startMaintenanceQueueTimer(): void
    {
        $logger = \Phlix\Common\Logger\LoggerFactory::get(\Phlix\Common\Logger\LogChannels::APPLICATION);

        try {
            /** @var \Phlix\Admin\Maintenance\MaintenanceQueueWorker|null $worker */
            $worker = $this->container?->get(\Phlix\Admin\Maintenance\MaintenanceQueueWorker::class);

            if (!$worker instanceof \Phlix\Admin\Maintenance\MaintenanceQueueWorker) {
                $logger->debug('MaintenanceQueueWorker not available; skipping queue timer');

                return;
            }

            $worker->start();
            $logger->debug('Maintenance queue timer started');
        } catch (\Throwable $e) {
            $logger->error('Failed to start maintenance queue timer', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Arm the core update-check worker (S74 / updates.md #48).
     *
     * Reads `config/updates.php` for the poll interval — the same absolute
     * `include` resolved via {@see self::resolveConfigDir()} that
     * {@see self::startBackupTimerIfEnabled()} uses — and hands it to
     * {@see \Phlix\Server\Updates\CoreUpdateCheckWorker::start()}, which arms
     * BOTH the boot catch-up and the steady-state poll. See that method for why
     * a bare `Timer::add(86400, …)` is not sufficient on a box that is deployed
     * to; it is the same defect that left `backups` empty on production.
     *
     * Fully guarded: this runs inside the forked `phlix-background-timers`
     * worker, where an uncaught throwable takes the process down. Losing the
     * update check must never cost availability.
     *
     * The `updates.check_enabled` toggle is deliberately NOT consulted here —
     * it is read as an EFFECTIVE value on every tick by
     * {@see \Phlix\Server\Updates\CoreUpdateCheckService::isCheckEnabled()}, so
     * an admin flipping it takes effect without a restart. Gating the ARMING on
     * it would silently require one.
     *
     * @return void
     *
     * @since S74 (core update check)
     */
    private function startCoreUpdateCheckTimer(): void
    {
        $logger = \Phlix\Common\Logger\LoggerFactory::get(\Phlix\Common\Logger\LogChannels::APPLICATION);

        try {
            $configDir = $this->resolveConfigDir();
            $updatesConfigFile = $configDir . '/updates.php';

            $pollSeconds = \Phlix\Server\Updates\CoreUpdateCheckWorker::DEFAULT_POLL_SECONDS;
            if (file_exists($updatesConfigFile)) {
                /** @var mixed $updatesConfig */
                $updatesConfig = include $updatesConfigFile;
                if (is_array($updatesConfig) && is_int($updatesConfig['poll_seconds'] ?? null)) {
                    /** @var int $configuredPoll */
                    $configuredPoll = $updatesConfig['poll_seconds'];
                    if ($configuredPoll > 0) {
                        $pollSeconds = $configuredPoll;
                    }
                }
            }

            /** @var \Phlix\Server\Updates\CoreUpdateCheckWorker|null $worker */
            $worker = $this->container?->get(\Phlix\Server\Updates\CoreUpdateCheckWorker::class);
            if ($worker === null) {
                $logger->debug('CoreUpdateCheckWorker not available; skipping update-check timer');

                return;
            }

            $worker->start($pollSeconds);
        } catch (\Throwable $e) {
            $logger->error('Failed to start core update check timer', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Delay (seconds) before the post-boot catch-up backup check.
     *
     * Long enough to stay off the boot path, short enough that any install which
     * stays up a few minutes performs the check. {@see self::registerBackupTimer()}
     * explains why a daily-only timer never fires on a box that gets deployed to.
     */
    private const BACKUP_INITIAL_CHECK_DELAY = 300;

    private function startBackupTimerIfEnabled(): void
    {
        $configDir = $this->resolveConfigDir();
        $backupConfigFile = $configDir . '/backup.php';

        if (!file_exists($backupConfigFile)) {
            return;
        }

        /** @var mixed $backupConfig */
        $backupConfig = include $backupConfigFile;
        if (!is_array($backupConfig)) {
            return;
        }

        if (empty($backupConfig['enabled'])) {
            return;
        }

        $intervalDaysRaw = $backupConfig['auto_backup_interval_days'] ?? 7;
        $intervalDays = is_int($intervalDaysRaw)
            ? $intervalDaysRaw
            : (is_string($intervalDaysRaw) && is_numeric($intervalDaysRaw) ? (int) $intervalDaysRaw : 0);

        if ($intervalDays <= 0) {
            return;
        }

        try {
            $db = $this->connectionPool->getPooledConnection('mysql');
            $backupManager = new \Phlix\Admin\BackupManager(
                $db,
                \Phlix\Common\Logger\LoggerFactory::get(\Phlix\Common\Logger\LogChannels::APPLICATION)
            );

            $this->registerBackupTimer($backupManager, $intervalDays);
        } catch (\Throwable $e) {
            $logger = \Phlix\Common\Logger\LoggerFactory::get(\Phlix\Common\Logger\LogChannels::APPLICATION);
            $logger->error('Failed to start backup timer', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Register the backup timer with Workerman.
     *
     * The check closure's WHOLE body runs under one try/catch: a failure of
     * the schedule query (a dropped or errored DB connection at decision time)
     * is logged and swallowed so it can never escape the timer callback and
     * take the worker down — the same rule the sibling storage-snapshot timer
     * obeys (see {@see self::recordStorageSnapshots()}).
     *
     * @param \Phlix\Admin\BackupManager $backupManager Backup manager instance
     * @param int $intervalDays Backup interval in days
     *
     * @return void
     */
    private function registerBackupTimer(\Phlix\Admin\BackupManager $backupManager, int $intervalDays): void
    {
        $logger = \Phlix\Common\Logger\LoggerFactory::get(\Phlix\Common\Logger\LogChannels::APPLICATION);

        $check = function () use ($backupManager, $intervalDays, $logger): void {
            try {
                $nextBackup = $backupManager->getNextScheduledBackup();

                if ($nextBackup === null) {
                    return;
                }

                $now = time();

                // If we're past the scheduled time, create a backup
                if ($now >= $nextBackup) {
                    $logger->info('Scheduled backup timer triggered', [
                        'interval_days' => $intervalDays,
                    ]);

                    try {
                        $result = $backupManager->createBackup('auto');
                        $logger->info('Scheduled backup created', [
                            'backup_id' => $result['backup_id'],
                            'size_bytes' => $result['size_bytes'],
                        ]);
                    } catch (\Throwable $e) {
                        $logger->error('Scheduled backup failed', [
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            } catch (\Throwable $e) {
                $logger->error('Backup check failed', [
                    'error' => $e->getMessage(),
                ]);
            }
        };

        // Catch-up check shortly after boot.
        //
        // This is NOT belt-and-braces — without it the feature does not work on a
        // box that is deployed to. A bare Timer::add(86400) fires only after 24h of
        // UNINTERRUPTED uptime, and every restart or reload resets that countdown
        // to zero, so an install that restarts even once a day never backs up. That
        // is what production looked like: the timer had been armed since the
        // 2026-07-20 deploy, the worker was alive and its sibling storage-snapshot
        // timer was writing rows, and `backups` was still empty.
        //
        // Deciding at boot is safe because the decision is idempotent: $check
        // consults getNextScheduledBackup(), which returns last_backup + interval,
        // so restart churn cannot produce more than one backup per interval. The
        // delay only keeps the archive off the boot path — it is not a correctness
        // guard. One-shot: Workerman's Timer::add repeats unless passed [], false.
        \Workerman\Timer::add(self::BACKUP_INITIAL_CHECK_DELAY, $check, [], false);

        // Steady-state daily check thereafter.
        \Workerman\Timer::add(86400, $check);
    }

    /**
     * Interval (seconds) between automatic storage snapshots.
     *
     * Storage totals change slowly (only as the library grows), so a 6-hour
     * cadence keeps the dashboard's Storage card fresh without churn.
     */
    private const STORAGE_SNAPSHOT_INTERVAL = 21600;

    /**
     * Start the periodic storage-snapshot timer.
     *
     * The admin dashboard's Storage card reads the latest row per media type
     * from `stats_storage`; nothing else populates that table, so without this
     * timer the card is permanently empty. Records one snapshot immediately at
     * worker start and then every {@see self::STORAGE_SNAPSHOT_INTERVAL} seconds.
     *
     * @return void
     *
     * @since 1.8
     */
    private function startStorageSnapshotTimer(): void
    {
        $logger = \Phlix\Common\Logger\LoggerFactory::get(\Phlix\Common\Logger\LogChannels::APPLICATION);

        try {
            $db = $this->connectionPool->getPooledConnection('mysql');
            $collector = new \Phlix\Stats\StatsCollector($db);

            // Initial snapshot so the dashboard has data without waiting a cycle.
            $this->recordStorageSnapshots($collector, $db, $logger);

            \Workerman\Timer::add(
                self::STORAGE_SNAPSHOT_INTERVAL,
                function () use ($collector, $db, $logger): void {
                    $this->recordStorageSnapshots($collector, $db, $logger);
                },
            );
        } catch (\Throwable $e) {
            $logger->error('Failed to start storage-snapshot timer', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Starts the periodic transcode stale-job reaper.
     *
     * Marks 'running' jobs as 'failed' when they exceed the stale age threshold
     * or fail to produce a segment within the startup window. Prevents ghost
     * rows from permanently occupying concurrency slots after a worker restart
     * or a wedged FFmpeg process.
     *
     * @return void
     *
     * @since 0.26.0
     */
    private function startTranscodeReaperTimer(): void
    {
        $logger = \Phlix\Common\Logger\LoggerFactory::get(\Phlix\Common\Logger\LogChannels::MEDIA);

        try {
            /** @var \Phlix\Media\Transcoding\TranscodeManager $transcodeManager */
            $transcodeManager = $this->container?->get(\Phlix\Media\Transcoding\TranscodeManager::class);

            if ($transcodeManager === null) {
                $logger->debug('TranscodeManager not available; skipping reaper timer');

                return;
            }

            $transcodeManager->startReaperTimer();
            $logger->debug('Transcode reaper timer started');
        } catch (\Throwable $e) {
            $logger->error('Failed to start transcode reaper timer', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Records one storage snapshot per bucket for the periodic daemon timer.
     *
     * The collection itself (vault scan + DB counts + `media_items.type` fold)
     * lives in {@see \Phlix\Stats\StorageSnapshotHelper::collectBuckets()} so
     * the daemon and the PHP-FPM bootstrap path cannot drift apart — they
     * previously carried byte-identical copies of the type map, and both were
     * missing the same four ENUM members.
     *
     * Failures are logged and swallowed so a snapshot run can never take down the worker.
     *
     * The whole run is written through ONE
     * {@see \Phlix\Stats\StatsCollector::recordStorageSnapshots()} call so a bucket
     * can only ever get a single row per run — the dashboard summary SUMS rows that
     * share a `recorded_at` second, so several rows for one bucket would inflate it
     * (S102 review r1, MED-2).
     *
     * The `$collector` is deliberately the SAME instance across the initial run and
     * every timer tick ({@see startStorageSnapshotTimer()}). That is safe because a
     * run's shared `recorded_at` stamp
     * ({@see \Phlix\Stats\StatsCollector::snapshotRunSecond()}) expires after
     * seconds, while ticks are {@see self::STORAGE_SNAPSHOT_INTERVAL} (6 h) apart —
     * so every tick is its own generation, as the reader requires.
     *
     * It is also deliberately CONSTRUCTED there (`new StatsCollector($db)`) rather than
     * resolved from the container: php-di hands out ONE `StatsCollector` per container,
     * so a `$container->get(StatsCollector::class)` shared by two coroutines would merge
     * their runs into a single `recorded_at` generation, which the dashboard reader then
     * SUMS (measured 2× — S102 review r3, LOW-1a). Anything that moves this collection
     * off the timer and into a task must keep building its own collector.
     *
     * @param \Phlix\Stats\StatsCollector $collector Collector to write through.
     * @param \Workerman\MySQL\Connection $db        Live MySQL connection.
     * @param \Phlix\Common\Logger\StructuredLogger $logger Application logger.
     *
     * @return void
     */
    private function recordStorageSnapshots(
        \Phlix\Stats\StatsCollector $collector,
        \Workerman\MySQL\Connection $db,
        \Phlix\Common\Logger\StructuredLogger $logger
    ): void {
        try {
            $buckets = \Phlix\Stats\StorageSnapshotHelper::collectBuckets($db);

            $collector->recordStorageSnapshots($buckets);

            $context = [];
            foreach ($buckets as $mediaType => $totals) {
                $context[$mediaType] = $totals['count'];
                $context[$mediaType . '_bytes'] = $totals['bytes'];
            }
            $logger->info('Storage snapshot recorded', $context);
        } catch (\Throwable $e) {
            $logger->error('Failed to record storage snapshot', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Returns a HubJwksController instance from the container.
     *
     * @return HubJwksController The controller instance.
     */
    private function getHubJwksController(): HubJwksController
    {
        if ($this->container === null) {
            return new HubJwksController(
                new HubClient(
                    new \Phlix\Hub\Ed25519KeyManager(\Phlix\Hub\Ed25519KeyManager::resolveKeyPath(null, 'config')),
                    new \Phlix\Hub\HttpClient('https://hub.example.com'),
                    LoggerFactory::get('hub'),
                    'config',
                ),
            );
        }

        /** @var HubJwksController */
        $controller = $this->container->get(HubJwksController::class);
        return $controller;
    }

    /**
     * Returns an AuthController instance from the container.
     *
     * Falls back to a hand-wired instance only when no PSR-11 container is
     * present (legacy test helpers); production always resolves through DI.
     *
     * @return \Phlix\Server\Http\Controllers\AuthController The controller instance.
     */
    private function getAuthController(): \Phlix\Server\Http\Controllers\AuthController
    {
        if ($this->container === null) {
            $db = new \Phlix\Common\Database\PhlixMySQLConnection(
                '127.0.0.1',
                3306,
                'phlix',
                'root',
                'password'
            );
            $userRepo = new \Phlix\Auth\UserRepository($db);
            $auditLogger = new \Phlix\Common\Logger\AuditLogger(
                LoggerFactory::get('audit')
            );
            $authManager = new \Phlix\Auth\AuthManager(
                $userRepo,
                new \Phlix\Auth\JwtHandler('fallback-secret-for-tests'),
                $auditLogger
            );
            return new \Phlix\Server\Http\Controllers\AuthController($authManager);
        }

        /** @var \Phlix\Server\Http\Controllers\AuthController */
        $controller = $this->container->get(\Phlix\Server\Http\Controllers\AuthController::class);
        return $controller;
    }

    /**
     * Returns the S518 quick-connect + telemetry controller.
     *
     * Container path first (DI binds the shared pooled Connection so the
     * pairing store rides `oauth_state_store` and the heartbeat landing
     * `client_heartbeats` — both multi-worker-safe — plus the four per-surface
     * limiters, see AuthServicesProvider). The no-container fallback mirrors
     * {@see self::getAuthController()}'s degraded venue: it builds the stores
     * on the venue's localhost connection so the endpoints FUNCTION in that
     * test harness, but WITHOUT limiters (the null-limiter no-op contract) —
     * never in a real deployment, which always has the container.
     */
    private function getQuickConnectController(): \Phlix\Server\Http\Controllers\Auth\QuickConnectController
    {
        if ($this->container === null) {
            $db = new \Phlix\Common\Database\PhlixMySQLConnection(
                '127.0.0.1',
                3306,
                'phlix',
                'root',
                'password'
            );
            $userRepo = new \Phlix\Auth\UserRepository($db);
            $auditLogger = new \Phlix\Common\Logger\AuditLogger(
                LoggerFactory::get('audit')
            );
            $authManager = new \Phlix\Auth\AuthManager(
                $userRepo,
                new \Phlix\Auth\JwtHandler('fallback-secret-for-tests'),
                $auditLogger
            );
            return new \Phlix\Server\Http\Controllers\Auth\QuickConnectController(
                $authManager,
                null,
                null,
                null,
                null,
                null,
                null,
                $db
            );
        }

        /** @var \Phlix\Server\Http\Controllers\Auth\QuickConnectController */
        $controller = $this->container->get(\Phlix\Server\Http\Controllers\Auth\QuickConnectController::class);
        return $controller;
    }

    /**
     * Returns the S-server-once-33 password-reset redemption controller.
     *
     * Container path first (DI binds the shared UserRepository and the
     * AuthManager whose password policy is the SSOT for minimum length). The
     * no-container fallback mirrors {@see self::getAuthController()}'s degraded
     * venue — never used in a real deployment, which always has the container.
     */
    private function getPasswordResetController(): \Phlix\Server\Http\Controllers\Auth\PasswordResetController
    {
        if ($this->container === null) {
            $db = new \Phlix\Common\Database\PhlixMySQLConnection(
                '127.0.0.1',
                3306,
                'phlix',
                'root',
                'password'
            );
            $userRepo = new \Phlix\Auth\UserRepository($db);
            $auditLogger = new \Phlix\Common\Logger\AuditLogger(
                LoggerFactory::get('audit')
            );
            $authManager = new \Phlix\Auth\AuthManager(
                $userRepo,
                new \Phlix\Auth\JwtHandler('fallback-secret-for-tests'),
                $auditLogger
            );
            return new \Phlix\Server\Http\Controllers\Auth\PasswordResetController($userRepo, $authManager);
        }

        /** @var \Phlix\Server\Http\Controllers\Auth\PasswordResetController */
        $controller = $this->container->get(\Phlix\Server\Http\Controllers\Auth\PasswordResetController::class);
        return $controller;
    }

    /**
     * Returns a HubTokenController instance from the container.
     *
     * @return \Phlix\Server\Http\Controllers\HubTokenController The controller instance.
     */
    private function getHubTokenController(): \Phlix\Server\Http\Controllers\HubTokenController
    {
        if ($this->container === null) {
            // SRV-M18 RW2 (review server__pm round-2 Major): the hold guard
            // keys the RESOLVED local identity, so even the legacy
            // no-container helper needs the link resolver — same
            // dummy-connection shape, and the identities repository shares
            // the ONE connection the repo gets (two connections to the same
            // dummy DSN would not be the same session).
            $connection = new \Phlix\Common\Database\PhlixMySQLConnection(
                '127.0.0.1',
                3306,
                'phlix',
                'root',
                'password'
            );
            return new \Phlix\Server\Http\Controllers\HubTokenController(
                new \Phlix\Hub\HubJwtValidator(
                    'https://hub.example.com/.well-known/jwks.json',
                    new \Phlix\Hub\HttpClientFactory(),
                    new \Psr\Log\NullLogger(),
                    'test-server-id',
                ),
                new \Phlix\Auth\JwtHandler('fallback-secret-for-tests'),
                // SRV-M18 rework: the mint consults the account-hold flag, so
                // even the legacy no-container helper needs the repo.
                new \Phlix\Auth\UserRepository($connection),
                new \Phlix\Hub\RelayIdentityResolver(
                    new \Phlix\Auth\UserIdentityRepository($connection)
                ),
            );
        }

        /** @var \Phlix\Server\Http\Controllers\HubTokenController */
        $controller = $this->container->get(\Phlix\Server\Http\Controllers\HubTokenController::class);
        return $controller;
    }

    /**
     * Loads DLNA Content Directory Service (CDS) HTTP routes.
     *
     * Registers endpoints for:
     * - GET /description.xml - Device description XML
     * - POST /cds/control - CDS SOAP control endpoint
     * - GET /scpd/{service}.xml - SCPD XML for services
     *
     * @return void
     *
     * @since 0.12.0
     */
    private function loadCdsRoutes(): void
    {
        if ($this->container === null) {
            return;
        }

        // `dlna.cds_enabled` — OFF by default, and deliberately so: DLNA/UPnP
        // has no authentication, so serving these endpoints lets ANY device on
        // the local network browse and stream the whole library without logging
        // in. Read per worker start, so it applies on a graceful reload.
        // {@see config/dlna.php} for the full warning.
        if ((\Phlix\Config\EffectiveConfig::file('dlna')['cds_enabled'] ?? false) !== true) {
            return;
        }

        try {
            $cdsServer = $this->container->get(\Phlix\Dlna\CdsServer::class);
            if (!$cdsServer instanceof \Phlix\Dlna\CdsServer) {
                return;
            }

            // DLNA/UPnP carries no credentials, so the ONLY thing gating these
            // browse endpoints is the inbound IP allowlist. Wrap the whole group
            // with it, mirroring exactly how loadStreamingRoutes() wraps its
            // group with SignedUrlMiddleware — attaching it to the GROUP (not
            // checking here) makes it re-evaluated PER REQUEST (class (a) LIVE);
            // this Application is built once per worker, so a check at load time
            // would only apply after a reload.
            $allowlistMiddleware = new \Phlix\Server\Http\Middleware\DlnaAllowlistMiddleware(
                $this->optionalSettingsRepository(),
            );

            // Narrow $this->container to non-null for the closure (the null case
            // returned at the top of this method).
            $container = $this->container;

            $this->router->group('', function (Router $r) use ($cdsServer, $container): void {
                // Device description endpoint (legacy path)
                $deviceDescController = new \Phlix\Server\Http\Controllers\Dlna\DeviceDescriptionController($cdsServer);
                $r->get('/description.xml', [$deviceDescController, 'handle']);

                // P10-S1: DLNA routes with /dlna/ prefix
                $r->get(\Phlix\Dlna\DlnaRoutes::DESCRIPTION, [$deviceDescController, 'handle']);

                // SCPD XML endpoints - route pattern matches /scpd/{service}.xml
                $r->get('/scpd/{service}.xml', function (
                    \Phlix\Server\Http\Request $request,
                    array $params
                ) use ($cdsServer): \Phlix\Server\Http\Response {
                    $serviceRaw = $params['service'] ?? '';
                    $service = is_string($serviceRaw) ? $serviceRaw : '';
                    $scpdXml = $cdsServer->getScpdXml($service);

                    if ($scpdXml === null) {
                        return (new \Phlix\Server\Http\Response())->status(404)->text('Service not found');
                    }

                    return (new \Phlix\Server\Http\Response())
                        ->header('Content-Type', 'application/xml; charset=utf-8')
                        ->header('Cache-Control', 'no-cache, must-revalidate')
                        ->text($scpdXml);
                });

                // P10-S1: DLNA ContentDirectory SOAP endpoint
                // Try to get ContentDirectory from container for the SOAP controller
                try {
                    if ($container->has(\Phlix\Dlna\ContentDirectory::class)) {
                        $contentDirectory = $container->get(\Phlix\Dlna\ContentDirectory::class);
                        if ($contentDirectory instanceof \Phlix\Dlna\ContentDirectory) {
                            $cdsController = new \Phlix\Server\Http\Controllers\Dlna\DlnaContentDirectoryController(
                                $contentDirectory
                            );
                            $r->post(
                                \Phlix\Dlna\DlnaRoutes::CONTENT_DIRECTORY_CONTROL,
                                [$cdsController, 'handle'],
                            );
                        }
                    }
                } catch (\Throwable $e) {
                    // ContentDirectory not available - skip SOAP route
                }

                // CDS control endpoint (legacy path)
                $cdsControlController = new \Phlix\Server\Http\Controllers\Dlna\CdsControlController($cdsServer);
                $r->post(\Phlix\Dlna\DlnaRoutes::CDS_CONTROL, [$cdsControlController, 'handle']);

                // S52: the media byte stream a renderer actually plays.
                //
                // MUST live inside THIS group. A DLNA renderer cannot present a
                // Bearer token or a signed URL, so the route carries no auth —
                // which makes the group's DlnaAllowlistMiddleware the only gate
                // it has. Serving it from HttpHandler instead (as
                // /media/{id}/stream is, before the router runs) would give it
                // ZERO allowlist enforcement: an unauthenticated whole-library
                // read for anything that can reach the port. Registering it here
                // also means the `dlna.cds_enabled` guard above keeps the route
                // from existing at all while DLNA is off.
                //
                // HEAD is registered explicitly alongside GET: renderers HEAD
                // before opening a resource, and Router::dispatch()'s GET→HEAD
                // fallback suppresses the file-backed body (so it would report
                // Content-Length: 0).
                try {
                    $streamItems = $container->get(\Phlix\Media\Library\ItemRepository::class);
                    $streamJail = $container->get(\Phlix\Media\Library\LibraryRootJail::class);
                    if (
                        $streamItems instanceof \Phlix\Media\Library\ItemRepository
                        && $streamJail instanceof \Phlix\Media\Library\LibraryRootJail
                    ) {
                        $streamController = new \Phlix\Server\Http\Controllers\Dlna\DlnaStreamController(
                            $streamItems,
                            $streamJail,
                            \Phlix\Common\Logger\LoggerFactory::get(\Phlix\Common\Logger\LogChannels::DLNA),
                        );
                        $r->match(
                            ['GET', 'HEAD'],
                            \Phlix\Dlna\DlnaRoutes::STREAM_PATTERN,
                            [$streamController, 'handle'],
                        );
                    }
                } catch (\Throwable $streamError) {
                    // Browse still works without it; say so instead of leaving an
                    // operator to wonder why every <res> URL 404s.
                    //
                    // The log call is itself guarded: it runs INSIDE a
                    // Router::group() closure, and a throw escaping from here
                    // would abandon the group. Router::group() now restores its
                    // prefix/middleware in a `finally`, so the allowlist can no
                    // longer leak onto the ~15 loaders that follow — this catch is
                    // the second half of that belt-and-braces pair, keeping a
                    // logging failure from taking down route registration at all.
                    try {
                        \Phlix\Common\Logger\LoggerFactory::get(\Phlix\Common\Logger\LogChannels::DLNA)->error(
                            'DLNA stream route not registered; renderers will be unable to play any item',
                            ['error' => $streamError->getMessage(), 'exception' => $streamError::class],
                        );
                    } catch (\Throwable) {
                        // Nowhere left to report to.
                    }
                }
            }, [$allowlistMiddleware]);
        } catch (\Throwable $e) {
            // LOG, do not swallow. This bare catch previously said only
            // "CDS not configured - silent ignore", and it hid a permanent
            // DI failure for months: DlnaServer had no registration, so every
            // resolution threw and NO DLNA route was ever registered, on any
            // install, while the SSDP advertiser kept telling the network the
            // server was browsable. An admin who has explicitly switched
            // `dlna.cds_enabled` ON must be told when it does not come up.
            \Phlix\Common\Logger\LoggerFactory::get(\Phlix\Common\Logger\LogChannels::DLNA)->error(
                'DLNA ContentDirectory is enabled but failed to start; browse endpoints are NOT registered',
                ['error' => $e->getMessage(), 'exception' => $e::class],
            );
        }
    }

    /**
     * Loads DLNA renderer control API routes.
     *
     * Registers endpoints for:
     * - GET /api/v1/dlna/renderers — list discovered renderers
     * - POST /api/v1/dlna/renderers/{id}/play — start "play to" session
     * - POST /api/v1/dlna/renderers/{id}/pause — pause playback
     * - POST /api/v1/dlna/renderers/{id}/stop — stop playback
     * - POST /api/v1/dlna/renderers/{id}/seek — seek to position
     * - GET /api/v1/dlna/renderers/{id}/status — get renderer state
     *
     * @return void
     *
     * @since 0.12.0
     */
    private function loadDlnaRendererRoutes(): void
    {
        if ($this->container === null) {
            return;
        }

        try {
            $playToManager = $this->container->get(\Phlix\Dlna\PlayToManager::class);
            if (!$playToManager instanceof \Phlix\Dlna\PlayToManager) {
                return;
            }
            $controller = new \Phlix\Server\Http\Controllers\Dlna\RendererListController($playToManager);
            $authMiddleware = new \Phlix\Server\Http\Middleware\AuthMiddleware();

            // All DLNA renderer routes require authentication
            $this->router->group('', function (Router $r) use ($controller): void {
                // List renderers
                $r->get('/api/v1/dlna/renderers', [$controller, 'listRenderers']);

                // Get renderer status
                $r->get('/api/v1/dlna/renderers/{id}/status', [$controller, 'getStatus']);

                // Start play-to session
                $r->post('/api/v1/dlna/renderers/{id}/play', [$controller, 'playTo']);

                // Pause playback
                $r->post('/api/v1/dlna/renderers/{id}/pause', [$controller, 'pause']);

                // Stop playback
                $r->post('/api/v1/dlna/renderers/{id}/stop', [$controller, 'stop']);

                // Seek to position
                $r->post('/api/v1/dlna/renderers/{id}/seek', [$controller, 'seek']);
            }, [$authMiddleware]);
        } catch (\Throwable $e) {
            // PlayToManager not configured - silent ignore
        }
    }

    /**
     * Loads Chromecast API routes.
     *
     * Registers endpoints for:
     * - GET /api/v1/cast/devices — list discovered Chromecast devices
     * - POST /api/v1/cast/devices/{id}/cast — start casting
     * - POST /api/v1/cast/devices/{id}/play — resume playback
     * - POST /api/v1/cast/devices/{id}/pause — pause playback
     * - POST /api/v1/cast/devices/{id}/stop — stop casting
     * - POST /api/v1/cast/devices/{id}/seek — seek to position
     * - GET /api/v1/cast/devices/{id}/status — get session status
     *
     * @return void
     *
     * @since 0.12.0
     */
    private function loadChromecastRoutes(): void
    {
        if ($this->container === null) {
            return;
        }

        try {
            $castManager = $this->container->get(\Phlix\Chromecast\CastManager::class);
            if (!$castManager instanceof \Phlix\Chromecast\CastManager) {
                return;
            }
            $controller = new \Phlix\Server\Http\Controllers\Chromecast\ChromecastController($castManager);
            $authMiddleware = new \Phlix\Server\Http\Middleware\AuthMiddleware();
            // Backs `casting.chromecast.enabled`. Appended to the group rather
            // than checked here, so it is re-evaluated PER REQUEST (class (a)
            // LIVE) — this Application is built once per worker, so a check at
            // this point would only apply after a reload.
            $castingMiddleware = new \Phlix\Server\Http\Middleware\CastingEnabledMiddleware(
                'chromecast',
                $this->optionalSettingsRepository(),
            );

            // All Chromecast routes require authentication
            $this->router->group('', function (Router $r) use ($controller): void {
                // List discovered devices
                $r->get('/api/v1/cast/devices', [$controller, 'listDevices']);

                // Start casting
                $r->post('/api/v1/cast/devices/{id}/cast', [$controller, 'cast']);

                // Playback controls
                $r->post('/api/v1/cast/devices/{id}/play', [$controller, 'play']);
                $r->post('/api/v1/cast/devices/{id}/pause', [$controller, 'pause']);
                $r->post('/api/v1/cast/devices/{id}/stop', [$controller, 'stop']);
                $r->post('/api/v1/cast/devices/{id}/seek', [$controller, 'seek']);

                // Get session status
                $r->get('/api/v1/cast/devices/{id}/status', [$controller, 'getStatus']);
            }, [$authMiddleware, $castingMiddleware]);
        } catch (\Throwable $e) {
            // CastManager not configured - silent ignore
        }
    }

    /**
     * Loads Roku API routes.
     *
     * Registers endpoints for:
     * - GET /api/v1/roku/devices — list discovered Roku devices
     * - POST /api/v1/roku/devices/{id}/send — send media to Roku
     * - POST /api/v1/roku/devices/{id}/launch/{channelId} — launch a channel
     * - POST /api/v1/roku/devices/{id}/key/{keyName} — send keypress
     * - GET /api/v1/roku/devices/{id}/status — get session status
     *
     * @return void
     *
     * @since 0.12.0
     */
    private function loadRokuRoutes(): void
    {
        if ($this->container === null) {
            return;
        }

        try {
            $rokuManager = $this->container->get(\Phlix\Roku\RokuManager::class);
            if (!$rokuManager instanceof \Phlix\Roku\RokuManager) {
                return;
            }
            $controller = new \Phlix\Server\Http\Controllers\Roku\RokuController($rokuManager);
            $authMiddleware = new \Phlix\Server\Http\Middleware\AuthMiddleware();
            // Backs `casting.roku.enabled`. See loadChromecastRoutes() for why
            // this is group middleware rather than a check here.
            $castingMiddleware = new \Phlix\Server\Http\Middleware\CastingEnabledMiddleware(
                'roku',
                $this->optionalSettingsRepository(),
            );

            // All Roku routes require authentication
            $this->router->group('', function (Router $r) use ($controller): void {
                // List discovered devices
                $r->get('/api/v1/roku/devices', [$controller, 'listDevices']);

                // Send media to device
                $r->post('/api/v1/roku/devices/{id}/send', [$controller, 'sendMedia']);

                // Launch channel
                $r->post('/api/v1/roku/devices/{id}/launch/{channelId}', [$controller, 'launchChannel']);

                // Send keypress
                $r->post('/api/v1/roku/devices/{id}/key/{keyName}', [$controller, 'sendKey']);

                // Get session status
                $r->get('/api/v1/roku/devices/{id}/status', [$controller, 'getStatus']);
            }, [$authMiddleware, $castingMiddleware]);
        } catch (\Throwable $e) {
            // RokuManager not configured - silent ignore
        }
    }

    /**
     * Loads AirPlay 2 API routes.
     *
     * Registers endpoints for:
     * - GET /api/v1/airplay/devices — list discovered AirPlay devices
     * - POST /api/v1/airplay/devices/{id}/stream — start streaming
     * - POST /api/v1/airplay/devices/{id}/pause — pause playback
     * - POST /api/v1/airplay/devices/{id}/resume — resume playback
     * - POST /api/v1/airplay/devices/{id}/stop — stop playback
     * - GET /api/v1/airplay/devices/{id}/status — get session status
     *
     * @return void
     *
     * @since 0.12.0
     */
    private function loadAirPlayRoutes(): void
    {
        if ($this->container === null) {
            return;
        }

        try {
            $airPlayManager = $this->container->get(\Phlix\AirPlay\AirPlayManager::class);
            if (!$airPlayManager instanceof \Phlix\AirPlay\AirPlayManager) {
                return;
            }
            $controller = new \Phlix\Server\Http\Controllers\AirPlay\AirPlayController($airPlayManager);
            $authMiddleware = new \Phlix\Server\Http\Middleware\AuthMiddleware();
            // Backs `casting.airplay.enabled`. See loadChromecastRoutes() for
            // why this is group middleware rather than a check here.
            $castingMiddleware = new \Phlix\Server\Http\Middleware\CastingEnabledMiddleware(
                'airplay',
                $this->optionalSettingsRepository(),
            );

            // All AirPlay routes require authentication
            $this->router->group('', function (Router $r) use ($controller): void {
                // List discovered devices
                $r->get('/api/v1/airplay/devices', [$controller, 'listDevices']);

                // Start streaming
                $r->post('/api/v1/airplay/devices/{id}/stream', [$controller, 'stream']);

                // Playback controls
                $r->post('/api/v1/airplay/devices/{id}/pause', [$controller, 'pause']);
                $r->post('/api/v1/airplay/devices/{id}/resume', [$controller, 'resume']);
                $r->post('/api/v1/airplay/devices/{id}/stop', [$controller, 'stop']);

                // Get session status
                $r->get('/api/v1/airplay/devices/{id}/status', [$controller, 'getStatus']);
            }, [$authMiddleware, $castingMiddleware]);
        } catch (\Throwable $e) {
            // AirPlayManager not configured - silent ignore
        }
    }

    /**
     * Returns a WebAuthnController instance.
     *
     * @return \Phlix\Server\Http\Controllers\WebAuthnController The controller instance.
     */
    private function getWebAuthnController(): \Phlix\Server\Http\Controllers\WebAuthnController
    {
        if ($this->container === null) {
            $db = new \Phlix\Common\Database\PhlixMySQLConnection(
                '127.0.0.1',
                3306,
                'phlix',
                'root',
                'password'
            );
            $userRepo = new \Phlix\Auth\UserRepository($db);
            $credentialRepo = new \Phlix\Auth\WebAuthn\WebAuthnCredentialRepository($db);
            $settings = new \Phlix\Auth\WebAuthn\WebAuthnSettings(
                rpId: 'localhost',
                rpName: 'Phlix Media Server',
                rpOrigin: 'http://localhost:8080'
            );
            $webauthnManager = new \Phlix\Auth\WebAuthn\WebAuthnManager(
                $userRepo,
                $db,
                $credentialRepo,
                $settings
            );
            $auditLogger = new \Phlix\Common\Logger\AuditLogger(
                LoggerFactory::get('audit')
            );
            $authManager = new \Phlix\Auth\AuthManager(
                $userRepo,
                new \Phlix\Auth\JwtHandler('test-secret'),
                $auditLogger
            );
            return new \Phlix\Server\Http\Controllers\WebAuthnController($webauthnManager, $authManager);
        }

        /** @var \Phlix\Server\Http\Controllers\WebAuthnController */
        $controller = $this->container->get(\Phlix\Server\Http\Controllers\WebAuthnController::class);
        return $controller;
    }

    /**
     * Returns a MediaItemController instance.
     *
     * @return \Phlix\Server\Http\Controllers\MediaItemController The controller instance.
     */
    private function getMediaItemController(): \Phlix\Server\Http\Controllers\MediaItemController
    {
        if ($this->container === null) {
            $db = new \Phlix\Common\Database\PhlixMySQLConnection(
                '127.0.0.1',
                3306,
                'phlix',
                'root',
                'password'
            );
            $itemRepository = new \Phlix\Media\Library\ItemRepository($db);
            $markerCandidateRepository = new \Phlix\Media\Markers\Detection\MarkerCandidateRepository($itemRepository);
            $markerService = new \Phlix\Media\Markers\MarkerService($itemRepository, $markerCandidateRepository);
            $gaplessManager = new \Phlix\Media\Playback\GaplessPlaybackManager(null);
            $trickplayController = $this->getTrickplayController();
            $chapterMarkerService = new \Phlix\Media\MarkerService($db);
            return new \Phlix\Server\Http\Controllers\MediaItemController(
                $itemRepository,
                $markerService,
                $gaplessManager,
                $trickplayController,
                $chapterMarkerService
            );
        }

        /** @var \Phlix\Media\Library\ItemRepository */
        $itemRepository = $this->container->get(\Phlix\Media\Library\ItemRepository::class);
        $markerCandidateRepository = new \Phlix\Media\Markers\Detection\MarkerCandidateRepository($itemRepository);
        $markerService = new \Phlix\Media\Markers\MarkerService($itemRepository, $markerCandidateRepository);
        /** @var \Phlix\Media\Playback\GaplessPlaybackManager */
        $gaplessManager = $this->container->get(\Phlix\Media\Playback\GaplessPlaybackManager::class);
        $trickplayController = $this->getTrickplayController();
        $db = $this->createDatabaseConnection();
        $chapterMarkerService = new \Phlix\Media\MarkerService($db);
        $ratingGate = null;
        try {
            /** @var \Phlix\Media\Library\RatingGate $ratingGate */
            $ratingGate = $this->container->get(\Phlix\Media\Library\RatingGate::class);
        } catch (\Throwable $e) {
            // S-server-once-23: PHP-DI caches built entries, so a caught-and-nulled
            // gate here would bake UN-GATED item routes into the worker for its whole
            // lifetime — the fail-open this step exists to kill. The arm now splits
            // by exception type, DegradedBuild's absent-vs-unbuildable law: never
            // wired (NotFoundExceptionInterface) keeps the documented ungated no-op
            // (null — absence is a choice, not a fault); anything else means the gate
            // COULD answer and cannot, so a fresh private gate is rebuilt from its
            // hard dependencies (rebuildParentalGate) and the substitution is
            // warned AND audited. Only when even the rebuild is impossible does a
            // null gate remain — and then it is audited, never silent. Boot is
            // preserved in every arm (the committed R18-01 law pins boot-survives-
            // broken-gate); the request-time fast path in PreRouterFastPaths still
            // hard-denies, so the highest-exposure byte path fails closed outright.
            \Phlix\Common\Container\DegradedBuild::warnUnlessAbsent(
                $this->container,
                \Phlix\Common\Logger\LogChannels::MEDIA,
                'media: parental RatingGate cannot be built; item routes use the rebuilt fallback gate',
                $e
            );
            if ($e instanceof \Psr\Container\NotFoundExceptionInterface) {
                $ratingGate = null;
            } else {
                $ratingGate = self::rebuildParentalGate($this->container, $itemRepository);
                if ($ratingGate === null) {
                    self::auditParentalGateDegraded($this->container, 'media-item-routes', 'serve_ungated');
                } else {
                    self::auditParentalGateDegraded($this->container, 'media-item-routes', 'rebuild_fallback_gate');
                }
            }
        }
        // S97: shuffle needs the `music_*` read path to turn an album/artist id
        // into playable TRACK ids — `media_items.parent_id` is never written for
        // music, so findByParent() cannot. Optional: a null instance keeps the
        // pre-S97 404 rather than returning unplayable container ids.
        $musicLibrary = null;
        try {
            /** @var \Phlix\Media\Music\MusicLibraryService $musicLibrary */
            $musicLibrary = $this->container->get(\Phlix\Media\Music\MusicLibraryService::class);
        } catch (\Throwable $e) {
            LoggerFactory::get(LogChannels::MEDIA)->error(
                'media: MusicLibraryService unavailable; shuffle stays 404: ' . $e->getMessage(),
            );
            $musicLibrary = null;
        }
        return new \Phlix\Server\Http\Controllers\MediaItemController(
            $itemRepository,
            $markerService,
            $gaplessManager,
            $trickplayController,
            $chapterMarkerService,
            $ratingGate,
            $musicLibrary
        );
    }

    /**
     * Returns a SubtitleController instance (item repo + ffmpeg + extractor +
     * persisted embedded-VTT cache).
     *
     * @return \Phlix\Server\Http\Controllers\SubtitleController The controller instance.
     */
    private function getSubtitleController(): \Phlix\Server\Http\Controllers\SubtitleController
    {
        /** @var \Phlix\Media\Transcoding\FfmpegRunner */
        $ffmpeg = $this->container !== null
            ? $this->container->get(\Phlix\Media\Transcoding\FfmpegRunner::class)
            : new \Phlix\Media\Transcoding\FfmpegRunner(
                $this->configString($this->loadFfmpegConfig(), 'ffmpeg_path', '/usr/bin/ffmpeg'),
                $this->configString($this->loadFfmpegConfig(), 'ffprobe_path', '/usr/bin/ffprobe')
            );
        // SV-0.1: when using the container singleton, probe is called by the factory.
        // When falling back to direct creation (no container), skip the explicit call
        // since setConfig() already merges the hwaccel settings. The probe is guarded
        // by $hwaccelProbed anyway, but we avoid the redundancy either way.
        if ($this->container === null) {
            $ffmpeg->setConfig(\Phlix\Config\HwAccelConfig::get());
        }
        $extractor = new \Phlix\Media\Transcoding\Subtitles\SubtitleExtractor();

        if ($this->container === null) {
            $db = new \Phlix\Common\Database\PhlixMySQLConnection(
                '127.0.0.1',
                3306,
                'phlix',
                'root',
                'password'
            );
            $itemRepository = new \Phlix\Media\Library\ItemRepository($db);
            // minors M-SERVER-54(a): container-less fallback uses the default
            // storage root (mirrors getRemoteSubtitleController()'s
            // `new SubtitleStorage()` posture).
            $subtitleCache = new \Phlix\Media\Subtitles\EmbeddedSubtitleCache();
        } else {
            /** @var \Phlix\Media\Library\ItemRepository */
            $itemRepository = $this->container->get(\Phlix\Media\Library\ItemRepository::class);
            /** @var \Phlix\Media\Subtitles\EmbeddedSubtitleCache */
            $subtitleCache = $this->container->get(\Phlix\Media\Subtitles\EmbeddedSubtitleCache::class);
        }

        return new \Phlix\Server\Http\Controllers\SubtitleController(
            $itemRepository,
            $ffmpeg,
            $extractor,
            $subtitleCache
        );
    }

    /**
     * Returns a RemoteSubtitleController for on-demand provider-plugin subtitle
     * search / download / serving (F3).
     *
     * Resolved from the container (all deps — SubtitleFetchService, ItemRepository,
     * SubtitleStorage — are wired in MediaServicesProvider). Falls back to a
     * hand-built instance with the default storage root only when no container is
     * present (mirrors {@see getSubtitleController()}'s container-less fallback).
     *
     * @return \Phlix\Server\Http\Controllers\RemoteSubtitleController
     */
    private function getRemoteSubtitleController(): \Phlix\Server\Http\Controllers\RemoteSubtitleController
    {
        if ($this->container !== null) {
            /** @var \Phlix\Server\Http\Controllers\RemoteSubtitleController */
            return $this->container->get(\Phlix\Server\Http\Controllers\RemoteSubtitleController::class);
        }

        $db = new \Phlix\Common\Database\PhlixMySQLConnection(
            '127.0.0.1',
            3306,
            'phlix',
            'root',
            'password'
        );
        $itemRepository = new \Phlix\Media\Library\ItemRepository($db);
        $storage = new \Phlix\Media\Subtitles\SubtitleStorage();
        $fetchService = new \Phlix\Media\Subtitles\SubtitleFetchService(
            new \Phlix\Media\Subtitles\SubtitleSourceRegistry(),
            $storage,
            new \Phlix\Media\Subtitles\Quota\SubtitleProviderQuotaRepository($db),
            $itemRepository,
        );

        return new \Phlix\Server\Http\Controllers\RemoteSubtitleController(
            $fetchService,
            $itemRepository,
            $storage,
        );
    }

    /**
     * Reads a string value from a config array, or a default when absent / not
     * a string.
     *
     * @param array<mixed, mixed> $config
     */
    private function configString(array $config, string $key, string $default): string
    {
        $value = $config[$key] ?? null;

        return is_string($value) ? $value : $default;
    }

    /**
     * Loads the ffmpeg config array (binary paths), or [] when unavailable.
     * Values are read defensively by {@see configString()}.
     *
     * @return array<mixed, mixed>
     */
    private function loadFfmpegConfig(): array
    {
        $path = \dirname(__DIR__, 3) . '/config/ffmpeg.php';
        if (is_file($path)) {
            $config = include $path;
            if (is_array($config)) {
                return $config;
            }
        }

        return [];
    }

    /**
     * Returns a MediaMatchController instance (interactive per-item metadata match).
     *
     * Always resolved through the DI container in production so the
     * LibraryMetadataMatcher (and its admin-keyed TmdbProvider + resolvers) is
     * autowired; the admin middleware is a REQUIRED constructor dependency so both
     * endpoints are admin-gated exactly like the whole-library match endpoint.
     *
     * ## S323 — the admin gate is now a construction-time requirement
     *
     * The middleware used to be wired behind
     * `if ($container->has(AdminMiddleware::class))`, so a container that could not
     * supply it still yielded a working — but ungated — controller whose
     * `apply()` overwrites an item's metadata subtree. The guard was live but
     * always true; it is now removed, matching the shape S282 established on
     * `getLibraryController()`: a container that cannot build the middleware throws
     * at route-registration time (loud, at boot) instead of silently degrading the
     * gate.
     *
     * @return \Phlix\Server\Http\Controllers\MediaMatchController The controller instance.
     */
    private function getMediaMatchController(): \Phlix\Server\Http\Controllers\MediaMatchController
    {
        $container = $this->container
            ?? throw new \RuntimeException('Container required for MediaMatchController');

        /** @var \Phlix\Media\Library\ItemRepository */
        $itemRepository = $container->get(\Phlix\Media\Library\ItemRepository::class);
        /** @var \Phlix\Media\Metadata\LibraryMetadataMatcher */
        $matcher = $container->get(\Phlix\Media\Metadata\LibraryMetadataMatcher::class);
        // NOT conditional on has(): the controller cannot exist without its gate.
        /** @var \Phlix\Server\Http\Middleware\AdminMiddleware */
        $adminMiddleware = $container->get(\Phlix\Server\Http\Middleware\AdminMiddleware::class);

        return new \Phlix\Server\Http\Controllers\MediaMatchController(
            $itemRepository,
            $matcher,
            $adminMiddleware
        );
    }

    /**
     * Returns a MediaPosterController instance (Step 15.1/15.2).
     *
     * ## S323 — the admin gate is now a construction-time requirement
     *
     * The middleware used to be wired behind
     * `if ($container->has(AdminMiddleware::class))`, so a container that could not
     * supply it still yielded a working — but ungated — controller whose
     * `setPoster()` rewrites `metadata.poster_url`. The guard was live but always
     * true; it is now removed, matching the shape S282 established on
     * `getLibraryController()`.
     *
     * ⚠ This is now the SOLE construction site: the hand-built twin inside
     * {@see \Phlix\Server\WebPortal\WebPortalRouter::registerRoutes()} was deleted
     * by S-server-once-24 (its poster rails were shadowed by the registrations
     * below, which the controller self-gates). The gate stays a REQUIRED
     * constructor argument; it may never go back to a setter.
     *
     * @return \Phlix\Server\Http\Controllers\MediaPosterController The controller instance.
     */
    private function getMediaPosterController(): \Phlix\Server\Http\Controllers\MediaPosterController
    {
        $container = $this->container
            ?? throw new \RuntimeException('Container required for MediaPosterController');

        /** @var \Phlix\Media\Library\ItemRepository */
        $itemRepository = $container->get(\Phlix\Media\Library\ItemRepository::class);

        // Resolve TmdbProvider through the container. Hand-building it here
        // read only config/tmdb.php / TMDB_API_KEY and so ignored the
        // admin-managed `server_settings` row `tmdb.api_key` entirely — with
        // TMDB_API_KEY unexported that meant a permanently empty key on the
        // poster endpoints registered from this controller. The container's
        // factory (MediaServicesProvider) applies the settings override.
        /** @var \Phlix\Media\Metadata\TmdbProvider */
        $tmdb = $container->get(\Phlix\Media\Metadata\TmdbProvider::class);

        // NOT conditional on has(): the controller cannot exist without its gate.
        /** @var \Phlix\Server\Http\Middleware\AdminMiddleware */
        $adminMiddleware = $container->get(\Phlix\Server\Http\Middleware\AdminMiddleware::class);

        return new \Phlix\Server\Http\Controllers\MediaPosterController(
            $itemRepository,
            $tmdb,
            $adminMiddleware
        );
    }

    /**
     * Returns a MarkerController instance.
     *
     * Falls back to a hand-wired instance only when no PSR-11 container is
     * present (legacy test helpers); production always resolves through DI
     * so PHP-DI can autowire the controller and its dependencies
     * (ItemRepository, MarkerCandidateRepository, MarkerService).
     *
     * @return \Phlix\Server\Http\Controllers\MarkerController The controller instance.
     */
    private function getMarkerController(): \Phlix\Server\Http\Controllers\MarkerController
    {
        if ($this->container === null) {
            $db = new \Phlix\Common\Database\PhlixMySQLConnection(
                '127.0.0.1',
                3306,
                'phlix',
                'root',
                'password'
            );
            $itemRepository = new \Phlix\Media\Library\ItemRepository($db);
            $markerCandidateRepository = new \Phlix\Media\Markers\Detection\MarkerCandidateRepository($itemRepository);
            $markerService = new \Phlix\Media\Markers\MarkerService($itemRepository, $markerCandidateRepository);
            return new \Phlix\Server\Http\Controllers\MarkerController($markerService);
        }

        /** @var \Phlix\Server\Http\Controllers\MarkerController */
        $controller = $this->container->get(\Phlix\Server\Http\Controllers\MarkerController::class);
        return $controller;
    }

    /**
     * Returns a MediaMarkerController instance for the P3-S1 marker API.
     *
     * Provides CRUD operations on the media_markers table for user-editable
     * skip intro/outro/credits/ad markers.
     *
     * @return \Phlix\Server\Http\Controllers\MediaMarkerController The controller instance.
     */
    private function getMediaMarkerController(): \Phlix\Server\Http\Controllers\MediaMarkerController
    {
        if ($this->container === null) {
            $db = new \Phlix\Common\Database\PhlixMySQLConnection(
                '127.0.0.1',
                3306,
                'phlix',
                'root',
                'password'
            );
            $markerService = new \Phlix\Media\MarkerService($db);
            $itemRepository = new \Phlix\Media\Library\ItemRepository($db);
            return new \Phlix\Server\Http\Controllers\MediaMarkerController(
                $markerService,
                $itemRepository,
                new \Phlix\Auth\UserRepository($db),
            );
        }

        /** @var \Phlix\Server\Http\Controllers\MediaMarkerController */
        $controller = $this->container->get(\Phlix\Server\Http\Controllers\MediaMarkerController::class);
        return $controller;
    }

    /**
     * Returns an ExtrasController instance.
     *
     * Falls back to a hand-wired instance only when no PSR-11 container is
     * present (legacy test helpers); production always resolves through DI
     * so PHP-DI can autowire the controller, TrailerResolver, and the
     * TmdbProvider factory (which prefers the admin-managed `server_settings`
     * row `tmdb.api_key` and falls back to $appConfig['tmdb'] / the
     * TMDB_API_KEY environment variable — see MediaServicesProvider).
     *
     * @return \Phlix\Server\Http\Controllers\ExtrasController The controller instance.
     */
    private function getExtrasController(): \Phlix\Server\Http\Controllers\ExtrasController
    {
        if ($this->container === null) {
            $db = new \Phlix\Common\Database\PhlixMySQLConnection(
                '127.0.0.1',
                3306,
                'phlix',
                'root',
                'password'
            );
            $itemRepository = new \Phlix\Media\Library\ItemRepository($db);
            // No container on this legacy branch, so build the settings store
            // from the local connection rather than reading config/env only —
            // the admin-managed `server_settings` override must still win.
            $tmdbApiKey = \Phlix\Media\Metadata\TmdbApiKeyResolver::resolve(
                new \Phlix\Admin\SettingsRepository($db)
            );
            $tmdb = new \Phlix\Media\Metadata\TmdbProvider($tmdbApiKey);
            $extrasRepo = new \Phlix\Media\Extras\ExtrasRepository($db);
            $trailerFinder = new \Phlix\Media\Extras\TrailerFinder();
            $trailerResolver = new \Phlix\Media\Extras\TrailerResolver(
                $itemRepository,
                $tmdb,
                $extrasRepo,
                $trailerFinder
            );
            return new \Phlix\Server\Http\Controllers\ExtrasController($trailerResolver);
        }

        /** @var \Phlix\Server\Http\Controllers\ExtrasController */
        $controller = $this->container->get(\Phlix\Server\Http\Controllers\ExtrasController::class);
        return $controller;
    }

    /**
     * Returns a SessionController instance.
     *
     * @return \Phlix\Server\Http\Controllers\SessionController The controller instance.
     */
    private function getSessionController(): \Phlix\Server\Http\Controllers\SessionController
    {
        if ($this->container === null) {
            $db = new \Phlix\Common\Database\PhlixMySQLConnection(
                '127.0.0.1',
                3306,
                'phlix',
                'root',
                'password'
            );
            $sessionManager = new \Phlix\Session\SessionManager($db);
            $playbackController = new \Phlix\Session\PlaybackController($db, $sessionManager);
            $itemRepository = new \Phlix\Media\Library\ItemRepository($db);
            $markerCandidateRepository = new \Phlix\Media\Markers\Detection\MarkerCandidateRepository($itemRepository);
            $markerService = new \Phlix\Media\Markers\MarkerService($itemRepository, $markerCandidateRepository);
            return new \Phlix\Server\Http\Controllers\SessionController(
                $sessionManager,
                $playbackController,
                $markerService
            );
        }

        /** @var \Phlix\Session\SessionManager */
        $sessionManager = $this->container->get(\Phlix\Session\SessionManager::class);
        /** @var \Phlix\Session\PlaybackController */
        $playbackController = $this->container->get(\Phlix\Session\PlaybackController::class);
        /** @var \Phlix\Media\Library\ItemRepository */
        $itemRepository = $this->container->get(\Phlix\Media\Library\ItemRepository::class);
        $markerCandidateRepository = new \Phlix\Media\Markers\Detection\MarkerCandidateRepository($itemRepository);
        $markerService = new \Phlix\Media\Markers\MarkerService($itemRepository, $markerCandidateRepository);
        return new \Phlix\Server\Http\Controllers\SessionController(
            $sessionManager,
            $playbackController,
            $markerService
        );
    }

    /**
     * Returns a LibraryController instance.
     *
     * ## S282 — the admin gate is now a construction-time requirement
     *
     * This factory used to have two escape hatches, either of which produced a
     * controller whose `requireAdmin()` failed OPEN:
     *
     *  1. a container-less fallback that built the controller from a hardcoded
     *     `127.0.0.1/root/password` connection and never wired the middleware; and
     *  2. an `if ($this->container->has(AdminMiddleware::class))` guard, so a
     *     container that could not supply the middleware still yielded a working —
     *     but ungated — controller.
     *
     * Branch 1 was dead: `$this->container` is assigned exactly once, in the
     * constructor, from a NON-nullable `ContainerInterface` parameter, and nothing
     * else ever writes it. Branch 2 was live but always true. Both are now removed:
     * a missing container or a container that cannot build the middleware throws at
     * route-registration time (loud, at boot) instead of silently returning a
     * controller that lets any logged-in user run `delete-all`. This matches the
     * `?? throw new \RuntimeException('Container required for ...')` shape the
     * sibling factories in this class already use.
     *
     * @return \Phlix\Server\Http\Controllers\LibraryController The controller instance.
     */
    private function getLibraryController(): \Phlix\Server\Http\Controllers\LibraryController
    {
        $container = $this->container
            ?? throw new \RuntimeException('Container required for LibraryController');

        /** @var \Phlix\Media\Library\LibraryManager */
        $libraryManager = $container->get(\Phlix\Media\Library\LibraryManager::class);
        /** @var \Phlix\Media\Library\ScanJobRepository */
        $scanJobs = $container->get(\Phlix\Media\Library\ScanJobRepository::class);
        /** @var \Phlix\Media\Library\ItemRepository */
        $itemRepository = $container->get(\Phlix\Media\Library\ItemRepository::class);
        // NOT conditional on has(): the controller cannot exist without its gate.
        /** @var \Phlix\Server\Http\Middleware\AdminMiddleware */
        $adminMiddleware = $container->get(\Phlix\Server\Http\Middleware\AdminMiddleware::class);

        return new \Phlix\Server\Http\Controllers\LibraryController(
            $libraryManager,
            $scanJobs,
            $adminMiddleware,
            $itemRepository
        );
    }

    /**
     * Returns a ThemeMediaController instance.
     *
     * ## S323 — the admin gate is now a construction-time requirement
     *
     * This factory used to have two escape hatches, either of which produced a
     * controller whose `scanThemeMedia()`/`deleteThemeMedia()` failed OPEN to an
     * ANONYMOUS caller (the gate there is inline, with no auth check in front of
     * it):
     *
     *  1. a container-less fallback that built the controller from a hardcoded
     *     `127.0.0.1/root/password` connection and never wired the middleware; and
     *  2. an `if ($this->container->has(AdminMiddleware::class))` guard, so a
     *     container that could not supply the middleware still yielded a working —
     *     but ungated — controller.
     *
     * Branch 1 was dead: `$this->container` is assigned exactly once, in the
     * constructor, from a NON-nullable `ContainerInterface` parameter, and nothing
     * else ever writes it. Branch 2 was live but always true. Both are now removed,
     * matching the shape S282 established on `getLibraryController()`: a missing
     * container, or one that cannot build the middleware, throws at
     * route-registration time (loud, at boot) instead of silently serving the two
     * theme-media mutations to the world.
     *
     * @return \Phlix\Server\Http\Controllers\ThemeMediaController The controller instance.
     */
    private function getThemeMediaController(): \Phlix\Server\Http\Controllers\ThemeMediaController
    {
        $container = $this->container
            ?? throw new \RuntimeException('Container required for ThemeMediaController');

        /** @var \Phlix\Theming\ThemeMediaRepository */
        $themeMediaRepository = $container->get(\Phlix\Theming\ThemeMediaRepository::class);
        /** @var \Phlix\Theming\ThemeMediaFinder */
        $themeMediaFinder = $container->get(\Phlix\Theming\ThemeMediaFinder::class);
        /** @var \Phlix\Media\Library\LibraryManager */
        $libraryManager = $container->get(\Phlix\Media\Library\LibraryManager::class);
        // NOT conditional on has(): the controller cannot exist without its gate.
        /** @var \Phlix\Server\Http\Middleware\AdminMiddleware */
        $adminMiddleware = $container->get(\Phlix\Server\Http\Middleware\AdminMiddleware::class);

        return new \Phlix\Server\Http\Controllers\ThemeMediaController(
            $themeMediaRepository,
            $themeMediaFinder,
            $libraryManager,
            $adminMiddleware
        );
    }

    /**
     * Returns a ThemeMediaStreamController instance.
     *
     * @return \Phlix\Server\Http\Controllers\ThemeMediaStreamController The controller instance.
     */
    private function getThemeMediaStreamController(): \Phlix\Server\Http\Controllers\ThemeMediaStreamController
    {
        if ($this->container === null) {
            $db = new \Phlix\Common\Database\PhlixMySQLConnection(
                '127.0.0.1',
                3306,
                'phlix',
                'root',
                'password'
            );
            $themeMediaRepository = new \Phlix\Theming\ThemeMediaRepository($db);
            return new \Phlix\Server\Http\Controllers\ThemeMediaStreamController($themeMediaRepository);
        }

        /** @var \Phlix\Theming\ThemeMediaRepository */
        $themeMediaRepository = $this->container->get(\Phlix\Theming\ThemeMediaRepository::class);
        return new \Phlix\Server\Http\Controllers\ThemeMediaStreamController($themeMediaRepository);
    }

    /**
     * Returns the item-level theme-music stream controller (M3).
     *
     * Serves `GET /stream/theme-media/item/{mediaItemId}` — the route the
     * `metadata_json.theme_audio_url` slot points at. Falls back to a
     * default-configured instance (config/theme_music.php) when no container is
     * present (parity with the other controller factories here).
     *
     * @return \Phlix\Server\Http\Controllers\ThemeMusicStreamController
     */
    private function getThemeMusicStreamController(): \Phlix\Server\Http\Controllers\ThemeMusicStreamController
    {
        if ($this->container === null) {
            $db = new \Phlix\Common\Database\PhlixMySQLConnection(
                '127.0.0.1',
                3306,
                'phlix',
                'root',
                'password'
            );
            $items = new \Phlix\Media\Library\ItemRepository($db);
            $finder = new \Phlix\Theming\ThemeMediaFinder();
            $config = \Phlix\Media\Metadata\ThemeMusic\ThemeMusicConfig::fromArray(
                self::loadThemeMusicConfig()
            );
            return new \Phlix\Server\Http\Controllers\ThemeMusicStreamController($items, $finder, $config);
        }

        /** @var \Phlix\Media\Library\ItemRepository */
        $items = $this->container->get(\Phlix\Media\Library\ItemRepository::class);
        /** @var \Phlix\Theming\ThemeMediaFinder */
        $finder = $this->container->get(\Phlix\Theming\ThemeMediaFinder::class);
        /** @var \Phlix\Media\Metadata\ThemeMusic\ThemeMusicConfig */
        $config = $this->container->get(\Phlix\Media\Metadata\ThemeMusic\ThemeMusicConfig::class);
        return new \Phlix\Server\Http\Controllers\ThemeMusicStreamController($items, $finder, $config);
    }

    /**
     * Load the raw `config/theme_music.php` array (M3), or an empty array when the
     * file is absent/invalid — {@see \Phlix\Media\Metadata\ThemeMusic\ThemeMusicConfig::fromArray()}
     * then applies its built-in defaults.
     *
     * @return array<string, mixed>
     */
    private static function loadThemeMusicConfig(): array
    {
        /** @var mixed $raw */
        $raw = @include __DIR__ . '/../../../config/theme_music.php';
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        /** @var mixed $value */
        foreach ($raw as $key => $value) {
            if (is_string($key)) {
                $out[$key] = $value;
            }
        }
        return $out;
    }

    /**
     * Returns a CollectionController instance.
     *
     * The container branch wires UserRepository as the controller's
     * active-admin predicate source (migration 112 ownership model — see
     * loadCollectionRoutes). The no-container fallback stays UNWIRED on
     * purpose, mirroring getSyncPlayController: an unwired predicate fails
     * closed to non-admin, so the degenerate path keeps owner-scoped member
     * behavior without ever inventing admin omniscience from a hardcoded
     * credential stack.
     *
     * @return \Phlix\Server\Http\Controllers\CollectionController The controller instance.
     */
    private function getCollectionController(): \Phlix\Server\Http\Controllers\CollectionController
    {
        if ($this->container === null) {
            $db = new \Phlix\Common\Database\PhlixMySQLConnection(
                '127.0.0.1',
                3306,
                'phlix',
                'root',
                'password'
            );
            $collectionRepo = new \Phlix\Collections\CollectionRepository($db);
            $collectionItemRepo = new \Phlix\Collections\CollectionItemRepository($db);
            $itemRepository = new \Phlix\Media\Library\ItemRepository($db);
            $smartPlaylistRepo = new \Phlix\Playlists\SmartPlaylistRepository($db);
            $smartPlaylistEngine = new \Phlix\Playlists\SmartPlaylistEngine($itemRepository);
            $collectionManager = new \Phlix\Collections\CollectionManager(
                $collectionRepo,
                $collectionItemRepo,
                $smartPlaylistEngine,
                $smartPlaylistRepo,
                $itemRepository,
                $db
            );
            return new \Phlix\Server\Http\Controllers\CollectionController($collectionManager, null, $itemRepository);
        }

        /** @var \Phlix\Collections\CollectionManager */
        $collectionManager = $this->container->get(\Phlix\Collections\CollectionManager::class);
        /** @var \Phlix\Auth\UserRepository $userRepo */
        $userRepo = $this->container->get(\Phlix\Auth\UserRepository::class);
        /** @var \Phlix\Media\Library\ItemRepository $itemRepository */
        $itemRepository = $this->container->get(\Phlix\Media\Library\ItemRepository::class);
        return new \Phlix\Server\Http\Controllers\CollectionController($collectionManager, $userRepo, $itemRepository);
    }

    /**
     * Returns an HlsController instance.
     *
     * @return \Phlix\Server\Http\Controllers\HlsController The controller instance.
     */
    private function getHlsController(): \Phlix\Server\Http\Controllers\HlsController
    {
        if ($this->container === null) {
            $segmentDir = sys_get_temp_dir() . '/phlix_hls';
            $baseUrl = 'http://localhost:8096';
            $hlsStreamer = new \Phlix\Media\Streaming\HlsStreamer(
                $segmentDir,
                $baseUrl,
                new \Phlix\Media\Streaming\QualitySelector()
            );
            return new \Phlix\Server\Http\Controllers\HlsController($hlsStreamer);
        }

        /** @var \Phlix\Media\Streaming\HlsStreamer */
        $hlsStreamer = $this->container->get(\Phlix\Media\Streaming\HlsStreamer::class);
        /** @var \Phlix\Media\Transcoding\TranscodeManager */
        $transcodeManager = $this->container->get(\Phlix\Media\Transcoding\TranscodeManager::class);
        return new \Phlix\Server\Http\Controllers\HlsController(
            $hlsStreamer,
            $transcodeManager,
            $this->optionalRatingGate()
        );
    }

    /**
     * Returns a TranscodeController instance.
     *
     * @return \Phlix\Server\Http\Controllers\TranscodeController The controller instance.
     */
    private function getTranscodeController(): \Phlix\Server\Http\Controllers\TranscodeController
    {
        /** @var \Phlix\Media\Transcoding\TranscodeManager $transcodeManager */
        $transcodeManager = $this->container?->get(\Phlix\Media\Transcoding\TranscodeManager::class)
            ?? throw new \RuntimeException('Container required for TranscodeController');
        return new \Phlix\Server\Http\Controllers\TranscodeController(
            $transcodeManager,
            $this->optionalRatingGate()
        );
    }

    /**
     * Resolve the shared {@see \Phlix\Media\Library\RatingGate} from the container.
     *
     * Posture law (S-server-once-23): a null answer means the gate was NEVER
     * wired (container-less legacy/test context, or a NotFoundExceptionInterface
     * from the container) — the documented ungated no-op consumers are allowed
     * to keep honouring. Any other build failure means the gate COULD answer
     * and cannot: rather than baking a null into the boot-cached streaming
     * controllers (PHP-DI caches them, so one fault would leave the
     * transcode/HLS/DASH byte paths permanently un-gated for the worker's
     * lifetime — the fail-open this step removes), the arm warns, audits and
     * rebuilds a private gate from the hard dependencies via
     * {@see rebuildParentalGate()}. Only when even the rebuild is impossible
     * does null survive, and then it is warned and audited — never silent.
     * Boot is preserved in every arm (the committed R18-01 law pins
     * boot-survives-broken-gate); the request-time fast path in
     * PreRouterFastPaths still hard-denies, so the highest-exposure byte path
     * fails closed outright.
     *
     * @return \Phlix\Media\Library\RatingGate|null
     */
    private function optionalRatingGate(): ?\Phlix\Media\Library\RatingGate
    {
        if ($this->container === null) {
            return null;
        }
        try {
            /** @var \Phlix\Media\Library\RatingGate $gate */
            $gate = $this->container->get(\Phlix\Media\Library\RatingGate::class);
            return $gate;
        } catch (\Throwable $e) {
            \Phlix\Common\Container\DegradedBuild::warnUnlessAbsent(
                $this->container,
                \Phlix\Common\Logger\LogChannels::MEDIA,
                'media: parental RatingGate cannot be built; streaming routes use the rebuilt fallback gate',
                $e
            );
            if ($e instanceof \Psr\Container\NotFoundExceptionInterface) {
                return null;
            }
            $fallback = self::rebuildParentalGate($this->container);
            if ($fallback === null) {
                self::auditParentalGateDegraded($this->container, 'streaming-routes', 'serve_ungated');

                return null;
            }
            self::auditParentalGateDegraded($this->container, 'streaming-routes', 'rebuild_fallback_gate');

            return $fallback;
        }
    }

    /**
     * Audit a boot-time parental-gate degradation decision (S-server-once-23).
     *
     * Best-effort by construction: the audit logger rides the same container
     * whose gate build just failed, so its own failure is swallowed — a broken
     * audit channel must never alter the degraded posture chosen by the caller.
     *
     * @param string $what   route family affected (e.g. 'media-item-routes')
     * @param string $action posture taken: 'rebuild_fallback_gate' (gate lives
     *                       again privately) or 'serve_ungated' (even the
     *                       rebuild was impossible — the loud, audited last
     *                       resort; never reached silently)
     */
    private static function auditParentalGateDegraded(
        ?ContainerInterface $container,
        string $what,
        string $action
    ): void {
        if ($container === null) {
            return;
        }
        try {
            $audit = $container->get(\Phlix\Common\Logger\AuditLogger::class);
            if ($audit instanceof \Phlix\Common\Logger\AuditLogger) {
                $audit->logPermissionDenied('system', $what, $action);
            }
        } catch (\Throwable) {
            // Swallowed on purpose: see docblock. The posture stands regardless.
        }
    }

    /**
     * Rebuild the parental gate directly from its hard dependencies when the
     * shared container definition cannot answer (S-server-once-23).
     *
     * Mirrors what the autowire entry (MediaServicesProvider's RatingGate
     * definition) would have built: ItemRepository + UserProfileManager, with
     * UserRepository as the optional third dependency — a missing users entry
     * only makes the rebuilt gate stricter (no admin bypass probe), never
     * laxer. Returns null ONLY when the rebuild itself is impossible; callers
     * then fall back to the audited ungated posture, because the committed
     * R18-01 law pins boot-survives-broken-gate. The private gate is cached
     * with its controllers exactly like the shared one is; a fresh worker
     * boot retries the shared definition, so this substitution self-heals.
     *
     * @param \Phlix\Media\Library\ItemRepository|null $items pre-resolved
     *                                                        repository (callers
     *                                                        that already hold
     *                                                        one pass it;
     *                                                        otherwise the
     *                                                        repository resolves
     *                                                        from the container
     *                                                        like any hard
     *                                                        dependency)
     */
    private static function rebuildParentalGate(
        ?ContainerInterface $container,
        ?\Phlix\Media\Library\ItemRepository $items = null
    ): ?\Phlix\Media\Library\RatingGate {
        if ($container === null) {
            return null;
        }
        try {
            $resolved = $items ?? $container->get(\Phlix\Media\Library\ItemRepository::class);
            if (!$resolved instanceof \Phlix\Media\Library\ItemRepository) {
                return null;
            }
            $profiles = $container->get(\Phlix\Auth\UserProfileManager::class);
            if (!$profiles instanceof \Phlix\Auth\UserProfileManager) {
                return null;
            }
            $users = null;
            try {
                $maybeUsers = $container->get(\Phlix\Auth\UserRepository::class);
                $users = $maybeUsers instanceof \Phlix\Auth\UserRepository ? $maybeUsers : null;
            } catch (\Throwable) {
                // Optional dependency: absent only keeps the rebuilt gate
                // stricter (non-admin posture). Never a reason to give up.
            }

            return new \Phlix\Media\Library\RatingGate($resolved, $profiles, $users);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Returns a DashController instance.
     *
     * @return \Phlix\Server\Http\Controllers\DashController The controller instance.
     */
    private function getDashController(): \Phlix\Server\Http\Controllers\DashController
    {
        // DASH segments are the SAME CMAF fMP4 files the HLS pipeline writes, so
        // DashController serves from the shared HLS segment dir (config['hls']).
        $hlsConfigRaw = $this->config['hls'] ?? null;
        /** @var array<string, mixed> $hlsConfig */
        $hlsConfig = is_array($hlsConfigRaw) ? $hlsConfigRaw : [];
        $segmentDirRaw = $hlsConfig['segment_dir'] ?? null;
        $segmentDir = is_string($segmentDirRaw) ? $segmentDirRaw : sys_get_temp_dir() . '/phlix_hls';

        // S59: the TranscodeManager is now LOAD-BEARING, not merely the resolver
        // for the parental re-check — DashController::serveFile() routes every
        // `.m4s` request through ensureSegment() to produce it on demand. So it
        // is resolved UNCONDITIONALLY, exactly as getHlsController() resolves it,
        // rather than through a `has()` guard that could hand the controller a
        // silent null and turn the whole on-demand path into a no-op 404.
        //
        // That guard was already unreachable: loadStreamingRoutes() calls
        // getHlsController() on the line ABOVE this factory, and that one does an
        // unconditional `get()` — so a container without a TranscodeManager can
        // never reach here. Only the container-less legacy path can, and it
        // returns early below.
        $transcodeManager = null;
        if ($this->container !== null) {
            /** @var \Phlix\Media\Transcoding\TranscodeManager $transcodeManager */
            $transcodeManager = $this->container->get(\Phlix\Media\Transcoding\TranscodeManager::class);
        }

        return new \Phlix\Server\Http\Controllers\DashController(
            $segmentDir,
            $transcodeManager,
            $this->optionalRatingGate()
        );
    }

    /**
     * Returns a LiveTvStreamController instance.
     *
     * @return \Phlix\Server\Http\Controllers\LiveTvStreamController The controller instance.
     *
     * @since SV-3.1
     */
    private function getLiveTvStreamController(): \Phlix\Server\Http\Controllers\LiveTvStreamController
    {
        // Get the storage path from livetv config or fall back to default.
        $livetvConfigRaw = $this->config['livetv'] ?? null;
        /** @var array<string, mixed> $livetvConfig */
        $livetvConfig = is_array($livetvConfigRaw) ? $livetvConfigRaw : [];
        $dvrConfigRaw = $livetvConfig['dvr'] ?? null;
        /** @var array<string, mixed> $dvrConfig */
        $dvrConfig = is_array($dvrConfigRaw) ? $dvrConfigRaw : [];
        $dvrStoragePath = $dvrConfig['storage_path'] ?? null;
        $livetvStoragePath = $livetvConfig['storage_path'] ?? null;
        $storagePath = is_string($dvrStoragePath)
            ? $dvrStoragePath
            : (is_string($livetvStoragePath) ? $livetvStoragePath : '/var/recordings');

        // SV-3.1b0: use the fully-wired Recorder from the shared container
        // instead of a bare path-lookup-only instance. Resolving LiveTvManager
        // links the shared Recorder singleton to its manager (so
        // resolveTunerStreamUrl() is reachable) and hands back that same wired
        // Recorder — the one the DVR capture pipeline uses. This keeps path
        // lookups here and future stream work on one instance per worker.
        if ($this->container === null) {
            throw new \RuntimeException('Container not available for LiveTv stream controller');
        }
        /** @var \Phlix\LiveTv\LiveTvManager $liveTvManager */
        $liveTvManager = $this->container->get(\Phlix\LiveTv\LiveTvManager::class);
        $recorder = $liveTvManager->getRecorder();

        // Wave I parental-gate close: the recording stream route re-checks the
        // requester's rating cap against the linked media_items row, exactly as
        // the HLS/DASH controllers get it (trailing-optional param — the
        // fa30b871 law: container-built `new` sites need the explicit arg,
        // pinned by LiveTvRecordingParentalGateTest's factory wiring test).
        return new \Phlix\Server\Http\Controllers\LiveTvStreamController(
            $recorder,
            $storagePath,
            $this->optionalRatingGate()
        );
    }

    /**
     * Returns a MusicController instance.
     *
     * S99: the controller reads the normalized `music_*` tables through
     * {@see \Phlix\Media\Music\MusicLibraryService}, so it no longer needs the
     * `MusicLibraryManager` / `LibraryManager` / `AudioScanner` /
     * `MetadataManager` graph this factory used to build — those fed the
     * `media_items.metadata_json` read path, which the music scanner never
     * populates. This is the ONLY construction site for MusicController
     * (the pre-S171 CGI front controller dispatched WebPortalRouter, not this
     * router, and no DI provider registers the class), so the two-argument
     * signature is mirrored here and nowhere else.
     *
     * @return \Phlix\Server\Http\Controllers\MusicController The controller instance.
     */
    private function getMusicController(): \Phlix\Server\Http\Controllers\MusicController
    {
        $db = $this->createDatabaseConnection();
        $musicScanner = new \Phlix\Media\Music\MusicLibraryScanner($db, new \Phlix\Media\Transcoding\FfmpegRunner());
        $musicLibraryService = new \Phlix\Media\Music\MusicLibraryService($db, $musicScanner);
        $sessionManager = new \Phlix\Session\SessionManager($db);

        return new \Phlix\Server\Http\Controllers\MusicController(
            $musicLibraryService,
            $sessionManager
        );
    }

    /**
     * Returns a BookController instance.
     *
     * @return \Phlix\Server\Http\Controllers\BookController The controller instance.
     */
    private function getBookController(): \Phlix\Server\Http\Controllers\BookController
    {
        $db = $this->createDatabaseConnection();
        $itemRepo = new \Phlix\Media\Library\ItemRepository($db);
        $musicScanner = new \Phlix\Media\Music\MusicLibraryScanner($db, new \Phlix\Media\Transcoding\FfmpegRunner());
        $musicLibraryService = new \Phlix\Media\Music\MusicLibraryService($db, $musicScanner);
        $libraryManager = new \Phlix\Media\Library\LibraryManager(
            $db,
            new \Phlix\Media\Library\MediaScanner(
                $db,
                $itemRepo
            ),
            new \Phlix\Media\Library\FolderWatcher(),
            $musicLibraryService
        );
        $opdsBuilder = new \Phlix\Media\Metadata\OpdsFeedBuilder($itemRepo, 'http://localhost:8080');

        return new \Phlix\Server\Http\Controllers\BookController(
            $itemRepo,
            $libraryManager,
            $opdsBuilder,
            $this->optionalRatingGate()
        );
    }

    /**
     * Returns an AudiobookController instance.
     *
     * @return \Phlix\Server\Http\Controllers\AudiobookController The controller instance.
     */
    private function getAudiobookController(): \Phlix\Server\Http\Controllers\AudiobookController
    {
        $db = $this->createDatabaseConnection();
        $itemRepo = new \Phlix\Media\Library\ItemRepository($db);
        $audioScanner = new \Phlix\Media\Library\AudiobookScanner($db, $itemRepo);
        $progressStore = new \Phlix\Media\Library\AudiobookProgressStore($db);
        $libraryManager = new \Phlix\Media\Library\AudiobookLibraryManager(
            $audioScanner,
            $itemRepo,
            $progressStore
        );

        return new \Phlix\Server\Http\Controllers\AudiobookController(
            $itemRepo,
            $libraryManager
        );
    }

    /**
     * Returns a PhotoController instance.
     *
     * @return \Phlix\Server\Http\Controllers\PhotoController The controller instance.
     */
    private function getPhotoController(): \Phlix\Server\Http\Controllers\PhotoController
    {
        $db = $this->createDatabaseConnection();
        $itemRepo = new \Phlix\Media\Library\ItemRepository($db);
        $photoScanner = new \Phlix\Media\Library\PhotoScanner($db, $itemRepo);
        $photoManager = new \Phlix\Media\Library\PhotoLibraryManager(
            $photoScanner,
            $itemRepo
        );
        $exifProvider = new \Phlix\Media\Metadata\ExifProvider($itemRepo);

        return new \Phlix\Server\Http\Controllers\PhotoController(
            $itemRepo,
            $photoManager,
            $exifProvider
        );
    }

    /**
     * Returns a WebhookAdminController instance.
     *
     * ## S323 — the admin gate is now a construction-time requirement
     *
     * This factory used to wire the middleware behind
     * `if ($this->container !== null && $this->container->has(AdminMiddleware::class))`,
     * i.e. TWO escape hatches in one condition, either of which produced a
     * controller whose five handlers failed OPEN to any logged-in user:
     *
     *  1. a null-container branch — dead, because `$this->container` is assigned
     *     exactly once, in the constructor, from a NON-nullable
     *     `ContainerInterface` parameter, and nothing else ever writes it; and
     *  2. a `has(AdminMiddleware::class)` guard — live, but always true.
     *
     * Both are now removed, matching the shape S282 established on
     * `getLibraryController()` and S323 phase 1 on `getThemeMediaController()`: a
     * missing container, or one that cannot build the middleware, throws at
     * route-registration time (loud, at boot) instead of silently serving the
     * webhook admin surface to every authenticated user.
     *
     * @return \Phlix\Server\Http\Controllers\Webhooks\WebhookAdminController The controller instance.
     */
    private function getWebhookAdminController(): \Phlix\Server\Http\Controllers\Webhooks\WebhookAdminController
    {
        $container = $this->container
            ?? throw new \RuntimeException('Container required for WebhookAdminController');

        $db = $this->createDatabaseConnection();
        $dispatcher = new \Phlix\Webhooks\WebhookDispatcher($db);
        // NOT conditional on has(): the controller cannot exist without its gate.
        /** @var \Phlix\Server\Http\Middleware\AdminMiddleware */
        $adminMiddleware = $container->get(\Phlix\Server\Http\Middleware\AdminMiddleware::class);

        return new \Phlix\Server\Http\Controllers\Webhooks\WebhookAdminController(
            $dispatcher,
            $adminMiddleware
        );
    }

    /**
     * Returns an Arr\SyncController instance.
     *
     * ## S323 — the admin gate is now a construction-time requirement
     *
     * The middleware used to be wired behind
     * `if ($this->container !== null && $this->container->has(AdminMiddleware::class))`,
     * i.e. TWO escape hatches in one condition, either of which produced a
     * controller whose three `/api/v1/admin/sync/*` handlers failed OPEN to any
     * logged-in user:
     *
     *  1. a null-container branch — dead, because `$this->container` is assigned
     *     exactly once, in the constructor, from a NON-nullable
     *     `ContainerInterface` parameter, and nothing else ever writes it; and
     *  2. a `has(AdminMiddleware::class)` guard — live, but always true.
     *
     * Both are now removed, matching the shape S282 established on
     * `getLibraryController()`: a missing container, or one that cannot build the
     * middleware, throws at route-registration time (loud, at boot) instead of
     * silently serving the sync surface to every authenticated user.
     *
     * ## S-metadata-28 — construction moved behind the container
     *
     * The Arr object graph (WorkermanArrTransport → RadarrClient →
     * CustomFormatSyncer, dormant-when-unconfigured law included) is now built
     * by DI definitions in {@see \Phlix\Common\Container\Providers\MediaServicesProvider}.
     * This method only resolves the controller, so the S323 posture is kept:
     * the controller cannot exist without its structurally-required
     * AdminMiddleware, and an unresolvable gate throws HERE, at route-
     * registration time, exactly as the former inline construction did. The
     * former inline `createDatabaseConnection()` call was the container's
     * own `Connection::class` binding's first branch (its declared return type
     * makes the instanceof fall-through dead code), so the syncer receives
     * the same pooled connection it always did.
     *
     * @return \Phlix\Server\Http\Controllers\Arr\SyncController The controller instance.
     */
    private function getArrSyncController(): \Phlix\Server\Http\Controllers\Arr\SyncController
    {
        $container = $this->container
            ?? throw new \RuntimeException('Container required for Arr\SyncController');

        /** @var \Phlix\Server\Http\Controllers\Arr\SyncController $controller */
        $controller = $container->get(\Phlix\Server\Http\Controllers\Arr\SyncController::class);

        return $controller;
    }

    /**
     * Returns a TraktOAuthController instance.
     *
     * @return \Phlix\Server\Http\Controllers\TraktOAuthController The controller instance.
     */
    private function getTraktOAuthController(): \Phlix\Server\Http\Controllers\TraktOAuthController
    {
        $logger = null;
        $settings = null;
        $plugins = null;
        if ($this->container !== null) {
            try {
                /** @var \Psr\Log\LoggerInterface */
                $logger = $this->container->get(\Psr\Log\LoggerInterface::class);
            } catch (\Throwable $e) {
                LoggerFactory::get(LogChannels::APPLICATION)->error(
                    'trakt: logger unavailable: ' . $e->getMessage(),
                );
                // Logger not available — use null
            }
            try {
                /** @var \Phlix\Admin\SettingsRepository $settings */
                $settings = $this->container->get(\Phlix\Admin\SettingsRepository::class);
            } catch (\Throwable $e) {
                LoggerFactory::get(LogChannels::APPLICATION)->error(
                    'trakt: settings repository unavailable: ' . $e->getMessage(),
                );
                // Settings repository not available — fall back to env/file config.
                $settings = null;
            }
            try {
                /** @var \Phlix\Plugins\Repository\PluginRepository */
                $plugins = $this->container->get(\Phlix\Plugins\Repository\PluginRepository::class);
            } catch (\Throwable $e) {
                LoggerFactory::get(LogChannels::APPLICATION)->error(
                    'trakt: plugin repository unavailable: ' . $e->getMessage(),
                );
                // Plugin repository not available
            }
        }

        $db = $this->connectionPool->getPooledConnection('mysql');

        // M-4a (security audit 2026-09-30): the OAuth callback binds the
        // SERVER-WIDE Trakt account, so it is an admin act. Wrap the
        // container's AdminMiddleware (401 anonymous / 403 non-admin, with the
        // middleware's own permission-denied audit) as the controller's gate.
        // A missing gate/CONTAINER yields null — which the controller treats
        // as DENY (fail-closed), never as "skip the check".
        $adminGate = null;
        if ($this->container !== null) {
            try {
                /** @var \Phlix\Server\Http\Middleware\AdminMiddleware $adminMiddleware */
                $adminMiddleware = $this->container->get(\Phlix\Server\Http\Middleware\AdminMiddleware::class);
                $adminGate = static fn (\Phlix\Server\Http\Request $request): ?\Phlix\Server\Http\Response
                    => $adminMiddleware($request);
            } catch (\Throwable $e) {
                LoggerFactory::get(LogChannels::APPLICATION)->error(
                    'trakt: admin middleware unavailable; callback fails closed: ' . $e->getMessage(),
                );
                // Admin middleware unavailable — leave the gate null so the
                // callback fails closed instead of running ungated.
            }
        }

        // M-4b: read the documented-at-rest key from the SAME file/env the
        // controller reads for credentials (settings overlay deliberately NOT
        // applied — the key is config/env-only, never a server_settings value).
        // Shared SodiumTokenCipher::fromConfig() (v0.60.0 cipher SSOT) validates
        // shape and degrades to plaintext storage on an unusable value, exactly
        // as documented.
        $traktFileConfig = \Phlix\Server\Integrations\Trakt\TraktOperatorConfig::load(
            \Phlix\Server\Http\Controllers\TraktOAuthController::defaultConfigFile(),
            null
        );
        $tokenKeyRaw = $traktFileConfig['token_encryption_key'] ?? getenv('TRAKT_TOKEN_ENCRYPTION_KEY');
        $tokenEncryptionKey = is_string($tokenKeyRaw) && $tokenKeyRaw !== '' ? $tokenKeyRaw : null;

        return new \Phlix\Server\Http\Controllers\TraktOAuthController(
            logger: $logger,
            stateStore: null,
            configFile: null,
            settings: $settings,
            plugins: $plugins,
            db: $db,
            tokenEncryptionKey: $tokenEncryptionKey,
            adminGate: $adminGate,
        );
    }

    /**
     * Creates a database connection using config from the application.
     *
     * When a container is present, uses the connection pool which respects
     * the database configuration. Falls back to Workerman\MySQL\Connection
     * with default credentials when no container is available.
     *
     * @return \Workerman\MySQL\Connection The database connection
     */
    private function createDatabaseConnection(): \Workerman\MySQL\Connection
    {
        if ($this->container !== null) {
            // Prefer an explicit container binding (tests bind a mock here;
            // production code paths reach the same Connection via the
            // CoreServicesProvider factory). Only fall back to the
            // ConnectionPool / hardcoded defaults if the container has no
            // such binding configured.
            try {
                $bound = $this->container->get(\Workerman\MySQL\Connection::class);
                if ($bound instanceof \Workerman\MySQL\Connection) {
                    return $bound;
                }
            } catch (\Throwable) {
                // Container has no Connection binding; continue to pool.
            }
            try {
                return $this->connectionPool->getPooledConnection('mysql');
            } catch (\Throwable) {
                // Fall back to direct connection if pool not initialized
            }
        }

        // Fallback for when container is not available (legacy test helpers)
        $host = '127.0.0.1';
        $port = 3306;
        $user = 'root';
        $password = '';
        $database = 'phlix';

        // Try to read from app config if available
        if (isset($this->config['database'])) {
            $dbConfig = $this->config['database'];
            if (is_array($dbConfig)) {
                $host = is_string($dbConfig['host'] ?? null) ? $dbConfig['host'] : $host;
                $port = is_int($dbConfig['port'] ?? null) ? $dbConfig['port'] : $port;
                $user = is_string($dbConfig['username'] ?? null) ? $dbConfig['username'] : $user;
                $password = is_string($dbConfig['password'] ?? null) ? $dbConfig['password'] : $password;
                $database = is_string($dbConfig['database'] ?? null) ? $dbConfig['database'] : $database;
            }
        }

        return new \Phlix\Common\Database\PhlixMySQLConnection($host, $port, $user, $password, $database);
    }
}
