<?php

/**
 * Phlix media server component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Playlists;

use Phlix\Auth\UserRepository;
use Phlix\Collections\Collection;
use Phlix\Collections\CollectionManager;
use Phlix\Collections\CollectionWithItems;
use Phlix\Media\Library\ItemRepository;
use Phlix\Server\Http\Controllers\CollectionController;
use Phlix\Server\Http\Request;
use PHPUnit\Framework\TestCase;

/**
 * S-server-once-32 — playlist export/import (M3U + JSON) on the collections
 * surface (finding phlix-server-once-036).
 *
 * Pins the acceptance contract:
 *  - POST /api/v1/playlists/{id}/export answers JSON round-trip payloads and
 *    valid M3U (the #EXTM3U header is PARSED here, not just string-matched:
 *    the body is line-split and the first non-empty line asserted equal);
 *  - POST /api/v1/playlists/import accepts both formats, creates an
 *    actor-owned playlist, resolves candidates against media_items, and
 *    reports unmatched entries honestly via skipped_count;
 *  - foreign/unknown playlists replay the byte-identical 404
 *    {error:'Collection not found'} ownership oracle;
 *  - the owner/legacy fast paths never touch the users table (laziness law,
 *    mirrors CollectionsOwnerGateTest);
 *  - an unwired ItemRepository fails closed (imported 0, everything skipped).
 *
 * Export reads via manager->getCollectionWithItems (the show() read path);
 * import writes via manager->create + bulkAddFromSearch. All doubles.
 *
 * @package Phlix\Tests\Unit\Playlists
 */
final class PlaylistExportImportTest extends TestCase
{
    private const ACTOR = 'user-1';
    private const ADMIN_ID = 'admin-1';

    private const ITEM_A = '11111111-1111-4111-8111-111111111111';
    private const ITEM_B = '22222222-2222-4222-8222-222222222222';
    private const ITEM_GONE = '33333333-3333-4333-8333-333333333333';

    private function makeCollection(?string $ownedBy = self::ACTOR, string $name = 'Road Trip'): Collection
    {
        return new Collection(
            id: 'c-1',
            name: $name,
            libraryId: 'lib-1',
            smartPlaylistId: null,
            parentId: null,
            sortOrder: 0,
            createdAt: new \DateTimeImmutable('2026-01-01'),
            updatedAt: new \DateTimeImmutable('2026-01-01'),
            createdBy: $ownedBy,
        );
    }

    /**
     * @param array<int, array<string, mixed>> $items
     */
    private function withItems(
        ?string $ownedBy = self::ACTOR,
        array $items = [],
        bool $truncated = false,
        int $total = 2
    ): ?CollectionWithItems {
        if ($ownedBy === 'missing') {
            return null;
        }

        return new CollectionWithItems($this->makeCollection($ownedBy), $items, $total, $truncated);
    }

    /**
     * A hydrated media_items row shaped like ItemRepository::findByIds output.
     */
    private function itemRow(string $id, string $name, ?int $seconds): array
    {
        return [
            'id' => $id,
            'library_id' => 'lib-1',
            'name' => $name,
            'type' => 'video',
            'path' => '/media/' . $id,
            'metadata' => $seconds === null ? [] : ['duration_seconds' => $seconds],
        ];
    }

    private function request(?array $body = null, ?string $actor = self::ACTOR): Request
    {
        $request = new Request();
        if ($actor !== null) {
            $request->userId = $actor;
        }
        if ($body !== null) {
            $request->body = $body;
        }

        return $request;
    }

    private function neverAdminUsers(): UserRepository
    {
        $users = $this->createMock(UserRepository::class);
        $users->expects(self::never())->method('findAdminById');

        return $users;
    }

    private function adminUsers(bool $activeAdmin): UserRepository
    {
        $users = $this->createMock(UserRepository::class);
        $users->method('findAdminById')->willReturnCallback(
            static fn (string $id): ?array => $activeAdmin && $id === self::ADMIN_ID
                ? ['id' => $id, 'is_admin' => 1, 'status' => 'active']
                : null
        );

        return $users;
    }

