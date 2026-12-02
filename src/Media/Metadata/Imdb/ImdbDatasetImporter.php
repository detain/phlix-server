<?php

/**
 * Phlix media server component: Imdb.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Media\Metadata\Imdb;

use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Shared\Database\UpsertSyntax;
use RuntimeException;
use Workerman\MySQL\Connection;

/**
 * Imports IMDb's free daily datasets into the local `imdb_titles` table.
 *
 * The importer downloads `title.basics.tsv.gz`, `title.ratings.tsv.gz` and
 * (optionally) `title.akas.tsv.gz` to a configurable cache directory (with
 * retry/back-off), loads the smaller ratings file into an in-memory map, then
 * streams the (much larger) basics file line by line — filtering to the
 * configured movie `titleType`s, joining the matching rating, and UPSERTing rows
 * into `imdb_titles` in multi-row batches (`INSERT ... ON DUPLICATE KEY UPDATE`,
 * ~500 rows per statement). It finally streams the (largest) akas file, keeping
 * only alternate/localized titles for the imported movie tconsts (dropping pure
 * primaryTitle duplicates), and UPSERTs those into `imdb_title_akas` to widen
 * offline title matching.
 *
 * Streaming (gzgets) rather than slurping keeps memory bounded — the basics
 * dataset is hundreds of MB uncompressed — which matters under Workerman's
 * resident-memory runtime.
 *
 * Both the HTTP download and the on-disk source-file paths are injectable so a
 * unit test can feed tiny local fixture `.tsv.gz` files and never touch the
 * network:
 *   - {@see self::setDownloader()} swaps the URL→path fetch implementation.
 *   - {@see self::importFromFiles()} skips downloading entirely and parses two
 *     already-present local gz files.
 *
 * Database access is exclusively through the async {@see Connection} client with
 * parameterised queries — never PDO/mysqli, never string-interpolated values.
 *
 * @package Phlix\Media\Metadata\Imdb
 * @since   0.21.0
 */
class ImdbDatasetImporter
{
    /** @var int Rows per multi-row INSERT ... ON DUPLICATE KEY UPDATE statement. */
    private const BATCH_SIZE = 500;

    /** @var int Columns written per row (keep in sync with the INSERT below). */
    private const COLUMNS_PER_ROW = 10;

    /** @var int Columns written per akas row (keep in sync with the akas INSERT). */
    private const AKAS_COLUMNS_PER_ROW = 7;

    /** @var Connection Async MySQL connection used for all UPSERTs. */
    private Connection $db;

    /** @var string Source URL for title.basics.tsv.gz. */
    private string $basicsUrl;

    /** @var string Source URL for title.ratings.tsv.gz. */
    private string $ratingsUrl;

    /** @var string Source URL for title.akas.tsv.gz. */
    private string $akasUrl;

    /** @var string Directory the gz datasets are downloaded to / read from. */
    private string $cacheDir;

    /**
     * IMDb `titleType` values kept during import.
     *
     * @var list<string>
     */
    private array $titleTypes;

    /**
     * Download implementation: `fn(string $url, string $destination): bool`.
     * Defaults to a curl-based fetch with retry; overridable in tests.
     *
     * @var callable(string, string): bool
     */
    private $downloader;

    /**
     * @param Connection           $db         Async MySQL connection.
     * @param array<string, mixed> $config     The `config/imdb.php` array
     *                                          (basics_url, ratings_url, akas_url,
     *                                          cache_dir, title_types).
     *
     * @since 0.21.0
     */
    public function __construct(Connection $db, array $config)
    {
        $this->db = $db;

        $basicsUrl = $config['basics_url'] ?? '';
        $ratingsUrl = $config['ratings_url'] ?? '';
        $akasUrl = $config['akas_url'] ?? '';
        $cacheDir = $config['cache_dir'] ?? '';
        $titleTypes = $config['title_types'] ?? ['movie', 'tvMovie'];

        $this->basicsUrl = is_string($basicsUrl) ? $basicsUrl : '';
        $this->ratingsUrl = is_string($ratingsUrl) ? $ratingsUrl : '';
        $this->akasUrl = is_string($akasUrl) ? $akasUrl : '';
        $this->cacheDir = rtrim(is_string($cacheDir) ? $cacheDir : '', '/');

        $types = [];
        if (is_array($titleTypes)) {
            foreach ($titleTypes as $type) {
                if (is_string($type) && $type !== '') {
                    $types[] = $type;
                }
            }
        }
        $this->titleTypes = $types === [] ? ['movie', 'tvMovie'] : $types;

        $this->downloader = [$this, 'downloadWithRetry'];
    }

