<?php

/**
 * Phlix media server component: Server\Http\FastPath.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Server\Http\FastPath;

use Phlix\Auth\SignedUrl;
use Phlix\Auth\UserProfileManager;
use Phlix\Common\Container\DegradedBuild;
use Phlix\Common\Logger\AuditLogger;
use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Time\HttpDate;
use Phlix\Media\Library\ItemRepository;
use Phlix\Media\Library\RatingGate;
use Phlix\Media\Storage\ArtworkStorage;
use Phlix\Media\Storage\AvatarStorage;
use Phlix\Server\Http\Controllers\ByteRangeParser;
use Phlix\Server\Http\Middleware\AccessScheduleMiddleware;
use Phlix\Server\Http\Middleware\StreamLimitMiddleware;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\RequestContext;
use Phlix\Server\Http\Response;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Throwable;

use function filesize;
use function hash;
use function hrtime;
use function in_array;
use function is_file;
use function is_readable;
use function is_string;
use function json_encode;
use function pathinfo;
use function preg_match;
use function stat;
use function strtolower;
use function substr;

/**
 * The byte-serving endpoints that run BEFORE the route table, expressed
 * once in a transport-neutral form so BOTH entry points can serve them.
 *
 * ## Why this class exists (S238 + S301)
 *
 * `GET /api/v1/artwork/{id}`, `GET /api/v1/users/{id}/avatar` and
 * `GET /media/{id}/stream` used to live as private methods on
 * {@see \Phlix\Server\Workerman\HttpHandler}, invoked inline before
 * `Router::dispatch()` and registered in NO route table. That is fine for the
 * Workerman HTTP daemon, which runs those methods itself — but it made all
 * three endpoints invisible to {@see \Phlix\Hub\RelayRequestDispatcher}, which
 * only ever consults the two route tables. Measured through the real composed
 * container (345 `Application` routes + 47 `WebPortalRouter` routes), a relayed
 * request for either image path 404'd, so **relayed inline-browse could render
 * no posters and no avatars at all** (S238) — and a relayed direct-play request
 * 404'd the same way (S301), killing playback over the relay.
 *
 * ⚠ The gate was NOT the one S164 found for `/media/{id}/stream`. The two
 * image paths DO start with `/api/`, so the `WebPortalRouter` second-chance
 * fallback in `RelayRequestDispatcher::dispatch()` fires for them — and 404s
 * too, because the route is absent from both tables. There is exactly ONE gate
 * here (missing registration), where `/media/{id}/stream` has two (missing
 * registration AND the `/api/`-only fallback guard it cannot satisfy).
 *
 * ## The mechanism
 *
 * One implementation, two transports, consulted at the SAME pipeline position in
 * each:
 *
 *  - {@see \Phlix\Server\Workerman\HttpHandler::__invoke()} — after static files,
 *    authentication and the CSRF check, before the application router;
 *  - {@see \Phlix\Hub\RelayRequestDispatcher::dispatch()} — after the DLNA hard
 *    deny, before the application router.
 *
 * Because the input is {@see Request} and the output is {@see Response} (which
 * carries `filePath`, so `Response::toWorkermanResponse()` still hands the file
 * to Workerman's event-loop `withFile()` and
 * `RelayConsumer::streamFileChunks()` still chunks it over the tunnel) neither
 * transport buffers media bytes into worker memory. Returning `null` means "not
 * my request" and the caller falls through to its router exactly as before.
 *
 * ## The third fast path: `/media/{id}/stream` (S301)
 *
 * `HttpHandler::serveMediaStream()` — the direct-play byte stream — is the
 * THIRD pre-router fast path and now lives here, translated into this same
 * `?Response`-returning form, for the same reason the two image endpoints
 * moved (S238): a relayed direct-play request 404'd because the stream path is
 * in NO route table and `RelayRequestDispatcher::dispatch()` only ever
 * consulted the two route tables.
 *
 * It deliberately is NOT a peer of the two image endpoints: it carries
 * `Range`/206 handling, a concurrent-stream limit
 * ({@see self::checkStreamLimit()}) and the parental {@see RatingGate}, none of
 * which the image endpoints have. Those heavier collaborators are resolved
 * LAZILY from the container — exactly as the old `HttpHandler` method did —
 * and only once the stream pattern has matched, so the image paths never pay
 * for them and non-stream requests never touch them.
 *
 * ## Auth is unchanged, on both transports
 *
 * Each endpoint authorises inline — a resolved session (`$request->userId`) OR a
 * valid signed-URL token — exactly as it did as a private `HttpHandler` method,
 * and it is still checked BEFORE any file is stat'd or streamed. Nothing here
 * grants access that the router would have refused: these paths were never in the
 * route table, so no middleware was ever applied to them on either transport.
 *
 * The signature check is DUAL-MODE on `pid` (phlix-server-http-050, S-http-035):
 * {@see ArtworkByteResponder::rejectUnlessSigned()} reads
 * `SignedUrl::PROFILE_PARAM` from the query and folds it into the HMAC verify,
 * so a token minted bound to a profile only verifies with the same `pid`, and a
 * pid-less token (the deliberate artwork/avatar mint posture — see
 * `docs/dev/ARTWORK_AVATAR_MINT_BINDING_POSTURE.md`) only verifies without one.
 * That is why the rails already accept both legacy and bound sigs: a future
 * bound mint on these asset families rolls out zero-breakage within the TTL.
 *
 * @package Phlix\Server\Http\FastPath
 * @since 0.10.0
 */
final class PreRouterFastPaths
{
    /** `GET /api/v1/users/{id}/avatar`. */
    private const AVATAR_PATTERN = '#^/api/v1/users/([^/]+)/avatar$#';

    /** `GET /api/v1/artwork/{itemId}`. */
    private const ARTWORK_PATTERN = '#^/api/v1/artwork/([^/]+)$#';

    /**
     * The id charset the artwork/avatar storage layers tolerate (S-server-http-025).
     *
     * Both patterns above capture `([^/]+)` — any run except a slash — and both
     * storages guard their own inputs (`ArtworkStorage::itemDir()` throws
     * InvalidArgumentException outside this set; `AvatarStorage::path()`
     * concatenates raw, after which `is_file()` raises a ValueError on an
     * embedded NUL). Reaching those guards from the fast path produced a 500
     * where the router path would answer 404/400. Valid ids (UUIDs —
     * hex plus dashes) are inside this charset by construction, so the gate
     * only rejects inputs that were never resolvable: a syntactically invalid
     * id is answered with the SAME flat miss response a storage miss gets,
     * BEFORE any storage call. The storage-side guards remain as deep defence.
     */
    private const STORAGE_ID_PATTERN = '/^[A-Za-z0-9-]+$/';

    /** `GET /media/{id}/stream` — the direct-play byte stream (S301). */
    private const STREAM_PATTERN = '#^/media/(?P<id>[^/]+)/stream$#';

