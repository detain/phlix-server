<?php

declare(strict_types=1);

namespace Phlix\Tests\Integration\Media;

use Phlix\Common\Uuid;
use Phlix\Media\Library\ItemRepository;
use Phlix\Tests\Support\Database\RequiresRealDatabase;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

/**
 * Real-DB proof of the Wave 2 host hook {@see ItemRepository::findByMetadataField()}:
 * a row written with an external id inside `metadata_json` (exactly the shape
 * the anilist plugin persists — a top-level `mal_id`, and the host resolver's
 * nested `external_ids.<source>`) can be found back by that id, a non-matching
 * value returns null, and a value carrying SQL/JSON metacharacters is treated
 * as a plain bound parameter (no injection).
 *
 * This exercises MySQL's actual `JSON_UNQUOTE(JSON_EXTRACT(metadata_json, ?))`
 * evaluation (JSON number vs string coercion, the bound path argument) that a
 * mocked connection cannot. CI applies all migrations to the `phlix_test`
 * MySQL service before the suite; locally — with no reachable MySQL — the test
 * self-skips. The unit tests
 * {@see \Phlix\Tests\Unit\Media\Library\ItemRepositoryTest} cover the query
 * shape + injection-safety with a mock regardless.
 */
final class FindByMetadataFieldTest extends TestCase
{
    use RequiresRealDatabase;

    private ?Connection $db = null;

    /** @var string UUID of the disposable parent library. */
    private string $libraryId = '';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->db = $this->requireRealDatabase('skipping findByMetadataField test. Runs in CI / docker-compose.');

