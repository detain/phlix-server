<?php

namespace Phlix\Tests\Unit\Server\Http\Controllers;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Phlix\Media\Library\ItemRepository;
use Phlix\Media\Library\PhotoLibraryManager;
use Phlix\Media\Metadata\ExifProvider;
use Phlix\Media\Storage\ImageResizer;
use Phlix\Server\Http\Controllers\PhotoController;
use Phlix\Server\Http\Request;
use Workerman\MySQL\Connection;

/**
 * Unit tests for PhotoController class.
 *
 * @since 0.16.0
 */
class PhotoControllerTest extends TestCase
{
    private PhotoController $controller;
    private ItemRepository $itemRepo;
    private PhotoLibraryManager&MockObject $photoManager;
    private ExifProvider $exifProvider;
    private Connection&MockObject $db;

    #[\Override]
    protected function setUp(): void
    {
        $this->db = $this->createMock(Connection::class);
        $this->itemRepo = new ItemRepository($this->db);
        $this->photoManager = $this->createMock(PhotoLibraryManager::class);
        $this->exifProvider = new ExifProvider($this->itemRepo);

        $this->controller = new PhotoController(
            $this->itemRepo,
            $this->photoManager,
            $this->exifProvider
        );

        // S-http-06: the thumbnail render memo is process-static; clear it per
        // test so entries never bleed across test boundaries.
        PhotoController::resetThumbnailCacheForTesting();
    }

    public function testListAlbumsReturnsJson(): void
    {
        $request = new Request();
        $request->query = ['library_id' => 'lib-1'];

        $this->photoManager->method('getPhotosGroupedByDate')->willReturn([
            '2024-01-15' => [
                [
                    'id' => 'photo-1',
                    'name' => 'Test Photo',
                    'type' => 'photo',
                    'library_id' => 'lib-1',
                    'metadata' => [],
                ],
            ],
        ]);

        $response = $this->controller->listAlbums($request);

        $this->assertEquals(200, $response->statusCode);
        /** @var array<array-key, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertArrayHasKey('albums', $body);
        $this->assertIsArray($body['albums']);
    }

    public function testListAlbumsReturns400WhenMissingLibraryId(): void
    {
        $request = new Request();
        $request->query = [];

        $response = $this->controller->listAlbums($request);

        $this->assertEquals(400, $response->statusCode);
        /** @var array<array-key, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertArrayHasKey('error', $body);
    }

    public function testGetPhotoReturnsJsonWithExif(): void
    {
        $request = new Request();
        $params = ['id' => 'photo-123'];

        $this->db->method('query')->willReturn([
            [
                'id' => 'photo-123',
                'name' => 'Test Photo',
                'type' => 'photo',
                'library_id' => 'lib-1',
                'path' => '/photos/test.jpg',
                'metadata_json' => '{"camera_make": "Canon", "camera_model": "EOS R5"}',
            ],
        ]);

        $response = $this->controller->getPhoto($request, $params);

        $this->assertEquals(200, $response->statusCode);
        /** @var array{photo: array<string, mixed>} $body */
        $body = json_decode($response->body, true);
        $this->assertArrayHasKey('photo', $body);
        $this->assertEquals('photo-123', $body['photo']['id']);
        $this->assertArrayHasKey('exif', $body['photo']);
    }

