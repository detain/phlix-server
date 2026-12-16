<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Http\Controllers;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Phlix\Media\Library\ItemRepository;
use Phlix\Media\Library\LibraryManager;
use Phlix\Media\Metadata\OpdsFeedBuilder;
use Phlix\Server\Http\Controllers\BookController;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\Response;
use PHPUnit\Framework\Attributes\Test;

/**
 * Unit tests for BookController.
 *
 * @since 0.17.0
 */
class BookControllerTest extends TestCase
{
    private BookController $controller;
    private ItemRepository&MockObject $itemRepo;
    private LibraryManager&MockObject $libraryManager;
    private OpdsFeedBuilder $opdsBuilder;

    #[\Override]
    protected function setUp(): void
    {
        $this->itemRepo = $this->createMock(ItemRepository::class);
        $this->libraryManager = $this->createMock(LibraryManager::class);
        $this->opdsBuilder = new OpdsFeedBuilder($this->itemRepo, 'http://localhost:8080');
        $this->controller = new BookController(
            $this->itemRepo,
            $this->libraryManager,
            $this->opdsBuilder
        );
    }

    #[Test]
    public function testOpdsRootReturnsOpdsXml(): void
    {
        $request = new Request();
        $response = $this->controller->opdsRoot($request);

        $this->assertInstanceOf(Response::class, $response);
        $contentType = $response->headers['Content-Type'] ?? '';
        $this->assertStringContainsString('application/atom+xml', $contentType);
        $this->assertStringContainsString('opds-catalog', $contentType);
    }

    #[Test]
    public function testOpdsLibrariesReturnsNavigationFeed(): void
    {
        // Setup mock to return book libraries
        $this->libraryManager->method('getAllLibraries')
            ->willReturn([
                ['id' => 'lib-book-1', 'name' => 'My Books', 'type' => 'book'],
            ]);

        $request = new Request();
        $response = $this->controller->opdsLibraries($request);

        $this->assertInstanceOf(Response::class, $response);
        $contentType = $response->headers['Content-Type'] ?? '';
        $this->assertStringContainsString('application/atom+xml', $contentType);
        $this->assertStringContainsString('kind=navigation', $contentType);
    }

    #[Test]
    public function testOpdsLibraryBooksReturnsAcquisitionFeed(): void
    {
        // Setup mock to return a book library
        $this->libraryManager->method('getLibrary')
            ->willReturn(['id' => 'lib-book-1', 'name' => 'My Books', 'type' => 'book']);

        // Setup mock to return some books
        $this->itemRepo->method('getByLibrary')
            ->willReturn([
                [
                    'id' => 'book-1',
                    'library_id' => 'lib-book-1',
                    'name' => 'Test Book',
                    'type' => 'book',
                    'path' => '/books/test.epub',
                    'metadata' => ['title' => 'Test Book'],
                ],
            ]);

        $request = new Request();
        $params = ['id' => 'lib-book-1'];
        $response = $this->controller->opdsLibraryBooks($request, $params);

        $this->assertInstanceOf(Response::class, $response);
        $contentType = $response->headers['Content-Type'] ?? '';
        $this->assertStringContainsString('application/atom+xml', $contentType);
        $this->assertStringContainsString('kind=acquisition', $contentType);
    }

    #[Test]
    public function testGetBookReturnsJson(): void
    {
        $book = [
            'id' => 'book-123',
            'name' => 'Test Book',
            'type' => 'book',
            'path' => '/books/test.epub',
            'metadata' => ['title' => 'Test Book'],
        ];

        $this->itemRepo->method('findById')
            ->willReturn($book);

        $request = new Request();
        $params = ['id' => 'book-123'];
        $response = $this->controller->getBook($request, $params);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertEquals(200, $response->statusCode);

        /** @var array{book: array<string, mixed>} $body */
        $body = json_decode($response->body, true);
        $this->assertArrayHasKey('book', $body);
        $this->assertEquals('Test Book', $body['book']['name']);
    }

    #[Test]
    public function testGetBookReturns404ForNonExistent(): void
    {
        $this->itemRepo->method('findById')
            ->willReturn(null);

        $request = new Request();
        $params = ['id' => 'non-existent'];
        $response = $this->controller->getBook($request, $params);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertEquals(404, $response->statusCode);
    }