    // -----------------------------------------------------------------
    //  export — auth + ownership oracle
    // -----------------------------------------------------------------

    public function testExportRejectsAnonymousWithTheAuthEnvelope(): void
    {
        $manager = $this->createMock(CollectionManager::class);
        $manager->expects(self::never())->method('getCollectionWithItems');
        $controller = new CollectionController($manager, $this->neverAdminUsers());

        $response = $controller->export($this->request([], null), ['id' => 'c-1']);

        self::assertSame(401, $response->statusCode);
        $body = json_decode($response->body, true);
        self::assertSame('auth.required', $body['code'] ?? null);
    }

    public function testExportOfForeignPlaylistIsTheByteIdenticalNotFoundFourOhFour(): void
    {
        $manager = $this->createMock(CollectionManager::class);
        $manager->method('getCollectionWithItems')
            ->willReturn($this->withItems('someone-else'));
        $controller = new CollectionController($manager, $this->adminUsers(false));

        $response = $controller->export($this->request(), ['id' => 'c-1']);

        self::assertSame(404, $response->statusCode);
        self::assertSame(
            '{"error":"Collection not found"}',
            (string)json_encode(json_decode($response->body, true)),
            'the foreign-miss envelope must stay byte-identical to every other miss (no 403 oracle)'
        );
    }

    public function testExportOfUnknownPlaylistIsTheSameFourOhFour(): void
    {
        $manager = $this->createMock(CollectionManager::class);
        $manager->method('getCollectionWithItems')->willReturn(null);
        $controller = new CollectionController($manager, $this->neverAdminUsers());

        $response = $controller->export($this->request(), ['id' => 'c-404']);

        self::assertSame(404, $response->statusCode);
        self::assertSame('Collection not found', json_decode($response->body, true)['error'] ?? null);
    }

    public function testExportRequiresTheIdPathParameter(): void
    {
        $manager = $this->createMock(CollectionManager::class);
        $controller = new CollectionController($manager, $this->neverAdminUsers());

        $response = $controller->export($this->request(), []);

        self::assertSame(400, $response->statusCode);
        self::assertSame('ID is required', json_decode($response->body, true)['error'] ?? null);
    }

    public function testOwnerExportNeverTouchesTheUsersTable(): void
    {
        $manager = $this->createMock(CollectionManager::class);
        $manager->method('getCollectionWithItems')->willReturn($this->withItems());
        $controller = new CollectionController($manager, $this->neverAdminUsers());

        $response = $controller->export($this->request(), ['id' => 'c-1']);

        self::assertSame(200, $response->statusCode);
    }

    public function testLegacyNullOwnerExportNeverTouchesTheUsersTable(): void
    {
        $manager = $this->createMock(CollectionManager::class);
        $manager->method('getCollectionWithItems')->willReturn($this->withItems(null));
        $controller = new CollectionController($manager, $this->neverAdminUsers());

        $response = $controller->export($this->request(), ['id' => 'c-1']);

        self::assertSame(200, $response->statusCode);
    }

    public function testActiveAdminExportsForeignPlaylist(): void
    {
        $manager = $this->createMock(CollectionManager::class);
        $manager->method('getCollectionWithItems')->willReturn($this->withItems('someone-else'));
        $controller = new CollectionController($manager, $this->adminUsers(true));

        $response = $controller->export($this->request(actor: self::ADMIN_ID), ['id' => 'c-1']);

        self::assertSame(200, $response->statusCode);
    }

    // -----------------------------------------------------------------
    //  export — JSON shape
    // -----------------------------------------------------------------

