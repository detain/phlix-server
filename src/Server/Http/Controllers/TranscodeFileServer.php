<?php

/**
 * Phlix media server component: Controllers.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Server\Http\Controllers;

use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Common\Time\HttpDate;
use Phlix\Common\Uuid;
use Phlix\Media\Library\RatingGate;
use Phlix\Media\Transcoding\TranscodeManager;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\Response;

/**
 * Shared file-serving for the HLS and DASH controllers.
 *
 * Both protocols are produced by a single CMAF encode into one job directory and
 * reference their segments by relative filename, so serving is identical: validate
 * the requested filename (no path traversal) and reply with the right content type
 * / caching. Live and in-progress playlists & manifests are `no-cache` (they may be
 * rewritten while the encode runs); a FINISHED VOD playlist gets a short private
 * max-age and an ETag (#13c); segments are immutable and cached hard, as `private`
 * so a shared cache never stores access-controlled bytes.
 *
 * Bodies are streamed through Workerman's event loop via {@see Response::withFile()}
 * rather than buffered into worker memory with `file_get_contents()`: multi-MB
 * segments would otherwise pin a full copy of every concurrent request's segment in
 * the resident worker, driving memory and GC pressure. Streaming also gives us real
 * HTTP `Range` support (single range → 206 + `Content-Range`, unsatisfiable → 416)
 * and `Last-Modified` / conditional-GET handling for free, mirroring the direct-play
 * `PreRouterFastPaths::serveMediaStream()` path.
 */
trait TranscodeFileServer
{
    /**
     * Bytes read from the end of an `.m3u8` to look for its closing `#EXT-X-ENDLIST`
     * (#13c). A finished VOD playlist ends with that tag, so 512 bytes is ample.
     */
    private const ENDLIST_PROBE_BYTES = 512;

    /**
     * Largest finished playlist whose whole content is digested for its ETag (item 6).
     * A VOD playlist is one line per segment, so a few tens of KB; 1 MiB is far above any
     * real one and keeps the blocking read bounded. Above it, the ETag is stat-based.
     */
    private const PLAYLIST_DIGEST_MAX_BYTES = 1048576;

    /**
     * Staleness bound, in nanoseconds, for a memoised serve-time over-cap verdict
     * (S-http-004). Deliberately equal to {@see RatingGate::FILTER_MEMO_TTL_NS}
     * (30 s): the profile cap itself is already cached for that window, so caching
     * the verdict derived from it cannot widen the parental staleness bound past
     * what the gate already documents. A tightened cap therefore takes up to 30 s
     * to bite on this worker — the same bound as the cap resolution above it.
     */
    private const RATING_MEMO_TTL_NS = 30_000_000_000;

    /** Upper bound on the over-cap verdict memo; aged-out entries are pruned past it. */
    private const RATING_MEMO_MAX_ENTRIES = 512;

    /**
     * Serve-time over-cap verdicts keyed by "mediaId\0userId\0capFingerprint",
     * stamped with the hrtime they were decided at (S-http-004). A per-WORKER
     * static rather than an instance field: the decision is a function of
     * (media, user, cap), not of one controller object, and every request the
     * worker serves shares it. Each class using this trait keeps its own copy
     * (a Workerman HTTP worker runs one instance of each), so the HLS and DASH
     * rails memoise independently — a stream session lives on one rail, so that
     * costs nothing and avoids any cross-rail sharing question.
     *
     * @var array<string, array{at: int, overCap: bool}>
     */
    private static array $overCapVerdictMemo = [];

