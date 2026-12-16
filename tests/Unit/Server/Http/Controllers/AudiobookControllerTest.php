<?php

namespace Phlix\Tests\Unit\Server\Http\Controllers;

use PHPUnit\Framework\TestCase;
use Phlix\Common\Fs\LibraryRootGuard;
use Phlix\Media\Library\AudiobookLibraryManager;
use Phlix\Media\Library\AudiobookProgress;
use Phlix\Media\Library\ItemRepository;
use Phlix\Server\Http\Controllers\AudiobookController;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\Response;
use PHPUnit\Framework\MockObject\MockObject;

class AudiobookControllerTest extends TestCase
{
    private ?string $testMediaDir = null;

    /**
     * @return ItemRepository&MockObject
     */
    private function createMockItemRepo(): ItemRepository
    {
        return $this->createMock(ItemRepository::class);
    }

    /**
     * @return AudiobookLibraryManager&MockObject
     */
    private function createMockLibraryManager(): AudiobookLibraryManager
    {
        return $this->createMock(AudiobookLibraryManager::class);
    }

    /**
     * Creates a test audio file in an allowed media directory.
     * This ensures the file path passes validateMediaPath() security checks.
     *
     * validateMediaPath() requires the resolved path to live under one of
     * the well-known roots: /media/, /mnt/, /data/, /home/. We use the
     * current user's HOME so the test works on any host: dev workstations
     * (HOME=/home/<user>) and GitHub Actions runners (HOME=/home/runner)
     * both satisfy the /home/ prefix.
     */
    private function createTestAudioFile(string $filename, string $content): string
    {
        if ($this->testMediaDir === null) {
            $home = getenv('HOME');
            if ($home === false || $home === '' || !str_starts_with($home, '/home/')) {
                $this->markTestSkipped(
                    'HOME (' . ($home === false ? '<unset>' : $home) . ') is not under /home/, '
                    . 'so the test cannot satisfy validateMediaPath()\'s allowed roots.'
                );
            }
            $this->testMediaDir = rtrim($home, '/') . '/test_media_' . uniqid();
            mkdir($this->testMediaDir, 0755, true);
        }

        $path = $this->testMediaDir . '/' . $filename;
        file_put_contents($path, $content);

        return $path;
    }

    #[\Override]
    protected function tearDown(): void
    {
        parent::tearDown();

        // Clean up test media directory
        if ($this->testMediaDir !== null && is_dir($this->testMediaDir)) {
            $files = glob($this->testMediaDir . '/*') ?: [];
            foreach ($files as $file) {
                unlink($file);
            }
            rmdir($this->testMediaDir);
            $this->testMediaDir = null;
        }
    }

    public function testCanCreateAudiobookController(): void
    {
        $itemRepo = $this->createMockItemRepo();
        $libraryManager = $this->createMockLibraryManager();

        $controller = new AudiobookController($itemRepo, $libraryManager);

        $this->assertInstanceOf(AudiobookController::class, $controller);
    }

    public function testListAudiobooksReturnsJson(): void
    {
        $itemRepo = $this->createMockItemRepo();
        $libraryManager = $this->createMockLibraryManager();

        $itemRepo->method('getByLibrary')->willReturn([]);
        $itemRepo->method('searchFuzzy')->willReturn([]);

        $controller = new AudiobookController($itemRepo, $libraryManager);

        $request = new Request();
        $request->query = [];

        $response = $controller->listAudiobooks($request);

        $this->assertEquals(200, $response->statusCode);
        $this->assertStringContainsString('application/json', $response->headers['Content-Type'] ?? '');
    }

    public function testGetAudiobookReturnsJsonWithChapters(): void
    {
        $itemRepo = $this->createMockItemRepo();
        $libraryManager = $this->createMockLibraryManager();

        $itemRepo->method('findById')->willReturn([
            'id' => 'audiobook-123',
            'name' => 'Test Audiobook',
            'type' => 'audiobook',
            'path' => '/path/to/test.m4b',
            'metadata' => [
                'title' => 'Test Audiobook',
                'author' => 'Test Author',
                'narrator' => 'Test Narrator',
                'chapters' => [
                    ['title' => 'Chapter 1', 'start_ms' => 0, 'end_ms' => 300000, 'duration_ms' => 300000],
                    ['title' => 'Chapter 2', 'start_ms' => 300000, 'end_ms' => 600000, 'duration_ms' => 300000],
                ],
            ],
        ]);

        $controller = new AudiobookController($itemRepo, $libraryManager);

        $request = new Request();
        $response = $controller->getAudiobook($request, ['id' => 'audiobook-123']);

        $this->assertEquals(200, $response->statusCode);
        $this->assertStringContainsString('application/json', $response->headers['Content-Type'] ?? '');
    }

