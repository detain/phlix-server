<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media;

use Phlix\Common\Util\RowMap;
use Phlix\Media\ChapterSearchService;
use Phlix\Media\Library\ItemRepository;
use Phlix\Media\MarkerType;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

/**
 * Unit tests for {@see ChapterSearchService} (library-011).
 *
 * The two search methods advertise "shaped media items ... with marker info"
 * and SELECT the marker columns, so the marker data is a READ contract: it
 * must ride into the returned shapes as a per-item `marker` sub-object
 * {start_time_ms, end_time_ms, label, duration_ms}. Before library-011 the
 * map these tests pin was built and then discarded by `array_map(shape)`,
 * so the promise was theater — deleting the whole merge stayed green.
 *
 * This suite is also the moved home of the E-09 cohort 5a legacy-oracle
 * vectors (from tests/Unit/Server/WebPortal/WebPortalRouterSearchTotalTest.php):
 * the decode fold decides WHICH marker entries can attach, so it lives with
 * the contract it now gates. The router test keeps its router legs.
 */
final class ChapterSearchServiceTest extends TestCase
{
    /**
     * Build a service whose ranking query returns $rows and whose hydration
     * returns $items; the ids passed to findByIds() are recorded in $seen so
     * the decode-leg round trips can pin what hydration actually received.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param list<array<string, mixed>> $items
     * @param array<int, mixed>|null $seen OUT: ids handed to findByIds()
     */
    private function service(array $rows, array $items, ?array &$seen = null): ChapterSearchService
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn($rows);

        $repo = $this->createMock(ItemRepository::class);
        $repo->method('findByIds')->willReturnCallback(
            /** @param array<int, mixed> $ids */
            function (array $ids) use ($items, &$seen): array {
                $seen = $ids;
                return $items;
            }
        );

