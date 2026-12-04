<?php

/**
 * Phlix media server component: Hub.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub;

use Phlix\Server\Core\Application;
use Phlix\Server\Http\FastPath\PreRouterFastPaths;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\Response;
use Phlix\Server\WebPortal\WebPortalRouter;
use Psr\Container\ContainerInterface;

use function str_starts_with;

/**
 * Dispatches a synthetic HTTP request (one arriving over the relay tunnel as an
 * {@see \Phlix\Shared\Relay\RelayFrameType::HTTP_REQUEST} frame) through the
 * same local routers the Workerman HTTP daemon uses, returning a {@see Response}.
 *
 * This mirrors {@see \Phlix\Server\Workerman\HttpHandler} steps 0, 1 and 1b:
 *   0. {@see PreRouterFastPaths} — the pre-router byte endpoints
 *      (`/api/v1/artwork/{id}`, `/api/v1/users/{id}/avatar`, and since S301 the
 *      direct-play byte stream `/media/{id}/stream`) that run BEFORE the route
 *      table and are in NO route table. S238: without this step a relayed
 *      browse rendered no posters and no avatars, because `dispatch()`
 *      consulted only the two route tables and both endpoints 404'd in both of
 *      them. S301: the same move carried the media stream — without it a
 *      relayed direct-play request 404'd exactly the same way (and would 403
 *      on its stream-limit profile_not_found branch, because only the hub UUID
 *      crossed the tunnel).
 *   1. The fully-populated {@see Application} router (owns every `/api/*`,
 *      `/health`, `/.well-known`, streaming, and auth routes).
 *   1b. {@see WebPortalRouter} for any `/api/` path the Application router misses
 *       on — 404, or 405 since the M-SERVER-52 router-405 lane (the Application
 *       table owning only `DELETE /api/v1/media/{id}` must not preempt the
 *       portal's real GET route for it; the portal's answer wins when it routes,
 *       the Application's 405 wins when the portal misses too) — covering
 *       `/api/v1/libraries`, `/api/v1/media/{id}`, `/api/v1/users/me/*`.
 *
 * Static-file serving and the SSR page-rendering fall-through are intentionally
 * NOT mirrored here: the hub proxy carries JSON/browse traffic, the small
 * images browse needs (S238) and — since S301 — the direct-play byte stream.
 *
 * The DLNA surface is HARD-DENIED before dispatch — see
 * {@see self::RELAY_DENIED_PREFIXES} for why the IP allowlist cannot be trusted
 * on this transport.
 *
 * ## The two relay transports, and what normalizes on each
 *
 * Requests reach this server over the tunnel by two paths, and request
 * normalization is deliberately NOT identical on them (S-devices-004):
 *   - the JSON-envelope path (HTTP_REQUEST frames) is TERMINATED here:
 *     {@see RelayConsumer::buildRequest()} reconstitutes a Request, strips the
 *     forwarded-trust header family and the relay marker, and pins
 *     `RELAY_REMOTE_IP` before this class dispatches it;
 *   - the raw-byte pipe path (CLIENT_CONNECT/DATA frames) is NOT terminated —
 *     bytes are a live client stream and terminating would break opaque
 *     tunnelled streams (CONNECT), the only shape that legitimately rides the
 *     tunnel unframed. WebSocket handshakes ride the hub's OWN terminated
 *     WebSocket link, never this byte pipe (phlix-hub
 *     {@see \Phlix\Relay\ClientConnection::onMessage()} forwards only tunnel
 *     TYPE_DATA payloads as channel bytes). It instead passes a
 *     request-HEAD FIREWALL in {@see RelayConsumer::screenChannelPayload()}
 *     (added by S-server-devices-11): each HTTP request head spotted in the
 *     stream is checked against {@see self::isRelayDenied()} — a denied path is
 *     refused with a synthetic 404 and the channel closed — and its
 *     forwarded-trust headers ({@see RelayConsumer::isForwardedTrustHeader()})
 *     are stripped before the head is written on. The kernel TCP peer on the
 *     pipe is genuinely this host's loopback listener, so no remote-address
 *     re-pinning is needed there.
 *
 * Residual, by design: a pipe channel that has gone opaque — ONLY a CONNECT
 * tunnel, or leading bytes that can never form an HTTP request line — forwards
 * its bytes verbatim, exactly as the pipe did before the firewall existed.
 * Chunked bodies do NOT opt out (S-server-devices-11 r2, reviewer MAJOR-1):
 * they stay under scan control via tracked chunk framing (size line, data plus
 * CRLF, trailer) and the head scan re-arms at the terminating 0-chunk, so a
 * chunked head cannot smuggle forged keep-alive follow-ups past the firewall;
 * unparsable framing closes the channel fail-loud. `Upgrade:` heads likewise
 * never opt out — no producer terminates a WebSocket handshake on pipe bytes
 * (hub evidence above), so treating one as an ordinary screened head costs
 * nothing legitimate.
 *
 * @package Phlix\Hub
 * @since 0.10.0
 */
