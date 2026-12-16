<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Http\FastPath;

use Phlix\Auth\SignedUrl;
use Phlix\Auth\UserProfileManager;
use Phlix\Auth\UserRepository;
use Phlix\Common\Logger\AuditLogger;
use Phlix\Media\Library\ItemRepository;
use Phlix\Media\Library\RatingGate;
use Phlix\Media\Storage\ArtworkStorage;
use Phlix\Media\Storage\AvatarStorage;
use Phlix\Server\Http\FastPath\PreRouterFastPaths;
use Phlix\Server\Http\Request;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;

/**
 * S301 — the direct-play parental ACCESS gate, moved verbatim from
 * `HttpHandler::serveMediaStream()` (Finding 1) into {@see PreRouterFastPaths}.
 *
 * A capped session requesting an over-cap item is denied with a 404 (existence
 * not confirmed, no bytes); a within-cap item and the owner path proceed. Over
 * the relay this is what finally FIRES for a mapped hub user: the hub UUID
 * resolves to a server user (RelayIdentityResolver), and the gate resolves the
 * filter from THAT user's own rows.
 */
final class PreRouterFastPathsRatingGateTest extends TestCase
{
    private string $mediaPath = '';

    /**
     * @return array{allowedRatings: list<string>, allowUnrated: bool}
     */
    private function pg13Filter(): array
    {
        return [
            'allowedRatings' => ['G', 'PG', 'PG-13', 'TV-14'],
            'allowUnrated' => true,
        ];
    }

    #[\Override]
    protected function setUp(): void
    {
        // S-server-once-23 arms report through DegradedBuild -> LoggerFactory;
        // init the real channel config (same shape as DegradedBuildTest) so the
        // degraded-path warning lines land in the configured sink.
        \Phlix\Common\Logger\LoggerFactory::init(__DIR__ . '/../../../../../config/logger.php');
        SignedUrl::resetSharedForTesting();
        $this->mediaPath = sys_get_temp_dir() . '/phlix-gate-' . bin2hex(random_bytes(6)) . '.mp4';
        file_put_contents($this->mediaPath, 'ABCDEFGHIJKLMNOP');
    }

    #[\Override]
    protected function tearDown(): void
    {
        if ($this->mediaPath !== '' && is_file($this->mediaPath)) {
            @unlink($this->mediaPath);
        }
        SignedUrl::resetSharedForTesting();
    }

    /**
     * @param array<string, mixed>|null $item
     * @param array{allowedRatings: list<string>, allowUnrated: bool}|null $filter
     * @param array<string, string|null> $effective id => effective rating stub
     */
    private function makeFastPaths(
        ?array $item,
        ?array $filter,
        bool $isAdmin = false,
        array $effective = []
    ): PreRouterFastPaths {
        $repo = $this->createMock(ItemRepository::class);
        $repo->method('findById')->willReturn($item);
        $repo->method('effectiveContentRatingsForIds')->willReturnCallback(
            static function (array $ids) use ($effective): array {
                $out = [];
                foreach ($ids as $id) {
                    $out[$id] = $effective[$id] ?? null;
                }
                return $out;
            }
        );

        $pm = $this->createMock(UserProfileManager::class);
        // For checkStreamLimit: a resolvable active profile so the limit check
        // passes through (no device/session headers → enforcement skipped).
        $pm->method('getActiveProfile')->willReturn(['id' => 'p1']);
        $pm->method('getActiveRatingFilter')->willReturn($filter);

        $users = $this->createMock(UserRepository::class);
        $users->method('findById')->willReturn(['id' => 'u1', 'is_admin' => $isAdmin ? 1 : 0]);

        $gate = new RatingGate($repo, $pm, $users);

        // #13a: the stream path applies the access schedule; these cases test the
        // rating gate, so the schedule has no windows.
        $noSchedule = $this->createMock(\Workerman\MySQL\Connection::class);
        $noSchedule->method('query')->willReturn([]);
        $unscheduled = new \Phlix\Server\Http\Middleware\AccessScheduleMiddleware(
            new \Phlix\Access\AccessScheduleService($noSchedule),
            $pm,
        );

        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->willReturnCallback(
            static function (string $class) use ($repo, $pm, $gate, $unscheduled) {
                return match ($class) {
                    RatingGate::class => $gate,
                    UserProfileManager::class => $pm,
                    \Phlix\Server\Http\Middleware\AccessScheduleMiddleware::class => $unscheduled,
                    default => $repo,
                };
            }
        );

        return new PreRouterFastPaths(
            $this->createMock(ArtworkStorage::class),
            $this->createMock(AvatarStorage::class),
            $container,
        );
    }

