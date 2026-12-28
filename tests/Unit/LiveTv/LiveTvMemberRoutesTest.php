<?php

/**
 * Phlix media server component: unit tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\LiveTv;

use ArrayObject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Phlix\Auth\UserProfileManager;
use Phlix\Auth\UserRepository;
use Phlix\Common\Logger\AuditLogger;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\LiveTv\ChannelManager;
use Phlix\LiveTv\GuideManager;
use Phlix\LiveTv\Recorder;
use Phlix\LiveTv\Recording\SeriesRuleManager;
use Phlix\Media\Library\ItemRepository;
use Phlix\Media\Library\RatingGate;
use Phlix\Server\Core\Application;
use Phlix\Server\Http\Controllers\Admin\AdminLiveTvController;
use Phlix\Server\Http\Controllers\LiveTvController;
use Phlix\Server\Http\Middleware\AdminMiddleware;
use Phlix\Server\Http\Middleware\AuthMiddleware;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\Response;
use Phlix\Server\Http\Router;
use Phlix\Tests\Support\Http\RouterDispatchableHandlers;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionProperty;
use RuntimeException;
use Throwable;

/**
 * phlix-server-once-001 — the member LiveTV rail is read/play only, behind the
 * session gate, and the admin rail still owns every mutation.
 *
 * The whole DVR surface used to sit under `/api/v1/admin/livetv` behind
 * `AdminMiddleware`; members reached nothing but the raw byte legs. The fix
 * opens exactly nine GET routes under `/api/v1/livetv` behind
 * `AuthMiddleware` — channels (visible only), the rating-capped guide, own +
 * system recordings, a minted signed playback URL, and the rating-capped
 * series-rule read pair — and keeps every mutation (tuners, channel edits,
 * guide refresh, create/delete recordings, series-rule create/update/delete)
 * admin-only. This file is the acceptance parenthetical: admin still sees the
 * manage endpoints, member sees read + play only.
 *
 * ## The nets
 *
 *  1. **Denominator** — every dispatchable handler of {@see LiveTvController}
 *     is enumerated from reflection; a new public action without a gated route
 *     reddens the walk (S323 family predicate, shared trait).
 *  2. **Identity** — every member entry carries the SAME AuthMiddleware
 *     instance as its only middleware, and no entry under the member prefix
 *     is anything but GET.
 *  3. **Coexistence** — both loaders drive ONE router; the admin group keeps
 *     its 23 routes behind the admin gate (instance-identical), the member
 *     group keeps its 9 behind the session gate, and the prefixes never
 *     exchange middleware.
 *  4. **Behavioural arms** — anonymous reaches the 401 `auth.required` gate
 *     with zero manager resolution; a member reaches the handler bodies;
 *     hidden channels are absence; over-cap programs answer the byte-identical
 *     not-found shape; foreign-owned recordings are invisible; play mints the
 *     estate's signed paths (`/media/{id}/stream` when library-linked, the DVR
 *     byte route otherwise) and answers 409 for not-ready states.
 *  5. **Fail-closed loader** — a swallowed Throwable leaves ZERO member routes
 *     registered and logs the APPLICATION-channel line (M8 posture, mirroring
 *     the admin loader's own pin).
 *
 * NB: this file deliberately carries NO coverage-metadata annotation (S141
 * policy); do not add one — the marker token must not be spelled even in prose.
 */
final class LiveTvMemberRoutesTest extends TestCase
{
    use RouterDispatchableHandlers;

    private const MEMBER_PREFIX = '/api/v1/livetv';
    private const ADMIN_PREFIX = '/api/v1/admin/livetv';

    /**
     * handler => [HTTP verb, dispatch path suffix (concrete id segment),
     * registration template suffix, member-arm status with default-empty
     * manager mocks (the cap unconfigured), whether the arm resolves a
     * manager]. Every member handler resolves its manager before any
     * validation answer, so all five legs resolve.
     */
    private const ROUTES = [
        'listChannels' => ['GET', '/channels', '/channels', 200, true],
        'getChannel' => ['GET', '/channels/c-1', '/channels/{id}', 404, true],
        'listGuide' => ['GET', '/guide', '/guide', 200, true],
        'getProgram' => ['GET', '/guide/programs/p-1', '/guide/programs/{id}', 404, true],
        'listRecordings' => ['GET', '/recordings', '/recordings', 200, true],
        'getRecording' => ['GET', '/recordings/r-1', '/recordings/{id}', 404, true],
        'playRecording' => ['GET', '/recordings/r-1/play', '/recordings/{id}/play', 404, true],
        'listSeriesRules' => ['GET', '/series-rules', '/series-rules', 200, true],
        'getSeriesRule' => ['GET', '/series-rules/sr-1', '/series-rules/{id}', 404, true],
    ];

