<?php

/**
 * Phlix media server component: Controllers.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Server\Http\Controllers;

use Phlix\Auth\SignedUrl;
use Phlix\Common\Fs\LibraryRootGuard;
use Phlix\Media\Library\ItemRepository;
use Phlix\Media\Library\PhotoLibraryManager;
use Phlix\Media\Metadata\ExifProvider;
use Phlix\Media\Storage\ImageResizer;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\Response;

/**
 * PhotoController handles photo library API endpoints.
 *
 * Provides endpoints for browsing photo albums, viewing individual photos,
 * generating thumbnails, and slideshow functionality.
 *
 * @author Phlix Development Team
 * @version 1.0.0
 * @description REST API for photo library browsing and slideshow
 * @since 0.16.0
 */
class PhotoController
{
    /**
     * S-http-06 (finding phlix-server-http-007): bound for the per-worker
     * thumbnail render memo below. Sized for a photo-grid working set while
     * keeping resident-worker heap flat under library churn (a 2000px JPEG
     * render is at most a few hundred KB; 64 slots keeps the ceiling ~MB-scale).
     */
    private const THUMBNAIL_CACHE_MAX_ENTRIES = 64;

    /**
     * S-http-06 r1: the thumbnail 200 arm ALWAYS carries a JPEG re-encode
     * (generateThumbnail()/ImageResizer::renderFitJpeg emit JPEG bytes for any
     * accepted source type), so the Content-Type is a constant. Declaring the
     * SOURCE file's mime (the removed getimagesize lookup) mislabeled
     * PNG/GIF/WebP sources as image/png etc. over FFD8FF bytes — a wire-shape
     * lie newly observable since the raw-body rewrite dropped text()'s
     * header-overwrite mask. getFull() legitimately keeps the per-source mime:
     * it serves the original bytes, not a render.
     */
    private const THUMBNAIL_CONTENT_TYPE = 'image/jpeg';

    /**
     * Bounded per-worker LRU of on-demand thumbnail renders, keyed by the full
     * identity of the render — (source path, source mtime, source size, w, h,
     * fit) — so a replaced or re-scanned photo changes the key and fresh bytes
     * render fresh; no stale derivation of a changed file can be served.
     *
     * Pattern follows the estate's memo precedents (ViteAssets' (mtime:size)
     * fingerprint parse memo, RatingGate's bounded-memo ceiling); the memo
     * replaces the atomicWriteVariant disk-cache arm of the finding's menu
     * deliberately: a process memo cannot be half-observed by a concurrent
     * reader — the array assignment IS the atomic write — and thumbnails are
     * a cheap deterministic derivation, not a shared expensive artifact.
     * Insertion-ordered: oldest key is the eviction victim, a hit re-inserts
     * at the tail (LRU touch).
     *
     * @var array<string, string> render key => JPEG bytes
     */
    private static array $thumbnailCache = [];

    /**
     * Clears the per-worker thumbnail render memo. Test seam mirroring
     * {@see \Phlix\Server\WebPortal\ViteAssets::resetParsedForTesting()} so a
     * suite never inherits another test's memo entries.
     */
    public static function resetThumbnailCacheForTesting(): void
    {
        self::$thumbnailCache = [];
    }

    /**
     * Constructor for PhotoController.
     *
     * @param ItemRepository $itemRepo Repository for media item access
     * @param PhotoLibraryManager $photoManager Photo library manager
     * @param ExifProvider $exifProvider EXIF metadata provider
     * @param ImageResizer $resizer S456: sole home of the thumbnail GD math
     *     (in-memory {@see ImageResizer::renderFitJpeg()}); defaulted for the
     *     explicit `new PhotoController(...)` call sites and autowiring alike.
     */
    public function __construct(
        private readonly ItemRepository $itemRepo,
        private readonly PhotoLibraryManager $photoManager,
        private readonly ExifProvider $exifProvider,
        private readonly ImageResizer $resizer = new ImageResizer()
    ) {
    }