    private function request(string $id, string $userId): Request
    {
        $request = new Request();
        $request->method = 'GET';
        $request->path = '/media/' . $id . '/stream';
        $request->userId = $userId;

        return $request;
    }

    public function testCappedSessionDeniedOverCapItem(): void
    {
        $fastPaths = $this->makeFastPaths(
            ['id' => 'm1', 'type' => 'movie', 'content_rating' => 'R', 'path' => $this->mediaPath],
            $this->pg13Filter()
        );

        $resp = $fastPaths->dispatch($this->request('m1', 'u1'));

        self::assertNotNull($resp);
        self::assertSame(404, $resp->statusCode);
        self::assertSame('Media not found', $resp->body);
    }

    public function testCappedSessionAllowedWithinCapItem(): void
    {
        $fastPaths = $this->makeFastPaths(
            ['id' => 'm1', 'type' => 'movie', 'content_rating' => 'PG', 'path' => $this->mediaPath],
            $this->pg13Filter()
        );

        $resp = $fastPaths->dispatch($this->request('m1', 'u1'));

        self::assertNotNull($resp);
        self::assertSame(200, $resp->statusCode);
    }

    public function testCappedSessionDeniedEpisodeOfBlockedSeries(): void
    {
        $fastPaths = $this->makeFastPaths(
            ['id' => 'ep1', 'type' => 'episode', 'content_rating' => null,
                'parent_id' => 'show-1', 'path' => $this->mediaPath],
            $this->pg13Filter(),
            false,
            ['show-1' => 'R']
        );

        $resp = $fastPaths->dispatch($this->request('ep1', 'u1'));
        self::assertSame(404, $resp?->statusCode);
    }

    public function testCappedSessionAllowedEpisodeOfAllowedSeries(): void
    {
        $fastPaths = $this->makeFastPaths(
            ['id' => 'ep1', 'type' => 'episode', 'content_rating' => null,
                'parent_id' => 'show-1', 'path' => $this->mediaPath],
            $this->pg13Filter(),
            false,
            ['show-1' => 'PG']
        );

        $resp = $fastPaths->dispatch($this->request('ep1', 'u1'));
        self::assertSame(200, $resp?->statusCode);
    }

    public function testOwnerAdminNotGated(): void
    {
        $fastPaths = $this->makeFastPaths(
            ['id' => 'm1', 'type' => 'movie', 'content_rating' => 'NC-17', 'path' => $this->mediaPath],
            $this->pg13Filter(),
            true
        );

        $resp = $fastPaths->dispatch($this->request('m1', 'u1'));
        self::assertSame(200, $resp?->statusCode);
    }

