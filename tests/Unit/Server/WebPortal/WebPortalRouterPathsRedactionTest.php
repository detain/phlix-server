<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\WebPortal;

use Phlix\Auth\AuthManager;
use Phlix\Auth\UserProfileManager;
use Phlix\Auth\UserRepository;
use Phlix\Media\Library\ItemRepository;
use Phlix\Media\Library\LibraryManager;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\Response;
use Phlix\Session\PlaybackController;
use Phlix\Session\SessionManager;
use Phlix\Server\WebPortal\WebPortalRouter;
use Phlix\Media\Markers\MarkerService;
use Phlix\Media\Markers\PlaybackMarkerService;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * L-4 (security scan, CGI/web-portal twin) — `GET /api/v1/libraries` and
 * `GET /api/v1/libraries/{id}` on WebPortalRouter must not hand absolute
 * filesystem roots (`paths`) to authenticated non-admins.
 *
 * Same defect class, same convention as the daemon twin pinned by
 * {@see \Phlix\Tests\Unit\Server\Http\Controllers\LibraryControllerPathsRedactionTest}:
 * the media surface has always admin-gated its raw-file `files` block via
 * {@see WebPortalRouter::isAdminUser()} — the library surface now mirrors it.
 * The two handlers run under AuthMiddleware (WirePathGuard-pinned), so
 * `$request->userId` is the authenticated subject; the gate predicate is the
 * repo-wide admin predicate `is_admin = 1 AND status = 'active'` (AdminMiddleware
 * / findAdminById — see UserRepository::findAdminById) through the wired
 * UserRepository. Disabled/pending admins are NOT admin for disclosure purposes.
 */
final class WebPortalRouterPathsRedactionTest extends TestCase
{
    /**
     * @param array<string, mixed>|null $userRow findById() answer for the caller;
     *                                         findAdminById() is stubbed to mirror
     *                                         the real SQL (`is_admin = 1 AND
     *                                         status = 'active'`), so the fixtures
     *                                         stay faithful to UserRepository under
     *                                         either side of the predicate swap.
     */
    private function router(
        ?array $userRow,
        LibraryManager $libraryManager,
        ?ItemRepository $items = null,
    ): WebPortalRouter {
        $users = $this->createMock(UserRepository::class);
        $users->method('findById')->willReturn($userRow);
        $isActiveAdmin = $userRow !== null
            && ($userRow['is_admin'] ?? 0) === 1
            && ($userRow['status'] ?? '') === 'active';
        $users->method('findAdminById')->willReturn($isActiveAdmin ? $userRow : null);

        return new WebPortalRouter(
            $libraryManager,
            $items ?? $this->createMock(ItemRepository::class),
            $this->createMock(SessionManager::class),
            $this->createMock(PlaybackController::class),
            $this->createMock(AuthManager::class),
            $this->createMock(PlaybackMarkerService::class),
            $this->createMock(MarkerService::class),
            null,
            $users,
            null,
            $this->createMock(UserProfileManager::class),
        );
    }