    public function testTheMemberControllerExposesExactlyTheEnumeratedHandlers(): void
    {
        $handlers = $this->dispatchableRequestHandlers(LiveTvController::class);

        $expected = array_keys(self::ROUTES);
        sort($expected);

        self::assertCount(
            9,
            $handlers,
            'the LiveTV member surface changed size — expected ' . implode(', ', $expected)
        );
        self::assertSame($expected, $handlers);
    }

    public function testTheMemberControllerCarriesNoAdminSeam(): void
    {
        $class = new ReflectionClass(LiveTvController::class);
        $constructor = $class->getConstructor();
        self::assertInstanceOf(ReflectionMethod::class, $constructor);

        $parameters = $constructor->getParameters();
        self::assertCount(1, $parameters);
        $type = $parameters[0]->getType();
        self::assertInstanceOf(ReflectionNamedType::class, $type);
        self::assertSame(ContainerInterface::class, $type->getName());
        self::assertFalse($parameters[0]->isOptional(), 'an optional seam invites the S323 null-bypass');

        $file = $class->getFileName();
        self::assertIsString($file);
        self::assertSame(
            0,
            substr_count($this->sourceWithoutComments($file), 'AdminMiddleware'),
            'LiveTvController grew an in-handler admin seam; the gate belongs to the route group'
        );
    }

    public function testEveryMemberRouteIsRegisteredOnceBehindTheAuthMiddleware(): void
    {
                $resolved = new ArrayObject();
        $router = $this->memberRouter($resolved);

        $seen = [];

        $witness = null;
        foreach ($router->getRoutes() as $method => $entries) {
            foreach ($entries as $entry) {
                self::assertIsString($entry['path']);
                if (!str_starts_with($entry['path'], self::MEMBER_PREFIX)) {
                    continue;
                }

                self::assertIsArray($entry['middleware']);
                self::assertCount(1, $entry['middleware'], $entry['path'] . ' lost its gate');
                self::assertInstanceOf(
                    AuthMiddleware::class,
                    $entry['middleware'][0],
                    $entry['path'] . ' gate is not the session middleware'
                );
                if ($witness === null) {
                    $witness = $entry['middleware'][0];
                } else {
                    self::assertSame(
                        $witness,
                        $entry['middleware'][0],
                        $entry['path'] . ' rides a different gate object'
                    );
                }

                self::assertIsArray($entry['handler']);
                self::assertInstanceOf(LiveTvController::class, $entry['handler'][0]);
                $name = $entry['handler'][1];
                self::assertIsString($name);
                self::assertArrayNotHasKey($name, $seen, $name . ' registered twice');
                $seen[$name] = $method . ' ' . $entry['path'];
            }
        }

        $expected = [];
        foreach (self::ROUTES as $name => [$verb, $suffix, $template]) {
            $expected[$name] = $verb . ' ' . self::MEMBER_PREFIX . $template;
        }
        ksort($seen);
        ksort($expected);

        self::assertSame(
            $expected,
            $seen,
            'the route table under ' . self::MEMBER_PREFIX . ' diverged from the handler set'
        );
    }

    public function testNoMutationVerbExistsUnderTheMemberPrefix(): void
    {
        $resolved = new ArrayObject();
        $router = $this->memberRouter($resolved);

        $methods = $router->getRoutes();
        $violations = [];
        foreach (['POST', 'PUT', 'DELETE', 'PATCH'] as $verb) {
            foreach ($methods[$verb] ?? [] as $entry) {
                if (str_starts_with((string) $entry['path'], self::MEMBER_PREFIX)) {
                    $violations[] = $verb . ' ' . (string) $entry['path'];
                }
            }
        }

        self::assertSame([], $violations, 'the member rail grew a mutation');
    }