    /**
     * Override the download implementation (e.g. to point at local fixtures or
     * to mock the network in unit tests).
     *
     * @param callable(string, string): bool $downloader fn(url, destination): bool
     *
     * @since 0.21.0
     */
    public function setDownloader(callable $downloader): void
    {
        $this->downloader = $downloader;
    }

    /**
     * Download both datasets into the cache dir (unless already present) and
     * import them.
     *
     * @param bool $forceDownload Re-download even if the cached files exist.
     *
     * @return array{titles: int, ratings: int, akas: int} Count of upserted
     *     titles, of ratings loaded into the join map, and of akas rows upserted.
     *
     * @throws RuntimeException When the cache dir is unusable or a download fails.
     *
     * @since 0.21.0
     */
    public function import(bool $forceDownload = false): array
    {
        if ($this->cacheDir === '') {
            throw new RuntimeException('IMDb cache directory is not configured.');
        }

        if (!is_dir($this->cacheDir) && !@mkdir($this->cacheDir, 0775, true) && !is_dir($this->cacheDir)) {
            throw new RuntimeException("Unable to create IMDb cache directory: {$this->cacheDir}");
        }

        $basicsPath = $this->cacheDir . '/title.basics.tsv.gz';
        $ratingsPath = $this->cacheDir . '/title.ratings.tsv.gz';
        $akasPath = $this->cacheDir . '/title.akas.tsv.gz';

        if ($forceDownload || !is_file($basicsPath)) {
            $this->fetch($this->basicsUrl, $basicsPath);
        }
        if ($forceDownload || !is_file($ratingsPath)) {
            $this->fetch($this->ratingsUrl, $ratingsPath);
        }
        // akas is optional: only fetch it when a URL is configured.
        if ($this->akasUrl !== '' && ($forceDownload || !is_file($akasPath))) {
            $this->fetch($this->akasUrl, $akasPath);
        }

        return $this->importFromFiles($basicsPath, $ratingsPath, is_file($akasPath) ? $akasPath : null);
    }

    /**
     * Import from two already-present local gz files, skipping any download.
     *
     * This is the seam unit tests use: write tiny fixture `.tsv.gz` files (via
     * `gzencode`) and pass their paths here.
     *
     * @param string      $basicsPath  Path to a gzipped title.basics TSV.
     * @param string      $ratingsPath Path to a gzipped title.ratings TSV.
     * @param string|null $akasPath    Optional path to a gzipped title.akas TSV.
     *                                 When provided, alternate/localized titles
     *                                 for the kept movie tconsts are imported into
     *                                 `imdb_title_akas`; when null (or the file is
     *                                 missing) the akas step is skipped and its
     *                                 count is 0.
     *
     * @return array{titles: int, ratings: int, akas: int}
     *
     * @throws RuntimeException When a source file is missing or unreadable.
     *
     * @since 0.21.0
     */
    public function importFromFiles(string $basicsPath, string $ratingsPath, ?string $akasPath = null): array
    {
        if (!is_file($basicsPath)) {
            throw new RuntimeException("IMDb basics file not found: {$basicsPath}");
        }
        if (!is_file($ratingsPath)) {
            throw new RuntimeException("IMDb ratings file not found: {$ratingsPath}");
        }

        $ratingsMap = $this->loadRatings($ratingsPath);

        // Streaming basics both UPSERTs `imdb_titles` and collects the kept
        // movie tconsts (→ their normalized primaryTitle) so the akas pass can
        // bound itself to those titles and skip pure primary-title duplicates.
        $knownTitles = [];
        $titlesUpserted = $this->streamBasics($basicsPath, $ratingsMap, $knownTitles);

        $akasUpserted = 0;
        if ($akasPath !== null) {
            if (!is_file($akasPath)) {
                throw new RuntimeException("IMDb akas file not found: {$akasPath}");
            }
            $akasUpserted = $this->streamAkas($akasPath, $knownTitles);
        }

        $this->logger()->info('IMDb dataset import complete', [
            'titles' => $titlesUpserted,
            'ratings' => count($ratingsMap),
            'akas' => $akasUpserted,
        ]);

        return [
            'titles' => $titlesUpserted,
            'ratings' => count($ratingsMap),
            'akas' => $akasUpserted,
        ];
    }