    /**
     * Lifetime, in nanoseconds, of a memoised direct-play ALLOW verdict (Item B).
     *
     * A seek or probe issues hundreds of Range requests for the same file; without
     * this memo each one re-ran findById() (SELECT * plus JSON decode) and the
     * profile_tags SELECTs. Accepted lag: this memo sits on top of RatingGate's own
     * 30 s filter memo, so a change to a profile's rating cap, the item's rating,
     * its tag block, or its stored path can take up to ~40 s to reach direct play
     * (10 s here plus up to 30 s in RatingGate). The short TTL keeps that stacked
     * window small; the 30 s bound is RatingGate's, not this memo's.
     */
    private const STREAM_ACCESS_TTL_NS = 10_000_000_000;

    /** Upper bound on {@see self::$streamAccessMemo}; the oldest entry is evicted past it. */
    private const STREAM_ACCESS_MEMO_MAX_ENTRIES = 2048;

    /**
     * Per-process memo of direct-play ALLOW verdicts (Item B): key
     * `mediaItemId\0effectiveProfileId\0userId` => resolved file path and the
     * `hrtime(true)` it was verified at. Only ALLOW verdicts are stored (see
     * {@see self::serveMediaStream()}); the schedule gate is NOT memoised here.
     *
     * @var array<string, array{path: string, ns: float|int}>
     */
    private array $streamAccessMemo = [];

    /**
     * The injected monotonic clock for the Item B memo, normalised to a Closure by the
     * constructor (null in production, where {@see self::nowNs()} uses hrtime(true)).
     */
    private readonly ?\Closure $clock;

    /**
     * The device bucket a bound (signed) stream with no device name is counted under
     * (see {@see self::registerDirectPlaySlot()}). A client that sends this exact value as
     * its X-Device-ID shares the bucket. That only changes which count it lands in, never
     * whether the cap applies, so no bypass follows from it.
     */
    private const UNIDENTIFIED_DEVICE_ID = 'unidentified-device';

    /**
     * @param ArtworkStorage      $artworkStorage Poster/variant store on local disk.
     * @param AvatarStorage       $avatarStorage  User avatar store on local disk.
     * @param ContainerInterface|null $container  Container for the stream path's
     *                                            heavier collaborators (S301), resolved
     *                                            lazily ONLY after the stream pattern
     *                                            matches. Optional so the image-only
     *                                            construction sites (tests, wiring) stay
     *                                            unchanged; a null container on an actual
     *                                            stream request is a loud failure, never
     *                                            a silent 404.
     * @param callable|null           $clock    Monotonic nanosecond clock for the Item B
     *                                            memo. Null (production) uses hrtime(true);
     *                                            tests inject a fake clock to exercise expiry.
     */
    public function __construct(
        private readonly ArtworkStorage $artworkStorage,
        private readonly AvatarStorage $avatarStorage,
        private readonly ?ContainerInterface $container = null,
        ?callable $clock = null,
    ) {
        $this->clock = $clock === null ? null : \Closure::fromCallable($clock);
    }

    /**
     * Serve `$request` if it is one of the pre-router byte-serving endpoints.
     *
     * @param Request     $request The request, with `$request->userId` already
     *                             resolved by the transport (the authenticator on the
     *                             HTTP daemon, the hub-validated relay user on the
     *                             tunnel).
     * @param array{arm: string, matches: array<int|string, string>}|null $arm
     *                             The arm {@see self::couldHandle()} matched for this
     *                             request (S-http-031, finding phlix-server-http-068).
     *                             When given, the serve methods consume its captures
     *                             and NEVER re-run their route pattern; when null
     *                             (standalone callers, e.g. the relay dispatcher) each
     *                             arm matches its own pattern exactly once, as before.
     *
     * @return Response|null The response, or null when the caller should fall
     *                       through to its route table.
     *
     * @since 0.10.0
     */
    public function dispatch(Request $request, ?array $arm = null): ?Response
    {
        if ($arm !== null) {
            // The three route patterns are anchored and mutually exclusive, so
            // the arm couldHandle matched is the only one that can serve this
            // path — route on it and hand the captures straight through.
            return match ($arm['arm']) {
                'avatar' => $this->serveUserAvatar($request, $arm['matches']),
                'artwork' => $this->serveArtwork($request, $arm['matches']),
                'stream' => $this->serveMediaStream($request, $arm['matches']),
                default => null,
            };
        }

        return $this->serveUserAvatar($request)
            ?? $this->serveArtwork($request)
            ?? $this->serveMediaStream($request);
    }

    /**
     * Which of these endpoints `$request` is — decided from the same
     * patterns {@see dispatch()} uses, so the two can never disagree. S-http-031
     * (finding phlix-server-http-068) widened the verdict from bool to the
     * matched arm itself: the captures are the very ones the serve methods
     * would otherwise re-derive, so passing the arm into {@see dispatch()}
     * makes each route pattern run exactly ONCE per request. Callers that
     * ignore the arm (truthiness checks) still work unchanged.
     *
     * ⚠ Not redundant with {@see dispatch()}, and not a "simplification" to
     * delete. It exists so {@see \Phlix\Server\Workerman\HttpHandler} can decide
     * whether to BUILD this collaborator at all. Before S238 the two endpoints
     * were private methods that pulled their storage out of the container only
     * once the path had already matched; a handler that eagerly resolved both
     * storages on EVERY request — including the overwhelming majority that are
     * neither — would be a behaviour change, and it would make every unrelated
     * HttpHandler caller depend on two services it has nothing to do with.
     *
     * S301 widened the gate from `GET` to `GET`/`HEAD`: the stream path's HEAD
     * probe (a player checking size before opening the stream) must reach the
     * fast stage on both transports, exactly like its GET twin.
     *
     * @param Request $request The request to classify.
     *
     * @return array{arm: string, matches: array<int|string, string>}|null The
     *         matched arm (`avatar` | `artwork` | `stream`) with its
     *         {@see preg_match()} captures, or null when this is not one of
     *         these endpoints at all.
     *
     * @since 0.10.0
     */
    public static function couldHandle(Request $request): ?array
    {
        if ($request->method !== 'GET' && $request->method !== 'HEAD') {
            return null;
        }

        if (preg_match(self::AVATAR_PATTERN, $request->path, $m) === 1) {
            return ['arm' => 'avatar', 'matches' => $m];
        }

        if (preg_match(self::ARTWORK_PATTERN, $request->path, $m) === 1) {
            return ['arm' => 'artwork', 'matches' => $m];
        }

        if (preg_match(self::STREAM_PATTERN, $request->path, $m) === 1) {
            return ['arm' => 'stream', 'matches' => $m];
        }

        return null;
    }

