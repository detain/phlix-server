<?php

/**
 * Phlix media server component: Storage.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Media\Storage;

use Phlix\Auth\SignedUrl;
use Phlix\Common\Http\EventLoopTls;
use Phlix\Common\Net\ProviderUrlAllowlist;
use Phlix\Common\Runtime\WorkerContext;
use Psr\Http\Message\ResponseInterface;
use Workerman\Http\Client;

/**
 * Downloads, resizes, and serves TMDB poster images locally.
 *
 * Posters are stored in {@see self::STORAGE_DIR} under subdirectories named
 * by media item UUID. Each subdirectory contains multiple size variants:
 * w185, w342, w500, and original (full-size). This enables responsive images
 * via srcset without requiring clients to fetch from TMDB directly.
 *
 * This solves two problems:
 * 1. LAN/offline installs have no artwork when TMDB is unreachable
 * 2. Clients can serve optimally-sized posters via srcset
 *
 * Security guarantees (enforced through the generic {@see ImageResizer} this
 * class delegates every validation/resize/atomic-write to since S71 — the
 * public poster-cache API below is unchanged):
 * - MIME type is verified via both {@see getimagesize()} and {@see finfo_file()}
 *   so a file cannot bypass the image validator by renaming a PHP script.
 * - Dimension cap of 4096×4096 prevents memory exhaustion from giant images.
 * - All variants are re-encoded as JPEG at 85% quality (stripping EXIF).
 * - Storage directory is validated to prevent path traversal.
 *
 * Signed-URL binding posture (phlix-server-http-050, S-http-035): the mints
 * here — {@see self::url()} and the srcset family — DELIBERATELY produce
 * UNBOUND (pid-less) signed URLs: no profile id is passed to
 * {@see \Phlix\Auth\SignedUrl::mint()}. This is not an oversight of the
 * bound stream-mint pattern (TranscodeController::start() binds its URLs to
 * the gated profile, because the signed URL is the only authorisation for a
 * per-profile-gated content stream). Poster URLs are minted at SCAN/enrich
 * time by {@see \Phlix\Media\Metadata\LibraryMetadataMatcher} and stored
 * verbatim in `media_items.metadata_json` — no requesting profile exists at
 * that moment to bind — and the response-time freshness re-mint
 * {@see \Phlix\Auth\SignedUrl::refreshArtworkUrl()} is a static exit point
 * shared by every member. The serving rails already accept both legacy and
 * bound sigs, so a future bound posture can roll out without breaking
 * outstanding URLs. Full record:
 * `docs/dev/ARTWORK_AVATAR_MINT_BINDING_POSTURE.md`.
 *
 * @package Phlix\Media\Storage
 */
class ArtworkStorage
{
    /** Width variants to generate (matches TMDB's standard sizes). */
    public const WIDTHS = [185, 342, 500, 780];

    /** Original size variant name (same string the generic service stores under). */
    public const ORIGINAL = ImageResizer::ORIGINAL;

    /**
     * Pseudo-size the title-logo cache is served under (`?size=logo`). Distinct
     * from the `w###`/`original` poster variants — the logo is stored as a real
     * PNG (see {@see self::LOGO_FILENAME}) so its alpha channel survives, never
     * routed through the JPEG re-encode pipeline the poster variants use.
     */
    public const LOGO_SIZE = 'logo';

    /** On-disk filename of the cached, transparency-preserving title logo. */
    public const LOGO_FILENAME = 'logo.png';

    /**
     * M3: name of the per-item provenance marker recording the TMDB
     * `poster_path` the cached variants were fetched from. Deliberately NOT
     * matching the `(w###|original).jpg` variant scan, so it can never be
     * mistaken for an artwork variant.
     */
    public const SOURCE_MARKER_FILENAME = 'source.json';

    /** JPEG quality for re-encoded variants (source of truth: the generic service). */
    public const JPEG_QUALITY = ImageResizer::JPEG_QUALITY;

    /** TMDB image CDN base URL. */
    private const TMDB_IMAGE_BASE = 'https://image.tmdb.org/t/p';

    /** Timeout for downloading poster from TMDB (seconds). */
    private const DOWNLOAD_TIMEOUT = 30;

    /** Connect timeout for downloading poster from TMDB (seconds). */
    private const CONNECT_TIMEOUT = 10;

    /**
     * Maximum redirect hops followed on either download path (S73). The
     * blocking path used to hand this to cURL (`CURLOPT_MAXREDIRS = 3`) while
     * the async path used the vendor default of 5 — an enabled, UNGUARDED
     * follow, so a 302 to `169.254.169.254` was fetched today. Now BOTH paths
     * send `FollowLocation: false` / `allow_redirects.max = 0`, and this loop
     * bound applies the two-layer allowlist PER HOP, closing the asymmetry.
     */
    private const MAX_REDIRECT_HOPS = 3;

    /** @var Client|null Async HTTP client instance (lazy initialized). */
    private ?Client $asyncClient = null;

    /**
     * Generic validation/resize/atomic-write service every keyed write runs
     * through (S71). Owned here with {@see self::$storageDir} as its base
     * directory so every item directory is identical to the pre-extraction one.
     */
    private ImageResizer $resizer;