    /**
     * Serves a single file from a transcode job directory.
     *
     * The file is streamed via {@see Response::withFile()} (event-loop file sender)
     * instead of being read into memory. HTTP semantics honoured:
     *   - `Range: bytes=A-B` / `bytes=A-` / `bytes=-N` (suffix) → 206 + `Content-Range`
     *     (Workerman derives these from the offset/length window; an over-long `B` is
     *     clamped to EOF per RFC 7233 §2.1, not rejected); unsatisfiable range → 416.
     *   - `If-Modified-Since` matching the file mtime → 304 (immutable segments and
     *     finished VOD playlists; live `no-cache` playlists/manifests are never
     *     short-circuited).
     *   - `If-None-Match` matching the ETag of a finished VOD playlist → 304 (#13c).
     *   - Otherwise 200 with the whole file. `Content-Length`, `Accept-Ranges`, and
     *     `Last-Modified` are emitted automatically by the Workerman file sender.
     *
     * @param Request $request The incoming request (for `Range` / conditional GET).
     * @param string  $dir     Absolute job directory (empty → 400).
     * @param string  $file    Requested filename within the job dir.
     * @param string  $withinBaseDir Optional trusted base: when non-empty the
     *     job dir must RESOLVE (realpath) inside it AND the served file must
     *     RESOLVE inside that job dir — defense-in-depth behind the handlers'
     *     {@see isSafeJobId()} gate, so not even a planted symlink can stream
     *     bytes from outside the segment tree: neither a job-DIRECTORY link
     *     (2026-11-03 review server__secaudit, Critical) nor a symlinked FILE
     *     inside a legitimate job dir (same review, Minor cure 2026-11-04 —
     *     is_file() and the file sender follow symlinks, so dir-prefix-only
     *     containment was not enough). A dir or file that does not exist or
     *     escapes answers the SAME 404 the missing file already answers — no
     *     new oracle, no new envelope.
     *
     * @return Response The file response, or a 304/400/404/416 status.
     */
    private function serveJobFile(Request $request, string $dir, string $file, string $withinBaseDir = ''): Response
    {
        if ($dir === '' || !$this->isSafeFilename($file)) {
            return (new Response())->status(400)->json(['error' => 'Invalid request']);
        }

        $path = $dir . '/' . $file;

        if ($withinBaseDir !== '') {
            $base = realpath($withinBaseDir);
            $resolved = realpath($dir);
            if ($base === false || $resolved === false || !str_starts_with($resolved, $base . DIRECTORY_SEPARATOR)) {
                return (new Response())->status(404)->json(['error' => 'Segment not found']);
            }

            // FILE arm (2026-11-04 review server__secaudit, Minor): containment
            // is realpath-scoped down to the served bytes, not just the job
            // directory — is_file() and Workerman's file sender FOLLOW symlinks,
            // so a symlinked segment planted inside a legitimate in-base job dir
            // would otherwise stream out-of-tree content. The resolved path must
            // be the job dir itself or live under it; anything else (including a
            // dangling link realpath cannot resolve) answers the same ordinary
            // missing-file 404 — no new oracle, no new wire code — with the
            // escape detail left in the structured HTTP-channel log for the
            // operator (S-http-17: LoggerFactory replaces the bare error_log call).
            $real = realpath($path);
            $escapesJobDir = $real === false
                || ($real !== $resolved && !str_starts_with($real, $resolved . DIRECTORY_SEPARATOR));
            if ($escapesJobDir) {
                LoggerFactory::get(LogChannels::HTTP)->error(
                    'streaming: transcode file refused (resolves outside its job dir)',
                    ['path' => $path, 'resolved' => $real === false ? 'unresolvable' : $real]
                );
                return (new Response())->status(404)->json(['error' => 'Segment not found']);
            }
            $path = $real;
        }

        if (!is_file($path)) {
            return (new Response())->status(404)->json(['error' => 'Segment not found']);
        }

        $contentType = self::contentTypeFor($file);
        // PHP's stat cache holds one entry, and a rewritten playlist must not be
        // validated against its previous size or mtime (#13c ETag): drop it first.
        clearstatcache(true, $path);
        // phlix-server-http-035 (S-http-027): the cast above this line turned a
        // failed stat into `(int) false` = 0, so a segment the size could not be
        // measured was advertised as a 200 with a zero-length body. The read is
        // already past the stat cache (the #13c ETag law), so false is reachable
        // here without changing the measurement — what was missing was the arm.
        // An unmeasurable file answers the same missing-file 404 as is_file()
        // above: no new oracle, no new envelope. The @ silences the warning for
        // a file removed between the gate and this stat (FileBodySender::send()).
        $size = @filesize($path);
        if ($size === false) {
            return (new Response())->status(404)->json(['error' => 'Segment not found']);
        }
        $fileSize = $size;
        // #13c: a FINISHED VOD playlist is immutable, so it gets a short private
        // max-age and an ETag. A live or in-progress playlist stays `no-cache`.
        $completeVod = self::isCompletedVodPlaylist($path, $file, $fileSize);
        $cacheControl = self::cacheControlFor($file, $completeVod);
        $mtime = filemtime($path);
        $lastModified = $mtime !== false ? HttpDate::gmt($mtime) : null;
        $stat = stat($path);
        $etag = null;
        if ($completeVod && $stat !== false) {
            $etag = self::contentEtagFor($path, $fileSize)
                ?? self::etagFor((int) $stat['ino'], $fileSize, (int) $stat['mtime'], (int) $stat['ctime']);
        }

        // Conditional GET: immutable segments carry a year-long max-age, so a
        // revalidating client/cache can be answered 304 without re-sending the body.
        // In-progress playlists/manifests are `no-cache` (they may be rewritten during
        // the encode) and are never short-circuited to 304. RFC 7232 §3.3: when an
        // If-None-Match is present it decides alone, so the date check applies only
        // when it is absent.
        //
        // Playlists (`.m3u8`) are excluded from the date check even when finished:
        // Last-Modified has one-second resolution, so a client revalidating an
        // in-progress playlist could receive a 304 for the same second in which
        // ENDLIST was appended and keep the unfinished copy. A finished playlist
        // is validated by its ETag alone, which covers size and inode as well.
        // S-server-http-18 (phlix-server-http-029): the conditional header is read
        // ONCE here and reused by both arms below — the old shape paid a second
        // full getHeader() lookup for the exact same value.
        $ifNoneMatch = $request->getHeader('If-None-Match');
        $ifNoneMatchPresent = $ifNoneMatch !== null;
        $isPlaylist = strtolower(pathinfo($file, PATHINFO_EXTENSION)) === 'm3u8';
        if ($cacheControl !== 'no-cache' && !$isPlaylist && $lastModified !== null && !$ifNoneMatchPresent) {
            $ims = $request->getHeader('If-Modified-Since');
            if (is_string($ims) && trim($ims) === $lastModified) {
                return self::withValidator(
                    (new Response())
                        ->status(304)
                        ->header('Cache-Control', $cacheControl)
                        ->header('Last-Modified', $lastModified),
                    $etag,
                );
            }
        }

        // ETag revalidation for a finished VOD playlist (#13c): a matching
        // If-None-Match answers 304 without re-sending the playlist.
        if ($etag !== null && self::ifNoneMatchMatches($ifNoneMatch, $etag)) {
            return self::withValidator(
                (new Response())
                    ->status(304)
                    ->header('Cache-Control', $cacheControl)
                    ->header('Last-Modified', (string) $lastModified),
                $etag,
            );
        }

        // RFC 7233 §3.2 (minors M-SERVER-48, W-min108): a Range is only
        // honorable while it refers to the SAME bytes the client saw. When
        // If-Range is present, it must match this file's current validator —
        // the very Last-Modified string the conditional-GET arm above compares
        // and Workerman emits at send. A mismatch (or an unverifiable mtime)
        // means the file changed since the client's window was negotiated:
        // the Range is then IGNORED entirely — even an unsatisfiable one
        // answers the full 200, never a 416 — and never spliced into changed
        // bytes. Absent/empty If-Range keeps the historical behavior exactly.
        // RFC 7233 §3.2 allows an entity-tag as well as an HTTP-date. An entity-tag
        // is compared strongly: a weak tag never matches, and a file with no ETag
        // (a live playlist or a segment) cannot match one.
        $ifRange = $request->getHeader('If-Range');
        $rangeStale = false;
        if (is_string($ifRange) && $ifRange !== '') {
            $ifRangeValue = trim($ifRange);
            if (str_starts_with($ifRangeValue, '"') || str_starts_with($ifRangeValue, 'W/')) {
                $rangeStale = $etag === null
                    || str_starts_with($ifRangeValue, 'W/')
                    || $ifRangeValue !== $etag;
            } else {
                $rangeMtime = filemtime($path);
                $rangeValidator = $rangeMtime === false
                    ? null
                    : HttpDate::gmt($rangeMtime);
                $rangeStale = $rangeValidator === null || $ifRangeValue !== $rangeValidator;
            }
        }

        // Single byte-range (either `bytes=A-B`/`bytes=A-` or a suffix `bytes=-N`,
        // "last N bytes") lets the player seek within a segment and lets a browser
        // probe (`Range: bytes=0-`) get a proper 206. Workerman emits Content-Range +
        // 206 from the offset/length window passed to withFile(). Multi-range or
        // malformed values fall through to a whole-file 200 — an RFC 7233-permitted
        // fallback for a range the server won't otherwise satisfy. A stale
        // If-Range validator suppresses the whole branch above (§3.2).
        $range = $rangeStale ? null : self::parseRange($request->getHeader('Range'), $fileSize);
        if ($range !== null) {
            if (!$range['satisfiable']) {
                return (new Response())
                    ->status(416)
                    ->header('Content-Type', $contentType)
                    ->header('Content-Range', "bytes */{$fileSize}");
            }
            return self::withValidator(
                (new Response())
                    ->status(206)
                    ->header('Content-Type', $contentType)
                    ->header('Cache-Control', $cacheControl),
                $etag,
            )->withFile($path, $range['start'], $range['end'] - $range['start'] + 1);
        }

        return self::withValidator(
            (new Response())
                ->header('Content-Type', $contentType)
                ->header('Cache-Control', $cacheControl),
            $etag,
        )->withFile($path);
    }