    public function testExportJsonIsTheDefaultAndCarriesPlaylistAndItems(): void
    {
        $manager = $this->createMock(CollectionManager::class);
        $manager->method('getCollectionWithItems')->willReturn($this->withItems(items: [
            $this->itemRow(self::ITEM_A, 'First Leg', 61),
            $this->itemRow(self::ITEM_B, 'Second Leg', null),
        ]));
        $controller = new CollectionController($manager, $this->neverAdminUsers());

        $response = $controller->export($this->request(), ['id' => 'c-1']);

        self::assertSame(200, $response->statusCode);
        self::assertSame('application/json', explode(';', (string)($response->headers['Content-Type'] ?? ''))[0]);
        $body = json_decode($response->body, true);
        self::assertSame(['id', 'name', 'library_id', 'total', 'truncated'], array_keys($body['playlist']));
        self::assertSame('c-1', $body['playlist']['id']);
        self::assertSame('Road Trip', $body['playlist']['name']);
        self::assertSame('lib-1', $body['playlist']['library_id']);
        self::assertSame(2, $body['playlist']['total']);
        self::assertFalse($body['playlist']['truncated']);
        self::assertSame([
            ['media_item_id' => self::ITEM_A, 'name' => 'First Leg', 'duration_seconds' => 61],
            ['media_item_id' => self::ITEM_B, 'name' => 'Second Leg', 'duration_seconds' => 0],
        ], $body['items']);
    }

    public function testExportRejectsUnknownFormat(): void
    {
        $manager = $this->createMock(CollectionManager::class);
        $manager->expects(self::never())->method('getCollectionWithItems');
        $controller = new CollectionController($manager, $this->neverAdminUsers());

        $response = $controller->export($this->request(['format' => 'pls']), ['id' => 'c-1']);

        self::assertSame(400, $response->statusCode);
        self::assertSame("format must be 'json' or 'm3u'", json_decode($response->body, true)['error'] ?? null);
    }

    // -----------------------------------------------------------------
    //  export — M3U shape (the acceptance line: '#EXTM3U header parsed by test')
    // -----------------------------------------------------------------

    public function testExportM3uHeaderIsParsedAndRecordsCarryBareIds(): void
    {
        $manager = $this->createMock(CollectionManager::class);
        $manager->method('getCollectionWithItems')->willReturn($this->withItems(items: [
            $this->itemRow(self::ITEM_A, "Line\r\nBreaker", 61),
            $this->itemRow(self::ITEM_B, 'Second Leg', 0),
        ]));
        $controller = new CollectionController($manager, $this->neverAdminUsers());

        $response = $controller->export($this->request(['format' => 'm3u']), ['id' => 'c-1']);

        self::assertSame(200, $response->statusCode);
        self::assertSame('audio/x-mpegurl; charset=utf-8', $response->headers['Content-Type'] ?? null);
        self::assertSame(
            'attachment; filename="Road-Trip.m3u"',
            $response->headers['Content-Disposition'] ?? null
        );

        $lines = array_values(array_filter(
            preg_split('/\r\n|\r|\n/', (string)$response->body) ?: [],
            static fn (string $line): bool => trim($line) !== ''
        ));
        self::assertSame('#EXTM3U', $lines[0], 'the M3U contract starts at the header line');
        self::assertSame('#PLAYLIST:Road Trip', $lines[1]);
        self::assertSame('#EXTINF:61,Line Breaker', $lines[2], 'CRLF in names must not forge records');
        self::assertSame(self::ITEM_A, $lines[3]);
        self::assertSame('#EXTINF:0,Second Leg', $lines[4]);
        self::assertSame(self::ITEM_B, $lines[5]);
        self::assertCount(6, $lines, 'no #PHLIX-TRUNCATED comment on a full export');
    }

    public function testTruncatedM3uExportDisclosesTheCap(): void
    {
        $manager = $this->createMock(CollectionManager::class);
        $manager->method('getCollectionWithItems')->willReturn(
            $this->withItems(items: [$this->itemRow(self::ITEM_A, 'First Leg', 1)], truncated: true, total: 5_000)
        );
        $controller = new CollectionController($manager, $this->neverAdminUsers());

        $response = $controller->export($this->request(['format' => 'm3u']), ['id' => 'c-1']);

        self::assertStringContainsString('#PHLIX-TRUNCATED:1 of 5000', (string)$response->body);
    }