    /**
     * Lists all photo albums.
     *
     * Albums are grouped by date taken (year-month).
     *
     * GET /photo/albums
     *
     * @param Request $request The HTTP request
     * @return Response JSON response with albums array
     *
     * @since 0.16.0
     */
    public function listAlbums(Request $request): Response
    {
        /** @var string|null */
        $libraryId = $request->query['library_id'] ?? null;

        if ($libraryId === null) {
            return (new Response())->status(400)->json([
                'error' => 'Library ID is required',
            ]);
        }

        $grouped = $this->photoManager->getPhotosGroupedByDate($libraryId);

        $albums = [];
        foreach ($grouped as $dateKey => $photos) {
            $signedPhotos = array_map([$this, 'withSignedPhotoUrls'], array_values($photos));
            $albums[] = [
                'id' => md5($dateKey),
                'date' => $dateKey,
                'photo_count' => count($photos),
                'cover_photo' => $signedPhotos[0] ?? null,
                'photos' => $signedPhotos,
            ];
        }

        // Sort by date descending (most recent first)
        usort($albums, fn($a, $b) => strcmp($b['date'], $a['date']));

        return (new Response())->json([
            'albums' => $albums,
        ]);
    }

    /**
     * Gets a single album by ID.
     *
     * GET /photo/albums/{id}
     *
     * @param Request $request The HTTP request
     * @param array<string, string> $params Route parameters including 'id'
     * @return Response JSON response with album data
     *
     * @since 0.16.0
     */
    public function getAlbum(Request $request, array $params): Response
    {
        $albumId = $params['id'] ?? null;
        /** @var string|null */
        $libraryId = $request->query['library_id'] ?? null;

        if ($albumId === null || $libraryId === null) {
            return (new Response())->status(400)->json([
                'error' => 'Album ID and Library ID are required',
            ]);
        }

        $grouped = $this->photoManager->getPhotosGroupedByDate($libraryId);

        // Find the album by date hash
        $targetDate = null;
        foreach ($grouped as $dateKey => $photos) {
            if (md5($dateKey) === $albumId) {
                $targetDate = $dateKey;
                break;
            }
        }

        if ($targetDate === null) {
            return (new Response())->status(404)->json([
                'error' => 'Album not found',
            ]);
        }

        return (new Response())->json([
            'album' => [
                'id' => $albumId,
                'date' => $targetDate,
                'photo_count' => count($grouped[$targetDate]),
                'photos' => array_map([$this, 'withSignedPhotoUrls'], array_values($grouped[$targetDate])),
            ],
        ]);
    }

    /**
     * Lists all photos with optional filtering.
     *
     * GET /photo/photos
     *
     * Query params:
     *   - library_id: Required - the library to list from
     *   - limit: Maximum number of results (default 100)
     *   - offset: Pagination offset (default 0)
     *
     * @param Request $request The HTTP request
     * @return Response JSON response with photos array
     *
     * @since 0.16.0
     */
    public function listPhotos(Request $request): Response
    {
        /** @var string|null */
        $libraryId = $request->query['library_id'] ?? null;

        if ($libraryId === null) {
            return (new Response())->status(400)->json([
                'error' => 'Library ID is required',
            ]);
        }

        /** @var mixed */
        $limitVal = $request->query['limit'] ?? 100;
        /** @var int */
        $limit = min(1000, max(1, is_numeric($limitVal) ? (int)$limitVal : 100));
        /** @var mixed */
        $offsetVal = $request->query['offset'] ?? 0;
        /** @var int */
        $offset = max(0, is_numeric($offsetVal) ? (int)$offsetVal : 0);

        $items = $this->itemRepo->getByLibrary($libraryId, $limit, $offset);
        $photos = array_filter($items, fn($item) => $item['type'] === 'photo');

        return (new Response())->json([
            'photos' => array_map([$this, 'withSignedPhotoUrls'], array_values($photos)),
            'pagination' => [
                'limit' => $limit,
                'offset' => $offset,
                'count' => count($photos),
            ],
        ]);
    }