    public function testGetChaptersReturnsChapterList(): void
    {
        $itemRepo = $this->createMockItemRepo();
        $libraryManager = $this->createMockLibraryManager();

        $itemRepo->method('findById')->willReturn([
            'id' => 'audiobook-123',
            'name' => 'Test Audiobook',
            'type' => 'audiobook',
            'metadata' => [
                'chapters' => [
                    ['title' => 'Chapter 1', 'start_ms' => 0, 'end_ms' => 300000, 'duration_ms' => 300000],
                    ['title' => 'Chapter 2', 'start_ms' => 300000, 'end_ms' => 600000, 'duration_ms' => 300000],
                ],
            ],
        ]);

        $controller = new AudiobookController($itemRepo, $libraryManager);

        $request = new Request();
        $response = $controller->getChapters($request, ['id' => 'audiobook-123']);

        $this->assertEquals(200, $response->statusCode);
    }

    public function testGetProgressReturnsUserProgress(): void
    {
        $itemRepo = $this->createMockItemRepo();
        $libraryManager = $this->createMockLibraryManager();

        $progress = new AudiobookProgress(
            'audiobook-123',
            'user-456',
            10000,
            1,
            [0 => 300000],
            25.0,
            time()
        );

        $libraryManager->expects($this->once())
            ->method('getProgress')
            ->with('user-456', 'audiobook-123')
            ->willReturn($progress);

        $controller = new AudiobookController($itemRepo, $libraryManager);

        // M-6: identity arrives on the request — the old setUserId() seam had no
        // production caller, so this endpoint 401'd for every real signed-in user.
        $request = new Request();
        $request->userId = 'user-456';

        $response = $controller->getProgress($request, ['id' => 'audiobook-123']);

        $this->assertEquals(200, $response->statusCode);
    }

    public function testGetProgressRejectsAnonymous(): void
    {
        $itemRepo = $this->createMockItemRepo();
        $libraryManager = $this->createMockLibraryManager();

        $libraryManager->expects($this->never())->method('getProgress');

        $controller = new AudiobookController($itemRepo, $libraryManager);

        $response = $controller->getProgress(new Request(), ['id' => 'audiobook-123']);

        $this->assertEquals(401, $response->statusCode);
    }

    public function testSaveProgressAcceptsProgressPayload(): void
    {
        $itemRepo = $this->createMockItemRepo();
        $libraryManager = $this->createMockLibraryManager();

        $saved = null;
        $libraryManager->expects($this->once())
            ->method('saveProgress')
            ->with(
                'user-456',
                'audiobook-123',
                $this->callback(function (AudiobookProgress $progress) use (&$saved): bool {
                    $saved = $progress;
                    return true;
                })
            );

        $controller = new AudiobookController($itemRepo, $libraryManager);

        // M-6: the payload rides the canonical parsed $request->body (the old
        // $request->query['body'] read was never populated in production, so
        // every save silently stored ZEROES even when identity was present).
        $request = new Request();
        $request->userId = 'user-456';
        $request->body = [
            'position_ms' => 5000,
            'current_chapter_index' => 1,
            'completed_chapters' => [0 => 300000],
            'percent_complete' => 15.5,
        ];

        $response = $controller->saveProgress($request, ['id' => 'audiobook-123']);

        $this->assertEquals(200, $response->statusCode);
        $this->assertInstanceOf(AudiobookProgress::class, $saved);
        $this->assertSame(5000, $saved->position_ms);
        $this->assertSame(1, $saved->current_chapter_index);
        $this->assertSame([0 => 300000], $saved->completed_chapters);
        $this->assertSame(15.5, $saved->percent_complete);
    }

