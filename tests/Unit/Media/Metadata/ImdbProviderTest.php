<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Metadata;

use PHPUnit\Framework\TestCase;
use Phlix\Media\Metadata\ImdbProvider;
use Phlix\Media\Metadata\Imdb\ImdbLookup;
use Workerman\MySQL\Connection;

/**
 * Unit tests for {@see ImdbProvider}: search/getDetails return shapes against a
 * mocked {@see ImdbLookup} (itself backed by a mocked Connection).
 *
 * @since 0.21.0
 */
class ImdbProviderTest extends TestCase
{
    /**
     * Build an ImdbLookup whose mocked Connection returns the given row(s).
     *
     * @param list<array<string, mixed>> $rows
     */
    private function lookupReturning(array $rows): ImdbLookup
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn($rows);
        return new ImdbLookup($db);
    }

    /**
     * Vendored recorded payload (finding 029). The IMDB "wire" for this provider
     * is the `imdb_titles` projection row as the driver returns it — every column
     * arrives as a string from MySQL. Recorded from the row the importer derives
     * for tt0133093 (The Matrix, 1999) out of the IMDb non-commercial datasets;
     * ratings/vote figures are dataset-scaled fixtures, not live values.
     *
     * @return array<string, string>
     */
    private static function recordedTitleRow(): array
    {
        $path = __DIR__ . '/../../../Fixtures/Media/Metadata/imdb/title-basics-tt0133093.json';
        self::assertFileExists($path);
        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    public function testGetProvidersAndSourceName(): void
    {
        $provider = new ImdbProvider($this->lookupReturning([]));
        $this->assertSame(['imdb'], $provider->getProviders());
        $this->assertSame('imdb', $provider->getSourceName());
    }

    public function testSearchReturnsSingleResult(): void
    {
        $lookup = $this->lookupReturning([self::recordedTitleRow()]);

        $provider = new ImdbProvider($lookup);
        $results = $provider->search('The Matrix', ['year' => 1999]);

        $this->assertCount(1, $results);
        $this->assertSame('tt0133093', $results[0]['id']);
        $this->assertSame('The Matrix', $results[0]['title']);
        $this->assertSame('', $results[0]['overview']);
        $this->assertSame(1999, $results[0]['year']);
        $this->assertSame(8.7, $results[0]['vote_average']);
        $this->assertSame(1900000, $results[0]['vote_count']);
    }

    /**
     * Drift tooth (finding 029): the mapping keys off the exact column names the
     * driver returns. Renaming `primary_title`/`start_year` in a recorded row
     * must degrade title/year — proving the tests ride the real shape, not a
     * hand-authored one the SQL could never emit.
     */
    public function testRenamingRowColumnsDriftsTheMapping(): void
    {
        $row = self::recordedTitleRow();
        $row['primaryTitle'] = $row['primary_title'];
        unset($row['primary_title']);
        $row['startYear'] = $row['start_year'];
        unset($row['start_year']);

        $provider = new ImdbProvider($this->lookupReturning([$row]));
        $results = $provider->search('The Matrix', ['year' => 1999]);

        $this->assertSame('', $results[0]['title']);
        $this->assertNull($results[0]['year']);
    }

    public function testSearchReturnsEmptyWhenNoMatch(): void
    {
        $provider = new ImdbProvider($this->lookupReturning([]));
        $this->assertSame([], $provider->search('No Such Movie', []));
    }

    public function testGetDetailsMapsToDetailsShape(): void
    {
        $lookup = $this->lookupReturning([self::recordedTitleRow()]);

        $provider = new ImdbProvider($lookup);
        $details = $provider->getDetails('tt0133093');

        $this->assertSame('tt0133093', $details['imdb_id']);
        $this->assertSame('The Matrix', $details['title']);
        $this->assertSame(['imdb' => 'tt0133093'], $details['external_ids']);
        $this->assertSame(8.7, $details['rating']);
        $this->assertSame(['Action', 'Sci-Fi'], $details['genres']);
        $this->assertSame(1999, $details['year']);
        $this->assertSame(136, $details['runtime']);
    }

    public function testGetDetailsReturnsEmptyWhenNotFound(): void
    {
        $provider = new ImdbProvider($this->lookupReturning([]));
        $this->assertSame([], $provider->getDetails('tt0000000'));
    }

    public function testGetImagesReturnsEmpty(): void
    {
        $provider = new ImdbProvider($this->lookupReturning([]));
        $this->assertSame([], $provider->getImages('tt0133093'));
    }
}