    /**
     * Gets a single photo by ID with full EXIF data.
     *
     * GET /photo/photos/{id}
     *
     * @param Request $request The HTTP request
     * @param array<string, string> $params Route parameters including 'id'
     * @return Response JSON response with photo data and EXIF
     *
     * @since 0.16.0
     */
    public function getPhoto(Request $request, array $params): Response
    {
        $photoId = $params['id'] ?? null;

        if ($photoId === null) {
            return (new Response())->status(400)->json([
                'error' => 'Photo ID is required',
            ]);
        }

        $item = $this->itemRepo->findById($photoId);

        if ($item === null || $item['type'] !== 'photo') {
            return (new Response())->status(404)->json([
                'error' => 'Photo not found',
            ]);
        }

        // Get EXIF metadata
        $exif = $this->exifProvider->getPhotoMetadata($photoId);

        // Sign the image byte URLs: an <img> can't attach a Bearer header, so
        // this gated detail endpoint mints the tokens the middleware verifies.
        $signer = SignedUrl::fromEnv();
        $base = '/api/v1/photo/photos/' . $photoId;

        return (new Response())->json([
            'photo' => [
                'id' => $item['id'],
                'name' => $item['name'],
                'path' => $item['path'],
                'metadata' => $exif,
                'exif' => $exif,
                'thumbnail_url' => $signer->mint($base . '/thumbnail'),
                'full_url' => $signer->mint($base . '/full'),
            ],
        ]);
    }

    /**
     * Generates and serves a thumbnail for a photo.
     *
     * GET /photo/photos/{id}/thumbnail?w=300&h=300&fit=cover
     *
     * Query params:
     *   - w: Target width (default 300)
     *   - h: Target height (default 300)
     *   - fit: Fit mode - 'cover' or 'contain' (default 'cover')
     *
     * @param Request $request The HTTP request
     * @param array<string, string> $params Route parameters including 'id'
     * @return Response Image response with thumbnail
     *
     * @since 0.16.0
     */
    public function getThumbnail(Request $request, array $params): Response
    {
        $photoId = $params['id'] ?? null;

        if ($photoId === null) {
            return (new Response())->status(400)->json([
                'error' => 'Photo ID is required',
            ]);
        }

        $item = $this->itemRepo->findById($photoId);

        if ($item === null || $item['type'] !== 'photo') {
            return (new Response())->status(404)->json([
                'error' => 'Photo not found',
            ]);
        }

        /** @var mixed */
        $widthVal = $request->query['w'] ?? 300;
        /** @var int */
        $width = max(1, min(2000, is_numeric($widthVal) ? (int)$widthVal : 300));
        /** @var mixed */
        $heightVal = $request->query['h'] ?? 300;
        /** @var int */
        $height = max(1, min(2000, is_numeric($heightVal) ? (int)$heightVal : 300));
        /** @var mixed */
        $fitVal = $request->query['fit'] ?? 'cover';
        /** @var string */
        $fit = is_string($fitVal) ? $fitVal : 'cover';

        /** @var string */
        $path = $item['path'];

        // Jail the (untrusted) stored path within the configured library roots
        // BEFORE touching the filesystem. realpath()-based containment also
        // implies existence, so a missing OR escaping path yields the same 404
        // (no path disclosure).
        if (!LibraryRootGuard::assertWithinLibraryRoots($path)) {
            return (new Response())->status(404)->json([
                'error' => 'Photo file not found',
            ]);
        }

        // S-http-06 (finding phlix-server-http-007): the same source identity +
        // the same render parameters produce the same JPEG bytes, so repeat
        // hits (grid re-visits, scroll-back, <img> retries) answer from the
        // bounded per-worker memo instead of re-running GD on the event loop.
        // clearstatcache(true) FIRST: on a resident worker PHP's stat cache can
        // be arbitrarily old, and the (mtime,size) half of the key must reflect
        // the file as it is NOW, or a replaced photo would stay invisible to it.
        clearstatcache(true, $path);
        $sourceMtime = @filemtime($path);
        $sourceSize = @filesize($path);
        $cacheKey = $sourceMtime === false || $sourceSize === false
            ? null
            : $path . '|' . $sourceMtime . '|' . $sourceSize . '|'
                . $width . '|' . $height . '|' . $fit;

        if ($cacheKey !== null && array_key_exists($cacheKey, self::$thumbnailCache)) {
            $thumbnail = self::$thumbnailCache[$cacheKey];
            // LRU touch: re-insert at the tail so the eviction victim is the
            // least-recently-SERVED entry, not merely the oldest-written one.
            unset(self::$thumbnailCache[$cacheKey]);
            self::$thumbnailCache[$cacheKey] = $thumbnail;
        } else {
            // Generate thumbnail using GD
            $thumbnail = $this->generateThumbnail($path, $width, $height, $fit);

            if ($thumbnail === null) {
                return (new Response())->status(500)->json([
                    'error' => 'Failed to generate thumbnail',
                ]);
            }

            if ($cacheKey !== null) {
                self::$thumbnailCache[$cacheKey] = $thumbnail;
                if (count(self::$thumbnailCache) > self::THUMBNAIL_CACHE_MAX_ENTRIES) {
                    unset(self::$thumbnailCache[array_key_first(self::$thumbnailCache)]);
                }
            }
        }

        // S-http-06 (finding phlix-server-http-004): raw JPEG bytes through
        // body(), NOT text(base64_encode(...)). The old chain (a) let text()
        // overwrite the just-set image/jpeg with text/plain; charset=utf-8,
        // (b) served base64 TEXT to consumers that bind this URL straight to
        // an <img> src, and (c) left its manual Content-Length (raw strlen)
        // beside the vendor encoder's unconditionally appended one (base64
        // strlen) — two contradictory Content-Length lines, invalid per
        // RFC 9110 §8.6 and a keep-alive framing desync (the class this file
        // already consults for that law is Response::asHeadReply()). With no
        // caller-set Content-Length, the encoder emits exactly one, derived
        // from the raw body. HttpHandler::compressResponse() never touches
        // image/* types, so that length cannot drift post-construction here.
        //
        // S-http-06 r1: no per-source getimagesize() on this shared path.
        // The body above the return is ALWAYS a JPEG render, so the header
        // is the THUMBNAIL_CONTENT_TYPE constant; the old lookup existed only
        // to label the body with the source mime (Finding 2) and made every
        // memo HIT pay an open + header-decode on the source file for a value
        // that cannot change the bytes served (Finding 4). A memo hit now
        // does zero source IO beyond the (mtime,size) stat fingerprint above.
        return (new Response())
            ->header('Content-Type', self::THUMBNAIL_CONTENT_TYPE)
            ->header('Cache-Control', 'public, max-age=86400')
            ->body($thumbnail);
    }

