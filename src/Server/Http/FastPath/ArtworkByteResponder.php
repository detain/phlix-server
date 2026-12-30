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
use Phlix\Common\Time\HttpDate;
use Phlix\Media\Storage\ArtworkStorage;
use Phlix\Server\Http\Controllers\ControllerCopy;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\Response;

use function is_string;
use function json_encode;
use function sprintf;
use function stat;
use function strtotime;

/**
 * The one byte-serving implementation every locally-cached image endpoint shares (S73).
 *
 * Extracted VERBATIM from the inline body of
 * {@see \Phlix\Server\Http\FastPath\PreRouterFastPaths::serveArtwork()} so the new
 * `GET /api/v1/people/{personId}/photo` route serves through the SAME conditional-GET
 * machinery rather than a second copy of it. Two implementations of a cache
 * contract drift; one cannot. The behaviour pinned by the 22 artwork caching
 * tests is unchanged by construction:
 *
 * - ETag is the existing `"<size-hex>-<mtime-hex>"` tag; Last-Modified derives
 *   from the same stat so both stay consistent.
 * - If-None-Match is authoritative; If-Modified-Since is the fallback only when
 *   no ETag was sent.
 * - 304 carries the validators and NO body; 200 attaches the file via
 *   {@see Response::withFile()} (event-loop sendfile, never buffered).
 * - Cache-Control keeps the 1-year immutable freshness on BOTH auth arms but
 *   scopes them differently (S-http-043, finding phlix-server-http-061): a
 *   resolved session gets `private, max-age=31536000, immutable` — a shared
 *   cache must not hold session-gated posters for a year without re-reaching
 *   the rail gates — while a verified signed URL keeps
 *   `public, max-age=31536000, immutable`, because the minted token is itself
 *   the capability an intermediary caches against. The arm discriminator is
 *   the same one {@see self::rejectUnlessSigned()} uses: a non-empty userId
 *   is a session. The variant file's identity is (key, size) and it is only
 *   ever rewritten whole — that is what makes `immutable` sound on either arm.
 *
 * @package Phlix\Server\Http\FastPath
 */
final class ArtworkByteResponder
{
    /** Non-exhaustive: every entry point is static and stateless. */
    private function __construct()
    {
    }

    /**
     * The flat 404 JSON a variant miss yields (the pre-S73 shape, kept byte-identical).
     */
    public static function notFound(): Response
    {
        return (new Response())
            ->status(404)
            ->header('Content-Type', 'application/json; charset=utf-8')
            ->body(json_encode(['error' => 'Artwork not found']) ?: '{"error":"Artwork not found"}');
    }

    /**
     * The flat 400 JSON a malformed size parameter yields (checked BEFORE auth
     * and BEFORE any storage lookup — the landmine ordering this endpoint family
     * documents: an unknown size must never reach a filesystem path build).
     */
    public static function invalidSize(): Response
    {
        return (new Response())
            ->status(400)
            ->header('Content-Type', 'application/json; charset=utf-8')
            ->body(json_encode(['error' => 'Invalid size parameter']) ?: '{"error":"Invalid size parameter"}');
    }

    /**
     * Shared inline authorisation: resolved session OR a valid signed-URL token.
     *
     * ⚠ `$signedResource` is canonicalised by {@see SignedUrl::canonicalResource()}
     * before hashing, which strips any query string. Passing a resource WITH a
     * query is therefore harmless but not load-bearing — see the measured note in
     * {@see PreRouterFastPaths::serveArtwork()}. The PATH is what binds.
     *
     * @param Request $request        The request being authorised.
     * @param string  $signedResource The resource spelling the URL was minted
     *                                over (query, if any, is not hashed).
     *
     * @return Response|null A 401 to return immediately, or null to proceed.
     */
    public static function rejectUnlessSigned(Request $request, string $signedResource): ?Response
    {
        $userId = $request->userId;
        if ($userId !== null && $userId !== '') {
            return null;
        }

        $signer = SignedUrl::fromEnv();
        $exp = $request->query['exp'] ?? null;
        $sig = $request->query['sig'] ?? null;
        $pid = $request->query[SignedUrl::PROFILE_PARAM] ?? null;

        $verified = $signer->verify(
            $signedResource,
            is_string($exp) ? $exp : null,
            is_string($sig) ? $sig : null,
            null,
            is_string($pid) ? $pid : null,
        );
        if ($verified) {
            return null;
        }

        return (new Response())->status(401)->text(ControllerCopy::UNAUTHENTICATED_LABEL);
    }

