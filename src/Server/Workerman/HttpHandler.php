<?php

/**
 * Phlix media server component: Workerman.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Server\Workerman;

use Phlix\Auth\RateLimitException;
use Phlix\Common\Fs\Mime;
use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Server\Core\Application;
use Phlix\Server\Http\Controllers\TranscodeFileServer;
use Phlix\Server\Http\ErrorPages;
use Phlix\Media\Storage\ArtworkStorage;
use Phlix\Media\Storage\AvatarStorage;
use Phlix\Media\Transcoding\SegmentProcessRegistry;
use Phlix\Server\Http\FastPath\PreRouterFastPaths;
use Phlix\Server\Http\Middleware\CorsManager;
use Phlix\Server\Http\Middleware\SecurityHeaders;
use Phlix\Server\Http\Middleware\SecurityHeadersPolicy;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\RequestAuthenticator;
use Phlix\Server\Http\RequestContext;
use Phlix\Server\Http\Response;
use Phlix\Server\WebPortal\Controllers\SharedUiController;
use Phlix\Server\WebPortal\WebPortalRouter;
use Phlix\Stats\Metrics\MetricsCollector;
use Psr\Container\ContainerInterface;
use Throwable;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Request as WorkermanRequest;
use Workerman\Protocols\Http\Response as WorkermanResponse;
use support\Context;

/**
 * Per-request handler invoked by the Workerman HTTP worker.
 *
 * Modelled on webman's `Webman\App::onMessage()` pattern: each incoming
 * Workerman request first tries the static-file fast path against the
 * public/ document root; falling through, it converts the Workerman
 * request into the project's own {@see Request} object, validates the
 * Bearer token if one is present, and dispatches via the
 * {@see \Phlix\Server\Core\Application} router tree, falling through to
 * {@see \Phlix\Server\WebPortal\WebPortalRouter} on its 404s.
 *
 * This class is the SOLE HTTP dispatcher: it is what the resident daemon
 * built by {@see start.php} runs on :8096. The former one-shot CGI front
 * controller `public/index.php` was deleted by S171 — measured against
 * this repo's deployment artifacts (Dockerfiles, supervisord, compose,
 * systemd unit, installer, reverse-proxy configs, helm) nothing served it,
 * and tests/Unit/Docker/PublicFrontControllerRemovalGuardTest.php pins
 * that removal.
 *
 * @package Phlix\Server\Workerman
 */
final class HttpHandler
{
    /**
     * Minimum response-body size (bytes) at or above which gzip is applied.
     *
     * Compressing a body smaller than a single ~1.5 KB TCP segment spends CPU and
     * adds the ~20-byte gzip envelope for no wire benefit (it can even grow a tiny
     * body), so bodies below this floor are sent as-is. 1 KiB is the conventional
     * threshold used by CDNs / web servers for exactly this trade-off.
     */
    private const GZIP_MIN_BYTES = 1024;

    /**
     * Ceiling (bytes) for the gzip variant {@see serveStatic()} may BUFFER.
     *
     * The floor above protects tiny bodies from pointless CPU; this one protects
     * the resident worker from it: a large static file must stay a zero-copy
     * `withFile()` stream, never a per-request read + gzip in a single-threaded
     * event loop. The ask's corpus — the whole Vite bundle at 2,222,920 bytes
     * across every file, largest single member ~1.3 MB — sits far inside it, so
     * the honest answer to "direct docker deploy serves the SPA bundle
     * uncompressed" is this constant, not a proxy mandate. (minors M-SERVER-51)
     */
    private const GZIP_MAX_STATIC_BYTES = 4 * 1024 * 1024;

    /**
     * Prefix for the per-request direct-LAN cancel id (SV-4.2-disconnect).
     *
     * A distinct prefix from any relay channel id (those are bare integer
     * strings minted in a different worker/process/registry) — belt-and-braces,
     * since the direct and relay registries are never the same instance anyway.
     */
    private const DIRECT_CANCEL_PREFIX = 'dl-';

    /**
     * Lowercase file extensions {@see serveStatic()} must never hand out
     * (R20-03): php = raw source; map = Vite source maps carrying the SPA's
     * full sourcesContent (build artifacts for tooling, not client-facing);
     * tpl = Smarty email template sources under public/templates/emails/
     * (server-side reads use the filesystem path, never this HTTP route).
     */
    /** minors M-SERVER-53 (W-min109): the /api/* last-resort 500 entity. */
    private const API_FALLBACK_BODY = '{"error":"Internal server error"}';

    private const DENIED_STATIC_EXTENSIONS = ['php', 'map', 'tpl'];

    /**
     * Per-worker monotonic sequence backing {@see mintDirectCancelId()}.
     *
     * Deliberately a resident-process `static` (NOT request state in
     * {@see RequestContext}): the id must be unique across every request the
     * worker handles — both concurrent connections AND sequential keep-alive
     * requests on ONE connection (bare `spl_object_id($connection)` would repeat
     * across sequential keep-alive requests, so it is not used). Under Swoole,
     * coroutines are cooperatively scheduled and a `++` carries no yield point,
     * so the increment is effectively atomic across the worker's coroutines.
     * Overflow is a non-issue (64-bit int).
     */
    private static int $directCancelSeq = 0;

    /**
     * Memoised {@see PreRouterFastPaths} for this worker (S238).
     *
     * An INSTANCE field, never a `static`: it holds no request state, and one per
     * HttpHandler (i.e. one per worker) is bounded. Built on first use by
     * {@see fastPaths()} from the container.
     */
    private ?PreRouterFastPaths $fastPaths = null;

    /**
     * Memoised {@see SecurityHeaders} decorator for this worker (W4).
     *
     * Same instance-field shape as {@see self::$fastPaths}: the decorator
     * holds NO request state — its two settings-backed values are re-read
     * LIVE inside decorate() on every response — so one instance per worker
     * is both bounded and correct. Built on first use by
     * {@see securityHeaders()}.
     */
    private ?SecurityHeaders $securityDecorator = null;

    /**
     * Ceiling for {@see self::$gzipVariants}: a pathological fingerprint churn
     * clears the whole map rather than growing it (phlix-server-http-005).
     */
    private const GZIP_MEMO_ENTRIES = 256;

    /**
     * Memoised static gzip variants keyed by (realpath, size, mtime)
     * (phlix-server-http-005).
     *
     * The variant was re-read from disk and gzencode()d on EVERY negotiating
     * request — pure repeated work for a file whose bytes are the fingerprint.
     * Entries store null for a declination (failed read or no compression
     * win) so a stable cold file is not re-probed either.
     *
     * An INSTANCE field, never a `static`: same shape as {@see self::$fastPaths}
     * — one per worker, bounded by {@see self::GZIP_MEMO_ENTRIES}. Fingerprints
     * rotate only on real rewrites (Vite content-hashes names; mtime+size catch
     * everything else), so entries stay small and staleness is impossible by
     * key construction.
     *
     * @var array<string, string|null>
     */
    private array $gzipVariants = [];

    /**
     * One per-worker SharedUiController (phlix-server-http-031).
     *
     * The controller is stateless with respect to the request — its only
     * constructor input is the public root it merely holds — so rebuilding it
     * per request was pure allocation churn on every `/app` hit. Same
     * instance-field memo law as {@see self::$fastPaths}.
     */
    private ?SharedUiController $sharedUi = null;

    public function __construct(
        private readonly ContainerInterface $container,
        private readonly RequestAuthenticator $authenticator,
        private readonly string $publicRoot,
        private readonly Application $application,
        private readonly ?MetricsCollector $metrics = null,
    ) {
    }