    /**
     * Gets the full-resolution photo image.
     *
     * GET /photo/photos/{id}/full
     *
     * Serves the full-size photo file directly with proper Content-Type.
     * Supports Range requests for seeking.
     *
     * @param Request $request The HTTP request
     * @param array<string, string> $params Route parameters including 'id'
     * @return Response Image response with full photo or error
     *
     * @since 0.16.0
     */
    public function getFull(Request $request, array $params): Response
    {
        $photoId = $params['id'] ?? null;

        if ($photoId === null) {
            return (new Response())->status(400)->json([
                'error' => 'Photo ID is required',
            ]);
        }

        $item = $this->itemRepo->findById($photoId);

        if ($item === null || $item['type'] !== 'photo') {
            return (new Response())->status(404)->json([
                'error' => 'Photo not found',
            ]);
        }

        /** @var string */
        $path = $item['path'];

        // E-17: this arm used to be a bare file_exists() — a poisoned stored
        // path to any real readable file (/etc/passwd shape, red-pinned by
        // testGetFullReturns404WhenPathEscapesLibraryRoots) was served whole.
        // Jail it like getThumbnail(): realpath()-based containment also
        // implies existence, so a missing OR escaping path yields the same
        // 404 (no path disclosure).
        if (!LibraryRootGuard::assertWithinLibraryRoots($path)) {
            return (new Response())->status(404)->json([
                'error' => 'Photo file not found',
            ]);
        }

        $fileSize = filesize($path);
        if ($fileSize === false) {
            return (new Response())->status(500)->json([
                'error' => 'Failed to read photo file',
            ]);
        }

        // Determine MIME type
        $imageInfo = @getimagesize($path);
        $mimeType = $imageInfo !== false ? $imageInfo['mime'] : 'image/jpeg';

        // ETag + Last-Modified for browser caching (SV-2.5).
        $mtime = (int) @filemtime($path);
        $etag = '"' . md5((string) $mtime . (string) $fileSize) . '"';
        $lastModified = gmdate('D, d M Y H:i:s', $mtime) . ' GMT';

        // Honor conditional GET: If-None-Match (ETag) or If-Modified-Since.
        // A 304 takes priority over Range — the client retries the Range on
        // the stale copy it already has, which is the correct HTTP semantics.
        $ifNoneMatch = $request->getHeader('If-None-Match');
        $ifModifiedSince = $request->getHeader('If-Modified-Since');

        if (
            ($ifNoneMatch !== null
            && $ifNoneMatch === $etag)
            || ($ifNoneMatch === null
            && $ifModifiedSince !== null
            && $mtime > 0
            && $ifModifiedSince !== ''
                && strtotime($ifModifiedSince) >= $mtime)
        ) {
            return (new Response())
                ->status(304)
                ->header('ETag', $etag)
                ->header('Last-Modified', $lastModified)
                ->header('Cache-Control', 'private, max-age=86400');
        }

        // Handle Range requests for seeking.
        // Read via getHeader() (case-insensitive) rather than the raw
        // $request->headers['Range'] array access: parseHeaders() stores
        // header keys upper-cased (e.g. "RANGE"), so a mixed-case lookup
        // never matched and range requests silently fell through to 200.
        $rangeHeader = $request->getHeader('Range');
        $start = 0;
        $end = $fileSize - 1;

        if ($rangeHeader !== null) {
            // Parse Range header (e.g., "bytes=1024-2048")
            if (preg_match('/bytes=(\d+)-(\d*)/', $rangeHeader, $matches)) {
                $start = (int) $matches[1];
                $end = $matches[2] !== '' ? (int) $matches[2] : $fileSize - 1;

                if ($start > $end || $start >= $fileSize) {
                    return (new Response())
                        ->status(416)
                        ->header('Content-Range', "bytes */{$fileSize}")
                        ->json(['error' => 'Range not satisfiable']);
                }
            }
        }

        $length = $end - $start + 1;
        if ($length < 1) {
            return (new Response())->status(416)->json(['error' => 'Invalid range length']);
        }

        // withFile() streams the file via the Workerman event loop without
        // buffering the whole file in memory. finalizeFileHeaders() derives
        // Content-Length / Content-Range / Accept-Ranges and forces 206 for a
        // byte window.
        //
        // For a full non-range GET pass NO window (offset 0, length 0): handing an
        // explicit length trips Workerman's `if ($offset || $length)` branch, which
        // would force a 206 + Content-Range onto a request that never sent a Range
        // (an RFC 7233 violation). length 0 keeps the correct 200.
        $isPartial = $rangeHeader !== null;
        return (new Response())
            ->status($isPartial ? 206 : 200)
            ->header('Content-Type', $mimeType)
            ->header('Accept-Ranges', 'bytes')
            ->header('ETag', $etag)
            ->header('Last-Modified', $lastModified)
            ->withFile($path, $start, $isPartial ? $length : 0);
    }