    /**
     * @param string       $storageDir Artwork cache root (normalized with one trailing slash).
     * @param ImageResizer|null $resizer Optional injection for tests; when null a
     *                                service based on exactly {@see self::$storageDir}
     *                                is built. A non-null injection whose base
     *                                directory differs is rejected FAIL-FAST —
     *                                the storage path is a load-bearing invariant.
     */
    public function __construct(
        private string $storageDir = '/var/artwork/',
        ?ImageResizer $resizer = null,
    ) {
        // Normalize path to always have exactly one trailing slash
        $this->storageDir = rtrim($this->storageDir, '/') . '/';

        $resizer ??= new ImageResizer($this->storageDir);
        if ($resizer->baseDir() !== $this->storageDir) {
            throw new \InvalidArgumentException(
                'ImageResizer base directory does not match the artwork storage directory',
            );
        }

        $this->resizer = $resizer;
    }

    /**
     * Download a poster from TMDB and store all size variants locally.
     *
     * M3 freshness: the early-return for an already-cached item is honored
     * only while the cached variants still belong to THE SAME source
     * `poster_path`. A corrected TMDB match persists new metadata but used to
     * keep serving the OLD bytes forever, because the only eviction was
     * `deleteItemArtwork()` on item deletion. The item directory now carries
     * a `source.json` marker (invisible to {@see getStoredVariants()}, whose
     * scan matches only `(w###|original).jpg`) recording the poster path the
     * bytes came from; a different — or missing, pre-M3 — marker means the
     * cache is stale or of unknown provenance and the variants are refetched
     * and overwritten.
     *
     * @param string $itemId      Media item UUID
     * @param string $posterPath  TMDB poster path (e.g., '/abc123.jpg')
     * @return string[]           Array of size names that were stored
     * @throws \InvalidArgumentException if the poster path is invalid
     * @throws \RuntimeException        if download or processing fails
     */
    public function downloadAndStore(string $itemId, string $posterPath): array
    {
        if ($posterPath === '' || $posterPath === '/') {
            throw new \InvalidArgumentException('Poster path cannot be empty');
        }

        // Check if already cached - return early only when the cache covers
        // every variant AND still belongs to this exact source poster (M3).
        $existingVariants = $this->getStoredVariants($itemId);
        if (
            $existingVariants !== []
            && count($existingVariants) >= count(self::WIDTHS) + 1
            && $this->readSourceMarker($itemId) === $posterPath
        ) {
            return $existingVariants;
        }

        // Download original from TMDB
        $originalUrl = $this->buildTmdbUrl($posterPath, self::ORIGINAL);
        $tmpPath = $this->downloadToTemp($originalUrl);

        try {
            // Validate, generate each sized variant, and store the original —
            // all through the generic keyed service (S71). Same order of
            // operations and same return shape as the pre-extraction pipeline.
            $variants = $this->resizer->resizeToWidths($itemId, $tmpPath, self::WIDTHS);
            // M3: record WHICH source these bytes came from, only after the
            // whole pipeline succeeded — a failed refetch never clobbers the
            // last good marker.
            $this->writeSourceMarker($itemId, $posterPath);

            return $variants;
        } finally {
            // Clean up temp file
            if (is_file($tmpPath)) {
                unlink($tmpPath);
            }
        }
    }

    /**
     * Download a title logo from TMDB and cache it locally as a transparency-safe
     * PNG (Phase C hero-overlay art).
     *
     * Unlike {@see downloadAndStore()}, this NEVER routes the image through the
     * JPEG re-encode pipeline (which would flatten the alpha channel at 85%
     * quality). The downloaded bytes are validated as a real PNG (the same
     * {@see ImageResizer::validateImageFile()} dimension-cap + real-MIME guards
     * the poster path uses) and then stored VERBATIM as `logo.png`, so the original
     * transparency is preserved byte-for-byte.
     *
     * A non-PNG source (e.g. an SVG that slipped through, or a JPEG logo) is
     * rejected — the logo cache only ever holds true PNGs. The download uses the
     * SAME async/blocking seam as the poster path ({@see downloadToTemp()}), so it
     * respects the Workerman/Swoole coroutine + EventLoopTls rules.
     *
     * Idempotent: returns the existing cached path without re-downloading when the
     * logo is already stored.
     *
     * @param string $itemId   Media item UUID.
     * @param string $logoPath TMDB logo path (e.g. '/abc123.png').
     * @return string|null     Full path to the stored `logo.png`, or null when the
     *                         source was not a usable PNG (caller keeps the remote URL).
     * @throws \InvalidArgumentException if the logo path is invalid.
     * @throws \RuntimeException        if the download itself fails.
     */
    public function downloadAndStoreLogo(string $itemId, string $logoPath): ?string
    {
        if ($logoPath === '' || $logoPath === '/') {
            throw new \InvalidArgumentException('Logo path cannot be empty');
        }

        // Idempotent — skip the network fetch when already cached. Note: like
        // every read path on this class, logoFilePath() gates on
        // itemDir()/variantPath(), so the whole-directory is_file() check below
        // matches a real stored logo only for the canonical (charset-valid)
        // directory a write could actually have produced.
        $existing = $this->logoFilePath($itemId);
        if ($existing !== null) {
            return $existing;
        }

        $originalUrl = $this->buildTmdbUrl($logoPath, self::ORIGINAL);
        $tmpPath = $this->downloadToTemp($originalUrl);

        try {
            // Full image validation (dimension cap, real MIME, forbidden-mime guard)
            // via the generic keyed service (S71).
            $this->resizer->validateImageFile($tmpPath);

            // The transparency-safe cache only accepts a genuine PNG — a non-PNG
            // (e.g. an SVG rasterization miss, or a JPEG) is rejected so the alpha
            // channel promise holds and the JPEG pipeline is never involved.
            /** @var array{0: int, 1: int, 2: int}|false $imageInfo */
            $imageInfo = @getimagesize($tmpPath);
            if ($imageInfo === false || $imageInfo[2] !== IMAGETYPE_PNG) {
                return null;
            }

            // No directory is created for a rejected non-PNG source — the
            // pre-extraction pipeline reached directory creation only after
            // the PNG gate. storeLogoPng() → ImageResizer::storeBytes() creates
            // the directory itself via the same call.
            return $this->storeLogoPng($itemId, $tmpPath);
        } finally {
            if (is_file($tmpPath)) {
                unlink($tmpPath);
            }
        }
    }