    #[Test]
    public function testDownloadBookReturnsFile(): void
    {
        $tempDir = sys_get_temp_dir() . '/phlix_test_' . uniqid();
        mkdir($tempDir, 0755, true);

        $bookPath = $tempDir . '/test.epub';
        file_put_contents($bookPath, 'minimal epub content');

        $book = [
            'id' => 'book-123',
            'name' => 'Test Book',
            'type' => 'book',
            'path' => $bookPath,
            'metadata' => [],
        ];

        $this->itemRepo->method('findById')
            ->willReturn($book);

        // Jail the file's directory so the LibraryRootGuard treats it as a
        // legitimate in-library path regardless of host HOME/tmp layout.
        $prevRoots = getenv('PHLIX_LIBRARY_ROOTS');
        putenv('PHLIX_LIBRARY_ROOTS=' . $tempDir);
        \Phlix\Common\Fs\LibraryRootGuard::reset();

        try {
            $request = new Request();
            $params = ['id' => 'book-123'];
            $response = $this->controller->downloadBook($request, $params);

            $this->assertInstanceOf(Response::class, $response);
            $this->assertEquals(200, $response->statusCode);
            $contentDisposition = $response->headers['Content-Disposition'] ?? '';
            $this->assertStringContainsString('attachment', $contentDisposition);
        } finally {
            // Clean up
            unlink($bookPath);
            rmdir($tempDir);
            if ($prevRoots === false) {
                putenv('PHLIX_LIBRARY_ROOTS');
            } else {
                putenv('PHLIX_LIBRARY_ROOTS=' . $prevRoots);
            }
            \Phlix\Common\Fs\LibraryRootGuard::reset();
        }
    }

    /**
     * S11/C4 path jail: a poisoned book path pointing OUTSIDE the configured
     * library roots (e.g. /etc/passwd) must yield 404 on download — never read
     * the file and never disclose its existence.
     */
    #[Test]
    public function testDownloadBookReturns404WhenPathEscapesLibraryRoots(): void
    {
        $this->itemRepo->method('findById')->willReturn([
            'id' => 'book-evil',
            'name' => 'Poisoned',
            'type' => 'book',
            // A real, readable file that is NOT under any library root.
            'path' => '/etc/passwd',
            'metadata' => [],
        ]);

        $prevRoots = getenv('PHLIX_LIBRARY_ROOTS');
        putenv('PHLIX_LIBRARY_ROOTS=' . sys_get_temp_dir());
        \Phlix\Common\Fs\LibraryRootGuard::reset();

        try {
            $response = $this->controller->downloadBook(new Request(), ['id' => 'book-evil']);
            $this->assertEquals(404, $response->statusCode);
            /** @var array<array-key, mixed> $body */
            $body = json_decode($response->body, true);
            $this->assertArrayHasKey('error', $body);
        } finally {
            if ($prevRoots === false) {
                putenv('PHLIX_LIBRARY_ROOTS');
            } else {
                putenv('PHLIX_LIBRARY_ROOTS=' . $prevRoots);
            }
            \Phlix\Common\Fs\LibraryRootGuard::reset();
        }
    }

    /**
     * S11/C4 path jail: a legitimate in-library cover_path serves the image.
     *
     * S-http-24: the image is now file-backed (withFile), not buffered —
     * the bytes reach the body only through the materialization seam that
     * mirrors the wire shape.
     */
    #[Test]
    public function testGetCoverServesLegitInLibraryCover(): void
    {
        $tempDir = sys_get_temp_dir() . '/phlix_cover_' . uniqid();
        mkdir($tempDir, 0755, true);
        $coverPath = $tempDir . '/cover.png';
        file_put_contents($coverPath, 'PNGDATA');

        $this->itemRepo->method('findById')->willReturn([
            'id' => 'book-123',
            'name' => 'Test Book',
            'type' => 'book',
            'path' => $tempDir . '/test.epub',
            'metadata' => ['cover_path' => $coverPath],
        ]);

        $prevRoots = getenv('PHLIX_LIBRARY_ROOTS');
        putenv('PHLIX_LIBRARY_ROOTS=' . $tempDir);
        \Phlix\Common\Fs\LibraryRootGuard::reset();

        try {
            $response = $this->controller->getCover(new Request(), ['id' => 'book-123']);
            $this->assertEquals(200, $response->statusCode);
            $this->assertEquals('image/png', $response->headers['Content-Type'] ?? '');
            // Streamed, not buffered: the controller hands the path over and
            // reads nothing into the body (S-http-24 acceptance pin).
            $this->assertSame($coverPath, $response->filePath);
            $this->assertSame('', $response->body);
            $this->assertSame('PNGDATA', $response->materializeFileWindow()->body);
        } finally {
            unlink($coverPath);
            rmdir($tempDir);
            if ($prevRoots === false) {
                putenv('PHLIX_LIBRARY_ROOTS');
            } else {
                putenv('PHLIX_LIBRARY_ROOTS=' . $prevRoots);
            }
            \Phlix\Common\Fs\LibraryRootGuard::reset();
        }
    }

