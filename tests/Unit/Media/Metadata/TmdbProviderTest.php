<?php

namespace Phlix\Tests\Unit\Media\Metadata;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Phlix\Media\Metadata\MetadataFailureKind;
use Phlix\Media\Metadata\MetadataHttpClient;
use Phlix\Media\Metadata\MetadataHttpResult;
use Phlix\Media\Metadata\TmdbProvider;
use Phlix\Common\Logger\LoggerFactory;

class TmdbProviderTest extends TestCase
{
    #[\Override]
    protected function setUp(): void
    {
        LoggerFactory::init(__DIR__ . '/../../../../config/logger.php');
    }

    /**
     * A MetadataHttpClient mock whose `getResult()` mirrors its `get()` stub.
     *
     * TmdbProvider calls {@see MetadataHttpClient::getResult()} so it can tell
     * an auth failure from an empty result set. The tests below predate that
     * and stub `get()`, so this bridges the two: `getResult()` delegates to
     * `get()` and wraps the outcome. Delegating rather than duplicating keeps
     * every existing `expects()`/`with()` constraint on `get()` meaningful —
     * the provider's single logical call still produces exactly one `get()`
     * invocation with the same arguments.
     *
     * @return MetadataHttpClient&MockObject
     */
    private function httpMock(): MetadataHttpClient
    {
        $http = $this->createMock(MetadataHttpClient::class);

        $http->method('getResult')->willReturnCallback(
            static function (string $endpoint, array $params = [], ?array $headers = null) use ($http) {
                $body = $http->get($endpoint, $params, $headers);

                return $body === null
                    ? MetadataHttpResult::failure(MetadataFailureKind::Transport)
                    : MetadataHttpResult::success(200, $body);
            }
        );

        return $http;
    }