    /**
     * Store a validated PNG as the item's `logo.png`, VERBATIM (no re-encode).
     *
     * Writing the original bytes preserves the alpha channel exactly. The generic
     * keyed store ({@see ImageResizer::storeBytes()}) is reused, which itself
     * routes through the atomic temp-then-rename writer so a concurrent reader
     * never observes a truncated file.
     *
     * @param string $itemId  Media item UUID.
     * @param string $tmpPath Path to the validated PNG temp file.
     * @return string|null    Full path to the stored logo, or null on I/O failure.
     */
    private function storeLogoPng(string $itemId, string $tmpPath): ?string
    {
        $bytes = file_get_contents($tmpPath);
        if ($bytes === false || $bytes === '') {
            return null;
        }

        return $this->resizer->storeBytes($itemId, self::LOGO_FILENAME, $bytes);
    }

    /**
     * Full path to the cached title logo for an item, or null when not cached.
     *
     * @param string $itemId Media item UUID.
     */
    public function logoFilePath(string $itemId): ?string
    {
        $path = $this->itemDir($itemId) . self::LOGO_FILENAME;
        return is_file($path) ? $path : null;
    }

    /**
     * Get the path to a specific variant for an item.
     *
     * @param string $itemId Media item UUID
     * @param string $size   Size variant (e.g., 'w185', 'w342', 'w500', 'w780', 'original', 'logo')
     * @return string|null  Full path to the variant or null if not found
     */
    public function variantPath(string $itemId, string $size): ?string
    {
        // The title logo lives in its own PNG file (transparency-safe), NOT the
        // JPEG variant naming scheme.
        if ($size === self::LOGO_SIZE) {
            return $this->logoFilePath($itemId);
        }

        $path = $this->itemDir($itemId) . $size . '.jpg';
        return is_file($path) ? $path : null;
    }

    /**
     * Resolve a variant path, RESIZING-THEN-CACHING from the stored original on a
     * miss (S73 — the lazy arm; the pre-generation pass in
     * {@see downloadAndStore()} stays the normal producer).
     *
     * The serve path may only ever do LOCAL work: resize the already-stored
     * `original.jpg` to exactly ONE requested width and atomically cache it. It
     * never downloads — SsrfGuard's own contract bans per-request DNS on hot
     * paths, and a serve-time fetch would turn every client into an open proxy.
     * When the original itself is missing, or the source proves unresizable,
     * this returns null and the caller answers with the standard flat 404 JSON,
     * exactly the pre-S73 miss behavior.
     *
     * Width discipline (the 400-before-lookup landmine): only sizes in
     * {@see self::WIDTHS} are ever produced here, so no serve path can grow the
     * cache beyond the pre-pinned ladder. Today's ladder tops out at 780px, so
     * WIDTHS needs no widening and {@see \Phlix\Server\Http\FastPath\PreRouterFastPaths::isValidArtworkSize()}
     * keeps rejecting everything else with 400 BEFORE this method is consulted.
     *
     * @param string $itemId Media item key (flat, e.g. a poster UUID or S72's 'people-{tmdbPersonId}').
     * @param string $size   Variant name already validated by the caller (e.g. 'w500').
     * @return string|null   Path to the (possibly just-written) variant, or null on miss.
     */
    public function ensureVariant(string $itemId, string $size): ?string
    {
        $existing = $this->variantPath($itemId, $size);
        if ($existing !== null) {
            return $existing;
        }

        // 'logo' is a stored PNG (never JPEG-derived) and 'original' IS the
        // source — neither can be lazily produced from anything else.
        if ($size === self::LOGO_SIZE || $size === self::ORIGINAL) {
            return null;
        }

        if (preg_match('/^w(\d+)$/', $size, $m) !== 1) {
            return null;
        }

        /** @var int $width */
        $width = (int) $m[1];
        if (!in_array($width, self::WIDTHS, true)) {
            return null;
        }

        $original = $this->variantPath($itemId, self::ORIGINAL);
        if ($original === null) {
            return null;
        }

        try {
            return $this->resizer->resizeOneWidth($itemId, $original, $width);
        } catch (\InvalidArgumentException | \RuntimeException) {
            // Corrupt source or unwritable cache — a miss is a miss; the next
            // metadata rescan's downloadAndStore() re-validates and self-heals.
            return null;
        }
    }

