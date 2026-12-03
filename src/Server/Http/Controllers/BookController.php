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
use Phlix\Common\Http\PageLimit;
use Phlix\Media\Library\BookProgress;
use Phlix\Media\Library\BookProgressStore;
use Phlix\Media\Library\ItemRepository;
use Phlix\Media\Library\LibraryManager;
use Phlix\Media\Library\RatingGate;
use Phlix\Media\Metadata\OpdsFeedBuilder;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\Response;

/**
 * BookController handles book library and OPDS feed endpoints.
 *
 * Provides:
 * - OPDS 1.2 compliant feeds at /opds/v1.2/*
 * - Web portal endpoints at /books/*
 *
 * @author Phlix Development Team
 * @version 1.0.0
 * @description REST API for book library browsing and OPDS feeds
 * @since 0.17.0
 */
class BookController
{
    /** @var ItemRepository Repository for media item access */
    private ItemRepository $itemRepo;

    /** @var LibraryManager Library manager for library operations */
    private LibraryManager $libraryManager;

    /** @var OpdsFeedBuilder OPDS feed builder */
    private OpdsFeedBuilder $opdsBuilder;

    /** @var BookProgressStore|null Progress store for reading progress */
    private ?BookProgressStore $progressStore = null;

    /**
     * Shared parental-control access gate. Null in legacy/no-container contexts,
     * in which case every gate check is a strict no-op (owner-safe).
     */
    private ?RatingGate $ratingGate;

    /**
     * Sets the progress store for reading progress tracking.
     *
     * @param BookProgressStore $progressStore Progress store
     * @return void
     */
    public function setProgressStore(BookProgressStore $progressStore): void
    {
        $this->progressStore = $progressStore;
    }

    /**
     * Constructor for BookController.
     *
     * @param ItemRepository $itemRepo Repository for media item access
     * @param LibraryManager $libraryManager Library manager
     * @param OpdsFeedBuilder $opdsBuilder OPDS feed builder
     *
     * @since 0.17.0
     */
    public function __construct(
        ItemRepository $itemRepo,
        LibraryManager $libraryManager,
        OpdsFeedBuilder $opdsBuilder,
        ?RatingGate $ratingGate = null
    ) {
        $this->itemRepo = $itemRepo;
        $this->libraryManager = $libraryManager;
        $this->opdsBuilder = $opdsBuilder;
        $this->ratingGate = $ratingGate;
    }

    /**
     * Whether a book row is over the requesting profile's parental content-rating
     * cap (Finding 3). A book is a `media_items` row, so it can carry a
     * `content_rating`; a capped profile must not obtain its signed read/download
     * URLs (mint gate) nor its bytes (serve gate). Strict no-op — returns false —
     * for the owner/admin, an un-capped profile, an unauthenticated request (no
     * resolvable userId — e.g. a bare signed-token serve), or when the gate is
     * unwired.
     *
     * 🔓 S235 — the unauthenticated case above is a DELIBERATE, explicitly-named
     * opt-out from {@see RatingGate::resolveFilterForUser()}'s fail-closed
     * default, taken via {@see RatingGate::resolveFilterForSignedRequest()}.
     * Every route that reaches this check sits behind
     * {@see \Phlix\Server\Http\Middleware\SignedUrlMiddleware} (the OPDS feed
     * group and the `read`/`cover`/`download` binary group), so "no userId" means
     * "a valid signature was presented" — an e-reader or an `<img>`/`<a download>`
     * cannot attach a Bearer header. An OPDS client using HTTP Basic DOES get a
     * userId (the middleware sets it), so it stays capped; and the signed URLs
     * themselves are minted only by the already-gated `getBook()` detail path.
     *
     * @param array<string, mixed> $book The book row.
     */
    private function bookOverCap(Request $request, array $book): bool
    {
        if ($this->ratingGate === null) {
            return false;
        }

        $filter = $this->ratingGate->resolveFilterForSignedRequest($request->userId ?? '');
        if ($filter === null) {
            return false;
        }

        return !$this->ratingGate->isAllowed($book, $filter);
    }