    public function testSaveProgressRejectsAnonymous(): void
    {
        $itemRepo = $this->createMockItemRepo();
        $libraryManager = $this->createMockLibraryManager();

        $libraryManager->expects($this->never())->method('saveProgress');

        $controller = new AudiobookController($itemRepo, $libraryManager);

        $request = new Request();
        $request->body = ['position_ms' => 5000];

        $response = $controller->saveProgress($request, ['id' => 'audiobook-123']);

        $this->assertEquals(401, $response->statusCode);
    }

    public function testStreamAudiobookResumesInChapter(): void
    {
        $itemRepo = $this->createMockItemRepo();
        $libraryManager = $this->createMockLibraryManager();

        $tempFile = $this->createTestAudioFile('test_audiobook_' . uniqid() . '.m4b', 'fake audio content');

        $itemRepo->method('findById')->willReturn([
            'id' => 'audiobook-123',
            'name' => 'Test Audiobook',
            'type' => 'audiobook',
            'path' => $tempFile,
            'metadata' => [
                'duration_ms' => 600000,
                'chapters' => [
                    ['title' => 'Chapter 1', 'start_ms' => 0, 'end_ms' => 300000],
                    ['title' => 'Chapter 2', 'start_ms' => 300000, 'end_ms' => 600000],
                ],
            ],
        ]);

        $controller = new AudiobookController($itemRepo, $libraryManager);

        $request = new Request();
        $request->query = [
            'chapter' => '1',
            'offset' => '5000',
        ];

        $response = $controller->streamAudiobook($request, ['id' => 'audiobook-123']);

        $this->assertEquals(200, $response->statusCode);
    }

    public function testGetAudiobookReturns404ForNonExistent(): void
    {
        $itemRepo = $this->createMockItemRepo();
        $libraryManager = $this->createMockLibraryManager();

        $itemRepo->method('findById')->willReturn(null);

        $controller = new AudiobookController($itemRepo, $libraryManager);

        $request = new Request();
        $response = $controller->getAudiobook($request, ['id' => 'non-existent']);

        $this->assertEquals(404, $response->statusCode);
    }

    public function testGetProgressReturns401WhenNotAuthenticated(): void
    {
        $itemRepo = $this->createMockItemRepo();
        $libraryManager = $this->createMockLibraryManager();

        $controller = new AudiobookController($itemRepo, $libraryManager);
        // Don't set user ID

        $request = new Request();
        $response = $controller->getProgress($request, ['id' => 'audiobook-123']);

        $this->assertEquals(401, $response->statusCode);
    }

    public function testStreamAudiobookReturnsRawBinaryNotBase64(): void
    {
        $itemRepo = $this->createMockItemRepo();
        $libraryManager = $this->createMockLibraryManager();

        $originalContent = 'raw audio binary data';
        $tempFile = $this->createTestAudioFile('test_audiobook_' . uniqid() . '.m4b', $originalContent);

        $itemRepo->method('findById')->willReturn([
            'id' => 'audiobook-123',
            'name' => 'Test Audiobook',
            'type' => 'audiobook',
            'path' => $tempFile,
            'metadata' => [
                'duration_ms' => 600000,
                'chapters' => [],
            ],
        ]);

        $controller = new AudiobookController($itemRepo, $libraryManager);

        $request = new Request();
        $response = $controller->streamAudiobook($request, ['id' => 'audiobook-123']);
        // withFile() streams lazily; materialize the deferred wire output
        // (status/headers/body window) exactly as the event loop / send() emit it.
        $response->materializeFileWindow();

        $this->assertEquals(200, $response->statusCode);
        $this->assertEquals($originalContent, $response->body);
        // Ensure it's NOT base64 encoded
        $this->assertNotEquals(base64_encode($originalContent), $response->body);
    }

    public function testStreamAudiobookSetsCorrectMimeType(): void
    {
        $itemRepo = $this->createMockItemRepo();
        $libraryManager = $this->createMockLibraryManager();

        $tempFile = $this->createTestAudioFile('test_audiobook_' . uniqid() . '.m4b', 'audio content');

        $itemRepo->method('findById')->willReturn([
            'id' => 'audiobook-123',
            'name' => 'Test Audiobook',
            'type' => 'audiobook',
            'path' => $tempFile,
            'metadata' => [
                'duration_ms' => 600000,
                'chapters' => [],
            ],
        ]);

        $controller = new AudiobookController($itemRepo, $libraryManager);

        $request = new Request();
        $response = $controller->streamAudiobook($request, ['id' => 'audiobook-123']);

        $this->assertEquals(200, $response->statusCode);
        $this->assertArrayHasKey('Content-Type', $response->headers);
        $this->assertEquals('audio/mp4', $response->headers['Content-Type']);
    }

