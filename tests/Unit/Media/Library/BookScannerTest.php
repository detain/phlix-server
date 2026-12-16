<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Library;

use PHPUnit\Framework\TestCase;
use Phlix\Common\Fs\LibraryRootGuard;
use Phlix\Media\Library\BookScanner;
use Phlix\Media\Library\ItemRepository;
use Workerman\MySQL\Connection;
use PHPUnit\Framework\Attributes\Test;

/**
 * Unit tests for BookScanner EPUB/PDF/CBZ harvesting functionality.
 *
 * S-library-04 (findings -016/-017/-040) adds: managed-cover placement under
 * the library storage root (jail-resident, deterministic), the root-relative
 * cover key, extension whitelisting, oversized-zip-member skipping, and the
 * repaired container.xml `rootfile` lookup — the old code never found it and
 * returned [] for every real EPUB, so several assertions here moved from
 * encoding that silence to pinning the real harvest.
 *
 * @since 0.17.0
 */
class BookScannerTest extends TestCase
{
    private Connection $db;
    private ItemRepository $itemRepo;
    private BookScanner $scanner;

    #[\Override]
    protected function setUp(): void
    {
        $this->db = $this->createMock(Connection::class);
        $this->itemRepo = new ItemRepository($this->db);
        $this->scanner = new BookScanner($this->db, $this->itemRepo);
    }

    #[Test]
    public function testHarvestEpubParsesContentOpf(): void
    {
        $tempDir = $this->makeTempDir();

        $epubPath = $tempDir . '/test.epub';

        // Create a minimal EPUB file
        $epubData = $this->createMinimalEpub();
        file_put_contents($epubPath, $epubData);

        try {
            $metadata = $this->scanner->harvestEpub($epubPath);

            // S-library-04 incidental repair: the old code never resolved
            // container.xml's namespaced, nested `rootfile`, so this returned
            // [] for EVERY EPUB. It now parses the opf for real.
            $this->assertSame('Test Book', $metadata['title'] ?? null);
            $this->assertSame('Test Author', $metadata['author'] ?? null);
            $this->assertSame('Test Publisher', $metadata['publisher'] ?? null);
            $this->assertSame('en', $metadata['language'] ?? null);
            $this->assertSame('urn:uuid:test-123', $metadata['urn'] ?? null);
            $this->assertArrayNotHasKey('isbn', $metadata);

            // No cover meta in this epub: no cover is extracted anywhere.
            $this->assertArrayNotHasKey('cover_path', $metadata);
            $this->assertArrayNotHasKey('cover_key', $metadata);
            $this->assertDirectoryDoesNotExist($tempDir . '/' . BookScanner::COVER_DIR_NAME);
        } finally {
            $this->removeTree($tempDir);
        }
    }

    #[Test]
    public function testHarvestEpubReturnsEmptyOnInvalid(): void
    {
        // Test with non-existent file
        $result = $this->scanner->harvestEpub('/non/existent/file.epub');
        $this->assertEquals([], $result);

        // Test with invalid file
        $tempDir = $this->makeTempDir();

        $invalidEpub = $tempDir . '/invalid.epub';
        file_put_contents($invalidEpub, 'this is not a valid epub');

        $result = $this->scanner->harvestEpub($invalidEpub);
        $this->assertEquals([], $result);

        $this->removeTree($tempDir);
    }

    #[Test]
    public function testHarvestPdfExtractsMetadata(): void
    {
        $tempDir = $this->makeTempDir();

        $pdfPath = $tempDir . '/test.pdf';

        // Create a minimal PDF file
        $pdfData = $this->createMinimalPdf();
        file_put_contents($pdfPath, $pdfData);

        $metadata = $this->scanner->harvestPdf($pdfPath);

        // S-library-04 (finding -040): the exif 'PDF' branch was deleted (PHP
        // exif never parses PDF); the trailer scan is the single authoritative
        // path and this assertion is it.
        $this->assertSame(['page_count' => 1], $metadata);

        $this->removeTree($tempDir);
    }

