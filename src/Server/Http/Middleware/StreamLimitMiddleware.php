<?php

/**
 * Phlix media server component: Middleware.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Server\Http\Middleware;

use Phlix\Access\StreamSessionService;
use Phlix\Auth\SignedUrl;
use Phlix\Auth\UserProfileManager;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\RequestContext;
use Phlix\Server\Http\Response;

/**
 * Enforces per-profile concurrent stream limits.
 *
 * This middleware gates streaming requests (/hls/... and /media/...)
 * behind stream limit checks. After authentication (userId set in
 * RequestContext), it retrieves the active profile and checks whether
 * a new stream can be started based on the profile's max_concurrent_streams.
 *
 * Behaviour:
 *  - No userId in context (not authenticated) → a signature-verified BOUND
 *    stream token is counted against the profile it is bound to; a legacy
 *    UNBOUND token passes under the documented expiry-only posture
 *    (S-server-stream-24, finding phlix-server-stream-017 — pre-fix every
 *    token-only request returned uncounted, so one leaked playlist signature
 *    fanned unlimited concurrent streams outside every per-profile cap).
 *  - Stream limit exceeded → 429 JSON with StreamLimitExceeded error
 *  - Stream registered successfully → continue routing
 *  - Authenticated stream WITHOUT a session id → counted under a synthetic,
 *    stable `(profileId, deviceId)` bucket (M-3, scan @9e765895 — the pre-fix
 *    pass-through let any client dodge the cap by omitting `session_id`).
 *    Only a SESSION request with no device name at all (no X-Device-ID, no
 *    UA) still passes unregistered; a bound TOKEN with no device name is
 *    counted under {@see self::UNIDENTIFIED_DEVICE_ID} instead (twin law,
 *    PreRouterFastPaths::registerDirectPlaySlot).
 *  - A request with NO profile claim resolves the account's active profile
 *    through a short-TTL per-`(userId, deviceId)` memo instead of a SELECT on
 *    every request (phlix-server-http-026; see
 *    {@see self::memoisedActiveProfile()} for the staleness bound).
 *
 * Heartbeat: A background timer is registered that calls heartbeat() every
 * 30 seconds for the duration of the streaming request. This is handled via
 * Workerman's timer functionality.
 *
 * @package Phlix\Server\Http\Middleware
 */
final class StreamLimitMiddleware
{
    /**
     * Lifetime, in nanoseconds, of a memoised claimless active-profile resolution
     * (phlix-server-http-026, finding phlix-server-http-026).
     *
     * A stream request with an authenticated userId but NO profile claim falls to
     * {@see UserProfileManager::getActiveProfile()} — a `user_profiles` LEFT JOIN
     * `profile_settings` SELECT — on every request. A playlist fan-out or a seek
     * issues hundreds of those for ONE stream, all asking for the same row. The
     * signed-URL arm never pays it (its profile comes HMAC-bound from the token's
     * `pid`), so this memo closes the claimless half.
     *
     * 10 s, not RatingGate's 30 s: this sits on the streaming hot path beside the
     * direct-play twin's own 10 s {@see
     * \Phlix\Server\Http\FastPath\PreRouterFastPaths} ALLOW memo, and the tighter
     * bound keeps the active-profile-switch staleness window small. Accepted lag:
     * a profile switched on the account takes up to 10 s to reach a claimless
     * stream on this worker (per-process memo, no same-process clear).
     */
    private const PROFILE_MEMO_TTL_NS = 10_000_000_000;

    /** Upper bound on {@see self::$profileMemo}; aged-out entries are pruned past it. */
    private const PROFILE_MEMO_MAX_ENTRIES = 512;

    /**
     * Per-process memo of claimless active-profile resolutions: key
     * `userId\0deviceId` => the resolved profile id and the `hrtime(true)` it was
     * resolved at. Only a SUCCESSFUL resolution is stored — a null (no active
     * profile, or a row with no usable id) is a 403 denial and is never memoised,
     * the same law the direct-play twin follows, so a profile created between two
     * requests is honoured by the very next one.
     *
     * Placement mirrors {@see \Phlix\Media\Library\RatingGate::$filterMemo}
     * (short TTL, "\0"-joined key, prune-aged-past-cap).
     *
     * @var array<string, array{at: int, profileId: string}>
     */
    private array $profileMemo = [];