    /**
     * Normalize a movie title for matching (lowercase, strip punctuation,
     * collapse whitespace, drop a leading article).
     *
     * Kept byte-faithful with {@see ImdbLookup::normalizeTitle()} so importer
     * and lookup agree on the stored key.
     *
     * @param string $title Raw title.
     *
     * @return string Normalized title.
     *
     * @since 0.21.0
     */
    public static function normalizeTitle(string $title): string
    {
        $normalized = mb_strtolower($title, 'UTF-8');
        $normalized = preg_replace('/[:\-\'\"!?\.]/u', '', $normalized) ?? $normalized;
        $normalized = preg_replace('/\s+/u', ' ', $normalized) ?? $normalized;
        $normalized = trim($normalized);

        foreach (['the ', 'a ', 'an '] as $prefix) {
            if (str_starts_with($normalized, $prefix)) {
                $normalized = substr($normalized, strlen($prefix));
            }
        }

        return trim($normalized);
    }

    /**
     * Load `title.ratings.tsv.gz` into a tconst→[rating, votes] map.
     *
     * @param string $path Gzipped ratings TSV.
     *
     * @return array<string, array{rating: float|null, votes: int|null}>
     */
    private function loadRatings(string $path): array
    {
        $gz = gzopen($path, 'rb');
        if ($gz === false) {
            throw new RuntimeException("Unable to open IMDb ratings file: {$path}");
        }

        $headerLine = gzgets($gz);
        if ($headerLine === false) {
            gzclose($gz);
            return [];
        }
        $header = array_flip(explode("\t", trim($headerLine)));

        $tconstIdx = $header['tconst'] ?? null;
        $ratingIdx = $header['averageRating'] ?? null;
        $votesIdx = $header['numVotes'] ?? null;

        $map = [];
        if ($tconstIdx === null) {
            gzclose($gz);
            return $map;
        }

        while (($line = gzgets($gz)) !== false) {
            $line = rtrim($line, "\r\n");
            if ($line === '') {
                continue;
            }
            $fields = explode("\t", $line);
            $tconst = $fields[$tconstIdx] ?? '';
            if ($tconst === '') {
                continue;
            }

            $ratingRaw = $ratingIdx !== null ? ($fields[$ratingIdx] ?? '') : '';
            $votesRaw = $votesIdx !== null ? ($fields[$votesIdx] ?? '') : '';

            $map[$tconst] = [
                'rating' => ($ratingRaw === '' || $ratingRaw === '\\N') ? null : (float) $ratingRaw,
                'votes' => ($votesRaw === '' || $votesRaw === '\\N') ? null : (int) $votesRaw,
            ];
        }

        gzclose($gz);
        return $map;
    }