    /**
     * Gets photos for slideshow presentation.
     *
     * GET /photo/slideshow?album_id=xxx&interval=5
     *
     * Query params:
     *   - album_id: Album ID to slideshow (optional, shows all if not provided)
     *   - library_id: Required - the library
     *   - interval: Seconds between slides (default 5)
     *
     * Returns array of {id, url, thumbnail_url, caption} for JS rotation.
     *
     * @param Request $request The HTTP request
     * @return Response JSON response with slideshow data
     *
     * @since 0.16.0
     */
    public function slideshow(Request $request): Response
    {
        /** @var string|null */
        $libraryId = $request->query['library_id'] ?? null;
        /** @var string|null */
        $albumId = $request->query['album_id'] ?? null;
        /** @var mixed */
        $intervalVal = $request->query['interval'] ?? 5;
        /** @var int */
        $interval = max(1, min(300, is_numeric($intervalVal) ? (int)$intervalVal : 5));

        if ($libraryId === null) {
            return (new Response())->status(400)->json([
                'error' => 'Library ID is required',
            ]);
        }

        $photos = [];

        if ($albumId !== null) {
            // Get specific album
            $grouped = $this->photoManager->getPhotosGroupedByDate($libraryId);
            foreach ($grouped as $dateKey => $groupPhotos) {
                if (md5($dateKey) === $albumId) {
                    $photos = $groupPhotos;
                    break;
                }
            }
        } else {
            // Get all photos (use getByType instead of loading all items + filtering)
            $photos = $this->itemRepo->getByType($libraryId, 'photo', 10000, 0);
        }

        $slideshow = array_map(function (array $photo) use ($interval): array {
            /** @var array<string, mixed> */
            $exif = $photo['metadata'] ?? [];
            /** @var string */
            // Parentheses removed: `??` chains right-associatively, so this is the
            // same expression, but `(expr) ?? ''` made the left operand a
            // parenthesised expression rather than an array element, which isset()
            // semantics do not allow.
            $caption = $exif['camera_model'] ?? $photo['name'] ?? '';

            if (isset($exif['date_taken_unix']) && is_numeric($exif['date_taken_unix'])) {
                /** @var int */
                $timestamp = (int)$exif['date_taken_unix'];
                $caption .= ' - ' . date('Y-m-d H:i', $timestamp);
            }

            /** @var string */
            $photoId = $photo['id'];

            // Signed, correctly-prefixed (/api/v1) image URLs the slideshow's
            // <img> can load without a Bearer header.
            $signer = SignedUrl::fromEnv();
            $base = '/api/v1/photo/photos/' . $photoId;

            return [
                'id' => $photoId,
                'url' => $signer->mint($base . '/full'),
                'thumbnail_url' => $signer->mint($base . '/thumbnail?w=400&h=400&fit=cover'),
                'caption' => $caption,
                'interval' => $interval,
            ];
        }, $photos);

        return (new Response())->json([
            'slideshow' => $slideshow,
            'interval' => $interval,
        ]);
    }

