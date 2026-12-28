<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Metadata\Imdb;

use PHPUnit\Framework\TestCase;
use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Media\Metadata\Imdb\ImdbDatasetImporter;
use ReflectionMethod;
use Workerman\MySQL\Connection;

/**
 * Unit tests for {@see ImdbDatasetImporter}: parse + filter + ratings-join +
 * batched UPSERT, exercised with tiny in-repo fixture `.tsv.gz` files written
 * in setUp via gzencode. No network is touched (importFromFiles + a captured
 * mock Connection; the download-transport tests drive the private methods with
 * URLs whose scheme curl rejects locally, so no request ever leaves the box).
 *
 * @since 0.21.0
 */
class ImdbDatasetImporterTest extends TestCase
{
    private string $tmpDir;
    private string $basicsPath;
    private string $ratingsPath;
    private string $akasPath;

    private ?string $captureLogPath = null;

    private ?string $previousLogLevel = null;

    #[\Override]
    protected function setUp(): void
    {
        LoggerFactory::init(__DIR__ . '/../../../../../config/logger.php');

        $this->tmpDir = sys_get_temp_dir() . '/phlix-imdb-test-' . uniqid('', true);
        mkdir($this->tmpDir, 0775, true);

        $basics = implode("\t", [
            'tconst', 'titleType', 'primaryTitle', 'originalTitle',
            'isAdult', 'startYear', 'endYear', 'runtimeMinutes', 'genres',
        ]) . "\n";
        // A movie (kept).
        $basics .= "tt0133093\tmovie\tThe Matrix\tThe Matrix\t0\t1999\t\\N\t136\tAction,Sci-Fi\n";
        // A tvMovie (kept).
        $basics .= "tt0000005\ttvMovie\tA Quiet Place\tA Quiet Place\t0\t2018\t\\N\t90\tHorror\n";
        // A tvSeries (filtered out).
        $basics .= "tt0903747\ttvSeries\tBreaking Bad\tBreaking Bad\t0\t2008\t2013\t49\tCrime,Drama\n";
        // A short (filtered out).
        $basics .= "tt0000001\tshort\tCarmencita\tCarmencita\t0\t1894\t\\N\t1\tDocumentary\n";
        // A movie with no rating in the ratings file (rating fields => null).
        $basics .= "tt9999999\tmovie\tObscure Film\t\\N\t0\t2021\t\\N\t\\N\tDrama\n";

        $ratings = implode("\t", ['tconst', 'averageRating', 'numVotes']) . "\n";
        $ratings .= "tt0133093\t8.7\t1900000\n";
        $ratings .= "tt0000005\t7.5\t500000\n";
        // Non-candidate row: a rating for a tvSeries that basics filters out.
        // The candidate-pruned join map must NOT contain it (metadata-005 pin).
        $ratings .= "tt0903747\t9.5\t2000000\n";

        $akas = implode("\t", [
            'titleId', 'ordering', 'title', 'region', 'language', 'types', 'attributes', 'isOriginalTitle',
        ]) . "\n";
        // Alternate title for The Matrix (kept: normalized differs from primary).
        $akas .= "tt0133093\t1\tMatrix - Die Vollendung\tDE\tde\timdbDisplay\t\\N\t0\n";
        // Duplicate of the primary title (normalized == 'matrix') — skipped.
        $akas .= "tt0133093\t2\tThe Matrix\tUS\ten\t\\N\t\\N\t1\n";
        // Localized title for A Quiet Place (kept).
        $akas .= "tt0000005\t1\tUn Lugar Tranquilo\tES\tes\t\\N\t\\N\t0\n";
        // aka for a tvSeries never imported into imdb_titles — skipped (bounding).
        $akas .= "tt0903747\t1\tBreaking Bad ES\tES\tes\t\\N\t\\N\t0\n";

        $this->basicsPath = $this->tmpDir . '/title.basics.tsv.gz';
        $this->ratingsPath = $this->tmpDir . '/title.ratings.tsv.gz';
        $this->akasPath = $this->tmpDir . '/title.akas.tsv.gz';

        file_put_contents($this->basicsPath, (string) gzencode($basics));
        file_put_contents($this->ratingsPath, (string) gzencode($ratings));
        file_put_contents($this->akasPath, (string) gzencode($akas));
    }

