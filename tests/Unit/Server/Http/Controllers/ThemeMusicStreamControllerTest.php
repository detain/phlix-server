<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Http\Controllers;

use PHPUnit\Framework\TestCase;
use Phlix\Media\Library\ItemRepository;
use Phlix\Media\Metadata\ThemeMusic\ThemeMusicConfig;
use Phlix\Server\Http\Controllers\ThemeMusicStreamController;
use Phlix\Server\Http\Request;
use Phlix\Theming\ThemeMediaFinder;

/**
 * Unit tests for {@see ThemeMusicStreamController} — the item-level theme-audio
 * stream route `GET /stream/theme-media/item/{mediaItemId}`.
 *
 * Covers: serving a cached Plex theme (audio/mpeg) full + ranged; serving a local
 * Emby/Kodi theme; 400 empty id; 404 unknown item; 404 no theme available.
 */
final class ThemeMusicStreamControllerTest extends TestCase
{
    private string $tmpRoot;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpRoot = sys_get_temp_dir() . '/theme_music_ctrl_' . uniqid();
        mkdir($this->tmpRoot, 0o775, true);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->removeDir($this->tmpRoot);
        parent::tearDown();
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        /** @var \SplFileInfo $f */
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }

    private function config(string $cacheDir): ThemeMusicConfig
    {
        return ThemeMusicConfig::fromArray(['cache_dir' => $cacheDir]);
    }

    /**
     * A Request carrying a Range header in its PARSED headers — the shape
     * Request::fromWorkerman() produces on the daemon (NOT $_SERVER).
     */
    private function rangeRequest(string $range): Request
    {
        $request = new Request();
        $request->headers['Range'] = $range;
        return $request;
    }

    /**
     * Canonical cached-theme path written by {@see cachedThemeController()} —
     * exposed so the streaming pins can assert the exact path handed to withFile().
     */
    private function cachedThemeFile(): string
    {
        return $this->tmpRoot . '/cache/81797.mp3';
    }

    /**
     * Controller wired to serve a cached Plex theme of the given bytes for the
     * tvdb id 81797, used by the range tests.
     */
    private function cachedThemeController(string $bytes): ThemeMusicStreamController
    {
        $cacheDir = $this->tmpRoot . '/cache';
        if (!is_dir($cacheDir)) {
            mkdir($cacheDir, 0o775, true);
        }
        file_put_contents($this->cachedThemeFile(), $bytes);

        $items = $this->createMock(ItemRepository::class);
        $items->method('findById')->willReturn([
            'id' => 'series-1',
            'type' => 'series',
            'path' => null,
            'metadata' => ['external_ids' => ['tvdb' => 81797]],
        ]);

        return new ThemeMusicStreamController($items, new ThemeMediaFinder(), $this->config($cacheDir));
    }

    public function testServesCachedPlexThemeAsAudioMpeg(): void
    {
        $cacheDir = $this->tmpRoot . '/cache';
        mkdir($cacheDir, 0o775, true);
        file_put_contents($cacheDir . '/81797.mp3', 'MP3-DATA');

        $items = $this->createMock(ItemRepository::class);
        $items->method('findById')->with('series-1')->willReturn([
            'id' => 'series-1',
            'type' => 'series',
            'path' => $this->tmpRoot . '/no-local/series',
            'metadata' => ['external_ids' => ['tvdb' => '81797']],
        ]);

        $controller = new ThemeMusicStreamController($items, new ThemeMediaFinder(), $this->config($cacheDir));
        $response = $controller->streamItemTheme(new Request(), ['mediaItemId' => 'series-1']);

        $this->assertSame(200, $response->statusCode);
        $this->assertSame('audio/mpeg', $response->headers['Content-Type']);
        // M3: the whole-file leg streams via withFile(); the body is EMPTY until
        // the event loop materializes it — a regression to reading the file into
        // worker memory reddens this pin, then materialize the deferred wire
        // body the way the daemon would before asserting bytes.
        $this->assertSame('', $response->body);
        $response->materializeFileWindow();
        $this->assertSame('MP3-DATA', $response->body);
        $this->assertSame('bytes', $response->headers['Accept-Ranges']);
    }

    public function testServesRangeRequest(): void
    {
        // Range comes from the parsed request header (daemon path), NOT $_SERVER.
        $controller = $this->cachedThemeController('0123456789');
        $response = $controller->streamItemTheme($this->rangeRequest('bytes=2-5'), ['mediaItemId' => 'series-1']);

        // S-http-25: the window is handed to the event-loop file sender (withFile)
        // — no theme bytes are buffered into the Response body — and once
        // materialized the wire shape matches the old buffered reply exactly.
        $this->assertSame(206, $response->statusCode);
        $this->assertSame('audio/mpeg', $response->headers['Content-Type']);
        $this->assertSame($this->cachedThemeFile(), $response->filePath);
        $this->assertSame(2, $response->fileOffset);
        $this->assertSame(4, $response->fileLength);
        $this->assertSame('', $response->body);

        $response->materializeFileWindow();
        $this->assertSame('2345', $response->body);
        $this->assertSame('bytes 2-5/10', $response->headers['Content-Range']);
        $this->assertSame('4', $response->headers['Content-Length']);
    }

    public function testServesOpenEndedRange(): void
    {
        $controller = $this->cachedThemeController('0123456789');
        $response = $controller->streamItemTheme($this->rangeRequest('bytes=7-'), ['mediaItemId' => 'series-1']);

        $this->assertSame(206, $response->statusCode);
        $this->assertSame($this->cachedThemeFile(), $response->filePath);
        $this->assertSame(7, $response->fileOffset);
        $this->assertSame(3, $response->fileLength);
        $this->assertSame('', $response->body);

        $response->materializeFileWindow();
        $this->assertSame('789', $response->body);
        $this->assertSame('bytes 7-9/10', $response->headers['Content-Range']);
        $this->assertSame('3', $response->headers['Content-Length']);
    }

    public function testServesSuffixRange(): void
    {
        // "bytes=-3" => the last 3 bytes. Previously suffix ranges 416'd.
        $controller = $this->cachedThemeController('0123456789');
        $response = $controller->streamItemTheme($this->rangeRequest('bytes=-3'), ['mediaItemId' => 'series-1']);

        $this->assertSame(206, $response->statusCode);
        $this->assertSame(7, $response->fileOffset);
        $this->assertSame(3, $response->fileLength);
        $this->assertSame('', $response->body);

        $response->materializeFileWindow();
        $this->assertSame('789', $response->body);
        $this->assertSame('bytes 7-9/10', $response->headers['Content-Range']);
    }

    public function testClampsRangeEndBeyondEof(): void
    {
        // "bytes=8-100" clamps the end to EOF instead of 416'ing.
        $controller = $this->cachedThemeController('0123456789');
        $response = $controller->streamItemTheme($this->rangeRequest('bytes=8-100'), ['mediaItemId' => 'series-1']);

        $this->assertSame(206, $response->statusCode);
        $this->assertSame(8, $response->fileOffset);
        $this->assertSame(2, $response->fileLength);
        $this->assertSame('', $response->body);

        $response->materializeFileWindow();
        $this->assertSame('89', $response->body);
        $this->assertSame('bytes 8-9/10', $response->headers['Content-Range']);
    }

    /**
     * S-http-25 / finding phlix-server-http-028 conviction: `bytes=0-` on a large
     * file resolves to the whole-file window, and it must still be handed to the
     * file sender rather than f-read into the reply. A regression to the buffered
     * leg lands the whole fixture in the body AND spikes worker memory by the
     * fixture size — both arms are pinned here (structural + memory conviction).
     */
    public function testWholeFileOpenEndedRangeIsStreamedNotBuffered(): void
    {
        $size = 8 * 1024 * 1024;
        $controller = $this->cachedThemeController(str_repeat('A', $size));

        gc_collect_cycles();
        $before = memory_get_usage();
        $response = $controller->streamItemTheme($this->rangeRequest('bytes=0-'), ['mediaItemId' => 'series-1']);
        $delta = memory_get_usage() - $before;

        $this->assertSame(206, $response->statusCode);
        $this->assertSame($this->cachedThemeFile(), $response->filePath);
        $this->assertSame(0, $response->fileOffset);
        $this->assertSame(
            $size,
            $response->fileLength,
            'the whole-file window is expressed as a length, not a buffered body'
        );
        $this->assertSame('', $response->body, 'range leg must never buffer the window into the body');
        $this->assertLessThan(
            1024 * 1024,
            $delta,
            'streaming must not read the multi-MB fixture into worker memory'
        );

        $response->materializeFileWindow();
        $this->assertSame('bytes 0-' . ($size - 1) . '/' . $size, $response->headers['Content-Range']);
        $this->assertSame((string) $size, $response->headers['Content-Length']);
        $this->assertSame($size, strlen($response->body));
    }

    public function testMalformedRangeReturns416(): void
    {
        $controller = $this->cachedThemeController('0123456789');
        $response = $controller->streamItemTheme($this->rangeRequest('bytes=abc'), ['mediaItemId' => 'series-1']);

        $this->assertSame(416, $response->statusCode);
        $this->assertSame('bytes */10', $response->headers['Content-Range']);
        $this->assertNull($response->filePath);
    }

    public function testUnsatisfiableRangeStartReturns416(): void
    {
        $controller = $this->cachedThemeController('0123456789');
        $response = $controller->streamItemTheme($this->rangeRequest('bytes=50-60'), ['mediaItemId' => 'series-1']);

        $this->assertSame(416, $response->statusCode);
        $this->assertNull($response->filePath);
    }

    public function testServesLocalThemeWhenPresent(): void
    {
        // Local theme.mp3 in the item's folder; findForMediaItem scans the PARENT
        // of the item path, so put theme.mp3 in the folder holding the item file.
        $folder = $this->tmpRoot . '/The Show';
        mkdir($folder, 0o775, true);
        file_put_contents($folder . '/theme.mp3', 'LOCAL-THEME');
        $itemPath = $folder . '/The Show S01E01.mkv';

        $items = $this->createMock(ItemRepository::class);
        $items->method('findById')->willReturn([
            'id' => 'series-1',
            'type' => 'series',
            'path' => $itemPath,
            'metadata' => [],
        ]);

        $controller = new ThemeMusicStreamController(
            $items,
            new ThemeMediaFinder(),
            $this->config($this->tmpRoot . '/cache')
        );
        $response = $controller->streamItemTheme(new Request(), ['mediaItemId' => 'series-1']);

        $this->assertSame(200, $response->statusCode);
        $this->assertSame('audio/mpeg', $response->headers['Content-Type']);
        $this->assertSame('', $response->body); // withFile — never buffered (M3)
        $response->materializeFileWindow();
        $this->assertSame('LOCAL-THEME', $response->body);
    }

    public function testEmptyIdReturns400(): void
    {
        $items = $this->createMock(ItemRepository::class);
        $items->expects($this->never())->method('findById');

        $controller = new ThemeMusicStreamController($items, new ThemeMediaFinder(), $this->config($this->tmpRoot));
        $response = $controller->streamItemTheme(new Request(), ['mediaItemId' => '']);

        $this->assertSame(400, $response->statusCode);
    }

    public function testUnknownItemReturns404(): void
    {
        $items = $this->createMock(ItemRepository::class);
        $items->method('findById')->willReturn(null);

        $controller = new ThemeMusicStreamController($items, new ThemeMediaFinder(), $this->config($this->tmpRoot));
        $response = $controller->streamItemTheme(new Request(), ['mediaItemId' => 'nope']);

        $this->assertSame(404, $response->statusCode);
    }

    public function testNoThemeAvailableReturns404(): void
    {
        $items = $this->createMock(ItemRepository::class);
        $items->method('findById')->willReturn([
            'id' => 'series-1',
            'type' => 'series',
            'path' => $this->tmpRoot . '/no-local/x.mkv',
            'metadata' => ['external_ids' => ['tvdb' => '99999']], // no cached file
        ]);

        $controller = new ThemeMusicStreamController(
            $items,
            new ThemeMediaFinder(),
            $this->config($this->tmpRoot . '/cache')
        );
        $response = $controller->streamItemTheme(new Request(), ['mediaItemId' => 'series-1']);

        $this->assertSame(404, $response->statusCode);
    }
}