    /**
     * Returns the OPDS root feed.
     *
     * GET /opds/v1.2
     *
     * @param Request $request The HTTP request
     * @return Response OPDS Atom XML feed
     *
     * @since 0.17.0
     */
    public function opdsRoot(Request $request): Response
    {
        $xml = $this->opdsBuilder->buildRootFeed();

        return (new Response())
            ->text($xml)
            ->header('Content-Type', 'application/atom+xml; charset=utf-8; profile=opds-catalog');
    }

    /**
     * Returns the OPDS navigation feed for libraries.
     *
     * GET /opds/v1.2/libraries
     *
     * @param Request $request The HTTP request
     * @return Response OPDS Atom XML navigation feed
     *
     * @since 0.17.0
     */
    public function opdsLibraries(Request $request): Response
    {
        $libraries = $this->libraryManager->getAllLibraries();
        $bookLibraries = array_filter($libraries, fn($lib) => ($lib['type'] ?? '') === 'book');

        $xml = $this->opdsBuilder->buildNavigationFeed(array_values($bookLibraries));

        return (new Response())
            ->text($xml)
            ->header('Content-Type', 'application/atom+xml; charset=utf-8; profile=opds-catalog; kind=navigation');
    }

    /**
     * Returns the OPDS acquisition feed for books in a library.
     *
     * GET /opds/v1.2/libraries/{id}
     *
     * Query params:
     *   - offset: Pagination offset (default 0)
     *   - limit: Maximum items per page (default 50)
     *
     * @param Request $request The HTTP request
     * @param array<string, string> $params Route parameters including 'id'
     * @return Response OPDS Atom XML acquisition feed
     *
     * @since 0.17.0
     */
    public function opdsLibraryBooks(Request $request, array $params): Response
    {
        $libraryId = $params['id'] ?? null;

        if ($libraryId === null) {
            return (new Response())->errorPlain(400, 'Library ID is required');
        }

        $library = $this->libraryManager->getLibrary($libraryId);
        if ($library === null) {
            return (new Response())->errorPlain(404, 'Library not found');
        }

        if (($library['type'] ?? '') !== 'book') {
            return (new Response())->errorPlain(404, 'Not a book library');
        }

        $offsetParam = $request->query['offset'] ?? null;
        $limitParam = $request->query['limit'] ?? null;
        $offset = PageLimit::clampOffset($offsetParam);
        $limit = PageLimit::clamp($limitParam, 50);

        // Get total count for pagination (use COUNT query instead of loading 10K items)
        $total = $this->itemRepo->countByType($libraryId, 'book');

        $xml = $this->opdsBuilder->buildAcquisitionFeed($libraryId, $limit, $offset, $total);

        return (new Response())
            ->text($xml)
            ->header('Content-Type', 'application/atom+xml; charset=utf-8; profile=opds-catalog; kind=acquisition');
    }

    /**
     * Returns the cover image for a book.
     *
     * GET /opds/v1.2/books/{id}/cover
     *
     * @param Request $request The HTTP request
     * @param array<string, string> $params Route parameters including 'id'
     * @return Response Image response with cover or 404
     *
     * @since 0.17.0
     */
    public function opdsBookCover(Request $request, array $params): Response
    {
        return $this->getCover($request, $params);
    }