    // -----------------------------------------------------------------
    //  import — validation arms
    // -----------------------------------------------------------------

    public function testImportRejectsAnonymous(): void
    {
        $manager = $this->createMock(CollectionManager::class);
        $manager->expects(self::never())->method('create');
        $controller = new CollectionController($manager, $this->neverAdminUsers());

        $response = $controller->import($this->request([], null), []);

        self::assertSame(401, $response->statusCode);
        self::assertSame('auth.required', json_decode($response->body, true)['code'] ?? null);
    }

    public function testImportRequiresNameAndLibraryId(): void
    {
        $manager = $this->createMock(CollectionManager::class);
        $controller = new CollectionController($manager, $this->neverAdminUsers());

        $noName = $controller->import($this->request(['library_id' => 'lib-1', 'data' => []]), []);
        self::assertSame(400, $noName->statusCode);
        self::assertSame('Name is required', json_decode($noName->body, true)['error'] ?? null);

        $noLibrary = $controller->import($this->request(['name' => 'X', 'data' => []]), []);
        self::assertSame(400, $noLibrary->statusCode);
        self::assertSame('Library ID is required', json_decode($noLibrary->body, true)['error'] ?? null);
    }

    public function testImportRequiresData(): void
    {
        $manager = $this->createMock(CollectionManager::class);
        $controller = new CollectionController($manager, $this->neverAdminUsers());

        $response = $controller->import($this->request(['name' => 'X', 'library_id' => 'lib-1']), []);

        self::assertSame(400, $response->statusCode);
        self::assertStringContainsString('data is required', (string)json_decode($response->body, true)['error']);
    }

    public function testImportRejectsMalformedJsonAndForeignFormat(): void
    {
        $manager = $this->createMock(CollectionManager::class);
        $controller = new CollectionController($manager, $this->neverAdminUsers());

        $badJson = $controller->import($this->request([
            'name' => 'X', 'library_id' => 'lib-1', 'data' => '{not json',
        ]), []);
        self::assertSame(400, $badJson->statusCode);
        self::assertSame('data is not valid JSON', json_decode($badJson->body, true)['error'] ?? null);

        $badFormat = $controller->import($this->request([
            'name' => 'X', 'library_id' => 'lib-1', 'format' => 'm3u8', 'data' => '#EXTM3U',
        ]), []);
        self::assertSame(400, $badFormat->statusCode);
    }

    public function testImportM3uWithoutExtm3uHeaderIsRefused(): void
    {
        $manager = $this->createMock(CollectionManager::class);
        $controller = new CollectionController($manager, $this->neverAdminUsers());

        $response = $controller->import($this->request([
            'name' => 'X', 'library_id' => 'lib-1', 'format' => 'm3u',
            'data' => "#EXTINF:61,Fake\n" . self::ITEM_A . "\n",
        ]), []);

        self::assertSame(400, $response->statusCode);
        self::assertStringContainsString('missing #EXTM3U header', (string)json_decode($response->body, true)['error']);
    }

    // -----------------------------------------------------------------
    //  import — success arms (JSON round-trip, M3U URLs, counts)
    // -----------------------------------------------------------------