    public function testMemberAndAdminGroupsCoexistWithTheAdminSurfaceIntact(): void
    {
        $adminMiddleware = new AdminMiddleware(
            $this->userRepository(),
            $this->createMock(AuditLogger::class),
        );
        $resolved = new ArrayObject();
        $router = $this->bothGroupsRouter($adminMiddleware, $resolved);

        $member = 0;
        $memberWitness = null;
        $admin = 0;
        foreach ($router->getRoutes() as $entries) {
            foreach ($entries as $entry) {
                $path = (string) $entry['path'];
                $middleware = $entry['middleware'];

                if (str_starts_with($path, self::ADMIN_PREFIX)) {
                    $admin++;
                    self::assertSame(
                        $adminMiddleware,
                        $middleware[0],
                        $path . ' left the admin gate while coexisting'
                    );
                    continue;
                }

                if (str_starts_with($path, self::MEMBER_PREFIX)) {
                    $member++;
                    self::assertInstanceOf(
                        AuthMiddleware::class,
                        $middleware[0],
                        $path . ' left the session gate while coexisting'
                    );
                    if ($memberWitness === null) {
                        $memberWitness = $middleware[0];
                    } else {
                        self::assertSame(
                            $memberWitness,
                            $middleware[0],
                            $path . ' rides a different session gate object'
                        );
                    }
                }
            }
        }

        self::assertSame(23, $admin, 'the admin LiveTV rail changed size');
        self::assertSame(9, $member, 'the member LiveTV rail changed size');
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: int, 4: bool}>
     */
    public static function routeProvider(): array
    {
        $rows = [];
        foreach (self::ROUTES as $name => [$verb, $suffix, $template, $status, $resolves]) {
            $rows[$name] = [$name, $verb, self::MEMBER_PREFIX . $suffix, $status, $resolves];
        }

        return $rows;
    }

    #[DataProvider('routeProvider')]
    public function testAnonymousCallersAreRefusedBeforeAnyManagerIsTouched(
        string $name,
        string $verb,
        string $path,
        int $ignoredStatus,
        bool $ignoredResolves,
    ): void {
        $resolved = new ArrayObject();
        $router = $this->memberRouter($resolved);

        $request = new Request();
        $request->method = $verb;
        $request->path = $path;
        $request->userId = null;

        $response = $router->dispatch($request);

        self::assertSame(401, $response->statusCode, $name . ' must answer 401 to anonymous callers');
        $body = json_decode($response->body, true);
        self::assertIsArray($body);
        self::assertSame('auth.required', $body['code']);
        self::assertSame('Unauthorized', $body['error']);
        self::assertSame([], $resolved->getArrayCopy(), $name . ' resolved a manager behind the gate');
    }

    #[DataProvider('routeProvider')]
    public function testAuthenticatedMembersReachTheHandlerBodyItself(
        string $name,
        string $verb,
        string $path,
        int $expectedStatus,
        bool $expectResolution,
    ): void {
        $resolved = new ArrayObject();
        $router = $this->memberRouter($resolved);

        $request = new Request();
        $request->method = $verb;
        $request->path = $path;
        $request->userId = 'user-1';

        $response = $router->dispatch($request);

        self::assertSame($expectedStatus, $response->statusCode, $name . ' member arm drifted');
        $body = json_decode($response->body, true);
        self::assertIsArray($body);
        // Gate refusals always carry a `code` key; no handler body does. Its
        // absence is what proves the member arm reached the handler and did
        // not merely get a different refusal back.
        self::assertArrayNotHasKey('code', $body, $name . ' member arm never reached the handler body');

        if ($expectResolution) {
            self::assertNotCount(0, $resolved->getArrayCopy(), $name . ' member arm resolved no manager');
        }
    }

    public function testHiddenChannelsAreAbsenceOnTheMemberRail(): void
    {
        $channels = $this->createMock(ChannelManager::class);
        $channels->method('getChannel')->willReturnMap([
            ['c-visible', ['id' => 'c-visible', 'visibility' => 'visible', 'name' => 'Watchable']],
            ['c-hidden', ['id' => 'c-hidden', 'visibility' => 'hidden', 'name' => 'Curated away']],
        ]);

        [$response] = $this->dispatchMember($channels, '/channels/c-hidden');
        self::assertSame(404, $response->statusCode);
        [$missing] = $this->dispatchMember($channels, '/channels/c-nope');
        self::assertSame(404, $missing->statusCode);
        self::assertSame($response->body, $missing->body, 'hidden must not reveal itself by answer shape');

        [$ok] = $this->dispatchMember($channels, '/channels/c-visible');
        self::assertSame(200, $ok->statusCode);
    }