    /**
     * Byte-serve a user avatar image.
     *
     * GET /api/v1/users/{id}/avatar
     *
     * Authorised by: resolved session (Bearer/cookie, or the hub-validated relay
     * user) OR a valid signed-URL token (so `<img src="...">` works without an
     * Authorization header).
     *
     * A resolved session is also held to its profile's schedule window, as the artwork
     * path holds it. This route runs before the global gate, so the window is tested
     * here. A signed request carries no session and is served as before: avatar URLs are
     * minted without a profile binding ({@see AvatarStorage}), so there is no window to
     * test on that path.
     *
     * @param Request                              $request  The request to match and serve.
     * @param array<int|string, string>|null       $matches  Captures from
     *                                                       {@see self::couldHandle()};
     *                                                       null re-derives them
     *                                                       here (once).
     *
     * @return Response|null Null when this is not an avatar request.
     */
    private function serveUserAvatar(Request $request, ?array $matches = null): ?Response
    {
        if ($request->method !== 'GET') {
            return null;
        }

        // Match /api/v1/users/{id}/avatar — captures the userId. Only when no
        // arm was handed in: the couldHandle verdict already matched (S-http-031).
        if ($matches === null) {
            if (preg_match(self::AVATAR_PATTERN, $request->path, $m) !== 1) {
                return null;
            }
            $matches = $m;
        }

        $targetUserId = $matches[1];

        // Authorise: resolved session OR valid signed-URL token.
        // A missing/invalid/expired token → 401 so the browser shows a broken image
        // rather than a raw JSON error body on an <img> src.
        $unauthorized = $this->rejectUnlessSigned($request, $request->path);
        if ($unauthorized !== null) {
            return $unauthorized;
        }

        // A session (not a signed URL) is held to its profile's window before any bytes
        // are read, the same denial the artwork bytes get.
        if ($request->userId !== null && $request->userId !== '') {
            $scheduleDenial = $this->scheduleDenial($request);
            if ($scheduleDenial !== null) {
                return $scheduleDenial;
            }
        }

        // A syntactically invalid id never resolves: answer the flat miss
        // BEFORE the storage layer is touched (S-server-http-025). Pre-fix the
        // raw capture reached AvatarStorage::path() concatenation, where a NUL
        // byte made is_file() raise a ValueError — a 500, and a path-shape
        // oracle no router request ever earned.
        if (preg_match(self::STORAGE_ID_PATTERN, $targetUserId) !== 1) {
            return (new Response())->status(404)->text('Avatar not found');
        }

        $avatarPath = $this->avatarStorage->path($targetUserId);

        if ($avatarPath === null || !is_file($avatarPath) || !is_readable($avatarPath)) {
            return (new Response())->status(404)->text('Avatar not found');
        }

        return (new Response())
            ->status(200)
            // ⚠ CORRECTED IN THE MOVE, deliberately. `HttpHandler::serveUserAvatar()`
            // did `mimeFor(pathinfo($avatarPath, PATHINFO_EXTENSION))`, i.e. it
            // handed the shared helper the bare EXTENSION `"jpg"`. That helper
            // starts with `pathinfo($path, PATHINFO_EXTENSION)` of its own, which
            // on a dot-less `"jpg"` is `""` — so no map entry ever matched and
            // EVERY avatar was served as `application/octet-stream`. It rendered
            // anyway only because those pre-decoration fast-path responses carried
            // no `X-Content-Type-Options: nosniff`, so browsers content-sniffed
            // it — since the minors M-SERVER-50 decoration, direct-HTTP replies
            // carry it too, which makes the constant type load-bearing rather
            // than merely tidy. Over the hub relay that header survives to a
            // consumer that may not.
            // {@see AvatarStorage} re-encodes every upload to JPEG and `path()`
            // only ever returns `<userId>.jpg`, so the type is a constant.
            ->header('Content-Type', 'image/jpeg')
            ->withFile($avatarPath);
    }

    /**
     * Byte-serve a media item's artwork (poster) image.
     *
     * GET /api/v1/artwork/{itemId}?size={size}
     *
     * Authorised by: resolved session (Bearer/cookie, or the hub-validated relay
     * user) OR a valid signed-URL token, minted by {@see ArtworkStorage::url()}
     * via {@see \Phlix\Auth\SignedUrl::mint()}.
     *
     * @param Request                              $request  The request to match and serve.
     * @param array<int|string, string>|null       $matches  Captures from
     *                                                       {@see self::couldHandle()};
     *                                                       null re-derives them
     *                                                       here (once).
     *
     * @return Response|null Null when this is not an artwork request.
     */
    private function serveArtwork(Request $request, ?array $matches = null): ?Response
    {
        if ($request->method !== 'GET') {
            return null;
        }

        // Match /api/v1/artwork/{itemId} — captures the itemId. Only when no
        // arm was handed in (S-http-031).
        if ($matches === null) {
            if (preg_match(self::ARTWORK_PATTERN, $request->path, $m) !== 1) {
                return null;
            }
            $matches = $m;
        }

        $itemId = $matches[1];

        // Get size parameter (default to 'original')
        $rawSize = $request->query['size'] ?? null;
        $size = is_string($rawSize) ? $rawSize : 'original';

        // Validate size parameter — BEFORE auth and BEFORE any storage lookup:
        // an unknown size must never reach a filesystem path build (400-before-
        // lookup ordering, S71/S72 lineage; the width ladder itself lives in
        // {@see ArtworkStorage::WIDTHS}).
        if (!self::isValidArtworkSize($size)) {
            return ArtworkByteResponder::invalidSize();
        }

        // Authorise: resolved session OR valid signed-URL token.
        //
        // ⚠ MEASURED, because the surrounding comment used to claim otherwise and
        // a whole verification premise was built on it: the `?size=` suffix below
        // is NOT signed material. {@see \Phlix\Auth\SignedUrl::canonicalResource()}
        // strips everything from the first `?` — deliberately, so the verifier
        // (which only ever sees the query-less {@see Request::$path}) and the
        // minter agree — and {@see \Phlix\Auth\SignedUrl::mint()} likewise signs
        // only the path. Proven by execution: a token minted for
        // `…/item-1?size=w342` verifies TRUE against `?size=original` and against
        // the bare path, and FALSE against `…/item-2`. So the ITEM is bound and
        // the VARIANT is not — one signed poster URL is valid for every size of
        // that item, which is the intended, documented design.
        //
        // The suffix is kept verbatim rather than dropped so this call site still
        // reads as "the resource this URL was minted over", and so that a future
        // change to `canonicalResource()` that DOES bind the query keeps working
        // here unchanged. Do not "simplify" it away, and do not write a test that
        // asserts the size is signed — it is not, and never was.
        $unauthorized = ArtworkByteResponder::rejectUnlessSigned(
            $request,
            '/api/v1/artwork/' . $itemId . '?size=' . $size,
        );
        if ($unauthorized !== null) {
            return $unauthorized;
        }

        // This fast path runs before Application::dispatch(), so the global schedule gate
        // never sees the request. Apply the profile's window here, as the direct-play path
        // does, so a schedule-locked profile is refused the same way the gate refuses it.
        $scheduleDenial = $this->scheduleDenial($request);
        if ($scheduleDenial !== null) {
            return $scheduleDenial;
        }

        // S-server-http-025: a syntactically invalid item id reaches
        // ArtworkStorage::itemDir(), which THROWS InvalidArgumentException
        // outside [A-Za-z0-9-] — escaping the fast path as a 500. Answer the
        // flat miss here instead (same shape and same position behind
        // auth/schedule as a storage miss), keeping the storage-side charset
        // guard as deep defence for every other caller.
        if (preg_match(self::STORAGE_ID_PATTERN, $itemId) !== 1) {
            return ArtworkByteResponder::notFound();
        }

        // S73: resize-then-cache on a miss. A stored variant answers directly;
        // otherwise the stored `original.jpg` is resized to exactly the ONE
        // requested, already-validated width and atomically cached. The pass
        // never downloads (see {@see ArtworkStorage::ensureVariant()}).
        // A miss without a local source still yields the same flat 404 JSON.
        $artworkPath = $this->artworkStorage->variantPath($itemId, $size)
            ?? $this->artworkStorage->ensureVariant($itemId, $size);

        if ($artworkPath === null || !is_file($artworkPath) || !is_readable($artworkPath)) {
            return ArtworkByteResponder::notFound();
        }

        // Conditional-GET byte serve — ETag/Last-Modified/304/immutable semantics
        // shared verbatim with the people-photo endpoint via the single
        // {@see ArtworkByteResponder} implementation (S73 extraction, no drift).
        return ArtworkByteResponder::serve($request, $artworkPath, $size);
    }