    /**
     * Attach an ETag to a response when one applies (a finished VOD playlist).
     *
     * @param Response    $response The response being built.
     * @param string|null $etag     The validator, or null for none.
     */
    private static function withValidator(Response $response, ?string $etag): Response
    {
        return $etag === null ? $response : $response->header('ETag', $etag);
    }

    /**
     * The validator for a finished VOD playlist, digested from its CONTENT (item 6, #13c).
     *
     * A stat-based validator cannot see a rewrite. The playlist is written in place, with
     * no temp-and-rename, so a finished playlist rewritten at the same byte length within
     * the same second keeps its inode, size, mtime and ctime, and with them its ETag. A
     * digest of the bytes changes whenever the bytes do.
     *
     * Bounded: the read is capped at PLAYLIST_DIGEST_MAX_BYTES + 1, so a file that grows
     * past the cap is never read whole. A playlist over the cap, or one that cannot be
     * read, returns null and the caller falls back to {@see self::etagFor()}. Documented
     * residual: an in-place, same-length, same-second rewrite of a playlist over 1 MiB is
     * not detected by its ETag. A real VOD playlist is a few tens of KB, one line per segment.
     *
     * @param string $path The playlist's resolved absolute path.
     * @param int    $size The size of the file as stat'ed, bytes.
     *
     * @return string|null The quoted digest, or null to use the stat-based validator.
     */
    private static function contentEtagFor(string $path, int $size): ?string
    {
        if ($size <= 0 || $size > self::PLAYLIST_DIGEST_MAX_BYTES) {
            return null;
        }

        $bytes = @file_get_contents($path, false, null, 0, self::PLAYLIST_DIGEST_MAX_BYTES + 1);
        if (!is_string($bytes) || strlen($bytes) > self::PLAYLIST_DIGEST_MAX_BYTES) {
            return null;
        }

        return '"' . md5($bytes) . '"';
    }