    public function testGuideIsRatingCappedAndOverCapProgramsAnswerTheMissingShape(): void
    {
        $now = time();
        $guide = $this->createMock(GuideManager::class);
        $pOk = [
            'id' => 'p-ok',
            'channel_id' => 'c-1',
            'title' => 'Cartoons',
            'rating' => 'TV-Y',
            'start_time' => $now + 3600,
            'end_time' => $now + 7200,
        ];
        $pMa = [
            'id' => 'p-ma',
            'channel_id' => 'c-1',
            'title' => 'Late Film',
            'rating' => 'TV-MA',
            'start_time' => $now + 3600,
            'end_time' => $now + 7200,
        ];
        $guide->method('getProgramsForChannel')
            ->willReturnCallback(static fn (): array => [$pOk, $pMa]);
        $guide->method('getProgram')->willReturnMap([
            ['p-ok', $pOk],
            ['p-ma', $pMa],
        ]);

        $gate = $this->cappedGate(['allowedRatings' => ['TV-Y'], 'allowUnrated' => true]);

        $listRequest = new Request();
        $listRequest->method = 'GET';
        $listRequest->path = self::MEMBER_PREFIX . '/guide';
        $listRequest->userId = 'user-1';
        $listRequest->query = ['channel_id' => 'c-1'];

        $router = $this->memberRouterWithServices(['guide' => $guide, 'gate' => $gate], new ArrayObject());
        $list = $router->dispatch($listRequest);
        self::assertSame(200, $list->statusCode);
        $body = json_decode($list->body, true);
        self::assertIsArray($body);
        $titles = array_column($body['programs'], 'id');
        self::assertSame(['p-ok'], $titles, 'the cap let an over-cap program through the list rail');

        $capped = $router->dispatch($this->memberRequest('GET', '/guide/programs/p-ma'));
        self::assertSame(404, $capped->statusCode);
        $missing = $router->dispatch($this->memberRequest('GET', '/guide/programs/p-nope'));
        self::assertSame(404, $missing->statusCode);
        self::assertSame($capped->body, $missing->body, 'the cap must not confirm existence');

        $allowed = $router->dispatch($this->memberRequest('GET', '/guide/programs/p-ok'));
        self::assertSame(200, $allowed->statusCode);
    }