    #[\Override]
    protected function tearDown(): void
    {
        // The log-capture tests swap the factory onto a temp stream config;
        // reset so a stale logger never leaks into unrelated suites, and put
        // the ambient level-override knob back exactly as we found it.
        LoggerFactory::reset();
        // Boundary law (tests/bootstrap.php): a file that resets the factory
        // restores the configured state — never leave it bare for the next file.
        LoggerFactory::init(__DIR__ . '/../../../../../config/logger.php');
        if ($this->previousLogLevel !== null) {
            putenv(LogChannels::LOG_LEVEL_ENV . '=' . $this->previousLogLevel);
            $this->previousLogLevel = null;
        }

        $this->captureLogPath = null;

        foreach ([$this->basicsPath, $this->ratingsPath, $this->akasPath] as $f) {
            if (is_file($f)) {
                unlink($f);
            }
        }
        $leftovers = glob($this->tmpDir . '/*') ?: [];
        foreach ($leftovers as $f) {
            if (is_file($f)) {
                unlink($f);
            }
        }
        if (is_dir($this->tmpDir)) {
            rmdir($this->tmpDir);
        }
    }

    /**
     * Point the shared LoggerFactory at a temp stream handler and return the
     * log file's path, so tests can assert what the importer actually logged.
     *
     * The PHLIX_LOG_LEVEL override is suspended for the capture (restored in
     * tearDown) so the handler floor stays exactly 'debug' no matter what the
     * ambient environment exports.
     */
    private function startLogCapture(): string
    {
        $this->captureLogPath = $this->tmpDir . '/capture-' . uniqid('', true) . '.log';
        $configPath = $this->tmpDir . '/logger-' . uniqid('', true) . '.php';
        file_put_contents(
            $configPath,
            '<?php return ' . var_export([
                'handlers' => [
                    'file' => [
                        'type' => 'stream',
                        'path' => $this->captureLogPath,
                        'level' => 'debug',
                    ],
                ],
            ], true) . ';'
        );

        $previous = getenv(LogChannels::LOG_LEVEL_ENV);
        if ($previous !== false && $previous !== '') {
            $this->previousLogLevel = $previous;
        }
        putenv(LogChannels::LOG_LEVEL_ENV . '=');

        // Reset BEFORE init: the factory caches one StructuredLogger per
        // channel, so a channel another file already built (from the shipped
        // or a stale temp config) would keep writing there and this capture
        // would read '' (observed 2026-12-28 full 8.5 leg: "0 is identical to
        // 2" — the same front-door class as the PooledMySQLConnectionTest
        // cure). [PHP 8.5 wave]
        LoggerFactory::reset();
        LoggerFactory::init($configPath);

        return $this->captureLogPath;
    }

    /**
     * Everything the capture handler wrote so far ('' when nothing did).
     */
    private function capturedLog(): string
    {
        if ($this->captureLogPath === null || !is_file($this->captureLogPath)) {
            return '';
        }

        return (string) file_get_contents($this->captureLogPath);
    }