    /**
     * Read the M3 provenance marker for an item.
     *
     * @return string|null The poster path the cached bytes came from, or null
     *                     when no (usable) marker exists — absent, unreadable,
     *                     corrupt, or pre-M3 cache.
     */
    private function readSourceMarker(string $itemId): ?string
    {
        $file = $this->sourceMarkerPath($itemId);
        if (!is_file($file)) {
            return null;
        }

        $raw = @file_get_contents($file);
        if (!is_string($raw)) {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return null;
        }

        $posterPath = $decoded['poster_path'] ?? null;

        return is_string($posterPath) ? $posterPath : null;
    }

    /**
     * Write the M3 provenance marker atomically (temp-then-rename, mirroring
     * {@see atomicWriteVariant()}'s same-directory guarantee).
     *
     * @throws \RuntimeException when the marker cannot be persisted.
     */
    private function writeSourceMarker(string $itemId, string $posterPath): void
    {
        $file = $this->sourceMarkerPath($itemId);
        $temp = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';

        $payload = json_encode(['poster_path' => $posterPath]);
        if ($payload === false || @file_put_contents($temp, $payload) === false) {
            if (is_file($temp)) {
                @unlink($temp);
            }
            throw new \RuntimeException('Failed to persist artwork source marker for item ' . $itemId);
        }

        if (!@rename($temp, $file)) {
            @unlink($temp);
            throw new \RuntimeException('Failed to persist artwork source marker for item ' . $itemId);
        }
    }

    /**
     * Absolute path of an item's provenance marker (id validated via itemDir()).
     */
    private function sourceMarkerPath(string $itemId): string
    {
        return $this->itemDir($itemId) . self::SOURCE_MARKER_FILENAME;
    }

    /**
     * Get all stored variant sizes for an item.
     *
     * @param string $itemId Media item UUID
     * @return string[]      Array of size names that are stored
     */
    public function getStoredVariants(string $itemId): array
    {
        $itemDir = $this->itemDir($itemId);
        if (!is_dir($itemDir)) {
            return [];
        }

        $variants = [];
        $files = scandir($itemDir);
        if ($files === false) {
            return [];
        }

        foreach ($files as $file) {
            if ($file === '.' || $file === '..') {
                continue;
            }
            if (preg_match('/^(w\d+|original)\.jpg$/i', $file)) {
                $variants[] = pathinfo($file, PATHINFO_FILENAME);
            }
        }

        return $variants;
    }

    /**
     * Check if artwork is cached for an item.
     *
     * @param string $itemId Media item UUID
     * @return bool True if at least one variant exists
     */
    public function hasArtwork(string $itemId): bool
    {
        return $this->getStoredVariants($itemId) !== [];
    }

    /**
     * Delete all artwork variants for an item.
     *
     * @param string $itemId Media item UUID
     */
    public function delete(string $itemId): void
    {
        $this->deleteItemArtwork($itemId);
    }

    /**
     * Delete the entire locally-cached artwork directory for a media item.
     *
     * Removes every file the item's artwork directory holds — the JPEG size
     * variants (`w185`/`w342`/…/`original.jpg`) AND the transparency-safe
     * `logo.png` — and then the (now-empty) directory itself, freeing disk. The
     * next metadata match re-downloads whatever it needs.
     *
     * Path safety: the directory is resolved through {@see self::itemDir()}, which
     * strips any character outside `[a-zA-Z0-9\-]` and REJECTS an id that does not
     * survive that sanitisation unchanged (throwing
     * {@see \InvalidArgumentException}). A traversal sequence such as
     * `../../etc` therefore never resolves to a path outside the artwork root —
     * it is refused before any filesystem call. This is the SAME sanitised path
     * logic every other read/write on this class uses.
     *
     * Idempotent: a missing directory is a no-op. Touches ONLY the artwork cache
     * — never the item's DB row, its metadata text, or any user data.
     *
     * @param string $itemId Media item UUID.
     */
    public function deleteItemArtwork(string $itemId): void
    {
        $itemDir = $this->itemDir($itemId);
        if (!is_dir($itemDir)) {
            return;
        }

        $files = scandir($itemDir);
        if ($files === false) {
            return;
        }

        foreach ($files as $file) {
            if ($file === '.' || $file === '..') {
                continue;
            }
            $filePath = $itemDir . $file;
            if (is_file($filePath)) {
                unlink($filePath);
            }
        }

        rmdir($itemDir);
    }

    /**
     * Build a signed URL for an artwork variant.
     *
     * @param string      $itemId Media item UUID
     * @param string      $size   Size variant (e.g., 'w185', 'original')
     * @param string|null $path   Override path for URL signing
     * @return string|null        Signed URL or null if variant not found
     */
    public function url(string $itemId, string $size, ?string $path = null): ?string
    {
        if ($path === null && $this->variantPath($itemId, $size) === null) {
            return null;
        }

        $signer = SignedUrl::fromEnv();
        $resourcePath = '/api/v1/artwork/' . $itemId . '?size=' . $size;

        return $signer->mint($resourcePath);
    }