    /**
     * S11/C4 path jail: a poisoned cover_path pointing OUTSIDE the configured
     * library roots (e.g. /etc/passwd) must yield 404 on getCover.
     */
    #[Test]
    public function testGetCoverReturns404WhenCoverPathEscapesLibraryRoots(): void
    {
        $this->itemRepo->method('findById')->willReturn([
            'id' => 'book-evil',
            'name' => 'Poisoned',
            'type' => 'book',
            'path' => '/books/test.epub',
            'metadata' => ['cover_path' => '/etc/passwd'],
        ]);

        $prevRoots = getenv('PHLIX_LIBRARY_ROOTS');
        putenv('PHLIX_LIBRARY_ROOTS=' . sys_get_temp_dir());
        \Phlix\Common\Fs\LibraryRootGuard::reset();

        try {
            $response = $this->controller->getCover(new Request(), ['id' => 'book-evil']);
            $this->assertEquals(404, $response->statusCode);
            /** @var array<array-key, mixed> $body */
            $body = json_decode($response->body, true);
            $this->assertArrayHasKey('error', $body);
        } finally {
            if ($prevRoots === false) {
                putenv('PHLIX_LIBRARY_ROOTS');
            } else {
                putenv('PHLIX_LIBRARY_ROOTS=' . $prevRoots);
            }
            \Phlix\Common\Fs\LibraryRootGuard::reset();
        }
    }

    /**
     * S-http-24: the cover leg is handed to the event-loop file sender
     * (withFile) — no cover bytes are buffered into the Response body — and
     * once materialized the wire shape matches the old buffered reply:
     * 200, same Content-Type, Cache-Control preserved, Content-Length equal
     * to the file size, identical bytes, and no forced 206/Content-Range.
     */
    #[Test]
    public function testGetCoverStreamsWithHeaderParityToBufferedShape(): void
    {
        $bytes = random_bytes(4096);
        $this->withCoverFixture($bytes, 'jpg', function (string $path) use ($bytes): void {
            $response = $this->controller->getCover(new Request(), ['id' => 'book-cover']);

            // Streamed, not buffered — nothing was read off disk into the body.
            $this->assertSame($path, $response->filePath);
            $this->assertSame(0, $response->fileOffset);
            $this->assertSame(0, $response->fileLength, 'a full cover GET must pass no window (no forced 206)');
            $this->assertSame('', $response->body);
            $this->assertArrayNotHasKey('Content-Range', $response->headers);

            $response->materializeFileWindow();

            $this->assertSame(200, $response->statusCode);
            $this->assertSame('image/jpeg', $response->headers['Content-Type'] ?? null);
            $this->assertSame('public, max-age=86400', $response->headers['Cache-Control'] ?? null);
            $this->assertSame((string) strlen($bytes), $response->headers['Content-Length'] ?? null);
            $this->assertSame('bytes', $response->headers['Accept-Ranges'] ?? null);
            $this->assertArrayNotHasKey('Content-Range', $response->headers);
            $this->assertSame($bytes, $response->body);
        });
    }