    public function testSeriesRuleReadIsCappedWherePolicyAllows(): void
    {
        $mkRule = static function (string $id, ?string $seriesId): array {
            return [
                'rule_id' => $id,
                'series_id' => $seriesId,
                'channel_id' => null,
                'title' => 'Rule ' . $id,
                'priority' => 5,
                'pre_padding_seconds' => 60,
                'post_padding_seconds' => 60,
                'max_recordings' => null,
                'days_ahead' => 14,
                'is_active' => true,
                'created_at' => time(),
                'updated_at' => time(),
            ];
        };
        $byId = [
            'r-ok' => $mkRule('r-ok', 's-ok'),
            'r-ma' => $mkRule('r-ma', 's-ma'),
            'r-none' => $mkRule('r-none', 's-none'),
        ];

        $rules = $this->createMock(SeriesRuleManager::class);
        $rules->method('getRules')->willReturn([$byId['r-ok'], $byId['r-ma'], $byId['r-none']]);
        $rules->method('getRule')->willReturnCallback(
            static fn (string $id): ?array => $byId[$id] ?? null,
        );

        $now = time();
        $okEpisode = [
            'id' => 'p-ok',
            'channel_id' => 'c-1',
            'title' => 'Cartoons',
            'rating' => 'TV-Y',
            'start_time' => $now + 3600,
            'end_time' => $now + 7200,
        ];
        $maEpisode = [
            'id' => 'p-ma',
            'channel_id' => 'c-1',
            'title' => 'Late Film',
            'rating' => 'TV-MA',
            'start_time' => $now + 3600,
            'end_time' => $now + 7200,
        ];
        $guide = $this->createMock(GuideManager::class);
        $guide->method('getUpcomingBySeries')->willReturnMap([
            ['s-ok', 1, [$okEpisode]],
            ['s-ma', 1, [$maEpisode]],
            ['s-none', 1, []],
        ]);

        $gate = $this->cappedGate(['allowedRatings' => ['TV-Y'], 'allowUnrated' => true]);
        $router = $this->memberRouterWithServices(
            ['guide' => $guide, 'rules' => $rules, 'gate' => $gate],
            new ArrayObject(),
        );

        $list = $router->dispatch($this->memberRequest('GET', '/series-rules'));
        self::assertSame(200, $list->statusCode);
        $body = json_decode($list->body, true);
        self::assertIsArray($body);
        self::assertSame(
            ['r-ok', 'r-none'],
            array_column($body['rules'], 'rule_id'),
            'the cap let an over-cap rule through the list rail',
        );

        $hidden = $router->dispatch($this->memberRequest('GET', '/series-rules/r-ma'));
        self::assertSame(404, $hidden->statusCode);
        $missing = $router->dispatch($this->memberRequest('GET', '/series-rules/r-nope'));
        self::assertSame(404, $missing->statusCode);
        self::assertSame($hidden->body, $missing->body, 'the cap must not confirm existence');

        $allowed = $router->dispatch($this->memberRequest('GET', '/series-rules/r-ok'));
        self::assertSame(200, $allowed->statusCode);
    }

    public function testRecordingVisibilityIsOwnPlusSystemAndNeverAnotherMember(): void
    {
        $recorder = $this->createMock(Recorder::class);
        $mkRow = static function (string $id, ?string $owner, string $title): array {
            return [
                'id' => $id,
                'recording_id' => $id,
                'title' => $title,
                'user_id' => $owner,
                'status' => 'completed',
                'media_item_id' => null,
                'storage_path' => '/rec/' . $id . '.mkv',
                'program_id' => null,
                'start_time' => time() - 10,
            ];
        };
        $rSystem = $mkRow('r-1', null, 'System');
        $rMine = $mkRow('r-2', 'user-1', 'Mine');
        $rYours = $mkRow('r-3', 'user-2', 'Yours');
        $recorder->method('getAllRecordings')->willReturn([$rSystem, $rMine, $rYours]);
        $recorder->method('getRecording')->willReturnMap([
            ['r-2', $rMine],
            ['r-3', $rYours],
        ]);

        $router = $this->memberRouterWithServices(['recorder' => $recorder], new ArrayObject());

        $list = $router->dispatch($this->memberRequest('GET', '/recordings'));
        self::assertSame(200, $list->statusCode);
        $body = json_decode($list->body, true);
        self::assertIsArray($body);
        self::assertSame(['r-1', 'r-2'], array_column($body['recordings'], 'id'), 'visibility law drifted');

        $mine = $router->dispatch($this->memberRequest('GET', '/recordings/r-2'));
        self::assertSame(200, $mine->statusCode);

        $foreign = $router->dispatch($this->memberRequest('GET', '/recordings/r-3'));
        self::assertSame(404, $foreign->statusCode);
        $absent = $router->dispatch($this->memberRequest('GET', '/recordings/r-nope'));
        self::assertSame(404, $absent->statusCode);
        self::assertSame($foreign->body, $absent->body, 'a foreign recording must be absence');
    }

    public function testPlayOfLibraryLinkedRecordingMintsTheMediaStreamPath(): void
    {
        $recorder = $this->recorderWith([
            'id' => 'r-link', 'recording_id' => 'r-link', 'user_id' => null, 'status' => 'completed',
            'media_item_id' => 'm-9', 'storage_path' => '/rec/r-link.mkv', 'program_id' => null,
        ]);
        $router = $this->memberRouterWithServices(['recorder' => $recorder], new ArrayObject());

        $response = $router->dispatch($this->memberRequest('GET', '/recordings/r-link/play'));

        self::assertSame(200, $response->statusCode);
        $body = json_decode($response->body, true);
        self::assertIsArray($body);
        self::assertTrue($body['success']);
        self::assertSame('m-9', $body['media_item_id']);
        $url = (string) $body['stream_url'];
        self::assertStringStartsWith(
            '/media/m-9/stream?',
            $url,
            'a linked recording must play through the estate media path'
        );
        self::assertStringContainsString('sig=', $url, 'the minted URL must carry the signature');
    }

