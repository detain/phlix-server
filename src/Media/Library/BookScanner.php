<?php

/**
 * Phlix media server component: Library.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Media\Library;

use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Common\Logger\StructuredLogger;
use Workerman\MySQL\Connection;
use SplFileInfo;

/**
 * BookScanner discovers and indexes book files (EPUB, PDF, CBZ).
 *
 * This class extends MediaScanner to handle book-specific file formats,
 * extracting metadata from EPUB content.opf, PDF metadata, and CBZ
 * ComicInfo.xml files.
 *
 * @author Phlix Development Team
 * @version 1.0.0
 * @description Scanner for EPUB, PDF, and CBZ book files
 * @since 0.17.0
 */
class BookScanner extends MediaScanner
{
    /** @var array<string, array<string>> Supported book file extensions by format */
    private const BOOK_EXTENSIONS = [
        'epub' => ['epub'],
        'pdf' => ['pdf'],
        'cbz' => ['cbz'],
    ];

    /**
     * Managed cover directory inside the library storage root (S-library-04).
     *
     * Covers extracted from EPUB/CBZ archives are written to
     * `<root>/<COVER_DIR_NAME>/<sha1(book path)>.<ext>` — inside the library
     * jail, so {@see \Phlix\Common\Fs\LibraryRootGuard} containment in
     * BookController::getCover() passes instead of permanently 404-ing every
     * extracted cover, and deterministic per book, so a rescan overwrites the
     * same file instead of leaking a new one per pass (finding -016). Public
     * so the metadata-write cleanup in {@see BookLibraryManager} can recognise
     * managed paths without duplicating the name.
     */
    public const COVER_DIR_NAME = '.phlix-book-covers';

    /**
     * @var list<string> Cover extensions the manifest may name (S-library-04).
     * The EPUB manifest is archive-supplied (hostile) data: the old code pasted
     * its extension straight into a filename. Only real image extensions are
     * extracted; anything else leaves the item coverless.
     */
    private const COVER_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

    /** @var int Read ceiling for META-INF/container.xml (KB-scale by nature; finding -017). */
    private const MAX_CONTAINER_XML_BYTES = 65536;

    /** @var int Read ceiling for content.opf (finding -017). */
    private const MAX_METADATA_XML_BYTES = 1048576;

    /** @var int Read ceiling for a cover image member (finding -017). */
    private const MAX_COVER_BYTES = 5242880;

    /** @var StructuredLogger|null Logger instance */
    private ?StructuredLogger $logger = null;

    /**
     * Constructor for BookScanner.
     *
     * @param Connection $db Database connection
     * @param ItemRepository $itemRepository Repository for media item operations
     * @param StructuredLogger|null $logger Optional custom logger
     * @param \Psr\EventDispatcher\EventDispatcherInterface|null $eventDispatcher Optional PSR-14 dispatcher
     */
    public function __construct(
        Connection $db,
        ItemRepository $itemRepository,
        ?StructuredLogger $logger = null,
        ?\Psr\EventDispatcher\EventDispatcherInterface $eventDispatcher = null
    ) {
        parent::__construct($db, $itemRepository, $logger, $eventDispatcher);
        $this->logger = $logger ?? $this->createDefaultLogger();
    }

    /**
     * The shared MEDIA-channel logger — not a private one in a temp directory.
     *
     * The old body `mkdir()`ed a `sys_get_temp_dir()/phlix_media_<uniqid>`
     * directory on every construction and pointed a private `StructuredLogger`
     * at a log file inside it — a per-instance leak that survived for the life
     * of the worker. `LoggerFactory::get()` returns one cached instance per
     * channel, so the whole family shares a single logger.
     *
     * @return StructuredLogger The shared MEDIA channel logger, routed by
     *         `config/logger.php` to `.logs/app.log` and `.logs/error.log` —
     *         an install-dir destination that creates no directory.
     */
    private function createDefaultLogger(): StructuredLogger
    {
        return LoggerFactory::get(LogChannels::MEDIA);
    }