    /**
     * Conditional-GET byte-serve of an existing local variant file.
     *
     * Honours conditional requests AFTER auth, size validation and the caller's
     * existence check — freshness is only ever decided for a request that would
     * otherwise be served.
     *
     * @param Request $request     The authorised request.
     * @param string  $artworkPath Absolute path to the stored variant (caller proved it exists).
     * @param string  $size        The validated size name ('logo' selects image/png, everything else image/jpeg).
     */
    public static function serve(Request $request, string $artworkPath, string $size): Response
    {
        // S-http-043 (finding phlix-server-http-061): the auth arm decides the
        // cache scope. The discriminator is the same one rejectUnlessSigned()
        // accepts on — a non-empty userId is the resolved session, and a
        // shared intermediary must not hold session-gated posters for a year
        // without re-reaching the rail gates, so that arm is `private`. A
        // request that reaches the byte-serve with no session carries a
        // verified signed URL, whose minted token is itself the capability an
        // intermediary caches against, so it keeps `public`.
        $userId = $request->userId;
        $cacheControl = $userId !== null && $userId !== ''
            ? 'private, max-age=31536000, immutable'
            : 'public, max-age=31536000, immutable';

        // Compute the validators for conditional caching (SV-2.5 pattern).
        // ETag is the existing "<size>-<mtime>" hex tag (immutable-cache is kept);
        // Last-Modified is derived from the same stat so both stay consistent.
        $stat = stat($artworkPath);
        $mtime = $stat !== false ? (int) $stat['mtime'] : 0;
        $etag = $stat !== false ? sprintf('"%x-%x"', $stat['size'], $stat['mtime']) : '';
        // The format is the HttpDate SSOT (S-server-http-024) — byte-identical
        // to every other Last-Modified carrier in the http group.
        $lastModified = $mtime > 0 ? HttpDate::gmt($mtime) : '';

        $ifNoneMatch = $request->getHeader('if-none-match');
        $ifModifiedSince = $request->getHeader('if-modified-since');
        $etagMatch = $etag !== '' && $ifNoneMatch === $etag;
        $imsTs = is_string($ifModifiedSince) && $ifModifiedSince !== ''
            ? strtotime($ifModifiedSince)
            : false;
        $notModified = ($ifNoneMatch === null || $ifNoneMatch === '')
            && $mtime > 0
            && $imsTs !== false
            && $imsTs >= $mtime;

        if ($etagMatch || $notModified) {
            // 304 carries the validators but NO body (do not attach the file).
            // $etag is provably non-empty on both entry paths: $etagMatch is
            // only true when $etag !== '' (above), and $notModified requires
            // $mtime > 0 — i.e. stat() succeeded — which makes the sprintf tag
            // non-empty. Last-Modified keeps its guard: stat can legitimately
            // return mtime 0 (epoch), yielding the empty tag.
            $notModifiedResponse = (new Response())
                ->status(304)
                ->header('Cache-Control', $cacheControl)
                ->header('ETag', $etag);
            if ($lastModified !== '') {
                $notModifiedResponse->header('Last-Modified', $lastModified);
            }

            return $notModifiedResponse;
        }

        $response = (new Response())
            ->status(200)
            // The title logo (`size=logo`) is a transparency-preserving PNG; the
            // poster variants are JPEG.
            ->header('Content-Type', $size === ArtworkStorage::LOGO_SIZE ? 'image/png' : 'image/jpeg')
            ->header('Cache-Control', $cacheControl);
        if ($etag !== '') {
            $response->header('ETag', $etag);
        }
        if ($lastModified !== '') {
            $response->header('Last-Modified', $lastModified);
        }

        return $response->withFile($artworkPath);
    }
}