    /**
     * The shared inline authorisation both endpoints use.
     *
     * S73 moved the implementation VERBATIM into
     * {@see ArtworkByteResponder::rejectUnlessSigned()} so the people-photo
     * endpoint authorises through the same code, not a copy; this thin delegate
     * keeps the avatar/stream call sites (and their extensive measured notes —
     * read the responder's docblock, the PATH is what binds) unchanged.
     *
     * @param Request $request        The request being authorised.
     * @param string  $signedResource The resource spelling the URL was minted
     *                                over (query, if any, is not hashed).
     *
     * @return Response|null A 401 to return immediately, or null to proceed.
     */
    private function rejectUnlessSigned(Request $request, string $signedResource): ?Response
    {
        return ArtworkByteResponder::rejectUnlessSigned($request, $signedResource);
    }

    /**
     * The schedule window test for an authorised artwork or avatar request.
     *
     * A resolved session (a non-empty userId) is tested through
     * {@see AccessScheduleMiddleware::denyForSession()}, which is the global gate's resolution
     * with one difference: the account's found profile is memoised for the 30 s schedule TTL.
     * A session with its own profile is tested on that profile, on both routes.
     *
     * A session with no profile id is one of two things. It is either a RELAYED principal, where the relay consumer
     * stamps a userId and never a profileId, or a LOCAL claimless bearer whose default-profile lookup failed.
     * {@see \Phlix\Auth\AuthManager::resolveProfileForUser()} returns null for a claimless token when no profile
     * resolver is wired or when the default-profile lookup throws, and validateAccessToken() passes that null through.
     * A claimless local bearer whose lookup succeeds resolves to the account's default profile, which the resolver
     * creates when the account has none. A claimed bearer whose claim is unowned, whose lookup fails, or that has no
     * resolver wired to verify it is refused upstream in validateAccessToken(), so it never reaches this path.
     * For a session with no profile id, the account's active profile is tested, through the memo, so a grid of posters
     * costs one profile read. An account with no resolvable profile is refused with the gate's 403, unless it is an
     * unmapped relayed principal ({@see AccessScheduleMiddleware::allowsWithoutProfile()}).
     *
     * The bytes and JSON routes agree on every verdict except that lag. A profile switch or delete
     * reaches this path up to 30 s after it reaches the JSON routes, for a session with no profile
     * id. That is the accepted cost of the artwork grid (see {@see AccessScheduleMiddleware::$foundProfileMemo}).
     *
     * A request with no session is tested only on the `pid` its signed URL has just verified
     * (see {@see ArtworkByteResponder::rejectUnlessSigned()}). With no `pid` it is not refused
     * here; the signed URL's expiry is the only bound on that case, as the signed-URL design
     * states.
     *
     * @param Request $request The authorised artwork or avatar request.
     *
     * @return Response|null The AccessScheduled 403 when the window refuses the request now, else null.
     */
    private function scheduleDenial(Request $request): ?Response
    {
        if ($request->userId !== null && $request->userId !== '') {
            /** @var AccessScheduleMiddleware $middleware */
            $middleware = $this->container()->get(AccessScheduleMiddleware::class);

            return $middleware->denyForSession($request, $request->userId, $request->profileId);
        }

        $profileId = $request->queryString(SignedUrl::PROFILE_PARAM);
        if ($profileId === null || $profileId === '') {
            return null;
        }

        /** @var AccessScheduleMiddleware $middleware */
        $middleware = $this->container()->get(AccessScheduleMiddleware::class);

        return $middleware->denyForProfile($profileId);
    }

    /**
     * Validate artwork size parameter against known variants.
     *
     * @param string $size The requested variant name.
     */
    private static function isValidArtworkSize(string $size): bool
    {
        // 'original' and the transparency-safe title logo ('logo') are both valid.
        if ($size === 'original' || $size === ArtworkStorage::LOGO_SIZE) {
            return true;
        }

        if (preg_match('/^w\d+$/', $size) !== 1) {
            return false;
        }

        // Validate against known widths
        $widths = ArtworkStorage::WIDTHS;
        $width = (int) substr($size, 1);
        return in_array($width, $widths, true);
    }