    /**
     * Reads one zip member under an explicit uncompressed-size ceiling.
     *
     * S-library-04 (finding -017): all five former `getFromName()` sites read
     * the WHOLE member into memory. A multi-MB EPUB/CBZ member — the classic
     * deflate-bomb ratio — exploded the scan process, and the scheduled scan
     * respawned into the same kill (crash-loop). Two belts here: the central
     * directory's declared size is checked FIRST (an oversized member is
     * skipped with a log and never inflated at all), and `getFromName()`'s
     * own maxlen caps the read in case the directory lies about the size.
     *
     * @param \ZipArchive $za        Open archive.
     * @param string      $entry     Member name.
     * @param int         $maxBytes  Hard ceiling for the member.
     * @param string      $context   Log context (which harvest path).
     * @return string|null Member bytes, or null when absent/oversized/read-failed.
     */
    private function readMemberCapped(\ZipArchive $za, string $entry, int $maxBytes, string $context): ?string
    {
        $stat = $za->statName($entry);
        if (!is_array($stat)) {
            return null;
        }

        $declared = $stat['size'] ?? null;
        if (is_int($declared) && $declared > $maxBytes) {
            $this->logger?->warning('Skipped oversized zip member during book scan', [
                'entry' => $entry,
                'declared_size' => $declared,
                'max_bytes' => $maxBytes,
                'context' => $context,
            ]);
            return null;
        }

        $data = $za->getFromName($entry, $maxBytes);
        return is_string($data) ? $data : null;
    }

    /**
     * Persists extracted cover bytes into the managed covers directory.
     *
     * S-library-04 (finding -016): covers used to land in
     * `sys_get_temp_dir()/phlix_cover_<uniqid>.<ext>` with that absolute path
     * persisted in metadata. Two failures at once: the serve-time jail
     * ({@see \Phlix\Common\Fs\LibraryRootGuard}) rejects every /tmp path, so
     * book covers 404 PERMANENTLY (and a PrivateTmp restart even unlinks the
     * files the DB still points at); and nothing ever deleted them, so /tmp
     * grew unboundedly rescan after rescan. Managed placement fixes both:
     * deterministic name (overwrite, zero accumulation), under the library
     * storage root (jail passes), plus the relative key persisted alongside.
     *
     * @param string $data       Cover bytes.
     * @param string $extension  Whitelisted extension (caller has validated).
     * @param string $scopeRoot  Library storage root the cover lives under.
     * @param string $bookPath   Absolute path of the book the cover came from.
     * @return array{path: string, key: string}|null Null when the write failed.
     */
    private function storeCover(string $data, string $extension, string $scopeRoot, string $bookPath): ?array
    {
        $root = rtrim($scopeRoot, '/');
        $dir = $root . '/' . self::COVER_DIR_NAME;

        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            $this->logger?->warning('Could not create managed book-cover directory', ['dir' => $dir]);
            return null;
        }

        $key = self::COVER_DIR_NAME . '/' . sha1($bookPath) . '.' . $extension;
        $absolute = $root . '/' . $key;

        if (@file_put_contents($absolute, $data) === false) {
            $this->logger?->warning('Could not write managed book cover', ['path' => $absolute]);
            return null;
        }