    /**
     * Build an importer wired to a mock Connection that records every UPSERT.
     *
     * The captured-rows buffer is passed in by reference (rather than returned)
     * so the closure's `use (&$captured)` and the caller's assertions share the
     * exact same array — returning it inside an array would copy the (then still
     * empty) buffer by value and the recorded rows would never be visible.
     *
     * @param list<array{sql: string, params: list<mixed>}> $captured Recorder
     *                                                                 (filled by ref).
     */
    private function makeImporter(array &$captured): ImdbDatasetImporter
    {
        $captured = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, array $params = []) use (&$captured) {
                $captured[] = ['sql' => $sql, 'params' => $params];
                return [];
            }
        );

        return new ImdbDatasetImporter($db, [
            'basics_url' => 'https://example.test/basics',
            'ratings_url' => 'https://example.test/ratings',
            'akas_url' => 'https://example.test/akas',
            'cache_dir' => $this->tmpDir,
            'title_types' => ['movie', 'tvMovie'],
        ]);
    }

    public function testImportFromFilesFiltersNonMoviesJoinsRatingsAndUpserts(): void
    {
        $captured = [];
        $importer = $this->makeImporter($captured);

        $result = $importer->importFromFiles($this->basicsPath, $this->ratingsPath);

        // 3 movie-type rows kept (Matrix, A Quiet Place tvMovie, Obscure Film);
        // tvSeries + short filtered out. Only the 2 candidate ratings load —
        // the ratings map is pruned to import candidates (metadata-005).
        $this->assertSame(3, $result['titles']);
        $this->assertSame(2, $result['ratings']);

        // One batched upsert statement.
        $this->assertCount(1, $captured);
        $this->assertStringContainsString('INSERT INTO imdb_titles', $captured[0]['sql']);
        $this->assertStringContainsString('ON DUPLICATE KEY UPDATE', $captured[0]['sql']);

        // 3 rows * 10 columns of params.
        $this->assertCount(30, $captured[0]['params']);

        // First row = The Matrix, with joined rating + normalized title.
        $params = $captured[0]['params'];
        $this->assertSame('tt0133093', $params[0]);
        $this->assertSame('The Matrix', $params[1]);
        $this->assertSame('The Matrix', $params[2]);   // original_title
        $this->assertSame('matrix', $params[3]);        // normalized_title
        $this->assertSame('movie', $params[4]);         // title_type
        $this->assertSame(1999, $params[5]);            // start_year
        $this->assertSame('Action,Sci-Fi', $params[6]); // genres
        $this->assertSame(136, $params[7]);             // runtime_minutes
        $this->assertSame(8.7, $params[8]);             // average_rating
        $this->assertSame(1900000, $params[9]);         // num_votes
    }

    public function testRowWithoutRatingHasNullRatingFields(): void
    {
        $captured = [];
        $importer = $this->makeImporter($captured);
        $importer->importFromFiles($this->basicsPath, $this->ratingsPath);

        $params = $captured[0]['params'];

        // Obscure Film is the 3rd kept row (index offset 20). It has \N original
        // title + \N runtime + no rating in the ratings file.
        $base = 20;
        $this->assertSame('tt9999999', $params[$base + 0]);
        $this->assertSame('Obscure Film', $params[$base + 1]);
        $this->assertNull($params[$base + 2]);   // original_title (\N)
        $this->assertSame('obscure film', $params[$base + 3]);
        $this->assertSame(2021, $params[$base + 5]);
        $this->assertNull($params[$base + 7]);   // runtime (\N)
        $this->assertNull($params[$base + 8]);   // average_rating (no rating)
        $this->assertNull($params[$base + 9]);   // num_votes (no rating)
    }

    public function testImportUsesInjectedDownloaderNoNetwork(): void
    {
        // Use a fresh, empty cache dir so import() triggers the downloader
        // (rather than reusing the fixture files already in $this->tmpDir).
        $cacheDir = sys_get_temp_dir() . '/phlix-imdb-cache-' . uniqid('', true);

        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);

        $importer = new ImdbDatasetImporter($db, [
            'basics_url' => 'https://example.test/basics',
            'ratings_url' => 'https://example.test/ratings',
            'akas_url' => 'https://example.test/akas',
            'cache_dir' => $cacheDir,
            'title_types' => ['movie', 'tvMovie'],
        ]);

        $downloadCalls = [];
        $importer->setDownloader(function (string $url, string $dest) use (&$downloadCalls): bool {
            $downloadCalls[] = $url;
            // Copy the matching fixture into the (different) cache path.
            if (str_contains($url, 'basics')) {
                $src = $this->basicsPath;
            } elseif (str_contains($url, 'akas')) {
                $src = $this->akasPath;
            } else {
                $src = $this->ratingsPath;
            }
            copy($src, $dest);
            return true;
        });

        $result = $importer->import(true);

        $this->assertSame(3, $result['titles']);
        $this->assertSame(2, $result['akas']);
        $this->assertCount(3, $downloadCalls);

        // Cleanup.
        foreach (glob($cacheDir . '/*') ?: [] as $f) {
            unlink($f);
        }
        if (is_dir($cacheDir)) {
            rmdir($cacheDir);
        }
    }

    public function testImportFromFilesLoadsAkasBoundedAndDedupedAgainstPrimary(): void
    {
        $captured = [];
        $importer = $this->makeImporter($captured);

        $result = $importer->importFromFiles($this->basicsPath, $this->ratingsPath, $this->akasPath);

        // 3 movie titles (as before) + 2 kept akas rows.
        // Kept: tt0133093 'Matrix - Die Vollendung', tt0000005 'Un Lugar Tranquilo'.
        // Skipped: tt0133093 'The Matrix' (dup of primary), tt0903747 (not imported).
        // Ratings stays candidate-pruned at 2 (metadata-005).
        $this->assertSame(3, $result['titles']);
        $this->assertSame(2, $result['ratings']);
        $this->assertSame(2, $result['akas']);

        // Two batched statements: one for imdb_titles, one for imdb_title_akas.
        $this->assertCount(2, $captured);
        $this->assertStringContainsString('INSERT INTO imdb_titles', $captured[0]['sql']);
        $this->assertStringContainsString('INSERT INTO imdb_title_akas', $captured[1]['sql']);
        $this->assertStringContainsString('ON DUPLICATE KEY UPDATE', $captured[1]['sql']);

        // 2 kept akas rows * 7 columns of params.
        $akasParams = $captured[1]['params'];
        $this->assertCount(14, $akasParams);

        // First kept aka = tt0133093 / 'Matrix - Die Vollendung' (region DE).
        $this->assertSame('tt0133093', $akasParams[0]);          // tconst
        $this->assertSame(1, $akasParams[1]);                    // ordering
        $this->assertSame('Matrix - Die Vollendung', $akasParams[2]); // title
        $this->assertSame('matrix die vollendung', $akasParams[3]);   // normalized_title
        $this->assertSame('DE', $akasParams[4]);                 // region
        $this->assertSame('de', $akasParams[5]);                 // language
        $this->assertSame(0, $akasParams[6]);                    // is_original_title

        // Second kept aka = tt0000005 / 'Un Lugar Tranquilo'.
        $this->assertSame('tt0000005', $akasParams[7]);
        $this->assertSame('un lugar tranquilo', $akasParams[10]);
    }

    public function testImportFromFilesWithoutAkasPathSkipsAkas(): void
    {
        $captured = [];
        $importer = $this->makeImporter($captured);

        $result = $importer->importFromFiles($this->basicsPath, $this->ratingsPath);

        $this->assertSame(3, $result['titles']);
        $this->assertSame(0, $result['akas']);
        // Only the imdb_titles upsert — no akas statement.
        $this->assertCount(1, $captured);
    }

    public function testRatingsMapHoldsOnlyCandidateTconsts(): void
    {
        // metadata-005 direct pin: the candidate set is exactly the kept movie
        // tconsts, and loadRatings drops ratings rows for everything else.
        $captured = [];
        $importer = $this->makeImporter($captured);

        $collect = new ReflectionMethod(ImdbDatasetImporter::class, 'collectCandidateTconsts');
        $load = new ReflectionMethod(ImdbDatasetImporter::class, 'loadRatings');

        $candidates = $collect->invoke($importer, $this->basicsPath);
        $this->assertSame(
            ['tt0133093', 'tt0000005', 'tt9999999'],
            array_keys($candidates),
            'candidates are exactly the titleType-kept, non-empty basics rows'
        );
        $this->assertArrayNotHasKey('tt0903747', $candidates, 'a tvSeries is not an import candidate');
        $this->assertArrayNotHasKey('tt0000001', $candidates, 'a short is not an import candidate');

        $map = $load->invoke($importer, $this->ratingsPath, $candidates);
        $this->assertSame(
            ['tt0133093', 'tt0000005'],
            array_keys($map),
            'the ratings row for non-candidate tt0903747 must be pruned out of the join map'
        );
        $this->assertSame(8.7, $map['tt0133093']['rating']);
        $this->assertSame(1900000, $map['tt0133093']['votes']);

        // An empty candidate set loads nothing (but the file contract holds).
        $this->assertSame([], $load->invoke($importer, $this->ratingsPath, []));
    }

    public function testCurlDownloadOptionsPinTransportHardeningMatrix(): void
    {
        // metadata-035 pin: the FULL setopt matrix, asserted as pure data —
        // no network, no curl handle required beyond the options array.
        $options = new ReflectionMethod(ImdbDatasetImporter::class, 'curlDownloadOptions');

        $fh = fopen('php://temp', 'wb');
        $this->assertIsResource($fh);

        $matrix = $options->invoke(null, $fh);

        $this->assertSame(
            [
                CURLOPT_FILE,
                CURLOPT_FOLLOWLOCATION,
                CURLOPT_CONNECTTIMEOUT,
                CURLOPT_TIMEOUT,
                CURLOPT_MAXREDIRS,
                CURLOPT_PROTOCOLS,
                CURLOPT_REDIR_PROTOCOLS,
                CURLOPT_USERAGENT,
            ],
            array_keys($matrix),
            'the option set is exactly the hardened matrix, in order'
        );
        $this->assertSame($fh, $matrix[CURLOPT_FILE], 'the body streams straight to the file handle');
        $this->assertTrue($matrix[CURLOPT_FOLLOWLOCATION]);
        $this->assertSame(10, $matrix[CURLOPT_CONNECTTIMEOUT]);
        $this->assertSame(600, $matrix[CURLOPT_TIMEOUT]);
        $this->assertSame(5, $matrix[CURLOPT_MAXREDIRS]);
        $this->assertSame(CURLPROTO_HTTPS | CURLPROTO_HTTP, $matrix[CURLOPT_PROTOCOLS]);
        $this->assertSame(CURLPROTO_HTTPS | CURLPROTO_HTTP, $matrix[CURLOPT_REDIR_PROTOCOLS]);
        $this->assertSame('Phlix-IMDb-Importer/1.0', $matrix[CURLOPT_USERAGENT]);
    }

    public function testParsePublishedSha256AcceptsCoreutilsFormats(): void
    {
        // metadata-036 parser pin: hash-leading checksum-file formats in,
        // garbage out.
        $parse = new ReflectionMethod(ImdbDatasetImporter::class, 'parsePublishedSha256');

        $hex = hash('sha256', 'payload');
        $upper = strtoupper($hex);

        $this->assertSame($hex, $parse->invoke(null, $hex . "\n"));
        $this->assertSame($hex, $parse->invoke(null, $upper));
        $this->assertSame($hex, $parse->invoke(null, $hex . '  title.basics.tsv.gz' . "\n"));
        $this->assertSame($hex, $parse->invoke(null, $hex . " *title.basics.tsv.gz\n"), 'binary-mode marker');
        $this->assertSame($hex, $parse->invoke(null, '  ' . $hex . ' name'));

        $this->assertNull($parse->invoke(null, ''), 'empty file is unusable');
        $this->assertNull($parse->invoke(null, 'not a hash at all'), 'no hex token');
        $this->assertNull($parse->invoke(null, substr($hex, 0, 63)), '63 hex chars is not a sha256');
        $this->assertNull($parse->invoke(null, $hex . 'deadbeef'), 'a longer hex run is not a token');
    }

    public function testDownloadLogsEachFailedAttemptAndNeverTouchesDestination(): void
    {
        // metadata-036 pin (offline: curl rejects the unsupported scheme
        // locally, zero network): every attempt logs its own cause and the
        // retry loop runs to the budget — and the destination file is NEVER
        // created, only staging, which is cleaned up.
        $this->startLogCapture();
        $captured = [];
        $importer = $this->makeImporter($captured);
        $download = new ReflectionMethod(ImdbDatasetImporter::class, 'downloadWithRetry');

        $destination = $this->tmpDir . '/dl-target-' . uniqid('', true) . '.tsv.gz';

        $ok = $download->invoke(
            $importer,
            'notascheme://example.test/title.basics.tsv.gz',
            $destination,
            2
        );

        $this->assertFalse($ok, 'an unsupported protocol must exhaust the retry budget and fail');
        $this->assertFileDoesNotExist($destination, 'a failed transfer must never touch the destination');
        $this->assertFileDoesNotExist($destination . '.part', 'the staging file must be cleaned up');

        $log = $this->capturedLog();
        $this->assertSame(
            2,
            substr_count($log, 'IMDb dataset download attempt failed'),
            'each attempt logs its own failure line (per-attempt logging, no silent abort)'
        );
        $this->assertStringContainsString('notascheme', $log, 'the url context names the source');
        $this->assertStringContainsString('Protocol', $log, 'the curl_error cause must be in the context');
    }

    public function testTransientStagingOpenFailureIsLoggedAndRetriedNotAborted(): void
    {
        // metadata-036 pin: the fopen path that used to `return false` on the
        // first hiccup now logs and keeps burning the retry budget (the
        // schedule continues to the next dataset afterwards).
        $this->startLogCapture();
        $captured = [];
        $importer = $this->makeImporter($captured);
        $download = new ReflectionMethod(ImdbDatasetImporter::class, 'downloadWithRetry');

        // A destination inside a directory that does not exist: staging fopen
        // fails every attempt deterministically, offline.
        $destination = $this->tmpDir . '/no-such-dir-' . uniqid('', true) . '/title.tsv.gz';

        $ok = $download->invoke($importer, 'notascheme://example.test/x', $destination, 2);

        $this->assertFalse($ok);
        $log = $this->capturedLog();
        $this->assertSame(
            2,
            substr_count($log, 'could not open staging file'),
            'a transient fopen failure must not abort the retry loop'
        );
    }

    public function testChecksumCompanionGatesPromotionOfStagedFile(): void
    {
        // metadata-036 pin: mismatch/unusable companion refuses the staged
        // file (destination untouched, staging removed); match promotes via
        // rename; absent companion (IMDb publishes no checksums) promotes.
        $this->startLogCapture();
        $captured = [];
        $importer = $this->makeImporter($captured);
        $promote = new ReflectionMethod(ImdbDatasetImporter::class, 'promoteStagedFile');

        $url = 'https://example.test/title.basics.tsv.gz';
        $stagedBody = 'gzip-ish payload ' . uniqid('', true);

        // --- mismatch: refuse, keep the old destination bytes intact.
        $dest = $this->tmpDir . '/mismatch-' . uniqid('', true) . '.tsv.gz';
        $staging = $dest . '.part';
        $previousGood = 'COMPLETE PREVIOUS DOWNLOAD';
        file_put_contents($dest, $previousGood);
        file_put_contents($staging, $stagedBody);
        file_put_contents($dest . '.sha256', hash('sha256', 'some other bytes') . '  title.basics.tsv.gz');

        $this->assertFalse($promote->invoke($importer, $staging, $dest, $url), 'mismatch must refuse');
        $this->assertFileDoesNotExist($staging, 'refused staging file is removed');
        $this->assertSame(
            $previousGood,
            file_get_contents($dest),
            'temp+rename law: a refused download never disturbs the existing destination'
        );
        $this->assertStringContainsString('failed checksum verification', $this->capturedLog());

        // --- unparsable companion: fail closed.
        $dest2 = $this->tmpDir . '/unparsable-' . uniqid('', true) . '.tsv.gz';
        $staging2 = $dest2 . '.part';
        file_put_contents($staging2, $stagedBody);
        file_put_contents($dest2 . '.sha256', 'this is not a checksum file');

        $this->assertFalse($promote->invoke($importer, $staging2, $dest2, $url));
        $this->assertFileDoesNotExist($staging2);
        $this->assertFileDoesNotExist($dest2);
        $this->assertStringContainsString('unusable checksum companion', $this->capturedLog());

        // --- match (binary-mode format): promote atomically.
        $dest3 = $this->tmpDir . '/match-' . uniqid('', true) . '.tsv.gz';
        $staging3 = $dest3 . '.part';
        file_put_contents($staging3, $stagedBody);
        file_put_contents($dest3 . '.sha256', hash('sha256', $stagedBody) . " *title.basics.tsv.gz\n");

        $this->assertTrue($promote->invoke($importer, $staging3, $dest3, $url));
        $this->assertFileDoesNotExist($staging3, 'promotion is a rename, not a copy');
        $this->assertSame($stagedBody, file_get_contents($dest3));
        $this->assertStringContainsString('checksum verified', $this->capturedLog());

        // --- absent companion: promote unverified (today's IMDb reality).
        $dest4 = $this->tmpDir . '/absent-' . uniqid('', true) . '.tsv.gz';
        $staging4 = $dest4 . '.part';
        file_put_contents($staging4, $stagedBody);

        $this->assertTrue($promote->invoke($importer, $staging4, $dest4, $url));
        $this->assertFileDoesNotExist($staging4);
        $this->assertSame($stagedBody, file_get_contents($dest4));
    }
}