    /**
     * Stream `title.basics.tsv.gz`, filter to movie types, join ratings, and
     * UPSERT in batches.
     *
     * @param string                                                    $path        Gzipped basics TSV.
     * @param array<string, array{rating: float|null, votes: int|null}> $ratingsMap  Ratings join map.
     * @param array<string, string>                                     $knownTitles OUT: filled with
     *     `tconst => normalized primaryTitle` for every kept row, so the akas pass
     *     can bound itself to imported movies and skip pure primary-title dupes.
     *
     * @return int Number of rows upserted.
     */
    private function streamBasics(string $path, array $ratingsMap, array &$knownTitles): int
    {
        $gz = gzopen($path, 'rb');
        if ($gz === false) {
            throw new RuntimeException("Unable to open IMDb basics file: {$path}");
        }

        $headerLine = gzgets($gz);
        if ($headerLine === false) {
            gzclose($gz);
            return 0;
        }
        $header = array_flip(explode("\t", trim($headerLine)));

        $idx = [
            'tconst' => $header['tconst'] ?? null,
            'titleType' => $header['titleType'] ?? null,
            'primaryTitle' => $header['primaryTitle'] ?? null,
            'originalTitle' => $header['originalTitle'] ?? null,
            'startYear' => $header['startYear'] ?? null,
            'runtimeMinutes' => $header['runtimeMinutes'] ?? null,
            'genres' => $header['genres'] ?? null,
        ];

        if ($idx['tconst'] === null || $idx['titleType'] === null || $idx['primaryTitle'] === null) {
            gzclose($gz);
            return 0;
        }

        $typeSet = array_flip($this->titleTypes);

        $batch = [];
        $upserted = 0;

        while (($line = gzgets($gz)) !== false) {
            $line = rtrim($line, "\r\n");
            if ($line === '') {
                continue;
            }
            $fields = explode("\t", $line);

            $titleType = $fields[$idx['titleType']] ?? '';
            if (!isset($typeSet[$titleType])) {
                continue;
            }

            $tconst = $fields[$idx['tconst']] ?? '';
            $primaryTitle = $fields[$idx['primaryTitle']] ?? '';
            if ($tconst === '' || $primaryTitle === '') {
                continue;
            }

            $originalTitle = $idx['originalTitle'] !== null ? ($fields[$idx['originalTitle']] ?? '') : '';
            $startYearRaw = $idx['startYear'] !== null ? ($fields[$idx['startYear']] ?? '') : '';
            $runtimeRaw = $idx['runtimeMinutes'] !== null ? ($fields[$idx['runtimeMinutes']] ?? '') : '';
            $genresRaw = $idx['genres'] !== null ? ($fields[$idx['genres']] ?? '') : '';

            $rating = $ratingsMap[$tconst] ?? ['rating' => null, 'votes' => null];

            $normalizedPrimary = mb_substr(self::normalizeTitle($primaryTitle), 0, 255);
            $knownTitles[$tconst] = $normalizedPrimary;

            $batch[] = [
                $tconst,
                mb_substr($primaryTitle, 0, 512),
                ($originalTitle === '' || $originalTitle === '\\N') ? null : mb_substr($originalTitle, 0, 512),
                $normalizedPrimary,
                mb_substr($titleType, 0, 20),
                ($startYearRaw === '' || $startYearRaw === '\\N') ? null : (int) $startYearRaw,
                ($genresRaw === '' || $genresRaw === '\\N') ? null : mb_substr($genresRaw, 0, 255),
                ($runtimeRaw === '' || $runtimeRaw === '\\N') ? null : (int) $runtimeRaw,
                $rating['rating'],
                $rating['votes'],
            ];

            if (count($batch) >= self::BATCH_SIZE) {
                $this->upsertBatch($batch);
                $upserted += count($batch);
                $batch = [];
            }
        }

        if ($batch !== []) {
            $this->upsertBatch($batch);
            $upserted += count($batch);
        }

        gzclose($gz);
        return $upserted;
    }