    /**
     * The injected monotonic clock for {@see self::$profileMemo}, normalised to a
     * Closure by the constructor (null in production, where {@see self::nowNs()}
     * uses `hrtime(true)`). Tests inject a fake clock to exercise TTL expiry the
     * way PreRouterFastPathsStreamMemoTest drives its own memo.
     */
    private readonly ?\Closure $clock;

    /**
     * Create a new StreamLimitMiddleware instance.
     *
     * @param StreamSessionService $streamSessionService Service for managing stream sessions.
     * @param UserProfileManager   $profileManager       Service for getting active profile.
     * @param callable|null        $clock                Monotonic nanosecond clock for the
     *                                                   claimless-profile memo. Null (production)
     *                                                   uses hrtime(true); tests inject a fake
     *                                                   clock to exercise expiry.
     */
    public function __construct(
        private readonly StreamSessionService $streamSessionService,
        private readonly UserProfileManager $profileManager,
        ?callable $clock = null,
    ) {
        $this->clock = $clock === null ? null : \Closure::fromCallable($clock);
    }

    /**
     * Run the middleware against a request.
     *
     * @param Request $request Incoming request. UserId should be set by AuthMiddleware.
     *
     * @return Response|null 429 to short-circuit on limit exceeded; null to continue.
     */
    public function __invoke(Request $request): ?Response
    {
        // S-server-stream-24 (finding phlix-server-stream-017): a signed-URL
        // request that passed the SignedUrlMiddleware earlier in this chain
        // carries NO session identity but DOES carry a profile binding the
        // HMAC verified. Count it before letting the request through; only a
        // request with nothing to count (legacy unbound token) continues on.
        if (!RequestContext::hasUserId()) {
            return $this->registerVerifiedTokenSlot($request);
        }

        $userId = RequestContext::getUserId();
        if ($userId === null) {
            return $this->registerVerifiedTokenSlot($request);
        }

        // Extract the device id up front. It is a pure header read (no side
        // effects, no DB), and phlix-server-http-026's claimless-profile memo keys
        // on (userId, deviceId), so it must be in hand before the profile below
        // is resolved. Its documented null-device pass-through stays where it was
        // — AFTER the profile resolution — so an unresolvable profile still
        // answers 403 before a nameless request can pass unregistered
        // (StreamLimitProfileNotFoundEnvelopeTest pins that ordering).
        $deviceId = $this->getDeviceId($request);

        // S80: prefer the profile THIS SESSION is running as. Concurrent-stream
        // budgets are per profile, so reading the account-wide `is_active` flag
        // would charge every device on the account to whichever profile was
        // switched to last — two tablets on two different child profiles would
        // share one budget, and switching a profile on the TV would silently move
        // the tablets' streams onto it.
        $profileId = RequestContext::getProfileId();

        if ($profileId === null || $profileId === '') {
            // Claimless session (a token minted before the S80 `pid` claim): fall
            // to the account's active profile, resolved through the short-TTL memo
            // so a stream fan-out pays the SELECT once per (user, device) window
            // instead of once per request (phlix-server-http-026).
            // P5: Profile IDs are CHAR(36) UUID strings. If we cannot resolve
            // a profile ID, fail closed (deny access) rather than silently allowing
            // unauthenticated or unprofiled users through the stream limit check.
            $profileId = $this->memoisedActiveProfile($userId, $deviceId);
            if ($profileId === null) {
                return (new Response())->error(403, 'profile.not_found', 'Profile not found', [
                    'denial_type' => 'profile_not_found',
                    'message' => 'No member profile is active on this device. Choose or create one, then try again.',
                ]);
            }
        }

        // With no device name at all (no X-Device-ID header AND no User-Agent)
        // there is nothing stable to key even a synthetic bucket on; this stays
        // the documented pass-through. Real traffic always carries a UA.
        if ($deviceId === null) {
            return null;
        }

        // M-3 (security scan @9e765895): a missing session id used to bail out
        // of registration entirely, so ANY authenticated client could dodge the
        // per-profile concurrency cap just by never sending `session_id`. When
        // none is supplied, fall back to a SYNTHETIC stable bucket keyed on
        // (profileId, deviceId): the same device on the same profile always
        // derives the same id, so its streams occupy exactly one slot
        // (registerStream() dedupes on (profile_id, session_id) and refreshes
        // the heartbeat), while different devices still get distinct slots.
        //
        // The synthetic row rides the NORMAL lifecycle end to end — heartbeat
        // timer, releaseStream(), and cleanupStaleStreams(). GC keys on
        // last_heartbeat_at, never on id shape, so a bucket whose device goes
        // silent is deleted by the 60 s sweep inside
        // StreamSessionService::cleanupStaleStreams() on the next registration
        // attempt: synthetic buckets cannot leak rows. The id fits the column
        // ('synthetic:' + 64 hex = 74 chars <= VARCHAR(100)).
        $sessionId = $this->getSessionId($request)
            ?? self::syntheticSessionBucket($profileId, $deviceId);

        // Try to register the stream
        $registered = $this->streamSessionService->registerStream($profileId, $deviceId, $sessionId);
        if (!$registered) {
            return (new Response())->error(429, 'stream.limit_exceeded', 'StreamLimitExceeded', [
                'denial_type' => 'stream_limit_exceeded',
                'message' => \Phlix\Server\Http\Controllers\ControllerCopy::STREAM_LIMIT_MESSAGE,
                'profile_id' => $profileId,
            ]);
        }

        // Register (or refresh) the heartbeat timer for this streaming session.
        // Keyed + deduped per session inside the service, so repeated requests
        // never accumulate timers; torn down on stream release.
        $this->streamSessionService->registerHeartbeatTimer($sessionId);

        return null;
    }

