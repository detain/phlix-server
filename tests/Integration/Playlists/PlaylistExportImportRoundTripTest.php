<?php

/**
 * Phlix media server component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Integration\Playlists;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Phlix\Auth\UserRepository;
use Phlix\Collections\CollectionItemRepository;
use Phlix\Collections\CollectionManager;
use Phlix\Collections\CollectionRepository;
use Phlix\Media\Library\ItemRepository;
use Phlix\Playlists\SmartPlaylistEngine;
use Phlix\Playlists\SmartPlaylistRepository;
use Phlix\Server\Http\Controllers\CollectionController;
use Phlix\Server\Http\Request;
use Workerman\MySQL\Connection;

/**
 * S-server-once-32b — the ' (+ Integration)' leg of the split card: the
 * playlist export/import endpoints (finding phlix-server-once-036) exercised
 * END-TO-END through the real handler → CollectionManager → real
 * CollectionRepository / CollectionItemRepository / ItemRepository storage
 * layer.
 *
 * Part 1 (S-server-once-32, carrier a441bfef) pinned the handler contract
 * with doubles (tests/Unit/Playlists/PlaylistExportImportTest.php). This file
 * closes the remaining acceptance half: nothing is asserted against a mocked
 * manager — every export READ goes through the persisted row set the import
 * WRITE actually stored, so the round-trip is proven at the storage boundary:
 *
 *  - a JSON export of a seeded playlist reads back exactly what the
 *    collections + collection_items + media_items rows say;
 *  - importing that payload writes a real collections row (actor-stamped
 *    created_by) and real collection_items rows via create + bulkAddFromSearch,
 *    and a RE-export of the minted id reads back precisely the imported
 *    membership in sort order — the true export → import → export loop;
 *  - an M3U payload (bare media_item_id URIs and URL-form URIs) lands the
 *    same rows through the same path;
 *  - unmatched candidates are skipped honestly: the created playlist exists
 *    with only the resolved membership in storage;
 *  - foreign and unknown ids replay the byte-identical 404 ownership oracle
 *    through the REAL repository read path (findById miss / actorSees refusal),
 *    not a mocked getCollectionWithItems;
 *  - legacy NULL-owner rows stay member-exportable through storage;
 *  - a rejected payload (invalid M3U) leaves storage completely untouched.
 *
 * Wiring convention follows tests/Integration/Collections/CollectionCrudTest:
 * a mock Workerman\MySQL\Connection whose query() dispatches to an in-memory
 * row store by SQL shape, with REAL repositories and the REAL manager on top.
 * No profile is ever bound into RequestContext, so ItemRepository's profile
 * tag filter is inert (and the profile legs are routed to empty rows as a
 * belt anyway).
 *
 * @package Phlix\Tests\Integration\Playlists
 */
final class PlaylistExportImportRoundTripTest extends TestCase
{
    private const ACTOR = 'user-1';
    private const ADMIN_ID = 'admin-1';
    private const FOREIGNER = 'someone-else';

    private const SOURCE_ID = 'c-src';
    private const LIBRARY = 'lib-1';

    private const ITEM_A = '11111111-1111-4111-8111-111111111111';
    private const ITEM_B = '22222222-2222-4222-8222-222222222222';
    private const ITEM_GONE = '33333333-3333-4333-8333-333333333333';

    /** @var array<string, array<string, mixed>> collections rows keyed by id */
    private array $collections = [];

    /** @var list<array{collection_id: string, media_item_id: string, sort_order: int, added_at: string}> */
    private array $memberships = [];

    /** @var array<string, array<string, mixed>> media_items rows keyed by id */
    private array $mediaItems = [];

    // -----------------------------------------------------------------
    //  storage fake — SQL-shape dispatch over the in-memory row sets
    // -----------------------------------------------------------------