    /**
     * The stat-based validator for a finished VOD playlist that is too large to digest:
     * a digest of its inode, size, mtime and ctime (#13c).
     *
     * mtime and ctime have one-second resolution, so a same-size rewrite within the
     * same second keeps both. An atomic replace (write to a new file, rename over
     * the old) gets a new inode, which is what makes this validator change then. Used
     * only as the fallback of {@see self::contentEtagFor()}.
     *
     * @param int $inode Inode number.
     * @param int $size  File size, bytes.
     * @param int $mtime Last-modified time, seconds.
     * @param int $ctime Inode change time, seconds.
     */
    private static function etagFor(int $inode, int $size, int $mtime, int $ctime): string
    {
        return '"' . md5($inode . ':' . $size . ':' . $mtime . ':' . $ctime) . '"';
    }

    /**
     * RFC 7232 §3.2 `If-None-Match` for a single validator: `*`, or a comma-separated
     * list containing the ETag (a weak `W/` prefix is ignored for this GET).
     *
     * @param mixed  $header The raw header value, or null/false when absent.
     * @param string $etag   The current validator.
     */
    private static function ifNoneMatchMatches(mixed $header, string $etag): bool
    {
        if (!is_string($header) || trim($header) === '') {
            return false;
        }
        if (trim($header) === '*') {
            return true;
        }
        foreach (explode(',', $header) as $candidate) {
            $candidate = trim($candidate);
            if (str_starts_with($candidate, 'W/')) {
                $candidate = substr($candidate, 2);
            }
            if ($candidate === $etag) {
                return true;
            }
        }

        return false;
    }