    /**
     * Workerman onMessage callback.
     */
    public function __invoke(TcpConnection $connection, WorkermanRequest $wr): void
    {
        $startBytesRead = $connection->bytesRead;
        $startBytesWritten = $connection->bytesWritten;
        // Monotonic clock for request duration (L2): hrtime(true) is immune to
        // wall-clock adjustments (NTP/DST), unlike microtime(true).
        $startTime = hrtime(true);
        $responseStatus = 200;
        // SV-4.2-disconnect F3: the exact onClose closure THIS request armed (null
        // until/unless it reaches the arm site). Captured so the finally's disarm
        // compares identity and never nulls a parked sibling request's live hook on
        // a keep-alive connection. Declared here so it is defined on EVERY finally
        // path, including an early return before the hook is armed.
        $armedOnClose = null;
        // Declared before the try so the RateLimitException catch (SV-4.15 F4) can
        // reuse it to CORS-decorate the 429; stays null if the throw beat its
        // assignment (in which case the 429 ships without an Origin echo).
        $request = null;

        // phlix-server-http-009: the uid is assigned EXACTLY ONCE here and
        // reused by every later log line (START, Request parsed, preflight,
        // END) — previously a second, md5-based value overwrote it after the
        // parse, so the START and END lines of one request carried different
        // ids and the pair could not be correlated. 16 hex chars from a
        // CSPRNG; content is opaque, only stability matters.
        $requestUid = bin2hex(random_bytes(8));
        // once-012: publish the request identity ONCE per request into the
        // coroutine context so every logger record this request emits carries
        // the same request_id; the null set clears a keep-alive sibling's
        // residue (non-coroutine loop ⇒ Context is process-global).
        Context::set(StructuredLogger::CONTEXT_REQUEST_ID, $requestUid);
        Context::set(StructuredLogger::CONTEXT_USER_ID, null);
        $httpLogger = LoggerFactory::get(LogChannels::HTTP);
        // phlix-server-http-062 (S-http-044): every debug summary string in
        // this handler is now built ONLY when a DEBUG record can actually land
        // on this channel ($httpLogger->isDebug()). Before this, the
        // concatenations ran on every request and Monolog's per-handler level
        // filter dropped the result — the shipped app.log floor is INFO
        // (S130), so production paid the build cost for zero output. The
        // emitted text when debug IS on is byte-identical: the same calls with
        // the same strings, just behind the gate. The same gate wraps every
        // later debug site in this method.
        if ($httpLogger->isDebug()) {
            $httpLogger->debug("HttpHandler.__invoke START {$wr->method()} {$wr->path()} [uid={$requestUid}]");
        }

        try {
            $request = Request::fromWorkerman($wr, $connection);

            if ($httpLogger->isDebug()) {
                $httpLogger->debug(
                    "HttpHandler.__invoke Request parsed"
                    . " [uid={$requestUid}] [userId={$request->userId}]"
                );
            }

            // CORS: answer a credentialed preflight for an allowlisted origin
            // before any dispatch (the pre-S171 CGI front controller shared
            // this seam; it is now this handler's alone). With an
            // empty allowlist this is always null and behavior is unchanged.
            $cors = CorsManager::fromEnv();
            $securityHeaders = $this->securityHeaders();
            $preflight = $cors->preflightResponse($request);
            if ($preflight !== null) {
                // phlix-server-http-021: the 204 preflight is still a reply —
                // it must carry the same SecurityHeaders decoration every
                // other exit ships (X-Content-Type-Options et al.). Before
                // this it was the one undecorated raw send left.
                $preflight = $securityHeaders->decorate($preflight);
                $responseStatus = $preflight->statusCode;
                if ($httpLogger->isDebug()) {
                    $httpLogger->debug("HttpHandler.__invoke CORS preflight [uid={$requestUid}]");
                }
                $connection->send($preflight->toWorkermanResponse());
                return;
            }

            $static = $this->serveStatic($wr);
            if ($static !== null) {
                $responseStatus = $static->getStatusCode();
                if ($httpLogger->isDebug()) {
                    $httpLogger->debug("HttpHandler.__invoke Static file served [uid={$requestUid}]");
                }
                // minors M-SERVER-50: a reply built outside the app's Response
                // still gets the SAME security-header + CORS set as a
                // dispatched one — through the identical value generators
                // (SecurityHeaders/CorsManager::headerValues), never a copy.
                self::decorateRawReply($request, $static, $cors, $securityHeaders);
                self::emit($connection, $static);
                return;
            }

            // C6/B4: Authenticate via the shared collaborator — handles Bearer
            // token OR the phlix_session cookie fallback. Populates $request->userId.
            $this->authenticator->authenticate($request);

            // once-012: the auth-VERIFIED identity rides the same key the log
            // user_id processor reads; unauthenticated requests keep the null.
            if (is_string($request->userId) && $request->userId !== '') {
                RequestContext::setUserId($request->userId);
            }

            // S6: CSRF protection for cookie-authenticated state-changing requests.
            // Bearer tokens are safe because browsers never auto-attach the
            // Authorization header cross-origin. Cookie auth is vulnerable since
            // browsers auto-send cookies on cross-origin requests.
            if ($this->authenticator->isCookieAuthenticated($request)) {
                // review minor 21: the GET leg of /auth/logout (Application
                // registers it so a plain `<a href>` works without JS) is
                // state-changing in effect — a cross-site <img> forces logout
                // — so it joins the gate through the method-free same-site
                // law; every other GET stays exempt exactly as before, and
                // same-origin link logouts carry Referer/Origin and pass.
                $originLaw = $request->method === 'GET'
                    ? ($request->path === '/auth/logout'
                        ? $this->authenticator->validateSameSiteOrigin($request)
                        : true)
                    : $this->authenticator->validateCsrfOrigin($request);
                if (!$originLaw) {
                    $responseStatus = 403;
                    $body = json_encode([
                        'error' => 'CSRF validation failed',
                        'code' => 'csrf.invalid_origin',
                    ]) ?: '{"error":"CSRF validation failed","code":"csrf.invalid_origin"}';
                    // minors M-SERVER-50: same decoration as every other exit;
                    // a cross-origin client must be able to READ this 403.
                    $rejected = $this->csrfRejectReply($body, $wr->method());
                    self::decorateRawReply($request, $rejected, $cors, $securityHeaders);
                    $connection->send($rejected);
                    return;
                }
            }

            // Pre-router byte serving: the direct-play media stream, avatars and
            // artwork (S238 + S301). All three are in NO route table, so the
            // RelayRequestDispatcher — which consults only the two route tables —
            // 404'd them until they moved into the transport-neutral
            // PreRouterFastPaths, which the relay dispatcher consults at this same
            // pipeline position. $request->userId is the authenticator's verdict
            // from above, exactly as it was when the methods took it as an
            // argument; Response::toWorkermanResponse() makes the file-backed reply,
            // and emit() routes it to FileBodySender, which streams the window in
            // bounded chunks, so the bytes still never enter worker memory.
            // couldHandle() first so the storages (and, for the stream, the
            // container) are resolved only for a request that IS one of these —
            // the deleted private methods resolved theirs inside the matched
            // branch, and every other HttpHandler caller must stay free of a
            // dependency on them. S-http-031: couldHandle now RETURNS the matched
            // arm, and the arm rides into dispatch() so the route pattern that
            // gated this request is never preg_match'd a second time for it
            // (finding phlix-server-http-068).
            $fastArm = PreRouterFastPaths::couldHandle($request);
            if ($fastArm !== null) {
                $fastResp = $this->fastPaths()->dispatch($request, $fastArm);
                if ($fastResp !== null) {
                    $responseStatus = $fastResp->statusCode;
                    // minors M-SERVER-50: these are app Responses — decorated
                    // through the very same calls the dispatched branches
                    // below use (no raw-reply helper needed here).
                    $fastResp = $cors->decorate($request, $fastResp);
                    $fastResp = $securityHeaders->decorate($fastResp);
                    self::emit($connection, $fastResp->toWorkermanResponse());
                    return;
                }
            }

            // SV-4.2-disconnect: arm the direct-LAN disconnect→kill hook before
            // any dispatch that could launch an on-demand ffmpeg segment encode
            // (the /hls, /dash, /stream routes below are owned by this
            // Application router). A direct-LAN client — hitting this :8096 HTTP
            // worker directly, NOT via the hub relay — that disconnects mid-encode
            // otherwise leaves ffmpeg running to natural completion or the
            // `timeout ... 7200` backstop. The hook mints a per-request cancel id,
            // publishes it as the request's cancel group (the SAME RequestContext
            // key the relay path uses — the two transports never share a
            // coroutine, so TranscodeManager::produceSegment registers the encode
            // under this id with ZERO extra wiring), and sets a per-connection
            // onClose that killGroup()s it if the socket FINs/RSTs while this
            // handler coroutine is parked in produceSegment's yieldable poll. The
            // kill is waiter-aware (Chunk 1): a piggybacking peer still waiting on
            // the same segment defers it. Torn down in the finally.
            $this->armDirectCancelHook($connection);
            // F3: remember EXACTLY the closure we just armed so the finally's disarm
            // only nulls onClose when it is still ours — a pipelined 2nd request on
            // this keep-alive connection must not null a parked 1st request's hook.
            $armedOnClose = $connection->onClose;

            // 1) Try the fully-populated Application router first. It
            //    owns every /api/*, /health, /system/info, /.well-known,
            //    /hls/, /dash/, /stream/, /opds/, and the browser-form
            //    auth aliases (/auth/login, /auth/register, /auth/refresh).
            if ($httpLogger->isDebug()) {
                $httpLogger->debug("HttpHandler.__invoke Application::dispatch [uid={$requestUid}]");
            }
            $appResponse = $this->application->dispatch($request);
            $appStatus = $appResponse->statusCode;
            if ($httpLogger->isDebug()) {
                $httpLogger->debug(
                    "HttpHandler.__invoke Application::dispatch done"
                    . " [uid={$requestUid}] [status={$appStatus}]"
                );
            }
            // M-SERVER-52: the router answers an existing path hit with the wrong
            // method with 405 instead of 404. The portal table (1b) and the page
            // routes (2) are SEPARATE route spaces, so a 405 from THIS table must
            // not preempt a route one of them really has — GET /auth/register (a
            // page redirect while the Application router owns POST there) and
            // GET /api/v1/media/{id} (a portal route while the Application router
            // owns its DELETE) are the live examples. 405 therefore joins 404 as a
            // "fall through" signal; the two branches below re-prefer it when the
            // other table also misses. S-server-once-24 refined the signal: the
            // Application table's 404/405 is TERMINAL whenever it registers the
            // exact (method, path) — see the ownership guard on the first branch.
            if (
                ($appStatus !== 404 && $appStatus !== 405)
                || $this->application->getRouter()->hasRouteFor($request->method, $request->path)
            ) {
                // S-server-once-24 (r1 review, Critical): a 404/405 that the
                // Application router answers for a (method, path) IT REGISTERS
                // is the handler's own verdict — its specific envelope ("Item
                // not found", "Library not found", "Job not found", the Option-A
                // "Collection not found") is terminal. Before this, only a
                // non-miss status was terminal and the portal table overrode
                // handler misses with its own generic 404/405 — which the
                // shadow-rail deletion exposed as an observable change. Fall-
                // through now remains exactly for what M-SERVER-52 was always
                // about: pairs the Application table does NOT register (GET
                // /api/v1/media/{id} is the portal's route while Application
                // owns the DELETE pair there — hasRouteFor is registration-
                // strict, with no HEAD→GET aliasing, so HEAD misses keep their
                // pre-existing portal-served shape).
                $responseStatus = $appResponse->statusCode;
                $decorated = $cors->decorate($request, $appResponse);
                $decorated = $securityHeaders->decorate($decorated);
                $this->compressResponse($wr, $decorated);
                self::emit($connection, $decorated->toWorkermanResponse());
                return;
            }

            // 1b) Web-portal JSON API routes that the Application router
            //     doesn't own — /api/v1/libraries, /api/v1/media/{id},
            //     /api/v1/users/me/* (continue-watching, recently-watched,
            //     history, settings). These live on {@see WebPortalRouter}
            //     and dispatches them here. The pre-S171 CGI front controller
            //     had to mirror THIS handler, never the reverse; if this
            //     fall-through breaks the entire web-portal
            //     API 404s (e.g. the /settings page hangs on its
            //     GET /api/v1/users/me/settings fetch). Any /api/ request the
            //     Application router 404s on is served here and never falls
            //     through to the HTML page renderer.
            if (str_starts_with($request->path, '/api/')) {
                /** @var WebPortalRouter $webPortalRouter */
                $webPortalRouter = $this->container->get(WebPortalRouter::class);
                if ($httpLogger->isDebug()) {
                    $httpLogger->debug("HttpHandler.__invoke WebPortalRouter::dispatch [uid={$requestUid}]");
                }
                $apiResponse = $webPortalRouter->dispatch($request);
                if ($httpLogger->isDebug()) {
                    $httpLogger->debug(
                        "HttpHandler.__invoke WebPortalRouter::dispatch done"
                        . " [uid={$requestUid}] [status={$apiResponse->statusCode}]"
                    );
                }
                if ($appStatus === 405 && ($apiResponse->statusCode === 404 || $apiResponse->statusCode === 405)) {
                    // Both tables miss this method; the Application table has
                    // PROVEN the path exists, and its Allow header lists what it
                    // registers. Its 405 is the more informative answer. (A portal
                    // 200/401/etc. above — a real portal route — never gets here.)
                    $apiResponse = $appResponse;
                }
                $responseStatus = $apiResponse->statusCode;
                $decorated = $cors->decorate($request, $apiResponse);
                $decorated = $securityHeaders->decorate($decorated);
                $this->compressResponse($wr, $decorated);
                self::emit($connection, $decorated->toWorkermanResponse());
                return;
            }

            // 2) Fall through to the page-rendering routes (home, login,
            //    library, search, settings, admin SSR pages, /music,
            //    /books, /audiobooks, /photo). These aren't in
            //    Application's router, so dispatch them here.
            //
            //    S84: this call used to be wrapped in ThemeMiddleware, which
            //    string-replaced the Smarty placeholders `{$theme_css|raw}` /
            //    `{$theme_js|raw}` in the rendered body. Nothing has emitted
            //    those since the Smarty page renderer was deleted, so the
            //    wrapper was a no-op on every response; it was removed with
            //    the middleware rather than left running.
            if ($httpLogger->isDebug()) {
                $httpLogger->debug("HttpHandler.__invoke page rendering [uid={$requestUid}]");
            }
            $response = $this->dispatch($request);
            if ($appStatus === 405 && $response->statusCode === 404) {
                // The page routes did not claim this path either (they answer
                // anything, so a 404 here means "no page for it") — restore the
                // Application router's 405: the path exists, the method does not,
                // and the generic `<h1>404</h1>` would erase that fact.
                $response = $appResponse;
            }
            if ($httpLogger->isDebug()) {
                $httpLogger->debug(
                    "HttpHandler.__invoke page rendering done [uid={$requestUid}] [status={$response->statusCode}]"
                );
            }
            $responseStatus = $response->statusCode;
            $decorated = $cors->decorate($request, $response);
            $decorated = $securityHeaders->decorate($decorated);
            $this->compressResponse($wr, $decorated);
            // S113 (site 2 + site 5): the page-rendering branch is the only one that
            // never passes through a Router, so nothing else has flagged this reply
            // head-only — every SPA shell, every legacy redirect and the
            // then-bare `404 - Page not found` fragment from self::dispatch() shipped
            // their bodies on a HEAD. AFTER compressResponse(), so the pinned length
            // is the gzipped one when the body was gzipped.
            self::emit($connection, self::headAware($wr, $decorated)->toWorkermanResponse());
        } catch (RateLimitException $e) {
            // SV-4.15(c): central 429 mapping for any rate-limiter trip that
            // bubbles out of dispatch (e.g. the existing login limiter in
            // AuthManager/DbLoginRateLimitStore, which no controller catches —
            // previously it fell through to the generic 500 below with no
            // Retry-After). Emit the shared canonical envelope so the Workerman
            // and the (since-excised) Application::run() paths were identical
            // (the CGI twin public/index.php died in S171; run() itself was
            // removed dead by review minor 5 — this catch is now the sole
            // producer of the canonical envelope).
            //
            // SV-4.15 F4: route the 429 through the SAME CORS + security-header +
            // compression decoration the success branches use. A cross-origin XHR
            // needs the CORS headers to even READ the 429 (and its Retry-After);
            // without them the browser surfaces an opaque network error instead of
            // the rate-limit signal. CORS-decorate only when $request is available.
            $responseStatus = 429;
            $rateResponse = Application::rateLimitResponse($e);
            $rateCors = CorsManager::fromEnv();
            if ($request instanceof Request) {
                $rateResponse = $rateCors->decorate($request, $rateResponse);
            }
            // SV-4.15 F4 (W4 shape): the 429 reuses the SAME per-worker
            // decorator as the success branches — settings values are read
            // live inside decorate(), so this is identical to the old
            // "rebuild locally" behavior while additionally honouring the
            // two security keys, and stays robust even if the throw beat
            // the in-try assignment ($request alone gates the CORS echo).
            $rateResponse = $this->securityHeaders()->decorate($rateResponse);
            $this->compressResponse($wr, $rateResponse);
            // S113 (site 3): the 429 is built outside any router — the limiter throws
            // out of dispatch — so it too had no head-only flag and shipped its JSON
            // envelope on a HEAD.
            $connection->send(self::headAware($wr, $rateResponse)->toWorkermanResponse());
        } catch (Throwable $e) {
            $responseStatus = 500;
            LoggerFactory::get(LogChannels::HTTP)->error(
                'Unhandled exception in HTTP worker',
                [
                    'exception' => $e::class,
                    'message' => $e->getMessage(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                ],
            );
            // S113 (site 4): the last-resort 500 is a raw Workerman response built by
            // hand, so it never saw Response::$headOnly and shipped its HTML body on a
            // HEAD. A crash is exactly when a desynced keep-alive connection is least
            // welcome, so it is fixed here rather than excused as an edge case.
            // M-SERVER-87: the body is the shared full 500 document; only its bytes
            // changed — the HEAD arm below still derives Content-Length from strlen.
            // M-SERVER-53 (W-min109): an /api/* crash is read by a JSON client
            // that cannot parse HTML — those paths answer the generic
            // machine-readable envelope ({'error': ...}, the router's own 500
            // family; zero new wire codes). Browsers on every other surface
            // keep the full document. Both shapes ride the identical HEAD /
            // Content-Length / decoration laws below — the branch picks only
            // the entity, never the protocol behavior.
            $isApiPath = str_starts_with((string) $wr->path(), '/api/');
            $errorBody = $isApiPath ? self::API_FALLBACK_BODY : ErrorPages::serverErrorHtml();
            $errorHeaders = ['Content-Type' => $isApiPath
                ? 'application/json; charset=utf-8'
                : 'text/html; charset=utf-8'];
            if ($wr->method() === 'HEAD') {
                $errorHeaders['Content-Length'] = (string) strlen($errorBody);
                $reply = new BodylessResponse(500, $errorHeaders);
            } else {
                $reply = new WorkermanResponse(500, $errorHeaders, $errorBody);
            }
            // M-SERVER-50's law now reaches the last-resort exit too (review
            // minor m1): the 500 was the one undecorated reply left — no
            // nosniff/CSP, and a cross-origin client could not READ the JSON
            // fallback without the ACAO echo its 403 sibling already gets.
            // Decoration runs through the identical value generators as the
            // static (:207) and CSRF-403 (:234) exits. The generators are
            // re-derived locally, because a crash may predate the in-try
            // `$cors`/`$securityHeaders` assignments; the parsed `$request` is
            // the precondition (without it the reply stays bare — a
            // pre-parse crash has no origin to echo anyway).
            if (isset($request)) {
                self::decorateRawReply($request, $reply, CorsManager::fromEnv(), $this->securityHeaders());
            }
            $connection->send($reply);
        } finally {
            // SV-4.2-disconnect: neutralise the per-connection disconnect→kill hook
            // and clear the request's cancel group now the request has fully
            // completed (the coroutine is no longer parked mid-encode; the encode,
            // if any, has already published + released). Idempotent and safe on
            // every path — including requests that returned before the hook was
            // armed. Nulling onClose is IDENTITY-GUARDED (F3): only our own armed
            // closure is cleared, so a later real socket close on this connection
            // cannot fire a stale killGroup for an already-gone encode, AND a
            // pipelined sibling request's live hook is never clobbered.
            $this->disarmDirectCancelHook($connection, $armedOnClose);

            // [DEBUG] Log request completion with duration. The duration is
            // measured (hrtime) AND formatted (round) only inside the gate —
            // $durationMs has no other reader in this scope (the metrics
            // recording below re-derives elapsed time from $startTime
            // itself), so an off-request pays neither the hrtime call nor the
            // string build. phlix-server-http-062.
            if ($httpLogger->isDebug()) {
                $durationMs = (hrtime(true) - $startTime) / 1_000_000.0;
                $httpLogger->debug(
                    "HttpHandler.__invoke END {$wr->method()} {$wr->path()}"
                    . " [uid={$requestUid}] [status={$responseStatus}]"
                    . " [duration=" . round($durationMs, 2) . "ms]"
                );
            }

            // Record on EVERY path — success, early return, or exception. Uses the
            // always-defined Workerman request ($wr) for method/route so a throw in
            // Request::fromWorkerman() above cannot leave $request undefined here.
            $this->recordRequestMetrics(
                $connection,
                $wr,
                $responseStatus,
                $startTime,
                $startBytesRead,
                $startBytesWritten,
            );

            // once-012 companion: the identity dies WITH the request — a
            // keep-alive sibling on this worker must never inherit (or be
            // attributed to) a finished request's id/user.
            Context::set(StructuredLogger::CONTEXT_REQUEST_ID, null);
            Context::set(StructuredLogger::CONTEXT_USER_ID, null);
        }
    }

    /**
     * Arm the per-connection direct-LAN disconnect→kill hook for this request
     * (SV-4.2-disconnect).
     *
     * Mints a unique per-request cancel id, publishes it as the request's cancel
     * group (via {@see RequestContext::setCancelGroup()} — the same
     * {@see RequestContext::KEY_RELAY_CANCEL_GROUP} key
     * {@see \Phlix\Media\Transcoding\TranscodeManager::produceSegment()} reads,
     * so a segment encode launched during dispatch is registered under this id
     * with no extra wiring), and sets a per-connection `onClose` that kills that
     * group when the socket closes. Because `start.php` wires only the worker's
     * `onMessage` (no worker-level `onClose`), setting the per-connection hook
     * clobbers nothing. Idempotently torn down by {@see disarmDirectCancelHook()}
     * in the caller's `finally`.
     *
     * The kill closure calls {@see SegmentProcessRegistry::killGroup()}. That is a no-op when
     * nothing is registered under the id (every non-streaming request). When a tracked encode
     * is registered, it sends SIGTERM and takes one `/proc` scan of the group, per tracked key.
     * It never waits: the SIGKILL escalation runs later from the watchdog timer (blocking-IO
     * Exception 12 lists the scan). It is waiter-aware (Chunk 1), so a piggybacking peer still
     * waiting on the same segment defers the kill.
     *
     * @param TcpConnection $connection The live connection for this request.
     *
     * @return string The minted cancel id (returned for tests / observability).
     */
    private function armDirectCancelHook(TcpConnection $connection): string
    {
        $id = self::mintDirectCancelId();
        RequestContext::setCancelGroup($id);

        /** @var SegmentProcessRegistry $registry */
        $registry = $this->container->get(SegmentProcessRegistry::class);
        $connection->onClose = static function () use ($registry, $id): void {
            $registry->killGroup($id);
        };

        return $id;
    }

    /**
     * Tear down the direct-LAN disconnect→kill hook after the request completes
     * (SV-4.2-disconnect).
     *
     * Clears the request's (per-coroutine) cancel group unconditionally, then
     * nulls the per-connection `onClose` ONLY when it is still the exact closure
     * THIS request armed (F3 identity guard). This restores the worker default so
     * a later real socket close on a keep-alive connection cannot fire a stale
     * {@see SegmentProcessRegistry::killGroup()} for an already-gone encode, while
     * NOT clobbering a pipelined sibling request's live hook: if a 2nd request is
     * delivered on the same connection while a 1st is parked mid-encode, the 1st's
     * armed closure differs from `$armed` here, so it is left intact. When this
     * request never armed (an early return before the arm site), `$armed` is null
     * and the identity check is a safe no-op. Fails safe either way — a missed
     * null is at worst a stale hook the next arm overwrites.
     *
     * @param TcpConnection $connection The connection whose hook to reset.
     * @param mixed         $armed      The onClose closure this request armed
     *                                  (null when it never armed).
     */
    private function disarmDirectCancelHook(TcpConnection $connection, mixed $armed): void
    {
        RequestContext::clearCancelGroup();
        if ($connection->onClose === $armed) {
            $connection->onClose = null;
        }
    }

    /**
     * Mint a per-request unique direct-LAN cancel id (SV-4.2-disconnect).
     *
     * Uses the per-worker monotonic {@see $directCancelSeq} so the id is unique
     * across BOTH concurrent connections AND sequential keep-alive requests on
     * one connection — the property `spl_object_id($connection)` lacks (it
     * repeats across sequential requests reusing a connection object). Prefixed
     * to keep it visually distinct from a relay channel id.
     *
     * @return string The minted id, e.g. `"dl-42"`.
     */
    private static function mintDirectCancelId(): string
    {
        return self::DIRECT_CANCEL_PREFIX . (string) (++self::$directCancelSeq);
    }

    /**
     * Record the just-completed request into the metrics subsystem.
     *
     * No-op when metrics is absent/disabled. Computes the per-request byte deltas
     * from the connection counters and the monotonic duration, and records against
     * the low-cardinality route template (see {@see routeTemplate()}) plus the real
     * captured HTTP status. Method/path come from the Workerman request, which is
     * always in scope in the caller's `finally` even if request parsing threw.
     *
     * `$startTime` is a {@see hrtime()} nanosecond reading (monotonic — see the
     * capture in {@see self::__invoke()}); duration is derived in nanosecond
     * integer space and only then converted to milliseconds, so a long-running
     * worker's large hrtime values keep full sub-millisecond precision.
     */
    private function recordRequestMetrics(
        TcpConnection $connection,
        WorkermanRequest $wr,
        int $status,
        int $startTime,
        int $startBytesRead,
        int $startBytesWritten,
    ): void {
        if ($this->metrics === null || !$this->metrics->isEnabled()) {
            return;
        }
        $bytesIn = (int) max(0, $connection->bytesRead - $startBytesRead);
        $bytesOut = (int) max(0, $connection->bytesWritten - $startBytesWritten);
        $elapsedMs = (hrtime(true) - $startTime) / 1_000_000.0;
        $this->metrics->recordRequest(
            $wr->method(),
            self::routeTemplate($wr->path()),
            $status,
            $elapsedMs,
            $bytesIn,
            $bytesOut,
        );
    }

    /**
     * Collapse a concrete request path into a low-cardinality route template.
     *
     * The per-route rollup (`metrics_route_rollup`) groups by (method, route);
     * recording the raw path lets every distinct uuid / numeric id / asset hash
     * mint its own row and exhaust the route-cardinality cap, folding every real
     * endpoint into "__other__". Replacing variable-looking segments with "{id}"
     * keeps `/api/v1/media/<uuid>/stream` as `/api/v1/media/{id}/stream` so the
     * slow-call table and per-route timings stay meaningful. Path only — Workerman's
     * `$wr->path()` never carries the query string.
     */
    private static function routeTemplate(string $path): string
    {
        if ($path === '' || $path === '/') {
            return '/';
        }
        $segments = explode('/', $path);
        foreach ($segments as $i => $segment) {
            if ($segment !== '' && self::isVariableSegment($segment)) {
                $segments[$i] = '{id}';
            }
        }
        return implode('/', $segments);
    }

    /**
     * Whether a single path segment looks like a variable (id / hash / token)
     * rather than a stable route word — used by {@see routeTemplate()}.
     *
     * Collapses a purely numeric id, a canonical UUID, or any 8+ character token
     * carrying BOTH a letter and a digit (hex object ids, Vite asset fingerprints,
     * urlencoded names) — EXCEPT a plain word whose alphabetic stem carries a
     * trailing run of only 1-2 digits. Such a word ("systeminfo2", "dashboard2",
     * "settings99", in any case) is a stable endpoint, not a variable, so it stays
     * verbatim even past the 8-char line (phlix-server-http-090: the bare
     * letter+digit-over-8 test templated such words to "{id}", minting a fresh
     * cardinality label per real route). A tail of 3+ digits is an id, not a
     * version: "media1234567" and "deadbeef00112233" collapse. Short stable words
     * never collapse either, but by two different routes: one with a 1-2 digit
     * tail ("v1") returns at the carve-out, while "api", "media" and "s01e02"
     * fall through and are saved by the over-8 length test.
     */
    private static function isVariableSegment(string $segment): bool
    {
        if (ctype_digit($segment)) {
            return true;
        }
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $segment) === 1) {
            return true;
        }
        // A plain word with a trailing VERSION digit run — 1 or 2 digits — is a
        // route name, not an id: "systeminfo2" must survive templating verbatim.
        // The run is BOUNDED on purpose. An unbounded `[0-9]*` also swallows
        // genuinely id-shaped tokens, so "deadbeef00112233" and "media1234567"
        // stopped collapsing and minted raw cardinality labels — the opposite of
        // what this rule exists to prevent.
        //
        // The case is folded in (`i`) because the two case spellings of one route
        // word must land on ONE rollup row, not two.
        //
        // WHY NOT THE FINDING'S LITERAL CURE: phlix-server-http-090 asks to
        // "require the segment to look like an id (uuid/hex/numeric) before
        // templating". That shape is not implementable against this corpus — it
        // reddens the pre-existing Vite fingerprint row, since
        // "index-DaB12cd3.js" is neither uuid-, hex- nor numeric-shaped. The
        // letter+digit catch-all therefore has to stay and the carve-out is
        // tightened instead (S-http-045 r1: the allowlist mutant fails, the
        // bounded-window mutant passes). A future reader tempted to invert the
        // rule back to the seat's wording will break that pin.
        if (preg_match('/^[a-z]+[0-9]{1,2}$/i', $segment) === 1) {
            return false;
        }
        return strlen($segment) >= 8
            && preg_match('/[A-Za-z]/', $segment) === 1
            && preg_match('/\d/', $segment) === 1;
    }

    /**
     * Serve a file directly from public/ if the request path maps to
     * one. Returns null when no static file matches and the request
     * should fall through to the dynamic dispatcher.
     */
    private function serveStatic(WorkermanRequest $wr): ?WorkermanResponse
    {
        $path = $wr->path();
        if ($path === '' || $path === '/' || str_starts_with($path, '/api/')) {
            return null;
        }
        // No `..` traversal — realpath() canonicalises and must stay under public/.
        $candidate = $this->publicRoot . $path;
        $real = realpath($candidate);
        if ($real === false) {
            return null;
        }
        if (!str_starts_with($real, $this->publicRoot . DIRECTORY_SEPARATOR)) {
            return null;
        }
        if (!is_file($real)) {
            return null;
        }
        // Never serve PHP source files raw, and (R20-03) never serve source
        // maps or Smarty template sources: the Vite build emits
        // public/assets/app/**/*.js.map carrying the SPA's full TypeScript via
        // sourcesContent (build artifacts for tooling, not client-facing), and
        // public/templates/emails/newsletter.tpl is the email template read
        // SERVER-side by path via Smarty (NewsletterGenerator), never over
        // HTTP. Denied on the jailed realpath so a case trick or symlink can't
        // smuggle one back in; the request falls through to the dispatcher
        // exactly like the pre-existing php deny above.
        if (in_array(strtolower((string) pathinfo($real, PATHINFO_EXTENSION)), self::DENIED_STATIC_EXTENSIONS, true)) {
            return null;
        }
        $headers = ['Content-Type' => self::mimeFor($real)];
        // The Vite-built web-ui bundle under /assets/app/** has content-hashed
        // filenames (e.g. index-DaB12cd3.js): the bytes for a given URL never
        // change, so it is safe to cache forever. `immutable` also tells browsers
        // not to revalidate on reload.
        //
        // Gated on the RESOLVED/jailed `$real` path (not the raw `$path` request
        // string) so a traversal-style URL that merely *starts with* `/assets/app/`
        // but resolves outside that directory (e.g. `/assets/app/../foo.js`) cannot
        // get tagged immutable — mirrors the jail check two lines above this method
        // already performs on `$real`.
        //
        // The directory gate alone was not enough (minors M-SERVER-49): the same
        // tree also carries UNHASHED residents whose bytes DO change across
        // releases — the raw SPA shell `index.html` (reachable via the side-door
        // URL `GET /assets/app/index.html`; a year of `immutable` there pins a
        // pre-`window.__PHLIX__`-injection document and is a stale-bundle boot
        // trap on the next upgrade), `.vite/manifest.json`, and any publicDir
        // copy. The tag now rides the Vite naming law itself: exactly one
        // `-<8-char url-safe hash>` segment before the final extension. Anything
        // else in the tree fails CLOSED to the house revalidating default
        // (`no-cache`, same value Response::html seeds) — freshness is never the
        // casualty of an unknown name.
        $assetsAppRoot = $this->publicRoot . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'app'
            . DIRECTORY_SEPARATOR;
        if (str_starts_with($real, $assetsAppRoot)) {
            $headers['Cache-Control'] = preg_match('/-[A-Za-z0-9_-]{8}\.[A-Za-z0-9]+$/', basename($real)) === 1
                ? 'public, max-age=31536000, immutable'
                : 'no-cache';
        } else {
            // Review minor 3: residents of the public root OUTSIDE the Vite tree
            // (`public/assets/{css,images,js}` era files, favicon, robots) rode
            // heuristic date-math caching with no policy at all — stale-after-
            // deploy risk with no validator conversation. They now get the same
            // fail-closed revalidating default the unhashed members of /assets/app
            // already receive; `Last-Modified` (set below) is the validator. The
            // hashed bundle keeps its strictly stronger immutable tag.
            $headers['Cache-Control'] = 'no-cache';
        }

        // minors M-SERVER-51 (W-min105): the docker images run the worker bare on
        // :8096 with no edge proxy, so the static Vite bundle — measured corpus
        // 2,222,920 bytes raw vs 697,478 gzipped — used to cross the wire plain
        // `text/javascript` with no `Content-Encoding` whenever nobody in front
        // compressed it. When this request negotiates the gzip variant, the reply
        // is a BUFFERED encoded one; the decision keys only on (method, request
        // headers, file), so a GET and a HEAD of the same request shape always
        // agree — the S113 parity law (a HEAD advertises exactly the
        // Content-Length its GET would ship) holds per negotiating client.
        $gzipped = $this->staticGzipVariant($real, $wr, $headers['Content-Type']);
        if ($gzipped !== null) {
            // The variant's entity-headers, set for BOTH verbs so the HEAD
            // describes exactly what the negotiating GET ships (the dispatch
            // arms do the same: compressResponse decorates the HEAD before
            // headAware strips its body — HttpHandlerHeadNoBodyTest pins it).
            $headers['Content-Encoding'] = 'gzip';
            $headers['Vary'] = self::mergeVaryAcceptEncoding(
                self::headerLookup($headers, 'Vary'),
            );
            $headers['Content-Length'] = (string) strlen($gzipped);
            if ($wr->method() === 'HEAD') {
                $headers['Accept-Ranges'] = 'bytes';
                $mtime = filemtime($real);
                if ($mtime !== false) {
                    $headers['Last-Modified'] = gmdate('D, d M Y H:i:s', $mtime) . ' GMT';
                }

                return new BodylessResponse(200, $headers);
            }

            return new WorkermanResponse(200, $headers, $gzipped);
        }

        // S113 (site 1): this method had NO method check of any kind, so a
        // `HEAD /assets/app/index-*.js` went through withFile() and Workerman
        // streamed the entire file — RFC 9110 §9.3.2 forbids that body, and a
        // header-only client leaves every one of those bytes buffered, desyncing the
        // next reply on the keep-alive connection.
        //
        // The HEAD arm reproduces the header set a GET would have carried rather
        // than reusing withFile(): `Content-Length` / `Accept-Ranges` are derived
        // inside FileBodySender::send() (the path every file-backed reply takes
        // through emit()), and `Last-Modified` inside `createHeadForFile()`, and
        // BOTH of those are reached only by actually streaming the file. Naming the values here keeps the reply
        // truthful about the entity — Content-Length is the file's real size, never
        // 0 (for the gzip-negotiated client the variant branch above already
        // returned the compressed length, so each reader gets the length the
        // matching GET would ship) — while opening nothing.
        if ($wr->method() === 'HEAD') {
            // phlix-server-http-035 (S-http-027): filesize() returns FALSE, not 0,
            // when the stat fails, and `(string) false` is the empty string — the
            // HEAD went out with a blank Content-Length. The is_file() gate above
            // cannot be the last word because this worker lives across requests and
            // PHP's per-process stat cache can answer it for an inode another process
            // has since removed, so the size is measured past that cache (the
            // FileBodySender::send() discipline, with the @ silencing the warning for
            // exactly that vanished file) and the fast path DECLINES when it cannot be
            // measured — the same answer a missing file gets, so the dispatcher
            // replies and no invented length ever reaches the wire.
            clearstatcache(true, $real);
            $size = @filesize($real);
            if ($size === false) {
                return null;
            }
            $headers['Content-Length'] = (string) $size;
            $headers['Accept-Ranges'] = 'bytes';
            $mtime = filemtime($real);
            if ($mtime !== false) {
                $headers['Last-Modified'] = gmdate('D, d M Y H:i:s', $mtime) . ' GMT';
            }

            return new BodylessResponse(200, $headers);
        }

        $resp = new WorkermanResponse(200, $headers);
        $resp->withFile($real);
        return $resp;
    }

    /**
     * Put one reply on the wire.
     *
     * A file-backed reply ({@see Response::withFile()}, i.e. `$reply->file` set) goes to
     * {@see FileBodySender::send()}, which writes the header block once and then streams
     * the body in bounded chunks with backpressure. Every other reply goes to
     * `$connection->send()` unchanged, so Workerman's default Http protocol still encodes
     * it. A HEAD never reaches the file branch: it is answered by {@see BodylessResponse}.
     *
     * @param TcpConnection $connection The client connection.
     * @param WorkermanResponse $reply  The reply built by one of this handler's arms.
     */
    private static function emit(TcpConnection $connection, WorkermanResponse $reply): void
    {
        if ($reply->file !== null) {
            FileBodySender::send($connection, $reply);
            return;
        }

        $connection->send($reply);
    }

    /**
     * Make a reply built OUTSIDE any router conformant for a `HEAD` request (S113).
     *
     * {@see \Phlix\Server\Http\Router::markHeadOnly()} covers everything the routers
     * return, but two branches of {@see self::__invoke()} never reach a router at
     * all — the page-rendering fall-through ({@see self::dispatch()}: the SPA shell,
     * the legacy redirects and the then-bare `404 - Page not found` fragment) and the
     * {@see RateLimitException} 429, which is built in the catch block after the
     * limiter threw *through* the router. Both therefore shipped a body on a `HEAD`,
     * which RFC 9110 §9.3.2 forbids: a header-only client leaves those bytes
     * buffered and reads the NEXT reply on the keep-alive connection at the wrong
     * offset.
     *
     * Delegates to {@see Response::asHeadReply()}, so the body is dropped while the
     * `Content-Length` the equivalent `GET` would have returned is kept — never
     * replaced by `Content-Length: 0`. A non-`HEAD` reply is returned untouched, so
     * this can never make a GET claim a stale length.
     *
     * Call it AFTER {@see self::compressResponse()}: gzipping rewrites both the body
     * and its `Content-Length`, and the length a `HEAD` must advertise is the one
     * the equivalent `GET` would have shipped, i.e. the compressed size.
     *
     * @param WorkermanRequest $wr       The live request (only its method is read).
     * @param Response         $response The reply about to be encoded.
     * @return Response The same instance, for use in a `send()` expression.
     */
    private static function headAware(WorkermanRequest $wr, Response $response): Response
    {
        if ($wr->method() !== 'HEAD') {
            return $response;
        }

        return $response->asHeadReply();
    }

    /**
     * Apply the SAME security-header + CORS value sets the dispatched branches
     * use to a reply built as a raw Workerman response (minors M-SERVER-50).
     *
     * The guards that make this safe to call unconditionally:
     *  - both value generators are keyed on the REPLY's existing headers, so an
     *    arm that already set one of them keeps its own value (caller wins);
     *  - CORS emission additionally requires an exactly-allowlisted `Origin`,
     *    and with the empty default allowlist it emits nothing, byte-for-byte;
     *  - nothing here buffers or re-encodes: a `withFile()` stream reply stays
     *    a stream reply and a {@see BodylessResponse} stays head-only (S113).
     *
     * @param Request         $request         The parsed request (`Origin` read).
     * @param WorkermanResponse $reply         The raw reply about to be sent.
     * @param CorsManager     $cors            This request's CORS decorator.
     * @param SecurityHeaders $securityHeaders This worker's security decorator.
     */
    private static function decorateRawReply(
        Request $request,
        WorkermanResponse $reply,
        CorsManager $cors,
        SecurityHeaders $securityHeaders,
    ): void {
        /** @var array<string, string> $existing */
        $existing = [];
        foreach ($reply->getHeaders() as $name => $value) {
            if (is_string($name) && is_string($value)) {
                $existing[$name] = $value;
            }
        }

        foreach ($securityHeaders->headerValues($existing) as $name => $value) {
            $reply->header($name, $value);
        }
        foreach ($cors->headerValues($request, $existing) as $name => $value) {
            $reply->header($name, $value);
        }
    }

    /**
     * Apply `Content-Encoding: gzip` to a text/JSON/HTML response when the client
     * advertises gzip support and the body is worth compressing. Mutates the
     * {@see Response} in place; a no-op for anything it must not touch.
     *
     * This is deliberately conservative and NEVER compresses media/streaming
     * responses. Two independent guards keep the streaming surface untouched:
     *
     *  1. **File-backed responses are skipped outright** (`filePath !== null`).
     *     Every HLS/DASH playlist AND segment is streamed via
     *     {@see Response::withFile()} (see {@see TranscodeFileServer}), and
     *     direct-play byte ranges / avatars are served as raw
     *     {@see WorkermanResponse}s that never reach this method at all — so no
     *     media body is ever present here to compress.
     *  2. **Content-Type must be on a strict text allowlist**
     *     ({@see self::isCompressibleType()}). Image/audio/video/`octet-stream`
     *     and the HLS `application/vnd.apple.mpegurl` / DASH `application/dash+xml`
     *     playlist types are all absent, so even a hypothetical buffered media
     *     body would not match.
     *
     * Additionally skips bodies already carrying a `Content-Encoding`, empty
     * bodies, bodies below {@see self::GZIP_MIN_BYTES}, and clients that don't
     * send `Accept-Encoding: gzip`. On success it sets `Content-Encoding: gzip`,
     * appends `Accept-Encoding` to `Vary` (so shared caches key correctly), and
     * refreshes `Content-Length` to the compressed size.
     */
    private function compressResponse(WorkermanRequest $wr, Response $response): void
    {
        // Guard 1: file-backed responses stream via withFile() — never buffer or
        // compress them. This single check excludes the whole HLS/DASH/media surface.
        if ($response->filePath !== null || $response->body === '') {
            return;
        }
        // Don't double-encode an already-encoded body.
        if (self::headerLookup($response->headers, 'Content-Encoding') !== null) {
            return;
        }
        // Not worth compressing below the threshold.
        if (strlen($response->body) < self::GZIP_MIN_BYTES) {
            return;
        }
        // Guard 2: only known text-based representations.
        if (!self::isCompressibleType(self::headerLookup($response->headers, 'Content-Type'))) {
            return;
        }
        // Honour the client's declared support.
        $accept = $wr->header('accept-encoding');
        if (!is_string($accept) || stripos($accept, 'gzip') === false) {
            return;
        }
        $gzipped = gzencode($response->body, 6);
        if ($gzipped === false || strlen($gzipped) >= strlen($response->body)) {
            // Compression failed or didn't help — leave the plain body in place.
            return;
        }

        // Drop any stale Content-Length (case-insensitively) before setting the new
        // one, so framing matches the compressed body regardless of header casing.
        foreach (array_keys($response->headers) as $name) {
            if (strcasecmp($name, 'Content-Length') === 0) {
                unset($response->headers[$name]);
            }
        }
        $response->body = $gzipped;
        $response->headers['Content-Encoding'] = 'gzip';
        $response->headers['Vary'] = self::mergeVaryAcceptEncoding(
            self::headerLookup($response->headers, 'Vary'),
        );
        $response->headers['Content-Length'] = (string) strlen($gzipped);
    }

    /**
     * The gzip variant of a static file for THIS request, or null when the plain
     * streamed reply is the right answer (minors M-SERVER-51, W-min105).
     *
     * Deliberate symmetry with {@see self::compressResponse()} — same encoder
     * level, same floor, same "only if it actually shrinks" rule, same
     * `Accept-Encoding: gzip` substring check — plus one guard that path does
     * not need: an upper size ceiling ({@see self::GZIP_MAX_STATIC_BYTES}),
     * because here the bytes must be read into memory while the dispatched-arm
     * bodies were already buffered by their producer. File-backed dispatch
     * streams still decline compression upstream (guard 1 there), so this is the
     * ONLY place a file-backed reply may be encoded, and it replaces the stream
     * with an explicit body + Content-Length instead of `withFile()`.
     *
     * The decision reads only (method, request headers, file fingerprint), so
     * it is deterministic per request shape: a HEAD and a GET from the same
     * client compute the same variant and the same length — the S113 parity law
     * the docblock of {@see self::headAware()} states for the dispatch arms
     * holds here too.
     *
     * phlix-server-http-005: the (path, size, mtime) fingerprint keys a
     * per-worker memo ({@see self::$gzipVariants}), so a second call on an
     * unchanged file neither re-reads nor re-encodes — it returns the stored
     * variant (or the stored null declination) directly. A rewrite moves the
     * fingerprint, missing the memo and recomputing; the decision itself is
     * unchanged, so HEAD/GET parity is preserved.
     */
    private function staticGzipVariant(string $real, WorkermanRequest $wr, string $contentType): ?string
    {
        // Only these two verbs have a variant-parity contract to keep honest;
        // anything else falls through to the pre-existing stream behaviour.
        $method = $wr->method();
        if ($method !== 'GET' && $method !== 'HEAD') {
            return null;
        }
        $accept = $wr->header('accept-encoding');
        if (!is_string($accept) || stripos($accept, 'gzip') === false) {
            return null;
        }
        if (!self::isCompressibleType($contentType)) {
            return null;
        }
        $size = filesize($real);
        if ($size === false || $size < self::GZIP_MIN_BYTES || $size > self::GZIP_MAX_STATIC_BYTES) {
            return null;
        }

        $mtime = filemtime($real);
        if ($mtime !== false) {
            $key = $real . '|' . $size . '|' . $mtime;
            if (array_key_exists($key, $this->gzipVariants)) {
                /** @var string|null $memo */
                $memo = $this->gzipVariants[$key];

                return $memo;
            }
        } else {
            // No readable mtime: fall through to a one-shot compute, storing
            // nothing (there is no fingerprint to key a later hit on).
            $key = '';
        }

        $raw = @file_get_contents($real);
        if ($raw === false) {
            $this->rememberGzipVariant($key, null);

            return null;
        }
        $gzipped = gzencode($raw, 6);
        if ($gzipped === false || strlen($gzipped) >= strlen($raw)) {
            // Compression failed or did not help — the plain stream stays.
            $this->rememberGzipVariant($key, null);

            return null;
        }

        $this->rememberGzipVariant($key, $gzipped);

        return $gzipped;
    }

    /**
     * Store one static-gzip memo entry, clearing the bounded map at the
     * documented ceiling (phlix-server-http-005).
     *
     * An empty $key marks an un-fingerprintable (no-mtime) file, which is
     * deliberately never memoised.
     */
    private function rememberGzipVariant(string $key, ?string $variant): void
    {
        if ($key === '') {
            return;
        }
        if (!array_key_exists($key, $this->gzipVariants) && count($this->gzipVariants) >= self::GZIP_MEMO_ENTRIES) {
            $this->gzipVariants = [];
        }
        $this->gzipVariants[$key] = $variant;
    }

    /**
     * Whether a Content-Type header value names a text-based, compression-friendly
     * representation. Strict allowlist: any `text/*` plus a fixed set of textual
     * `application/*` (and SVG) types. Every media/binary type — images, audio,
     * video, `application/octet-stream`, and crucially the HLS
     * `application/vnd.apple.mpegurl` and DASH `application/dash+xml` playlist
     * types — is intentionally absent, so streaming responses can never match.
     */
    private static function isCompressibleType(?string $contentType): bool
    {
        if ($contentType === null) {
            return false;
        }
        // Strip any parameters (e.g. "; charset=utf-8") and normalise.
        $base = strtolower(trim(explode(';', $contentType, 2)[0]));
        if ($base === '') {
            return false;
        }
        if (str_starts_with($base, 'text/')) {
            return true;
        }
        return in_array($base, [
            'application/json',
            'application/javascript',
            'application/xml',
            'application/manifest+json',
            'application/ld+json',
            'application/rss+xml',
            'application/atom+xml',
            'image/svg+xml',
        ], true);
    }

    /**
     * Case-insensitive lookup into a {@see Response} header map. Different producers
     * store headers as `Content-Type` or `content-type`; this normalises the read.
     *
     * @param array<string, string> $headers
     */
    private static function headerLookup(array $headers, string $name): ?string
    {
        foreach ($headers as $key => $value) {
            if (strcasecmp($key, $name) === 0) {
                return $value;
            }
        }
        return null;
    }

    /**
     * Merge `Accept-Encoding` into an existing `Vary` header value without
     * duplicating it. Returns the canonical `Accept-Encoding` when there is no
     * prior value.
     */
    private static function mergeVaryAcceptEncoding(?string $existing): string
    {
        if ($existing === null || trim($existing) === '') {
            return 'Accept-Encoding';
        }
        foreach (explode(',', $existing) as $token) {
            if (strcasecmp(trim($token), 'Accept-Encoding') === 0) {
                return $existing;
            }
        }
        return $existing . ', Accept-Encoding';
    }

    /**
     * The transport-neutral pre-router image endpoints (S238).
     *
     * Memoised per WORKER, not per request: {@see PreRouterFastPaths} holds two
     * readonly, stateless storage collaborators and no request state, so caching
     * it here is a bounded per-worker singleton rather than the leaking
     * `static` this codebase forbids. The storages come from the container on
     * first use — the same resolution the deleted `serveArtwork()` /
     * `serveUserAvatar()` did inline on every matching request.
     */
    private function fastPaths(): PreRouterFastPaths
    {
        if ($this->fastPaths !== null) {
            return $this->fastPaths;
        }

        $artworkStorage = $this->container->get(ArtworkStorage::class);
        $avatarStorage = $this->container->get(AvatarStorage::class);

        if (!$artworkStorage instanceof ArtworkStorage || !$avatarStorage instanceof AvatarStorage) {
            // Loud, not silent: degrading to "no fast paths" would restore exactly
            // the 404 S238 removed, and would do it invisibly.
            throw new \RuntimeException(
                'HttpHandler cannot serve artwork/avatars: the container did not yield the image storages.',
            );
        }

        // S301: the container goes along so the stream branch can resolve its
        // heavier collaborators (ItemRepository, RatingGate, stream-limit
        // services) lazily — exactly as the deleted private serveMediaStream()
        // did — instead of every request paying for them.
        return $this->fastPaths = new PreRouterFastPaths($artworkStorage, $avatarStorage, $this->container);
    }

    /**
     * The per-worker security-header decorator (W4).
     *
     * The {@see SecurityHeadersPolicy} comes from the container so both
     * settings-backed values reach every response — including the 429 branch,
     * which shares this instance. A container WITHOUT the binding (hand-built
     * test doubles, trimmed boots) falls back to the policy's shipped
     * constants, which are exactly the hardcoded values this file emitted
     * before the keys existed: the fallback is the historical SAFE pair, not
     * a downgrade, so it may be silent. With the binding present, a store
     * that throws at BUILD time degrades inside the policy itself (per-read
     * defaults), never here.
     */
    private function securityHeaders(): SecurityHeaders
    {
        if ($this->securityDecorator !== null) {
            return $this->securityDecorator;
        }

        try {
            $policy = $this->container->get(SecurityHeadersPolicy::class);
        } catch (\Throwable) {
            $policy = null;
        }

        return $this->securityDecorator = new SecurityHeaders(
            $policy instanceof SecurityHeadersPolicy ? $policy : null
        );
    }

    /**
     * Best-guess Content-Type for a file we're about to serve.
     *
     * Storage moved to the estate-wide {@see \Phlix\Common\Fs\Mime} table
     * (E-17); this is the static server's view of it and its answer chain is
     * unchanged: web-extension hit first — `mime_content_type()` sniffs file
     * content via libmagic and returns `text/plain` for any text format, so
     * CSS, JS, SVG, and JSON would all be mis-typed by the browser if we
     * trusted it — then libmagic for everything not in the map (good for
     * images / archives), finally the safe binary default. Every resolved
     * value is frozen leg-by-leg by `MimePinMatrixTest`.
     */
    private static function mimeFor(string $path): string
    {
        return Mime::responseTypeForFile($path);
    }

    /**
     * Dispatch the page-rendering routes that aren't registered on the
     * {@see Application} router. The Application router owns every
     * `/api/*`, `/health`, `/.well-known`, `/hls/*`, `/dash/*`,
     * `/stream/*`, `/opds/*` and the browser-form `/auth/login` style
     * aliases — `__invoke()` tries it first. Anything that 404s there
     * falls through to here.
     */
    private function dispatch(Request $request): Response
    {
        $path = $request->path;

        if ($path === '/' || $path === '') {
            // The redesigned Vue SPA is the front door — send the bare root to
            // /app. Old SSR pages (/login, /library, /player/{id}, …) stay
            // reachable at their own paths.
            return $this->legacyRedirect($request, '/app');
        }
        // D-SRV-DEL: the former Smarty SSR pages are fully replaced by the Vue
        // SPA under /app — redirect the legacy paths to their /app equivalents.
        if ($path === '/login') {
            return $this->legacyRedirect($request, '/app/login');
        }
        if ($path === '/register' || $path === '/auth/register') {
            return $this->legacyRedirect($request, '/app/signup');
        }
        if ($path === '/library' || $path === '/library/') {
            return $this->legacyRedirect($request, '/app');
        }
        // Single media-item detail (legacy link target). MUST be matched before
        // the single-segment library route below.
        if (preg_match('#^/library/item/(?P<id>[^/]+)$#', $path, $m) === 1) {
            return $this->legacyRedirect($request, '/app/media/' . $m['id']);
        }
        if (preg_match('#^/player/(?P<id>[^/]+)$#', $path, $m) === 1) {
            return $this->legacyRedirect($request, '/app/player/' . $m['id']);
        }
        if (preg_match('#^/library/(?P<id>[^/]+)$#', $path, $m) === 1) {
            return $this->legacyRedirect($request, '/app/library/' . $m['id']);
        }
        if ($path === '/search') {
            // D-SRV-1: Search is now a Vue SPA — redirect legacy Smarty route
            return $this->legacyRedirect($request, '/app/search');
        }
        if ($path === '/settings') {
            return $this->legacyRedirect($request, '/app/settings');
        }
        if ($path === '/settings/security') {
            // D-SRV-2: Security settings are now a Vue SPA — redirect legacy Smarty route
            return $this->legacyRedirect($request, '/app/settings/security');
        }
        if (str_starts_with($path, '/admin/plugins')) {
            return $this->legacyRedirect($request, '/app/admin/plugins');
        }
        if ($path === '/admin/dashboard') {
            return $this->legacyRedirect($request, '/app/admin/dashboard');
        }
        if (str_starts_with($path, '/music')) {
            return $this->dispatchMusic($request, $path);
        }
        if (str_starts_with($path, '/books')) {
            return $this->dispatchBooks($request, $path);
        }
        if (str_starts_with($path, '/audiobooks')) {
            return $this->dispatchAudiobooks($request, $path);
        }
        if (str_starts_with($path, '/photo')) {
            return $this->dispatchPhoto($request, $path);
        }
        if ($path === '/app' || str_starts_with($path, '/app/')) {
            return $this->dispatchSharedUi($request);
        }
        return ErrorPages::notFound();
    }

    /**
     * Redirect a legacy page path to its `/app` SPA equivalent, carrying the
     * incoming query string through.
     *
     * The browser auth flow 302s failures to the legacy aliases with the
     * message in the query (`/login?error=…`, `/login?notice=…`,
     * `/auth/register?error=…` — AuthController); this dispatcher then maps the
     * legacy path onto the SPA route. Answering with a literal target destroyed
     * the message — a wrong password, a disabled signup and the
     * pending-approval notice all rendered as "nothing happened"
     * (review server__webux M1). The re-encode via `http_build_query()` matches
     * the pre-existing photo-redirect idiom and keeps the Location header
     * percent-clean; the separator is `&` only when the target already carries
     * a `?` — reachable in this helper's contract, though since SH-012 (the
     * music segments stopped urldecoding) no shipped caller produces such a
     * target.
     */
    private function legacyRedirect(Request $request, string $target): Response
    {
        $query = $request->query;
        if (count($query) > 0) {
            $target .= (str_contains($target, '?') ? '&' : '?') . http_build_query($query);
        }

        return (new Response())->redirect($target);
    }

    /**
     * Serve the shared Vue 3 SPA shell for `/app` + `/app/*` (Phase C).
     *
     * Reached after all specific page routes. The SPA has no auth gate here —
     * it handles authentication itself via `ApiClient` + `tokenStore`.
     * A missing bundle returns 503 with an actionable message.
     */
    private function dispatchSharedUi(Request $request): Response
    {
        // phlix-server-http-031: the controller is stateless (its constructor
        // holds only the public root), so build it once per worker instead of
        // per request — same instance memo the fast-paths field follows.
        $this->sharedUi ??= new SharedUiController($this->publicRoot);

        return $this->sharedUi->shell($request, []);
    }

    private function dispatchMusic(Request $request, string $path): Response
    {
        if ($path === '/music' || $path === '/music/albums') {
            // D-SRV-DEL: music landing is now a Vue SPA page
            return $this->legacyRedirect($request, '/app/music');
        }
        if (preg_match('#^/music/albums/(?P<name>.+)$#', $path, $m) === 1) {
            // SH-012: forward the wire-encoded segment VERBATIM. The path is
            // already percent-encoded, so the former urldecode() was a
            // double-decode: a decoded CR/LF made Workerman's Response
            // silently drop the whole Location header (dead redirect), and
            // decoded '+', '&', '?' corrupted/truncated the target. The SPA
            // route performs the one legitimate decode.
            return $this->legacyRedirect($request, '/app/music/album/' . $m['name']);
        }
        if ($path === '/music/artists') {
            // Redirect to the Vue SPA artists listing
            return $this->legacyRedirect($request, '/app/music/artists');
        }
        if (preg_match('#^/music/artists/(?P<name>.+)$#', $path, $m) === 1) {
            // SH-012: verbatim-encoded segment (see the album leg above).
            return $this->legacyRedirect($request, '/app/music/artist/' . $m['name']);
        }
        if ($path === '/music/tracks') {
            // Redirect to the Vue SPA tracks listing
            return $this->legacyRedirect($request, '/app/music/tracks');
        }
        if ($path === '/music/player') {
            // Redirect to the Vue SPA player page
            return $this->legacyRedirect($request, '/app/music/player');
        }
        return ErrorPages::notFound();
    }

    private function dispatchBooks(Request $request, string $path): Response
    {
        // phlix-server-http-001 (CRITICAL): the legacy `/books/{id}/cover`
        // and `/books/{id}/download` arms emitted raw controller bytes
        // straight from the PAGE dispatcher — anonymous GETs that bypassed
        // the auth/CSRF middleware chain gating the `/api/v1` spellings. The
        // download arm was the sharper hole: BookController::downloadBook's
        // serve-time cap is documented to no-op without a userId, so an
        // anonymous page hit collected the FULL EPUB/PDF/COMIC file bytes
        // with no rating, schedule or expiry filtering at all. The router
        // already serves the gated API paths (/api/v1/books/{id}/cover and
        // /api/v1/books/{id}/download), so both anonymous byte-dispatch arms
        // are deleted (the plan-recorded default posture, not a mint-check):
        // these paths now fall through to ErrorPages::notFound() below.
        if (preg_match('#^/books/(?P<id>[^/]+)/read$#', $path, $m) === 1) {
            // Redirect to the Vue SPA reader page
            return $this->legacyRedirect($request, '/app/books/' . $m['id'] . '/read');
        }
        if (preg_match('#^/books/(?P<id>[^/]+)$#', $path, $m) === 1) {
            // Redirect to the Vue SPA book detail page
            return $this->legacyRedirect($request, '/app/books/' . $m['id']);
        }
        if ($path === '/books') {
            // Redirect to the Vue SPA books listing
            return $this->legacyRedirect($request, '/app/books');
        }
        return ErrorPages::notFound();
    }

    private function dispatchAudiobooks(Request $request, string $path): Response
    {
        if (preg_match('#^/audiobooks/(?P<id>[^/]+)/read$#', $path, $m) === 1) {
            // Redirect to the Vue SPA player page
            return $this->legacyRedirect($request, '/app/audiobooks/' . $m['id'] . '/read');
        }
        if (preg_match('#^/audiobooks/(?P<id>[^/]+)$#', $path, $m) === 1) {
            // Redirect to the Vue SPA audiobook detail page
            return $this->legacyRedirect($request, '/app/audiobooks/' . $m['id']);
        }
        if ($path === '/audiobooks') {
            // Redirect to the Vue SPA audiobooks listing
            return $this->legacyRedirect($request, '/app/audiobooks');
        }
        return ErrorPages::notFound();
    }

    private function dispatchPhoto(Request $request, string $path): Response
    {
        // phlix-server-http-001 (CRITICAL): the `/photo/photos/{id}/thumbnail`
        // and `/photo/photos/{id}/full` raw byte-dispatch arms bypassed the
        // authed `/api/v1` spellings for anonymous GETs; deleted — the gated
        // router paths are the only byte servers now. These paths fall
        // through to the SPA redirects / ErrorPages::notFound() below.
        // D-SRV-10: Photo pages are now Vue SPA — redirect to /app/photo/*
        if ($path === '/photo/albums') {
            return $this->legacyRedirect($request, '/app/photo/albums');
        }
        if (preg_match('#^/photo/album/(?P<id>[^/]+)$#', $path, $m) === 1) {
            return $this->legacyRedirect($request, '/app/photo/album/' . $m['id']);
        }
        if (preg_match('#^/photo/photo/(?P<id>[^/]+)$#', $path, $m) === 1) {
            return $this->legacyRedirect($request, '/app/photo/photo/' . $m['id']);
        }
        if ($path === '/photo/slideshow') {
            return $this->legacyRedirect($request, '/app/photo/slideshow');
        }
        return ErrorPages::notFound();
    }

    /**
     * Build the CSRF-gate rejection reply for the given verb (phlix-server-http-006).
     *
     * S113 head-awareness law: a HEAD reply — whatever its status — advertises
     * the entity length its GET would ship and carries ZERO body bytes. The
     * 403 exit was the one raw exit missing that arm (the 500 and the static
     * HEADs obey it; this now mirrors the {@see self::__invoke()} 500 idiom
     * with the BodylessResponse whose caller-supplied Content-Length stays
     * authoritative).
     *
     * Reachability note, kept honest: with the shipped OriginPolicy the gate
     * currently rejects only state-changing verbs plus the GET /auth/logout
     * leg, so a HEAD 403 is defense-in-depth — the pin drives this builder
     * directly rather than smuggling a fake request through the real
     * authenticator (RequestAuthenticator is final).
     */
    private function csrfRejectReply(string $body, string $method): WorkermanResponse
    {
        $headers = ['Content-Type' => 'application/json; charset=utf-8'];
        if ($method === 'HEAD') {
            $headers['Content-Length'] = (string) strlen($body);

            return new BodylessResponse(403, $headers);
        }

        return new WorkermanResponse(403, $headers, $body);
    }
}
