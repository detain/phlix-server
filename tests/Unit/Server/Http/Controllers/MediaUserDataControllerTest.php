<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Http\Controllers;

use Phlix\Media\Library\ItemRepository;
use Phlix\Media\UserItemDataRepository;
use Phlix\Server\Http\Controllers\MediaUserDataController;
use Phlix\Server\Http\Request;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Unit tests for {@see MediaUserDataController} (E10 favorites/ratings routes).
 *
 * Covers the auth (401) / missing-id (400) / missing-item (404) guards and the
 * 200 success envelope for each of the four routes, plus rating-body validation.
 */
class MediaUserDataControllerTest extends TestCase
{
    private function existingItemRepo(): ItemRepository
    {
        $repo = $this->createMock(ItemRepository::class);
        $repo->method('findById')->willReturn(['id' => 'item-1', 'name' => 'X']);
        return $repo;
    }

    private function authedRequest(): Request
    {
        $req = new Request();
        $req->userId = 'user-1';
        return $req;
    }

    public function testAddFavoriteReturns401WhenUnauthenticated(): void
    {
        $userData = $this->createMock(UserItemDataRepository::class);
        $userData->expects($this->never())->method('setFavorite');

        $controller = new MediaUserDataController($this->existingItemRepo(), $userData);
        $response = $controller->addFavorite(new Request(), ['id' => 'item-1']);

        $this->assertSame(401, $response->statusCode);
    }

    public function testAddFavoriteReturns400WhenIdMissing(): void
    {
        $controller = new MediaUserDataController(
            $this->existingItemRepo(),
            $this->createMock(UserItemDataRepository::class)
        );
        $response = $controller->addFavorite($this->authedRequest(), ['id' => '']);

        $this->assertSame(400, $response->statusCode);
    }

    public function testAddFavoriteReturns404WhenItemMissing(): void
    {
        $itemRepo = $this->createMock(ItemRepository::class);
        $itemRepo->method('findById')->willReturn(null);

        $controller = new MediaUserDataController(
            $itemRepo,
            $this->createMock(UserItemDataRepository::class)
        );
        $response = $controller->addFavorite($this->authedRequest(), ['id' => 'nope']);

        $this->assertSame(404, $response->statusCode);
    }