    /**
     * Lists all books (web portal API).
     *
     * GET /books
     *
     * Query params:
     *   - library_id: Filter by library
     *   - limit: Maximum items (default 50)
     *   - offset: Pagination offset (default 0)
     *
     * @param Request $request The HTTP request
     * @return Response JSON response with books array
     *
     * @since 0.17.0
     */
    public function listBooks(Request $request): Response
    {
        $libraryIdParam = $request->query['library_id'] ?? null;
        $limitParam = $request->query['limit'] ?? null;
        $offsetParam = $request->query['offset'] ?? null;
        $libraryId = is_string($libraryIdParam) ? $libraryIdParam : null;
        $limit = PageLimit::clamp($limitParam, 50);
        $offset = PageLimit::clampOffset($offsetParam);

        if ($libraryId !== null) {
            $items = $this->itemRepo->getByLibrary($libraryId, $limit, $offset);
        } else {
            // Get all book items across all libraries
            $items = $this->itemRepo->searchFuzzy('', 1000);
        }

        $books = array_values(array_filter($items, fn($item) => ($item['type'] ?? '') === 'book'));

        // Parental cap: drop over-cap books so a capped profile does not even see
        // their titles/ids in the listing (byte access is separately gated on the
        // read/download routes). Null gate/filter (owner/no-profile) is a no-op.
        if ($this->ratingGate !== null) {
            $filter = $this->ratingGate->resolveFilterForUser($request->userId ?? '');
            $books = $this->ratingGate->filterItems($books, $filter);
        }

        return (new Response())->json([
            'books' => $books,
            'limit' => $limit,
            'offset' => $offset,
        ]);
    }

    /**
     * Gets a single book by ID.
     *
     * GET /books/{id}
     *
     * @param Request $request The HTTP request
     * @param array<string, string> $params Route parameters including 'id'
     * @return Response JSON response with book data or 404
     *
     * @since 0.17.0
     */
    public function getBook(Request $request, array $params): Response
    {
        $bookId = $params['id'] ?? null;

        if ($bookId === null) {
            return (new Response())->errorPlain(400, 'Book ID is required');
        }

        $book = $this->itemRepo->findById($bookId);

        if ($book === null || ($book['type'] ?? '') !== 'book') {
            return (new Response())->errorPlain(404, 'Book not found');
        }

        // Parental cap (Finding 3): a capped profile requesting an over-cap book
        // gets a 404 so no signed read/download/cover URLs are ever minted for it.
        if ($this->bookOverCap($request, $book)) {
            return (new Response())->errorPlain(404, 'Book not found');
        }

        return (new Response())->json(['book' => $this->withSignedUrls($book, $bookId)]);
    }

    /**
     * Adds short-lived signed `cover_url`/`read_url`/`download_url` fields to a
     * book row.
     *
     * The cover/read/download routes can't carry a Bearer header from an
     * `<img>`/reader/`<a download>`, so this now-gated detail endpoint mints the
     * tokens the {@see \Phlix\Server\Http\Middleware\SignedUrlMiddleware} verifies.
     *
     * @param array<string, mixed> $book   The raw book row.
     * @param string               $bookId The book id (for URL construction).
     *
     * @return array<string, mixed> The book row with signed-URL fields added.
     */
    private function withSignedUrls(array $book, string $bookId): array
    {
        $signer = SignedUrl::fromEnv();
        $base = '/api/v1/books/' . $bookId;
        $book['cover_url'] = $signer->mint($base . '/cover');
        $book['read_url'] = $signer->mint($base . '/read');
        $book['download_url'] = $signer->mint($base . '/download');

        return $book;
    }