    /**
     * Count a signature-verified BOUND stream token against its profile budget.
     *
     * S-server-stream-24 (finding phlix-server-stream-017): the /hls, /dash and
     * /livetv stream group runs SignedUrlMiddleware before this middleware, and
     * a token-validated request reached here with a null userId — pre-fix both
     * no-session guards returned immediately, so one shared playlist signature
     * (prefix-scoped over the whole job directory, DEFAULT_TTL 6 h) fanned
     * unlimited concurrent segments outside every per-profile cap. The
     * direct-play twin already counts exactly this case
     * ({@see \Phlix\Server\Http\FastPath\PreRouterFastPaths::checkSignedStreamLimit()});
     * this closes the router-side half under the SAME laws:
     *
     *  - The profile is the token's own binding: SignedUrl::signature() folds
     *    `pid` into the HMAC and the preceding SignedUrlMiddleware verified it
     *    against this exact resource, so a pid reaching this method was minted
     *    for this path and profile (swapping, adding or stripping pid fails
     *    verification with the 401 the caller already saw). The
     *    {@see SignedUrl::isValidProfileId()} re-check is a belt for a future
     *    mount WITHOUT the verifier: such a value was never mintable (mint
     *    refuses unsafe pids), so it reads as "not counted" — the legacy
     *    posture — rather than inventing a denial shape or a 500.
     *  - NO pid means a legacy unbound token: documented expiry-only residual
     *    (PreRouterFastPaths::serveMediaStream carries the same comment). It
     *    passes rather than being charged to a shared anonymous bucket, which
     *    would bill one stranger's leaked playlist to the next holder;
     *    tightening legacy tokens is an owner-visible rollout decision.
     *  - A BOUND request without any device name must NOT skip the cap (twin
     *    law, PreRouterFastPaths::registerDirectPlaySlot docblock): it is
     *    counted under the shared {@see self::UNIDENTIFIED_DEVICE_ID} bucket,
     *    so all segments of one leaked playlist still occupy exactly one slot.
     *  - The session-id ladder applies unchanged — explicit ids win, omissions
     *    fall to {@see self::syntheticSessionBucket()} — so the token path and
     *    the direct-play path converge on the SAME active_streams row for the
     *    same stream.
     *  - Denials reuse this middleware's existing 429 envelope byte-identically
     *    (zero-new-wire-codes law): same fields, same copy, profile_id from the
     *    token binding the requester already holds in their own URL.
     *
     * @param Request $request Incoming token-only request (no session identity).
     *
     * @return Response|null 429 to short-circuit on limit exceeded; null to continue.
     */
    private function registerVerifiedTokenSlot(Request $request): ?Response
    {
        $profileId = $request->queryString(SignedUrl::PROFILE_PARAM);
        if ($profileId === null || $profileId === '' || !SignedUrl::isValidProfileId($profileId)) {
            // Legacy unbound token (or a verifier-less mount): documented
            // expiry-only pass-through, symmetric with the direct-play twin.
            return null;
        }

        $deviceId = $this->getDeviceId($request) ?? self::UNIDENTIFIED_DEVICE_ID;
        $sessionId = $this->getSessionId($request)
            ?? self::syntheticSessionBucket($profileId, $deviceId);

        if (!$this->streamSessionService->registerStream($profileId, $deviceId, $sessionId)) {
            return (new Response())->error(429, 'stream.limit_exceeded', 'StreamLimitExceeded', [
                'denial_type' => 'stream_limit_exceeded',
                'message' => \Phlix\Server\Http\Controllers\ControllerCopy::STREAM_LIMIT_MESSAGE,
                'profile_id' => $profileId,
            ]);
        }

        $this->streamSessionService->registerHeartbeatTimer($sessionId);

        return null;
    }

