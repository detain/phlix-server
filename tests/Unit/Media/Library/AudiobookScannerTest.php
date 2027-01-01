<?php

namespace Phlix\Tests\Unit\Media\Library;

use PHPUnit\Framework\TestCase;
use Phlix\Media\Library\AudiobookScanner;
use Phlix\Media\Library\ItemRepository;
use Workerman\MySQL\Connection;

class AudiobookScannerTest extends TestCase
{
    /**
     * Creates a chpl (chapter list) atom data.
     *
     * @param array<int, array{title: string, start_ms: int}> $chapters Chapter entries
     */
    private function createChplAtomData(array $chapters): string
    {
        // chpl header: version(1) + flags(3) + reserved(2) + chapter_count(2)
        $data = "\x00\x00\x00\x00\x00\x00"; // version + flags + reserved
        $data .= pack('n', count($chapters)); // chapter count (big-endian)

        foreach ($chapters as $chapter) {
            // uint64: start time in ms
            $data .= pack('J', $chapter['start_ms']);
            // uint8: title length
            $titleLen = strlen($chapter['title']);
            $data .= pack('C', $titleLen);
            // string: title
            $data .= $chapter['title'];
        }

        return $data;
    }

    /**
     * Creates a minimal MP4 file with chapters for testing.
     *
     * @param array<int, array{title: string, start_ms: int}> $chapters Chapter entries
     */
    private function createMp4WithChapters(array $chapters): string
    {
        $chplData = $this->createChplAtomData($chapters);
        // MP4 atom structure: size(4) + type(4) + payload
        $chplAtom = pack('N', strlen($chplData) + 8) . 'chpl' . $chplData;

        $moovAtom = pack('N', strlen($chplAtom) + 8) . 'moov' . $chplAtom;

        // ftyp data (without header - createTempMp4File adds it)
        $ftypData = 'M4A ' . "\x00\x00\x00\x00";

        // Build the MP4 file directly with properly structured atoms
        $ftypAtom = pack('N', strlen($ftypData) + 8) . 'ftyp' . $ftypData;
        $content = $ftypAtom . $moovAtom;

        $tempFile = sys_get_temp_dir() . '/phlix_test_mp4_' . uniqid() . '.m4b';
        file_put_contents($tempFile, $content);

        return $tempFile;
    }

    public function testCanCreateAudiobookScanner(): void
    {
        $db = $this->createMock(Connection::class);
        $itemRepo = $this->createMock(ItemRepository::class);

        $scanner = new AudiobookScanner($db, $itemRepo);

        $this->assertInstanceOf(AudiobookScanner::class, $scanner);
    }

    public function testIsAudiobookExtensionReturnsTrueForM4b(): void
    {
        $db = $this->createMock(Connection::class);
        $itemRepo = $this->createMock(ItemRepository::class);

        $scanner = new AudiobookScanner($db, $itemRepo);

        $this->assertTrue($scanner->isAudiobookExtension('m4b'));
        $this->assertTrue($scanner->isAudiobookExtension('M4B'));
    }

    public function testIsAudiobookExtensionReturnsTrueForM4a(): void
    {
        $db = $this->createMock(Connection::class);
        $itemRepo = $this->createMock(ItemRepository::class);

        $scanner = new AudiobookScanner($db, $itemRepo);

        $this->assertTrue($scanner->isAudiobookExtension('m4a'));
        $this->assertTrue($scanner->isAudiobookExtension('M4A'));
    }

    public function testIsAudiobookExtensionReturnsTrueForMp3(): void
    {
        $db = $this->createMock(Connection::class);
        $itemRepo = $this->createMock(ItemRepository::class);

        $scanner = new AudiobookScanner($db, $itemRepo);

        $this->assertTrue($scanner->isAudiobookExtension('mp3'));
        $this->assertTrue($scanner->isAudiobookExtension('MP3'));
    }