    public function testImportJsonRoundTripsTheExportPayload(): void
    {
        $items = $this->createMock(ItemRepository::class);
        $items->method('findByIds')->willReturn([
            $this->itemRow(self::ITEM_A, 'First Leg', 61),
            $this->itemRow(self::ITEM_B, 'Second Leg', 0),
        ]);

        $manager = $this->createMock(CollectionManager::class);
        $manager->expects(self::once())->method('create');
        $manager->expects(self::once())->method('bulkAddFromSearch')->with(
            self::isType('string'),
            [self::ITEM_A, self::ITEM_B]
        );

        $controller = new CollectionController($manager, $this->neverAdminUsers(), $items);

        $payload = [
            'playlist' => [
                'id' => 'c-1', 'name' => 'Road Trip', 'library_id' => 'lib-1',
                'total' => 2, 'truncated' => false,
            ],
            'items' => [
                ['media_item_id' => self::ITEM_A, 'name' => 'First Leg', 'duration_seconds' => 61],
                ['media_item_id' => self::ITEM_B, 'name' => 'Second Leg', 'duration_seconds' => 0],
            ],
        ];

        $response = $controller->import($this->request([
            'name' => 'Imported Trip', 'library_id' => 'lib-1', 'data' => $payload,
        ]), []);

        self::assertSame(201, $response->statusCode);
        $body = json_decode($response->body, true);
        self::assertSame(2, $body['imported_count']);
        self::assertSame(0, $body['skipped_count']);
        self::assertSame('Imported Trip', $body['collection']['name']);
        self::assertSame(self::ACTOR, $body['collection']['created_by'], 'imported playlists are actor-owned');
    }

    public function testImportM3uResolvesUrlFormEntriesViaLastSegment(): void
    {
        $items = $this->createMock(ItemRepository::class);
        $items->method('findByIds')->willReturn([$this->itemRow(self::ITEM_A, 'First Leg', 61)]);

        $manager = $this->createMock(CollectionManager::class);
        $manager->expects(self::once())->method('bulkAddFromSearch')->with(
            self::isType('string'),
            [self::ITEM_A]
        );

        $controller = new CollectionController($manager, $this->neverAdminUsers(), $items);

        $m3u = "#EXTM3U\n#PLAYLIST:Road Trip\n#EXTINF:61,First Leg\n"
            . 'https://example.test/api/v1/media/' . self::ITEM_A . "/stream?token=abc\n";

        $response = $controller->import($this->request([
            'name' => 'From M3U', 'library_id' => 'lib-1', 'format' => 'm3u', 'data' => $m3u,
        ]), []);

        self::assertSame(201, $response->statusCode);
        $body = json_decode($response->body, true);
        self::assertSame(1, $body['imported_count']);
        self::assertSame(0, $body['skipped_count']);
    }

    public function testImportM3uResolvesBareIdsEmittedByExport(): void
    {
        $items = $this->createMock(ItemRepository::class);
        $items->method('findByIds')->willReturn([
            $this->itemRow(self::ITEM_A, 'First Leg', 61),
        ]);

        $manager = $this->createMock(CollectionManager::class);
        $manager->expects(self::once())->method('bulkAddFromSearch')->with(
            self::isType('string'),
            [self::ITEM_A]
        );

        $controller = new CollectionController($manager, $this->neverAdminUsers(), $items);

        $response = $controller->import($this->request([
            'name' => 'Bare Ids', 'library_id' => 'lib-1', 'format' => 'm3u',
            'data' => "#EXTM3U\n#EXTINF:61,First Leg\n" . self::ITEM_A . "\n",
        ]), []);

        self::assertSame(201, $response->statusCode);
        $body = json_decode($response->body, true);
        self::assertSame(1, $body['imported_count']);
        self::assertSame(0, $body['skipped_count']);
    }

    public function testImportCountsUnknownCandidatesAsSkippedAndCreatesNothingUnmatched(): void
    {
        $items = $this->createMock(ItemRepository::class);
        $items->method('findByIds')->willReturn([$this->itemRow(self::ITEM_A, 'First Leg', 61)]);

        $manager = $this->createMock(CollectionManager::class);
        $manager->expects(self::once())->method('bulkAddFromSearch')->with(
            self::isType('string'),
            [self::ITEM_A]
        );

        $controller = new CollectionController($manager, $this->neverAdminUsers(), $items);

        $response = $controller->import($this->request([
            'name' => 'Mixed', 'library_id' => 'lib-1',
            'data' => ['items' => [self::ITEM_A, self::ITEM_GONE]],
        ]), []);

        self::assertSame(201, $response->statusCode);
        $body = json_decode($response->body, true);
        self::assertSame(1, $body['imported_count']);
        self::assertSame(1, $body['skipped_count']);
    }