    /**
     * Load a vendored TMDB wire fixture (finding 029).
     *
     * Canonical search/detail paths must be exercised against FULL recorded
     * response payloads — real TMDB responses carry many fields beyond the ones
     * the parser consumes, and hand-authored "shape-only" stubs allowed tests to
     * pin names that never appear on the wire. The fixtures under
     * tests/Fixtures/Media/Metadata/tmdb/ are transcribed from the live API
     * response shapes for the named entities (24/tv/1668, Inception/movie/27205,
     * The Matrix/movie/603/videos); the entity facts (ids, titles, dates,
     * certifications) are real and the field-name sets follow the documented
     * response schemas including the extras the parser must ignore. Image and
     * person paths are placeholder hashes of the same shape the API returns.
     *
     * @return array<string, mixed>
     */
    private static function tmdbFixture(string $name): array
    {
        $path = __DIR__ . '/../../../Fixtures/Media/Metadata/tmdb/' . $name;
        self::assertFileExists($path);
        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    public function testCanCreateTmdbProvider(): void
    {
        // Use a mock or test API key
        $provider = new TmdbProvider('test-api-key');
        $this->assertInstanceOf(TmdbProvider::class, $provider);
    }

    public function testGetProvidersReturnsTmdb(): void
    {
        $provider = new TmdbProvider('test-api-key');
        $providers = $provider->getProviders();

        $this->assertContains('tmdb', $providers);
    }

    public function testHasApiKeyTrueWhenKeyPresent(): void
    {
        $this->assertTrue((new TmdbProvider('test-api-key'))->hasApiKey());
    }

    public function testHasApiKeyFalseWhenKeyEmpty(): void
    {
        $this->assertFalse((new TmdbProvider(''))->hasApiKey());
    }

    public function testSearchTvMapsResultsAndForwardsYear(): void
    {
        $http = $this->httpMock();
        $http->expects($this->once())
            ->method('get')
            ->with('/search/tv', $this->callback(static fn(array $p): bool => ($p['first_air_date_year'] ?? null) === '2001'))
            ->willReturn(self::tmdbFixture('search-tv-24.json'));

        $results = (new TmdbProvider('k', $http))->searchTv('24', ['first_air_date_year' => 2001]);

        $this->assertCount(2, $results);
        $this->assertSame('1668', $results[0]['id']);
        $this->assertSame('24', $results[0]['name']);
        $this->assertSame('/rjrmN7B8bC4pK7CALqkLZz7N1d.jpg', $results[0]['poster_path']);
        $this->assertSame(8.341, $results[0]['vote_average']);
        $this->assertSame('2001-11-06', $results[0]['first_air_date']);
        $this->assertSame('1413', $results[1]['id']);
        $this->assertSame('Alias', $results[1]['name']);
        $this->assertNull($results[1]['backdrop_path']);
    }

    public function testGetTvDetailsFormatsSeriesWithGenresYearAndRating(): void
    {
        $http = $this->httpMock();
        $http->method('get')->willReturn(self::tmdbFixture('tv-details-1668.json'));

        $details = (new TmdbProvider('k', $http))->getTvDetails('1668');

        $this->assertSame('24', $details['name']);
        $this->assertSame(2001, $details['year']);
        $this->assertSame(['Action & Adventure', 'Drama', 'Mystery'], $details['genres']);
        $this->assertSame('/rjrmN7B8bC4pK7CALqkLZz7N1d.jpg', $details['poster_path']);
        $this->assertSame('tt0285331', $details['imdb_id']);
        $this->assertSame('TV-14', $details['official_rating']);
        $this->assertSame('1668', $details['tmdb_id']);
        $this->assertSame('78337', $details['tvdb_id']);
        $this->assertSame(8.341, $details['vote_average']);
        $this->assertSame(9, $details['number_of_seasons']);
        $this->assertSame('en', $details['original_language']);
        $this->assertSame(['US'], $details['origin_country']);
        $this->assertSame(['24', '24 heures chrono', 'Twenty Four'], $details['alternative_titles']);
        $this->assertSame(['counter terrorism', 'terrorist', 'day'], $details['tags']);
        $this->assertSame(['Kiefer Sutherland', "Mary Lynn Rajskub", 'Carlos Bernard'], $details['actors']);

        /** @var list<array<string, mixed>> $cast */
        $cast = $details['cast'];
        $this->assertCount(3, $cast);
        $this->assertSame('Kiefer Sutherland', $cast[0]['name']);
        $this->assertSame('Jack Bauer', $cast[0]['role']);
        $this->assertSame('24394', $cast[0]['id']);
        $this->assertSame('https://image.tmdb.org/t/p/w185/dW5Bv3iHz3WpDv1j0T0G4x8ZkNk.jpg', $cast[0]['profile_url']);
        $this->assertNull($cast[1]['profile_url']);

        // created_by rows ride first as Creator; aggregate crew appends after, deduped.
        /** @var list<array{name: string, job: string}> $crew */
        $crew = $details['crew'];
        $this->assertSame(
            [
                'Joel Surnow/Creator',
                'Robert Cochran/Creator',
                'Robert Cochran/Executive Producer',
                'Brian Grazer/Executive Producer',
            ],
            array_map(static fn(array $c): string => $c['name'] . '/' . $c['job'], $crew),
        );

        /** @var list<array{name: string, logo_url: string|null, origin_country: string}> $companies */
        $companies = $details['production_companies'];
        $this->assertSame(
            ['Revolution Studios', 'Surnow Productions', 'FOX'],
            array_map(static fn(array $c): string => $c['name'], $companies),
        );
        $this->assertSame('Revolution Studios', $details['studio']);

        $this->assertSame('x7X2v4nQ8kM', $details['trailer_key']);
        $this->assertSame('YouTube', $details['trailer_site']);
        $this->assertSame('https://www.youtube.com/watch?v=x7X2v4nQ8kM', $details['trailer_url']);
        $this->assertSame('/twA7X4.png', $details['logo_path']);
        $this->assertStringContainsString('/t/p/original/twA7X4.png', $details['logo_url']);
    }

    public function testGetDetailsParsesUsMovieCertificationFromReleaseDates(): void
    {
        $http = $this->httpMock();
        $http->method('get')->willReturn(self::tmdbFixture('movie-details-27205.json'));

        $details = (new TmdbProvider('k', $http))->getDetails('27205');

        $this->assertSame('PG-13', $details['official_rating']);
        $this->assertSame('Inception', $details['name']);
        $this->assertSame('2010', $details['year']);
        $this->assertSame('tt1375666', $details['imdb_id']);
        $this->assertSame('27205', $details['tmdb_id']);
        $this->assertSame(8.369, $details['vote_average']);
        $this->assertSame(36573, $details['vote_count']);
        $this->assertSame(['Action', 'Science Fiction', 'Thriller'], $details['genres']);
        $this->assertSame(['dream', 'subconscious', 'mind'], $details['tags']);
        $this->assertSame('Your mind is the scene of the crime.', $details['tagline']);
        $this->assertSame(160000000, $details['budget']);
        $this->assertSame(826100000, $details['revenue']);
        $this->assertSame(148 * 600000000, $details['runtime_ticks']);
        $this->assertSame('Christopher Nolan', $details['director']);
        $this->assertSame('Legendary Entertainment', $details['studio']);

        /** @var list<array{name: string, logo_url: string|null, origin_country: string}> $companies */
        $companies = $details['production_companies'];
        $this->assertSame(
            ['Legendary Entertainment', 'Syncopy'],
            array_map(static fn(array $c): string => $c['name'], $companies),
        );

        /** @var list<array<string, mixed>> $cast */
        $cast = $details['cast'];
        $this->assertSame('Leonardo DiCaprio', $cast[0]['name']);
        $this->assertSame('Cobb', $cast[0]['role']);
        $this->assertSame('6193', $cast[0]['id']);
        $this->assertStringStartsWith('https://', (string) $cast[0]['profile_url']);

        // Key crew kept (Director/Writer/Producers), SoundComposer dropped.
        /** @var list<array{name: string, job: string}> $crew */
        $crew = $details['crew'];
        $this->assertSame(
            [
                'Christopher Nolan/Director',
                'Christopher Nolan/Writer',
                'Emma Thomas/Producer',
                'Charles Roven/Producer',
            ],
            array_map(static fn(array $c): string => $c['name'] . '/' . $c['job'], $crew),
        );

        // Official YouTube trailer outranks the unofficial teaser.
        $this->assertSame('YoHD9XEInc0', $details['trailer_key']);
        $this->assertSame('YouTube', $details['trailer_site']);
        $this->assertSame('/tYobNn07c8X1D9XtL4pQ1sV6cMz.png', $details['logo_path']);
    }

    public function testGetDetailsPrefersTheatricalCertificationOverOtherReleaseTypes(): void
    {
        $http = $this->httpMock();
        $http->method('get')->willReturn([
            'id' => 1,
            'title' => 'Film',
            'release_dates' => ['results' => [
                ['iso_3166_1' => 'US', 'release_dates' => [
                    ['certification' => 'NR', 'type' => 4],    // digital
                    ['certification' => 'R', 'type' => 3],     // theatrical wins
                ]],
            ]],
        ]);

        $details = (new TmdbProvider('k', $http))->getDetails('1');

        $this->assertSame('R', $details['official_rating']);
    }

    public function testGetDetailsFallsBackToFirstNonEmptyCertificationWhenNoTheatrical(): void
    {
        $http = $this->httpMock();
        $http->method('get')->willReturn([
            'id' => 1,
            'title' => 'Film',
            'release_dates' => ['results' => [
                ['iso_3166_1' => 'US', 'release_dates' => [
                    ['certification' => '', 'type' => 1],
                    ['certification' => 'PG', 'type' => 4], // only dated cert available
                ]],
            ]],
        ]);

        $details = (new TmdbProvider('k', $http))->getDetails('1');

        $this->assertSame('PG', $details['official_rating']);
    }

    public function testGetDetailsOfficialRatingNullWhenNoUsCertification(): void
    {
        $http = $this->httpMock();
        $http->method('get')->willReturn([
            'id' => 1,
            'title' => 'Film',
            'release_dates' => ['results' => [
                ['iso_3166_1' => 'GB', 'release_dates' => [['certification' => '15', 'type' => 3]]],
                ['iso_3166_1' => 'US', 'release_dates' => [['certification' => '', 'type' => 3]]],
            ]],
        ]);

        $details = (new TmdbProvider('k', $http))->getDetails('1');

        $this->assertNull($details['official_rating']);
    }

    public function testGetDetailsScansLaterUsEntryWhenFirstHasNoCert(): void
    {
        // FINDING 4: a first US results[] entry whose certs are all empty must
        // NOT short-circuit the scan — a later US entry's non-empty cert wins.
        $http = $this->httpMock();
        $http->method('get')->willReturn([
            'id' => 1,
            'title' => 'Film',
            'release_dates' => ['results' => [
                ['iso_3166_1' => 'US', 'release_dates' => [
                    ['certification' => '', 'type' => 1], // empty-only US entry
                ]],
                ['iso_3166_1' => 'US', 'release_dates' => [
                    ['certification' => 'R', 'type' => 3], // theatrical, later entry
                ]],
            ]],
        ]);

        $details = (new TmdbProvider('k', $http))->getDetails('1');

        $this->assertSame('R', $details['official_rating']);
    }

    public function testGetDetailsPrefersTheatricalAcrossMultipleUsEntries(): void
    {
        // A non-theatrical cert in an earlier US entry is only a fallback; a
        // theatrical (type 3) cert in a later US entry still wins.
        $http = $this->httpMock();
        $http->method('get')->willReturn([
            'id' => 1,
            'title' => 'Film',
            'release_dates' => ['results' => [
                ['iso_3166_1' => 'US', 'release_dates' => [
                    ['certification' => 'PG', 'type' => 4], // digital fallback
                ]],
                ['iso_3166_1' => 'US', 'release_dates' => [
                    ['certification' => 'PG-13', 'type' => 3], // theatrical wins
                ]],
            ]],
        ]);

        $details = (new TmdbProvider('k', $http))->getDetails('1');

        $this->assertSame('PG-13', $details['official_rating']);
    }

    public function testGetDetailsOfficialRatingNullWhenReleaseDatesAbsent(): void
    {
        $http = $this->httpMock();
        $http->method('get')->willReturn(['id' => 1, 'title' => 'Film']);

        $details = (new TmdbProvider('k', $http))->getDetails('1');

        $this->assertNull($details['official_rating']);
    }

    public function testGetTvDetailsThreadsTvdbIdFromExternalIds(): void
    {
        // M3: the TheTVDB id (integer in TMDB's external_ids) must surface as a
        // string `tvdb_id` on the formatted record so the theme-music resolver
        // can build the Plex-archive fallback URL.
        $http = $this->httpMock();
        $http->method('get')->willReturn([
            'id' => 1668,
            'name' => '24',
            'external_ids' => ['imdb_id' => 'tt0285331', 'tvdb_id' => 76290],
        ]);

        $details = (new TmdbProvider('k', $http))->getTvDetails('1668');

        $this->assertSame('76290', $details['tvdb_id']);
    }

    public function testGetTvDetailsTvdbIdNullWhenAbsent(): void
    {
        $http = $this->httpMock();
        $http->method('get')->willReturn([
            'id' => 1668,
            'name' => '24',
            'external_ids' => ['imdb_id' => 'tt0285331'],
        ]);

        $details = (new TmdbProvider('k', $http))->getTvDetails('1668');

        $this->assertNull($details['tvdb_id']);
    }

    public function testGetTvSeasonMapsEpisodesAndPoster(): void
    {
        $http = $this->httpMock();
        $http->method('get')->willReturn([
            'poster_path' => '/s1.jpg',
            'overview' => 'Season one.',
            'episodes' => [
                ['episode_number' => 1, 'name' => '12:00 A.M.', 'overview' => 'O1', 'still_path' => '/e1.jpg', 'air_date' => '2001-11-06', 'runtime' => 44],
                ['episode_number' => 2, 'name' => '1:00 A.M.', 'overview' => 'O2', 'still_path' => null, 'air_date' => '2001-11-13', 'runtime' => 43],
            ],
        ]);

        $season = (new TmdbProvider('k', $http))->getTvSeason('1668', 1);

        $this->assertSame('/s1.jpg', $season['poster_path']);
        $this->assertCount(2, $season['episodes']);
        $this->assertSame('12:00 A.M.', $season['episodes'][0]['name']);
        $this->assertSame(44, $season['episodes'][0]['runtime']);
    }

    public function testGetTvSeasonRequestsCreditsAndCapturesGuestStarsCrewAndVote(): void
    {
        $http = $this->httpMock();
        $http->expects($this->once())
            ->method('get')
            ->with(
                '/tv/1668/season/1',
                $this->callback(static function (array $p): bool {
                    $append = is_string($p['append_to_response'] ?? null) ? $p['append_to_response'] : '';
                    return str_contains($append, 'credits');
                }),
            )
            ->willReturn([
                'poster_path' => '/s1.jpg',
                'overview' => 'Season one.',
                // Season-level regular cast (appended credits) — a base for every episode.
                'credits' => [
                    'cast' => [
                        ['name' => 'Kiefer Sutherland', 'character' => 'Jack Bauer', 'profile_path' => '/kiefer.jpg'],
                    ],
                ],
                'episodes' => [
                    [
                        'episode_number' => 1,
                        'name' => '12:00 A.M.',
                        'overview' => 'O1',
                        'still_path' => '/e1.jpg',
                        'air_date' => '2001-11-06',
                        'runtime' => 44,
                        'vote_average' => 7.8,
                        'guest_stars' => [
                            ['name' => 'Dennis Haysbert', 'character' => 'David Palmer', 'profile_path' => '/dennis.jpg'],
                            ['name' => 'Kiefer Sutherland', 'character' => 'Jack Bauer'], // dup regular → deduped
                        ],
                        'crew' => [
                            ['name' => 'Stephen Hopkins', 'job' => 'Director', 'profile_path' => '/hopkins.jpg'],
                            ['name' => 'Some Gaffer', 'job' => 'Gaffer'], // non-key job dropped
                        ],
                    ],
                ],
            ]);

        $season = (new TmdbProvider('k', $http))->getTvSeason('1668', 1);

        $ep = $season['episodes'][0];
        $this->assertSame(7.8, $ep['vote_average']);

        // Cast = season regulars ∪ guest stars, de-duplicated by name, canonical shape.
        $castNames = array_map(static fn(array $c): string => $c['name'], $ep['cast']);
        $this->assertSame(['Kiefer Sutherland', 'Dennis Haysbert'], $castNames);
        $this->assertSame('Jack Bauer', $ep['cast'][0]['role']);
        $this->assertSame('https://image.tmdb.org/t/p/w185/kiefer.jpg', $ep['cast'][0]['profile_url']);
        $this->assertSame('David Palmer', $ep['cast'][1]['role']);

        // Crew = episode key crew only (Director kept, Gaffer dropped).
        $this->assertCount(1, $ep['crew']);
        $this->assertSame('Stephen Hopkins', $ep['crew'][0]['name']);
        $this->assertSame('Director', $ep['crew'][0]['job']);
        $this->assertSame('https://image.tmdb.org/t/p/w185/hopkins.jpg', $ep['crew'][0]['profile_url']);
    }

    public function testGetTvDetailsExposesTagsFromKeywords(): void
    {
        $http = $this->httpMock();
        $http->method('get')->willReturn([
            'id' => 1668,
            'name' => '24',
            'first_air_date' => '2001-11-06',
            // TMDB TV nests keywords under keywords.results[].
            'keywords' => ['results' => [
                ['id' => 1, 'name' => 'terrorism'],
                ['id' => 2, 'name' => 'counter terrorism'],
                ['id' => 1, 'name' => 'terrorism'], // dup name → de-duped
            ]],
        ]);

        $details = (new TmdbProvider('k', $http))->getTvDetails('1668');

        $this->assertSame(['terrorism', 'counter terrorism'], $details['tags']);
    }

    public function testGetTvDetailsRequestsKeywords(): void
    {
        $http = $this->httpMock();
        $http->expects($this->once())
            ->method('get')
            ->with('/tv/1668', $this->callback(static function (array $p): bool {
                $append = is_string($p['append_to_response'] ?? null) ? $p['append_to_response'] : '';
                return str_contains($append, 'keywords');
            }))
            ->willReturn(['id' => 1668, 'name' => '24']);

        (new TmdbProvider('k', $http))->getTvDetails('1668');
    }

    public function testGetTvDetailsReturnsEmptyOnNullResponse(): void
    {
        $http = $this->httpMock();
        $http->method('get')->willReturn(null);

        $this->assertSame([], (new TmdbProvider('k', $http))->getTvDetails('1668'));
    }

    public function testGetDetailsEmitsRichCastCrewAndCompaniesForMovie(): void
    {
        $http = $this->httpMock();
        $http->method('get')->willReturn([
            'id' => 603,
            'title' => 'The Matrix',
            'release_date' => '1999-03-30',
            'production_companies' => [
                ['name' => 'Warner Bros.', 'logo_path' => '/wb.png', 'origin_country' => 'US'],
                ['name' => 'Village Roadshow', 'logo_path' => null, 'origin_country' => 'AU'],
                ['name' => ''], // skipped (empty name)
            ],
            'credits' => [
                'cast' => [
                    ['name' => 'Keanu Reeves', 'character' => 'Neo', 'order' => 0, 'profile_path' => '/keanu.jpg', 'id' => 287],
                    ['name' => 'Carrie-Anne Moss', 'character' => 'Trinity', 'order' => 1, 'profile_path' => null],
                    ['name' => '', 'character' => 'Extra', 'order' => 2], // skipped (no name)
                ],
                'crew' => [
                    ['name' => 'Lana Wachowski', 'job' => 'Director', 'profile_path' => '/lana.jpg', 'id' => 1032820],
                    ['name' => 'Lana Wachowski', 'job' => 'Director'], // dup name+job → de-duped
                    ['name' => 'Lilly Wachowski', 'job' => 'Writer', 'profile_path' => null],
                    ['name' => 'Joel Silver', 'job' => 'Producer'],
                    ['name' => 'Bill Pope', 'job' => 'Director of Photography'], // not a key job → dropped
                ],
            ],
        ]);

        $details = (new TmdbProvider('k', $http))->getDetails('603');

        // Flat `actors` (objects with order) UNCHANGED.
        /** @var list<array<string, mixed>> $actors */
        $actors = $details['actors'];
        $this->assertSame('Keanu Reeves', $actors[0]['name']);
        $this->assertSame('Neo', $actors[0]['role']);

        // Rich cast with profile photos.
        /** @var list<array<string, mixed>> $cast */
        $cast = $details['cast'];
        $this->assertCount(2, $cast);
        $this->assertSame([
            'name' => 'Keanu Reeves',
            'role' => 'Neo',
            'profile_url' => 'https://image.tmdb.org/t/p/w185/keanu.jpg',
            // S72: the TMDB person id rides along (int coerced to string), the
            // stable key for the shared people-photo cache.
            'id' => '287',
        ], $cast[0]);
        $this->assertNull($cast[1]['profile_url']);

        // Crew: key jobs only, deduped by name+job.
        /** @var list<array{name: string, job: string, profile_url: string|null, id: string|null}> $crew */
        $crew = $details['crew'];
        $crewKeys = array_map(static fn(array $c): string => $c['name'] . '/' . $c['job'], $crew);
        $this->assertSame(
            ['Lana Wachowski/Director', 'Lilly Wachowski/Writer', 'Joel Silver/Producer'],
            $crewKeys,
        );
        $this->assertSame('https://image.tmdb.org/t/p/w185/lana.jpg', $crew[0]['profile_url']);
        // S72: crew rides the person id too (key-crew path through filterKeyCrew).
        $this->assertSame('1032820', $crew[0]['id']);
        $this->assertNull($crew[1]['profile_url']);
        // Non-key job (Director of Photography) excluded — assert it is absent.
        $this->assertNotContains('Bill Pope/Director of Photography', $crewKeys);

        // Production companies with logo URLs; empty name skipped.
        /** @var list<array<string, mixed>> $companies */
        $companies = $details['production_companies'];
        $this->assertCount(2, $companies);
        $this->assertSame([
            'name' => 'Warner Bros.',
            'logo_url' => 'https://image.tmdb.org/t/p/w185/wb.png',
            'origin_country' => 'US',
        ], $companies[0]);
        $this->assertNull($companies[1]['logo_url']);

        // `studio` (first company) is still present, unchanged.
        $this->assertSame('Warner Bros.', $details['studio']);
    }

    public function testGetDetailsExposesTagsFromKeywordsForMovie(): void
    {
        $http = $this->httpMock();
        $http->method('get')->willReturn([
            'id' => 603,
            'title' => 'The Matrix',
            'release_date' => '1999-03-30',
            // TMDB movie nests keywords under keywords.keywords[] (TV uses results[]).
            'keywords' => ['keywords' => [
                ['id' => 1, 'name' => 'dystopia'],
                ['id' => 2, 'name' => 'artificial intelligence'],
                ['id' => 1, 'name' => 'dystopia'], // dup name → de-duped
                ['id' => 3, 'name' => ''], // blank → dropped
            ]],
        ]);

        $details = (new TmdbProvider('k', $http))->getDetails('603');

        $this->assertSame(['dystopia', 'artificial intelligence'], $details['tags']);
    }

    public function testGetDetailsRequestsKeywordsForMovie(): void
    {
        $http = $this->httpMock();
        $http->expects($this->once())
            ->method('get')
            ->with('/movie/603', $this->callback(static function (array $p): bool {
                $append = is_string($p['append_to_response'] ?? null) ? $p['append_to_response'] : '';
                return str_contains($append, 'keywords');
            }))
            ->willReturn(['id' => 603, 'title' => 'The Matrix']);

        (new TmdbProvider('k', $http))->getDetails('603');
    }

    public function testGetTvDetailsAppendsProductionCompanies(): void
    {
        $http = $this->httpMock();
        $http->expects($this->once())
            ->method('get')
            ->with('/tv/1668', $this->callback(static function (array $p): bool {
                $append = is_string($p['append_to_response'] ?? null) ? $p['append_to_response'] : '';
                return str_contains($append, 'production_companies')
                    && str_contains($append, 'aggregate_credits');
            }))
            ->willReturn(['id' => 1668, 'name' => '24']);

        (new TmdbProvider('k', $http))->getTvDetails('1668');
    }

    /**
     * The series-identification guards corroborate a candidate against TMDB's own
     * `alternative_titles` and production origin, so `getTvDetails()` has to
     * surface them. `alternative_titles` rides on `append_to_response`, i.e. it
     * costs no extra round-trip.
     */
    public function testGetTvDetailsSurfacesIdentityCorroborationFields(): void
    {
        $http = $this->httpMock();
        $http->expects($this->once())
            ->method('get')
            ->with('/tv/61333', $this->callback(static function (array $p): bool {
                $append = is_string($p['append_to_response'] ?? null) ? $p['append_to_response'] : '';
                return str_contains($append, 'alternative_titles');
            }))
            ->willReturn([
                'id' => 61333,
                'name' => 'Stigma of the Wind',
                'original_name' => '風のスティグマ',
                'original_language' => 'ja',
                'origin_country' => ['JP', '', 'JP'],
                'alternative_titles' => [
                    'results' => [
                        ['iso_3166_1' => 'JP', 'title' => 'Kaze no Stigma'],
                        ['iso_3166_1' => 'US', 'title' => ' Kaze no Stigma '],
                        ['iso_3166_1' => 'XX', 'title' => ''],
                    ],
                ],
            ]);

        $details = (new TmdbProvider('k', $http))->getTvDetails('61333');

        $this->assertSame('ja', $details['original_language']);
        $this->assertSame(['JP'], $details['origin_country']);
        $this->assertSame(['Kaze no Stigma'], $details['alternative_titles']);
    }

    /** Absent identity fields degrade to empty rather than to a wrong value. */
    public function testGetTvDetailsIdentityFieldsDefaultToEmpty(): void
    {
        $http = $this->httpMock();
        $http->method('get')->willReturn(['id' => 1668, 'name' => '24']);

        $details = (new TmdbProvider('k', $http))->getTvDetails('1668');

        $this->assertSame('', $details['original_language']);
        $this->assertSame([], $details['origin_country']);
        $this->assertSame([], $details['alternative_titles']);
    }

    public function testGetTvDetailsEmitsRichCastCrewFromAggregateCreditsAndNetworks(): void
    {
        $http = $this->httpMock();
        $http->method('get')->willReturn([
            'id' => 1668,
            'name' => '24',
            'first_air_date' => '2001-11-06',
            'created_by' => [
                ['name' => 'Joel Surnow', 'profile_path' => '/surnow.jpg'],
                ['name' => 'Robert Cochran', 'profile_path' => null],
            ],
            'production_companies' => [
                ['name' => 'Imagine Television', 'logo_path' => '/imagine.png', 'origin_country' => 'US'],
            ],
            'networks' => [
                ['name' => 'FOX', 'logo_path' => '/fox.png', 'origin_country' => 'US'],
            ],
            'aggregate_credits' => [
                'cast' => [
                    [
                        'name' => 'Kiefer Sutherland',
                        'profile_path' => '/kiefer.jpg',
                        'roles' => [['character' => 'Jack Bauer']],
                        'order' => 0,
                        'id' => 119068,
                    ],
                    ['name' => '', 'roles' => [['character' => 'X']]], // skipped
                ],
                'crew' => [
                    ['name' => 'Jon Cassar', 'jobs' => [['job' => 'Director']], 'profile_path' => '/cassar.jpg'],
                    ['name' => 'Some Gaffer', 'jobs' => [['job' => 'Gaffer']]], // dropped
                ],
            ],
        ]);

        $details = (new TmdbProvider('k', $http))->getTvDetails('1668');

        // Flat actors stays a list of names.
        $this->assertSame(['Kiefer Sutherland'], $details['actors']);

        // Rich cast pulls role from roles[0].character + profile.
        /** @var list<array<string, mixed>> $cast */
        $cast = $details['cast'];
        $this->assertCount(1, $cast);
        $this->assertSame([
            'name' => 'Kiefer Sutherland',
            'role' => 'Jack Bauer',
            'profile_url' => 'https://image.tmdb.org/t/p/w185/kiefer.jpg',
            // S72: aggregate-credits cast rides the person id too.
            'id' => '119068',
        ], $cast[0]);

        // Crew: created_by mapped to Creator + key-job crew from aggregate_credits.
        /** @var list<array{name: string, job: string, profile_url: string|null, id: string|null}> $crew */
        $crew = $details['crew'];
        $crewKeys = array_map(static fn(array $c): string => $c['name'] . '/' . $c['job'], $crew);
        $this->assertSame(
            ['Joel Surnow/Creator', 'Robert Cochran/Creator', 'Jon Cassar/Director'],
            $crewKeys,
        );

        // Companies: production_companies AND networks both feed the list.
        /** @var list<array{name: string, logo_url: string|null, origin_country: string}> $productionCompanies */
        $productionCompanies = $details['production_companies'];
        $names = array_map(static fn(array $c): string => $c['name'], $productionCompanies);
        $this->assertSame(['Imagine Television', 'FOX'], $names);
        $this->assertSame('Imagine Television', $details['studio']);
    }

    public function testMergeCastDedupIsCaseAndWhitespaceInsensitive(): void
    {
        $ref = new \ReflectionMethod(TmdbProvider::class, 'mergeCast');

        $base = [
            ['name' => 'John Smith', 'role' => 'Lead', 'profile_url' => null],
        ];
        $guest = [
            // Same person as the regular, differing only by case + surrounding
            // whitespace — must NOT be duplicated in the merged cast.
            ['name' => ' john smith ', 'role' => 'Guest', 'profile_url' => 'p.jpg'],
            ['name' => 'Jane Doe', 'role' => 'Guest Star', 'profile_url' => null],
        ];

        /** @var list<array{name: string, role: string, profile_url: string|null}> $merged */
        $merged = $ref->invoke(new TmdbProvider('k'), $base, $guest);

        // First occurrence (the regular) kept verbatim; the case/space variant
        // dropped; the genuinely different guest survives.
        $this->assertSame(
            [
                ['name' => 'John Smith', 'role' => 'Lead', 'profile_url' => null],
                ['name' => 'Jane Doe', 'role' => 'Guest Star', 'profile_url' => null],
            ],
            $merged,
        );
    }

    public function testGetDetailsRequestsVideosForMovie(): void
    {
        $http = $this->httpMock();
        $http->expects($this->once())
            ->method('get')
            ->with('/movie/603', $this->callback(static function (array $p): bool {
                $append = is_string($p['append_to_response'] ?? null) ? $p['append_to_response'] : '';
                return str_contains($append, 'videos');
            }))
            ->willReturn(['id' => 603, 'title' => 'The Matrix']);

        (new TmdbProvider('k', $http))->getDetails('603');
    }

    public function testGetDetailsPrefersOfficialYouTubeTrailerForMovie(): void
    {
        $http = $this->httpMock();
        $http->method('get')->willReturn([
            'id' => 603,
            'title' => 'The Matrix',
            'release_date' => '1999-03-30',
            'videos' => ['results' => [
                // A teaser and a non-official trailer precede the official trailer;
                // the official YouTube Trailer must still win.
                ['site' => 'YouTube', 'type' => 'Teaser', 'key' => 'TEASER1', 'official' => true],
                ['site' => 'YouTube', 'type' => 'Trailer', 'key' => 'UNOFFICIAL', 'official' => false],
                ['site' => 'Vimeo', 'type' => 'Trailer', 'key' => 'VIMEOKEY', 'official' => true],
                ['site' => 'YouTube', 'type' => 'Trailer', 'key' => 'OFFICIAL1', 'official' => true],
            ]],
        ]);

        $details = (new TmdbProvider('k', $http))->getDetails('603');

        $this->assertSame('OFFICIAL1', $details['trailer_key']);
        $this->assertSame('YouTube', $details['trailer_site']);
        $this->assertSame('https://www.youtube.com/watch?v=OFFICIAL1', $details['trailer_url']);
    }

    public function testGetDetailsFallsBackToTeaserWhenNoTrailerForMovie(): void
    {
        $http = $this->httpMock();
        $http->method('get')->willReturn([
            'id' => 603,
            'title' => 'The Matrix',
            'videos' => ['results' => [
                ['site' => 'YouTube', 'type' => 'Teaser', 'key' => 'TEASERKEY', 'official' => false],
            ]],
        ]);

        $details = (new TmdbProvider('k', $http))->getDetails('603');

        $this->assertSame('https://www.youtube.com/watch?v=TEASERKEY', $details['trailer_url']);
    }

    public function testGetDetailsOmitsTrailerWhenNoUsableVideoForMovie(): void
    {
        $http = $this->httpMock();
        $http->method('get')->willReturn([
            'id' => 603,
            'title' => 'The Matrix',
            'videos' => ['results' => [
                // Non-YouTube trailer and a YouTube featurette → neither is usable.
                ['site' => 'Vimeo', 'type' => 'Trailer', 'key' => 'VIMEO'],
                ['site' => 'YouTube', 'type' => 'Featurette', 'key' => 'FEAT'],
            ]],
        ]);

        $details = (new TmdbProvider('k', $http))->getDetails('603');

        $this->assertArrayNotHasKey('trailer_url', $details);
        $this->assertArrayNotHasKey('trailer_key', $details);
        $this->assertArrayNotHasKey('trailer_site', $details);
    }

    public function testGetTvDetailsRequestsVideos(): void
    {
        $http = $this->httpMock();
        $http->expects($this->once())
            ->method('get')
            ->with('/tv/1668', $this->callback(static function (array $p): bool {
                $append = is_string($p['append_to_response'] ?? null) ? $p['append_to_response'] : '';
                return str_contains($append, 'videos');
            }))
            ->willReturn(['id' => 1668, 'name' => '24']);

        (new TmdbProvider('k', $http))->getTvDetails('1668');
    }

    public function testGetTvDetailsPrefersOfficialYouTubeTrailer(): void
    {
        $http = $this->httpMock();
        $http->method('get')->willReturn([
            'id' => 1668,
            'name' => '24',
            'first_air_date' => '2001-11-06',
            'videos' => ['results' => [
                ['site' => 'YouTube', 'type' => 'Teaser', 'key' => 'TZ', 'official' => true],
                ['site' => 'YouTube', 'type' => 'Trailer', 'key' => 'TVOFFICIAL', 'official' => true],
            ]],
        ]);

        $details = (new TmdbProvider('k', $http))->getTvDetails('1668');

        $this->assertSame('TVOFFICIAL', $details['trailer_key']);
        $this->assertSame('YouTube', $details['trailer_site']);
        $this->assertSame('https://www.youtube.com/watch?v=TVOFFICIAL', $details['trailer_url']);
    }

    public function testGetTvDetailsOmitsTrailerWhenNoVideos(): void
    {
        $http = $this->httpMock();
        $http->method('get')->willReturn([
            'id' => 1668,
            'name' => '24',
            'first_air_date' => '2001-11-06',
        ]);

        $details = (new TmdbProvider('k', $http))->getTvDetails('1668');

        $this->assertArrayNotHasKey('trailer_url', $details);
    }

    public function testGetTrailersStillParsesYouTubeTrailersAndTeasers(): void
    {
        $http = $this->httpMock();
        $http->method('get')->willReturn(self::tmdbFixture('movie-videos-603.json'));

        $trailers = (new TmdbProvider('k', $http))->getTrailers('603');

        // Only the two YouTube Trailer/Teaser entries survive: Vimeo + Featurette + Clip drop out.
        $this->assertCount(2, $trailers);
        $this->assertSame('Trailer (The Matrix - Official Trailer)', $trailers[0]['title']);
        $this->assertSame('https://www.youtube.com/watch?v=vSQKI5Kn0Xc', $trailers[0]['url']);
        $this->assertSame('Teaser (The Matrix - Teaser)', $trailers[1]['title']);
        $this->assertSame('https://www.youtube.com/watch?v=qap8bLxJ3XU', $trailers[1]['url']);
    }

    public function testGetDetailsRejectsTrailerWithMalformedKey(): void
    {
        $http = $this->httpMock();
        $http->method('get')->willReturn([
            'id' => 603,
            'title' => 'The Matrix',
            'videos' => ['results' => [
                // A key carrying markup must never be interpolated into a URL.
                ['site' => 'YouTube', 'type' => 'Trailer', 'key' => 'abc"><iframe', 'official' => true],
            ]],
        ]);

        $details = (new TmdbProvider('k', $http))->getDetails('603');

        $this->assertArrayNotHasKey('trailer_url', $details);
        $this->assertArrayNotHasKey('trailer_key', $details);
        $this->assertArrayNotHasKey('trailer_site', $details);
    }

    public function testGetTrailersDropsEntriesWithMalformedKey(): void
    {
        $http = $this->httpMock();
        $http->method('get')->willReturn(['results' => [
            // A key smuggling a query param is out of the safe charset → dropped.
            ['site' => 'YouTube', 'type' => 'Trailer', 'key' => 'x&list=PLmalicious', 'name' => 'Evil'],
            // A key smuggling a query string ('?' form) hits the same predicate
            // shared with extractPrimaryTrailer — dropped, never concatenated raw.
            ['site' => 'YouTube', 'type' => 'Teaser', 'key' => 'x?autoplay=1&origin=evil', 'name' => 'Hijack'],
            ['site' => 'YouTube', 'type' => 'Trailer', 'key' => 'ABC', 'name' => 'Main Trailer'],
        ]]);

        $trailers = (new TmdbProvider('k', $http))->getTrailers('603');

        $this->assertCount(1, $trailers);
        $this->assertSame('https://www.youtube.com/watch?v=ABC', $trailers[0]['url']);
    }

    public function testGetDetailsPrefersPngLogoOverSvg(): void
    {
        $http = $this->httpMock();
        $http->method('get')->willReturn([
            'id' => 603,
            'title' => 'The Matrix',
            'images' => ['logos' => [
                // Highest vote, but SVG — must lose to the PNG for the raster cache.
                ['file_path' => '/vector.svg', 'iso_639_1' => 'en', 'vote_average' => 9.0],
                ['file_path' => '/raster.png', 'iso_639_1' => 'en', 'vote_average' => 5.0],
            ]],
        ]);

        $details = (new TmdbProvider('k', $http))->getDetails('603');

        $this->assertSame('/raster.png', $details['logo_path']);
        $this->assertSame('https://image.tmdb.org/t/p/original/raster.png', $details['logo_url']);
    }

    public function testGetDetailsPrefersEnglishLogoThenNullLanguage(): void
    {
        $http = $this->httpMock();
        $http->method('get')->willReturn([
            'id' => 603,
            'title' => 'The Matrix',
            'images' => ['logos' => [
                ['file_path' => '/fr.png', 'iso_639_1' => 'fr', 'vote_average' => 9.0],
                ['file_path' => '/neutral.png', 'iso_639_1' => null, 'vote_average' => 8.0],
                ['file_path' => '/en.png', 'iso_639_1' => 'en', 'vote_average' => 1.0],
            ]],
        ]);

        $details = (new TmdbProvider('k', $http))->getDetails('603');

        // English wins outright despite the lowest vote.
        $this->assertSame('/en.png', $details['logo_path']);
    }

    public function testGetDetailsBreaksLogoTieByVoteAverage(): void
    {
        $http = $this->httpMock();
        $http->method('get')->willReturn([
            'id' => 603,
            'title' => 'The Matrix',
            'images' => ['logos' => [
                ['file_path' => '/low.png', 'iso_639_1' => 'en', 'vote_average' => 3.2],
                ['file_path' => '/high.png', 'iso_639_1' => 'en', 'vote_average' => 7.7],
            ]],
        ]);

        $details = (new TmdbProvider('k', $http))->getDetails('603');

        $this->assertSame('/high.png', $details['logo_path']);
    }

    public function testGetDetailsSvgOnlyLogoExposesUrlWithoutPngPreference(): void
    {
        $http = $this->httpMock();
        $http->method('get')->willReturn([
            'id' => 603,
            'title' => 'The Matrix',
            'images' => ['logos' => [
                ['file_path' => '/only.svg', 'iso_639_1' => 'en', 'vote_average' => 6.0],
            ]],
        ]);

        $details = (new TmdbProvider('k', $http))->getDetails('603');

        // With no PNG, the SVG URL is still surfaced (local raster caching is then
        // skipped downstream because the path is not a .png).
        $this->assertSame('/only.svg', $details['logo_path']);
        $this->assertSame('https://image.tmdb.org/t/p/original/only.svg', $details['logo_url']);
    }

    public function testGetDetailsWithoutLogosLeavesLogoFieldsAbsent(): void
    {
        $http = $this->httpMock();
        $http->method('get')->willReturn([
            'id' => 603,
            'title' => 'The Matrix',
            'images' => ['logos' => []],
        ]);

        $details = (new TmdbProvider('k', $http))->getDetails('603');

        $this->assertArrayNotHasKey('logo_path', $details);
        $this->assertArrayNotHasKey('logo_url', $details);
    }

    public function testGetTvDetailsSelectsPngLogo(): void
    {
        $http = $this->httpMock();
        $http->method('get')->willReturn([
            'id' => 1399,
            'name' => 'Game of Thrones',
            'first_air_date' => '2011-04-17',
            'images' => ['logos' => [
                ['file_path' => '/got.png', 'iso_639_1' => 'en', 'vote_average' => 8.0],
            ]],
        ]);

        $details = (new TmdbProvider('k', $http))->getTvDetails('1399');

        $this->assertSame('/got.png', $details['logo_path']);
        $this->assertSame('https://image.tmdb.org/t/p/original/got.png', $details['logo_url']);
    }

    public function testFallbackChainFetchesAtMostOncePerConfiguredLocale(): void
    {
        $http = $this->httpMock();
        $fetchedLocales = [];
        $http->method('get')->willReturnCallback(
            static function (string $endpoint, array $params = []) use (&$fetchedLocales): array {
                $locale = (string) ($params['language'] ?? '');
                $fetchedLocales[] = $locale;

                return match ($locale) {
                    // Primary: title present, overview and tagline missing.
                    'en-US' => ['id' => 603, 'title' => 'The Matrix'],
                    // German fills the overview only; French fills nothing.
                    'de-DE' => ['overview' => 'Die Matrix Handlung'],
                    default => [],
                };
            }
        );

        $provider = new TmdbProvider('k', $http);
        $chain = ['de-DE', 'fr-FR', 'de-DE', 'en-US'];
        $details = $provider->getDetails('603', ['language_fallback_chain' => $chain]);
        $secondCall = $provider->getDetails('603', ['language_fallback_chain' => $chain]);

        $this->assertSame('The Matrix', $details['name']);
        $this->assertSame('Die Matrix Handlung', $details['overview']);
        $this->assertSame($details['overview'], $secondCall['overview']);

        // Two getDetails calls cost exactly two primary fetches. The duplicate
        // de-DE is walked once, the en-US chain entry equals the primary
        // language and is skipped, and the second call reads de-DE/fr-FR from
        // the memo instead of the wire (finding 019: no serial re-fetch per
        // missing field-set per call).
        $this->assertSame(['en-US', 'de-DE', 'fr-FR', 'en-US'], $fetchedLocales);
    }

    public function testLegacyPreferredLocaleWalksTheSharedChainWithoutRefetchingThePrimaryLanguage(): void
    {
        $http = $this->httpMock();
        $fetchedLocales = [];
        $http->method('get')->willReturnCallback(
            static function (string $endpoint, array $params = []) use (&$fetchedLocales): array {
                $locale = (string) ($params['language'] ?? '');
                $fetchedLocales[] = $locale;

                return match ($locale) {
                    // Primary: localizable fields empty, Japanese original language.
                    'en-US' => ['id' => 603, 'original_language' => 'ja'],
                    'de-DE' => ['title' => 'Matrix Titel', 'overview' => 'Matrix Handlung'],
                    'ja-US' => ['tagline' => 'システムはあなたに従う'],
                    default => [],
                };
            }
        );

        $details = (new TmdbProvider('k', $http))->getDetails('603', ['preferred_locale' => 'de-DE']);

        // The retired twin chain was [de-DE, en-US, ja-US] with en-US fetched
        // despite the primary call already holding that exact response; the
        // shared walker skips the primary language and fills the remaining
        // fields from de-DE then ja-US (normalizeToLocale maps 2-letter codes
        // to the *-US locale form).
        $this->assertSame(['en-US', 'de-DE', 'ja-US'], $fetchedLocales);
        $this->assertSame('Matrix Titel', $details['name']);
        $this->assertSame('Matrix Handlung', $details['overview']);
        $this->assertSame('システムはあなたに従う', $details['tagline']);
    }

    public function testFailedFallbackFetchesStayRetryableWhileSuccessesAreMemoized(): void
    {
        $http = $this->httpMock();
        $fetchCounts = [];
        $http->method('get')->willReturnCallback(
            static function (string $endpoint, array $params = []) use (&$fetchCounts): ?array {
                $locale = (string) ($params['language'] ?? '');
                $fetchCounts[$locale] = ($fetchCounts[$locale] ?? 0) + 1;

                if ($locale === 'en-US') {
                    return ['id' => 603, 'title' => 'The Matrix'];
                }
                if ($locale === 'nl-NL') {
                    // Successful response without usable fields — worth remembering.
                    return [];
                }

                // de-DE: failure — must NOT be memoized, the next call retries.
                return null;
            }
        );

        $provider = new TmdbProvider('k', $http);
        $chain = ['nl-NL', 'de-DE'];
        $provider->getDetails('603', ['language_fallback_chain' => $chain]);
        $provider->getDetails('603', ['language_fallback_chain' => $chain]);

        $this->assertSame(2, $fetchCounts['en-US'], 'The primary call is fresh on every getDetails by design.');
        $this->assertSame(1, $fetchCounts['nl-NL'], 'An empty-but-successful locale response is memoized.');
        $this->assertSame(2, $fetchCounts['de-DE'], 'A failed locale fetch must stay retryable.');
    }

    public function testDeprecatedLocalizedFieldFallbackTwinIsDeleted(): void
    {
        $this->assertFalse(
            method_exists(TmdbProvider::class, 'applyLocalizedFieldFallback'),
            'The legacy fallback twin stays retired — the shared walker serves both option shapes (finding 019).'
        );
    }

    /**
     * Drift tooth (finding 029): the parser must depend on the EXACT wire key
     * names the vendored fixture records. Renaming a consumed field in memory
     * has to blind the parser — if a future refactor stops keying off these
     * names, or a fixture drifts off the real schema unnoticed, these pins
     * redden alongside the mapped parser tests above.
     */
    public function testRenamingSearchResultsKeyDriftsTheSearchTvParser(): void
    {
        $payload = self::tmdbFixture('search-tv-24.json');
        $payload['resutls'] = $payload['results'];
        unset($payload['results']);

        $http = $this->httpMock();
        $http->method('get')->willReturn($payload);

        $this->assertSame([], (new TmdbProvider('k', $http))->searchTv('24', []));
    }

    /** Renaming the appended `content_ratings` block must drop the US rating to null. */
    public function testRenamingContentRatingsKeyDriftsTheTvDetailsParser(): void
    {
        $payload = self::tmdbFixture('tv-details-1668.json');
        $payload['contentRatings'] = $payload['content_ratings'];
        unset($payload['content_ratings']);

        $http = $this->httpMock();
        $http->method('get')->willReturn($payload);

        $details = (new TmdbProvider('k', $http))->getTvDetails('1668');

        $this->assertNull($details['official_rating']);
    }

    /** Renaming the appended `release_dates` block must drop the US certification to null. */
    public function testRenamingReleaseDatesKeyDriftsTheMovieCertificationParser(): void
    {
        $payload = self::tmdbFixture('movie-details-27205.json');
        $payload['releaseDates'] = $payload['release_dates'];
        unset($payload['release_dates']);

        $http = $this->httpMock();
        $http->method('get')->willReturn($payload);

        $details = (new TmdbProvider('k', $http))->getDetails('27205');

        $this->assertNull($details['official_rating']);
    }

    /** Renaming the video `key` field must empty the trailer list (keyless entries are rejected). */
    public function testRenamingVideoKeyFieldDriftsTheTrailersParser(): void
    {
        $payload = self::tmdbFixture('movie-videos-603.json');
        foreach ($payload['results'] as &$entry) {
            $entry['videoKey'] = $entry['key'];
            unset($entry['key']);
        }
        unset($entry);

        $http = $this->httpMock();
        $http->method('get')->willReturn($payload);

        $this->assertCount(0, (new TmdbProvider('k', $http))->getTrailers('603'));
    }
}