    /**
     * Returns the HTML reader page for a book.
     *
     * GET /books/{id}/read?page=1
     *
     * Returns JSON with book info, signed URLs, and reading progress for
     * client-side EPUB rendering.
     *
     * @param Request $request The HTTP request
     * @param array<string, string> $params Route parameters including 'id'
     * @return Response JSON response with book reader data
     *
     * @since 0.17.0
     */
    public function readBook(Request $request, array $params): Response
    {
        $bookId = $params['id'] ?? null;

        if ($bookId === null) {
            return (new Response())->errorPlain(400, 'Book ID is required');
        }

        $book = $this->itemRepo->findById($bookId);

        if ($book === null || ($book['type'] ?? '') !== 'book') {
            return (new Response())->errorPlain(404, 'Book not found');
        }

        // Parental cap (Finding 3): defense-in-depth for a session-authenticated
        // reader — a capped profile never gets book data or signed URLs for an
        // over-cap book. No-op for a bare signed-token fetch (no userId).
        if ($this->bookOverCap($request, $book)) {
            return (new Response())->errorPlain(404, 'Book not found');
        }

        /** @var array<string, mixed> $metadata */
        $metadata = is_array($book['metadata'] ?? null) ? $book['metadata'] : [];
        $pageParam = $request->query['page'] ?? null;
        $page = max(1, is_numeric($pageParam) ? (int) $pageParam : 1);

        // Build chapters/spine from metadata for client-side rendering
        $chapters = $this->buildChapterList($metadata);
        $totalPages = is_int($metadata['pages'] ?? null) ? (int) $metadata['pages'] : count($chapters);

        // Get reading progress if the viewer is session-authenticated and the
        // progress store is available. M-6 (security/correctness audit
        // 2026-09-30): identity comes from THE REQUEST (the entry points fill
        // $request->userId before dispatch) — the controller-held userId this
        // replaced had no production caller, so progress silently never loaded.
        // A bare signed-token request has no userId and stays progress-less.
        $progress = null;
        $viewerId = is_string($request->userId) && $request->userId !== '' ? $request->userId : null;
        if ($viewerId !== null && $this->progressStore !== null) {
            $progress = $this->progressStore->getProgress($viewerId, $bookId);
        }

        // Return book data with signed URLs and progress info for client reader
        return (new Response())->json([
            'book' => $this->withSignedUrls($book, $bookId),
            'metadata' => $metadata,
            'current_page' => $progress !== null ? $progress->current_page : $page,
            'total_pages' => $totalPages,
            'chapters' => $chapters,
            'progress' => $progress?->toArray(),
            'message' => 'Book ready to read.',
        ]);
    }

    /**
     * Gets the user's reading progress for a book.
     *
     * GET /books/{id}/progress
     *
     * @param Request $request The HTTP request
     * @param array<string, string> $params Route parameters including 'id'
     * @return Response JSON response with user's reading progress
     *
     * @since 0.17.0
     */
    public function getBookProgress(Request $request, array $params): Response
    {
        $bookId = $params['id'] ?? null;

        if ($bookId === null) {
            return (new Response())->errorPlain(400, 'Book ID is required');
        }

        $userId = is_string($request->userId) && $request->userId !== '' ? $request->userId : null;

        if ($userId === null) {
            return (new Response())->errorPlain(401, ControllerCopy::UNAUTHENTICATED_LABEL);
        }

        if ($this->progressStore === null) {
            return (new Response())->errorPlain(503, 'Progress tracking not available');
        }

        $progress = $this->progressStore->getProgress($userId, $bookId);

        return (new Response())->json([
            'progress' => $progress?->toArray() ?? BookProgress::fresh($bookId, $userId)->toArray(),
        ]);
    }