    /**
     * Stream `title.akas.tsv.gz`, keep the useful subset, and UPSERT in batches.
     *
     * The akas dataset covers ALL title types and is the largest of the three, so
     * it is streamed line-by-line (never slurped). Two documented filters keep the
     * stored rows bounded and useful:
     *   1. Only akas whose `titleId` is one of the imported movie tconsts (present
     *      in `$knownTitles`) are kept — akas for series/episodes/shorts dropped.
     *   2. Rows whose normalized aka equals the title's normalized primaryTitle are
     *      skipped (pure duplicates add no matching value); region/language
     *      variants are kept.
     *
     * Columns parsed: titleId, ordering, title, region, language, isOriginalTitle
     * (types/attributes are ignored — not useful for title matching).
     *
     * @param string                $path        Gzipped akas TSV.
     * @param array<string, string> $knownTitles `tconst => normalized primaryTitle`
     *                                           for the imported movies.
     *
     * @return int Number of akas rows upserted.
     */
    private function streamAkas(string $path, array $knownTitles): int
    {
        $gz = gzopen($path, 'rb');
        if ($gz === false) {
            throw new RuntimeException("Unable to open IMDb akas file: {$path}");
        }

        $headerLine = gzgets($gz);
        if ($headerLine === false) {
            gzclose($gz);
            return 0;
        }
        $header = array_flip(explode("\t", trim($headerLine)));

        $idx = [
            'titleId' => $header['titleId'] ?? null,
            'ordering' => $header['ordering'] ?? null,
            'title' => $header['title'] ?? null,
            'region' => $header['region'] ?? null,
            'language' => $header['language'] ?? null,
            'isOriginalTitle' => $header['isOriginalTitle'] ?? null,
        ];

        if ($idx['titleId'] === null || $idx['ordering'] === null || $idx['title'] === null) {
            gzclose($gz);
            return 0;
        }

        $batch = [];
        $upserted = 0;

        while (($line = gzgets($gz)) !== false) {
            $line = rtrim($line, "\r\n");
            if ($line === '') {
                continue;
            }
            $fields = explode("\t", $line);

            $tconst = $fields[$idx['titleId']] ?? '';
            // Filter 1: only akas for the movie tconsts we imported.
            if ($tconst === '' || !isset($knownTitles[$tconst])) {
                continue;
            }

            $title = $fields[$idx['title']] ?? '';
            if ($title === '' || $title === '\\N') {
                continue;
            }

            $normalized = mb_substr(self::normalizeTitle($title), 0, 255);
            if ($normalized === '') {
                continue;
            }
            // Filter 2: skip pure duplicates of the primaryTitle.
            if ($normalized === $knownTitles[$tconst]) {
                continue;
            }

            $orderingRaw = $fields[$idx['ordering']] ?? '';
            $ordering = ($orderingRaw === '' || $orderingRaw === '\\N') ? 0 : (int) $orderingRaw;

            $regionRaw = $idx['region'] !== null ? ($fields[$idx['region']] ?? '') : '';
            $languageRaw = $idx['language'] !== null ? ($fields[$idx['language']] ?? '') : '';
            $isOriginalRaw = $idx['isOriginalTitle'] !== null ? ($fields[$idx['isOriginalTitle']] ?? '') : '';

            $batch[] = [
                $tconst,
                $ordering,
                mb_substr($title, 0, 512),
                $normalized,
                ($regionRaw === '' || $regionRaw === '\\N') ? null : mb_substr($regionRaw, 0, 8),
                ($languageRaw === '' || $languageRaw === '\\N') ? null : mb_substr($languageRaw, 0, 8),
                $isOriginalRaw === '1' ? 1 : 0,
            ];

            if (count($batch) >= self::BATCH_SIZE) {
                $this->upsertAkasBatch($batch);
                $upserted += count($batch);
                $batch = [];
            }
        }

        if ($batch !== []) {
            $this->upsertAkasBatch($batch);
            $upserted += count($batch);
        }

        gzclose($gz);
        return $upserted;
    }

    /**
     * UPSERT one batch of akas rows with a single multi-row
     * INSERT ... ON DUPLICATE KEY UPDATE statement.
     *
     * @param list<array{0: string, 1: int, 2: string, 3: string, 4: string|null, 5: string|null, 6: int}> $rows
     */
    private function upsertAkasBatch(array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $placeholders = implode(
            ', ',
            array_fill(0, count($rows), '(' . implode(', ', array_fill(0, self::AKAS_COLUMNS_PER_ROW, '?')) . ')')
        );

        $params = [];
        foreach ($rows as $row) {
            foreach ($row as $value) {
                $params[] = $value;
            }
        }

        $sql = UpsertSyntax::adapt('INSERT INTO imdb_title_akas '
            . '(tconst, ordering, title, normalized_title, region, language, is_original_title) VALUES '
            . $placeholders
            . '  AS new_row ON DUPLICATE KEY UPDATE '
            . 'title = new_row.title, '
            . 'normalized_title = new_row.normalized_title, '
            . 'region = new_row.region, '
            . 'language = new_row.language, '
            . 'is_original_title = new_row.is_original_title');

        $this->db->query($sql, $params);
    }