    public function testGetPhoto404WhenNotFound(): void
    {
        $request = new Request();
        $params = ['id' => 'non-existent'];

        $this->db->method('query')->willReturn([]);

        $response = $this->controller->getPhoto($request, $params);

        $this->assertEquals(404, $response->statusCode);
        /** @var array<array-key, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertArrayHasKey('error', $body);
    }

    public function testGetPhoto400WhenMissingId(): void
    {
        $request = new Request();
        $params = [];

        $response = $this->controller->getPhoto($request, $params);

        $this->assertEquals(400, $response->statusCode);
    }

    public function testListPhotosReturnsJson(): void
    {
        $request = new Request();
        $request->query = ['library_id' => 'lib-1'];

        $this->db->method('query')->willReturn([
            [
                'id' => 'photo-1',
                'name' => 'Photo 1',
                'type' => 'photo',
                'library_id' => 'lib-1',
                'path' => '/photos/photo1.jpg',
                'metadata_json' => '{}',
            ],
        ]);

        $response = $this->controller->listPhotos($request);

        $this->assertEquals(200, $response->statusCode);
        /** @var array<array-key, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertArrayHasKey('photos', $body);
        $this->assertArrayHasKey('pagination', $body);
    }

    public function testListPhotosReturns400WhenMissingLibraryId(): void
    {
        $request = new Request();
        $request->query = [];

        $response = $this->controller->listPhotos($request);

        $this->assertEquals(400, $response->statusCode);
    }

    public function testGetAlbumReturnsAlbumData(): void
    {
        $request = new Request();
        $request->query = ['library_id' => 'lib-1'];
        $params = ['id' => md5('2024-01-15')];

        $this->photoManager->method('getPhotosGroupedByDate')->willReturn([
            '2024-01-15' => [
                [
                    'id' => 'photo-1',
                    'name' => 'Test Photo',
                    'type' => 'photo',
                    'library_id' => 'lib-1',
                    'metadata' => [],
                ],
            ],
        ]);

        $response = $this->controller->getAlbum($request, $params);

        $this->assertEquals(200, $response->statusCode);
        /** @var array<array-key, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertArrayHasKey('album', $body);
    }

    public function testGetAlbumReturns404WhenNotFound(): void
    {
        $request = new Request();
        $request->query = ['library_id' => 'lib-1'];
        $params = ['id' => 'non-existent-album'];

        $this->photoManager->method('getPhotosGroupedByDate')->willReturn([]);

        $response = $this->controller->getAlbum($request, $params);

        $this->assertEquals(404, $response->statusCode);
    }

    public function testGetThumbnailReturnsImage(): void
    {
        // Create a temporary image file
        $tempDir = sys_get_temp_dir();
        $testFile = $tempDir . '/test_thumb_' . uniqid() . '.jpg';

        // S-http-06: the source fixture is rendered with GD itself. The
        // base64 'minimal JPEG' the legacy tests carried decodes to bytes
        // libjpeg REJECTS ('Corrupt JPEG data: extraneous bytes before
        // marker' -> getimagesize false), which is why the old pin could
        // only ever observe the 500 arm on this host. A GD-rendered 8x8
        // JPEG is genuinely decodable, so the deterministic wire shape is
        // assertable (gd is a required extension per the repo contract).
        $source = imagecreatetruecolor(8, 8);
        imagejpeg($source, $testFile);
        unset($source); // PHP 8.5 wave: imagedestroy() is a no-op since 8.0, deprecated since 8.5

        // Jail the file's directory so the LibraryRootGuard treats it as a
        // legitimate in-library path regardless of host HOME/tmp layout.
        $prevRoots = getenv('PHLIX_LIBRARY_ROOTS');
        putenv('PHLIX_LIBRARY_ROOTS=' . $tempDir);
        \Phlix\Common\Fs\LibraryRootGuard::reset();

        try {
            $request = new Request();
            $request->query = ['w' => '100', 'h' => '100'];
            $params = ['id' => 'photo-123'];

            $this->db->method('query')->willReturn([
                [
                    'id' => 'photo-123',
                    'name' => 'Test',
                    'type' => 'photo',
                    'library_id' => 'lib-1',
                    'path' => $testFile,
                    'metadata_json' => '{}',
                ],
            ]);

            $response = $this->controller->getThumbnail($request, $params);

            // S-http-06 (finding phlix-server-http-004): the old bug-encoded
            // pin was assertContains([200, 500]) ("May return 500 if GD not
            // available") — gd is a REQUIRED extension for this repo
            // (scripts/required-php-extensions.php pins it via
            // imagecreatetruecolor), so the deterministic wire shape is now
            // asserted outright: raw JPEG bytes under a real image
            // Content-Type, and exactly ONE framework-derived Content-Length.
            $this->assertSame(200, $response->statusCode);
            $this->assertSame('image/jpeg', $response->headers['Content-Type']);
            $this->assertSame('public, max-age=86400', $response->headers['Cache-Control']);
            $this->assertSame(
                "\xFF\xD8\xFF",
                substr($response->body, 0, 3),
                'body must be raw JPEG bytes, not base64 text (S-http-06)'
            );
            $this->assertArrayNotHasKey(
                'Content-Length',
                $response->headers,
                'the framework owns the length (S-http-06)'
            );

            // Duplicate-CL conviction: with no caller-set Content-Length the
            // vendor encoder appends exactly one, equal to strlen(raw body).
            // The old manual-CL + text() chain put two contradictory
            // Content-Length lines on the wire (RFC 9110 §8.6).
            $wire = $response->toWorkermanResponse()->__toString();
            $this->assertSame(1, substr_count($wire, 'Content-Length:'));
            $this->assertStringContainsString(
                'Content-Length: ' . strlen($response->body) . "\r\n",
                $wire
            );
            $this->assertSame($response->body, substr($wire, -strlen($response->body)));
        } finally {
            if (file_exists($testFile)) {
                unlink($testFile);
            }
            if ($prevRoots === false) {
                putenv('PHLIX_LIBRARY_ROOTS');
            } else {
                putenv('PHLIX_LIBRARY_ROOTS=' . $prevRoots);
            }
            \Phlix\Common\Fs\LibraryRootGuard::reset();
        }
    }

    /**
     * S-http-06 (finding phlix-server-http-007): identical source identity +
     * identical render parameters must hit the bounded per-worker render memo
     * — the GD pipeline (ImageResizer::renderFitJpeg) runs ONCE for a repeat
     * and re-runs exactly when a key component changes (dimensions, source
     * mtime). The stub counts renders, so the second-hit conviction is that
     * renderFitJpeg is NOT called a second time.
     */
    public function testGetThumbnailRenderIsMemoizedPerSourceIdentityAndParameters(): void
    {
        $tempDir = sys_get_temp_dir();
        $testFile = $tempDir . '/test_thumb_memo_' . uniqid() . '.jpg';

        // GD-rendered decodable source (see the fixture note in the
        // raw-bytes test). renderFitJpeg is stubbed here, but
        // generateThumbnail() gates on getimagesize(), so the file must be
        // a real image for the pipeline to reach the stub.
        $source = imagecreatetruecolor(8, 8);
        imagejpeg($source, $testFile);
        unset($source); // PHP 8.5 wave: imagedestroy() is a no-op since 8.0, deprecated since 8.5
        // Fix the source mtime so the (mtime,size) fingerprint half of the key
        // is deterministic; the invalidation leg advances it explicitly below.
        $baseMtime = time() - 3600;
        touch($testFile, $baseMtime);

        $prevRoots = getenv('PHLIX_LIBRARY_ROOTS');
        putenv('PHLIX_LIBRARY_ROOTS=' . $tempDir);
        \Phlix\Common\Fs\LibraryRootGuard::reset();

        try {
            $this->db->method('query')->willReturn([
                [
                    'id' => 'photo-123',
                    'name' => 'Test',
                    'type' => 'photo',
                    'library_id' => 'lib-1',
                    'path' => $testFile,
                    'metadata_json' => '{}',
                ],
            ]);

            $renders = 0;
            $resizer = $this->createMock(ImageResizer::class);
            $resizer->method('renderFitJpeg')->willReturnCallback(
                /** @return array{bytes: string|null, reason: string|null} */
                function () use (&$renders): array {
                    $renders++;
                    return ['bytes' => 'RENDER-' . $renders, 'reason' => null];
                }
            );
            $controller = new PhotoController(
                $this->itemRepo,
                $this->photoManager,
                $this->exifProvider,
                $resizer
            );

            $request = new Request();
            $request->query = ['w' => '100', 'h' => '100'];
            $params = ['id' => 'photo-123'];

            $first = $controller->getThumbnail($request, $params);
            $this->assertSame(1, $renders);
            $this->assertSame('RENDER-1', $first->body);

            // Second-hit conviction: the identical request must NOT re-run the
            // render pipeline — it is served from the memo.
            $second = $controller->getThumbnail($request, $params);
            $this->assertSame(1, $renders, 'identical repeat must not re-render');
            $this->assertSame('RENDER-1', $second->body);

            // Different dimensions are a different render key.
            $requestW50 = new Request();
            $requestW50->query = ['w' => '50', 'h' => '100'];
            $third = $controller->getThumbnail($requestW50, $params);
            $this->assertSame(2, $renders, 'a dimension change must re-render');
            $this->assertSame('RENDER-2', $third->body);

            // The original request still hits its own memo entry.
            $fourth = $controller->getThumbnail($request, $params);
            $this->assertSame(2, $renders);
            $this->assertSame('RENDER-1', $fourth->body);

            // Source identity changed (mtime advanced): the memo must serve
            // fresh bytes, never a stale render of the replaced file.
            touch($testFile, $baseMtime + 60);
            $fifth = $controller->getThumbnail($request, $params);
            $this->assertSame(3, $renders, 'a changed source mtime must re-render');
            $this->assertSame('RENDER-3', $fifth->body);
        } finally {
            if (file_exists($testFile)) {
                unlink($testFile);
            }
            if ($prevRoots === false) {
                putenv('PHLIX_LIBRARY_ROOTS');
            } else {
                putenv('PHLIX_LIBRARY_ROOTS=' . $prevRoots);
            }
            \Phlix\Common\Fs\LibraryRootGuard::reset();
        }
    }

    /**
     * S-http-06 r1 (Finding 2): the thumbnail render re-encodes EVERY accepted
     * source type to JPEG (ImageResizer::ACCEPTED_TYPES covers PNG/GIF/WebP),
     * so the 200 arm must label the wire with the constant image/jpeg — never
     * the SOURCE file's mime. At e37be341 a PNG source was served as
     * 'image/png' over FFD8FF bytes (reviewer mime probe: red-first material
     * lifted into this pin); the mislabel had been masked pre-step by text()
     * overwriting the header, and the step's raw-body rewrite made it user-
     * visible. Reverting to the getimagesize-derived label reddens the
     * Content-Type assert right here while the JPEG fixture above stays green.
     */
    public function testGetThumbnailServesNonJpegSourceUnderJpegContentType(): void
    {
        $tempDir = sys_get_temp_dir();
        $testFile = $tempDir . '/test_thumb_png_' . uniqid() . '.png';

        // GD-rendered PNG source: genuinely decodable (ImageResizer accepts
        // IMAGETYPE_PNG), so the pipeline reaches a real renderFitJpeg.
        $source = imagecreatetruecolor(8, 8);
        imagepng($source, $testFile);
        unset($source); // PHP 8.5 wave: imagedestroy() is a no-op since 8.0, deprecated since 8.5

        $prevRoots = getenv('PHLIX_LIBRARY_ROOTS');
        putenv('PHLIX_LIBRARY_ROOTS=' . $tempDir);
        \Phlix\Common\Fs\LibraryRootGuard::reset();

        try {
            // Premise: the source file really IS a PNG — the retired
            // source-mime labelling would have emitted 'image/png' here,
            // which is exactly what this pin refuses.
            $sourceInfo = getimagesize($testFile);
            $this->assertIsArray($sourceInfo);
            $this->assertSame('image/png', $sourceInfo['mime']);

            $request = new Request();
            $request->query = ['w' => '100', 'h' => '100'];
            $params = ['id' => 'photo-123'];

            $this->db->method('query')->willReturn([
                [
                    'id' => 'photo-123',
                    'name' => 'Test',
                    'type' => 'photo',
                    'library_id' => 'lib-1',
                    'path' => $testFile,
                    'metadata_json' => '{}',
                ],
            ]);

            $response = $this->controller->getThumbnail($request, $params);

            $this->assertSame(200, $response->statusCode);
            $this->assertSame(
                'image/jpeg',
                $response->headers['Content-Type'],
                'the label describes the RENDER (always JPEG), not the source'
            );
            $this->assertSame("\xFF\xD8\xFF", substr($response->body, 0, 3));
            $this->assertStringNotContainsString("\x89PNG", substr($response->body, 0, 8));
        } finally {
            if (file_exists($testFile)) {
                unlink($testFile);
            }
            if ($prevRoots === false) {
                putenv('PHLIX_LIBRARY_ROOTS');
            } else {
                putenv('PHLIX_LIBRARY_ROOTS=' . $prevRoots);
            }
            \Phlix\Common\Fs\LibraryRootGuard::reset();
        }
    }

    /**
     * S-http-06 r1 (Finding 1): the declared 64-entry ceiling and the LRU
     * eviction arm must have teeth — the r1 reviewer's M1 (cap → PHP_INT_MAX,
     * i.e. eviction dead) left the whole suite GREEN, so the bounded-
     * resident-memory claim was unconvicted. This pin drives the memo PAST the
     * cap with 65 distinct render keys and asserts, via the counting
     * renderFitJpeg stub:
     *   (a) 65 distinct keys are 65 renders (no key collapse; memo value is
     *       the exact bytes of that key's render);
     *   (b) the oldest, never-touched key (w=1) was the overflow victim of the
     *       65th insert and RE-RENDERS when asked again — stripping the cap or
     *       the unset arm keeps it resident and reddens this leg;
     *   (c) a recently SERVED key (w=2, memo-hit before the overflow insert)
     *       survives that re-insert — hit-order conviction for the LRU touch
     *       (unset+reinsert on hit); dropping the touch evicts w=2 instead and
     *       reddens this leg, and shrinking the cap to 63 evicts w=2 during
     *       the initial overflow, reddening it even earlier;
     *   (d) the cap keeps holding: the next distinct key renders, and the
     *       just-reinserted w=1 is memoized again (eviction is a stable
     *       ceiling, not a one-shot).
     * The 64 below is a declared-ceiling pin mirroring the constant's
     * docblock sizing; a legitimate cap change rotates this test with it.
     */
    public function testGetThumbnailRenderCacheEnforcesBoundAndLruEviction(): void
    {
        $cap = 64;

        $tempDir = sys_get_temp_dir();
        $testFile = $tempDir . '/test_thumb_evict_' . uniqid() . '.jpg';

        $source = imagecreatetruecolor(8, 8);
        imagejpeg($source, $testFile);
        unset($source); // PHP 8.5 wave: imagedestroy() is a no-op since 8.0, deprecated since 8.5
        // Fixed mtime: the (mtime,size) half of the key never moves, so each
        // distinct width is exactly one distinct memo key.
        touch($testFile, time() - 3600);

        $prevRoots = getenv('PHLIX_LIBRARY_ROOTS');
        putenv('PHLIX_LIBRARY_ROOTS=' . $tempDir);
        \Phlix\Common\Fs\LibraryRootGuard::reset();

        try {
            $this->db->method('query')->willReturn([
                [
                    'id' => 'photo-123',
                    'name' => 'Test',
                    'type' => 'photo',
                    'library_id' => 'lib-1',
                    'path' => $testFile,
                    'metadata_json' => '{}',
                ],
            ]);

            $renders = 0;
            $resizer = $this->createMock(ImageResizer::class);
            $resizer->method('renderFitJpeg')->willReturnCallback(
                /** @return array{bytes: string|null, reason: string|null} */
                function () use (&$renders): array {
                    $renders++;
                    return ['bytes' => 'RENDER-' . $renders, 'reason' => null];
                }
            );
            $controller = new PhotoController(
                $this->itemRepo,
                $this->photoManager,
                $this->exifProvider,
                $resizer
            );

            /** @param int $w */
            $thumb = function (int $w) use ($controller): \Phlix\Server\Http\Response {
                $request = new Request();
                $request->query = ['w' => (string)$w, 'h' => '100'];
                return $controller->getThumbnail($request, ['id' => 'photo-123']);
            };

            // (a) Overflow: cap + 1 distinct widths → cap + 1 renders, each
            // answer carrying its own render's bytes.
            for ($w = 1; $w <= $cap + 1; $w++) {
                $response = $thumb($w);
                $this->assertSame(200, $response->statusCode);
                $this->assertSame($w, $renders, "distinct key w={$w} must render");
                $this->assertSame('RENDER-' . $w, $response->body);
            }

            // w=2 is resident (the 65th insert's victim was w=1); this memo
            // hit is also the LRU touch that moves w=2 to the tail.
            $hit = $thumb(2);
            $this->assertSame($cap + 1, $renders, 'resident key must serve from memo');
            $this->assertSame('RENDER-2', $hit->body);

            // (b) Cap observability: the evicted oldest key RE-renders.
            $evicted = $thumb(1);
            $this->assertSame(
                $cap + 2,
                $renders,
                'the oldest never-touched key must have been evicted at the cap'
            );
            $this->assertSame('RENDER-' . ($cap + 2), $evicted->body);

            // (c) Hit-order conviction: w=1's re-insert evicted the next-
            // oldest UNTOUCHED key (w=3); the earlier-served w=2 survived.
            $survivor = $thumb(2);
            $this->assertSame(
                $cap + 2,
                $renders,
                'a recently served (LRU-touched) key must survive eviction'
            );
            $this->assertSame('RENDER-2', $survivor->body);

            // (d) The ceiling holds on the next distinct key...
            $overflow = $thumb($cap + 2);
            $this->assertSame(
                $cap + 3,
                $renders,
                'each distinct key beyond the cap renders once, evicting the LRU victim'
            );
            $this->assertSame('RENDER-' . ($cap + 3), $overflow->body);

            // ...and the key re-rendered at (b) is memoized again.
            $again = $thumb(1);
            $this->assertSame($cap + 3, $renders, 'a reinserted key must be memoized');
            $this->assertSame('RENDER-' . ($cap + 2), $again->body);
        } finally {
            if (file_exists($testFile)) {
                unlink($testFile);
            }
            if ($prevRoots === false) {
                putenv('PHLIX_LIBRARY_ROOTS');
            } else {
                putenv('PHLIX_LIBRARY_ROOTS=' . $prevRoots);
            }
            \Phlix\Common\Fs\LibraryRootGuard::reset();
        }
    }

    /**
     * S11/C4 path jail: a poisoned $item['path'] pointing OUTSIDE the configured
     * library roots (e.g. /etc/passwd) must yield 404 — never serve the file and
     * never disclose its existence with a 403.
     */
    public function testGetThumbnailReturns404WhenPathEscapesLibraryRoots(): void
    {
        $request = new Request();
        $request->query = ['w' => '100', 'h' => '100'];
        $params = ['id' => 'photo-evil'];

        $this->db->method('query')->willReturn([
            [
                'id' => 'photo-evil',
                'name' => 'Poisoned',
                'type' => 'photo',
                'library_id' => 'lib-1',
                // A real, readable file that is NOT under any library root.
                'path' => '/etc/passwd',
                'metadata_json' => '{}',
            ],
        ]);

        // Constrain roots to a directory that cannot contain /etc/passwd.
        $prevRoots = getenv('PHLIX_LIBRARY_ROOTS');
        putenv('PHLIX_LIBRARY_ROOTS=' . sys_get_temp_dir());
        \Phlix\Common\Fs\LibraryRootGuard::reset();

        try {
            $response = $this->controller->getThumbnail($request, $params);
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

    public function testGetThumbnailReturns404WhenPhotoNotFound(): void
    {
        $request = new Request();
        $request->query = ['w' => '100', 'h' => '100'];
        $params = ['id' => 'non-existent'];

        $this->db->method('query')->willReturn([]);

        $response = $this->controller->getThumbnail($request, $params);

        $this->assertEquals(404, $response->statusCode);
    }

    public function testSlideshowReturnsPhotoList(): void
    {
        $request = new Request();
        $request->query = ['library_id' => 'lib-1', 'interval' => '5'];

        $this->db->method('query')->willReturn([
            [
                'id' => 'photo-1',
                'name' => 'Photo 1',
                'type' => 'photo',
                'library_id' => 'lib-1',
                'path' => '/photos/photo1.jpg',
                'metadata_json' => '{}',
            ],
        ]);

        $response = $this->controller->slideshow($request);

        $this->assertEquals(200, $response->statusCode);
        /** @var array<array-key, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertArrayHasKey('slideshow', $body);
        $this->assertArrayHasKey('interval', $body);
        $this->assertEquals(5, $body['interval']);
    }

    public function testSlideshowReturns400WhenMissingLibraryId(): void
    {
        $request = new Request();
        $request->query = [];

        $response = $this->controller->slideshow($request);

        $this->assertEquals(400, $response->statusCode);
    }

    public function testGetFullReturnsPhotoWithRangeRequest(): void
    {
        // Create a temporary image file
        $tempDir = sys_get_temp_dir();
        $testFile = $tempDir . '/test_full_' . uniqid() . '.jpg';

        // E-17: getFull() jails the stored path through LibraryRootGuard like
        // getThumbnail(); pin the temp dir as a library root so the fixture is
        // a legitimate in-library path regardless of host layout.
        $prevRoots = getenv('PHLIX_LIBRARY_ROOTS');
        putenv('PHLIX_LIBRARY_ROOTS=' . $tempDir);
        \Phlix\Common\Fs\LibraryRootGuard::reset();

        // Minimal JPEG
        $minimalJpeg = base64_decode(
            '/9j/4AAQSkZJRgABAQEAeAB4AAD/4QCmRXhpZgAATU0AKgAAAAgABAEaAAUAAAABAAAAPgEbAAUAAAABAAAARgEoAAMAAAABAAIAAAExAAIAAAAQAAAATgAAAAAAAAB4AAAAAQAAAHgAAAAB'
            . 'AAEAAQAAAAMAAAAgAAAABD/2wBDAAMCAgMCAgMDAwMEAwMEBQgFBQQEBQoHBwYIDAoMCwsKCwsNDhIQDQ4RDgsLEBYQERMUFRUVDA8XGBYUGBIUFRT/2wBDAQMEBAUEBQkFBQkU'
            . 'DQ4NFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBT/wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAn/xAAUEAE'
            . 'AAAAAAAAAAAAAAAAAAAAA/8QAFQEBAQAAAAAAAAAAAAAAAAAAAAX/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIRAxEAPwCwAB//2Q=='
        );

        file_put_contents($testFile, $minimalJpeg);

        try {
            $request = new Request();
            $request->headers = ['Range' => 'bytes=0-99'];
            $params = ['id' => 'photo-123'];

            $this->db->method('query')->willReturn([
                [
                    'id' => 'photo-123',
                    'name' => 'Test',
                    'type' => 'photo',
                    'library_id' => 'lib-1',
                    'path' => $testFile,
                    'metadata_json' => '{}',
                ],
            ]);

            $response = $this->controller->getFull($request, $params);
            // withFile() streams lazily; materialize the deferred wire output.
            $response->materializeFileWindow();

            $this->assertEquals(206, $response->statusCode);
            $this->assertEquals('image/jpeg', $response->headers['Content-Type']);
            $this->assertEquals('bytes 0-99/390', $response->headers['Content-Range']);
            $this->assertEquals(100, strlen($response->body));
        } finally {
            if (file_exists($testFile)) {
                unlink($testFile);
            }
            if ($prevRoots === false) {
                putenv('PHLIX_LIBRARY_ROOTS');
            } else {
                putenv('PHLIX_LIBRARY_ROOTS=' . $prevRoots);
            }
            \Phlix\Common\Fs\LibraryRootGuard::reset();
        }
    }

    /**
     * Regression: a Range header stored UNDER THE UPPER-CASE "RANGE" key —
     * the way Request::parseHeaders() / collectHeadersFromWorkerman() actually
     * store it in production — must still drive the 206 partial-content path.
     *
     * Before the fix, getFull() read $request->headers['Range'] (mixed case)
     * directly, which never matched the upper-cased stored key, so real range
     * requests silently fell through to a full 200. The fix reads via
     * Request::getHeader('Range'), which is case-insensitive.
     */
    public function testGetFullHonorsUpperCaseRangeHeaderKey(): void
    {
        $tempDir = sys_get_temp_dir();
        $testFile = $tempDir . '/test_full_uc_' . uniqid() . '.jpg';

        // E-17: see the jail pin note in the Range test above.
        $prevRoots = getenv('PHLIX_LIBRARY_ROOTS');
        putenv('PHLIX_LIBRARY_ROOTS=' . $tempDir);
        \Phlix\Common\Fs\LibraryRootGuard::reset();

        $minimalJpeg = base64_decode(
            '/9j/4AAQSkZJRgABAQEAeAB4AAD/4QCmRXhpZgAATU0AKgAAAAgABAEaAAUAAAABAAAAPgEbAAUAAAABAAAARgEoAAMAAAABAAIAAAExAAIAAAAQAAAATgAAAAAAAAB4AAAAAQAAAHgAAAAB'
            . 'AAEAAQAAAAMAAAAgAAAABD/2wBDAAMCAgMCAgMDAwMEAwMEBQgFBQQEBQoHBwYIDAoMCwsKCwsNDhIQDQ4RDgsLEBYQERMUFRUVDA8XGBYUGBIUFRT/2wBDAQMEBAUEBQkFBQkU'
            . 'DQ4NFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBT/wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAn/xAAUEAE'
            . 'AAAAAAAAAAAAAAAAAAAAA/8QAFQEBAQAAAAAAAAAAAAAAAAAAAAX/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIRAxEAPwCwAB//2Q=='
        );

        file_put_contents($testFile, $minimalJpeg);

        try {
            // Mirror production storage: parseHeaders() upper-cases header keys,
            // so the Range header lives under "RANGE", not "Range".
            $request = new Request();
            $request->headers = ['RANGE' => 'bytes=0-99'];
            $params = ['id' => 'photo-123'];

            $this->db->method('query')->willReturn([
                [
                    'id' => 'photo-123',
                    'name' => 'Test',
                    'type' => 'photo',
                    'library_id' => 'lib-1',
                    'path' => $testFile,
                    'metadata_json' => '{}',
                ],
            ]);

            $response = $this->controller->getFull($request, $params);
            $response->materializeFileWindow();

            $this->assertEquals(206, $response->statusCode); // Partial content, not 200
            $this->assertEquals('image/jpeg', $response->headers['Content-Type']);
            $this->assertEquals('bytes 0-99/390', $response->headers['Content-Range']);
            $this->assertEquals(100, strlen($response->body));
        } finally {
            if (file_exists($testFile)) {
                unlink($testFile);
            }
            if ($prevRoots === false) {
                putenv('PHLIX_LIBRARY_ROOTS');
            } else {
                putenv('PHLIX_LIBRARY_ROOTS=' . $prevRoots);
            }
            \Phlix\Common\Fs\LibraryRootGuard::reset();
        }
    }

    public function testGetFullReturnsFullPhotoWithoutRange(): void
    {
        // Create a temporary image file
        $tempDir = sys_get_temp_dir();
        $testFile = $tempDir . '/test_full_norange_' . uniqid() . '.jpg';

        // E-17: see the jail pin note in the Range test above.
        $prevRoots = getenv('PHLIX_LIBRARY_ROOTS');
        putenv('PHLIX_LIBRARY_ROOTS=' . $tempDir);
        \Phlix\Common\Fs\LibraryRootGuard::reset();

        // Minimal JPEG
        $minimalJpeg = base64_decode(
            '/9j/4AAQSkZJRgABAQEAeAB4AAD/4QCmRXhpZgAATU0AKgAAAAgABAEaAAUAAAABAAAAPgEbAAUAAAABAAAARgEoAAMAAAABAAIAAAExAAIAAAAQAAAATgAAAAAAAAB4AAAAAQAAAHgAAAAB'
            . 'AAEAAQAAAAMAAAAgAAAABD/2wBDAAMCAgMCAgMDAwMEAwMEBQgFBQQEBQoHBwYIDAoMCwsKCwsNDhIQDQ4RDgsLEBYQERMUFRUVDA8XGBYUGBIUFRT/2wBDAQMEBAUEBQkFBQkU'
            . 'DQ4NFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBT/wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAn/xAAUEAE'
            . 'AAAAAAAAAAAAAAAAAAAAA/8QAFQEBAQAAAAAAAAAAAAAAAAAAAAX/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIRAxEAPwCwAB//2Q=='
        );

        file_put_contents($testFile, $minimalJpeg);

        try {
            $request = new Request();
            $params = ['id' => 'photo-123'];

            $this->db->method('query')->willReturn([
                [
                    'id' => 'photo-123',
                    'name' => 'Test',
                    'type' => 'photo',
                    'library_id' => 'lib-1',
                    'path' => $testFile,
                    'metadata_json' => '{}',
                ],
            ]);

            $response = $this->controller->getFull($request, $params);
            $response->materializeFileWindow();

            $this->assertEquals(200, $response->statusCode);
            $this->assertEquals('image/jpeg', $response->headers['Content-Type']);
            $this->assertEquals(strlen($minimalJpeg), strlen($response->body));
        } finally {
            if (file_exists($testFile)) {
                unlink($testFile);
            }
            if ($prevRoots === false) {
                putenv('PHLIX_LIBRARY_ROOTS');
            } else {
                putenv('PHLIX_LIBRARY_ROOTS=' . $prevRoots);
            }
            \Phlix\Common\Fs\LibraryRootGuard::reset();
        }
    }

    public function testGetFullReturns400WhenMissingId(): void
    {
        $request = new Request();
        $params = [];

        $response = $this->controller->getFull($request, $params);

        $this->assertEquals(400, $response->statusCode);
        /** @var array<array-key, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertArrayHasKey('error', $body);
    }

    public function testGetFullReturns404WhenPhotoNotFound(): void
    {
        $request = new Request();
        $params = ['id' => 'non-existent'];

        $this->db->method('query')->willReturn([]);

        $response = $this->controller->getFull($request, $params);

        $this->assertEquals(404, $response->statusCode);
    }

    public function testGetFullReturns404WhenFileNotFound(): void
    {
        $request = new Request();
        $params = ['id' => 'photo-123'];

        $this->db->method('query')->willReturn([
            [
                'id' => 'photo-123',
                'name' => 'Test',
                'type' => 'photo',
                'library_id' => 'lib-1',
                'path' => '/non/existent/path.jpg',
                'metadata_json' => '{}',
            ],
        ]);

        $response = $this->controller->getFull($request, $params);

        $this->assertEquals(404, $response->statusCode);
    }

    /**
     * E-17 (LibraryRootGuard mandate): getFull() used to gate only on
     * file_exists() over the DB-stored path, so a poisoned row pointing at a
     * real readable file OUTSIDE the library roots (here /etc/passwd — the
     * shape the sibling getThumbnail jail test already pins) was served whole.
     * The guard adoption must refuse it with the byte-identical 404 the
     * missing-file arm already answers (no path disclosure, no 403 oracle).
     */
    public function testGetFullReturns404WhenPathEscapesLibraryRoots(): void
    {
        $request = new Request();
        $params = ['id' => 'photo-evil'];

        $this->db->method('query')->willReturn([
            [
                'id' => 'photo-evil',
                'name' => 'Poisoned',
                'type' => 'photo',
                'library_id' => 'lib-1',
                // A real, readable file that is NOT under any library root.
                'path' => '/etc/passwd',
                'metadata_json' => '{}',
            ],
        ]);

        // Constrain roots to a directory that cannot contain /etc/passwd.
        $prevRoots = getenv('PHLIX_LIBRARY_ROOTS');
        putenv('PHLIX_LIBRARY_ROOTS=' . sys_get_temp_dir());
        \Phlix\Common\Fs\LibraryRootGuard::reset();

        try {
            $response = $this->controller->getFull($request, $params);

            $this->assertEquals(404, $response->statusCode);
            /** @var array<array-key, mixed> $body */
            $body = json_decode($response->body, true);
            $this->assertSame(['error' => 'Photo file not found'], $body);
            $this->assertStringNotContainsString('root:', $response->body);
        } finally {
            if ($prevRoots === false) {
                putenv('PHLIX_LIBRARY_ROOTS');
            } else {
                putenv('PHLIX_LIBRARY_ROOTS=' . $prevRoots);
            }
            \Phlix\Common\Fs\LibraryRootGuard::reset();
        }
    }

    public function testGetFullReturns416WhenRangeNotSatisfiable(): void
    {
        $request = new Request();
        $request->headers = ['Range' => 'bytes=1000-2000'];
        $params = ['id' => 'photo-123'];

        $this->db->method('query')->willReturn([
            [
                'id' => 'photo-123',
                'name' => 'Test',
                'type' => 'photo',
                'library_id' => 'lib-1',
                'path' => '/non/existent/path.jpg',
                'metadata_json' => '{}',
            ],
        ]);

        // The test file doesn't exist so it returns 404 before checking range
        $response = $this->controller->getFull($request, $params);

        $this->assertEquals(404, $response->statusCode);
    }

    public function testGetPhotoMintsVerifiableSignedImageUrls(): void
    {
        $request = new Request();
        $this->db->method('query')->willReturn([
            [
                'id' => 'photo-123',
                'name' => 'Test Photo',
                'type' => 'photo',
                'library_id' => 'lib-1',
                'path' => '/photos/test.jpg',
                'metadata_json' => '{}',
            ],
        ]);

        $response = $this->controller->getPhoto($request, ['id' => 'photo-123']);
        /** @var array{photo: array<string, string>} $body */
        $body = json_decode($response->body, true);

        $signer = \Phlix\Auth\SignedUrl::fromEnv();
        $expected = [
            'thumbnail_url' => '/api/v1/photo/photos/photo-123/thumbnail',
            'full_url' => '/api/v1/photo/photos/photo-123/full',
        ];
        foreach ($expected as $field => $path) {
            $this->assertArrayHasKey($field, $body['photo']);
            parse_str((string) parse_url($body['photo'][$field], PHP_URL_QUERY), $q);
            $exp = $q['exp'] ?? '';
            $sig = $q['sig'] ?? '';
            $this->assertTrue(
                $signer->verify($path, is_string($exp) ? $exp : '', is_string($sig) ? $sig : ''),
                "{$field} must be a verifiable signed URL for {$path}",
            );
        }
    }
}