    /**
     * S-http-24 single-CL doctrine (L-7 / RFC 9110 §4.2, same law pinned by
     * S-http-06's cover-parity test on its own surface): the manual
     * Content-Length leg is gone, so the controller seeds no case variant of
     * the header that the file sender derives — exactly one Content-Length
     * reaches the wire, never two contradictory copies.
     */
    #[Test]
    public function testGetCoverEmitsExactlyOneContentLengthHeader(): void
    {
        $bytes = str_repeat("PNG\x00\xFF", 250);
        $this->withCoverFixture($bytes, 'png', function () use ($bytes): void {
            $response = $this->controller->getCover(new Request(), ['id' => 'book-cover']);

            // Pre-materialization the sender owns Content-Length: the
            // controller set none (the old manual strlen() header rode here).
            $this->assertSame(
                [],
                array_values(array_filter(
                    array_keys($response->headers),
                    static fn (string $key): bool => strcasecmp($key, 'Content-Length') === 0
                )),
                'S-http-24: no controller-set Content-Length may coexist beside the derived one'
            );

            $response->materializeFileWindow();

            $clKeys = array_values(array_filter(
                array_keys($response->headers),
                static fn (string $key): bool => strcasecmp($key, 'Content-Length') === 0
            ));
            $this->assertSame(
                ['Content-Length'],
                $clKeys,
                'L-7: exactly one case-variant of Content-Length on the wire'
            );
            $this->assertSame((string) strlen($bytes), $response->headers['Content-Length']);
        });
    }

    #[Test]
    public function testListBooksReturnsJson(): void
    {
        $books = [
            [
                'id' => 'book-1',
                'name' => 'Test Book 1',
                'type' => 'book',
                'path' => '/books/test1.epub',
                'metadata' => [],
            ],
            [
                'id' => 'book-2',
                'name' => 'Test Book 2',
                'type' => 'book',
                'path' => '/books/test2.pdf',
                'metadata' => [],
            ],
        ];

        $this->itemRepo->method('getByLibrary')
            ->willReturn($books);

        $this->itemRepo->method('searchFuzzy')
            ->willReturn($books);

        $request = new Request();
        $response = $this->controller->listBooks($request);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertEquals(200, $response->statusCode);

        /** @var array<array-key, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertArrayHasKey('books', $body);
    }

    #[Test]
    public function testReadBookReturnsReaderStub(): void
    {
        $book = [
            'id' => 'book-123',
            'name' => 'Test Book',
            'type' => 'book',
            'path' => '/books/test.epub',
            'metadata' => ['title' => 'Test Book'],
        ];

        $this->itemRepo->method('findById')
            ->willReturn($book);

        $request = new Request();
        $params = ['id' => 'book-123'];

        // Should return JSON with book info for client-side rendering
        $response = $this->controller->readBook($request, $params);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertEquals(200, $response->statusCode);
    }

    #[Test]
    public function testGetBookMintsVerifiableSignedUrls(): void
    {
        $this->itemRepo->method('findById')->willReturn([
            'id' => 'book-123',
            'name' => 'Test Book',
            'type' => 'book',
            'path' => '/books/test.epub',
            'metadata' => [],
        ]);

        $response = $this->controller->getBook(new Request(), ['id' => 'book-123']);
        /** @var array{book: array<string, string>} $body */
        $body = json_decode($response->body, true);

        $signer = \Phlix\Auth\SignedUrl::fromEnv();
        $expected = [
            'cover_url' => '/api/v1/books/book-123/cover',
            'read_url' => '/api/v1/books/book-123/read',
            'download_url' => '/api/v1/books/book-123/download',
        ];
        foreach ($expected as $field => $path) {
            $this->assertArrayHasKey($field, $body['book']);
            parse_str((string) parse_url($body['book'][$field], PHP_URL_QUERY), $q);
            $exp = $q['exp'] ?? '';
            $sig = $q['sig'] ?? '';
            $this->assertTrue(
                $signer->verify($path, is_string($exp) ? $exp : '', is_string($sig) ? $sig : ''),
                "{$field} must be a verifiable signed URL for {$path}",
            );
        }
    }