final class RelayRequestDispatcher
{
    /**
     * Path prefixes that must NEVER be reachable over the relay tunnel.
     *
     * This is the whole DLNA/UPnP surface `Application::loadCdsRoutes()` registers:
     * `/dlna/description.xml`, `/dlna/content_directory`, `/dlna/stream/{id}`,
     * `/cds/control` and `/scpd/{service}.xml`.
     *
     * ## Why a hard deny here rather than trust in the allowlist
     *
     * Those routes carry NO credentials at all — DLNA has no concept of a user —
     * so their only gate is {@see \Phlix\Server\Http\Middleware\DlnaAllowlistMiddleware},
     * whose shipped default is "loopback + RFC1918/ULA/link-local only". But
     * {@see RelayConsumer} stamps `RELAY_REMOTE_IP = '127.0.0.1'` on every frame it
     * dispatches (a relayed request has no meaningful TCP peer), and loopback is on
     * that LAN list. A request arriving from anywhere on the internet through the
     * tunnel would therefore be handed the LAN policy and admitted with no token:
     * an unauthenticated whole-library read.
     *
     * Nothing exploits that today only because phlix-hub's
     * `ServerProxyController::BROWSE_SCOPE_ALLOWLIST` happens to list no `/dlna`
     * prefix — a cross-repo, cross-process invariant that this repository's test
     * suite cannot see. Widening the hub allowlist, or adding a second tunnel
     * producer, would silently reopen it. The deny is therefore asserted HERE, on
     * the server side, where the bytes actually live: a DLNA renderer is by
     * definition on the local network and never arrives via the relay, so nothing
     * legitimate is lost.
     *
     * @var list<string>
     */
    private const RELAY_DENIED_PREFIXES = [
        '/dlna/',
        '/cds/',
        '/scpd/',
    ];

    /**
     * @param Application        $application The route-registered (un-booted) app router.
     * @param ContainerInterface $container   Container used to resolve {@see WebPortalRouter} lazily.
     * @param PreRouterFastPaths $fastPaths   The pre-router image endpoints (S238). Required rather than
     *                                        lazily resolved from `$container`: a container miss would
     *                                        otherwise degrade silently back to the 404 this step exists
     *                                        to remove.
     */
    public function __construct(
        private readonly Application $application,
        private readonly ContainerInterface $container,
        private readonly PreRouterFastPaths $fastPaths,
    ) {
    }

    /**
     * Dispatch a request and return the response.
     *
     * @param Request $request The synthetic request built from the relay frame.
     *
     * @return Response
     *
     * @since 0.10.0
     */
    public function dispatch(Request $request): Response
    {
        if (self::isRelayDenied($request->path)) {
            // Indistinguishable from "no such route", so the tunnel cannot even be
            // used to learn whether DLNA is switched on.
            return (new Response())->status(404)->text('Not found');
        }

        // S238 step 0: the pre-router image endpoints, which are in NO route
        // table. Consulted at the same pipeline position HttpHandler uses — after
        // the deny, before the router — so both transports serve them identically.
        // Null means "not one of mine" and costs two failed preg_match calls.
        $fastPath = $this->fastPaths->dispatch($request);
        if ($fastPath !== null) {
            return $fastPath;
        }

        $response = $this->application->dispatch($request);

        // M-SERVER-52 mirror of the HttpHandler chain: a 405 from the Application
        // router is a routing-table miss for THIS method, not a final answer —
        // the portal table is a separate route space that may own the path under
        // the requested method (GET /api/v1/media/{id} is the live example). Only
        // when the portal ALSO misses does the Application's 405 (path proven to
        // exist, wrong verb) become the response.
        if (
            ($response->statusCode === 404 || $response->statusCode === 405)
            && str_starts_with($request->path, '/api/')
        ) {
            $webPortalRouter = $this->container->get(WebPortalRouter::class);
            if ($webPortalRouter instanceof WebPortalRouter) {
                $portalResponse = $webPortalRouter->dispatch($request);
                $portalMiss = $portalResponse->statusCode === 404 || $portalResponse->statusCode === 405;
                if ($response->statusCode === 405 && $portalMiss) {
                    return $response;
                }

                return $portalResponse;
            }
        }

        return $response;
    }

    /**
     * Whether `$path` is part of the authless DLNA surface that must never be
     * reachable over the relay tunnel.
     *
     * Two callers share this one oracle so the deny cannot drift between the two
     * relay transports:
     *   - {@see self::dispatch()} for the JSON-envelope path
     *     ({@see \Phlix\Shared\Relay\RelayFrameType::HTTP_REQUEST} frames), which
     *     is where a relayed request used to be reachable only by this test; and
     *   - {@see \Phlix\Hub\RelayConsumer}'s raw-byte pipe firewall (added by
     *     S-server-devices-11) for the CLIENT_CONNECT/DATA path, which terminates
     *     nothing itself but scans the request line of every head it forwards.
     *
     * Matched on {@see Request::$path}, which is never URL-decoded
     * ({@see Request::fromWorkermanRequest()} takes Workerman's `path()`, i.e.
     * `parse_url()`'s output), so an encoded variant cannot decode past this test
     * into a path the router would then match. The pipe firewall applies the same
     * never-decoded rule to the target it reads off the request line, so both
     * transports deny the identical byte form. The bare `/dlna` form is included
     * because the prefix test alone would miss it.
     *
     * @param string $path Request path, query string already removed.
     */
    public static function isRelayDenied(string $path): bool
    {
        if ($path === '/dlna' || $path === '/description.xml') {
            return true;
        }

        foreach (self::RELAY_DENIED_PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