    /**
     * True when an HLS playlist is a FINISHED VOD playlist: its closing
     * `#EXT-X-ENDLIST` sits in the last bytes of the file at the size the caller
     * stat'ed (#13c). A live or in-progress playlist has no ENDLIST yet, so it is
     * never treated as complete.
     *
     * I/O: one read of at most {@see self::ENDLIST_PROBE_BYTES} bytes from the
     * playlist, on the request path, and only for an `.m3u8` request. A finished
     * playlist then takes one more bounded read for its content ETag
     * ({@see self::contentEtagFor()}, at most PLAYLIST_DIGEST_MAX_BYTES). Both are
     * blocking reads: see docs/dev/BLOCKING_IO_EXCEPTIONS.md, sites (b) and (c), which
     * the owner has to decide on before they are accepted for a network-mounted
     * transcode dir.
     *
     * @param string $path The playlist's resolved absolute path.
     * @param string $file The requested filename (extension decides the check).
     * @param int    $size The size of the file as stat'ed, bytes.
     */
    private static function isCompletedVodPlaylist(string $path, string $file, int $size): bool
    {
        if (strtolower(pathinfo($file, PATHINFO_EXTENSION)) !== 'm3u8' || $size <= 0) {
            return false;
        }

        $window = min($size, self::ENDLIST_PROBE_BYTES);
        $tail = @file_get_contents($path, false, null, $size - $window, $window);

        return is_string($tail) && str_contains($tail, '#EXT-X-ENDLIST');
    }

    /**
     * Parses an HTTP `Range` header into a `[start, end]` byte window against a
     * known file size, per RFC 7233 §2.1.
     *
     * Supports the two single-range forms a real client/cache can send:
     *   - `bytes=A-B` / `bytes=A-` (open-ended → to EOF). An over-long last-byte-pos
     *     (`B >= $fileSize`) is CLAMPED to `$fileSize - 1`, not rejected — treating it
     *     as unsatisfiable would be a spec deviation that can spuriously fail a
     *     conforming client's request (e.g. `bytes=0-999999999`).
     *   - `bytes=-N` (suffix range: "the last N bytes"). `N <= 0` or an empty file is
     *     unsatisfiable.
     *
     * A multi-range value (`bytes=0-1,4-5`) or anything else that doesn't match
     * either form returns null so the caller falls back to a whole-file 200 — a
     * valid RFC 7233 fallback for a range the server won't otherwise satisfy.
     *
     * @param string|null $rangeHeader The raw `Range` header value, or null.
     * @param int         $fileSize    The size of the file being served, in bytes.
     *
     * @return array{satisfiable: bool, start: int, end: int}|null Null when the
     *         header isn't a supported single-range form (whole-file 200 fallback);
     *         otherwise the resolved window, or `satisfiable: false` for a 416.
     */
    public static function parseRange(?string $rangeHeader, int $fileSize): ?array
    {
        // Delegates to the standalone parser. External callers that don't use
        // this trait should invoke ByteRangeParser::parse() directly (calling a
        // static method on a trait is deprecated as of PHP 8.1).
        return ByteRangeParser::parse($rangeHeader, $fileSize);
    }