    /**
     * Saves the user's reading progress for a book.
     *
     * POST /books/{id}/progress
     *
     * Request body (JSON):
     *   - position_ms: int (current position within book in milliseconds)
     *   - current_page: int (current page number, 1-based)
     *   - total_pages: int (total pages in the book)
     *   - percent_complete: float (0.0-100.0)
     *
     * @param Request $request The HTTP request
     * @param array<string, string> $params Route parameters including 'id'
     * @return Response JSON response confirming save
     *
     * @since 0.17.0
     */
    public function saveBookProgress(Request $request, array $params): Response
    {
        $bookId = $params['id'] ?? null;

        if ($bookId === null) {
            return (new Response())->errorPlain(400, 'Book ID is required');
        }

        // M-6: the save endpoint reads the request's authenticated identity.
        $userId = is_string($request->userId) && $request->userId !== '' ? $request->userId : null;

        if ($userId === null) {
            return (new Response())->errorPlain(401, ControllerCopy::UNAUTHENTICATED_LABEL);
        }

        if ($this->progressStore === null) {
            return (new Response())->errorPlain(503, 'Progress tracking not available');
        }

        // M-6: $request->body is the canonical parsed JSON body (Request::$body);
        // the old $request->query['body'] read was never populated in production.
        $data = is_array($request->body) ? $request->body : [];

        $positionMsRaw = $data['position_ms'] ?? 0;
        $positionMs = is_int($positionMsRaw) || is_float($positionMsRaw)
            ? (int) $positionMsRaw
            : (is_numeric($positionMsRaw) ? (int) $positionMsRaw : 0);
        $positionMs = max(0, $positionMs);

        $currentPageRaw = $data['current_page'] ?? 1;
        $currentPage = is_int($currentPageRaw)
            ? $currentPageRaw
            : (is_numeric($currentPageRaw) ? (int) $currentPageRaw : 1);
        $currentPage = max(1, $currentPage);

        $totalPagesRaw = $data['total_pages'] ?? 0;
        $totalPages = is_int($totalPagesRaw)
            ? $totalPagesRaw
            : (is_numeric($totalPagesRaw) ? (int) $totalPagesRaw : 0);
        $totalPages = max(0, $totalPages);

        $percentCompleteRaw = $data['percent_complete'] ?? 0.0;
        $percentComplete = is_int($percentCompleteRaw) || is_float($percentCompleteRaw)
            ? (float) $percentCompleteRaw
            : (is_numeric($percentCompleteRaw) ? (float) $percentCompleteRaw : 0.0);
        $percentComplete = min(100.0, max(0.0, $percentComplete));

        $progress = new BookProgress(
            $bookId,
            $userId,
            $positionMs,
            $currentPage,
            $totalPages,
            $percentComplete,
            time()
        );

        $this->progressStore->saveProgress($progress);

        return (new Response())->json([
            'message' => 'Progress saved.',
            'progress' => $progress->toArray(),
        ]);
    }

    /**
     * Builds a chapter/spine list from book metadata for client-side rendering.
     *
     * @param array<string, mixed> $metadata Book metadata
     * @return list<array{index:int, title:string, start_ms:int, end_ms:int, href:string}>
     */
    private function buildChapterList(array $metadata): array
    {
        $chapters = [];
        $spine = $metadata['spine'] ?? $metadata['chapters'] ?? [];

        if (!is_array($spine)) {
            // Fallback: single chapter representing the whole book
            return [[
                'index' => 0,
                'title' => is_string($metadata['title'] ?? null) ? $metadata['title'] : 'Start',
                'start_ms' => 0,
                'end_ms' => 0,
                'href' => 'chapter0.xhtml',
            ]];
        }

        foreach ($spine as $index => $chapter) {
            if (!is_array($chapter)) {
                continue;
            }

            $title = is_string($chapter['title'] ?? null)
                ? $chapter['title']
                : (is_string($chapter['name'] ?? null) ? $chapter['name'] : "Chapter " . ($index + 1));
            $href = is_string($chapter['href'] ?? null) ? $chapter['href'] : "chapter{$index}.xhtml";

            $chapters[] = [
                'index' => (int) $index,
                'title' => $title,
                'start_ms' => is_int($chapter['start_ms'] ?? null) ? $chapter['start_ms'] : 0,
                'end_ms' => is_int($chapter['end_ms'] ?? null) ? $chapter['end_ms'] : 0,
                'href' => $href,
            ];
        }

        // If no chapters found, add a placeholder
        if ($chapters === []) {
            $chapters[] = [
                'index' => 0,
                'title' => 'Start Reading',
                'start_ms' => 0,
                'end_ms' => 0,
                'href' => 'chapter0.xhtml',
            ];
        }

        return $chapters;
    }