    /**
     * Build the local relative URL path for an artwork variant.
     *
     * Unlike {@see url()}, this returns the unsigned path that will be signed
     * by the controller for signed URL support.
     *
     * @param string $itemId Media item UUID
     * @param string $size   Size variant
     * @return string|null    Relative URL path or null if not found
     */
    public function relativePath(string $itemId, string $size): ?string
    {
        if ($this->variantPath($itemId, $size) === null) {
            return null;
        }

        return '/api/v1/artwork/' . $itemId . '?size=' . $size;
    }

    /**
     * Build a srcset string for responsive images.
     *
     * @param string $itemId Media item UUID
     * @return string|null   srcset string or null if no variants exist
     */
    public function srcset(string $itemId): ?string
    {
        $variants = $this->getStoredVariants($itemId);
        if ($variants === []) {
            return null;
        }

        $candidates = [];
        foreach ($variants as $size) {
            $path = $this->relativePath($itemId, $size);
            if ($path === null) {
                continue;
            }
            // Extract width from size string (e.g., 'w185' -> 185).
            $width = (int) preg_replace('/[^0-9]/', '', $size);
            // The 'original' variant has no digits, so this evaluates to 0.
            // A `0w` width descriptor is a parse error per the HTML srcset spec —
            // conformant browsers DROP that candidate — so skip it here rather
            // than emit an invalid `…?size=original 0w` entry. 'original' remains
            // separately reachable via relativePath()/url() and the signed
            // poster_url; it just carries no meaningful `w`-descriptor width.
            if ($width < 1) {
                continue;
            }
            $candidates[] = $path . ' ' . $width . 'w';
        }

        return implode(', ', $candidates);
    }

    /**
     * Build a TMDB image URL for a given poster path and size.
     *
     * S-LIB-22 defense-in-depth: the fetch gate
     * {@see ProviderUrlAllowlist::assertFetchable()} pins the scheme, host and
     * size segment but admits any non-whitespace tail as the path, so a
     * poisoned metadata value could previously ride a VALID allowlisted URL
     * out with traversal segments (`../`), query strings (`a?x`) or fragments
     * (`a#y`) baked into the path. Here the provider path is refused at build
     * time instead: dot sequences are rejected wholesale and every remaining
     * character must come from TMDB's actual path vocabulary
     * ([A-Za-z0-9/._-]). A refused value throws \InvalidArgumentException —
     * the same typed refusal the callers in LibraryMetadataMatcher already
     * log-and-skip on — before a temp file, DNS lookup or socket exists.
     *
     * @throws \InvalidArgumentException when the path carries dot segments or
     *                                   characters outside the provider vocabulary.
     */
    private function buildTmdbUrl(string $posterPath, string $size): string
    {
        // Remove leading slash if present
        $cleanPath = ltrim($posterPath, '/');

        if (
            $cleanPath === ''
            || str_contains($cleanPath, '..')
            || preg_match('~[^A-Za-z0-9/._-]~', $cleanPath) === 1
        ) {
            throw new \InvalidArgumentException(
                'Artwork provider path refused: dot segments or characters outside [A-Za-z0-9/._-].',
            );
        }

        return self::TMDB_IMAGE_BASE . '/' . $size . '/' . $cleanPath;
    }

    /**
     * Download a file from URL to a temp location.
     *
     * S73 — TWO-LAYER SSRF GATE, FIRST ACT, BEFORE ANY I/O:
     * {@see ProviderUrlAllowlist::assertFetchable()} runs before the temp file
     * is even created, so a non-allowlisted host produces zero filesystem
     * writes, zero DNS lookups, zero sockets. Every redirect hop the two
     * download paths follow re-enters the same gate (see
     * {@see downloadToTempBlocking()} / {@see downloadToTempAsync()}), because
     * a guard only on the initial URL is bypassed by one 302.
     *
     * SV-3.4: this class is reachable from an interactive HTTP handler
     * (`MediaMatchController::apply()` → `LibraryMetadataMatcher::applyMatch()`
     * → … → `downloadAndStore()`), so the network fetch must never block the
     * resident Workerman worker. When running inside a Workerman worker AND a
     * live Swoole coroutine (and the URL is not a Swoole-event-loop-TLS-stall
     * case) we use the non-blocking {@see Client} + coroutine-Channel
     * cooperative wait — the same pattern as {@see \Phlix\Media\Metadata\MetadataHttpClient}.
     * Otherwise (CLI scans, PHPUnit, or the https-under-Swoole TLS stall) we
     * fall back to blocking cURL, which is deliberately excluded from the
     * curated coroutine hook mask so it runs as a plain blocking call.
     *
     * The decision is delegated to {@see shouldUseBlockingDownload()} via the
     * shared {@see WorkerContext} helper (introduced by SV-0.3/SV-0.4) so we do
     * not hand-roll a fresh context check.
     *
     * Public so the S73 AC test can drive the gate directly with a hostile URL
     * and prove nothing was fetched; the in-package callers are the two
     * download entry points ({@see downloadAndStore()} /
     * {@see downloadAndStoreLogo()}).
     *
     * @param string $url Full URL to download
     * @return string     Path to temp file
     * @throws \InvalidArgumentException if the URL fails the allowlist or SsrfGuard
     * @throws \RuntimeException        if download fails
     */
    public function downloadToTemp(string $url): string
    {
        ProviderUrlAllowlist::assertFetchable($url);

        $tmpFile = tempnam(sys_get_temp_dir(), 'artwork_');
        if ($tmpFile === false) {
            throw new \RuntimeException('Failed to create temp file for artwork download');
        }

        // Fail fast (S73): the two download paths feed this value straight into
        // CURLOPT_URL / the async client, where an empty URL is a silent misfire.
        // An `assert()` would vanish under production ini and leave the non-empty
        // type unfounded for static analysis; a real guard holds in both worlds.
        if ($url === '') {
            throw new \InvalidArgumentException('Artwork fetch refused: URL is empty.');
        }

        if ($this->shouldUseBlockingDownload($url)) {
            return $this->downloadToTempBlocking($url, $tmpFile);
        }

        return $this->downloadToTempAsync($url, $tmpFile);
    }