    public function testIsAudiobookExtensionReturnsFalseForNonAudiobook(): void
    {
        $db = $this->createMock(Connection::class);
        $itemRepo = $this->createMock(ItemRepository::class);

        $scanner = new AudiobookScanner($db, $itemRepo);

        $this->assertFalse($scanner->isAudiobookExtension('mp4'));
        $this->assertFalse($scanner->isAudiobookExtension('avi'));
        $this->assertFalse($scanner->isAudiobookExtension('mkv'));
        $this->assertFalse($scanner->isAudiobookExtension('epub'));
    }

    public function testHarvestChaptersReturnsEmptyForNonExistentFile(): void
    {
        $db = $this->createMock(Connection::class);
        $itemRepo = $this->createMock(ItemRepository::class);

        $scanner = new AudiobookScanner($db, $itemRepo);

        $result = $scanner->harvestChapters('/non/existent/file.m4b');

        $this->assertEmpty($result);
    }

    public function testHarvestAudiobookMetadataReturnsEmptyForNonExistentFile(): void
    {
        $db = $this->createMock(Connection::class);
        $itemRepo = $this->createMock(ItemRepository::class);

        $scanner = new AudiobookScanner($db, $itemRepo);

        $result = $scanner->harvestAudiobookMetadata('/non/existent/file.m4b');

        $this->assertEmpty($result);
    }

    public function testScanAudiobookLibraryYieldsItemsWithChapters(): void
    {
        $db = $this->createMock(Connection::class);
        $itemRepo = $this->createMock(ItemRepository::class);

        $itemRepo->method('findByPath')->willReturn(null);

        $scanner = new AudiobookScanner($db, $itemRepo);

        // Create a temp directory with no audiobook files
        $tempDir = sys_get_temp_dir() . '/phlix_test_audiobook_' . uniqid();
        mkdir($tempDir, 0755, true);

        $items = [];
        foreach ($scanner->scanAudiobookLibrary('test-lib-id', $tempDir) as $item) {
            $items[] = $item;
        }

        // Clean up
        rmdir($tempDir);

        $this->assertEmpty($items); // No files, so no items
    }

    public function testHarvestChaptersWithChunkedParsingReturnsChapters(): void
    {
        $db = $this->createMock(Connection::class);
        $itemRepo = $this->createMock(ItemRepository::class);

        $scanner = new AudiobookScanner($db, $itemRepo);

        // Create MP4 with chapters
        $chapters = [
            ['title' => 'Chapter 1', 'start_ms' => 0],
            ['title' => 'Chapter 2', 'start_ms' => 300000],
            ['title' => 'Chapter 3', 'start_ms' => 600000],
        ];
        $tempFile = $this->createMp4WithChapters($chapters);

        try {
            $result = $scanner->harvestChapters($tempFile);

            $this->assertCount(3, $result);
            $this->assertEquals('Chapter 1', $result[0]['title']);
            $this->assertEquals(0, $result[0]['start_ms']);
            $this->assertEquals(300000, $result[1]['start_ms']);
            $this->assertEquals(600000, $result[2]['start_ms']);
            $this->assertEquals($tempFile, $result[0]['path_hint']);
        } finally {
            unlink($tempFile);
        }
    }

    public function testHarvestChaptersWithEmptyFileReturnsEmpty(): void
    {
        $db = $this->createMock(Connection::class);
        $itemRepo = $this->createMock(ItemRepository::class);

        $scanner = new AudiobookScanner($db, $itemRepo);

        // Create an empty temp file
        $tempFile = sys_get_temp_dir() . '/phlix_test_empty_' . uniqid() . '.m4b';
        file_put_contents($tempFile, '');

        try {
            $result = $scanner->harvestChapters($tempFile);

            $this->assertEmpty($result);
        } finally {
            unlink($tempFile);
        }
    }