    /**
     * The synthetic session id for an authenticated stream with no session id.
     *
     * SINGLE SOURCE OF TRUTH for the M-3 derivation — {@see self::__invoke()}
     * and the pre-router direct-play fast path
     * ({@see \Phlix\Server\Http\FastPath\PreRouterFastPaths::checkStreamLimit()},
     * which bypasses the router — MUST land on byte-identical ids so a device
     * that hits both paths occupies the SAME bucket slot instead of doubling up.
     *
     * Stable by construction: same (profileId, deviceId) → same id; the
     * `'synthetic:'` prefix keeps the id distinct from any real UUID session
     * and fits the CHAR(100) column ('synthetic:' + 64 hex = 74 chars).
     */
    public static function syntheticSessionBucket(string $profileId, string $deviceId): string
    {
        return 'synthetic:' . hash('sha256', $profileId . '|' . $deviceId);
    }

    /** The VARCHAR(100) width of the active_streams session_id / device_id columns. */
    public const MAX_TRACKED_ID_LENGTH = 100;

    /**
     * Shared device bucket for a COUNTED stream that carried no device name at
     * all — the bound-token arm of S-server-stream-24 (a token whose signature
     * already binds a profile must not dodge the cap by sending no headers,
     * unlike the session path's documented UA-less pass-through).
     *
     * Value law: byte-identical to PreRouterFastPaths::UNIDENTIFIED_DEVICE_ID
     * (private const — that file is deconflict-locked against other lanes), so
     * one leaked playlist occupies the SAME unidentified bucket on the direct-
     * play path and the router path. StreamLimitSignedTokenCountingTest pins
     * the equality by reflection; a rename on one side alone reddens CI.
     */
    public const UNIDENTIFIED_DEVICE_ID = 'unidentified-device';