    /**
     * Adds short-lived signed `thumbnail_url`/`full_url` fields to a photo row.
     *
     * The thumbnail/full image routes can't carry a Bearer header from an
     * `<img>`, so the gated listing/detail endpoints mint the tokens the
     * {@see \Phlix\Server\Http\Middleware\SignedUrlMiddleware} verifies. Rows
     * without a usable id are returned unchanged.
     *
     * @param array<string, mixed> $photo The raw photo row.
     *
     * @return array<string, mixed> The photo row with signed-URL fields added.
     */
    private function withSignedPhotoUrls(array $photo): array
    {
        $idRaw = $photo['id'] ?? null;
        $id = is_scalar($idRaw) ? (string) $idRaw : '';
        if ($id === '') {
            return $photo;
        }

        $signer = SignedUrl::fromEnv();
        $base = '/api/v1/photo/photos/' . $id;
        $photo['thumbnail_url'] = $signer->mint($base . '/thumbnail');
        $photo['full_url'] = $signer->mint($base . '/full');

        return $photo;
    }

    /**
     * Generates a thumbnail image.
     *
     * S456: the GD cover/contain arithmetic moved VERBATIM to
     * {@see ImageResizer::renderFitJpeg()} (the estate's single resize home).
     * This wrapper keeps the route layer's exact contract: an unsupported image
     * type — one whose decode the old match()'s `default => imagecreatefromjpeg()`
     * arm always failed on anyway — and every pipeline failure still collapse to
     * a null return (the caller answers 500); an empty-but-present JPEG capture
     * is still returned verbatim, exactly like the old `$data !== false` test.
     *
     * @param string $path Original image path
     * @param int $width Target width (1-2000)
     * @param int $height Target height (1-2000)
     * @param string $fit Fit mode ('cover' or 'contain')
     * @return string|null JPEG thumbnail bytes or null on failure
     *
     * @since 0.16.0
     */
    private function generateThumbnail(string $path, int $width, int $height, string $fit): ?string
    {
        /** @var array{0: int, 1: int, 2: int}|false */
        $imageInfo = @getimagesize($path);
        if ($imageInfo === false) {
            return null;
        }

        /** @var int */
        $sourceType = $imageInfo[2];
        if (!array_key_exists($sourceType, ImageResizer::ACCEPTED_TYPES)) {
            // The old `default => imagecreatefromjpeg($path)` arm could never
            // decode a non-JPEG-bytes file of an unhandled type; collapsing it
            // to null here is observably identical (both yield the 500 path).
            return null;
        }

        /** @var array{bytes: string|null, reason: string|null} $rendered */
        $rendered = $this->resizer->renderFitJpeg($path, $width, $height, $fit);

        return $rendered['bytes'];
    }
}