    public function testStreamAudiobookSupportsRangeRequests(): void
    {
        $itemRepo = $this->createMockItemRepo();
        $libraryManager = $this->createMockLibraryManager();

        $originalContent = '0123456789ABCDEF'; // 16 bytes
        $tempFile = $this->createTestAudioFile('test_audiobook_' . uniqid() . '.m4b', $originalContent);

        $itemRepo->method('findById')->willReturn([
            'id' => 'audiobook-123',
            'name' => 'Test Audiobook',
            'type' => 'audiobook',
            'path' => $tempFile,
            'metadata' => [
                'duration_ms' => 600000,
                'chapters' => [],
            ],
        ]);

        $controller = new AudiobookController($itemRepo, $libraryManager);

        // Request bytes 5-10 (partial content)
        $request = new Request();
        $request->headers['Range'] = 'bytes=5-10';

        $response = $controller->streamAudiobook($request, ['id' => 'audiobook-123']);
        $response->materializeFileWindow();

        $this->assertEquals(206, $response->statusCode); // Partial content
        $this->assertEquals('56789A', $response->body); // bytes 5-10
        $this->assertArrayHasKey('Content-Range', $response->headers);
        $this->assertEquals('bytes 5-10/16', $response->headers['Content-Range']);
    }

    /**
     * Regression: a Range header stored UNDER THE UPPER-CASE "RANGE" key —
     * the way Request::parseHeaders() / collectHeadersFromWorkerman() actually
     * store it in production — must still drive the 206 partial-content path.
     *
     * Before the fix, streamAudiobook() read $request->headers['Range'] (mixed
     * case) directly, which never matched the upper-cased stored key, so real
     * range requests silently fell through to a full 200. The fix reads via
     * Request::getHeader('Range'), which is case-insensitive.
     */
    public function testStreamAudiobookHonorsUpperCaseRangeHeaderKey(): void
    {
        $itemRepo = $this->createMockItemRepo();
        $libraryManager = $this->createMockLibraryManager();

        $originalContent = '0123456789ABCDEF'; // 16 bytes
        $tempFile = $this->createTestAudioFile('test_audiobook_' . uniqid() . '.m4b', $originalContent);

        $itemRepo->method('findById')->willReturn([
            'id' => 'audiobook-123',
            'name' => 'Test Audiobook',
            'type' => 'audiobook',
            'path' => $tempFile,
            'metadata' => [
                'duration_ms' => 600000,
                'chapters' => [],
            ],
        ]);

        $controller = new AudiobookController($itemRepo, $libraryManager);

        // Mirror production storage: parseHeaders() upper-cases header keys,
        // so the Range header lives under "RANGE", not "Range".
        $request = new Request();
        $request->headers['RANGE'] = 'bytes=5-10';

        $response = $controller->streamAudiobook($request, ['id' => 'audiobook-123']);
        $response->materializeFileWindow();

        $this->assertEquals(206, $response->statusCode); // Partial content, not 200
        $this->assertEquals('56789A', $response->body); // bytes 5-10
        $this->assertArrayHasKey('Content-Range', $response->headers);
        $this->assertEquals('bytes 5-10/16', $response->headers['Content-Range']);
    }

    public function testStreamAudiobookAcceptRangesHeader(): void
    {
        $itemRepo = $this->createMockItemRepo();
        $libraryManager = $this->createMockLibraryManager();

        $tempFile = $this->createTestAudioFile('test_audiobook_' . uniqid() . '.mp3', 'audio content');

        $itemRepo->method('findById')->willReturn([
            'id' => 'audiobook-123',
            'name' => 'Test Audiobook',
            'type' => 'audiobook',
            'path' => $tempFile,
            'metadata' => [
                'duration_ms' => 600000,
                'chapters' => [],
            ],
        ]);

        $controller = new AudiobookController($itemRepo, $libraryManager);

        $request = new Request();
        $response = $controller->streamAudiobook($request, ['id' => 'audiobook-123']);

        $this->assertEquals(200, $response->statusCode);
        $this->assertArrayHasKey('Accept-Ranges', $response->headers);
        $this->assertEquals('bytes', $response->headers['Accept-Ranges']);
        $this->assertEquals('audio/mpeg', $response->headers['Content-Type']);
    }