    private function request(?string $userId): Request
    {
        $request = new Request();
        $request->method = 'GET';
        $request->path = '/api/v1/libraries';
        $request->userId = $userId;

        return $request;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function libraryRows(): array
    {
        return [[
            'id' => 'lib-1',
            'name' => 'Movies',
            'type' => 'movie',
            'paths' => ['/mnt/media/movies'],
        ]];
    }

    private function adminUser(): array
    {
        return ['id' => 'admin-1', 'is_admin' => 1, 'status' => 'active'];
    }

    private function nonAdminUser(): array
    {
        return ['id' => 'user-1', 'is_admin' => 0, 'status' => 'active'];
    }

    public function testGetLibrariesKeepsPathsForAdmins(): void
    {
        $libraryManager = $this->createMock(LibraryManager::class);
        $libraryManager->method('getAllLibraries')->willReturn($this->libraryRows());

        $response = $this->router($this->adminUser(), $libraryManager)
            ->getLibraries($this->request('admin-1'), []);

        $this->assertSame(200, $response->statusCode);
        $decoded = $this->json($response);
        $this->assertSame(['/mnt/media/movies'], $decoded['libraries'][0]['paths']);
    }

    public function testGetLibrariesRedactsPathsForNonAdmins(): void
    {
        $libraryManager = $this->createMock(LibraryManager::class);
        $libraryManager->method('getAllLibraries')->willReturn($this->libraryRows());

        $response = $this->router($this->nonAdminUser(), $libraryManager)
            ->getLibraries($this->request('user-1'), []);

        $decoded = $this->json($response);
        $this->assertArrayNotHasKey('paths', $decoded['libraries'][0]);
        // Browse contract untouched beside the redaction.
        $this->assertSame('lib-1', $decoded['libraries'][0]['id']);
        $this->assertArrayHasKey('item_count', $decoded['libraries'][0]);
    }

    /**
     * S-server-http-09 (finding http-023, router twin) — the /api/v1/libraries
     * page must load item counts through ONE batched countByLibraryAndType, not
     * a per-library countByType loop. The daemon twin is pinned by
     * {@see \Phlix\Tests\Unit\Server\Http\Controllers\LibraryControllerTest};
     * this is the router-side conviction r1 review demanded: a router-only
     * strip mutation (the batch call reverted to the per-library loop — payload
     * byte-identical, wire shape frozen, the page again issuing N COUNT queries)
     * reddens this pin through the never()/once() constraints. The item_count
     * rendering rides along so the conviction cannot be satisfied vacuously:
     * map values land verbatim and an absent map row still renders 0, the
     * byte-equivalent of the old countByType('') miss behavior.
     */
    public function testGetLibrariesCountsThroughASingleBatchedQuery(): void
    {
        $libraryManager = $this->createMock(LibraryManager::class);
        $libraryManager->method('getAllLibraries')->willReturn([
            ['id' => 'lib-1', 'name' => 'Movies', 'type' => 'movie'],
            ['id' => 'lib-2', 'name' => 'Music', 'type' => 'music'],
            ['id' => 'lib-3', 'name' => 'Audiobooks', 'type' => 'book'],
        ]);

        $items = $this->createMock(ItemRepository::class);
        $items->expects($this->never())->method('countByType');
        $items->expects($this->once())
            ->method('countByLibraryAndType')
            ->with(['lib-1', 'lib-2', 'lib-3'])
            ->willReturn([
                'lib-1' => ['movie' => 42],
                'lib-2' => ['music' => 7],
            ]);

        $response = $this->router($this->adminUser(), $libraryManager, $items)
            ->getLibraries($this->request('admin-1'), []);

        $decoded = $this->json($response);
        $this->assertSame(42, $decoded['libraries'][0]['item_count']);
        $this->assertSame(7, $decoded['libraries'][1]['item_count']);
        $this->assertSame(0, $decoded['libraries'][2]['item_count']);
    }

    public function testGetLibraryKeepsPathsForAdmins(): void
    {
        $libraryManager = $this->createMock(LibraryManager::class);
        $libraryManager->method('getLibrary')->willReturn($this->libraryRows()[0]);

        $response = $this->router($this->adminUser(), $libraryManager)
            ->getLibrary($this->request('admin-1'), ['id' => 'lib-1']);

        $decoded = $this->json($response);
        $this->assertArrayHasKey('paths', $decoded['library']);
    }

    public function testGetLibraryRedactsPathsForNonAdmins(): void
    {
        $libraryManager = $this->createMock(LibraryManager::class);
        $libraryManager->method('getLibrary')->willReturn($this->libraryRows()[0]);

        $response = $this->router($this->nonAdminUser(), $libraryManager)
            ->getLibrary($this->request('user-1'), ['id' => 'lib-1']);

        $decoded = $this->json($response);
        $this->assertArrayNotHasKey('paths', $decoded['library']);
        $this->assertSame('lib-1', $decoded['library']['id']);
    }

    /**
     * A user row that satisfies the SOFTER legacy predicate (exists, is_admin=1)
     * but not the repo-wide active-only admin predicate — e.g. an account
     * disabled mid-session whose token is still inside the revocation latency
     * window (direct HTTP: AuthManager's 5s status cache; relay: hub-stamped
     * identity the server never re-checks locally per-request).
     */
    private function inactiveAdminUser(string $status): array
    {
        return ['id' => 'admin-1', 'is_admin' => 1, 'status' => $status];
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function nonActiveStatuses(): array
    {
        return ['disabled' => ['disabled'], 'pending' => ['pending'], 'suspended' => ['suspended']];
    }

    #[DataProvider('nonActiveStatuses')]
    public function testGetLibrariesRedactsPathsForInactiveAdmins(string $status): void
    {
        $libraryManager = $this->createMock(LibraryManager::class);
        $libraryManager->method('getAllLibraries')->willReturn($this->libraryRows());

        $response = $this->router($this->inactiveAdminUser($status), $libraryManager)
            ->getLibraries($this->request('admin-1'), []);

        $this->assertSame(200, $response->statusCode);
        $decoded = $this->json($response);
        $this->assertArrayNotHasKey('paths', $decoded['libraries'][0]);
        // Redaction must not break the browse contract beside it.
        $this->assertSame('lib-1', $decoded['libraries'][0]['id']);
    }

    #[DataProvider('nonActiveStatuses')]
    public function testGetLibraryRedactsPathsForInactiveAdmins(string $status): void
    {
        $libraryManager = $this->createMock(LibraryManager::class);
        $libraryManager->method('getLibrary')->willReturn($this->libraryRows()[0]);

        $response = $this->router($this->inactiveAdminUser($status), $libraryManager)
            ->getLibrary($this->request('admin-1'), ['id' => 'lib-1']);

        $this->assertSame(200, $response->statusCode);
        $decoded = $this->json($response);
        $this->assertArrayNotHasKey('paths', $decoded['library']);
        $this->assertSame('lib-1', $decoded['library']['id']);
    }

    /**
     * @return array<string, mixed>
     */
    private function json(Response $response): array
    {
        $decoded = json_decode((string) $response->body, true);
        $this->assertIsArray($decoded);

        return $decoded;
    }
}