    /**
     * Byte-serve a media item's source file for direct play (S301).
     *
     * Backs `GET /media/{id}/stream` — the URL the web player's `<video>`
     * source points at). Returns null when the path is not a media-stream
     * request so the caller falls through to the normal router.
     *
     * Translated VERBATIM from the private `HttpHandler::serveMediaStream()` it
     * replaces, in the same transport-neutral `?Response` form the two image
     * endpoints already use: the {@see Response} carries `filePath`/`fileOffset`/
     * `fileLength`, so {@see Response::toWorkermanResponse()} still hands the
     * file to Workerman's event-loop `withFile()` and
     * {@see \Phlix\Hub\RelayConsumer::streamFileChunks()} still chunks it over
     * the tunnel — neither transport ever buffers media bytes into worker
     * memory. HTTP `Range` requests are honoured (206 + `Content-Range`) so the
     * browser can seek; an unsatisfiable range yields 416.
     *
     * Item B: the resolved file path and the ALLOW verdict (rating gate, tag filter
     * via findById) are memoised per (item, effective profile, user) for
     * {@see self::STREAM_ACCESS_TTL_NS} (10 s). Accepted lag, stacked: this memo sits
     * on top of RatingGate's 30 s filter memo, so a profile rating-cap tightening, an
     * item rating change, a tag-block change or a stored-path change can take up to
     * ~40 s to take effect for direct play. Denials and misses are never memoised, and a
     * stream with no resolvable profile is never memoised. The file is still stat'd on
     * every request, and the access schedule and stream-limit checks above run on every
     * request and are not memoised.
     *
     * @param Request                              $request  The request to match and serve.
     * @param array<int|string, string>|null       $matches  Captures from
     *                                                       {@see self::couldHandle()};
     *                                                       null re-derives them
     *                                                       here (once). The stream
     *                                                       arm carries the named
     *                                                       `id` capture.
     *
     * @return Response|null Null when this is not a media-stream request.
     */
    private function serveMediaStream(Request $request, ?array $matches = null): ?Response
    {
        $method = $request->method;
        // Accept both GET and HEAD — HEAD is used by clients to check media
        // availability without downloading the full body.
        if (!in_array($method, ['GET', 'HEAD'], true)) {
            return null;
        }
        $isHead = $method === 'HEAD';

        // Only when no arm was handed in (S-http-031).
        if ($matches === null) {
            if (preg_match(self::STREAM_PATTERN, $request->path, $m) !== 1) {
                return null;
            }
            $matches = $m;
        }

        // Authorise before touching the filesystem: a resolved session
        // (Bearer/cookie, or the hub-validated relay user) OR a valid signed-URL
        // token. Returning a 401 here (rather than null) stops the request — a
        // null would fall through to the router and 404, masking the auth
        // failure.
        $unauthorized = $this->rejectUnlessSigned($request, $request->path);
        if ($unauthorized !== null) {
            return $unauthorized;
        }

        $userId = $request->userId;

        // The profile this stream runs as, resolved ONCE and shared by the stream-slot check,
        // the rating gate and the Item B memo key. A session uses the profile the request
        // context carries, else the account's active profile; a signed URL uses the profile its
        // verified token is bound to (`pid`). Null when no profile resolves.
        $streamProfileId = null;

        // P5-S3: Enforce per-profile concurrent stream limits (direct-play path).
        // StreamLimitMiddleware can't be applied as router middleware here because
        // this route bypasses the router to use the event-loop file streaming
        // (essential for multi-GB videos). The check is inlined instead.
        if ($userId !== null && $userId !== '') {
            $streamProfileId = $this->sessionStreamProfileId($userId);
            $streamLimitResponse = $this->checkStreamLimit($request, $userId, $streamProfileId);
            if ($streamLimitResponse !== null) {
                return $streamLimitResponse;
            }
        } else {
            // Signed-URL access (userId null). A token minted for a profile carries
            // `pid`, which rejectUnlessSigned() has just verified against the HMAC, so
            // that profile's schedule and stream slot apply here exactly as they do for
            // a session. A legacy token minted before `pid` existed has no profile to
            // check and is bounded only by its expiry (SignedUrl::DEFAULT_TTL).
            $signedProfileId = $request->queryString(SignedUrl::PROFILE_PARAM);
            if ($signedProfileId !== null && $signedProfileId !== '') {
                $streamProfileId = $signedProfileId;
                $streamLimitResponse = $this->checkSignedStreamLimit($request, $signedProfileId);
                if ($streamLimitResponse !== null) {
                    return $streamLimitResponse;
                }
            }
        }

        // Item B: a fresh ALLOW verdict and resolved path for this (item, effective
        // profile, user) skips findById() (its SELECT and the profile_tags SELECTs)
        // and the rating evaluation. The file itself is still stat'd on every request.
        // The key uses the profile resolved above, the same one the stream-slot check and
        // the rating gate evaluate. With none resolved, nothing is memoised.
        $accessKey = $streamProfileId === null
            ? null
            : $matches['id'] . "\0" . $streamProfileId . "\0" . ($userId ?? '');
        $path = $accessKey === null ? '' : ($this->memoisedStreamPath($accessKey) ?? '');
        if ($path === '') {
            /** @var ItemRepository $repo */
            $repo = $this->container()->get(ItemRepository::class);
            $item = $repo->findById($matches['id']);

            // Only a resolved item whose access check actually ran may be memoised.
            $cacheable = $accessKey !== null && is_array($item);

            // Parental-control ACCESS gate (Finding 1). For an authenticated session
            // (userId set) whose ACTIVE profile is capped, deny an over-cap item (by
            // EFFECTIVE rating — own content_rating, else the inherited series
            // rating) with the SAME 404 used for "not found" below, so existence is
            // never confirmed and no bytes are served. Signed-URL access (userId
            // null) is governed by the signed URL itself — and the mint paths
            // (detail/download) are already gated — so it is intentionally not
            // re-checked here. Owner / no-profile / un-capped → null filter → no-op.
            if ($userId !== null && $userId !== '' && is_array($item)) {
                $gateState = $this->ratingGate();
                if ($gateState['degraded']) {
                    // S-server-once-23: an unbuildable gate CANNOT answer, so the
                    // request is denied instead of running ungated — the same 404
                    // shape as a policy denial and provably equivalent to denying
                    // under RatingGate::denyAll() (see ratingGate()'s verdict law).
                    // Audited best-effort, never memoised, re-checked per request.
                    $this->auditParentalGateDenial($userId, $matches['id']);

                    return (new Response())
                        ->status(404)
                        ->header('Content-Type', 'text/plain; charset=utf-8')
                        ->text('Media not found');
                }
                $gate = $gateState['gate'];
                if ($gate === null) {
                    // Never wired at all = the documented ungated posture (absence
                    // is a choice, not a fault). It runs ungated for this request
                    // only and is never memoised, so it cannot extend the window.
                    $cacheable = false;
                }
                // The resolved profile is passed explicitly so RatingGate's own memo is keyed by
                // the same profile (its default key reads the context profile, which may be unset).
                $filter = $gate?->resolveFilterForUser($userId, $streamProfileId);
                if ($filter !== null && $gate !== null && !$gate->isAllowed($item, $filter)) {
                    // Denials are never memoised: a denied request re-checks every time.
                    return (new Response())
                        ->status(404)
                        ->header('Content-Type', 'text/plain; charset=utf-8')
                        ->text('Media not found');
                }
            }

            $path = is_array($item) && is_string($item['path'] ?? null) ? $item['path'] : '';
            if ($accessKey !== null && $cacheable && $path !== '') {
                $this->rememberStreamPath($accessKey, $path);
            }
        }

        if ($path === '' || !is_file($path) || !is_readable($path)) {
            return (new Response())
                ->status(404)
                ->header('Content-Type', 'text/plain; charset=utf-8')
                ->text('Media not found');
        }

        // phlix-server-http-035 (S-http-027): the (int) cast turned a failed stat
        // into 0, and the size feeds the Range window and the 416's
        // `bytes */{$fileSize}` — a vanished file was windowed against a length
        // that does not exist. The is_file()/is_readable() gate above can answer
        // from PHP's per-process stat cache while the inode is already gone (this
        // worker lives across requests), so measure past the cache — the
        // FileBodySender::send() discipline, @ silencing the warning for exactly
        // that file — and answer the same 404 the gate answers. No new oracle.
        clearstatcache(true, $path);
        $size = @filesize($path);
        if ($size === false) {
            return (new Response())
                ->status(404)
                ->header('Content-Type', 'text/plain; charset=utf-8')
                ->text('Media not found');
        }
        $fileSize = $size;
        $mime = self::streamMimeFor($path);

        // HEAD requests: return headers only (no Range support, no body).
        //
        // Response::asHeadReply() — not a bare header on a buffered response —
        // pins the REAL file size as Content-Length and renders through
        // BodylessResponse on the Workerman encoder, so exactly ONE
        // Content-Length reaches the wire and no body does (RFC 9110 §9.3.2 /
        // §8.6; the S52-class duplicate-Content-Length defect the old
        // HttpHandler arm avoided with a Workerman BodylessResponse directly).
        if ($isHead) {
            return (new Response())
                ->status(200)
                ->header('Content-Type', $mime)
                ->withFile($path)
                ->asHeadReply();
        }

        // RFC 7233 §3.2 (minors M-SERVER-48, W-min108): same law as the
        // transcode-file leg — an If-Range that no longer matches this file's
        // Last-Modified (or an unverifiable mtime) marks the client's window
        // stale, and a stale window is IGNORED: the request falls through to
        // the whole-file 200 below. Absent/empty If-Range keeps the historical
        // 206/416 behavior byte-identically.
        $ifRange = $request->getHeader('If-Range');
        $rangeStale = false;
        if (is_string($ifRange) && $ifRange !== '') {
            $rangeMtime = filemtime($path);
            // The validator format is the HttpDate SSOT (S-server-http-024),
            // byte-identical to the Last-Modified every carrier emits.
            $rangeValidator = $rangeMtime === false ? null : HttpDate::gmt($rangeMtime);
            $rangeStale = $rangeValidator === null || trim($ifRange) !== $rangeValidator;
        }

        $rangeHeader = $request->getHeader('range');
        $range = $rangeStale
            ? null
            : ByteRangeParser::parse(is_string($rangeHeader) ? $rangeHeader : null, $fileSize);
        if ($range !== null) {
            if (!$range['satisfiable']) {
                return (new Response())
                    ->status(416)
                    ->header('Content-Type', $mime)
                    ->header('Content-Range', "bytes */{$fileSize}");
            }
            $resp = (new Response())
                ->status(206)
                ->header('Content-Type', $mime);
            // withFile() with a non-zero offset/length makes Workerman emit
            // 206 + Content-Range automatically.
            $resp->withFile($path, $range['start'], $range['end'] - $range['start'] + 1);
            return $resp;
        }

        $resp = (new Response())
            ->status(200)
            ->header('Content-Type', $mime);
        $resp->withFile($path);
        return $resp;
    }