    public function testAddFavoritePersistsAndReturnsMessage(): void
    {
        $userData = $this->createMock(UserItemDataRepository::class);
        $userData->expects($this->once())
            ->method('setFavorite')
            ->with('user-1', 'item-1', true);

        $controller = new MediaUserDataController($this->existingItemRepo(), $userData);
        $response = $controller->addFavorite($this->authedRequest(), ['id' => 'item-1']);

        $this->assertSame(200, $response->statusCode);
        /** @var array<array-key, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertArrayHasKey('message', $body);
    }

    public function testRemoveFavoritePersistsFalse(): void
    {
        $userData = $this->createMock(UserItemDataRepository::class);
        $userData->expects($this->once())
            ->method('setFavorite')
            ->with('user-1', 'item-1', false);

        $controller = new MediaUserDataController($this->existingItemRepo(), $userData);
        $response = $controller->removeFavorite($this->authedRequest(), ['id' => 'item-1']);

        $this->assertSame(200, $response->statusCode);
    }

    public function testSetRatingPersistsIntValue(): void
    {
        $userData = $this->createMock(UserItemDataRepository::class);
        $userData->expects($this->once())
            ->method('setRating')
            ->with('user-1', 'item-1', 8);

        $controller = new MediaUserDataController($this->existingItemRepo(), $userData);
        $req = $this->authedRequest();
        $req->body = ['rating' => 8];

        $response = $controller->setRating($req, ['id' => 'item-1']);

        $this->assertSame(200, $response->statusCode);
    }

    public function testSetRatingAcceptsNullToClear(): void
    {
        $userData = $this->createMock(UserItemDataRepository::class);
        $userData->expects($this->once())
            ->method('setRating')
            ->with('user-1', 'item-1', null);

        $controller = new MediaUserDataController($this->existingItemRepo(), $userData);
        $req = $this->authedRequest();
        $req->body = ['rating' => null];

        $response = $controller->setRating($req, ['id' => 'item-1']);

        $this->assertSame(200, $response->statusCode);
    }

    public function testSetRatingRejectsNonNumeric(): void
    {
        $userData = $this->createMock(UserItemDataRepository::class);
        $userData->expects($this->never())->method('setRating');

        $controller = new MediaUserDataController($this->existingItemRepo(), $userData);
        $req = $this->authedRequest();
        $req->body = ['rating' => 'great'];

        $response = $controller->setRating($req, ['id' => 'item-1']);

        $this->assertSame(400, $response->statusCode);
    }

    public function testSetRatingRejectsNonIntegerNumeric(): void
    {
        $userData = $this->createMock(UserItemDataRepository::class);
        $userData->expects($this->never())->method('setRating');

        $controller = new MediaUserDataController($this->existingItemRepo(), $userData);
        $req = $this->authedRequest();
        $req->body = ['rating' => 4.5];

        $response = $controller->setRating($req, ['id' => 'item-1']);

        $this->assertSame(400, $response->statusCode);
    }

    public function testSetRatingRejectsOutOfRangeFromRepository(): void
    {
        // The repository enforces the 1-10 range; the controller maps the
        // InvalidArgumentException to a 400 rather than letting it surface.
        $userData = $this->createMock(UserItemDataRepository::class);
        $userData->method('setRating')
            ->willThrowException(new \InvalidArgumentException('out of range'));

        $controller = new MediaUserDataController($this->existingItemRepo(), $userData);
        $req = $this->authedRequest();
        $req->body = ['rating' => 99];

        $response = $controller->setRating($req, ['id' => 'item-1']);

        $this->assertSame(400, $response->statusCode);
        $this->assertStringNotContainsString('out of range', (string) $response->body);
        $this->assertStringContainsString('Rating must be an integer between 1 and 10', (string) $response->body);
    }

    public function testSetLikeLevelReturns401WhenUnauthenticated(): void
    {
        $userData = $this->createMock(UserItemDataRepository::class);
        $userData->expects($this->never())->method('setLikeLevel');

        $controller = new MediaUserDataController($this->existingItemRepo(), $userData);
        $req = new Request();
        $req->body = ['level' => 2];

        $response = $controller->setLikeLevel($req, ['id' => 'item-1']);

        $this->assertSame(401, $response->statusCode);
    }

    public function testSetLikeLevelReturns400WhenIdMissing(): void
    {
        $controller = new MediaUserDataController(
            $this->existingItemRepo(),
            $this->createMock(UserItemDataRepository::class)
        );
        $req = $this->authedRequest();
        $req->body = ['level' => 2];

        $response = $controller->setLikeLevel($req, ['id' => '']);

        $this->assertSame(400, $response->statusCode);
    }

    public function testSetLikeLevelReturns404WhenItemMissing(): void
    {
        $itemRepo = $this->createMock(ItemRepository::class);
        $itemRepo->method('findById')->willReturn(null);

        $controller = new MediaUserDataController(
            $itemRepo,
            $this->createMock(UserItemDataRepository::class)
        );
        $req = $this->authedRequest();
        $req->body = ['level' => 2];

        $response = $controller->setLikeLevel($req, ['id' => 'nope']);

        $this->assertSame(404, $response->statusCode);
    }

    /**
     * Each valid level on the signed −2..2 thumbs axis (including the negative
     * dislike values) persists and returns a 200 `{message}` envelope.
     */
    #[DataProvider('validLikeLevels')]
    public function testSetLikeLevelPersistsValidLevel(int $level): void
    {
        $userData = $this->createMock(UserItemDataRepository::class);
        $userData->expects($this->once())
            ->method('setLikeLevel')
            ->with('user-1', 'item-1', $level);

        $controller = new MediaUserDataController($this->existingItemRepo(), $userData);
        $req = $this->authedRequest();
        $req->body = ['level' => $level];

        $response = $controller->setLikeLevel($req, ['id' => 'item-1']);

        $this->assertSame(200, $response->statusCode);
        /** @var array<array-key, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertArrayHasKey('message', $body);
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function validLikeLevels(): array
    {
        return [
            'level -2 (strongly dislike)' => [-2],
            'level -1 (dislike)' => [-1],
            'level 0 (not set)' => [0],
            'level 1 (like)' => [1],
            'level 2 (love)' => [2],
        ];
    }

    /**
     * Non-integer, non-numeric and boolean input are rejected by the
     * controller's coercion guard up front (400) and never reach the
     * repository (mirrors setRating's coercion guard — the controller does not
     * itself enforce the numeric range; that is the repository's job, exactly
     * like setRating defers the 1-10 range to setRating()).
     *
     * @param mixed $level
     */
    #[DataProvider('malformedLikeLevels')]
    public function testSetLikeLevelRejectsMalformedInput($level): void
    {
        $userData = $this->createMock(UserItemDataRepository::class);
        $userData->expects($this->never())->method('setLikeLevel');

        $controller = new MediaUserDataController($this->existingItemRepo(), $userData);
        $req = $this->authedRequest();
        $req->body = ['level' => $level];

        $response = $controller->setLikeLevel($req, ['id' => 'item-1']);

        $this->assertSame(400, $response->statusCode);
        /** @var array<array-key, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertSame('Level must be an integer between -2 and 2', $body['error']);
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function malformedLikeLevels(): array
    {
        return [
            'non-numeric string' => ['x'],
            'non-integer numeric' => [1.5],
            'boolean true' => [true],
        ];
    }

    /**
     * Out-of-range but otherwise-integer input (3, -3) is a clean int to the
     * controller, so it reaches the repository, whose InvalidArgumentException
     * (−2..2 range) is mapped to a 400 — exactly mirroring setRating's
     * testSetRatingRejectsOutOfRangeFromRepository. Net result for the client:
     * 3/-3 → 400.
     */
    #[DataProvider('outOfRangeLikeLevels')]
    public function testSetLikeLevelOutOfRangeReturns400ViaRepository(int $level): void
    {
        $userData = $this->createMock(UserItemDataRepository::class);
        $userData->expects($this->once())
            ->method('setLikeLevel')
            ->with('user-1', 'item-1', $level)
            ->willThrowException(new \InvalidArgumentException('out of range'));

        $controller = new MediaUserDataController($this->existingItemRepo(), $userData);
        $req = $this->authedRequest();
        $req->body = ['level' => $level];

        $response = $controller->setLikeLevel($req, ['id' => 'item-1']);

        $this->assertSame(400, $response->statusCode);
        $this->assertStringNotContainsString('out of range', (string) $response->body);
        $this->assertStringContainsString('Level must be an integer between -2 and 2', (string) $response->body);
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function outOfRangeLikeLevels(): array
    {
        return [
            'above range (3)' => [3],
            'below range (-3)' => [-3],
        ];
    }

    public function testSetLikeLevelReturns400WhenLevelMissing(): void
    {
        $userData = $this->createMock(UserItemDataRepository::class);
        $userData->expects($this->never())->method('setLikeLevel');

        $controller = new MediaUserDataController($this->existingItemRepo(), $userData);
        // No `level` key in the body at all.
        $response = $controller->setLikeLevel($this->authedRequest(), ['id' => 'item-1']);

        $this->assertSame(400, $response->statusCode);
    }

    public function testClearRatingPersistsNull(): void
    {
        $userData = $this->createMock(UserItemDataRepository::class);
        $userData->expects($this->once())
            ->method('setRating')
            ->with('user-1', 'item-1', null);

        $controller = new MediaUserDataController($this->existingItemRepo(), $userData);
        $response = $controller->clearRating($this->authedRequest(), ['id' => 'item-1']);

        $this->assertSame(200, $response->statusCode);
    }

    public function testListFavoritesReturns401WhenUnauthenticated(): void
    {
        $userData = $this->createMock(UserItemDataRepository::class);
        $userData->expects($this->never())->method('getFavorites');

        $controller = new MediaUserDataController($this->existingItemRepo(), $userData);
        $response = $controller->listFavorites(new Request(), []);

        $this->assertSame(401, $response->statusCode);
    }

    public function testListFavoritesReturnsShapedItemsWithUserData(): void
    {
        $userData = $this->createMock(UserItemDataRepository::class);
        $userData->method('getFavorites')->willReturn([
            // item-1 carries a real like_level (2 = love, the thumbs-axis max) and
            // a truthy watched flag; item-2 omits both columns entirely (exercises
            // the default-0 like_level and default-false watched paths).
            [
                'item_id' => 'item-1', 'rating' => 7, 'like_level' => 2,
                'watched' => 1, 'updated_at' => '2026-06-27 00:00:00',
            ],
            ['item_id' => 'item-2', 'rating' => null, 'updated_at' => '2026-06-26 00:00:00'],
        ]);

        $itemRepo = $this->createMock(ItemRepository::class);
        // M-SERVER-16: the page hydrates through one batched findByIds().
        $itemRepo->method('findByIds')->willReturnCallback(
            function (array $ids): array {
                $out = [];
                foreach ($ids as $id) {
                    $out[] = ['id' => $id, 'name' => 'Title ' . $id, 'type' => 'movie'];
                }
                return $out;
            }
        );

        $controller = new MediaUserDataController($itemRepo, $userData);
        $response = $controller->listFavorites($this->authedRequest(), []);

        $this->assertSame(200, $response->statusCode);
        /** @var array<array-key, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertIsArray($body);
        $this->assertCount(2, $body['items']);

        $first = $body['items'][0];
        $this->assertSame('item-1', $first['id']);
        $this->assertSame(
            ['favorite' => true, 'rating' => 7, 'like_level' => 2, 'watched' => true],
            $first['user_data']
        );

        $second = $body['items'][1];
        // like_level + watched absent on the row → default to 0 and false.
        $this->assertSame(
            ['favorite' => true, 'rating' => null, 'like_level' => 0, 'watched' => false],
            $second['user_data']
        );

        $this->assertSame(50, $body['limit']);
        $this->assertSame(0, $body['offset']);
    }

    public function testListFavoritesRespectsLimitAndOffset(): void
    {
        $userData = $this->createMock(UserItemDataRepository::class);
        // Limit clamps to 100 (200 requested), offset floors to 0 (negative requested).
        $userData->expects($this->once())
            ->method('getFavorites')
            ->with('user-1', 100, 0)
            ->willReturn([]);

        $controller = new MediaUserDataController($this->existingItemRepo(), $userData);
        $req = $this->authedRequest();
        $req->query = ['limit' => '200', 'offset' => '-5'];

        $response = $controller->listFavorites($req, []);

        $this->assertSame(200, $response->statusCode);
        /** @var array<array-key, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertSame(100, $body['limit']);
        $this->assertSame(0, $body['offset']);
        $this->assertSame([], $body['items']);
    }

    public function testListFavoritesClampsLimitToAtLeastOne(): void
    {
        $userData = $this->createMock(UserItemDataRepository::class);
        $userData->expects($this->once())
            ->method('getFavorites')
            ->with('user-1', 1, 10)
            ->willReturn([]);

        $controller = new MediaUserDataController($this->existingItemRepo(), $userData);
        $req = $this->authedRequest();
        $req->query = ['limit' => '0', 'offset' => '10'];

        $response = $controller->listFavorites($req, []);

        $this->assertSame(200, $response->statusCode);
        /** @var array<array-key, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertSame(1, $body['limit']);
    }

    public function testListFavoritesSkipsMissingMediaItems(): void
    {
        $userData = $this->createMock(UserItemDataRepository::class);
        $userData->method('getFavorites')->willReturn([
            ['item_id' => 'gone', 'rating' => null, 'updated_at' => '2026-06-27 00:00:00'],
            ['item_id' => 'item-2', 'rating' => 5, 'updated_at' => '2026-06-26 00:00:00'],
        ]);

        $itemRepo = $this->createMock(ItemRepository::class);
        // M-SERVER-16: batched hydration — an id missing from the batch result
        // is the new shape of "item gone" (findById returned null before).
        $itemRepo->method('findByIds')->willReturnCallback(
            function (array $ids): array {
                $out = [];
                foreach ($ids as $id) {
                    if ($id === 'item-2') {
                        $out[] = ['id' => 'item-2', 'name' => 'Kept'];
                    }
                }
                return $out;
            }
        );

        $controller = new MediaUserDataController($itemRepo, $userData);
        $response = $controller->listFavorites($this->authedRequest(), []);

        $this->assertSame(200, $response->statusCode);
        /** @var array{items: array<int, array<string, mixed>>} $body */
        $body = json_decode($response->body, true);
        $this->assertCount(1, $body['items']);
        $this->assertSame('item-2', $body['items'][0]['id']);
    }

    /**
     * M-SERVER-16 — perf-shape pin for the N+1 cure: the favorites page must
     * hydrate through ONE batched {@see ItemRepository::findByIds()} call
     * (the repo's own Batch Queries law, AGENTS.md "Prevent N+1"; its single
     * `WHERE id IN (...)` SQL shape is pinned in ItemRepositoryTest). What is
     * pinned HERE is the controller honouring it: exactly one hydration call
     * carrying the favorite rows' order, and the per-row `findById` path
     * never used. Red before the fix: the loop issued one findById per row
     * (up to 100 pool borrows + queries per page inside the resident worker).
     */
    public function testListFavoritesHydratesWholePageInOneBatchCall(): void
    {
        $userData = $this->createMock(UserItemDataRepository::class);
        $userData->method('getFavorites')->willReturn([
            ['item_id' => 'item-1', 'rating' => 9, 'updated_at' => '2026-06-27 00:00:00'],
            ['item_id' => 'item-2', 'rating' => null, 'updated_at' => '2026-06-26 00:00:00'],
            ['item_id' => 'item-3', 'rating' => 5, 'updated_at' => '2026-06-25 00:00:00'],
        ]);

        /** @var list<string>|null $batchedIds */
        $batchedIds = null;

        $itemRepo = $this->createMock(ItemRepository::class);
        $itemRepo->expects($this->never())->method('findById');
        $itemRepo->expects($this->once())
            ->method('findByIds')
            ->willReturnCallback(
                function (array $ids) use (&$batchedIds): array {
                    $batchedIds = $ids;
                    $out = [];
                    foreach ($ids as $id) {
                        $out[] = ['id' => $id, 'name' => 'Title ' . $id, 'type' => 'movie'];
                    }
                    return $out;
                }
            );

        $controller = new MediaUserDataController($itemRepo, $userData);
        $response = $controller->listFavorites($this->authedRequest(), []);

        $this->assertSame(200, $response->statusCode);
        $this->assertSame(['item-1', 'item-2', 'item-3'], $batchedIds);

        /** @var array<array-key, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertIsArray($body);
        $this->assertCount(3, $body['items']);
        /** @var array<int, array<string, mixed>> $items */
        $items = $body['items'];
        $this->assertSame(['item-1', 'item-2', 'item-3'], array_column($items, 'id'));
        // The per-row user_data still attaches from each favorite row.
        $this->assertSame(
            ['favorite' => true, 'rating' => 9, 'like_level' => 0, 'watched' => false],
            $items[0]['user_data']
        );
        $this->assertSame(
            ['favorite' => true, 'rating' => 5, 'like_level' => 0, 'watched' => false],
            $items[2]['user_data']
        );
    }

    public function testMarkWatchedReturns401WhenUnauthenticated(): void
    {
        $userData = $this->createMock(UserItemDataRepository::class);
        $userData->expects($this->never())->method('setWatched');

        $controller = new MediaUserDataController($this->existingItemRepo(), $userData);
        $response = $controller->markWatched(new Request(), ['id' => 'item-1']);

        $this->assertSame(401, $response->statusCode);
    }

    public function testMarkWatchedReturns400WhenIdMissing(): void
    {
        $controller = new MediaUserDataController(
            $this->existingItemRepo(),
            $this->createMock(UserItemDataRepository::class)
        );
        $response = $controller->markWatched($this->authedRequest(), ['id' => '']);

        $this->assertSame(400, $response->statusCode);
    }

    public function testMarkWatchedReturns404WhenItemMissing(): void
    {
        $itemRepo = $this->createMock(ItemRepository::class);
        $itemRepo->method('findById')->willReturn(null);

        $controller = new MediaUserDataController(
            $itemRepo,
            $this->createMock(UserItemDataRepository::class)
        );
        $response = $controller->markWatched($this->authedRequest(), ['id' => 'nope']);

        $this->assertSame(404, $response->statusCode);
    }

    public function testMarkWatchedPersistsTrueAndReturnsMessage(): void
    {
        $userData = $this->createMock(UserItemDataRepository::class);
        $userData->expects($this->once())
            ->method('setWatched')
            ->with('user-1', 'item-1', true);

        $controller = new MediaUserDataController($this->existingItemRepo(), $userData);
        $response = $controller->markWatched($this->authedRequest(), ['id' => 'item-1']);

        $this->assertSame(200, $response->statusCode);
        /** @var array<array-key, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertArrayHasKey('message', $body);
        $this->assertSame('Item marked as watched.', $body['message']);
    }

    public function testMarkUnwatchedReturns401WhenUnauthenticated(): void
    {
        $userData = $this->createMock(UserItemDataRepository::class);
        $userData->expects($this->never())->method('setWatched');

        $controller = new MediaUserDataController($this->existingItemRepo(), $userData);
        $response = $controller->markUnwatched(new Request(), ['id' => 'item-1']);

        $this->assertSame(401, $response->statusCode);
    }

    public function testMarkUnwatchedReturns400WhenIdMissing(): void
    {
        $controller = new MediaUserDataController(
            $this->existingItemRepo(),
            $this->createMock(UserItemDataRepository::class)
        );
        $response = $controller->markUnwatched($this->authedRequest(), ['id' => '']);

        $this->assertSame(400, $response->statusCode);
    }

    public function testMarkUnwatchedReturns404WhenItemMissing(): void
    {
        $itemRepo = $this->createMock(ItemRepository::class);
        $itemRepo->method('findById')->willReturn(null);

        $controller = new MediaUserDataController(
            $itemRepo,
            $this->createMock(UserItemDataRepository::class)
        );
        $response = $controller->markUnwatched($this->authedRequest(), ['id' => 'nope']);

        $this->assertSame(404, $response->statusCode);
    }

    public function testMarkUnwatchedPersistsFalseAndReturnsMessage(): void
    {
        $userData = $this->createMock(UserItemDataRepository::class);
        $userData->expects($this->once())
            ->method('setWatched')
            ->with('user-1', 'item-1', false);

        $controller = new MediaUserDataController($this->existingItemRepo(), $userData);
        $response = $controller->markUnwatched($this->authedRequest(), ['id' => 'item-1']);

        $this->assertSame(200, $response->statusCode);
        /** @var array<array-key, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertArrayHasKey('message', $body);
        $this->assertSame('Item marked as unwatched.', $body['message']);
    }


    public function testListFavoritesRowDecodeLegsAreByteIdenticalToLegacyAcrossVectors(): void
    {
        /** @var list<array<string, mixed>> $vectors */
        $vectors = [
            ['item_id' => 'f1', 'added_at' => '2026-01-01 00:00:00'],
            ['item_id' => '', 'added_at' => null],
            ['item_id' => 9, 'added_at' => null],
            ['item_id' => null, 'added_at' => null],
            ['added_at' => null],
        ];

        foreach ($vectors as $row) {
            $userData = $this->createMock(UserItemDataRepository::class);
            $userData->method('getFavorites')->willReturn([$row, $row]);

            $requestedIds = null;
            $items = $this->createMock(ItemRepository::class);
            $items->method('findByIds')->willReturnCallback(
                static function (array $ids) use (&$requestedIds): array {
                    $requestedIds = $ids;
                    return array_map(
                        static fn (string $id): array => [
                            'id' => $id, 'name' => 'X', 'type' => 'movie',
                            'path' => '/p', 'metadata_json' => '{}',
                        ],
                        $ids
                    );
                }
            );

            $controller = new MediaUserDataController($items, $userData);
            $response = $controller->listFavorites($this->authedRequest(), []);
            $this->assertSame(200, $response->statusCode);
            $body = json_decode($response->body, true);

            // Transcribed pre-fold loops, feed [row,row] verbatim: the collect
            // leg has NO dedupe and the shape leg repeats per row, so the
            // duplicate feed pins both arms honestly.
            $legacyIds = [];
            foreach ([$row, $row] as $r) {
                $legacyItemId = is_string($r['item_id'] ?? null) ? $r['item_id'] : '';
                if ($legacyItemId !== '') {
                    $legacyIds[] = $legacyItemId;
                }
            }
            $this->assertSame($legacyIds, $requestedIds ?? []);
            $this->assertSame($legacyIds, array_column($body['items'], 'id'));
        }
    }
}