    /**
     * Serve-time parental ACCESS re-check for an HLS/DASH transcode job (Finding
     * 1b — defense-in-depth). Maps the job back to its `media_item_id` and, for a
     * capped active profile, denies serving any file of an over-cap job (by
     * EFFECTIVE rating) — so a leaked/replayed signed URL still 404s for a capped
     * session even though the minting endpoints (start/status) already gate it.
     *
     * Strict no-op (returns false → serve) whenever the gate cannot restrict:
     *   - the gate/transcoder is unwired (legacy/no-container construction);
     *   - {@see RatingGate::resolveFilterForSignedRequest()} yields null
     *     (owner/admin, no active profile, no cap, or an unauthenticated request
     *     — e.g. a bare signed-token manifest fetch that carries no session
     *     userId);
     *   - the job → media-item mapping can't be resolved (a stale/evicted job row
     *     will 404 in {@see serveJobFile()} on its own).
     *
     * hls.js attaches the session Bearer to every segment XHR (and same-origin
     * requests carry the session cookie), so `$request->userId` is populated for
     * the actual byte-bearing segment requests, where this re-check bites.
     *
     * 🔓 S235 — this is a DELIBERATE, explicitly-named opt-out from the gate's
     * fail-closed default for an unidentified request. These routes sit behind
     * {@see \Phlix\Server\Http\Middleware\SignedUrlMiddleware}, so "no userId"
     * here means "a valid signature was presented", not "nobody asked": the
     * `<video>`/hls.js manifest fetch can attach no Bearer header at all, and
     * failing closed on it would 404 every transcoded stream. Hence
     * `resolveFilterForSignedRequest()` and NOT `resolveFilterForUser()`.
     *
     * S-http-004 (phlix-server-http-004): the decision is memoised per worker
     * for {@see self::RATING_MEMO_TTL_NS} so a capped profile streaming N
     * segments of one job pays ONE effective-rating DB walk per window instead
     * of one per segment; see {@see self::$overCapVerdictMemo}.
     *
     * @param Request               $request          The incoming request (for userId).
     * @param string                $jobId            Transcode job id.
     * @param TranscodeManager|null $transcodeManager Job → media-item resolver.
     * @param RatingGate|null       $ratingGate       Shared parental access gate.
     *
     * @return bool True when the job is over-cap for this request (deny), else false.
     */
    private function transcodeJobOverCap(
        Request $request,
        string $jobId,
        ?TranscodeManager $transcodeManager,
        ?RatingGate $ratingGate
    ): bool {
        if ($transcodeManager === null || $ratingGate === null || $jobId === '') {
            return false;
        }

        // Read the request's user id ONCE: it feeds both the cap resolution and
        // the memo key below. Reading it twice would be a redundant Request-member
        // read on the per-segment hot path (and trips the S431 census guard, which
        // counts exactly these).
        $userId = $request->userId ?? '';

        $filter = $ratingGate->resolveFilterForSignedRequest($userId);
        if ($filter === null) {
            return false;
        }

        // S-server-http-18 (phlix-server-http-036): this runs per requested segment, so
        // the job→media lookup must not hammer the DB. getJobMediaItemId() now rides the
        // manager's memoized job-row cache (the narrow select gained media_item_id):
        // the first decision for a job pays one SELECT, every later one is a cache hit.
        $mediaId = $transcodeManager->getJobMediaItemId($jobId);
        if ($mediaId === null) {
            return false;
        }

        // S-http-004 (phlix-server-http-004): the job→media lookup is memoised
        // (S-server-http-18), but the EFFECTIVE-RATING decision was not — with a
        // string id, {@see RatingGate::isAllowed()} runs
        // ItemRepository::effectiveContentRatingsForIds() on the request path, so
        // a capped profile streaming N segments of one job paid one DB walk per
        // segment (5-10/s on the serving worker) on top of the cached job row.
        // The verdict is memoised per worker with the same TTL discipline as
        // RatingGate::$filterMemo, so the first decision for a
        // (media, user, cap) pays the walk and every later one inside the window
        // is a cache hit. The cap is in the key because the verdict is a function
        // of it: a switched session that resolves a DIFFERENT cap misses and
        // recomputes rather than inheriting the other profile's verdict.
        $memoKey = $mediaId . "\0" . $userId . "\0" . md5(serialize($filter));
        $now = hrtime(true);
        $hit = self::$overCapVerdictMemo[$memoKey] ?? null;
        if ($hit !== null && $now - $hit['at'] < self::RATING_MEMO_TTL_NS) {
            return $hit['overCap'];
        }

        $overCap = !$ratingGate->isAllowed($mediaId, $filter);
        self::rememberOverCapVerdict($memoKey, $now, $overCap);

        return $overCap;
    }