    /**
     * UPSERT one batch of rows with a single multi-row
     * INSERT ... ON DUPLICATE KEY UPDATE statement.
     *
     * @param list<array{0: string, 1: string, 2: string|null, 3: string, 4: string, 5: int|null, 6: string|null,
     *     7: int|null, 8: float|null, 9: int|null}> $rows
     */
    private function upsertBatch(array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $placeholders = implode(
            ', ',
            array_fill(0, count($rows), '(' . implode(', ', array_fill(0, self::COLUMNS_PER_ROW, '?')) . ')')
        );

        $params = [];
        foreach ($rows as $row) {
            foreach ($row as $value) {
                $params[] = $value;
            }
        }

        $sql = UpsertSyntax::adapt('INSERT INTO imdb_titles '
            . '(tconst, primary_title, original_title, normalized_title, title_type, '
            . 'start_year, genres, runtime_minutes, average_rating, num_votes) VALUES '
            . $placeholders
            . '  AS new_row ON DUPLICATE KEY UPDATE '
            . 'primary_title = new_row.primary_title, '
            . 'original_title = new_row.original_title, '
            . 'normalized_title = new_row.normalized_title, '
            . 'title_type = new_row.title_type, '
            . 'start_year = new_row.start_year, '
            . 'genres = new_row.genres, '
            . 'runtime_minutes = new_row.runtime_minutes, '
            . 'average_rating = new_row.average_rating, '
            . 'num_votes = new_row.num_votes');

        $this->db->query($sql, $params);
    }

    /**
     * Fetch a URL to a destination path via the (possibly overridden)
     * downloader, raising on failure.
     */
    private function fetch(string $url, string $destination): void
    {
        if ($url === '') {
            throw new RuntimeException("No IMDb dataset URL configured for: {$destination}");
        }

        $ok = ($this->downloader)($url, $destination);
        if ($ok !== true) {
            throw new RuntimeException("Failed to download IMDb dataset: {$url}");
        }
    }

    /**
     * Default download implementation: curl with retry and exponential
     * back-off, mirroring the reference script's `downloadWithRetry()`.
     *
     * Note: this is only invoked from the importer CLI (a one-shot process),
     * never inline in an HTTP request handler, so the curl/sleep here does not
     * block the resident worker event loop.
     *
     * metadata-011 (group-wide response-size law): the bounded-memory rule for
     * the metadata HTTP family is that no response body is ever buffered in
     * RAM past MAX_RESPONSE_BYTES. This transport honours the same law by
     * never buffering at all: the download streams straight to a file handle
     * via {@see CURLOPT_FILE} (a gigabyte-scale dataset is disk-sized, never
     * RSS-sized), and the parse path consumes it record-by-record through
     * gzgets(). The byte cap therefore has no in-memory quantity to guard here
     * — adding one would bound the on-disk artifact instead, which the
     * importer's whole purpose (downloading these dumps) requires be unbounded.
     *
     * @param string $url         Source URL.
     * @param string $destination Local destination path.
     * @param int    $maxRetries  Maximum attempts.
     *
     * @return bool True on success.
     */
    private function downloadWithRetry(string $url, string $destination, int $maxRetries = 3): bool
    {
        $attempt = 0;
        $delay = 1;

        while ($attempt < $maxRetries) {
            $attempt++;

            $ch = curl_init($url);
            if ($ch === false) {
                return false;
            }

            $fh = fopen($destination, 'wb');
            if ($fh === false) {
                return false;
            }

            curl_setopt_array($ch, [
                CURLOPT_FILE => $fh,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_TIMEOUT => 600,
                CURLOPT_USERAGENT => 'Phlix-IMDb-Importer/1.0',
            ]);

            $success = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

            fclose($fh);

            if ($success !== false && $httpCode === 200) {
                return true;
            }

            if ($attempt < $maxRetries) {
                sleep($delay);
                $delay *= 2;
            }
        }

        return false;
    }

    /**
     * Resolve the MEDIA-channel logger, tolerating an uninitialised factory
     * (e.g. in a bare CLI/test context) by returning a no-throw fallback.
     */
    private function logger(): \Phlix\Common\Logger\StructuredLogger
    {
        return LoggerFactory::get(LogChannels::MEDIA);
    }
}