    /**
     * SH-012 (review server__fedev #4): the download filename rode unescaped
     * — a `"` in a book name broke out of the quoted-string (malformed
     * header) and non-ASCII names shipped as raw UTF-8 bytes browsers recover
     * with divergent (or abortive) filenames. The law now is RFC 6266/5987:
     * an ASCII fallback `filename` plus `filename*=UTF-8''<percent-encoded>`
     * as the authoritative slot.
     */
    #[Test]
    public function testDownloadBookEmitsRfc6266QuotedFilenamePair(): void
    {
        $tempDir = sys_get_temp_dir() . '/phlix_test_' . uniqid();
        mkdir($tempDir, 0755, true);
        $bookPath = $tempDir . '/file-on-disk.epub';
        file_put_contents($bookPath, 'minimal epub content');

        $name = 'He said "Goodbye" \\ / — Époche';
        $this->itemRepo->method('findById')->willReturn([
            'id' => 'book-6266',
            'name' => $name,
            'type' => 'book',
            'path' => $bookPath,
            'metadata' => [],
        ]);

        $prevRoots = getenv('PHLIX_LIBRARY_ROOTS');
        putenv('PHLIX_LIBRARY_ROOTS=' . $tempDir);
        \Phlix\Common\Fs\LibraryRootGuard::reset();

        try {
            $response = $this->controller->downloadBook(new Request(), ['id' => 'book-6266']);
            $disposition = $response->headers['Content-Disposition'] ?? '';

            // The authoritative slot: UTF-8'' + RFC 5987 attr-chars only.
            $this->assertStringContainsString(
                "; filename*=UTF-8''" . rawurlencode($name . '.epub'),
                $disposition
            );

            // The ASCII fallback: quoted-string body, no raw quote/backslash,
            // no non-ASCII, no control bytes, no path separators.
            self::assertSame(1, preg_match('/filename="([^"]*)"/', $disposition, $fallback));
            $ascii = $fallback[1];
            // printable ASCII minus " (0x22), / (0x2F) and \ (0x5C):
            $this->assertMatchesRegularExpression('/^[\x20-\x21\x23-\x2E\x30-\x5B\x5D-\x7E]*$/', $ascii);
            $this->assertStringEndsWith('.epub', $ascii);

            // Header framing: no raw CR/LF anywhere in the value.
            $this->assertStringNotContainsString("\r", $disposition);
            $this->assertStringNotContainsString("\n", $disposition);
        } finally {
            unlink($bookPath);
            rmdir($tempDir);
            if ($prevRoots === false) {
                putenv('PHLIX_LIBRARY_ROOTS');
            } else {
                putenv('PHLIX_LIBRARY_ROOTS=' . $prevRoots);
            }
            \Phlix\Common\Fs\LibraryRootGuard::reset();
        }
    }

    /**
     * A CRLF-bearing book name must not be able to split the header — the
     * fallback slot replaces the control bytes and the ext slot percent-
     * encodes them. This is the same injection class the newsletter fix
     * guards; both slots stay on one line.
     */
    #[Test]
    public function testDownloadBookFilenameCannotBreakHeaderFraming(): void
    {
        $tempDir = sys_get_temp_dir() . '/phlix_test_' . uniqid();
        mkdir($tempDir, 0755, true);
        $bookPath = $tempDir . '/safe.epub';
        file_put_contents($bookPath, 'x');

        $this->itemRepo->method('findById')->willReturn([
            'id' => 'book-crlf',
            'name' => "Good\r\nX-Evil: yes",
            'type' => 'book',
            'path' => $bookPath,
            'metadata' => [],
        ]);

        $prevRoots = getenv('PHLIX_LIBRARY_ROOTS');
        putenv('PHLIX_LIBRARY_ROOTS=' . $tempDir);
        \Phlix\Common\Fs\LibraryRootGuard::reset();

        try {
            $response = $this->controller->downloadBook(new Request(), ['id' => 'book-crlf']);
            $disposition = $response->headers['Content-Disposition'] ?? '';

            $this->assertStringNotContainsString("\r", $disposition);
            $this->assertStringNotContainsString("\n", $disposition);
            $this->assertStringContainsString("UTF-8''Good%0D%0AX-Evil%3A%20yes.epub", $disposition);
        } finally {
            unlink($bookPath);
            rmdir($tempDir);
            if ($prevRoots === false) {
                putenv('PHLIX_LIBRARY_ROOTS');
            } else {
                putenv('PHLIX_LIBRARY_ROOTS=' . $prevRoots);
            }
            \Phlix\Common\Fs\LibraryRootGuard::reset();
        }
    }