    private function connection(): Connection
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql, array $params = []): array {
            return $this->dispatchQuery($sql, $params);
        });

        return $db;
    }

    /**
     * @param array<int, mixed> $params
     * @return array<int|string, mixed>
     */
    private function dispatchQuery(string $sql, array $params): array
    {
        if (str_contains($sql, 'INSERT INTO collections')) {
            $this->collections[(string) $params[0]] = [
                'id' => $params[0],
                'name' => $params[1],
                'library_id' => $params[2],
                'smart_playlist_id' => $params[3],
                'parent_id' => $params[4],
                'sort_order' => $params[5],
                'created_at' => $params[6],
                'updated_at' => $params[7],
                'created_by' => $params[8],
            ];

            return [];
        }

        if (str_contains($sql, 'INSERT INTO collection_items')) {
            // One (?, ?, ?, ?) tuple per item; the ODKU no-op arm means a
            // duplicate (collection_id, media_item_id) keeps its sealed row.
            foreach (array_chunk($params, 4) as $tuple) {
                $duplicate = false;
                foreach ($this->memberships as $row) {
                    if ($row['collection_id'] === $tuple[0] && $row['media_item_id'] === $tuple[1]) {
                        $duplicate = true;
                        break;
                    }
                }
                if (!$duplicate) {
                    $this->memberships[] = [
                        'collection_id' => (string) $tuple[0],
                        'media_item_id' => (string) $tuple[1],
                        'sort_order' => (int) $tuple[2],
                        'added_at' => (string) $tuple[3],
                    ];
                }
            }

            return [];
        }

        if (str_contains($sql, 'SELECT COUNT(*) as cnt FROM collection_items')) {
            $count = 0;
            foreach ($this->memberships as $row) {
                if ($row['collection_id'] === $params[0]) {
                    $count++;
                }
            }

            return [['cnt' => $count]];
        }

        if (str_contains($sql, 'SELECT MAX(sort_order) as max_order FROM collection_items')) {
            $max = null;
            foreach ($this->memberships as $row) {
                if ($row['collection_id'] === $params[0]) {
                    $max = $max === null ? $row['sort_order'] : max($max, $row['sort_order']);
                }
            }

            // InnoDB aggregates zero rows to NULL; the repository maps that to 0.
            return [['max_order' => $max]];
        }

        if (str_contains($sql, 'SELECT media_item_id FROM collection_items') && str_contains($sql, 'IN (')) {
            $wanted = array_slice($params, 1);
            $rows = [];
            foreach ($this->memberships as $row) {
                if ($row['collection_id'] === $params[0] && in_array($row['media_item_id'], $wanted, true)) {
                    $rows[] = ['media_item_id' => $row['media_item_id']];
                }
            }

            return $rows;
        }

        if (str_contains($sql, 'SELECT media_item_id FROM collection_items')) {
            $rows = [];
            foreach ($this->memberships as $row) {
                if ($row['collection_id'] === $params[0]) {
                    $rows[] = $row;
                }
            }
            usort($rows, static fn (array $a, array $b): int => [$a['sort_order'], $a['added_at']]
                <=> [$b['sort_order'], $b['added_at']]);
            $ids = array_map(static fn (array $row): array => ['media_item_id' => $row['media_item_id']], $rows);

            return count($params) >= 2 ? array_slice($ids, 0, (int) $params[1]) : $ids;
        }

        if (str_contains($sql, 'SELECT * FROM collections WHERE id = ?')) {
            $row = $this->collections[(string) $params[0]] ?? null;

            return $row === null ? [] : [$row];
        }

        if (str_contains($sql, 'SELECT * FROM media_items WHERE id IN')) {
            $rows = [];
            foreach ($params as $id) {
                $row = $this->mediaItems[(string) $id] ?? null;
                if ($row !== null) {
                    $rows[] = $row;
                }
            }

            return $rows;
        }

        if (str_contains($sql, 'FROM profile_tags')) {
            return [];
        }

        throw new RuntimeException('unrouted SQL in fake connection: ' . $sql);
    }

    // -----------------------------------------------------------------
    //  wiring — real controller over real manager over real repositories
    // -----------------------------------------------------------------

    private function controller(bool $adminIsForeign = false): CollectionController
    {
        $db = $this->connection();
        $repo = new CollectionRepository($db);
        $itemRepo = new CollectionItemRepository($db);
        $items = new ItemRepository($db);
        $manager = new CollectionManager(
            $repo,
            $itemRepo,
            new SmartPlaylistEngine($items),
            new SmartPlaylistRepository($db),
            $items,
            $db
        );

        $users = $this->createMock(UserRepository::class);
        $users->method('findAdminById')->willReturnCallback(
            static fn (string $id): ?array => $adminIsForeign && $id === self::ADMIN_ID
                ? ['id' => $id, 'is_admin' => 1, 'status' => 'active']
                : null
        );

        return new CollectionController($manager, $users, $items);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function request(array $body = [], ?string $actor = self::ACTOR): Request
    {
        $request = new Request();
        if ($actor !== null) {
            $request->userId = $actor;
        }
        $request->body = $body;

        return $request;
    }

    private function seedCollection(string $id, ?string $ownedBy, string $name = 'Road Trip'): void
    {
        $this->collections[$id] = [
            'id' => $id,
            'name' => $name,
            'library_id' => self::LIBRARY,
            'smart_playlist_id' => null,
            'parent_id' => null,
            'sort_order' => 0,
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
            'created_by' => $ownedBy,
        ];
    }

    private function seedMembership(string $collectionId, string $mediaItemId, int $sortOrder): void
    {
        $this->memberships[] = [
            'collection_id' => $collectionId,
            'media_item_id' => $mediaItemId,
            'sort_order' => $sortOrder,
            'added_at' => '2026-01-01 00:00:0' . $sortOrder,
        ];
    }

    private function seedMediaItem(string $id, string $name, ?int $seconds): void
    {
        $this->mediaItems[$id] = [
            'id' => $id,
            'library_id' => self::LIBRARY,
            'name' => $name,
            'type' => 'movie',
            'path' => '/media/' . $id,
            'metadata_json' => $seconds === null ? '{}' : json_encode(['duration_seconds' => $seconds]),
        ];
    }

    /**
     * A two-item source playlist over two media rows (B carries no duration).
     */
    private function seedSourcePlaylist(): void
    {
        $this->seedCollection(self::SOURCE_ID, self::ACTOR);
        $this->seedMediaItem(self::ITEM_A, 'First Leg', 61);
        $this->seedMediaItem(self::ITEM_B, 'Second Leg', null);
        $this->seedMembership(self::SOURCE_ID, self::ITEM_A, 1);
        $this->seedMembership(self::SOURCE_ID, self::ITEM_B, 2);
    }

    /**
     * @return array{collection: array<string, mixed>, imported_count: int, skipped_count: int}
     */
    private function decode201(string $body): array
    {
        $decoded = json_decode($body, true);
        self::assertIsArray($decoded);
        self::assertIsArray($decoded['collection'] ?? null);

        return $decoded;
    }

    // -----------------------------------------------------------------
    //  export reads persisted state through the real repositories
    // -----------------------------------------------------------------

    public function testExportJsonReadsThePersistedRowSet(): void
    {
        $this->seedSourcePlaylist();
        $controller = $this->controller();

        $response = $controller->export($this->request(), ['id' => self::SOURCE_ID]);

        self::assertSame(200, $response->statusCode);
        $body = json_decode((string) $response->body, true);
        self::assertSame(self::SOURCE_ID, $body['playlist']['id']);
        self::assertSame('Road Trip', $body['playlist']['name']);
        self::assertSame(self::LIBRARY, $body['playlist']['library_id']);
        self::assertSame(2, $body['playlist']['total']);
        self::assertFalse($body['playlist']['truncated']);
        self::assertSame([
            ['media_item_id' => self::ITEM_A, 'name' => 'First Leg', 'duration_seconds' => 61],
            ['media_item_id' => self::ITEM_B, 'name' => 'Second Leg', 'duration_seconds' => 0],
        ], $body['items'], 'membership arrives in stored sort_order with hydrated names/durations');
    }

    public function testExportM3uIsLineParsableAndRoundTripsBackThroughImport(): void
    {
        $this->seedSourcePlaylist();
        $controller = $this->controller();

        $response = $controller->export($this->request(['format' => 'm3u']), ['id' => self::SOURCE_ID]);
        self::assertSame(200, $response->statusCode);

        $lines = array_values(array_filter(
            preg_split('/\r\n|\r|\n/', (string) $response->body) ?: [],
            static fn (string $line): bool => trim($line) !== ''
        ));
        self::assertSame('#EXTM3U', $lines[0]);
        self::assertSame(self::ITEM_A, $lines[3], 'the URI line of record one is the bare media id');
        self::assertSame(self::ITEM_B, $lines[5]);

        // Feed the rendered text straight back in as a NEW playlist — the
        // handler's candidate parser and the storage layer share the round trip.
        $imported = $controller->import($this->request([
            'name' => 'Round Tripped',
            'library_id' => self::LIBRARY,
            'format' => 'm3u',
            'data' => (string) $response->body,
        ]), []);
        self::assertSame(201, $imported->statusCode);
        $payload = $this->decode201((string) $imported->body);
        self::assertSame(2, $payload['imported_count']);
        self::assertSame(0, $payload['skipped_count']);

        $reexport = $controller->export($this->request(), ['id' => $payload['collection']['id']]);
        self::assertSame(200, $reexport->statusCode);
        $again = json_decode((string) $reexport->body, true);
        self::assertSame([self::ITEM_A, self::ITEM_B], array_column($again['items'], 'media_item_id'));
    }

    // -----------------------------------------------------------------
    //  import writes real rows: collection identity, actor stamp, membership
    // -----------------------------------------------------------------

    public function testImportOfJsonExportWritesRealRowsAndReexportsThem(): void
    {
        $this->seedSourcePlaylist();
        $controller = $this->controller();

        $export = $controller->export($this->request(), ['id' => self::SOURCE_ID]);
        self::assertSame(200, $export->statusCode);
        $payload = json_decode((string) $export->body, true);

        $imported = $controller->import($this->request([
            'name' => '  Copied Road Trip  ',
            'library_id' => self::LIBRARY,
            'format' => 'json',
            'data' => $payload,
        ]), []);

        self::assertSame(201, $imported->statusCode);
        $created = $this->decode201((string) $imported->body);
        self::assertSame(2, $created['imported_count']);
        self::assertSame(0, $created['skipped_count']);
        $newId = $created['collection']['id'];
        self::assertIsString($newId);
        self::assertSame('Copied Road Trip', $created['collection']['name'], 'the name trims exactly like create()');

        // The write landed as a real collections row with the actor stamped.
        $stored = $this->collections[$newId] ?? null;
        self::assertIsArray($stored, 'import must persist through CollectionRepository::insert');
        self::assertSame(self::ACTOR, $stored['created_by']);
        self::assertNull($stored['smart_playlist_id']);
        self::assertNull($stored['parent_id']);
        self::assertSame(0, (int) $stored['sort_order']);

        // ...and the membership landed through bulkAddFromSearch in order.
        $mine = array_values(array_filter(
            $this->memberships,
            static fn (array $row): bool => $row['collection_id'] === $newId
        ));
        self::assertSame(
            [self::ITEM_A, self::ITEM_B],
            array_column($mine, 'media_item_id'),
            'imported membership preserves payload order'
        );
        self::assertSame([1, 2], array_column($mine, 'sort_order'), 'fresh playlist numbering starts after max(0)+1');

        // Re-export reads back exactly what import wrote — the true loop.
        $again = $controller->export($this->request(), ['id' => $newId]);
        self::assertSame(200, $again->statusCode);
        $roundTrip = json_decode((string) $again->body, true);
        self::assertSame($payload['items'], $roundTrip['items']);
    }

    public function testImportOfM3uWithUrlFormsNormalizesToStoredIds(): void
    {
        $this->seedMediaItem(self::ITEM_A, 'First Leg', 61);
        $this->seedMediaItem(self::ITEM_B, 'Second Leg', 120);
        $controller = $this->controller();

        $m3u = "#EXTM3U\n#PLAYLIST:Mine\n#EXTINF:61,First Leg\n" . self::ITEM_A . "\n"
            . "#EXTINF:120,Second Leg\nhttp://host/files/" . self::ITEM_B . "/download?token=x\n";

        $imported = $controller->import($this->request([
            'name' => 'From Urls',
            'library_id' => self::LIBRARY,
            'format' => 'm3u',
            'data' => $m3u,
        ]), []);

        self::assertSame(201, $imported->statusCode);
        $created = $this->decode201((string) $imported->body);
        self::assertSame(2, $created['imported_count']);
        self::assertSame(0, $created['skipped_count']);

        $mine = array_values(array_filter(
            $this->memberships,
            static fn (array $row): bool => $row['collection_id'] === $created['collection']['id']
        ));
        self::assertSame([self::ITEM_A, self::ITEM_B], array_column($mine, 'media_item_id'));
    }

    public function testUnmatchedCandidatesAreSkippedAndNeverPolluteMembership(): void
    {
        $this->seedMediaItem(self::ITEM_A, 'First Leg', 61);
        $controller = $this->controller();

        $imported = $controller->import($this->request([
            'name' => 'Half Real',
            'library_id' => self::LIBRARY,
            'format' => 'json',
            'data' => ['items' => [
                ['media_item_id' => self::ITEM_A],
                ['media_item_id' => self::ITEM_GONE],
            ]],
        ]), []);

        self::assertSame(201, $imported->statusCode);
        $created = $this->decode201((string) $imported->body);
        self::assertSame(1, $created['imported_count']);
        self::assertSame(1, $created['skipped_count']);

        $mine = array_values(array_filter(
            $this->memberships,
            static fn (array $row): bool => $row['collection_id'] === $created['collection']['id']
        ));
        self::assertSame([self::ITEM_A], array_column($mine, 'media_item_id'));
        self::assertArrayNotHasKey(self::ITEM_GONE, $this->mediaItems);

        // The created-but-empty-of-unmatched playlist still reads honestly.
        $again = $controller->export($this->request(), ['id' => $created['collection']['id']]);
        $body = json_decode((string) $again->body, true);
        self::assertSame(1, $body['playlist']['total']);
        self::assertSame([self::ITEM_A], array_column($body['items'], 'media_item_id'));
    }

    // -----------------------------------------------------------------
    //  ownership oracle through the real read path
    // -----------------------------------------------------------------

    public function testForeignPlaylistReplaysTheByteIdenticalFourOhFourThroughStorage(): void
    {
        $this->seedCollection(self::SOURCE_ID, self::FOREIGNER);
        $this->seedMediaItem(self::ITEM_A, 'First Leg', 61);
        $this->seedMembership(self::SOURCE_ID, self::ITEM_A, 1);
        $controller = $this->controller();

        $response = $controller->export($this->request(), ['id' => self::SOURCE_ID]);

        self::assertSame(404, $response->statusCode);
        self::assertSame(
            '{"error":"Collection not found"}',
            (string) json_encode(json_decode((string) $response->body, true)),
            'the foreign-miss envelope must stay byte-identical through the real repos (no 403 oracle)'
        );
    }

    public function testUnknownPlaylistReplaysTheSameFourOhFour(): void
    {
        $controller = $this->controller();

        $response = $controller->export($this->request(), ['id' => 'never-seeded']);

        self::assertSame(404, $response->statusCode);
        self::assertSame('Collection not found', json_decode((string) $response->body, true)['error'] ?? null);
    }

    public function testLegacyNullOwnerPlaylistIsMemberExportableThroughStorage(): void
    {
        $this->seedCollection(self::SOURCE_ID, null);
        $this->seedMediaItem(self::ITEM_A, 'First Leg', 61);
        $this->seedMembership(self::SOURCE_ID, self::ITEM_A, 1);
        $controller = $this->controller();

        $response = $controller->export($this->request(), ['id' => self::SOURCE_ID]);

        self::assertSame(200, $response->statusCode);
        $body = json_decode((string) $response->body, true);
        self::assertSame([self::ITEM_A], array_column($body['items'], 'media_item_id'));
    }

    public function testAdminExportsForeignPlaylistThroughStorage(): void
    {
        $this->seedCollection(self::SOURCE_ID, self::FOREIGNER);
        $this->seedMediaItem(self::ITEM_A, 'First Leg', 61);
        $this->seedMediaItem(self::ITEM_B, 'Second Leg', null);
        $this->seedMembership(self::SOURCE_ID, self::ITEM_A, 1);
        $this->seedMembership(self::SOURCE_ID, self::ITEM_B, 2);
        $controller = $this->controller(adminIsForeign: true);

        $response = $controller->export($this->request(actor: self::ADMIN_ID), ['id' => self::SOURCE_ID]);

        self::assertSame(200, $response->statusCode);
        $body = json_decode((string) $response->body, true);
        self::assertSame(self::SOURCE_ID, $body['playlist']['id']);
        self::assertSame('Road Trip', $body['playlist']['name']);
        self::assertSame(2, $body['playlist']['total']);
        self::assertSame([
            ['media_item_id' => self::ITEM_A, 'name' => 'First Leg', 'duration_seconds' => 61],
            ['media_item_id' => self::ITEM_B, 'name' => 'Second Leg', 'duration_seconds' => 0],
        ], $body['items'], 'the positive admin leg must read the foreign membership through the real repos');

        $member = $controller->export($this->request(), ['id' => self::SOURCE_ID]);
        self::assertSame(404, $member->statusCode, 'admin admission must not un-gate the member leg');
    }

    // -----------------------------------------------------------------
    //  refusal leaves storage untouched
    // -----------------------------------------------------------------

    public function testInvalidM3uPayloadIsRejectedBeforeAnyWrite(): void
    {
        $this->seedMediaItem(self::ITEM_A, 'First Leg', 61);
        $controller = $this->controller();

        $response = $controller->import($this->request([
            'name' => 'Nope',
            'library_id' => self::LIBRARY,
            'format' => 'm3u',
            'data' => "First Leg\n" . self::ITEM_A . "\n",
        ]), []);

        self::assertSame(400, $response->statusCode);
        self::assertSame(
            'Not a valid M3U playlist (missing #EXTM3U header)',
            json_decode((string) $response->body, true)['error'] ?? null
        );
        self::assertSame([], $this->collections, 'a refused import must not create a collection row');
        self::assertSame([], $this->memberships, 'a refused import must not touch membership');
    }
}