    /**
     * Boundary cap for a client-declared stream-tracking id (S-server-http-035).
     *
     * Every carrier of `session_id` (query param, canonical header, legacy
     * header) and the `X-Device-ID` header is client-declared, and both land in
     * VARCHAR(100) columns of the registerStream INSERT. Nothing bounded them
     * before the DB saw the value: on strict MySQL an over-long one raised
     * error 1406 uncaught — every such request was a 500 plus an error-log
     * line, on BOTH twins (this middleware and the pre-router direct-play
     * path). The UA-hash fallback leg is 64 hex by construction and the
     * synthetic bucket 74 chars; only the raw client values needed the cap.
     *
     * An over-long candidate reads as ABSENT, which keeps every documented
     * property intact: a session leg falls through to the NEXT leg (and
     * eventually the M-3 synthetic bucket), and an over-long device header
     * falls through to the UA-hash leg — the cap can therefore never push a
     * request into the documented "no device name at all" pass-through, so it
     * cannot become a cap-dodge. Exactly 100 chars is the column width, so it
     * is accepted verbatim.
     *
     * SINGLE SOURCE OF TRUTH for both twins, mirroring
     * {@see self::syntheticSessionBucket()} above — the ladders in
     * {@see self::getSessionId()}/{@see self::getDeviceId()} and in
     * {@see \Phlix\Server\Http\FastPath\PreRouterFastPaths} run every
     * client-declared leg through this helper, so the cap cannot drift
     * between the paths.
     *
     * @param mixed $candidate A raw header/query value — shape untrusted at the boundary.
     *
     * @return string|null The candidate when it is a non-empty string within the
     *                     column width, or null to mean "absent: continue the ladder".
     */
    public static function cappedTrackingId(mixed $candidate): ?string
    {
        if (!is_string($candidate) || $candidate === '') {
            return null;
        }

        if (strlen($candidate) > self::MAX_TRACKED_ID_LENGTH) {
            return null;
        }

        return $candidate;
    }

    /**
     * Resolve the profile ID from a profile array.
     *
     * Profile IDs are CHAR(36) UUID strings. Returns the ID as-is for use
     * in database queries against the profile_stream_limits table.
     *
     * @param array<string, mixed> $profile Profile array from UserProfileManager.
     *
     * @return string|null Profile ID as string, or null if cannot resolve.
     */
    private function resolveProfileId(array $profile): ?string
    {
        $id = $profile['id'] ?? null;

        if (is_string($id) && $id !== '') {
            return $id;
        }

        return null;
    }

    /**
     * Resolve the account's active profile for a CLAIMLESS request, memoised per
     * (userId, deviceId) for {@see self::PROFILE_MEMO_TTL_NS} (phlix-server-http-026,
     * finding phlix-server-http-026).
     *
     * Returns the resolved profile id, or null when none resolves — and a null is
     * NEVER stored: {@see self::rememberProfile()} is only reached on success, so a
     * profile created or switched between two requests is honoured by the very next
     * one rather than hidden behind a cached refusal. This mirrors the direct-play
     * twin's "denials are never memoised" law
     * ({@see \Phlix\Server\Http\FastPath\PreRouterFastPaths::serveMediaStream()}).
     *
     * The key carries the device so two devices of one account never share an entry
     * (the seat's law); a request with no device name keys on the empty leg and is
     * still a valid per-(user, none) memo line — it is only ever read by another
     * nameless request from the same user.
     *
     * @param string      $userId   The authenticated account id (non-empty).
     * @param string|null $deviceId The resolved device id, or null for none.
     *
     * @return string|null The active profile id, or null when none resolves (denial).
     */
    private function memoisedActiveProfile(string $userId, ?string $deviceId): ?string
    {
        $key = $userId . "\0" . ($deviceId ?? '');
        $now = $this->nowNs();

        $hit = $this->profileMemo[$key] ?? null;
        if ($hit !== null && $now - $hit['at'] < self::PROFILE_MEMO_TTL_NS) {
            return $hit['profileId'];
        }

        // Expired or absent: drop any stale entry so a re-resolution that fails does
        // not leave the old id live past its window.
        unset($this->profileMemo[$key]);

        $profile = $this->profileManager->getActiveProfile($userId);
        $profileId = $profile === null ? null : $this->resolveProfileId($profile);

        if ($profileId === null) {
            return null;
        }

        $this->rememberProfile($key, $now, $profileId);

        return $profileId;
    }

    /**
     * Store one successful profile resolution, pruning aged-out entries once the
     * memo passes its cap. Past the cap with every entry still live, the memo is
     * reset: at worst one extra lookup per (user, device). Same discipline as
     * {@see \Phlix\Media\Library\RatingGate::rememberFilter()}.
     */
    private function rememberProfile(string $key, int $now, string $profileId): void
    {
        $this->profileMemo[$key] = ['at' => $now, 'profileId' => $profileId];

        if (count($this->profileMemo) <= self::PROFILE_MEMO_MAX_ENTRIES) {
            return;
        }

        foreach ($this->profileMemo as $memoKey => $entry) {
            if ($now - $entry['at'] >= self::PROFILE_MEMO_TTL_NS) {
                unset($this->profileMemo[$memoKey]);
            }
        }
        if (count($this->profileMemo) > self::PROFILE_MEMO_MAX_ENTRIES) {
            $this->profileMemo = [];
        }
    }