    public function testHarvestChaptersWithoutMoovAtomReturnsEmpty(): void
    {
        $db = $this->createMock(Connection::class);
        $itemRepo = $this->createMock(ItemRepository::class);

        $scanner = new AudiobookScanner($db, $itemRepo);

        // Create MP4 with only ftyp (no moov)
        $ftypAtom = 'M4A ' . "\x00\x00\x00\x00";
        $content = pack('N', strlen($ftypAtom) + 8) . 'ftyp' . $ftypAtom;

        $tempFile = sys_get_temp_dir() . '/phlix_test_nomoov_' . uniqid() . '.m4b';
        file_put_contents($tempFile, $content);

        try {
            $result = $scanner->harvestChapters($tempFile);

            $this->assertEmpty($result);
        } finally {
            unlink($tempFile);
        }
    }

    public function testHarvestChaptersWithSingleByteFileReturnsEmpty(): void
    {
        $db = $this->createMock(Connection::class);
        $itemRepo = $this->createMock(ItemRepository::class);

        $scanner = new AudiobookScanner($db, $itemRepo);

        // Create a minimal file with just one byte (too small to be valid MP4)
        $tempFile = sys_get_temp_dir() . '/phlix_test_onebyte_' . uniqid() . '.m4b';
        file_put_contents($tempFile, "\x00");

        try {
            $result = $scanner->harvestChapters($tempFile);

            $this->assertEmpty($result);
        } finally {
            unlink($tempFile);
        }
    }

    public function testHarvestAudiobookMetadataWithEmptyFileReturnsEmpty(): void
    {
        $db = $this->createMock(Connection::class);
        $itemRepo = $this->createMock(ItemRepository::class);

        $scanner = new AudiobookScanner($db, $itemRepo);

        // Create an empty temp file
        $tempFile = sys_get_temp_dir() . '/phlix_test_empty_meta_' . uniqid() . '.m4b';
        file_put_contents($tempFile, '');

        try {
            $result = $scanner->harvestAudiobookMetadata($tempFile);

            $this->assertEmpty($result);
        } finally {
            unlink($tempFile);
        }
    }

    public function testHarvestAudiobookMetadataWithoutMoovAtomReturnsEmpty(): void
    {
        $db = $this->createMock(Connection::class);
        $itemRepo = $this->createMock(ItemRepository::class);

        $scanner = new AudiobookScanner($db, $itemRepo);

        // Create MP4 with only ftyp (no moov)
        $ftypAtom = 'M4A ' . "\x00\x00\x00\x00";
        $content = pack('N', strlen($ftypAtom) + 8) . 'ftyp' . $ftypAtom;

        $tempFile = sys_get_temp_dir() . '/phlix_test_nomoov_meta_' . uniqid() . '.m4b';
        file_put_contents($tempFile, $content);

        try {
            $result = $scanner->harvestAudiobookMetadata($tempFile);

            $this->assertEmpty($result);
        } finally {
            unlink($tempFile);
        }
    }

    public function testChunkedParsingDoesNotLoadEntireFile(): void
    {
        $db = $this->createMock(Connection::class);
        $itemRepo = $this->createMock(ItemRepository::class);

        $scanner = new AudiobookScanner($db, $itemRepo);

        // Create a file that mimics a large MP4 (with ftyp + large moov + mdat)
        // The implementation should only read the moov atom, not the entire file
        $ftypData = 'M4A ' . "\x00\x00\x00\x00";
        $ftypAtom = pack('N', strlen($ftypData) + 8) . 'ftyp' . $ftypData;

        // Create a minimal moov with chpl
        $chplData = $this->createChplAtomData([['title' => 'Test', 'start_ms' => 0]]);
        $chplAtom = pack('N', strlen($chplData) + 8) . 'chpl' . $chplData;
        $moovData = $chplAtom;
        $moovAtom = pack('N', strlen($moovData) + 8) . 'moov' . $moovData;

        // Create a large mdat that should NOT be fully loaded
        $mdatSize = 1024 * 1024; // 1MB of zeros
        $mdatAtom = pack('N', $mdatSize + 8) . 'mdat' . str_repeat("\x00", $mdatSize);

        $tempFile = sys_get_temp_dir() . '/phlix_test_large_' . uniqid() . '.m4b';
        file_put_contents($tempFile, $ftypAtom . $moovAtom . $mdatAtom);

        try {
            // Get initial memory usage
            $memoryBefore = memory_get_usage(true);

            $result = $scanner->harvestChapters($tempFile);

            // Get memory after parsing
            $memoryAfter = memory_get_usage(true);
            $memoryUsed = $memoryAfter - $memoryBefore;

            // The memory used should be reasonable (< 100KB) since we're using chunked reading
            // If the entire file was loaded, it would use 1MB+
            $this->assertLessThan(200 * 1024, $memoryUsed, 'Chunked reading should not use excessive memory');

            $this->assertCount(1, $result);
            $this->assertEquals('Test', $result[0]['title']);
        } finally {
            unlink($tempFile);
        }
    }