    /**
     * Runs $fn against a downloadable in-library book fixture with the given
     * bytes, jailing its temp directory as the only library root.
     *
     * @param callable(string): void $fn Receives the absolute book path.
     */
    private function withDownloadFixture(string $bytes, string $name, string $ext, callable $fn): void
    {
        $tempDir = sys_get_temp_dir() . '/phlix_dl_' . uniqid();
        mkdir($tempDir, 0755, true);
        $bookPath = $tempDir . '/book.' . $ext;
        file_put_contents($bookPath, $bytes);

        $this->itemRepo->method('findById')->willReturn([
            'id' => 'book-stream',
            'name' => $name,
            'type' => 'book',
            'path' => $bookPath,
            'metadata' => [],
        ]);

        $prevRoots = getenv('PHLIX_LIBRARY_ROOTS');
        putenv('PHLIX_LIBRARY_ROOTS=' . $tempDir);
        \Phlix\Common\Fs\LibraryRootGuard::reset();

        try {
            $fn($bookPath);
        } finally {
            if (is_file($bookPath)) {
                unlink($bookPath);
            }
            rmdir($tempDir);
            if ($prevRoots === false) {
                putenv('PHLIX_LIBRARY_ROOTS');
            } else {
                putenv('PHLIX_LIBRARY_ROOTS=' . $prevRoots);
            }
            \Phlix\Common\Fs\LibraryRootGuard::reset();
        }
    }

    /**
     * Runs $fn against an in-library cover fixture written inside a jailed
     * temp directory (mirrors withDownloadFixture), with the book metadata
     * pointing cover_path at it.
     *
     * @param callable(string): void $fn Receives the absolute cover path.
     */
    private function withCoverFixture(string $bytes, string $ext, callable $fn): void
    {
        $tempDir = sys_get_temp_dir() . '/phlix_cover_' . uniqid();
        mkdir($tempDir, 0755, true);
        $coverPath = $tempDir . '/cover.' . $ext;
        file_put_contents($coverPath, $bytes);

        $this->itemRepo->method('findById')->willReturn([
            'id' => 'book-cover',
            'name' => 'Cover Book',
            'type' => 'book',
            'path' => $tempDir . '/book.epub',
            'metadata' => ['cover_path' => $coverPath],
        ]);

        $prevRoots = getenv('PHLIX_LIBRARY_ROOTS');
        putenv('PHLIX_LIBRARY_ROOTS=' . $tempDir);
        \Phlix\Common\Fs\LibraryRootGuard::reset();

        try {
            $fn($coverPath);
        } finally {
            if (is_file($coverPath)) {
                unlink($coverPath);
            }
            rmdir($tempDir);
            if ($prevRoots === false) {
                putenv('PHLIX_LIBRARY_ROOTS');
            } else {
                putenv('PHLIX_LIBRARY_ROOTS=' . $prevRoots);
            }
            \Phlix\Common\Fs\LibraryRootGuard::reset();
        }
    }

    /**
     * SRV-17 pin: the download is handed to the event-loop file sender
     * (withFile) — no book bytes are buffered into the Response body — and
     * once materialized the wire shape matches the old buffered reply exactly:
     * 200, same Content-Type, same Content-Disposition, Content-Length equal
     * to the file size, identical bytes.
     */
    public function testDownloadBookStreamsWithHeaderParityToBufferedShape(): void
    {
        $bytes = str_repeat("PDF\x00\xFF", 1000);
        $this->withDownloadFixture($bytes, 'Test Book', 'pdf', function (string $path) use ($bytes): void {
            $response = $this->controller->downloadBook(new Request(), ['id' => 'book-stream']);

            // Streamed, not buffered.
            $this->assertSame($path, $response->filePath);
            $this->assertSame(0, $response->fileOffset);
            $this->assertSame(0, $response->fileLength, 'a full GET must pass no window (no forced 206)');
            $this->assertSame('', $response->body);
            $this->assertArrayNotHasKey('Content-Range', $response->headers);

            $response->materializeFileWindow();

            $this->assertSame(200, $response->statusCode);
            $this->assertSame('application/pdf', $response->headers['Content-Type'] ?? null);
            $this->assertSame(
                "attachment; filename=\"Test Book.pdf\"; filename*=UTF-8''Test%20Book.pdf",
                $response->headers['Content-Disposition'] ?? null
            );
            $this->assertSame((string) strlen($bytes), $response->headers['Content-Length'] ?? null);
            $this->assertSame('bytes', $response->headers['Accept-Ranges'] ?? null);
            $this->assertArrayNotHasKey('Content-Range', $response->headers);
            $this->assertSame($bytes, $response->body);
        });
    }