    /**
     * Decide whether the blocking cURL download path must be used.
     *
     * Blocking is required when there is no running Workerman event loop
     * (CLI/scan/PHPUnit), when we are not inside a live Swoole coroutine (a
     * `Swoole\Coroutine\Channel` may only be used there — see
     * {@see WorkerContext::inCoroutine()}), or when the URL is an https request
     * that would stall under the Swoole event loop's TLS reads
     * ({@see EventLoopTls::requiresBlockingCurl()}).
     *
     * Protected so a unit test can force the async path without a live worker.
     *
     * @param string $url Absolute request URL.
     */
    protected function shouldUseBlockingDownload(string $url): bool
    {
        return !WorkerContext::isEventLoopRunning()
            || !WorkerContext::inCoroutine()
            || EventLoopTls::requiresBlockingCurl($url);
    }

    /**
     * Lazily construct the non-blocking Workerman HTTP client.
     *
     * Protected so a unit test can substitute a fake client that resolves the
     * success/error callbacks synchronously (no network).
     */
    protected function getAsyncClient(): Client
    {
        if ($this->asyncClient === null) {
            $this->asyncClient = new Client([
                'timeout' => self::DOWNLOAD_TIMEOUT,
                'connect_timeout' => self::CONNECT_TIMEOUT,
            ]);
        }

        return $this->asyncClient;
    }

    /**
     * Download via the non-blocking async client, waiting cooperatively on a
     * Swoole coroutine Channel (yields to the event loop, never busy-spins).
     *
     * S73 redirect discipline: `allow_redirects.max = 0` is MANDATORY, not an
     * optimisation. The vendored workerman/http-client follows 3xx by DEFAULT
     * (its `Request::$maxRedirects` starts at 5), so without this option a
     * hostile-stored `Location` would be fetched inside the vendor, entirely
     * outside this class's per-hop guard — and the fake client in tests would
     * not even see the intermediate hop. With `max = 0` the 3xx is delivered to
     * the success callback untouched, and {@see followableLocation()} decides
     * whether the NEXT guarded request happens.
     *
     * @param non-empty-string $url     Full URL to download (already allowlist-gated by the caller).
     * @param string           $tmpFile Pre-created temp file to write the body into.
     * @return string          Path to the temp file on success.
     * @throws \InvalidArgumentException when a redirect hop targets a non-allowlisted
     *                                   or non-public URL (the temp file is removed).
     * @throws \RuntimeException on timeout, transport error, non-200, or write failure.
     */
    private function downloadToTempAsync(string $url, string $tmpFile): string
    {
        $current = $url;

        // 1 initial request + MAX_REDIRECT_HOPS follow-ups (S73: the hop budget
        // the old CURLOPT_MAXREDIRS / vendor default spent UNGUARDED is now
        // spent here, per-hop, through the two-layer gate).
        for ($hop = 0; $hop <= self::MAX_REDIRECT_HOPS; $hop++) {
            $response = $this->requestOnceAsync($current);

            if ($response->getStatusCode() === 200) {
                $body = (string) $response->getBody();
                if ($body === '' || file_put_contents($tmpFile, $body) === false) {
                    $this->cleanupTemp($tmpFile);
                    throw new \RuntimeException('Failed to write downloaded artwork to temp file');
                }

                return $tmpFile;
            }

            try {
                $current = $this->followableLocation($response, $current, $hop);
            } catch (\Throwable $failure) {
                $this->cleanupTemp($tmpFile);
                throw $failure;
            }
        }

        // Fail-fast safety net: every non-200 inside the loop either returns or
        // throws, so this is unreachable today — but the compiler (and the next
        // reader) must not have to prove that to trust the contract.
        throw new \RuntimeException('Failed to download artwork from TMDB: redirect loop exited without a result');
    }

    /**
     * One guarded async exchange: fire the request, park on the Channel until a
     * callback pushes or the download timeout fires.
     *
     * @param non-empty-string $url Absolute URL to request (guard already applied).
     * @throws \RuntimeException on transport error or timeout.
     */
    private function requestOnceAsync(string $url): ResponseInterface
    {
        $channel = new \Swoole\Coroutine\Channel(1);

        /** @var array{response: ResponseInterface|null, error: \Throwable|null} $state */
        $state = [
            'response' => null,
            'error' => null,
        ];

        $this->getAsyncClient()->request($url, [
            'method' => 'GET',
            // S73: never let the vendor follow a hop this class has not gated.
            'allow_redirects' => ['max' => 0],
            'success' => function (ResponseInterface $response) use (&$state, $channel): void {
                $state['response'] = $response;
                $channel->push(true);
            },
            'error' => function (\Throwable $error) use (&$state, $channel): void {
                $state['error'] = $error;
                $channel->push(true);
            },
        ]);

        // Yield to the event loop until a callback pushes or the timeout fires.
        // A false return here is a timeout: state stays empty and we fail below.
        $channel->pop((float) self::DOWNLOAD_TIMEOUT);

        $response = $state['response'];

        if ($state['error'] !== null || !$response instanceof ResponseInterface) {
            throw new \RuntimeException(sprintf(
                'Failed to download artwork from TMDB (async): %s',
                $state['error'] instanceof \Throwable ? $state['error']->getMessage() : 'timeout',
            ));
        }

        return $response;
    }