        return new ChapterSearchService($db, $repo);
    }

    public function testSearchByMarkerProximityAttachesMarkerInfoToShapedItems(): void
    {
        $rows = [
            [
                'media_item_id' => 'm-1',
                'start_time_ms' => 1000,
                'end_time_ms' => 5000,
                'duration_ms' => 4000,
                'label' => 'Cold open',
            ],
            [
                'media_item_id' => 'm-2',
                'start_time_ms' => 60000,
                'end_time_ms' => 60500,
                'duration_ms' => 500,
                'label' => null,
            ],
        ];
        // Hydration order (findByIds) governs result order, NOT query order —
        // and a hydrated item with no marker row must OMIT the key entirely.
        $items = [
            ['id' => 'm-2', 'name' => 'Blade Runner', 'type' => 'movie'],
            ['id' => 'm-1', 'name' => 'Dune', 'type' => 'movie'],
            ['id' => 'm-3', 'name' => 'Nobody', 'type' => 'movie'],
        ];

        $seen = null;
        $service = $this->service($rows, $items, $seen);
        $result = $service->searchByMarkerProximity(MarkerType::Intro, 5000, 300, 'user-1', 10);

        self::assertSame(['m-1', 'm-2'], $seen);
        self::assertCount(3, $result);
        self::assertSame('m-2', $result[0]['id']);
        self::assertSame([
            'start_time_ms' => 60000,
            'end_time_ms' => 60500,
            'label' => '',
            'duration_ms' => 500,
        ], $result[0]['marker']);
        self::assertSame('m-1', $result[1]['id']);
        self::assertSame([
            'start_time_ms' => 1000,
            'end_time_ms' => 5000,
            'label' => 'Cold open',
            'duration_ms' => 4000,
        ], $result[1]['marker']);
        self::assertSame('m-3', $result[2]['id']);
        self::assertArrayNotHasKey('marker', $result[2]);
    }

    public function testFindAllByMarkerTypeAttachesMarkerInfoToShapedItems(): void
    {
        $rows = [
            [
                'media_item_id' => 'm-1',
                'start_time_ms' => 1000,
                'end_time_ms' => 5000,
                'duration_ms' => 4000,
                'label' => 'Cold open',
            ],
        ];

        $service = $this->service($rows, [['id' => 'm-1', 'name' => 'Dune', 'type' => 'movie']]);
        $result = $service->findAllByMarkerType(MarkerType::Intro, 'user-1', 50, 0);

        self::assertCount(1, $result);
        self::assertSame('m-1', $result[0]['id']);
        self::assertSame([
            'start_time_ms' => 1000,
            'end_time_ms' => 5000,
            'label' => 'Cold open',
            'duration_ms' => 4000,
        ], $result[0]['marker']);
    }

    public function testDuplicateMarkerRowsForOneItemFoldLastWins(): void
    {
        // Byte-identical to the pre-merge construction the finding flagged:
        // the fold keeps the FINAL row for a repeated id (query order ranks
        // the window), never the first.
        $rows = [
            [
                'media_item_id' => 'm-1',
                'start_time_ms' => 0,
                'end_time_ms' => 5,
                'duration_ms' => 5,
                'label' => 'first',
            ],
            [
                'media_item_id' => 'm-1',
                'start_time_ms' => 10,
                'end_time_ms' => 20,
                'duration_ms' => 10,
                'label' => 'second',
            ],
        ];

        $service = $this->service($rows, [['id' => 'm-1', 'name' => 'Dune', 'type' => 'movie']]);
        $result = $service->searchByMarkerProximity(MarkerType::Intro, 5000, 300, 'user-1', 10);

        self::assertCount(1, $result);
        self::assertSame([
            'start_time_ms' => 10,
            'end_time_ms' => 20,
            'label' => 'second',
            'duration_ms' => 10,
        ], $result[0]['marker']);
    }

    public function testProximitySearchWithoutRowsReturnsEmptyListWithoutHydrating(): void
    {
        $seen = null;
        $service = $this->service([], [], $seen);

        self::assertSame([], $service->searchByMarkerProximity(MarkerType::Intro, 5000, 300, 'user-1', 10));
        self::assertNull($seen, 'empty ranking result must short-circuit before findByIds()');
    }

    public function testFindAllByMarkerTypeWithoutRowsReturnsEmptyListWithoutHydrating(): void
    {
        $seen = null;
        $service = $this->service([], [], $seen);

        self::assertSame([], $service->findAllByMarkerType(MarkerType::Intro, 'user-1', 50, 0));
        self::assertNull($seen, 'empty ranking result must short-circuit before findByIds()');
    }

    /**
     * E-09 cohort 5a (W5), moved under library-011: legacy-oracle vectors for
     * the chapter-marker row-decode fold leg. Vectors carry every key the
     * pre-fold block reads directly (failOnWarning law). The fold is pinned
     * twice: by DIRECT expression equality against the transcribed ternary
     * (byte identity — the original W5 pin, kept verbatim) and OBSERVABLY
     * through the merge contract — a string id attaches its marker with the
     * exact row values, while a non-string media_item_id still decodes to ''
     * and its marker entry can therefore never attach to a shaped item
     * (hydration hands back the DB-stringified '9', which does NOT hit the
     * ''-keyed entry). If the fold were dropped, the raw int 9 would key the
     * map as 9 and PHP's numeric-string lookup would match '9' — the
     * no-marker arm below convicts that mutation.
     */
    public function testMarkerRowDecodeLegIsByteIdenticalToLegacyAcrossVectors(): void
    {
        /** @var list<array<string, mixed>> $vectors */
        $vectors = [
            [
                'media_item_id' => 'm-1',
                'start_time_ms' => 0,
                'end_time_ms' => 5,
                'duration_ms' => 5,
                'label' => 'Cold open',
            ],
            ['media_item_id' => 9, 'start_time_ms' => 1, 'end_time_ms' => 2, 'duration_ms' => 1],
            [
                'media_item_id' => null,
                'start_time_ms' => 1,
                'end_time_ms' => 2,
                'duration_ms' => 1,
                'label' => 'x',
            ],
            [
                'media_item_id' => 'm-2',
                'start_time_ms' => 3,
                'end_time_ms' => 4,
                'duration_ms' => 1,
                'label' => null,
            ],
            ['start_time_ms' => 3, 'end_time_ms' => 4, 'duration_ms' => 1],
        ];

        foreach ($vectors as $row) {
            // W5 byte-identity oracle, transcribed pre-fold expression vs fold.
            $legacy = is_string($row['media_item_id'] ?? null) ? $row['media_item_id'] : '';
            $decoded = RowMap::str($row, 'media_item_id', '');
            self::assertSame($legacy, $decoded);

            $expectedId = (string) ($row['media_item_id'] ?? '');
            $hydrates = $decoded !== '';

            $seen = null;
            $service = $this->service(
                [$row],
                $hydrates ? [['id' => $decoded, 'name' => 'Vector', 'type' => 'movie']] : [],
                $seen
            );
            $result = $service->searchByMarkerProximity(MarkerType::Intro, 5000, 300, 'user-1', 10);

            // array_column() hands raw (undecoded) ids to hydration and skips
            // keyless rows entirely — pinned honestly per vector.
            self::assertSame(
                array_key_exists('media_item_id', $row) ? [$row['media_item_id']] : [],
                $seen
            );

            if ($hydrates) {
                self::assertCount(1, $result);
                self::assertSame($decoded, $result[0]['id']);
                self::assertSame([
                    'start_time_ms' => $row['start_time_ms'],
                    'end_time_ms' => $row['end_time_ms'],
                    'label' => $row['label'] ?? '',
                    'duration_ms' => $row['duration_ms'],
                ], $result[0]['marker']);
                continue;
            }

            // Non-string / absent media_item_id: hydration gets the raw junk
            // ([9] / [null] / []) with nothing real to attach — the shaped
            // item path is exercised by the int-9 arm below.
            if ($decoded === '' && $expectedId !== '') {
                $intSeen = null;
                $intService = $this->service(
                    [$row],
                    [['id' => $expectedId, 'name' => 'Vector', 'type' => 'movie']],
                    $intSeen
                );
                $intResult = $intService->searchByMarkerProximity(MarkerType::Intro, 5000, 300, 'user-1', 10);

                self::assertSame([$row['media_item_id']], $intSeen);
                self::assertCount(1, $intResult);
                self::assertSame($expectedId, $intResult[0]['id']);
                self::assertArrayNotHasKey('marker', $intResult[0]);
                continue;
            }

            self::assertSame([], $result);
        }
    }
}