        $this->libraryId = $this->uuid();
        $this->db->query(
            'INSERT INTO libraries (id, name, type, paths) VALUES (?, ?, ?, ?)',
            [$this->libraryId, 'findByMetadataField Lib', 'movie', json_encode(['/tmp/phlix-fbmf-test'])],
        );
    }

    #[\Override]
    protected function tearDown(): void
    {
        if ($this->db !== null && $this->libraryId !== '') {
            // ON DELETE CASCADE removes the media_items rows with the parent library.
            $this->db->query('DELETE FROM libraries WHERE id = ?', [$this->libraryId]);
        }
        parent::tearDown();
    }

    public function testFindsRowByTopLevelMalId(): void
    {
        $this->assertNotNull($this->db);
        $repo = new ItemRepository($this->db);

        // Persist the anilist shape: a top-level integer `mal_id` in the blob,
        // written through the same update(['metadata_json' => …]) seam the
        // plugin uses.
        $id = $repo->create([
            'library_id' => $this->libraryId,
            'name' => 'Cowboy Bebop',
            'type' => 'movie',
            'path' => '/tmp/phlix-fbmf-test/bebop.mkv',
        ]);
        $repo->update($id, ['metadata_json' => ['mal_id' => 205, 'title_english' => 'Cowboy Bebop']]);

        // mal_id is a JSON number; the plugin passes an int. Both match.
        $foundByInt = $repo->findByMetadataField('mal_id', 205);
        $this->assertNotNull($foundByInt);
        $this->assertSame($id, $foundByInt['id']);

        $foundByString = $repo->findByMetadataField('mal_id', '205');
        $this->assertNotNull($foundByString);
        $this->assertSame($id, $foundByString['id']);
    }

    public function testFindsRowByNestedExternalId(): void
    {
        $this->assertNotNull($this->db);
        $repo = new ItemRepository($this->db);

        $id = $repo->create([
            'library_id' => $this->libraryId,
            'name' => 'The Thing',
            'type' => 'movie',
            'path' => '/tmp/phlix-fbmf-test/thing.mkv',
        ]);
        $repo->update($id, ['metadata_json' => ['external_ids' => ['imdb' => 'tt0084787']]]);

        $found = $repo->findByMetadataField('external_ids.imdb', 'tt0084787');
        $this->assertNotNull($found);
        $this->assertSame($id, $found['id']);
    }

    public function testReturnsNullForNonMatchingValue(): void
    {
        $this->assertNotNull($this->db);
        $repo = new ItemRepository($this->db);

        $id = $repo->create([
            'library_id' => $this->libraryId,
            'name' => 'Akira',
            'type' => 'movie',
            'path' => '/tmp/phlix-fbmf-test/akira.mkv',
        ]);
        $repo->update($id, ['metadata_json' => ['mal_id' => 47]]);

        $this->assertNull($repo->findByMetadataField('mal_id', 999999));
    }

    public function testInjectionMetacharactersAreTreatedAsAPlainValue(): void
    {
        $this->assertNotNull($this->db);
        $repo = new ItemRepository($this->db);

        // A value laden with SQL/JSON metacharacters must not blow up the query
        // and must not match anything — it is a bound parameter, not code. The
        // disposable library still exists after the call (proves no DROP ran).
        $payload = "205' OR '1'='1";
        $this->assertNull($repo->findByMetadataField('mal_id', $payload));

        $stillThere = $this->db->query('SELECT id FROM libraries WHERE id = ?', [$this->libraryId]);
        $this->assertNotEmpty($stillThere, 'the query must be fully parameterized (library survives)');
    }

    // ------------------------------------------------------------------
    // findManyByMetadataField() — the set form of the seam (S-anilist-036).
    // ------------------------------------------------------------------

    public function testFindManyAnswersTheWholeSetFromRealJsonEvaluation(): void
    {
        $this->assertNotNull($this->db);
        $repo = new ItemRepository($this->db);

        // Three rows in the anilist shape (top-level integer mal_id) plus one
        // in the host resolver's nested shape, written through the same
        // update(['metadata_json' => …]) seam the plugin uses.
        $bebop = $repo->create([
            'library_id' => $this->libraryId,
            'name' => 'Cowboy Bebop',
            'type' => 'movie',
            'path' => '/tmp/phlix-fbmf-test/bebop-many.mkv',
        ]);
        $repo->update($bebop, ['metadata_json' => ['mal_id' => 205]]);

        $akira = $repo->create([
            'library_id' => $this->libraryId,
            'name' => 'Akira',
            'type' => 'movie',
            'path' => '/tmp/phlix-fbmf-test/akira-many.mkv',
        ]);
        $repo->update($akira, ['metadata_json' => ['mal_id' => 47]]);

        $thing = $repo->create([
            'library_id' => $this->libraryId,
            'name' => 'The Thing',
            'type' => 'movie',
            'path' => '/tmp/phlix-fbmf-test/thing-many.mkv',
        ]);
        $repo->update($thing, ['metadata_json' => ['external_ids' => ['imdb' => 'tt0084787']]]);

        // A mixed set: JSON numbers match int AND string binds (the same
        // coercion the single-value form proves), a non-matching id is
        // simply absent, and the nested key resolves through its dotted path.
        $rows = $repo->findManyByMetadataField('mal_id', [205, '47', 999999]);
        $this->assertCount(2, $rows, 'both numeric hits, the miss absent');

        $byId = array_column($rows, null, 'id');
        $this->assertArrayHasKey($bebop, $byId);
        $this->assertArrayHasKey($akira, $byId);
        $this->assertSame(205, $byId[$bebop]['metadata']['mal_id'], 'rows come back hydrated');
        $this->assertSame(47, $byId[$akira]['metadata']['mal_id']);

        $nested = $repo->findManyByMetadataField('external_ids.imdb', ['tt9999999', 'tt0084787']);
        $this->assertCount(1, $nested);
        $this->assertSame($thing, $nested[0]['id']);
    }

    public function testFindManyWithNoMatchesAndEmptyInputReturnsEmptyList(): void
    {
        $this->assertNotNull($this->db);
        $repo = new ItemRepository($this->db);

        $this->assertSame([], $repo->findManyByMetadataField('mal_id', [987654, 987655]));
        $this->assertSame([], $repo->findManyByMetadataField('mal_id', []));
    }

    public function testFindManyInjectionMetacharactersAreTreatedAsPlainValues(): void
    {
        $this->assertNotNull($this->db);
        $repo = new ItemRepository($this->db);

        // Same law as the single-value form, now inside an IN list: a value
        // carrying SQL/JSON metacharacters is a bound parameter, not code.
        $payload = "205' OR '1'='1";
        $this->assertSame([], $repo->findManyByMetadataField('mal_id', [$payload, 'nope']));

        $stillThere = $this->db->query('SELECT id FROM libraries WHERE id = ?', [$this->libraryId]);
        $this->assertNotEmpty($stillThere, 'the query must be fully parameterized (library survives)');
    }

    /**
     * S443 — delegates to the CSPRNG-backed {@see Uuid::v4()}. This copy used
     * to re-implement the old `sprintf(mt_rand(...))` format LOCALLY, which
     * kept its minted CHAR(36) primary keys steerable by PHPUnit's
     * `mt_srand(randomOrderSeed)` (and by mid-run re-pins): two same-seed runs
     * replayed identical ids and collided on `Duplicate entry ... for key
     * 'PRIMARY'` — the Music 1062 class S111/S334 removed from the fixture
     * side and S443 removes from the source. The local copy is now the single
     * shared generator, which no order seed can steer.
     */
    private function uuid(): string
    {
        return Uuid::v4();
    }
}
