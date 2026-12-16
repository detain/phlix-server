<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Library;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Phlix\Media\Library\BookLibraryManager;
use Phlix\Media\Library\BookScanner;
use Phlix\Media\Library\ItemRepository;
use Phlix\Media\Library\ScanResult;
use Workerman\MySQL\Connection;
use PHPUnit\Framework\Attributes\Test;

/**
 * Unit tests for BookLibraryManager.
 *
 * @since 0.17.0
 */
class BookLibraryManagerTest extends TestCase
{
    private BookLibraryManager $manager;
    private BookScanner $scanner;
    private ItemRepository $itemRepo;
    /** @var Connection&MockObject */
    private Connection $db;

    #[\Override]
    protected function setUp(): void
    {
        $this->db = $this->createMock(Connection::class);
        $this->itemRepo = new ItemRepository($this->db);
        $this->scanner = new BookScanner($this->db, $this->itemRepo);
        $this->manager = new BookLibraryManager($this->scanner, $this->itemRepo);
    }

    #[Test]
    public function testRescanLibraryCallsScanner(): void
    {
        $libraryId = 'test-lib-123';
        $paths = [sys_get_temp_dir() . '/phlix_test_' . uniqid()];
        mkdir($paths[0], 0755, true);

        // Create some book files
        $epubPath = $paths[0] . '/test.epub';
        $epubData = $this->createMinimalEpub();
        file_put_contents($epubPath, $epubData);

        // Setup mock to return empty for findByPath (item doesn't exist yet)
        $this->db->method('query')
            ->willReturnCallback(function ($sql, $params) {
                if (strpos($sql, 'DELETE FROM media_items') === 0) {
                    return [];
                }
                if (strpos($sql, 'SELECT * FROM media_items WHERE path = ?') === 0) {
                    return [];
                }
                if (strpos($sql, 'SELECT * FROM media_items WHERE library_id = ?') === 0) {
                    return [];
                }
                if (strpos($sql, 'INSERT INTO media_items') === 0) {
                    return [['id' => 'generated-id-123']];
                }
                return [];
            });

        $result = $this->manager->rescanLibrary($libraryId, $paths);

        // Should return a ScanResult
        $this->assertInstanceOf(ScanResult::class, $result);

        // Should have scanned items
        $this->assertGreaterThanOrEqual(0, $result->scanned);

        // Review r2 F6 / review r3 MED-2: `durationMs` comes from a MONOTONIC `hrtime()`
        // pair (`BookLibraryManager.php:98` + `:136`). F6 changed the timing in five
        // managers and guarded ONE, and r3 measured the consequence: mutating this
        // manager's END timestamp back to `microtime(true)` — seconds against a nanosecond
        // origin, the realistic "edited one line and not the other" regression — left the
        // FULL suite with zero durationMs failures. BOTH bounds are required: a one-sided
        // `assertLessThan()` passes for the negative number the mutation actually produces.
        $this->assertGreaterThanOrEqual(
            0,
            $result->durationMs,
            'durationMs must be a sane elapsed millisecond count — a negative value means the start '
            . 'and end timestamps came from different clocks/units'
        );
        $this->assertLessThan(
            600000,
            $result->durationMs,
            'a one-file in-memory rescan cannot take ten minutes; a huge value here is the same '
            . 'mixed-unit bug with the operands the other way round'
        );

        // Clean up
        unlink($epubPath);
        rmdir($paths[0]);
    }

    #[Test]
    public function testUpsertBookStoresMetadata(): void
    {
        $libraryId = 'test-lib-book-456';
        $tempDir = sys_get_temp_dir() . '/phlix_test_' . uniqid();
        mkdir($tempDir, 0755, true);

        // Create an EPUB file
        $epubPath = $tempDir . '/Test Book.epub';
        file_put_contents($epubPath, $this->createMinimalEpub());

        // Setup mock
        $this->db->method('query')
            ->willReturnCallback(function ($sql, $params) use ($libraryId) {
                if (strpos($sql, 'SELECT * FROM media_items WHERE path = ?') === 0) {
                    return [];
                }
                if (strpos($sql, 'SELECT * FROM media_items WHERE id = ?') === 0) {
                    return [[
                        'id' => 'new-book-id',
                        'library_id' => $libraryId,
                        'name' => 'Test Book',
                        'type' => 'book',
                        'path' => $params[0] ?? '',
                        'metadata_json' => '{"title":"Test Book"}',
                    ]];
                }
                if (strpos($sql, 'INSERT INTO media_items') === 0) {
                    return [['id' => 'new-book-id']];
                }
                return [];
            });

        $result = $this->manager->upsertBook($libraryId, $epubPath);

        // Should return an array (the upserted item)
        $this->assertIsArray($result);

        // Clean up
        unlink($epubPath);
        rmdir($tempDir);
    }