    #[Test]
    public function testHarvestCbzExtractsPagesAndCover(): void
    {
        $tempDir = $this->makeTempDir();

        $cbzPath = $tempDir . '/test.cbz';

        // Create a minimal CBZ file
        $cbzData = $this->createMinimalCbz();
        file_put_contents($cbzPath, $cbzData);

        $metadata = $this->scanner->harvestCbz($cbzPath);

        $this->assertSame(3, $metadata['page_count'] ?? null);
        $this->assertSame('Test Comic', $metadata['title'] ?? null);

        // S-library-04 (finding -016): the cover lands in the managed covers
        // directory of the scope root (here: the book file's own directory,
        // the harvestCbz default), NOT the OS temp dir, with a deterministic
        // name — the old shape was sys_get_temp_dir()/phlix_cover_<uniqid>
        // fresh per scan and jail-rejected on serve.
        $expectedKey = BookScanner::COVER_DIR_NAME . '/' . sha1($cbzPath) . '.jpg';
        $this->assertSame($expectedKey, $metadata['cover_key'] ?? null);
        $this->assertSame($tempDir . '/' . $expectedKey, $metadata['cover_path'] ?? null);
        $this->assertFileExists($metadata['cover_path']);
        $this->assertStringNotContainsString('phlix_cover_', $metadata['cover_path']);

        // Sweep the cover file + managed dir with the book dir.
        $this->removeTree($tempDir);
    }

    #[Test]
    public function testHarvestEpubCoverStoredUnderLibraryRootAndPassesJail(): void
    {
        $libraryRoot = $this->makeTempDir();
        mkdir($libraryRoot . '/books', 0755, true);
        $epubPath = $libraryRoot . '/books/test.epub';
        file_put_contents($epubPath, $this->createEpubWithCover());

        $previousRoots = getenv('PHLIX_LIBRARY_ROOTS');
        try {
            $metadata = $this->scanner->harvestEpub($epubPath, $libraryRoot);

            $expectedKey = BookScanner::COVER_DIR_NAME . '/' . sha1($epubPath) . '.jpg';
            $expectedPath = $libraryRoot . '/' . $expectedKey;
            $this->assertSame($expectedKey, $metadata['cover_key'] ?? null);
            $this->assertSame($expectedPath, $metadata['cover_path'] ?? null);
            $this->assertFileExists($expectedPath);

            // BookController::getCover() guards cover_path through LibraryRootGuard;
            // the managed placement survives the jail (legacy /tmp shapes do not).
            putenv('PHLIX_LIBRARY_ROOTS=' . $libraryRoot);
            LibraryRootGuard::reset();

            $this->assertTrue(LibraryRootGuard::assertWithinLibraryRoots($expectedPath));

            $legacy = sys_get_temp_dir() . '/phlix_cover_legacy_' . uniqid() . '.jpg';
            file_put_contents($legacy, 'x');
            try {
                $this->assertFalse(
                    LibraryRootGuard::assertWithinLibraryRoots($legacy),
                    'Legacy temp-dir covers stay jail-rejected (permanent 404, documented, no migration)'
                );
            } finally {
                unlink($legacy);
            }
        } finally {
            if ($previousRoots === false) {
                putenv('PHLIX_LIBRARY_ROOTS');
            } else {
                putenv('PHLIX_LIBRARY_ROOTS=' . $previousRoots);
            }
            LibraryRootGuard::reset();
            $this->removeTree($libraryRoot);
        }
    }

    #[Test]
    public function testHarvestEpubSkipsNonImageCoverExtension(): void
    {
        $libraryRoot = $this->makeTempDir();
        $epubPath = $libraryRoot . '/hostile.epub';
        file_put_contents(
            $epubPath,
            $this->createEpubWithCover('evil.php', '<?php echo "not an image"; ?>')
        );

        try {
            $metadata = $this->scanner->harvestEpub($epubPath, $libraryRoot);

            // Metadata still parses; the manifest-named non-image never becomes
            // a file on disk (finding -016 extension whitelist).
            $this->assertSame('Test Book', $metadata['title'] ?? null);
            $this->assertArrayNotHasKey('cover_path', $metadata);
            $this->assertArrayNotHasKey('cover_key', $metadata);
            $this->assertFileDoesNotExist(
                $libraryRoot . '/' . BookScanner::COVER_DIR_NAME . '/' . sha1($epubPath) . '.php'
            );
            $this->assertDirectoryDoesNotExist($libraryRoot . '/' . BookScanner::COVER_DIR_NAME);
        } finally {
            $this->removeTree($libraryRoot);
        }
    }