    /**
     * Serves $path as the stored path of a found audiobook through the real
     * controller, so a case exercises the path jail rather than the lookup.
     */
    private function streamAsAudiobook(string $itemId, string $name, string $path): Response
    {
        $itemRepo = $this->createMockItemRepo();
        $itemRepo->method('findById')->willReturn([
            'id' => $itemId,
            'name' => $name,
            'type' => 'audiobook',
            'path' => $path,
            'metadata' => ['duration_ms' => 1000, 'chapters' => []],
        ]);

        $controller = new AudiobookController($itemRepo, $this->createMockLibraryManager());

        return $controller->streamAudiobook(new Request(), ['id' => $itemId]);
    }

    /**
     * S453 — the case used to plant its "outside" file in the system temp dir and
     * rely on {@see LibraryRootGuard}'s hardcoded `/home` fallback root to keep it
     * outside. That premise is host-shaped rather than code-shaped: with `TMPDIR`
     * under `/home/...` the planted file lands INSIDE the fallback jail, the guard
     * answers true, and the controller serves it — so the expected refusal becomes
     * a 200 and the traversal pin silently inverts. CI never saw it because its
     * `HOME=/home/runner` shares the prefix. The raw path also hardcoded the
     * username `my`.
     *
     * Both sides of the pair are now built inside one directory this test owns, and
     * the jail is pinned explicitly via `PHLIX_LIBRARY_ROOTS` + {@see LibraryRootGuard::reset()}
     * — the guard's own documented test seam, the one `PhotoControllerTest` and
     * `BookControllerTest` already use — so no host layout can move the secret file
     * inside the jail. The asserted semantics are unchanged in substance: a path that
     * merely CONTAINS the jail root as a substring while resolving outside it is
     * refused, and the secret bytes are never served.
     */
    public function testStreamAudiobookRejectsPathTraversalEscapingRoot(): void
    {
        $baseDir = sys_get_temp_dir() . '/phlix_s453_' . uniqid();
        $libraryDir = $baseDir . '/library';
        $outsideDir = $baseDir . '/outside';
        $legitFile = $libraryDir . '/book.m4b';
        $secretFile = $outsideDir . '/secret.m4b';
        // Read before the try: `getenv()` can neither fail nor leave anything behind, and
        // keeping it out of the guarded block means `finally` never sees an unset variable.
        $previousRoots = getenv('PHLIX_LIBRARY_ROOTS');
        $jailPinned = false;

        // Everything from the first mkdir onwards is guarded, so a failed premise assertion
        // cannot leave a `phlix_s453_*` tree behind for the zero-residue census to point at
        // on top of the real diagnosis.
        try {
            mkdir($libraryDir, 0755, true);
            mkdir($outsideDir, 0755, true);
            file_put_contents($legitFile, 'legitimate audiobook bytes');
            file_put_contents($secretFile, 'should never be served');

            // A path that *contains* the jail root as a substring — exactly the shape the
            // old str_contains() allowlist admitted — but realpath()s into its sibling
            // `outside/` directory. No username, no assumption about where the temp dir
            // lives: the escape is built from the same $baseDir as the jail.
            $traversalPath = $libraryDir . '/../outside/secret.m4b';
            $this->assertNotFalse(realpath($traversalPath));
            $this->assertSame(
                realpath($secretFile),
                realpath($traversalPath),
                'the fixture must resolve to the outside file, not to anything inside the jail'
            );

            putenv('PHLIX_LIBRARY_ROOTS=' . $libraryDir);
            $jailPinned = true;
            LibraryRootGuard::reset();

            // Positive control: with the jail pinned, a genuinely in-root file must be
            // served. Without it, a guard mutated to refuse everything would pass this
            // case as happily as one that admits an escape.
            $served = $this->streamAsAudiobook('audiobook-ok', 'Book', $legitFile);
            $this->assertSame(200, $served->statusCode);

            $response = $this->streamAsAudiobook('audiobook-evil', 'Evil', $traversalPath);

            // realpath() resolves $traversalPath to $secretFile (outside the pinned
            // root), so validateMediaPath() must reject it.
            $this->assertContains(
                $response->statusCode,
                [403, 404],
                'Traversal escaping the allowed roots must be rejected (403), '
                    . 'or 404 if the resolved path is not reachable at all.'
            );
            $this->assertNotEquals(200, $response->statusCode);
            $this->assertNotEquals(206, $response->statusCode);
            $this->assertStringNotContainsString('should never be served', $response->body);
        } finally {
            // Only what this case actually changed gets put back: if the fixture failed
            // before the jail was pinned, the environment and the guard were never touched.
            if ($jailPinned) {
                if ($previousRoots === false) {
                    putenv('PHLIX_LIBRARY_ROOTS');
                } else {
                    putenv('PHLIX_LIBRARY_ROOTS=' . $previousRoots);
                }
                LibraryRootGuard::reset();
            }

            foreach ([$legitFile, $secretFile] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            foreach ([$libraryDir, $outsideDir, $baseDir] as $dir) {
                if (is_dir($dir)) {
                    rmdir($dir);
                }
            }
        }
    }

    /**
     * E-17 shape-equality pin for the guard consolidation: the controller used
     * to answer "missing file" from a bare file_exists() probe and "escaping
     * file" from LibraryRootGuard with the SAME 404 body; the guard alone now
     * covers both arms. This test is green before AND after the change by
     * design — its whole point is that missing-in-root, missing-outside-root
     * and empty path are indistinguishable at the wire (byte-identical 404),
     * so removing the probe cannot alter any observable output.
     */
    public function testStreamAudiobookMissingAndEmptyPathsShareThe404Shape(): void
    {
        $baseDir = sys_get_temp_dir() . '/phlix_e17_missing_' . uniqid();
        $libraryDir = $baseDir . '/library';
        $previousRoots = getenv('PHLIX_LIBRARY_ROOTS');

        try {
            $this->assertNotFalse(mkdir($libraryDir, 0o755, true));
            putenv('PHLIX_LIBRARY_ROOTS=' . $libraryDir);
            LibraryRootGuard::reset();

            $cases = [
                'missing inside root'  => $libraryDir . '/absent.m4b',
                'missing outside root' => $baseDir . '/absent.m4b',
                'empty path'           => '',
            ];
            foreach ($cases as $label => $path) {
                $response = $this->streamAsAudiobook('audiobook-missing', 'Missing', $path);
                $this->assertSame(404, $response->statusCode, $label);
                /** @var array<array-key, mixed> $body */
                $body = json_decode($response->body, true);
                $this->assertSame('Audiobook not found', $body['error'] ?? null, $label);
            }
        } finally {
            putenv($previousRoots === false ? 'PHLIX_LIBRARY_ROOTS' : 'PHLIX_LIBRARY_ROOTS=' . $previousRoots);
            LibraryRootGuard::reset();
            @rmdir($libraryDir);
            @rmdir($baseDir);
        }
    }

    public function testStreamAudiobookReturnsCompleteFileWithoutRange(): void
    {
        $itemRepo = $this->createMockItemRepo();
        $libraryManager = $this->createMockLibraryManager();

        // Build a fixture larger than the controller's STREAM_CHUNK_BYTES
        // (256 KiB) so a chunk-loop or any per-read cap that truncated the body
        // would be caught here. ~300 KiB of deterministic bytes.
        $originalContent = str_repeat('PhlixAudiobookChunk', 16000); // 19 * 16000 = 304000 bytes
        $expectedSize = strlen($originalContent);
        $this->assertGreaterThan(256 * 1024, $expectedSize, 'Fixture must exceed the stream chunk size');

        $tempFile = $this->createTestAudioFile('test_audiobook_full_' . uniqid() . '.m4b', $originalContent);

        $itemRepo->method('findById')->willReturn([
            'id' => 'audiobook-123',
            'name' => 'Test Audiobook',
            'type' => 'audiobook',
            'path' => $tempFile,
            'metadata' => [
                'duration_ms' => 600000,
                'chapters' => [],
            ],
        ]);

        $controller = new AudiobookController($itemRepo, $libraryManager);

        // No Range header => must return the COMPLETE file.
        $request = new Request();
        $response = $controller->streamAudiobook($request, ['id' => 'audiobook-123']);
        $response->materializeFileWindow();

        $this->assertEquals(200, $response->statusCode);
        // Content-Length must equal the full file size...
        $this->assertEquals((string) $expectedSize, $response->headers['Content-Length'] ?? '');
        // ...and the body must actually contain that many bytes (no truncation).
        $this->assertEquals($expectedSize, strlen($response->body));
        $this->assertEquals($originalContent, $response->body);
    }

    public function testStreamAudiobookServesFullRequestedRangeLargerThanChunk(): void
    {
        $itemRepo = $this->createMockItemRepo();
        $libraryManager = $this->createMockLibraryManager();

        // Fixture larger than STREAM_CHUNK_BYTES; request a range that also
        // exceeds it, to prove ranged requests are not silently shrunk.
        $originalContent = str_repeat('R', 600 * 1024); // 600 KiB
        $fileSize = strlen($originalContent);
        $tempFile = $this->createTestAudioFile('test_audiobook_range_' . uniqid() . '.m4b', $originalContent);

        $itemRepo->method('findById')->willReturn([
            'id' => 'audiobook-123',
            'name' => 'Test Audiobook',
            'type' => 'audiobook',
            'path' => $tempFile,
            'metadata' => [
                'duration_ms' => 600000,
                'chapters' => [],
            ],
        ]);

        $controller = new AudiobookController($itemRepo, $libraryManager);

        $start = 1000;
        $end = $fileSize - 1; // request to EOF, a range > chunk size
        $request = new Request();
        $request->headers['Range'] = "bytes={$start}-{$end}";

        $response = $controller->streamAudiobook($request, ['id' => 'audiobook-123']);
        $response->materializeFileWindow();

        $expectedLength = $end - $start + 1;
        $this->assertEquals(206, $response->statusCode);
        $this->assertEquals((string) $expectedLength, $response->headers['Content-Length'] ?? '');
        $this->assertEquals($expectedLength, strlen($response->body));
        $this->assertEquals("bytes {$start}-{$end}/{$fileSize}", $response->headers['Content-Range'] ?? '');
        $this->assertEquals(substr($originalContent, $start), $response->body);
    }

    public function testStreamAudiobookReturns416ForUnsatisfiableRange(): void
    {
        $itemRepo = $this->createMockItemRepo();
        $libraryManager = $this->createMockLibraryManager();

        $tempFile = $this->createTestAudioFile('test_audiobook_' . uniqid() . '.m4b', 'short content');

        $itemRepo->method('findById')->willReturn([
            'id' => 'audiobook-123',
            'name' => 'Test Audiobook',
            'type' => 'audiobook',
            'path' => $tempFile,
            'metadata' => [
                'duration_ms' => 600000,
                'chapters' => [],
            ],
        ]);

        $controller = new AudiobookController($itemRepo, $libraryManager);

        // Request range beyond file size
        $request = new Request();
        $request->headers['Range'] = 'bytes=100-200';

        $response = $controller->streamAudiobook($request, ['id' => 'audiobook-123']);

        $this->assertEquals(416, $response->statusCode);
    }

    public function testGetAudiobookMintsVerifiableStreamUrl(): void
    {
        $itemRepo = $this->createMockItemRepo();
        $libraryManager = $this->createMockLibraryManager();
        $itemRepo->method('findById')->willReturn([
            'id' => 'audiobook-123',
            'name' => 'Test Audiobook',
            'type' => 'audiobook',
            'path' => '/path/to/test.m4b',
            'metadata' => ['chapters' => []],
        ]);
        $controller = new AudiobookController($itemRepo, $libraryManager);

        $response = $controller->getAudiobook(new Request(), ['id' => 'audiobook-123']);
        /** @var array{audiobook: array{stream_url: string}} $body */
        $body = json_decode($response->body, true);

        $signer = \Phlix\Auth\SignedUrl::fromEnv();
        $this->assertArrayHasKey('stream_url', $body['audiobook']);
        parse_str((string) parse_url((string) $body['audiobook']['stream_url'], PHP_URL_QUERY), $q);
        /** @var array<string, string> $q */
        $this->assertTrue(
            $signer->verify('/api/v1/audiobooks/audiobook-123/stream', (string) ($q['exp'] ?? ''), (string) ($q['sig'] ?? '')),
            'stream_url must be a verifiable signed URL',
        );
    }
}