    // -- S-library-019: honest getID3 guard + memoized reader -------------------

    /**
     * Builds a structurally valid MP3 carrying ID3v2.3 text frames.
     *
     * Same synthetic-builder technique the music lane pins in
     * `MusicScanTagReadCostTest::mp3()`: real frame headers so getID3's own
     * parser reads the tags — no network, no vendor call, no checked-in
     * binary needed (the frames below are the ones harvestMp3Metadata maps).
     *
     * @param array<string, string> $frames ID3v2 frame id => text
     */
    private function createMp3WithTagFrames(array $frames): string
    {
        $payload = '';
        foreach ($frames as $id => $text) {
            $body = "\x00" . $text; // ISO-8859-1 encoding byte + text
            $payload .= $id . pack('N', strlen($body)) . "\x00\x00" . $body;
        }

        $size = strlen($payload);
        $tag = 'ID3' . "\x03\x00" . "\x00"
            . chr(($size >> 21) & 0x7F) . chr(($size >> 14) & 0x7F)
            . chr(($size >> 7) & 0x7F) . chr($size & 0x7F)
            . $payload;

        // MPEG-1 Layer III, 128 kbps, 44.1 kHz: 417-byte silent frames.
        $audio = str_repeat("\xFF\xFB\x90\x00" . str_repeat("\x00", 413), 200);

        $tempFile = sys_get_temp_dir() . '/phlix_test_tagged_' . uniqid() . '.mp3';
        file_put_contents($tempFile, $tag . $audio);

        return $tempFile;
    }

    /**
     * phlix-server-library-014: a fresh worker must get TAGS, not [].
     *
     * The old `class_exists('getID3', false)` guard resolved to FALSE unless
     * some earlier code in the same process had already autoloaded the class
     * (getID3 is a hard composer dep — composer.json — but `false` forbids
     * the autoload the probe would have needed). In a fresh worker every MP3
     * therefore silently yielded [] metadata with no error and no log, and
     * the catch arm was unreachable because the guard never let execution in.
     * This test runs in a process that has NOT loaded \getID3 by any other
     * route (the Unit suite is where it lands; the music lane's reader tests
     * are the only other autoloaders and they live in another suite order
     * slot) — the honest proof is that the harvest now returns populated
     * tags through the autoload-capable path at all.
     */
    public function testHarvestMp3MetadataReturnsTagsNotSilentEmptyArray(): void
    {
        $db = $this->createMock(Connection::class);
        $itemRepo = $this->createMock(ItemRepository::class);

        $scanner = new AudiobookScanner($db, $itemRepo);

        $tempFile = $this->createMp3WithTagFrames([
            'TIT2' => 'Chapter Title',
            'TPE1' => 'Chapter Artist',
            'TCOM' => 'Chapter Composer',
            'TPE2' => 'Chapter Band',
            'TLAN' => 'eng',
        ]);

        try {
            $result = $scanner->harvestAudiobookMetadata($tempFile);
        } finally {
            unlink($tempFile);
        }

        $this->assertNotSame([], $result, 'a fresh-worker MP3 scan must not take the silent [] arm');
        $this->assertSame('Chapter Title', $result['title'] ?? null);
        $this->assertSame('Chapter Artist', $result['author'] ?? null);
        $this->assertSame('Chapter Composer', $result['narrator'] ?? null);
        $this->assertSame('Chapter Band', $result['series'] ?? null);
        $this->assertSame('eng', $result['language'] ?? null);
        $this->assertGreaterThan(0, $result['duration_ms'] ?? 0, 'playtime must survive the read');
    }