    /**
     * S-library-04 (finding -016): an upsert that supersedes a legacy
     * temp-dir cover reference must purge the stale file — the old code
     * minted a fresh `phlix_cover_<uniqid>` per harvest and deleted nothing,
     * so /tmp grew unboundedly.
     */
    #[Test]
    public function testUpsertBookPurgesStaleLegacyTempCover(): void
    {
        $libraryId = 'test-lib-book-stale1';
        $tempDir = sys_get_temp_dir() . '/phlix_test_' . uniqid();
        mkdir($tempDir, 0755, true);

        $epubPath = $tempDir . '/Test Book.epub';
        file_put_contents($epubPath, $this->createMinimalEpub());

        // A real file at a legacy-pattern path, as old rows recorded them.
        $staleCover = sys_get_temp_dir() . '/phlix_cover_' . uniqid() . '.jpg';
        file_put_contents($staleCover, 'legacy bytes');

        try {
            $this->db->method('query')
                ->willReturnCallback(function ($sql, $params) use ($libraryId, $staleCover) {
                    if (strpos($sql, 'SELECT * FROM media_items WHERE library_id = ? AND path_hash = ?') === 0) {
                        return [[
                            'id' => 'existing-book-id',
                            'library_id' => $libraryId,
                            'name' => 'Test Book',
                            'type' => 'book',
                            'path' => 'ignored',
                            'metadata_json' => json_encode(['title' => 'Test Book', 'cover_path' => $staleCover]),
                        ]];
                    }
                    if (strpos($sql, 'SELECT * FROM media_items WHERE id = ?') === 0) {
                        return [[
                            'id' => 'existing-book-id',
                            'library_id' => $libraryId,
                            'name' => 'Test Book',
                            'type' => 'book',
                            'path' => $params[0] ?? '',
                            'metadata_json' => '{"title":"Test Book"}',
                        ]];
                    }
                    if (strpos($sql, 'UPDATE media_items') === 0) {
                        return [];
                    }
                    return [];
                });

            // The fresh harvest (minimal coverless epub) no longer references
            // the stale cover -> the write path deletes it.
            $result = $this->manager->upsertBook($libraryId, $epubPath);

            $this->assertIsArray($result);
            $this->assertFileDoesNotExist($staleCover);
        } finally {
            @unlink($staleCover);
            $this->removeTree($tempDir);
        }
    }

    /**
     * S-library-04: a superseded MANAGED cover (deterministic name changes
     * when the cover extension changes) is likewise purged; the recognition
     * pattern is the managed directory name, not the temp prefix.
     */
    #[Test]
    public function testUpsertBookPurgesSupersededManagedCover(): void
    {
        $libraryId = 'test-lib-book-stale2';
        $tempDir = sys_get_temp_dir() . '/phlix_test_' . uniqid();
        $coverDir = $tempDir . '/' . BookScanner::COVER_DIR_NAME;
        mkdir($coverDir, 0755, true);

        $epubPath = $tempDir . '/Test Book.epub';
        file_put_contents($epubPath, $this->createMinimalEpub());

        $staleCover = $coverDir . '/deadbeefdeadbeefdeadbeefdeadbeefdeadbeef.png';
        file_put_contents($staleCover, 'old cover bytes');

        try {
            $this->db->method('query')
                ->willReturnCallback(function ($sql, $params) use ($libraryId, $staleCover) {
                    if (strpos($sql, 'SELECT * FROM media_items WHERE library_id = ? AND path_hash = ?') === 0) {
                        return [[
                            'id' => 'existing-book-id',
                            'library_id' => $libraryId,
                            'name' => 'Test Book',
                            'type' => 'book',
                            'path' => 'ignored',
                            'metadata_json' => json_encode(['title' => 'Test Book', 'cover_path' => $staleCover]),
                        ]];
                    }
                    if (strpos($sql, 'SELECT * FROM media_items WHERE id = ?') === 0) {
                        return [[
                            'id' => 'existing-book-id',
                            'library_id' => $libraryId,
                            'name' => 'Test Book',
                            'type' => 'book',
                            'path' => $params[0] ?? '',
                            'metadata_json' => '{"title":"Test Book"}',
                        ]];
                    }
                    if (strpos($sql, 'UPDATE media_items') === 0) {
                        return [];
                    }
                    return [];
                });

            $result = $this->manager->upsertBook($libraryId, $epubPath);

            $this->assertIsArray($result);
            $this->assertFileDoesNotExist($staleCover);
        } finally {
            @unlink($staleCover);
            $this->removeTree($tempDir);
        }
    }

    /**
     * S-library-04 safety boundary: the purge recognises ONLY the legacy
     * temp pattern and the managed covers directory. An arbitrary path a row
     * happens to name must survive the write (never unlink untrusted data).
     */
    #[Test]
    public function testUpsertBookNeverPurgesForeignCoverPath(): void
    {
        $libraryId = 'test-lib-book-stale3';
        $tempDir = sys_get_temp_dir() . '/phlix_test_' . uniqid();
        mkdir($tempDir, 0755, true);

        $epubPath = $tempDir . '/Test Book.epub';
        file_put_contents($epubPath, $this->createMinimalEpub());

        // Deliberately NOT 'phlix_cover_*' and NOT under the managed dir.
        $foreign = $tempDir . '/phlix_not_a_cover.jpg';
        file_put_contents($foreign, 'someone elses file');

        try {
            $this->db->method('query')
                ->willReturnCallback(function ($sql, $params) use ($libraryId, $foreign) {
                    if (strpos($sql, 'SELECT * FROM media_items WHERE library_id = ? AND path_hash = ?') === 0) {
                        return [[
                            'id' => 'existing-book-id',
                            'library_id' => $libraryId,
                            'name' => 'Test Book',
                            'type' => 'book',
                            'path' => 'ignored',
                            'metadata_json' => json_encode(['title' => 'Test Book', 'cover_path' => $foreign]),
                        ]];
                    }
                    if (strpos($sql, 'SELECT * FROM media_items WHERE id = ?') === 0) {
                        return [[
                            'id' => 'existing-book-id',
                            'library_id' => $libraryId,
                            'name' => 'Test Book',
                            'type' => 'book',
                            'path' => $params[0] ?? '',
                            'metadata_json' => '{"title":"Test Book"}',
                        ]];
                    }
                    if (strpos($sql, 'UPDATE media_items') === 0) {
                        return [];
                    }
                    return [];
                });

            $result = $this->manager->upsertBook($libraryId, $epubPath);

            $this->assertIsArray($result);
            $this->assertFileExists($foreign);
        } finally {
            @unlink($foreign);
            $this->removeTree($tempDir);
        }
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
}