    /**
     * Gets the cover image for a book.
     *
     * GET /books/{id}/cover
     *
     * S-http-24: the cover is handed to the event-loop file sender via
     * {@see Response::withFile()} — the bytes are never buffered into the
     * Response body, so a large cover cannot land in resident worker heap.
     *
     * @param Request $request The HTTP request
     * @param array<string, string> $params Route parameters including 'id'
     * @return Response Image response or 404
     *
     * @since 0.17.0
     */
    public function getCover(Request $request, array $params): Response
    {
        $bookId = $params['id'] ?? null;

        if ($bookId === null) {
            return (new Response())->errorPlain(400, 'Book ID is required');
        }

        $book = $this->itemRepo->findById($bookId);

        if ($book === null || ($book['type'] ?? '') !== 'book') {
            return (new Response())->errorPlain(404, 'Book not found');
        }

        /** @var array<string, mixed> $metadata */
        $metadata = is_array($book['metadata'] ?? null) ? $book['metadata'] : [];
        $coverPath = is_string($metadata['cover_path'] ?? null) ? $metadata['cover_path'] : null;

        // Jail the (untrusted) stored cover_path within the configured library
        // roots before reading. realpath()-based containment implies existence,
        // so a missing OR escaping path yields the same 404 (no disclosure).
        if ($coverPath === null || !LibraryRootGuard::assertWithinLibraryRoots($coverPath)) {
            return (new Response())->errorPlain(404, 'Cover not found');
        }

        // Resident workers outlive file changes: clear THIS path's stat-cache
        // entry so a cover replaced between requests is never sized/sent from
        // a stale stat (downloadBook/SubtitleController idiom). A path that
        // vanished or became unreadable after the jail keeps the buffered
        // shape's 500 envelope — the same contract as the old false read.
        clearstatcache(true, $coverPath);
        if (!is_file($coverPath) || !is_readable($coverPath)) {
            return (new Response())->errorPlain(500, 'Failed to read cover');
        }

        $ext = strtolower(pathinfo($coverPath, PATHINFO_EXTENSION));
        $mimeType = match ($ext) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            default => 'image/jpeg',
        };