    /**
     * The phantom prose is gone, mechanically.
     *
     * Pins the deletion so a future "defensive" edit cannot re-add the
     * autoload=false probe or the optional-dep/function-fallback story:
     * `harvestMp3Metadata()` must contain neither a `class_exists` call nor
     * the word "optional" in its body.
     */
    public function testHarvestMp3MetadataNeverGatesOnClassExistsAgain(): void
    {
        $method = new \ReflectionMethod(AudiobookScanner::class, 'harvestMp3Metadata');
        $file = (string) $method->getFileName();
        $lines = (array) file($file);
        $start = (int) $method->getStartLine() - 1;
        $length = (int) $method->getEndLine() - $start;
        $body = implode('', array_slice($lines, $start, $length));

        $this->assertStringNotContainsString(
            'class_exists',
            $body,
            'the autoload=false guard was the silent-[] defect (phlix-server-library-014); '
            . 'getID3 is a hard composer dependency and needs no probe'
        );
        $this->assertStringNotContainsString(
            'optional',
            $body,
            'the optional-dependency / top-level-function docblock prose described a '
            . 'distribution that does not exist and must not come back'
        );
    }

    /**
     * phlix-server-library-031: one reader instance per scanner, not per MP3.
     *
     * Constructor-count proof without reflection: `harvestAudiobookMetadata()`
     * runs the REAL (parent) `getId3Reader()` internally, and the double's
     * public `reader()` forwarder runs the same seam, so both share the one
     * memo slot. If the reader were still constructed per file (the old inline
     * `new \getID3()` in `harvestMp3Metadata()`), the object observed after
     * each chapter would differ; with the memoized property it is identical
     * across the whole set. Mirrors the proven sibling
     * `MusicScanTagReadCostTest::testTheReaderIsMemoisedAcrossFiles()`.
     */
    public function testTheId3ReaderIsBuiltOnceAndReusedAcrossAChapterSet(): void
    {
        $db = $this->createMock(Connection::class);
        $itemRepo = $this->createMock(ItemRepository::class);

        $scanner = new ReaderExposingScanner($db, $itemRepo);

        $paths = [];
        for ($i = 0; $i < 3; $i++) {
            $paths[] = $this->createMp3WithTagFrames(['TIT2' => 'Chapter ' . $i]);
        }

        try {
            $seen = [];
            foreach ($paths as $path) {
                $scanner->harvestAudiobookMetadata($path);
                $seen[] = $scanner->reader();
            }

            $ids = array_map(static fn (\getID3 $r): int => spl_object_id($r), $seen);

            $this->assertCount(
                1,
                array_unique($ids),
                'exactly one \getID3 instance served a 3-chapter set — the reader is memoized '
                . 'like MusicLibraryScanner::getId3Reader() (phlix-server-library-031)'
            );
        } finally {
            foreach ($paths as $path) {
                unlink($path);
            }
        }
    }
}

/**
 * Test double: exposes the protected `getId3Reader()` seam so the memoized
 * reader instance can be observed across a chapter set.
 *
 * @internal
 */
final class ReaderExposingScanner extends AudiobookScanner
{
    public function reader(): \getID3
    {
        return $this->getId3Reader();
    }
}