    /**
     * SRV-17: a single byte-range resumes a download with a 206 window and
     * keeps the attachment disposition.
     */
    public function testDownloadBookHonoursByteRangeWith206(): void
    {
        $bytes = '0123456789abcdefghij';
        $this->withDownloadFixture($bytes, 'Ranged', 'epub', function (): void {
            $request = new Request();
            $request->headers['Range'] = 'bytes=5-9';

            $response = $this->controller->downloadBook($request, ['id' => 'book-stream'])
                ->materializeFileWindow();

            $this->assertSame(206, $response->statusCode);
            $this->assertSame('application/epub+zip', $response->headers['Content-Type'] ?? null);
            $this->assertStringStartsWith('attachment;', $response->headers['Content-Disposition'] ?? '');
            $this->assertSame('bytes 5-9/20', $response->headers['Content-Range'] ?? null);
            $this->assertSame('5', $response->headers['Content-Length'] ?? null);
            $this->assertSame('56789', $response->body);
        });
    }

    /**
     * SRV-17: a suffix range serves the tail of the file.
     */
    public function testDownloadBookHonoursSuffixRange(): void
    {
        $this->withDownloadFixture('0123456789', 'Tail', 'cbz', function (): void {
            $request = new Request();
            $request->headers['RANGE'] = 'bytes=-3';

            $response = $this->controller->downloadBook($request, ['id' => 'book-stream'])
                ->materializeFileWindow();

            $this->assertSame(206, $response->statusCode);
            $this->assertSame('bytes 7-9/10', $response->headers['Content-Range'] ?? null);
            $this->assertSame('789', $response->body);
        });
    }

    /**
     * SRV-17: a range starting past EOF is answered 416 with the unsatisfied
     * Content-Range, and no file is attached.
     */
    public function testDownloadBookUnsatisfiableRangeIs416(): void
    {
        $this->withDownloadFixture('0123456789', 'Short', 'epub', function (): void {
            $request = new Request();
            $request->headers['Range'] = 'bytes=50-60';

            $response = $this->controller->downloadBook($request, ['id' => 'book-stream']);

            $this->assertSame(416, $response->statusCode);
            $this->assertSame('bytes */10', $response->headers['Content-Range'] ?? null);
            $this->assertNull($response->filePath);
        });
    }

    /**
     * SRV-17 / RFC 7233 §3.2: a stale If-Range validator (the book changed
     * since the client's window was negotiated) ignores the Range and answers
     * the whole file 200; a matching validator keeps the 206.
     */
    public function testDownloadBookIfRangeValidatorGatesTheRange(): void
    {
        $this->withDownloadFixture('0123456789', 'Resume', 'epub', function (string $path): void {
            $stale = new Request();
            $stale->headers['Range'] = 'bytes=2-4';
            $stale->headers['If-Range'] = 'Thu, 01 Jan 1970 00:00:00 GMT';

            $response = $this->controller->downloadBook($stale, ['id' => 'book-stream'])
                ->materializeFileWindow();
            $this->assertSame(200, $response->statusCode);
            $this->assertSame('0123456789', $response->body);
            $this->assertArrayNotHasKey('Content-Range', $response->headers);

            $mtime = filemtime($path);
            $this->assertIsInt($mtime);
            $fresh = new Request();
            $fresh->headers['Range'] = 'bytes=2-4';
            $fresh->headers['If-Range'] = gmdate('D, d M Y H:i:s', $mtime) . ' GMT';

            $response = $this->controller->downloadBook($fresh, ['id' => 'book-stream'])
                ->materializeFileWindow();
            $this->assertSame(206, $response->statusCode);
            $this->assertSame('234', $response->body);
        });
    }
}