        return ['path' => $absolute, 'key' => $key];
    }

    /**
     * Checks if an extension represents a book file.
     *
     * @param string $extension File extension (without dot)
     * @return bool True if the extension is a supported book format
     *
     * @since 0.17.0
     */
    #[\Override]
    public function isBookExtension(string $extension): bool
    {
        $extension = strtolower($extension);
        foreach (self::BOOK_EXTENSIONS as $extensions) {
            if (in_array($extension, $extensions, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Extracts metadata from an EPUB file.
     *
     * Parses the container.xml to find content.opf, then extracts
     * metadata elements including title, creator, publisher, ISBN,
     * language, publication date, and description. Also extracts
     * the cover image if present.
     *
     * @param string      $path         Absolute path to the EPUB file
     * @param string|null $libraryRoot  Library storage root to store extracted
     *                                  covers under (S-library-04); defaults to
     *                                  the book file's own directory, which is
     *                                  itself inside the library root.
     * @return array<string, mixed> Extracted metadata:
     *   - title: string|null
     *   - author: string|null
     *   - publisher: string|null
     *   - isbn: string|null
     *   - language: string|null
     *   - pub_date: string|null (ISO 8601)
     *   - description: string|null
     *   - cover_path: string|null (managed cover file under $libraryRoot)
     *   - cover_key: string|null (root-relative key mirroring cover_path)
     *
     * @since 0.17.0
     */
    public function harvestEpub(string $path, ?string $libraryRoot = null): array
    {
        if (!file_exists($path) || !is_readable($path)) {
            return [];
        }

        $za = new \ZipArchive();
        if ($za->open($path) !== true) {
            return [];
        }

        try {
            // Find container.xml to locate content.opf
            $containerXml = $this->readMemberCapped(
                $za,
                'META-INF/container.xml',
                self::MAX_CONTAINER_XML_BYTES,
                'epub-container'
            );
            if ($containerXml === null) {
                return [];
            }

            $container = @simplexml_load_string($containerXml);
            // S-library-04 incidental repair: `rootfile` is nested under
            // `rootfiles` AND inside container.xml's default namespace. The
            // old `isset($container->rootfile)` direct-child property lookup
            // never matched — harvestEpub returned [] for EVERY real EPUB
            // (the old tests encoded that silence as `assertSame([])`).
            // XPath unprefixed names resolve against the NULL namespace, so
            // match on local-name() — same result the registered `dc:` prefix
            // gives for the opf queries below.
            $rootfileNodes = $container === false ? false : $container->xpath("//*[local-name()='rootfile']");
            if (!is_array($rootfileNodes) || count($rootfileNodes) === 0) {
                return [];
            }

            // Get the path to content.opf
            /** @var \SimpleXMLElement $rootfile */
            $rootfile = $rootfileNodes[0];
            $opfPath = (string)($rootfile['full-path'] ?? '');
            if (empty($opfPath)) {
                return [];
            }

            // Parse content.opf
            $opfXml = $this->readMemberCapped($za, $opfPath, self::MAX_METADATA_XML_BYTES, 'epub-opf');
            if ($opfXml === null) {
                return [];
            }

            $opf = @simplexml_load_string($opfXml);
            if ($opf === false) {
                return [];
            }

            // Register Dublin Core namespace
            $opf->registerXPathNamespace('dc', 'http://purl.org/dc/elements/1.1/');
            $opf->registerXPathNamespace('opf', 'http://www.idpf.org/2007/opf');

            $metadata = [];

            // Extract title
            $titleNodes = $opf->xpath('//dc:title');
            if (is_array($titleNodes) && count($titleNodes) > 0) {
                $metadata['title'] = trim((string)($titleNodes[0]));
            }

            // Extract creator (author)
            $creatorNodes = $opf->xpath('//dc:creator');
            if (is_array($creatorNodes) && count($creatorNodes) > 0) {
                $metadata['author'] = trim((string)($creatorNodes[0]));
            }

            // Extract publisher
            $publisherNodes = $opf->xpath('//dc:publisher');
            if (is_array($publisherNodes) && count($publisherNodes) > 0) {
                $metadata['publisher'] = trim((string)($publisherNodes[0]));
            }

            // Extract identifier (ISBN or URN)
            $identifierNodes = $opf->xpath('//dc:identifier');
            if (is_array($identifierNodes) && count($identifierNodes) > 0) {
                foreach ($identifierNodes as $identifier) {
                    $value = trim((string)$identifier);
                    // Check if it's an ISBN
                    $isbnPattern = '/(?:ISBN(?:-1[03])?:?\s*)?(?=[0-9X]{10}$|(?=(?:[0-9]+[-\s]){3})'
                        . '[-\s0-9X]{13}$|97[89][0-9]{10}$|(?=(?:[0-9]+[-\s]){4})'
                        . '[-\s0-9]{17}$)(?:97[89][-\s]?)?[0-9]{1,5}[-\s]?[0-9]+[-\s]?[0-9]+[-\s]?[0-9X]$/i';
                    if (preg_match($isbnPattern, $value)) {
                        $metadata['isbn'] = preg_replace('/[^0-9X]/', '', $value);
                        break;
                    }
                }
                // Fallback to first identifier as URN
                if (!isset($metadata['isbn'])) {
                    $metadata['urn'] = trim((string)($identifierNodes[0]));
                }
            }

            // Extract language
            $languageNodes = $opf->xpath('//dc:language');
            if (is_array($languageNodes) && count($languageNodes) > 0) {
                $metadata['language'] = trim((string)($languageNodes[0]));
            }

            // Extract publication date
            $dateNodes = $opf->xpath('//dc:date');
            if (is_array($dateNodes) && count($dateNodes) > 0) {
                $metadata['pub_date'] = trim((string)($dateNodes[0]));
            }

            // Extract description
            $descNodes = $opf->xpath('//dc:description');
            if (is_array($descNodes) && count($descNodes) > 0) {
                $metadata['description'] = trim((string)($descNodes[0]));
            }

            // Try to find cover image. S-library-04: local-name() again — the
            // opf root element carries a default namespace and XPath
            // unprefixed names do not match it.
            $coverMeta = $opf->xpath("//*[local-name()='meta'][@name='cover']");
            if (is_array($coverMeta) && count($coverMeta) > 0) {
                $coverId = (string)($coverMeta[0]['content'] ?? '');
                if (!empty($coverId)) {
                    $coverItem = $opf->xpath('//*[@id="' . $coverId . '"]');
                    if (is_array($coverItem) && count($coverItem) > 0) {
                        $coverHref = (string)($coverItem[0]['href'] ?? '');
                        if (!empty($coverHref)) {
                            // Resolve relative path
                            $opfDir = dirname($opfPath);
                            if ($opfDir !== '.' && $opfDir !== '/') {
                                $coverPath = $opfDir . '/' . $coverHref;
                            } else {
                                $coverPath = $coverHref;
                            }
                            // S-library-04 (findings -016/-017): the extension
                            // comes from the hostile manifest — whitelist it
                            // before it names a file; read the member under a
                            // hard cap; store under the managed covers dir of
                            // the library root, not the OS temp dir.
                            $ext = strtolower((string) pathinfo($coverHref, PATHINFO_EXTENSION));
                            if (!in_array($ext, self::COVER_EXTENSIONS, true)) {
                                $this->logger?->warning('Skipped EPUB cover with non-image manifest extension', [
                                    'path' => $path,
                                    'href' => $coverHref,
                                ]);
                            } else {
                                $coverData = $this->readMemberCapped(
                                    $za,
                                    $coverPath,
                                    self::MAX_COVER_BYTES,
                                    'epub-cover'
                                );
                                if ($coverData !== null) {
                                    $cover = $this->storeCover(
                                        $coverData,
                                        $ext,
                                        $libraryRoot ?? dirname($path),
                                        $path
                                    );
                                    if ($cover !== null) {
                                        $metadata['cover_path'] = $cover['path'];
                                        $metadata['cover_key'] = $cover['key'];
                                    }
                                }
                            }
                        }
                    }
                }
            }

            return $metadata;
        } catch (\Throwable $e) {
            $this->logger?->warning('Failed to parse EPUB metadata', [
                'path' => $path,
                'error' => $e->getMessage(),
            ]);
            return [];
        } finally {
            $za->close();
        }
    }

    /**
     * Extracts metadata from a PDF file.
     *
     * S-library-04 (finding -040): the old `exif_read_data($path, 'PDF')`
     * branch was DEAD code — PHP's exif extension parses JPEG/TIFF/HEIF
     * containers only, never PDF — and the `@` hid its always-failure. The
     * trailer scan below is marked authoritative and is now the single
     * extraction path.
     *
     * @param string $path Absolute path to the PDF file
     * @return array<string, mixed> Extracted metadata:
     *   - page_count: int|null (from the file trailer: /PageCount or
     *     /Pages ... /Count within the last 8 KiB)
     *
     * @since 0.17.0
     */
    public function harvestPdf(string $path): array
    {
        if (!file_exists($path) || !is_readable($path)) {
            return [];
        }

        $metadata = [];

        // Authoritative PDF page-count path (was the fallback for a branch
        // that could never succeed).
        $metadata['page_count'] = $this->extractPdfPageCount($path);

        return $metadata;
    }

    /**
     * Extracts page count from a PDF file using string parsing.
     *
     * @param string $path Absolute path to the PDF file
     * @return int|null Page count or null if not found
     */
    private function extractPdfPageCount(string $path): ?int
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return null;
        }

        try {
            // Read the end of the file to find page count
            fseek($handle, max(0, filesize($path) - 8192));
            $tail = fread($handle, 8192);
            if ($tail === false) {
                return null;
            }

            // Look for /PageCount or /Pages pattern
            if (preg_match('/\/PageCount\s+(\d+)/', $tail, $matches)) {
                return (int)$matches[1];
            }
            if (preg_match('/\/Pages\s+.*?\/Count\s+(\d+)/s', $tail, $matches)) {
                return (int)$matches[1];
            }

            return null;
        } finally {
            fclose($handle);
        }
    }

    /**
     * Extracts metadata from a CBZ (comic book archive) file.
     *
     * CBZ files are ZIP archives containing images (typically JPEGs).
     * Parses ComicInfo.xml if present for extended metadata including
     * series, volume, and author information. Extracts the first image
     * as the cover.
     *
     * @param string      $path         Absolute path to the CBZ file
     * @param string|null $libraryRoot  Library storage root to store extracted
     *                                  covers under (S-library-04); defaults to
     *                                  the book file's own directory.
     * @return array<string, mixed> Extracted metadata:
     *   - title: string|null
     *   - series: string|null
     *   - volume: string|null
     *   - authors: array<string>|null
     *   - page_count: int|null
     *   - cover_page: int|null (1-based index of cover page)
     *   - cover_path: string|null (managed cover file under $libraryRoot)
     *   - cover_key: string|null (root-relative key mirroring cover_path)
     *
     * @since 0.17.0
     */
    public function harvestCbz(string $path, ?string $libraryRoot = null): array
    {
        if (!file_exists($path) || !is_readable($path)) {
            return [];
        }

        $za = new \ZipArchive();
        if ($za->open($path) !== true) {
            return [];
        }

        try {
            $metadata = [];

            // Look for ComicInfo.xml
            $comicInfoXml = $this->readMemberCapped(
                $za,
                'ComicInfo.xml',
                self::MAX_METADATA_XML_BYTES,
                'cbz-comicinfo'
            );
            if ($comicInfoXml !== null) {
                $comicInfo = @simplexml_load_string($comicInfoXml);
                if ($comicInfo !== false) {
                    // Register the ComicInfo namespace if present
                    $comicInfo->registerXPathNamespace('ci', 'http://www.astivian.com/comic');

                    if (!empty($comicInfo->Title)) {
                        $metadata['title'] = trim((string)$comicInfo->Title);
                    }
                    if (!empty($comicInfo->Series)) {
                        $metadata['series'] = trim((string)$comicInfo->Series);
                    }
                    if (!empty($comicInfo->Volume)) {
                        $metadata['volume'] = trim((string)$comicInfo->Volume);
                    }
                    if (!empty($comicInfo->Writer)) {
                        $writers = explode(',', (string)$comicInfo->Writer);
                        $metadata['authors'] = array_map('trim', $writers);
                    }
                    if (!empty($comicInfo->PageCount)) {
                        $metadata['page_count'] = (int)$comicInfo->PageCount;
                    }
                    if (!empty($comicInfo->Cover)) {
                        $metadata['cover_page'] = (int)$comicInfo->Cover + 1; // Convert 0-based to 1-based
                    }
                }
            }

            // Get list of image files and count pages
            $imageExtensions = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
            $imageFiles = [];

            for ($i = 0; $i < $za->numFiles; $i++) {
                $name = $za->getNameIndex($i);
                if ($name === false) {
                    continue;
                }

                $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
                if (in_array($ext, $imageExtensions, true)) {
                    $imageFiles[] = $name;
                }
            }

            sort($imageFiles);

            if (!isset($metadata['page_count'])) {
                $metadata['page_count'] = count($imageFiles);
            }

            // Extract cover image (first image or explicitly marked cover)
            $coverIndex = isset($metadata['cover_page']) ? ($metadata['cover_page'] - 1) : 0;
            if ($coverIndex < 0 || $coverIndex >= count($imageFiles)) {
                $coverIndex = 0;
            }

            if (!empty($imageFiles) && isset($imageFiles[$coverIndex])) {
                $coverFile = $imageFiles[$coverIndex];
                // S-library-04: whitelist holds (the list above already filters
                // to image extensions) and the member is read under a hard cap
                // before the managed store; /tmp minting is gone (findings
                // -016/-017).
                $ext = strtolower((string) pathinfo($coverFile, PATHINFO_EXTENSION));
                if (in_array($ext, self::COVER_EXTENSIONS, true)) {
                    $coverData = $this->readMemberCapped(
                        $za,
                        $coverFile,
                        self::MAX_COVER_BYTES,
                        'cbz-cover'
                    );
                    if ($coverData !== null) {
                        $cover = $this->storeCover(
                            $coverData,
                            $ext,
                            $libraryRoot ?? dirname($path),
                            $path
                        );
                        if ($cover !== null) {
                            $metadata['cover_path'] = $cover['path'];
                            $metadata['cover_key'] = $cover['key'];
                        }
                    }
                }
            }

            return $metadata;
        } catch (\Throwable $e) {
            $this->logger?->warning('Failed to parse CBZ metadata', [
                'path' => $path,
                'error' => $e->getMessage(),
            ]);
            return [];
        } finally {
            $za->close();
        }
    }

    /**
     * Scans a book library directory and yields media item arrays.
     *
     * Recursively iterates through all files in the given path, filters by
     * supported book extensions (epub, pdf, cbz), skips hidden/system files,
     * extracts metadata, and yields item arrays.
     *
     * @param string $libraryId The library's unique identifier
     * @param string $libraryPath Filesystem path to scan
     * @return \Generator<int, array<string, mixed>> Yields media item data arrays
     *
     * @since 0.17.0
     */
    public function scanBookLibrary(string $libraryId, string $libraryPath): \Generator
    {
        if (!is_dir($libraryPath)) {
            $this->logger?->warning('Scan path does not exist', ['path' => $libraryPath]);
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($libraryPath, \RecursiveDirectoryIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            /** @var \SplFileInfo $file */
            if ($file->isDir()) {
                continue;
            }
            // S-library-03 (-004 shape, book family): a symlinked book file is
            // skipped at the yield — no read of an out-of-root target, no row
            // carrying a link path. One policy with the other scanners.
            if (is_link($file->getPathname())) {
                continue;
            }

            $extension = strtolower($file->getExtension());

            // Skip non-book files
            if (!$this->isBookExtension($extension)) {
                continue;
            }

            // Skip hidden files and system files
            if ($this->shouldSkipFile($file->getFilename())) {
                continue;
            }

            // Check if already exists in repository. 'book' is a deduped type
            // (non-NULL path_hash), so the fast pass resolves it; passing libraryId
            // still scopes the lookup to this library (correct when the same path
            // exists in another library) and uses the composite index's leading
            // column for the fallback.
            $existing = $this->itemRepository->findByPath($file->getPathname(), $libraryId);
            if ($existing !== null) {
                continue;
            }

            // Harvest metadata based on file type. S-library-04: the library
            // root is threaded so extracted covers land in its managed covers
            // directory (inside the serve-time jail), not the OS temp dir.
            $metadata = match ($extension) {
                'epub' => $this->harvestEpub($file->getPathname(), $libraryPath),
                'pdf' => $this->harvestPdf($file->getPathname()),
                'cbz' => $this->harvestCbz($file->getPathname(), $libraryPath),
                default => [],
            };

            yield [
                'library_id' => $libraryId,
                'name' => $metadata['title'] ?? $file->getBasename('.' . $extension),
                'type' => 'book',
                'path' => $file->getPathname(),
                'metadata_json' => $metadata,
            ];
        }
    }

    /**
     * Determines if a file should be skipped during scanning.
     *
     * @param string $filename The filename to check
     * @return bool True if the file should be skipped
     */
    #[\Override]
    protected function shouldSkipFile(string $filename): bool
    {
        // Skip hidden files
        if (str_starts_with($filename, '.')) {
            return true;
        }

        // Skip system files
        $skipPatterns = ['.part', '.tmp', '.download', '.!ut'];
        foreach ($skipPatterns as $pattern) {
            if (str_contains($filename, $pattern)) {
                return true;
            }
        }

        return false;
    }
}