    /**
     * Interpret a non-200 download response: either it is a redirect hop this
     * many-request may continue to, or it is a terminal failure.
     *
     * Every candidate hop re-enters the FULL two-layer gate
     * ({@see ProviderUrlAllowlist::resolveRedirect()} +
     * {@see ProviderUrlAllowlist::assertFetchable()}) BEFORE the next request is
     * issued — hostname AND resolved-IP — so neither a `Location: http://169.254.169.254/`
     * nor a scheme trick (`file:`, userinfo spoof) survives one hop.
     *
     * @throws \RuntimeException   on non-3xx, missing Location, or hop-budget exhaustion
     *                             (same message shapes the pre-S73 code produced).
     * @throws \InvalidArgumentException when the hop target is refused by the gate.
     *
     * @return non-empty-string The absolute, gate-passing URL for the next hop.
     */
    private function followableLocation(ResponseInterface $response, string $from, int $hop): string
    {
        $httpCode = $response->getStatusCode();
        $location = trim($response->getHeaderLine('Location'));

        if ($hop >= self::MAX_REDIRECT_HOPS || $httpCode < 300 || $httpCode >= 400 || $location === '') {
            throw new \RuntimeException(sprintf(
                'Failed to download artwork from TMDB: HTTP %d - %s',
                $httpCode,
                'async request',
            ));
        }

        return $this->guardedNextHop($from, $location);
    }

    /**
     * Blocking cURL download into the pre-created temp file. Used in CLI/scan/
     * test contexts and for the https-under-Swoole TLS-stall case. cURL is
     * excluded from the coroutine hook mask, so this is a plain blocking call.
     *
     * S73 redirect discipline: `CURLOPT_FOLLOWLOCATION` is deliberately FALSE
     * here. The pre-S73 code combined it with `CURLOPT_MAXREDIRS = 3`, i.e.
     * cURL followed up to three UNVERIFIED `Location` headers itself — the
     * enabled, unguarded follow the plan audit flagged. The loop below replays
     * that same 3-hop budget explicitly, re-entering the full two-layer gate
     * before every hop request.
     *
     * @param non-empty-string $url     Full URL to download (already allowlist-gated by the caller).
     * @param string           $tmpFile Pre-created temp file to write the body into.
     * @return string          Path to the temp file on success.
     * @throws \InvalidArgumentException when a redirect hop targets a non-allowlisted
     *                                   or non-public URL (the temp file is removed).
     * @throws \RuntimeException on init/open/transport error, hop-budget exhaustion, or non-200.
     */
    private function downloadToTempBlocking(string $url, string $tmpFile): string
    {
        $current = $url;

        // 1 initial request + MAX_REDIRECT_HOPS follow-ups (S73: the hop budget
        // the old unguarded CURLOPT_MAXREDIRS spent is now spent here, per-hop,
        // through the two-layer gate).
        for ($hop = 0; $hop <= self::MAX_REDIRECT_HOPS; $hop++) {
            /** @var array{code: int, location: string} $result */
            $result = $this->fetchOnceBlocking($current, $tmpFile);
            $httpCode = $result['code'];

            if ($httpCode === 200) {
                return $tmpFile;
            }

            if ($hop >= self::MAX_REDIRECT_HOPS || $httpCode < 300 || $httpCode >= 400 || $result['location'] === '') {
                $this->cleanupTemp($tmpFile);
                throw new \RuntimeException(
                    sprintf('Failed to download artwork from TMDB: HTTP %d - %s', $httpCode, 'Unknown error'),
                );
            }

            try {
                $current = $this->guardedNextHop($current, $result['location']);
            } catch (\Throwable $failure) {
                $this->cleanupTemp($tmpFile);
                throw $failure;
            }
        }

        // Fail-fast safety net: every non-200 inside the loop either returns or
        // throws, so this is unreachable today — but the compiler (and the next
        // reader) must not have to prove that to trust the contract.
        throw new \RuntimeException('Failed to download artwork from TMDB: redirect loop exited without a result');
    }

    /**
     * Parse-and-gate one redirect hop: absolutise the `Location` against the URL
     * that produced it, then run the FULL two-layer allowlist + SsrfGuard check
     * on the result. The caller only ever issues the next request with the URL
     * this returns, so no hop — initial or followed — bypasses the gate.
     *
     * Shared by both download paths; async passes its PSR-7 header value here
     * after the same status triage.
     *
     * @throws \InvalidArgumentException when the hop target is refused.
     *
     * @return non-empty-string The absolute, gate-passing URL to fetch next.
     */
    private function guardedNextHop(string $from, string $location): string
    {
        $next = ProviderUrlAllowlist::resolveRedirect($from, trim($location));
        if ($next === null || $next === '') {
            throw new \InvalidArgumentException(
                'Artwork redirect refused: target is not an http(s) URL.',
            );
        }

        ProviderUrlAllowlist::assertFetchable($next);

        return $next;
    }