    #[Test]
    public function testOversizedZipMemberIsSkippedNotInflated(): void
    {
        // S-library-04 (finding -017): members declared past their ceiling are
        // skipped with a log and never inflated into memory — no OOM, scan
        // keeps running, metadata degrades honestly.
        $libraryRoot = $this->makeTempDir();
        $epubPath = $libraryRoot . '/giant-cover.epub';
        file_put_contents(
            $epubPath,
            $this->createEpubWithCover('images/cover.jpg', str_repeat('B', 6 * 1024 * 1024))
        );

        try {
            $metadata = $this->scanner->harvestEpub($epubPath, $libraryRoot);

            $this->assertSame('Test Book', $metadata['title'] ?? null);
            $this->assertArrayNotHasKey('cover_path', $metadata);
            $this->assertDirectoryDoesNotExist($libraryRoot . '/' . BookScanner::COVER_DIR_NAME);
        } finally {
            $this->removeTree($libraryRoot);
        }
    }

    #[Test]
    public function testHarvestCbzSkipsOversizedComicInfoWithoutCrash(): void
    {
        $libraryRoot = $this->makeTempDir();
        $cbzPath = $libraryRoot . '/giant-info.cbz';

        $zip = new \ZipArchive();
        $zip->open($cbzPath, \ZipArchive::CREATE);
        // Valid XML, 2 MB > the 1 MB metadata ceiling: skipped unread.
        $zip->addFromString(
            'ComicInfo.xml',
            '<?xml version="1.0"?><ComicInfo><Title>Giant</Title>'
            . '<Pad>' . str_repeat('A', 2 * 1024 * 1024) . '</Pad></ComicInfo>'
        );
        $zip->addFromString('page1.jpg', $this->minimalJpeg());
        $zip->addFromString('page2.jpg', $this->minimalJpeg());
        $zip->addFromString('page3.jpg', $this->minimalJpeg());
        $zip->close();

        try {
            $metadata = $this->scanner->harvestCbz($cbzPath, $libraryRoot);

            // ComicInfo fields absent; page count falls back to the image list;
            // the small cover still stores. No exception, no inflated read.
            $this->assertArrayNotHasKey('title', $metadata);
            $this->assertSame(3, $metadata['page_count'] ?? null);
            $this->assertSame(
                $libraryRoot . '/' . BookScanner::COVER_DIR_NAME . '/' . sha1($cbzPath) . '.jpg',
                $metadata['cover_path'] ?? null
            );
        } finally {
            $this->removeTree($libraryRoot);
        }
    }

    #[Test]
    public function testScanBookLibraryStoresCoverInLibraryRoot(): void
    {
        $libraryRoot = $this->makeTempDir();
        $cbzFile = $libraryRoot . '/01 - Test Comic.cbz';
        file_put_contents($cbzFile, $this->createMinimalCbz());

        $previousRoots = getenv('PHLIX_LIBRARY_ROOTS');
        try {
            $results = [];
            foreach ($this->scanner->scanBookLibrary('test-lib-book-123', $libraryRoot) as $item) {
                $results[] = $item;
            }

            $this->assertCount(1, $results);
            // scanBookLibrary yields the metadata ARRAY (the repository
            // encodes it on create); do not double-decode.
            $metadata = $results[0]['metadata_json'];
            $this->assertIsArray($metadata);

            // scanBookLibrary threads the library path into the harvesters
            // (finding -016): the yielded metadata points inside the library.
            $coverPath = $metadata['cover_path'] ?? null;
            $this->assertIsString($coverPath);
            $this->assertStringStartsWith(
                $libraryRoot . '/' . BookScanner::COVER_DIR_NAME . '/',
                $coverPath
            );

            putenv('PHLIX_LIBRARY_ROOTS=' . $libraryRoot);
            LibraryRootGuard::reset();
            $this->assertTrue(LibraryRootGuard::assertWithinLibraryRoots($coverPath));
        } finally {
            if ($previousRoots === false) {
                putenv('PHLIX_LIBRARY_ROOTS');
            } else {
                putenv('PHLIX_LIBRARY_ROOTS=' . $previousRoots);
            }
            LibraryRootGuard::reset();
            $this->removeTree($libraryRoot);
        }
    }

    #[Test]
    public function testIsBookExtension(): void
    {
        $this->assertTrue($this->scanner->isBookExtension('epub'));
        $this->assertTrue($this->scanner->isBookExtension('pdf'));
        $this->assertTrue($this->scanner->isBookExtension('cbz'));
        $this->assertTrue($this->scanner->isBookExtension('EPUB'));
        $this->assertTrue($this->scanner->isBookExtension('PDF'));
        $this->assertTrue($this->scanner->isBookExtension('CBZ'));

        $this->assertFalse($this->scanner->isBookExtension('mp3'));
        $this->assertFalse($this->scanner->isBookExtension('mp4'));
        $this->assertFalse($this->scanner->isBookExtension('jpg'));
    }