        // Full-file send: NO window (offset 0, length 0). Workerman derives
        // Content-Length, Accept-Ranges and Last-Modified at send — a manual
        // Content-Length set beside withFile() would ride the wire as a
        // second, contradictory case of the same header (L-7 / RFC 9110 §4.2).
        return (new Response())
            ->header('Content-Type', $mimeType)
            ->header('Cache-Control', 'public, max-age=86400')
            ->withFile($coverPath);
    }

    /**
     * Downloads a book file.
     *
     * GET /books/{id}/download
     *
     * Streams the file via {@see Response::withFile()} (never buffered into
     * worker memory) and honours a single HTTP `Range` (206 / 416) so an
     * interrupted download or an e-reader partial fetch can resume.
     *
     * @param Request $request The HTTP request
     * @param array<string, string> $params Route parameters including 'id'
     * @return Response File download response or error
     *
     * @since 0.17.0
     */
    public function downloadBook(Request $request, array $params): Response
    {
        $bookId = $params['id'] ?? null;

        if ($bookId === null) {
            return (new Response())->errorPlain(400, 'Book ID is required');
        }

        $book = $this->itemRepo->findById($bookId);

        if ($book === null || ($book['type'] ?? '') !== 'book') {
            return (new Response())->errorPlain(404, 'Book not found');
        }

        // Parental cap (Finding 3): serve-time backstop for a session-authenticated
        // download — a capped profile never reads the file bytes of an over-cap
        // book. No-op for a bare signed-token fetch (no userId); the getBook mint
        // gate above is the primary defense there.
        if ($this->bookOverCap($request, $book)) {
            return (new Response())->errorPlain(404, 'Book not found');
        }

        $path = is_string($book['path'] ?? null) ? $book['path'] : '';

        // Jail the (untrusted) stored path within the configured library roots
        // before reading. realpath()-based containment implies existence, so a
        // missing OR escaping path yields the same 404 (no path disclosure).
        if ($path === '' || !LibraryRootGuard::assertWithinLibraryRoots($path)) {
            return (new Response())->errorPlain(404, 'File not found');
        }

        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $mimeType = match ($ext) {
            'epub' => 'application/epub+zip',
            'pdf' => 'application/pdf',
            'cbz' => 'application/vnd.comicbook+zip',
            default => 'application/octet-stream',
        };

        $bookName = is_string($book['name'] ?? null) ? $book['name'] : 'book';
        $filename = $bookName . '.' . $ext;
        $disposition = self::attachmentDisposition($filename);

        // SRV-17: stream the file through Workerman's event loop via withFile()
        // instead of file_get_contents()-ing the whole book (multi-hundred-MB
        // CBZ/PDF) into resident worker heap. Workerman derives Content-Length,
        // Accept-Ranges and Last-Modified at send; the jail + parental gates
        // above run unchanged BEFORE any byte is touched.
        // Resident workers outlive file changes: clear THIS path's stat-cache
        // entry so a replaced book never has its If-Range validator or Range
        // window judged against a stale size/mtime (SubtitleController idiom).
        clearstatcache(true, $path);
        $fileSize = is_readable($path) ? @filesize($path) : false;
        if ($fileSize === false) {
            return (new Response())->errorPlain(500, 'Failed to read file');
        }

        // RFC 7233 §3.2: a Range is honoured only while If-Range (when sent)
        // still matches the Last-Modified validator Workerman emits — a stale
        // validator means the book changed under a resumed download, so the
        // whole file is answered 200 rather than splicing changed bytes.
        $rangeStale = false;
        $ifRange = $request->getHeader('If-Range');
        if (is_string($ifRange) && $ifRange !== '') {
            $mtime = @filemtime($path);
            $rangeStale = $mtime === false
                || trim($ifRange) !== gmdate('D, d M Y H:i:s', $mtime) . ' GMT';
        }

        // Single byte-range (resume / e-reader partial fetch) → 206 window;
        // unsatisfiable → 416; multi-range/malformed → whole-file 200.
        $range = $rangeStale ? null : ByteRangeParser::parse($request->getHeader('Range'), $fileSize);
        if ($range !== null) {
            if (!$range['satisfiable']) {
                return (new Response())
                    ->status(416)
                    ->header('Content-Type', $mimeType)
                    ->header('Content-Range', "bytes */{$fileSize}");
            }

            return (new Response())
                ->status(206)
                ->header('Content-Type', $mimeType)
                ->header('Content-Disposition', $disposition)
                ->withFile($path, $range['start'], $range['end'] - $range['start'] + 1);
        }

        // Full-file GET: NO window (offset 0, length 0) — an explicit length
        // would force a 206 + Content-Range onto a request that sent no Range.
        return (new Response())
            ->header('Content-Type', $mimeType)
            ->header('Content-Disposition', $disposition)
            ->withFile($path);
    }

    /**
     * RFC 6266/5987 attachment header for a (DB-sourced, untrusted) filename.
     *
     * SH-012: the old value was `'attachment; filename="' . $filename . '"'`
     * — a `"` in a book name broke out of the quoted-string (malformed
     * header) and non-ASCII names shipped as raw bytes, which browsers
     * recover with divergent (or abortive) filenames. The pair below: the
     * `filename` slot is a sanitized ASCII fallback for legacy readers;
     * `filename*` is the authoritative UTF-8 form, percent-encoded via
     * rawurlencode() so every byte lands in RFC 5987 attr-chars and no
     * control character can split the header (same framing law the
     * newsletter compose guard enforces).
     */
    private static function attachmentDisposition(string $filename): string
    {
        // Fallback slot: control bytes splice two words when merely removed,
        // so they are substituted along with everything the legacy slot
        // cannot carry: quote (0x22), slash (0x2F), backslash (0x5C), and all
        // non-printable/non-ASCII bytes. The authoritative slot instead
        // percent-encodes the ORIGINAL name — rawurlencode keeps every byte
        // inside RFC 5987 attr-chars, so even CR/LF ride harmlessly as %0D%0A
        // and a 6266-capable client recovers the true filename.
        $clean = (string) preg_replace('/[\x00-\x1F\x7F]/', '_', $filename);
        $ascii = (string) preg_replace('/[^\x20-\x21\x23-\x2E\x30-\x5B\x5D-\x7E]/', '_', $clean);

        return 'attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($filename);
    }
}
