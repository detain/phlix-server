<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Metadata;

use PHPUnit\Framework\TestCase;
use Phlix\Media\Metadata\LocalNfoProvider;
use Phlix\Common\Logger\LoggerFactory;

class LocalNfoProviderTest extends TestCase
{
    private LocalNfoProvider $provider;
    private string $testDir;

    #[\Override]
    protected function setUp(): void
    {
        LoggerFactory::init(__DIR__ . '/../../../../config/logger.php');
        $this->provider = new LocalNfoProvider('');
        $this->testDir = sys_get_temp_dir() . '/phlix_nfo_test';

        if (!is_dir($this->testDir)) {
            mkdir($this->testDir, 0777, true);
        }
    }

    #[\Override]
    protected function tearDown(): void
    {
        // Clean up test files
        $files = glob($this->testDir . "/*") ?: [];
        foreach ($files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        if (is_dir($this->testDir)) {
            rmdir($this->testDir);
        }
    }

    public function testCanCreateLocalNfoProvider(): void
    {
        $this->assertInstanceOf(LocalNfoProvider::class, $this->provider);
    }

    public function testGetProvidersReturnsExpected(): void
    {
        $providers = $this->provider->getProviders();

        $this->assertContains('local', $providers);
        $this->assertContains('nfo', $providers);
    }

    public function testSearchReturnsEmptyArray(): void
    {
        // Local NFO doesn't support search
        $result = $this->provider->search('Test');

        $this->assertEmpty($result);
    }

    public function testParseMovieNfoReturnsArray(): void
    {
        $result = $this->provider->getDetails('/nonexistent/nonexistent.nfo');

        // A missing NFO path yields an empty result (no metadata to parse).
        $this->assertEmpty($result);
    }

    public function testParseDirectoryReturnsArray(): void
    {
        $result = $this->provider->getDetails($this->testDir);

        $this->assertArrayHasKey('type', $result);
    }

    public function testParseDirectoryWithEmptyDir(): void
    {
        $result = $this->provider->parseDirectory($this->testDir);

        $this->assertEquals('unknown', $result['type']);
    }

    public function testParseMovieNfoWithXmlFormat(): void
    {
        $nfoContent = <<<'NFO'
<?xml version="1.0" encoding="utf-8"?>
<movie>
    <title>Test Movie</title>
    <originaltitle>Test Movie Original</originaltitle>
    <plot>A test plot</plot>
    <year>2023</year>
    <premiered>2023-05-15</premiered>
    <rating>8.5</rating>
    <votes>1000</votes>
    <runtime>120</runtime>
    <mpaa>PG-13</mpaa>
    <tagline>Test tagline</tagline>
    <genre>Action</genre>
    <genre>Adventure</genre>
    <studio>Test Studio</studio>
    <director>Test Director</director>
    <credits>Writer 1</credits>
    <credits>Writer 2</credits>
    <actor>
        <name>Actor 1</name>
        <role>Hero</role>
    </actor>
    <actor>
        <name>Actor 2</name>
        <role>Villain</role>
    </actor>
    <tmdbid>tt1234567</tmdbid>
    <imdbid>tt1234567</imdbid>
</movie>
NFO;

        $nfoFile = $this->testDir . '/movie.nfo';
        file_put_contents($nfoFile, $nfoContent);

        $result = $this->provider->parseMovieNfo($nfoFile);

        $this->assertEquals('movie', $result['type']);
        $this->assertEquals('Test Movie', $result['name']);
        $this->assertEquals('Test Movie Original', $result['original_name']);
        $this->assertEquals('A test plot', $result['overview']);
        $this->assertEquals(2023, $result['year']);
        $this->assertEquals('2023-05-15', $result['premiered']);
        $this->assertEquals(8.5, $result['rating']);
        $this->assertEquals(1000, $result['votes']);
        $this->assertEquals(120, $result['runtime']);
        $this->assertEquals('PG-13', $result['mpaa']);
        $this->assertEquals('Test tagline', $result['tagline']);
        $genres = $result['genres'];
        $this->assertIsArray($genres);
        $this->assertContains('Action', $genres);
        $this->assertContains('Adventure', $genres);
        $studios = $result['studios'];
        $this->assertIsArray($studios);
        $this->assertContains('Test Studio', $studios);
        $directors = $result['directors'];
        $this->assertIsArray($directors);
        $this->assertContains('Test Director', $directors);
        $actors = $result['actors'];
        $this->assertIsArray($actors);
        $this->assertCount(2, $actors);
        $externalIds = $result['external_ids'];
        $this->assertIsArray($externalIds);
        $this->assertEquals('tt1234567', $externalIds['tmdb']);
        $this->assertEquals('tt1234567', $externalIds['imdb']);
    }

    public function testParseTvShowNfoWithXmlFormat(): void
    {
        $nfoContent = <<<'NFO'
<?xml version="1.0" encoding="utf-8"?>
<tvshow>
    <title>Test TV Show</title>
    <originaltitle>Test TV Show Original</originaltitle>
    <plot>A test TV show plot</plot>
    <premiered>2020-01-15</premiered>
    <rating>9.0</rating>
    <votes>5000</votes>
    <status>Continuing</status>
    <episode_run_time>45</episode_run_time>
    <genre>Drama</genre>
    <genre>Thriller</genre>
    <studio>TV Studio</studio>
    <tvdbid>123456</tvdbid>
    <imdbid>tt1234567</imdbid>
</tvshow>
NFO;

        $nfoFile = $this->testDir . '/tvshow.nfo';
        file_put_contents($nfoFile, $nfoContent);

        $result = $this->provider->parseTvShowNfo($nfoFile);

        $this->assertEquals('tvshow', $result['type']);
        $this->assertEquals('Test TV Show', $result['name']);
        $this->assertEquals('Test TV Show Original', $result['original_name']);
        $this->assertEquals('A test TV show plot', $result['overview']);
        $this->assertEquals(2020, $result['year']);
        $this->assertEquals(9.0, $result['rating']);
        $this->assertEquals('Continuing', $result['status']);
        $this->assertEquals(45, $result['episode_run_time']);
        $genres = $result['genres'];
        $this->assertIsArray($genres);
        $this->assertContains('Drama', $genres);
        $this->assertContains('Thriller', $genres);
        $studios = $result['studios'];
        $this->assertIsArray($studios);
        $this->assertContains('TV Studio', $studios);
        $externalIds = $result['external_ids'];
        $this->assertIsArray($externalIds);
        $this->assertEquals('123456', $externalIds['tvdb']);
    }

    public function testParseEpisodeNfoWithXmlFormat(): void
    {
        $nfoContent = <<<'NFO'
<?xml version="1.0" encoding="utf-8"?>
<episodedetails>
    <title>Test Episode</title>
    <plot>An episode plot</plot>
    <season>2</season>
    <episode>3</episode>
    <aired>2020-03-15</aired>
    <rating>8.0</rating>
    <runtime>42</runtime>
    <director>Episode Director</director>
    <credits>Episode Writer</credits>
</episodedetails>
NFO;

        $nfoFile = $this->testDir . '/episode.nfo';
        file_put_contents($nfoFile, $nfoContent);

        $result = $this->provider->parseEpisodeNfo($nfoFile);

        $this->assertEquals('episode', $result['type']);
        $this->assertEquals('Test Episode', $result['name']);
        $this->assertEquals('An episode plot', $result['overview']);
        $this->assertEquals(2, $result['season_number']);
        $this->assertEquals(3, $result['episode_number']);
        $this->assertEquals('2020-03-15', $result['aired']);
        $this->assertEquals(8.0, $result['rating']);
        $this->assertEquals(42, $result['runtime']);
        $this->assertEquals('Episode Director', $result['director']);
    }

    public function testParseSimpleNfoWithIdOnly(): void
    {
        // Canonical 7-digit imdb form: the anchored fallback (metadata-010)
        // admits tt + 7-8 digits only, so the old 5-digit 'tt54321' fixture
        // is by design no longer minted — this carries a real-world shape.
        $nfoContent = <<<'NFO'
tmdb: 12345
imdb: tt5432178
NFO;

        $nfoFile = $this->testDir . '/simple.nfo';
        file_put_contents($nfoFile, $nfoContent);

        $result = $this->provider->parseMovieNfo($nfoFile);

        $this->assertEquals('movie', $result['type']);
        $externalIds = $result['external_ids'];
        $this->assertIsArray($externalIds);
        $this->assertEquals('12345', $externalIds['tmdb']);
        $this->assertEquals('tt5432178', $externalIds['imdb']);
    }

    public function testFindLocalImagesInDirectory(): void
    {
        // Create mock image files
        file_put_contents($this->testDir . '/poster.jpg', 'fake-image');
        file_put_contents($this->testDir . '/fanart.jpg', 'fake-image');
        file_put_contents($this->testDir . '/movie.jpg', 'fake-image');
        file_put_contents($this->testDir . '/folder.jpg', 'fake-image');

        $result = $this->provider->getImages($this->testDir);

        // The four image files created above are discovered and grouped.
        $this->assertNotEmpty($result);
    }

    public function testParseDirectoryWithTvshowNfo(): void
    {
        $nfoContent = <<<'NFO'
<?xml version="1.0" encoding="utf-8"?>
<tvshow>
    <title>My TV Show</title>
    <tvdbid>789</tvdbid>
</tvshow>
NFO;

        $nfoFile = $this->testDir . '/tvshow.nfo';
        file_put_contents($nfoFile, $nfoContent);

        $result = $this->provider->parseDirectory($this->testDir);

        $this->assertEquals('tvshow', $result['type']);
        $metadata = $result['metadata'];
        $this->assertIsArray($metadata);
        $this->assertEquals('My TV Show', $metadata['name']);
    }

    public function testOversizedNfoIsRefusedWithHonestSkip(): void
    {
        // Real id-bearing header followed by padding past the size ceiling:
        // the unbounded slurp-then-parse used to run the whole multi-MiB
        // string through the parsers; the bounded reader must refuse the
        // file outright and skip it honestly (empty metadata + warning log).
        $nfoFile = $this->testDir . '/movie.nfo';
        $head = "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<movie>\n<title>Huge</title>\n<tmdbid>12345</tmdbid>\n";
        file_put_contents($nfoFile, $head . str_repeat('x', LocalNfoProvider::MAX_NFO_BYTES + 1024));

        $this->assertSame([], $this->provider->parseMovieNfo($nfoFile));

        // The directory walk keeps its type label; only the metadata is skipped.
        $dirResult = $this->provider->parseDirectory($this->testDir);
        $this->assertSame('movie', $dirResult['type']);
        $this->assertSame([], $dirResult['metadata']);
    }

    public function testLibxmlNetworkGuardsAreApplied(): void
    {
        // Source-posture pin: entity declarations inside an NFO can only be
        // neutered at the loader. The exact call shape (network disabled,
        // CDATA merged, class-pinned) is asserted so a future edit cannot
        // silently drop the flags or restore the @-suppressed bare load.
        $source = file_get_contents(__DIR__ . '/../../../../src/Media/Metadata/LocalNfoProvider.php');
        $this->assertIsString($source);

        $this->assertStringContainsString(
            'simplexml_load_string($content, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA)',
            $source
        );
        $this->assertStringNotContainsString('@simplexml_load_string($content)', $source);
    }

    public function testExternalEntityDeclarationCannotMintContent(): void
    {
        // Deterministic local-file payload (network transports are blocked
        // wholesale by LIBXML_NONET — a loopback target could not be told
        // apart from a mere closed port on every CI box). An NFO must never
        // get to inject file contents through entity expansion, whichever
        // branch (XML extract or fallback) ends up handling it.
        $secretFile = $this->testDir . '/secret.txt';
        file_put_contents($secretFile, 'XXE-LEAKED');

        $nfoFile = $this->testDir . '/xxe.nfo';
        file_put_contents(
            $nfoFile,
            "<?xml version=\"1.0\"?>\n"
            . '<!DOCTYPE movie [<!ENTITY xxe SYSTEM "file://' . $secretFile . '">]>' . "\n"
            . "<movie><title>&xxe;</title><year>2019</year></movie>\n"
        );

        $result = $this->provider->getDetails($nfoFile);

        $this->assertSame('movie', $result['type']);
        // No external id may be minted from the entity doc, whichever branch
        // handles it: the simple fallback yields [], while the existing XML
        // passthrough yields empty-string values only (that shape is the
        // pre-existing extractor contract and stays untouched by this step).
        foreach ($result['external_ids'] ?? [] as $minted) {
            $this->assertSame('', $minted);
        }
        $encoded = json_encode($result, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('XXE-LEAKED', $encoded);
    }

    public function testMalformedXmlFallbackCapturesDiagnostics(): void
    {
        // TEST R-007 leg: the malformed-XML fallback branch must be
        // observable. Unclosed tag => load fails, the simple parser takes
        // over, and libxml's complaint surfaces via getLastXmlDiagnostics()
        // instead of vanishing behind @-suppression.
        $nfoFile = $this->testDir . '/broken.nfo';
        file_put_contents(
            $nfoFile,
            "<?xml version=\"1.0\"?>\n<movie><title>Broken Movie</title>\n<trailing"
        );

        $result = $this->provider->getDetails($nfoFile);

        $this->assertSame('movie', $result['type']);
        $this->assertSame([], $result['external_ids']);

        $diagnostics = $this->provider->getLastXmlDiagnostics();
        $this->assertNotSame([], $diagnostics);
        $error = $diagnostics[0];
        $this->assertIsInt($error->level);
        $this->assertIsString($error->message);
        $this->assertNotSame('', trim($error->message));
    }

    public function testBogusSimpleIdFallbacksMintNothing(): void
    {
        // Finding metadata-010: the unanchored fallback turned narrative
        // numbers into external ids — 'tmdb lookup failed in 2019' minted a
        // tmdb id, and any 'tt' substring glued to digits minted an imdb id.
        // The last two lines are word-boundary fakes: 'tt' mid-word followed
        // by a full-length digit run — only a boundary anchor rejects them.
        $nfoFile = $this->testDir . '/bogus.nfo';
        file_put_contents($nfoFile, implode("\n", [
            'Getty2019',
            'tmdb lookup failed in 2019',
            'Bottler2024tt2019x',
            'imdb: tt12',
            'Bottler2024tt2019000',
            'tt123456789extra',
        ]) . "\n");

        $result = $this->provider->parseMovieNfo($nfoFile);

        $this->assertSame([], $result['external_ids']);
    }

    public function testCanonicalSimpleIdShapesStillExtract(): void
    {
        // Both sides of the anchor: real-world keyword + short-gap + number
        // shapes keep extracting (last-wins per line stays unchanged).
        $nfoFile = $this->testDir . '/good.nfo';
        file_put_contents(
            $nfoFile,
            "tmdb: 12345\n"
            . 'themoviedb.org/movie/550' . "\n"
            . "imdb: tt0137523\n"
            . 'https://www.imdb.com/title/tt0137523/' . "\n"
            . "tvdb: 78901\n"
            . 'thetvdb.com/series/78901' . "\n"
        );

        $result = $this->provider->parseTvShowNfo($nfoFile);

        $this->assertSame('tvshow', $result['type']);
        $this->assertSame('550', $result['external_ids']['tmdb']);
        $this->assertSame('tt0137523', $result['external_ids']['imdb']);
        $this->assertSame('78901', $result['external_ids']['tvdb']);
    }

    // ---- genre pipe-split element cap (finding phlix-server-metadata-021) ----

    public function testPipeSeparatedGenresInOneElementStillSplitNormally(): void
    {
        // The ordinary path is untouched: a small pipe-separated line keeps
        // every genre and rejects nothing.
        $nfoFile = $this->testDir . '/movie.nfo';
        file_put_contents(
            $nfoFile,
            "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<movie>\n<title>Piped</title>"
            . "<genre>Action| Adventure |Drama</genre>\n</movie>\n"
        );

        $result = $this->provider->parseMovieNfo($nfoFile);

        $this->assertSame(['Action', 'Adventure', 'Drama'], array_values($result['genres']));
        $this->assertSame(0, $this->provider->getLastGenreRejections());
    }

    public function testPipeHeavyGenreLineIsCappedAndTheExcessIsCounted(): void
    {
        // FUZZ-05 shape: one <genre> line sized to the whole read bound. The
        // 2 MiB cap on the READ bounds bytes only — the split turned those
        // bytes into ~2.8e5 elements, so the bounded read no longer implied a
        // bounded work set. The element cap holds the work set at the cap and
        // accounts for every element it refused.
        $segments = self::worstCaseGenreElementCount();
        // Anti-vacuity: the fixture must genuinely dwarf the cap, or a cap of
        // "everything" would pass this test.
        $this->assertGreaterThan(1000 * LocalNfoProvider::MAX_GENRE_ELEMENTS, $segments);

        $nfoFile = $this->testDir . '/movie.nfo';
        self::writePipeGenreNfo($nfoFile, $segments);

        $result = $this->provider->parseMovieNfo($nfoFile);

        $raw = $result['genres'] ?? null;
        $this->assertIsArray($raw);
        $genres = array_values($raw);
        $this->assertLessThanOrEqual(
            LocalNfoProvider::MAX_GENRE_ELEMENTS,
            count($genres),
            'the pipe-split must never materialise more elements than the cap'
        );
        $this->assertCount(LocalNfoProvider::MAX_GENRE_ELEMENTS, $genres);
        // The cap keeps the head of the list, in source order.
        $this->assertSame('g0', $genres[0]);
        $this->assertSame(
            'g' . (LocalNfoProvider::MAX_GENRE_ELEMENTS - 1),
            $genres[LocalNfoProvider::MAX_GENRE_ELEMENTS - 1]
        );

        // Counted rejection, exactly: nothing was silently dropped.
        $this->assertSame(
            $segments - LocalNfoProvider::MAX_GENRE_ELEMENTS,
            $this->provider->getLastGenreRejections()
        );
    }

    public function testGenreSegmentCountIsBoundedByTheCapNotByInputLength(): void
    {
        // Allocation-boundedness, stated as scaling invariance: grow the input
        // 1x / 8x / 400x and the materialised element count never moves off the
        // cap, while the counted rejections track the extra length exactly.
        $previousBytes = 0;

        foreach ([1, 8, 400] as $multiplier) {
            $segments = $multiplier * LocalNfoProvider::MAX_GENRE_ELEMENTS;
            $nfoFile = $this->testDir . '/movie-' . $multiplier . '.nfo';
            $bytes = self::writePipeGenreNfo($nfoFile, $segments);

            $provider = new LocalNfoProvider('');
            $result = $provider->parseMovieNfo($nfoFile);

            $this->assertCount(
                LocalNfoProvider::MAX_GENRE_ELEMENTS,
                array_values($result['genres']),
                "input of {$segments} elements must yield exactly the cap"
            );
            $this->assertSame(
                $segments - LocalNfoProvider::MAX_GENRE_ELEMENTS,
                $provider->getLastGenreRejections(),
                "input of {$segments} elements must account for every refusal"
            );
            $this->assertGreaterThan($previousBytes, $bytes, 'each case must be strictly larger');
            $previousBytes = $bytes;
        }
    }

    public function testGenreCapBoundsAllocationRatherThanTruncatingAfterwards(): void
    {
        // The cap has to bound the ALLOCATION, not just the returned list.
        // A slice applied after an unbounded explode would satisfy the count
        // assertions above and still pay the full per-element cost here:
        // measured against this fixture, the pre-fix split peaked ~58 MiB over
        // the warm baseline for a 2 MiB input (lane memprobe, 2026-12-30).
        // Bounded by the cap, one parse may cost at most a small multiple of
        // the bytes it was allowed to read.
        $segments = self::worstCaseGenreElementCount();
        $nfoFile = $this->testDir . '/movie.nfo';
        $bytes = self::writePipeGenreNfo($nfoFile, $segments);

        $provider = new LocalNfoProvider('');
        $provider->parseMovieNfo($nfoFile); // warm: lazy loads are not the parse's cost

        $base = memory_get_usage();
        memory_reset_peak_usage();
        $result = $provider->parseMovieNfo($nfoFile);
        $peak = memory_get_peak_usage() - $base;

        $this->assertCount(LocalNfoProvider::MAX_GENRE_ELEMENTS, array_values($result['genres']));
        $this->assertLessThan(
            LocalNfoProvider::MAX_NFO_BYTES * 4,
            $peak,
            sprintf(
                'a %d-byte read bound must not cost %d bytes of heap (%d genre elements)',
                $bytes,
                $peak,
                $segments
            )
        );
    }

    public function testGenreElementBudgetIsSharedAcrossGenreElements(): void
    {
        // The budget is per extraction, not per <genre> element: three elements
        // of 60 each are 180 exploded elements, so 100 are taken and 80 refused
        // — 20 from the second element and the whole third element. A cap reset
        // per element would let 50,000 <genre> tags through the same line.
        $nfoFile = $this->testDir . '/movie.nfo';
        $elements = '';
        for ($i = 0; $i < 3; $i++) {
            $parts = [];
            for ($j = 0; $j < 60; $j++) {
                $parts[] = 'e' . $i . 'g' . $j;
            }
            $elements .= '<genre>' . implode('|', $parts) . "</genre>\n";
        }
        file_put_contents(
            $nfoFile,
            "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<movie>\n<title>Shared budget</title>\n"
            . $elements . "</movie>\n"
        );

        $result = $this->provider->parseMovieNfo($nfoFile);

        $this->assertCount(LocalNfoProvider::MAX_GENRE_ELEMENTS, array_values($result['genres']));
        $this->assertSame(80, $this->provider->getLastGenreRejections());
    }

    public function testGenreCapGuardIsInSourceNotAHardcodedEquivalent(): void
    {
        // Source-form pin (shell-017 law): a behaviour-identical rewrite that
        // drops the guard, or a byte-identical hardcoded duplicate of the cap,
        // is invisible to the behavioural tests above — so the shape of the
        // guard is asserted against comment-stripped executable code.
        $source = file_get_contents(__DIR__ . '/../../../../src/Media/Metadata/LocalNfoProvider.php');
        $this->assertIsString($source);

        $code = self::stripPhpComments($source);
        $genre = self::genreRegionOf($code);

        // The budget derives from the constant and is threaded through the
        // scan — never a literal 100 — and the guard runs before an element is
        // appended, so nothing beyond the cap is ever allocated.
        $this->assertMatchesRegularExpression(
            '/\$budget\s*=\s*self::MAX_GENRE_ELEMENTS\s*-\s*count\(\s*\$genres\s*\)/',
            $genre,
            'the per-parse budget must derive from the constant and the work list'
        );
        $this->assertMatchesRegularExpression(
            '/if\s*\(\s*\$budget\s*<=\s*0\s*\)/',
            $genre,
            'a spent budget must short-circuit before any further split'
        );
        $this->assertMatchesRegularExpression(
            '/if\s*\(\s*\$kept\s*>=\s*\$budget\s*\)/',
            $genre,
            'the guard must be a pre-append budget check, not a post-hoc trim'
        );
        // Refusals are counted at both sites (whole line skipped, and a line
        // cut short mid-way) — a silent-drop cap would have neither.
        $this->assertSame(
            2,
            preg_match_all('/\$this->lastGenreRejections\s*\+=\s*substr_count\(/', $genre),
            'every refused element must be counted where it is refused'
        );
        // The unbounded form is gone from executable code (comments stripped
        // above, so a comment merely naming the old call cannot satisfy this
        // pin) — including the same call rewritten to name the delimiter by
        // constant, which is behaviourally identical and equally unbounded.
        $this->assertStringNotContainsString("explode('|'", $genre);
        $this->assertStringNotContainsString('explode(self::GENRE_DELIMITER', $genre);
        // No byte-identical hardcoded equivalent of the cap in the region:
        // neither a literal comparison nor a slice applied after the fact.
        $this->assertDoesNotMatchRegularExpression('/(>=|<=|>|<|===|!==)\s*100\b/', $genre);
        $this->assertStringNotContainsString('array_slice(', $genre);
        // The cap is declared exactly once, in the constant.
        $this->assertSame(1, preg_match_all('/MAX_GENRE_ELEMENTS\s*=\s*100\b/', $code));
    }

    /**
     * Largest count of unique pipe-separated genre names whose line still fits
     * under the NFO read bound: the worst case the split can legitimately be
     * handed (anything larger is refused by the bounded reader, not parsed).
     */
    private static function worstCaseGenreElementCount(): int
    {
        $limit = LocalNfoProvider::MAX_NFO_BYTES - 4096;
        $bytes = 0;
        $segments = 0;

        while ($bytes + strlen('g' . $segments) + 1 <= $limit) {
            $bytes += strlen('g' . $segments) + 1;
            $segments++;
        }

        return $segments;
    }

    /**
     * Write a movie NFO whose single genre line is $segments unique names.
     *
     * @return int The size of the file written, in bytes.
     */
    private static function writePipeGenreNfo(string $path, int $segments): int
    {
        $parts = [];
        for ($i = 0; $i < $segments; $i++) {
            $parts[] = 'g' . $i;
        }

        $nfo = "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<movie>\n<title>Pipe heavy</title>\n<genre>"
            . implode('|', $parts) . "</genre>\n</movie>\n";

        // The fixture must stay under the read bound, or this test would be
        // proving the oversized-refusal path instead of the element cap.
        self::assertLessThanOrEqual(LocalNfoProvider::MAX_NFO_BYTES, strlen($nfo));
        self::assertGreaterThan(0, file_put_contents($path, $nfo));

        return strlen($nfo);
    }

    /**
     * Executable PHP with every comment token removed, so a comment naming a
     * guard can never stand in for the guard in a source-form assertion.
     */
    private static function stripPhpComments(string $source): string
    {
        $code = '';

        foreach (token_get_all($source) as $token) {
            if (is_array($token)) {
                if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                    continue;
                }
                $code .= $token[1];
                continue;
            }

            $code .= $token;
        }

        return $code;
    }

    /**
     * The executable text of the genre extractors only (extractGenres plus the
     * split helper that follows it), so file-wide unrelated code — e.g. the
     * diagnostic `array_slice($diagnostics, 0, 3)` — cannot collide with the
     * shape bans above.
     */
    private static function genreRegionOf(string $code): string
    {
        $start = strpos($code, 'private function extractGenres');
        $end = strpos($code, 'private function extractStudios');
        self::assertIsInt($start);
        self::assertIsInt($end);
        self::assertGreaterThan($start, $end);

        return substr($code, $start, $end - $start);
    }
}