    /**
     * Fresh scratch directory under the OS temp root.
     */
    private function makeTempDir(): string
    {
        $dir = sys_get_temp_dir() . '/phlix_test_' . uniqid();
        mkdir($dir, 0755, true);
        return $dir;
    }

    /**
     * Removes a directory tree the test owns (test-managed scratch only).
     */
    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }

    /**
     * Creates a minimal EPUB file for testing.
     */
    private function createMinimalEpub(): string
    {
        $zip = new \ZipArchive();
        $tempFile = tempnam(sys_get_temp_dir(), 'epub_');
        unlink($tempFile);
        $zip->open($tempFile, \ZipArchive::CREATE);

        // Add container.xml
        $container = '<?xml version="1.0" encoding="UTF-8"?>
<container version="1.0" xmlns="urn:oasis:names:tc:opendocument:xmlns:container">
  <rootfiles>
    <rootfile full-path="content.opf" media-type="application/oebps-package+xml"/>
  </rootfiles>
</container>';
        $zip->addFromString('META-INF/container.xml', $container);

        // Add content.opf
        $contentOpf = '<?xml version="1.0" encoding="UTF-8"?>
<package xmlns="http://www.idpf.org/2007/opf" version="3.0" unique-identifier="uid">
  <metadata xmlns:dc="http://purl.org/dc/elements/1.1/">
    <dc:title>Test Book</dc:title>
    <dc:creator>Test Author</dc:creator>
    <dc:publisher>Test Publisher</dc:publisher>
    <dc:language>en</dc:language>
    <dc:identifier>urn:uuid:test-123</dc:identifier>
  </metadata>
  <manifest>
    <item id="nav" href="nav.xhtml" media-type="application/xhtml+xml"/>
  </manifest>
  <spine>
    <itemref idref="nav"/>
  </spine>
</package>';
        $zip->addFromString('content.opf', $contentOpf);

        // Add minimal nav.xhtml
        $nav = '<?xml version="1.0" encoding="UTF-8"?>
<html xmlns="http://www.w3.org/1999/xhtml">
<body>
  <nav epub:type="toc"><h1>Test</h1></nav>
</body>
</html>';
        $zip->addFromString('nav.xhtml', $nav);

        $zip->close();

        $content = file_get_contents($tempFile) ?: '';
        unlink($tempFile);

        return $content;
    }

    /**
     * Creates an EPUB whose opf declares a cover image via the
     * `<meta name="cover">` form the scanner understands.
     *
     * @param string $coverHref  Manifest href (extension is what the scanner whitelists).
     * @param string $coverBytes Member bytes (default: a minimal JPEG).
     */
    private function createEpubWithCover(string $coverHref = 'images/cover.jpg', ?string $coverBytes = null): string
    {
        $zip = new \ZipArchive();
        $tempFile = tempnam(sys_get_temp_dir(), 'epub_');
        unlink($tempFile);
        $zip->open($tempFile, \ZipArchive::CREATE);

        $container = '<?xml version="1.0" encoding="UTF-8"?>
<container version="1.0" xmlns="urn:oasis:names:tc:opendocument:xmlns:container">
  <rootfiles>
    <rootfile full-path="content.opf" media-type="application/oebps-package+xml"/>
  </rootfiles>
</container>';
        $zip->addFromString('META-INF/container.xml', $container);

        $contentOpf = '<?xml version="1.0" encoding="UTF-8"?>
<package xmlns="http://www.idpf.org/2007/opf" version="3.0" unique-identifier="uid">
  <metadata xmlns:dc="http://purl.org/dc/elements/1.1/">
    <dc:title>Test Book</dc:title>
    <dc:creator>Test Author</dc:creator>
    <dc:publisher>Test Publisher</dc:publisher>
    <dc:language>en</dc:language>
    <dc:identifier>urn:uuid:test-123</dc:identifier>
    <meta name="cover" content="cover-image"/>
  </metadata>
  <manifest>
    <item id="nav" href="nav.xhtml" media-type="application/xhtml+xml"/>
    <item id="cover-image" href="' . $coverHref . '" media-type="application/octet-stream"/>
  </manifest>
  <spine>
    <itemref idref="nav"/>
  </spine>
</package>';
        $zip->addFromString('content.opf', $contentOpf);
        $zip->addFromString('images/' . basename($coverHref), $coverBytes ?? $this->minimalJpeg());

        $zip->close();

        $content = file_get_contents($tempFile) ?: '';
        unlink($tempFile);

        return $content;
    }

    /**
     * Creates a minimal PDF file for testing.
     */
    private function createMinimalPdf(): string
    {
        // Minimal PDF structure
        $pdf = '%PDF-1.4
1 0 obj
<< /Type /Catalog /Pages 2 0 R >>
endobj
2 0 obj
<< /Type /Pages /Kids [3 0 R] /Count 1 >>
endobj
3 0 obj
<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] >>
endobj
xref
0 4
0000000000 65535 f
0000000009 00000 n
0000000058 00000 n
0000000115 00000 n
trailer
<< /Size 4 /Root 1 0 R >>
startxref
196
%%EOF';

        return $pdf;
    }

    /**
     * A byte string a zip member can hold that the scanners treat as an image
     * (header-only JPEG).
     */
    private function minimalJpeg(): string
    {
        return "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00" .
               "\xFF\xDB\x00C\x00\x08\x06\x06\x07\x06\x05\x08\x07\x07\x07\x09\x09\x08" .
               "\x0A\x0C\x14\x0D\x0C\x0B\x0B\x0C\x19\x12\x13\x0F\x14\x1D\x1A\x1F\x1E" .
               "\x1D\x1A\x1C\x1C .*\x1F'\x22,#\x1C\x1E\x1E\xFF\xC0\x00\x0B\x08\x00\x01" .
               "\x00\x01\x01\x01\x11\x00" .
               "\xFF\xC4\x00\x1F\x00\x00\x01\x05\x01\x01\x01\x01\x01\x01\x00\x00\x00" .
               "\x00\x00\x00\x00\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0A\x0B" .
               "\xFF\xC4\x00\xB5\x10\x00\x02\x01\x03\x03\x02\x04\x03\x05\x05\x04\x04" .
               "\x00\x00\x01\x7D\x01\x02\x03\x00\x04\x11\x05\x12\x21\x31\x41\x06\x13" .
               "\x51\x61\x07\x22\x71\x14\x32\x81\x91\xA1\x08\x23\x42\xB1\xC1\x15\x52" .
               "\xD1\xF0\x24\x33\x62\x72\x82\x09\x0A\x16\x17\x18\x19\x1A\x25\x26\x27" .
               "\x28\x29\x2A\x34\x35\x36\x37\x38\x39\x3A\x43\x44\x45\x46\x47\x48\x49" .
               "\x4A\x53\x54\x55\x56\x57\x58\x59\x5A\x63\x64\x65\x66\x67\x68\x69\x6A" .
               "\x73\x74\x75\x76\x77\x78\x79\x7A\x83\x84\x85\x86\x87\x88\x89\x8A\x92\x93" .
               "\x94\x95\x96\x97\x98\x99\x9A\xA2\xA3\xA4\xA5\xA6\xA7\xA8\xA9\xAA\xB2" .
               "\xB3\xB4\xB5\xB6\xB7\xB8\xB9\xBA\xC2\xC3\xC4\xC5\xC6\xC7\xC8\xC9\xCA" .
               "\xD2\xD3\xD4\xD5\xD6\xD7\xD8\xD9\xDA\xE1\xE2\xE3\xE4\xE5\xE6\xE7\xE8\xE9" .
               "\xEA\xF1\xF2\xF3\xF4\xF5\xF6\xF7\xF8\xF9\xFA" .
               "\xFF\xDA\x00\x08\x01\x01\x00\x00\x3F\x00\xFB\xD5\xDB\x20\xA8\xE3" .
               str_repeat("\x00", 100) .
               "\xFF\xD9";
    }

    /**
     * Creates a minimal CBZ file for testing.
     */
    private function createMinimalCbz(): string
    {
        $zip = new \ZipArchive();
        $tempFile = tempnam(sys_get_temp_dir(), 'cbz_');
        unlink($tempFile);
        $zip->open($tempFile, \ZipArchive::CREATE);

        // Add ComicInfo.xml
        $comicInfo = '<?xml version="1.0" encoding="UTF-8"?>
<ComicInfo>
  <Title>Test Comic</Title>
  <Series>Test Series</Series>
  <Volume>1</Volume>
  <Writer>Test Writer</Writer>
  <PageCount>3</PageCount>
</ComicInfo>';
        $zip->addFromString('ComicInfo.xml', $comicInfo);

        // Add minimal JPEG images
        $jpeg = $this->minimalJpeg();
        $zip->addFromString('page1.jpg', $jpeg);
        $zip->addFromString('page2.jpg', $jpeg);
        $zip->addFromString('page3.jpg', $jpeg);

        $zip->close();

        $content = file_get_contents($tempFile) ?: '';
        unlink($tempFile);

        return $content;
    }
}