    public function testPlayOfCompletedUnlinkedRecordingMintsTheDvrByteRoute(): void
    {
        $recorder = $this->recorderWith([
            'id' => 'r-dvr', 'recording_id' => 'r-dvr', 'user_id' => null, 'status' => 'completed',
            'media_item_id' => null, 'storage_path' => '/rec/r-dvr.mkv', 'program_id' => null,
        ]);
        $router = $this->memberRouterWithServices(['recorder' => $recorder], new ArrayObject());

        $response = $router->dispatch($this->memberRequest('GET', '/recordings/r-dvr/play'));

        self::assertSame(200, $response->statusCode);
        $body = json_decode($response->body, true);
        self::assertIsArray($body);
        self::assertNull($body['media_item_id']);
        self::assertStringStartsWith('/livetv/recording/r-dvr/stream?', (string) $body['stream_url']);
        self::assertStringContainsString('sig=', (string) $body['stream_url']);
    }

    public function testPlayAnswersNotReadyForIncompleteAndUnseekableStates(): void
    {
        $scheduled = $this->recorderWith([
            'id' => 'r-sched', 'recording_id' => 'r-sched', 'user_id' => null, 'status' => 'scheduled',
            'media_item_id' => null, 'storage_path' => null, 'program_id' => null,
        ]);
        $router = $this->memberRouterWithServices(['recorder' => $scheduled], new ArrayObject());
        $response = $router->dispatch($this->memberRequest('GET', '/recordings/r-sched/play'));
        self::assertSame(409, $response->statusCode);
        $body = json_decode($response->body, true);
        self::assertIsArray($body);
        self::assertSame('Recording is not ready yet', $body['message']);

        $barer = $this->recorderWith([
            'id' => 'r-bare', 'recording_id' => 'r-bare', 'user_id' => null, 'status' => 'completed',
            'media_item_id' => null, 'storage_path' => null, 'program_id' => null,
        ]);
        $router = $this->memberRouterWithServices(['recorder' => $barer], new ArrayObject());
        $bare = $router->dispatch($this->memberRequest('GET', '/recordings/r-bare/play'));
        self::assertSame(409, $bare->statusCode);
    }

    public function testPlayOfForeignRecordingIsAbsenceNotRefusal(): void
    {
        $recorder = $this->recorderWith([
            'id' => 'r-f', 'recording_id' => 'r-f', 'user_id' => 'user-2', 'status' => 'completed',
            'media_item_id' => 'm-x', 'storage_path' => '/rec/r-f.mkv', 'program_id' => null,
        ]);
        $router = $this->memberRouterWithServices(['recorder' => $recorder], new ArrayObject());

        $response = $router->dispatch($this->memberRequest('GET', '/recordings/r-f/play'));

        self::assertSame(404, $response->statusCode);
        $body = json_decode($response->body, true);
        self::assertIsArray($body);
        self::assertSame('Recording not found', $body['message']);
    }

    public function testLoaderResolutionFailureRegistersNoEndpointsAndOnlyLogs(): void
    {
        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->willReturnCallback(
            static fn (string $id): never => throw new RuntimeException('probe-controller-unavailable'),
        );

        $this->assertLoaderRegistersNothingAndLogs($container, 'probe-controller-unavailable');
    }