    /**
     * Store one serve-time over-cap verdict, pruning aged-out entries once the
     * memo passes its cap. Past the cap with every entry still live, the memo is
     * reset: at worst one extra rating walk per (media, user, cap). Mirrors
     * {@see RatingGate::rememberFilter()}.
     *
     * @param string $key     The "mediaId\0userId\0capFingerprint" memo key.
     * @param int    $now     The hrtime(true) stamp the decision was taken at.
     * @param bool   $overCap The verdict: true denies, false serves.
     */
    private static function rememberOverCapVerdict(string $key, int $now, bool $overCap): void
    {
        self::$overCapVerdictMemo[$key] = ['at' => $now, 'overCap' => $overCap];

        if (count(self::$overCapVerdictMemo) <= self::RATING_MEMO_MAX_ENTRIES) {
            return;
        }

        foreach (self::$overCapVerdictMemo as $memoKey => $entry) {
            if ($now - $entry['at'] >= self::RATING_MEMO_TTL_NS) {
                unset(self::$overCapVerdictMemo[$memoKey]);
            }
        }
        if (count(self::$overCapVerdictMemo) > self::RATING_MEMO_MAX_ENTRIES) {
            self::$overCapVerdictMemo = [];
        }
    }

    /**
     * True when the filename is a plain segment/playlist name (no path traversal).
     *
     * The router already restricts `{file}` to a single non-slash segment; this
     * additionally forbids `..` and any character outside the known-safe set.
     */
    private function isSafeFilename(string $file): bool
    {
        if ($file === '' || str_contains($file, '..')) {
            return false;
        }
        return preg_match('/^[A-Za-z0-9._-]+$/', $file) === 1;
    }

    /**
     * True when the value is a canonical UUID v4 — the ONLY shape a transcode
     * job id has ever had ({@see \Phlix\Media\Transcoding\TranscodeManager}
     * mints ids via {@see Uuid::v4()}).
     *
     * The 2026-11-03 security review (server__secaudit, Critical) named the
     * missing arm of this exact predicate: `{job_id}` is matched against the
     * still-percent-encoded path but rawurldecoded once at the router boundary
     * (S435), so a `%2e%2e%2f` sequence arrives downstream as a literal
     * `../` segment. The file arm of the pair ({@see isSafeFilename()}) was
     * always enforced; the job-id arm was not, and the id is interpolated into
     * the served path. A UUID shape check is not a heuristic here: it is the
     * exact generator contract, so it accepts every real id and rejects every
     * traversal shape by construction.
     */
    private function isSafeJobId(string $jobId): bool
    {
        return Uuid::isV4($jobId);
    }

    /**
     * Maps a filename extension to its media content type.
     */
    private static function contentTypeFor(string $file): string
    {
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        return match ($ext) {
            'm3u8' => 'application/vnd.apple.mpegurl',
            'mpd' => 'application/dash+xml',
            'm4s', 'mp4' => 'video/mp4',
            'ts' => 'video/mp2t',
            // Extracted subtitle sidecars (sub-{index}.vtt) served from the job
            // dir alongside the CMAF segments for the player's <track> elements.
            'vtt' => 'text/vtt',
            default => 'application/octet-stream',
        };
    }

    /**
     * Cache policy per file kind.
     *
     * - Segments are immutable and cached for a year, as `private` (#13c): they are
     *   access-controlled bytes, and a shared cache must not store them.
     * - A FINISHED VOD playlist (#13c) is immutable once its job completes: `private`
     *   with a short max-age, revalidated by its ETag.
     * - Live and in-progress playlists/manifests must not be cached, because they
     *   update during the encode.
     *
     * @param string $file               The requested filename.
     * @param bool   $completeVodPlaylist True when an `.m3u8` is a finished VOD playlist.
     */
    private static function cacheControlFor(string $file, bool $completeVodPlaylist = false): string
    {
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        if ($ext === 'm3u8' && $completeVodPlaylist) {
            return 'private, max-age=60';
        }
        return ($ext === 'm3u8' || $ext === 'mpd') ? 'no-cache' : 'private, max-age=31536000';
    }
}