    /**
     * The memoised resolved path for a direct-play ALLOW verdict, or null on a miss
     * or once the entry is older than {@see self::STREAM_ACCESS_TTL_NS}.
     *
     * @param string $key The memo key built by {@see self::serveMediaStream()}.
     *
     * @return string|null The cached file path, or null when the verdict must be re-checked.
     */
    private function memoisedStreamPath(string $key): ?string
    {
        $hit = $this->streamAccessMemo[$key] ?? null;
        if ($hit === null) {
            return null;
        }

        if ($this->nowNs() - $hit['ns'] >= self::STREAM_ACCESS_TTL_NS) {
            unset($this->streamAccessMemo[$key]);
            return null;
        }

        return $hit['path'];
    }

    /**
     * Record a verified direct-play ALLOW verdict, evicting the oldest entry past
     * {@see self::STREAM_ACCESS_MEMO_MAX_ENTRIES}.
     *
     * @param string $key  The memo key built by {@see self::serveMediaStream()}.
     * @param string $path The resolved file path the verdict covers.
     */
    private function rememberStreamPath(string $key, string $path): void
    {
        unset($this->streamAccessMemo[$key]);
        $this->streamAccessMemo[$key] = ['path' => $path, 'ns' => $this->nowNs()];

        while (count($this->streamAccessMemo) > self::STREAM_ACCESS_MEMO_MAX_ENTRIES) {
            $oldest = array_key_first($this->streamAccessMemo);
            if ($oldest === null) {
                break;
            }
            unset($this->streamAccessMemo[$oldest]);
        }
    }

    /**
     * The monotonic clock the Item B memo reads: the injected seam when one was given,
     * otherwise `hrtime(true)`.
     *
     * @return int Nanoseconds from an arbitrary, monotonic origin.
     */
    private function nowNs(): int
    {
        return $this->clock !== null ? (int) ($this->clock)() : (int) hrtime(true);
    }

    /**
     * Apply the profile's access-schedule window to a direct-play request (#13a).
     *
     * This path is served before {@see \Phlix\Server\Core\Application::dispatch()}, so the
     * global schedule gate ({@see \Phlix\Server\Core\Application::scheduleGateFor()}) never
     * runs for it. The fast path therefore runs the SAME middleware instance itself:
     * it publishes the identity the transport already verified (the verified account, and
     * the profile this stream resolved to, which is the same profile
     * {@see checkStreamLimit()} counts against) into RequestContext for the call and
     * restores it afterwards. The check and its 403 shape are shared with the router, not
     * copied. A container failure propagates rather than streaming unchecked.
     *
     * @param Request $request   The request being served.
     * @param string  $userId    The verified account id (non-empty).
     * @param string  $profileId The profile this stream runs as (non-empty).
     *
     * @return Response|null The 403 schedule refusal, or null to continue.
     */
    private function accessScheduleDenial(Request $request, string $userId, string $profileId): ?Response
    {
        /** @var AccessScheduleMiddleware $middleware */
        $middleware = $this->container()->get(AccessScheduleMiddleware::class);

        // The middleware reads and (on success) writes RequestContext. Put back
        // exactly what was there before, so this fast path leaves no identity behind
        // for the rest of the coroutine (or, under the test runner, the next case).
        $previousUserId = RequestContext::getUserId();
        $previousProfileId = RequestContext::getProfileId();
        RequestContext::setUserId($userId);
        RequestContext::setProfileId($profileId);
        try {
            return $middleware($request);
        } finally {
            RequestContext::setUserId($previousUserId);
            RequestContext::setProfileId($previousProfileId);
        }
    }

    /**
     * Enforce per-profile concurrent stream limits for direct-play requests
     * (S301, moved verbatim from {@see \Phlix\Server\Workerman\HttpHandler}).
     *
     * P5-S3: This is the direct-play analogue of StreamLimitMiddleware, inlined
     * here because the /media/{id}/stream route bypasses the router (and its
     * middleware chain) to use the event-loop file streaming.
     *
     * ⚠ The `profile_not_found` branch is the HONEST refusal, not a hole (S301):
     * a session whose user has NO active profile (which is exactly what an
     * UNMAPPED relayed principal is — a hub UUID with no server-side user row)
     * is denied with a named 403, never silently streamed untracked.
     *
     * @param Request     $request   The request being served.
     * @param string      $userId    The authenticated user's ID.
     * @param string|null $profileId The session's resolved profile (see
     *                               {@see self::sessionStreamProfileId()}); null when
     *                               none resolves.
     *
     * @return Response|null 403 with the named denial on the profile_not_found
     *                       branch, 429 on limit exceeded; null to continue
     *                       serving.
     */
    private function checkStreamLimit(Request $request, string $userId, ?string $profileId): ?Response
    {
        // No resolvable profile: fail closed (deny) rather than letting an unprofiled
        // user through without stream tracking.
        if ($profileId === null) {
            return $this->profileNotFoundResponse();
        }

        // Access-schedule window (#13a). This endpoint is served before
        // Application::dispatch(), so the global schedule gate never runs for it; without
        // this check a schedule-restricted profile could stream direct play outside its
        // allowed hours. It runs here, after the profile is
        // resolved (a session with no profile keeps its named profile.not_found
        // refusal) and before any stream is registered, so a refused request never
        // takes a concurrent-stream slot.
        $scheduleResponse = $this->accessScheduleDenial($request, $userId, $profileId);
        if ($scheduleResponse !== null) {
            return $scheduleResponse;
        }

        return $this->registerDirectPlaySlot($request, $profileId, false);
    }