    public function testImportWithoutItemRepositoryFailsClosed(): void
    {
        $manager = $this->createMock(CollectionManager::class);
        $manager->expects(self::once())->method('create');
        $manager->expects(self::never())->method('bulkAddFromSearch');

        $controller = new CollectionController($manager, $this->neverAdminUsers(), null);

        $response = $controller->import($this->request([
            'name' => 'Blind', 'library_id' => 'lib-1',
            'data' => ['items' => [self::ITEM_A, self::ITEM_B]],
        ]), []);

        self::assertSame(201, $response->statusCode);
        $body = json_decode($response->body, true);
        self::assertSame(0, $body['imported_count']);
        self::assertSame(2, $body['skipped_count'], 'unwired lookups import nothing on faith');
    }

    public function testImportOwnerPathNeverTouchesTheUsersTable(): void
    {
        $items = $this->createMock(ItemRepository::class);
        $items->method('findByIds')->willReturn([$this->itemRow(self::ITEM_A, 'First Leg', 61)]);
        $manager = $this->createMock(CollectionManager::class);

        $controller = new CollectionController($manager, $this->neverAdminUsers(), $items);

        $response = $controller->import($this->request([
            'name' => 'Lazy', 'library_id' => 'lib-1', 'data' => ['items' => [self::ITEM_A]],
        ]), []);

        self::assertSame(201, $response->statusCode);
    }

    public function testImportWithEmptyCandidatesCreatesPlaylistWithoutAddCall(): void
    {
        $items = $this->createMock(ItemRepository::class);
        $items->expects(self::never())->method('findByIds');

        $manager = $this->createMock(CollectionManager::class);
        $manager->expects(self::once())->method('create');
        $manager->expects(self::never())->method('bulkAddFromSearch');

        $controller = new CollectionController($manager, $this->neverAdminUsers(), $items);

        $response = $controller->import($this->request([
            'name' => 'Empty', 'library_id' => 'lib-1', 'data' => ['items' => []],
        ]), []);

        self::assertSame(201, $response->statusCode);
        $body = json_decode($response->body, true);
        self::assertSame(0, $body['imported_count']);
        self::assertSame(0, $body['skipped_count']);
    }

    // -----------------------------------------------------------------
    //  full round-trip: export(M3U) -> import(M3U) at handler level
    // -----------------------------------------------------------------

    public function testM3uRoundTripsThroughImport(): void
    {
        $manager = $this->createMock(CollectionManager::class);
        $manager->method('getCollectionWithItems')->willReturn($this->withItems(items: [
            $this->itemRow(self::ITEM_A, 'First Leg', 61),
            $this->itemRow(self::ITEM_B, 'Second Leg', 0),
        ]));
        $controller = new CollectionController($manager, $this->neverAdminUsers());

        $exported = $controller->export($this->request(['format' => 'm3u']), ['id' => 'c-1']);
        self::assertSame(200, $exported->statusCode);

        $items = $this->createMock(ItemRepository::class);
        $items->method('findByIds')->willReturn([
            $this->itemRow(self::ITEM_A, 'First Leg', 61),
            $this->itemRow(self::ITEM_B, 'Second Leg', 0),
        ]);

        $importManager = $this->createMock(CollectionManager::class);
        $importManager->expects(self::once())->method('create');
        $importManager->expects(self::once())->method('bulkAddFromSearch')->with(
            self::isType('string'),
            [self::ITEM_A, self::ITEM_B]
        );

        $importer = new CollectionController($importManager, $this->neverAdminUsers(), $items);
        $imported = $importer->import($this->request([
            'name' => 'Round Tripped', 'library_id' => 'lib-1', 'format' => 'm3u', 'data' => (string)$exported->body,
        ]), []);

        self::assertSame(201, $imported->statusCode);
        $body = json_decode($imported->body, true);
        self::assertSame(2, $body['imported_count']);
        self::assertSame(0, $body['skipped_count']);
    }
}