    /**
     * The monotonic clock the memo reads: the injected seam when one was given,
     * otherwise `hrtime(true)` — never `time()`/`microtime(true)`, per the estate
     * monotonic-time law.
     */
    private function nowNs(): int
    {
        return $this->clock !== null ? (int) ($this->clock)() : (int) hrtime(true);
    }

    /**
     * Extract the device ID from the request.
     *
     * The client-declared header leg runs through
     * {@see self::cappedTrackingId()} (S-server-http-035): an over-long header
     * reads as absent and the request falls through to the UA-hash leg — which
     * is 64 hex characters and cannot overflow the column either.
     *
     * @param Request $request The incoming request.
     *
     * @return string|null The device ID, or null if not found.
     */
    private function getDeviceId(Request $request): ?string
    {
        // Try header first (column-width capped).
        $deviceId = self::cappedTrackingId($request->getHeader('X-Device-ID'));
        if ($deviceId !== null) {
            return $deviceId;
        }

        // Fall back to a hash of the user agent
        $userAgent = $request->getHeader('User-Agent');
        if (is_string($userAgent) && $userAgent !== '') {
            return hash('sha256', $userAgent);
        }

        return null;
    }

    /**
     * Extract the session ID from the request.
     *
     * Ladder (INFO-SERVER-18, review server__fedev): query param → canonical
     * header → legacy header. The canonical spelling is the one the estate's
     * clients actually send — the API client and the transcode module set
     * exactly `X-Phlix-Session-ID` on every request, and CorsManager
     * advertises it on ALLOW_HEADERS — while this ladder previously knew
     * only the legacy `X-Session-ID` form. Header-only clients (no query
     * session id) therefore fell through to the synthetic (profile, device)
     * bucket, so the same physical stream could occupy a DIFFERENT slot on
     * the query-carrying HLS path than on the header-carrying direct path —
     * exactly the doubling the SSOT helper above exists to prevent.
     *
     * Trust boundary, stated honestly: every carrier here is client-declared
     * by design. The M-3 defense is the SYNTHETIC DEFAULT on omission (the
     * cap cannot be dodged by never sending an id), not secrecy of the id;
     * a client rotating invented ids burns a distinct slot per invented row
     * against its own profile's cap and the 60 s silent-row sweep reclaims
     * them. Every leg is additionally width-capped via
     * {@see self::cappedTrackingId()} (S-server-http-035): an over-long value
     * reads as ABSENT so the ladder continues (and ultimately reaches the
     * synthetic bucket) instead of pushing a >VARCHAR(100) bind into the
     * registerStream INSERT and 500ing every such request.
     * PreRouterFastPaths::getStreamSessionId() is the direct-play twin of
     * this ladder — the two MUST stay byte-identical in precedence.
     *
     * @param Request $request The incoming request.
     *
     * @return string|null The session ID, or null if not found.
     */
    private function getSessionId(Request $request): ?string
    {
        // Check for session_id query param (used by HLS clients).
        // queryString() reads the very map the removed second leg probed
        // directly — and is strictly broader (it also coerces scalars) — so
        // that leg was unreachable for any input (S-server-http-022).
        $sessionId = self::cappedTrackingId($request->queryString('session_id'));
        if ($sessionId !== null) {
            return $sessionId;
        }

        // Canonical header — the spelling every first-party client sends.
        $sessionId = self::cappedTrackingId($request->getHeader('X-Phlix-Session-ID'));
        if ($sessionId !== null) {
            return $sessionId;
        }

        // Legacy X-Session-ID header, kept working as a fallback.
        $sessionId = self::cappedTrackingId($request->getHeader('X-Session-ID'));
        if ($sessionId !== null) {
            return $sessionId;
        }

        return null;
    }
}