    /**
     * The profile a session's direct-play request runs as (S80): the profile the verified
     * request context carries, else the account's active profile. This is the value
     * {@see checkStreamLimit()}, the rating gate and the Item B memo key all share, so they
     * can never disagree about which profile a request is for.
     *
     * @param string $userId The verified account id (non-empty).
     *
     * @return string|null The profile id, or null when none resolves.
     */
    private function sessionStreamProfileId(string $userId): ?string
    {
        $profileId = RequestContext::getProfileId();
        if ($profileId !== null && $profileId !== '') {
            return $profileId;
        }

        /** @var UserProfileManager $profileManager */
        $profileManager = $this->container()->get(UserProfileManager::class);
        $profile = $profileManager->getActiveProfile($userId);

        return $profile === null ? null : $this->resolveStreamProfileId($profile);
    }

    /**
     * The signed-URL twin of {@see checkStreamLimit()}: the same schedule window and
     * the same stream slot, for a token bound to a profile by its `pid`. The profile id
     * comes from the verified token, not from a session, so there is no userId and no
     * profile lookup. The schedule is tested before any slot is taken.
     *
     * @param Request $request   The request being served (already signature-verified).
     * @param string  $profileId The profile the token is bound to (non-empty).
     *
     * @return Response|null The 403 schedule refusal, the 429 limit refusal, or null.
     */
    private function checkSignedStreamLimit(Request $request, string $profileId): ?Response
    {
        /** @var AccessScheduleMiddleware $middleware */
        $middleware = $this->container()->get(AccessScheduleMiddleware::class);
        $scheduleResponse = $middleware->denyForProfile($profileId);
        if ($scheduleResponse !== null) {
            return $scheduleResponse;
        }

        return $this->registerDirectPlaySlot($request, $profileId, true);
    }

    /**
     * Take (or refresh) this stream's concurrent-stream slot for a profile, and arm its
     * heartbeat. Shared by the session and the signed-URL paths so both count against
     * one per-profile cap.
     *
     * A request with no device name at all (no X-Device-ID and no User-Agent) differs by
     * path. A session request keeps the documented pass-through of StreamLimitMiddleware:
     * no slot. A bound (signed) request is COUNTED under one shared unidentified-device
     * bucket for its profile. No documented client sends neither header, so the
     * pass-through was not needed by one, and the bound token is the only proof of access
     * here, so it must not skip the cap. All device-less bound streams of a profile then
     * occupy one slot, which bounds them rather than letting them bypass the cap.
     *
     * @param Request $request        The request being served.
     * @param string  $profileId      The profile the stream runs as (non-empty).
     * @param bool    $countDeviceless True for a bound (signed) request: count a request with
     *                                no device name under the unidentified-device bucket.
     *
     * @return Response|null 429 when the profile is at its cap, else null.
     */
    private function registerDirectPlaySlot(Request $request, string $profileId, bool $countDeviceless): ?Response
    {
        $deviceId = $this->getStreamDeviceId($request);
        if ($deviceId === null) {
            if (!$countDeviceless) {
                // Session path: the SAME documented pass-through as StreamLimitMiddleware.
                // Real traffic always carries a UA.
                return null;
            }
            $deviceId = self::UNIDENTIFIED_DEVICE_ID;
        }

        // M-3 twin (pre-fix this line skipped enforcement on a missing
        // session_id, letting any direct-play client dodge the cap by simply
        // never sending one): fall back to the synthetic (profileId, deviceId)
        // bucket, derived by the middleware's SHARED helper so a device
        // crossing both paths lands in the identical slot.
        $sessionId = $this->getStreamSessionId($request)
            ?? StreamLimitMiddleware::syntheticSessionBucket($profileId, $deviceId);

        /** @var \Phlix\Access\StreamSessionService $streamSessionService */
        $streamSessionService = $this->container()->get(\Phlix\Access\StreamSessionService::class);
        $registered = $streamSessionService->registerStream($profileId, $deviceId, $sessionId);
        if (!$registered) {
            return (new Response())
                ->status(429)
                ->header('Content-Type', 'application/json; charset=utf-8')
                ->body(json_encode([
                    'error' => 'StreamLimitExceeded',
                    'code' => 'stream.limit_exceeded',
                    'denial_type' => 'stream_limit_exceeded',
                    'message' => \Phlix\Server\Http\Controllers\ControllerCopy::STREAM_LIMIT_MESSAGE,
                    'profile_id' => $profileId,
                ], JSON_THROW_ON_ERROR));
        }

        // Register (or refresh) the heartbeat timer for this streaming session.
        // Keyed + deduped per session inside the service, so repeated requests
        // (incl. every HLS segment) never accumulate timers; the timer is torn
        // down on stream release.
        $streamSessionService->registerHeartbeatTimer($sessionId);

        return null;
    }

    /**
     * The named 403 for a session whose user has no resolvable active profile.
     *
     * @return Response
     */
    private function profileNotFoundResponse(): Response
    {
        return (new Response())
            ->status(403)
            ->header('Content-Type', 'application/json; charset=utf-8')
            ->body(json_encode([
                'error' => 'Profile not found',
                'code' => 'profile.not_found',
                'denial_type' => 'profile_not_found',
                'message' => 'No member profile is active on this device. Choose or create one, then try again.',
            ], JSON_THROW_ON_ERROR));
    }

    /**
     * Resolve the profile ID from a profile array (inline helper for stream limiting).
     *
     * @param array<string, mixed> $profile Profile array from UserProfileManager.
     *
     * @return string|null Profile ID as string, or null if cannot resolve.
     */
    private function resolveStreamProfileId(array $profile): ?string
    {
        $id = $profile['id'] ?? null;
        return is_string($id) && $id !== '' ? $id : null;
    }

    /**
     * Extract the device ID from a request for stream tracking.
     *
     * TWIN of StreamLimitMiddleware::getDeviceId(): the client-declared header
     * leg runs through the shared width cap (S-server-http-035) so an
     * over-long X-Device-ID reads as absent and falls to the UA-hash leg — the
     * VARCHAR(100) INSERT bind can never see an over-long value on this path
     * either. The UA hash (64 hex) is bounded by construction.
     *
     * @param Request $request The request being served.
     */
    private function getStreamDeviceId(Request $request): ?string
    {
        $deviceId = StreamLimitMiddleware::cappedTrackingId($request->getHeader('x-device-id'));
        if ($deviceId !== null) {
            return $deviceId;
        }

        $userAgent = $request->getHeader('user-agent');
        if (is_string($userAgent) && $userAgent !== '') {
            return hash('sha256', $userAgent);
        }

        return null;
    }