    /**
     * One blocking cURL exchange: GET `$url`, stream the body into `$tmpFile`,
     * capture the (single) `Location` header, return status + location.
     *
     * Transport-level failures keep the historical message shape. Protected so
     * the SSRF hop tests can script redirect chains without a network — the
     * recorded fetch list plus the thrown refusal is the AC evidence that an
     * unallowlisted hop is rejected BEFORE the socket.
     *
     * @param non-empty-string $url     Absolute URL already through the gate.
     * @param string           $tmpFile Pre-created temp file to write the body into.
     * @return array{code: int, location: string} HTTP status and the last
     *                                            `Location` header value ('' when absent).
     * @throws \RuntimeException on init/open/transport error.
     */
    protected function fetchOnceBlocking(string $url, string $tmpFile): array
    {
        // Use cURL for reliable download with timeout
        $ch = curl_init();
        if ($ch === false) {
            throw new \RuntimeException('Failed to initialize cURL');
        }

        $fp = fopen($tmpFile, 'wb');
        if ($fp === false) {
            // PHP 8.5 wave: CurlHandle objects release on destruct since 8.0;
            // curl_close() is deprecated since 8.5. unset() = same release point.
            unset($ch);
            throw new \RuntimeException('Failed to open temp file for artwork download');
        }

        $location = '';

        // Use individual curl_setopt calls to avoid PHPStan array type strictness.
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($ch, CURLOPT_TIMEOUT, self::DOWNLOAD_TIMEOUT);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, self::CONNECT_TIMEOUT);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_FILE, $fp);
        curl_setopt(
            $ch,
            CURLOPT_HEADERFUNCTION,
            /** @param resource $ch */ function ($ch, string $line) use (&$location): int {
                if (preg_match('#^location:\s*(.*?)\s*$#i', $line, $m) === 1) {
                    $location = $m[1];
                }

                return strlen($line);
            }
        );

        $success = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        // PHP 8.5 wave: unset() replaces curl_close() — the handle is a
        // CurlHandle object whose destructor closes it; the function call is
        // deprecated since 8.5.
        unset($ch);
        fclose($fp);

        if (!$success) {
            throw new \RuntimeException(
                sprintf('Failed to download artwork from TMDB: HTTP %d - %s', $httpCode, $error ?: 'Unknown error'),
            );
        }

        return ['code' => $httpCode, 'location' => $location];
    }

    /**
     * Best-effort removal of a temp file after a failed download.
     */
    private function cleanupTemp(string $tmpFile): void
    {
        if (is_file($tmpFile)) {
            @unlink($tmpFile);
        }
    }

    /**
     * Get the storage directory for a specific item.
     *
     * Validates the id with EXACTLY the pre-extraction ruleset — every character
     * outside `[a-zA-Z0-9-]` (slash, backslash, dot, whitespace, control byte,
     * NUL, anything) rejects the WHOLE id with
     * {@see \InvalidArgumentException} BEFORE any path is resolved. The generic
     * write-side service ({@see ImageResizer::targetDir()}) applies the
     * identical exact-match gate with service-flavoured wording ('Invalid
     * target key for image storage'); this method keeps the historical
     * item-ID wording as the first-line gate, so every read or delete on this
     * class rejects malformed ids exactly as it did before S71.
     */
    private function itemDir(string $itemId): string
    {
        // Sanitize item ID to prevent path traversal
        $sanitizedId = preg_replace('/[^a-zA-Z0-9\-]/', '', $itemId);
        if ($sanitizedId === '' || $sanitizedId !== $itemId) {
            throw new \InvalidArgumentException('Invalid item ID for artwork storage');
        }

        return $this->resizer->targetDir($sanitizedId);
    }

    /**
     * Atomically write JPEG bytes to a variant file.
     *
     * Delegates to {@see ImageResizer::atomicWriteVariant()}, which carries the
     * same temp-then-rename guarantee: a uniquely-named sibling temp file in the
     * SAME directory (so the final {@see rename()} is atomic on a single
     * filesystem), removed on any write or rename failure so no orphaned `.tmp`
     * files leak. `serveArtwork` streams these files via `withFile()`, and
     * {@see downloadAndStore()} only early-returns when ALL variants already
     * exist — so a retry after a partial prior failure would otherwise do an
     * in-place `file_put_contents()` overwrite, exposing a truncated/0-byte JPEG
     * (and a mid-write ETag/Last-Modified) to a concurrent reader.
     *
     * Protected so a unit test can exercise the atomic path (and its failure
     * cleanup) without a live download.
     *
     * @param string $variantFile Absolute final path (e.g. '…/w185.jpg').
     * @param string $jpegData    Encoded JPEG bytes to write.
     * @return bool               True on success, false on any I/O failure.
     */
    protected function atomicWriteVariant(string $variantFile, string $jpegData): bool
    {
        return $this->resizer->atomicWriteVariant($variantFile, $jpegData);
    }
}