    public function testLoaderWithNullContainerRegistersNothing(): void
    {
        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->willReturnCallback(
            static fn (string $id): never => throw new RuntimeException('probe-must-not-be-consulted'),
        );

        $router = new Router($container);
        $app = (new ReflectionClass(Application::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(Application::class, 'container'))->setValue($app, null);
        (new ReflectionProperty(Application::class, 'router'))->setValue($app, $router);
        (new ReflectionMethod(Application::class, 'loadLiveTvMemberRoutes'))->invoke($app);

        $found = [];
        foreach ($router->getRoutes() as $entries) {
            foreach ($entries as $entry) {
                if (str_starts_with((string) $entry['path'], self::MEMBER_PREFIX)) {
                    $found[] = (string) $entry['path'];
                }
            }
        }

        self::assertSame([], $found, 'the no-container guard registered member routes');
    }

    // -------------------------------------------------------------------------
    // Harness
    // -------------------------------------------------------------------------

    /**
     * A Router populated by the REAL member loader, with the controller's
     * container side recording every manager lookup so refusals can be proven
     * inert. Empty service set ⇒ default-empty manager mocks (the unconfigured
     * no-cap posture).
     */
    private function memberRouter(ArrayObject $resolved): Router
    {
        return $this->memberRouterWithServices([], $resolved);
    }

    /**
     * @param array<string, object> $services keys: channels, guide, recorder, rules, gate
     */
    private function memberRouterWithServices(array $services, ArrayObject $resolved): Router
    {
        $managers = [
            ChannelManager::class => $services['channels'] ?? $this->createMock(ChannelManager::class),
            GuideManager::class => $services['guide'] ?? $this->createMock(GuideManager::class),
            Recorder::class => $services['recorder'] ?? $this->createMock(Recorder::class),
            SeriesRuleManager::class => $services['rules'] ?? $this->createMock(SeriesRuleManager::class),
        ];
        if (isset($services['gate'])) {
            $managers[RatingGate::class] = $services['gate'];
        }

        $controller = new LiveTvController($this->recordingContainer($managers, $resolved));

        $loader = $this->createMock(ContainerInterface::class);
        $loader->method('get')->willReturnCallback(
            static fn (string $id): mixed => match ($id) {
                LiveTvController::class => $controller,
                default => throw new RuntimeException('probe-unexpected-' . $id),
            },
        );

        $router = new Router($loader);
        $this->driveLoadLiveTvMemberRoutes($loader, $router);

        return $router;
    }

    /**
     * Both groups on ONE router — the coexistence surface.
     */
    private function bothGroupsRouter(AdminMiddleware $adminMiddleware, ArrayObject $resolved): Router
    {
        $managers = [
            ChannelManager::class => $this->createMock(ChannelManager::class),
            GuideManager::class => $this->createMock(GuideManager::class),
            Recorder::class => $this->createMock(Recorder::class),
        ];

        $member = new LiveTvController($this->recordingContainer($managers, $resolved));
        $admin = new AdminLiveTvController($this->recordingContainer($managers, $resolved));

        $loader = $this->createMock(ContainerInterface::class);
        $loader->method('get')->willReturnCallback(
            static fn (string $id): mixed => match ($id) {
                LiveTvController::class => $member,
                AdminLiveTvController::class => $admin,
                AdminMiddleware::class => $adminMiddleware,
                default => throw new RuntimeException('probe-unexpected-' . $id),
            },
        );

        $router = new Router($loader);
        $this->driveLoadLiveTvMemberRoutes($loader, $router);

        $app = (new ReflectionClass(Application::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(Application::class, 'container'))->setValue($app, $loader);
        (new ReflectionProperty(Application::class, 'router'))->setValue($app, $router);
        (new ReflectionMethod(Application::class, 'loadLiveTvAdminRoutes'))->invoke($app);

        return $router;
    }

    private function driveLoadLiveTvMemberRoutes(ContainerInterface $container, Router $router): void
    {
        $app = (new ReflectionClass(Application::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(Application::class, 'container'))->setValue($app, $container);
        (new ReflectionProperty(Application::class, 'router'))->setValue($app, $router);

        (new ReflectionMethod(Application::class, 'loadLiveTvMemberRoutes'))->invoke($app);
    }

    /**
     * @return array{0: Response, 1: Router}
     */
    private function dispatchMember(ChannelManager $channels, string $suffix): array
    {
        $resolved = new ArrayObject();
        $router = $this->memberRouterWithServices(['channels' => $channels], $resolved);
        $response = $router->dispatch($this->memberRequest('GET', $suffix));

        return [$response, $router];
    }

    private function memberRequest(string $verb, string $suffix): Request
    {
        $request = new Request();
        $request->method = $verb;
        $request->path = self::MEMBER_PREFIX . $suffix;
        $request->userId = 'user-1';

        return $request;
    }

    /**
     * @param array<string, mixed> $recording
     */
    private function recorderWith(array $recording): Recorder
    {
        $recorder = $this->createMock(Recorder::class);
        $recorder->method('getRecording')->willReturnCallback(
            static fn (string $id): ?array => $id === ($recording['id'] ?? '') ? $recording : null,
        );

        return $recorder;
    }

    /**
     * A real gate: non-admin account (users=null skips the admin arm), the
     * active profile carries the given cap. Item lookups default to no
     * effective ratings (the genuinely-unrated arm never fires here — programs
     * carry their own rating column).
     *
     * @param array{allowedRatings: list<string>, allowUnrated: bool} $filter
     */
    private function cappedGate(array $filter): RatingGate
    {
        $profiles = $this->createMock(UserProfileManager::class);
        $profiles->method('getActiveRatingFilter')->willReturn($filter);

        return new RatingGate($this->createMock(ItemRepository::class), $profiles);
    }

    /**
     * @param array<class-string, object> $services
     */
    private function recordingContainer(array $services, ArrayObject $resolved): ContainerInterface
    {
        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->willReturnCallback(
            static function (string $id) use ($services, $resolved): mixed {
                $resolved->append($id);

                return $services[$id] ?? null;
            },
        );

        return $container;
    }

    private function userRepository(): UserRepository
    {
        $users = $this->createMock(UserRepository::class);
        $users->method('findAdminById')->willReturnCallback(
            static fn (string $id): ?array => $id === 'admin-1'
                ? ['id' => 'admin-1', 'username' => 'admin', 'is_admin' => 1]
                : null,
        );

        return $users;
    }

    private function assertLoaderRegistersNothingAndLogs(ContainerInterface $container, string $needle): void
    {
        $logDir = sys_get_temp_dir() . '/phlix-exec37-livetvmember-' . uniqid('', true);
        mkdir($logDir, 0775, true);
        $logFile = $logDir . '/channel.log';
        file_put_contents(
            $logDir . '/logger.php',
            "<?php\nreturn [\n"
            . "    'default' => 'file',\n"
            . "    'handlers' => [\n"
            . "        'file' => [\n"
            . "            'type' => 'stream',\n"
            . "            'path' => " . var_export($logFile, true) . ",\n"
            . "            'level' => 'debug',\n"
            . "        ],\n"
            . "    ],\n"
            . "];\n",
        );
        LoggerFactory::reset();
        LoggerFactory::init($logDir . '/logger.php');

        try {
            $router = new Router($container);
            $this->driveLoadLiveTvMemberRoutes($container, $router);
            $log = (string) file_get_contents($logFile);
        } finally {
            LoggerFactory::reset();
            // Boundary law (tests/bootstrap.php): a file that resets the factory
            // restores the configured state — never leave it bare for the next file.
            LoggerFactory::init(__DIR__ . '/../../../config/logger.php');
            foreach ([$logFile, $logDir . '/logger.php'] as $scratch) {
                if (is_file($scratch)) {
                    unlink($scratch);
                }
            }
            @rmdir($logDir);
        }

        foreach ($router->getRoutes() as $entries) {
            foreach ($entries as $entry) {
                self::assertFalse(
                    str_starts_with((string) $entry['path'], self::MEMBER_PREFIX),
                    'the loader registered ' . $entry['path'] . ' despite a swallowed Throwable',
                );
            }
        }

        self::assertStringContainsString(
            'routes: member LiveTV endpoints not registered: ' . $needle,
            $log,
            'the loader catch must log the failure — logged, never silent (M8)',
        );
    }

    public function testTheRouterDispatchPathIsProvenAgainstTheRealMiddleware(): void
    {
        // The identity pin proves the SAME instance is on every entry; this leg
        // proves that instance is the one actually answering — an anonymous
        // probe on the registration table must not fall through to a handler
        // 404 (the distinction only exists because Router::dispatch runs the
        // middleware chain; pin it, per the family's behavioural contract).
        $resolved = new ArrayObject();
        $router = $this->memberRouter($resolved);

        $request = new Request();
        $request->method = 'GET';
        $request->path = self::MEMBER_PREFIX . '/guide';
        $request->userId = '';

        $response = $router->dispatch($request);

        self::assertSame(401, $response->statusCode);
        self::assertSame([], $resolved->getArrayCopy());
    }
}