    /**
     * Extract the session ID from a request for stream tracking.
     *
     * Direct-play TWIN of StreamLimitMiddleware::getSessionId() (INFO-SERVER-18):
     * same precedence — query param, then the canonical client header, then
     * the legacy spelling. A device that streams through both paths must
     * resolve the SAME id on both, or it occupies two slots and the
     * per-profile cap under-counts; see the middleware's ladder docblock for
     * the full trust-boundary statement.
     *
     * Every leg runs through {@see StreamLimitMiddleware::cappedTrackingId()}
     * (S-server-http-035), the middleware's shared column-width SSOT: an
     * over-long value reads as ABSENT, so the ladder continues and the M-3
     * synthetic bucket catches it (74 chars, inside the column) instead of a
     * >VARCHAR(100) bind 500ing every such registerStream INSERT.
     *
     * @param Request $request The request being served.
     */
    private function getStreamSessionId(Request $request): ?string
    {
        // Query param first (used by HLS clients)
        $sessionId = StreamLimitMiddleware::cappedTrackingId($request->query['session_id'] ?? null);
        if ($sessionId !== null) {
            return $sessionId;
        }

        // Canonical header — the spelling first-party clients actually send.
        $sessionId = StreamLimitMiddleware::cappedTrackingId($request->getHeader('x-phlix-session-id'));
        if ($sessionId !== null) {
            return $sessionId;
        }

        // Legacy header, kept working as a fallback.
        $sessionId = StreamLimitMiddleware::cappedTrackingId($request->getHeader('x-session-id'));
        if ($sessionId !== null) {
            return $sessionId;
        }

        return null;
    }

    /**
     * Content-Type for a media file we're about to direct-play.
     *
     * Extension-first so the browser gets a deterministic, playable MIME for
     * the video/audio formats `<video>`/`<audio>` understand; unknown
     * extensions fall back to a binary default. Audio mappings unblock music
     * track direct-play over GET /media/{id}/stream (X8) — without them audio
     * files were served as application/octet-stream and would not play.
     *
     * @param string $path The media file path.
     */
    private static function streamMimeFor(string $path): string
    {
        $ext = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));
        return [
            // Video
            'mp4'  => 'video/mp4',
            'm4v'  => 'video/mp4',
            // minors M-SERVER-54(b): .mov is the QuickTime container with its
            // own registered type — the estate's other mappers (DlnaMimeTypes,
            // ThemeMediaStreamController) already answer video/quicktime. The
            // old video/mp4 mislabelled every .mov direct-play reply.
            'mov'  => 'video/quicktime',
            'webm' => 'video/webm',
            'ogv'  => 'video/ogg',
            'mkv'  => 'video/x-matroska',
            'avi'  => 'video/x-msvideo',
            'ts'   => 'video/mp2t',
            // Audio
            'mp3'  => 'audio/mpeg',
            'm4a'  => 'audio/mp4',
            'aac'  => 'audio/aac',
            'flac' => 'audio/flac',
            'ogg'  => 'audio/ogg',
            'oga'  => 'audio/ogg',
            'opus' => 'audio/opus',
            'wav'  => 'audio/wav',
        ][$ext] ?? 'application/octet-stream';
    }

    /**
     * Resolve the shared parental-control {@see RatingGate} from the container,
     * reporting the answer as a two-state verdict (S-server-once-23).
     *
     * The old shape collapsed every failure into a permissive null, so a broken
     * gate definition left direct play running UNGATED with nothing but a log
     * line. The two states are distinguished by exception type, mirroring
     * {@see DegradedBuild::warnUnlessAbsent()}'s absent-vs-unbuildable law:
     *
     * - absent (NotFoundExceptionInterface): the container never wired a gate —
     *   the documented "parental gating is NOT enforced on this path" posture
     *   stays a strict no-op (gate=null, degraded=false). Absence is a choice,
     *   not a fault.
     * - unbuildable (any other throw, or a container entry that is not a
     *   RatingGate): the gate CANNOT answer, so the branch fails CLOSED —
     *   degraded=true denies with the same 404 shape the policy denial uses,
     *   which is provably equivalent to denying under
     *   {@see RatingGate::denyAll()} (constant-false {@see
     *   \Phlix\Media\Library\RatingGate::ratingPasses()} for every rating
     *   state: a rated item is never in the no-user allowlist, an unrated item
     *   is denied by allowUnrated=false). Fail-closed therefore can never
     *   wrongly refuse an item a working gate would allow, and it matches the
     *   search rail's recorded posture (Application's R18-01 denyAll precedent).
     *
     * Resolution happens per request (never memoised), so this path is
     * self-healing: unlike the boot-time controller builders, a worker is not
     * locked to whatever the container answered at startup.
     *
     * @return array{gate: ?RatingGate, degraded: bool}
     */
    private function ratingGate(): array
    {
        $container = $this->container();
        try {
            $gate = $container->get(RatingGate::class);
            if ($gate instanceof RatingGate) {
                return ['gate' => $gate, 'degraded' => false];
            }

            $failure = new \RuntimeException(
                'container entry for ' . RatingGate::class . ' is not a ' . RatingGate::class
            );
        } catch (Throwable $e) {
            $failure = $e;
        }

        // S-http-17's visibility law is preserved (the failure stays loud) and
        // upgraded: the line now rides the degraded-build channel the estate
        // already uses for unbuildable definitions (M9).
        DegradedBuild::warnUnlessAbsent(
            $container,
            LogChannels::HTTP,
            'stream: parental RatingGate cannot answer; direct play fails closed instead of running ungated',
            $failure
        );

        if ($failure instanceof NotFoundExceptionInterface) {
            return ['gate' => null, 'degraded' => false];
        }

        return ['gate' => null, 'degraded' => true];
    }

    /**
     * Emit the audit event for a fail-closed parental-gate denial (S-server-once-23).
     *
     * Best-effort by construction: the audit logger rides the same container
     * that just failed to build the gate, so its own failure is swallowed — an
     * unavailable audit channel must never change the fail-closed outcome.
     */
    private function auditParentalGateDenial(string $userId, string $mediaItemId): void
    {
        try {
            $audit = $this->container()->get(AuditLogger::class);
            if ($audit instanceof AuditLogger) {
                $audit->logPermissionDenied($userId, 'media/' . $mediaItemId . '/stream', 'play');
            }
        } catch (Throwable) {
            // Swallowed on purpose: see docblock. The 404 stands regardless.
        }
    }

    /**
     * The container the stream path's heavier collaborators come from.
     *
     * Fail-loud accessor: a stream request reaching a container-less instance
     * is a wiring error that must never degrade silently back to the 404 S301
     * removed (mirrors {@see \Phlix\Server\Workerman\HttpHandler::fastPaths()}'s
     * loudness). Only the stream branch calls this — the two image endpoints
     * stay container-free.
     */
    private function container(): ContainerInterface
    {
        if ($this->container === null) {
            throw new \RuntimeException(
                'PreRouterFastPaths cannot serve /media/{id}/stream: no container was provided. '
                . 'The stream fast path must never degrade silently.',
            );
        }

        return $this->container;
    }
}