    /**
     * Build a PreRouterFastPaths whose container answers the RatingGate lookup
     * through an arbitrary arm (it may throw or return junk), for the
     * S-server-once-23 verdict tests. Everything else mirrors {@see
     * self::makeFastPaths()}: passing schedule, resolvable profile, real repo
     * double for `findById`.
     *
     * @param callable(string): mixed $gateArm  container answer for RatingGate::class
     * @param array<string, mixed>    $item     the media row findById returns
     */
    private function makeFastPathsGateArm(
        callable $gateArm,
        array $item,
        ?AuditLogger $audit = null
    ): PreRouterFastPaths {
        $repo = $this->createMock(ItemRepository::class);
        $repo->method('findById')->willReturn($item);
        $repo->method('effectiveContentRatingsForIds')->willReturn([]);

        $pm = $this->createMock(UserProfileManager::class);
        $pm->method('getActiveProfile')->willReturn(['id' => 'p1']);
        $pm->method('getActiveRatingFilter')->willReturn($this->pg13Filter());

        $noSchedule = $this->createMock(\Workerman\MySQL\Connection::class);
        $noSchedule->method('query')->willReturn([]);
        $unscheduled = new \Phlix\Server\Http\Middleware\AccessScheduleMiddleware(
            new \Phlix\Access\AccessScheduleService($noSchedule),
            $pm,
        );

        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->willReturnCallback(
            static function (string $class) use ($repo, $pm, $gateArm, $unscheduled, $audit) {
                return match ($class) {
                    RatingGate::class => $gateArm($class),
                    AuditLogger::class => $audit ?? $repo,
                    UserProfileManager::class => $pm,
                    \Phlix\Server\Http\Middleware\AccessScheduleMiddleware::class => $unscheduled,
                    default => $repo,
                };
            }
        );

        return new PreRouterFastPaths(
            $this->createMock(ArtworkStorage::class),
            $this->createMock(AvatarStorage::class),
            $container,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function itemWithRating(string $rating): array
    {
        return ['id' => 'm1', 'type' => 'movie', 'content_rating' => $rating, 'path' => $this->mediaPath];
    }

    /**
     * S-server-once-23 CORE: a gate whose definition THROWS (unbuildable — not
     * a NotFoundException) must fail the branch CLOSED. The item is 'PG', which
     * a working gate WOULD allow under the PG-13 cap — proving the deny comes
     * from the degraded verdict, not the cap (denyAll-equivalence: a broken
     * gate cannot prove the item safe, so nothing is served). The old code
     * returned a permissive null here and streamed the file un-gated.
     */
    public function testUnbuildableGateDeniesEvenWithinCapItem(): void
    {
        $fastPaths = $this->makeFastPathsGateArm(
            static fn (string $class): never => throw new \RuntimeException('gate definition exploded'),
            $this->itemWithRating('PG'),
        );

        $resp = $fastPaths->dispatch($this->request('m1', 'u1'));

        self::assertNotNull($resp);
        self::assertSame(404, $resp->statusCode);
        self::assertSame('Media not found', $resp->body);
    }

    /**
     * A container entry that is NOT a RatingGate cannot answer either — same
     * degraded verdict as an exception (no throw needed to break gating; the
     * instanceof guard is part of the fail-closed contract).
     */
    public function testGateEntryOfWrongTypeFailsClosed(): void
    {
        $fastPaths = $this->makeFastPathsGateArm(
            static fn (string $class): mixed => 'not-a-gate',
            $this->itemWithRating('PG'),
        );

        $resp = $fastPaths->dispatch($this->request('m1', 'u1'));

        self::assertNotNull($resp);
        self::assertSame(404, $resp->statusCode);
    }

    /**
     * ABSENCE IS NOT DEGRADATION: a NotFoundExceptionInterface means the gate
     * was never wired — the documented "parental gating is NOT enforced on this
     * path" posture stays a strict no-op, so the over-cap item is served with
     * 200 exactly as before this step (this is the arm DegradedBuild::
     * warnUnlessAbsent keeps silent).
     */
    public function testNeverWiredGateStaysUngatedByDesign(): void
    {
        $absent = new class extends \RuntimeException implements NotFoundExceptionInterface {
        };
        $fastPaths = $this->makeFastPathsGateArm(
            static fn (string $class): never => throw $absent,
            $this->itemWithRating('R'),
        );

        $resp = $fastPaths->dispatch($this->request('m1', 'u1'));

        self::assertNotNull($resp);
        self::assertSame(200, $resp->statusCode);
    }

    /**
     * The degraded denial is auditable, not just logged: the branch emits a
     * permission-denied audit event (best-effort — see auditParentalGateDenial)
     * before the 404, so operators see WHO was denied by a gate that could not
     * answer, matching the acceptance contract "degrades via DegradedBuild and
     * emits an audit event".
     */
    public function testDegradedDenialEmitsAuditEvent(): void
    {
        $audit = $this->createMock(AuditLogger::class);
        $audit->expects(self::once())
            ->method('logPermissionDenied')
            ->with('u1', 'media/m1/stream', 'play');

        $fastPaths = $this->makeFastPathsGateArm(
            static fn (string $class): never => throw new \RuntimeException('gate definition exploded'),
            $this->itemWithRating('PG'),
            $audit,
        );

        $resp = $fastPaths->dispatch($this->request('m1', 'u1'));

        self::assertNotNull($resp);
        self::assertSame(404, $resp->statusCode);
    }
}
