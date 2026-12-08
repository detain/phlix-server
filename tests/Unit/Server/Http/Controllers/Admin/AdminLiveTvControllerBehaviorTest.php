<?php

/**
 * Phlix media server component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Http\Controllers\Admin;

use ArrayObject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Phlix\LiveTv\LiveTvManager;
use Phlix\LiveTv\Recorder;
use Phlix\LiveTv\Recording\SeriesRuleManager;
use Phlix\Server\Http\Controllers\Admin\AdminLiveTvController;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\Response;
use Psr\Container\ContainerInterface;

/**
 * S-http-13 (phlix-server-http-016) — behavioural pins for the parsing,
 * destructive and transport seams of {@see AdminLiveTvController}.
 *
 * Companion to `AdminLiveTvControllerAdminGateIsStructuralTest` (the gate) and
 * `AdminLiveTvControllerErrorEnvelopeTest` (the post-S-http-10 flat error
 * envelope). This file owns the per-action contracts the finding named:
 *
 *  - `createRecording` normalisation: numeric-string window bounds are cast to
 *    int, untrusted `program_id`/`priority`/`title` fall back to null /
 *    {@see Recorder::PRIORITY_NORMAL} / 'Untitled Recording' — the acting
 *    identity rides last as `user_id` (S-server-once-37b: HTTP-started rows
 *    carry their owner; a session without one stamps null) — and the whole
 *    required-field validation answers BEFORE the Recorder is even resolved.
 *  - `createSeriesRule` option whitelist: only `title` (string) and the five
 *    integer knobs are forwarded, and only when their types are exact — a
 *    stringified number never reaches the manager.
 *  - `delete*` destructive arms: the manager-side delete fires exactly once
 *    for a known target and NEVER for an unknown one; falsy results map to 404.
 *  - `updateTuner` driver-config merge: the HTTP layer is transport-only — the
 *    request body is forwarded to `LiveTvManager::updateTuner()` verbatim
 *    (manager owns coercion), the reply echoes the RE-FETCHED row, and the
 *    pre-update row is the fallback if the refetch vanishes.
 *
 * 4xx bodies here pin the S-http-10 flat envelope keys (`error, success,
 * message`, no `detail` for validation errors) rather than the superseded
 * shape, so the prereq ordering is visible in the assertions themselves.
 */
final class AdminLiveTvControllerBehaviorTest extends TestCase
{
    public function testCreateRecordingCastsNumericWindowAndForwardsTrustedFields(): void
    {
        $recorder = $this->createMock(Recorder::class);
        $recorder
            ->expects(self::once())
            ->method('scheduleRecording')
            ->with(self::callback(static function (array $payload): bool {
                return $payload === [
                    'channel_id' => 'c-9',
                    'start_time' => 100,
                    'end_time' => 200,
                    'title' => 'Movie Night',
                    'program_id' => 'pg-3',
                    'priority' => 8,
                    'user_id' => 'admin-1',
                ];
            }))
            ->willReturn(['id' => 'rec-9']);

        $response = $this->controllerWith([Recorder::class => $recorder])
            ->createRecording(
                $this->post([
                    'channel_id' => 'c-9',
                    'start_time' => '100',
                    'end_time' => '200',
                    'title' => 'Movie Night',
                    'program_id' => 'pg-3',
                    'priority' => 8,
                ], 'admin-1'),
                [],
            );

        self::assertSame(200, $response->statusCode);
        $body = $this->body($response);
        self::assertSame(['success', 'recording'], array_keys($body));
        self::assertTrue($body['success']);
        self::assertSame(['id' => 'rec-9'], $body['recording']);
    }

    public function testCreateRecordingDefaultsEveryUntrustedField(): void
    {
        $recorder = $this->createMock(Recorder::class);
        $recorder
            ->expects(self::once())
            ->method('scheduleRecording')
            ->with(self::callback(static function (array $payload): bool {
                return $payload === [
                    'channel_id' => 'c-1',
                    'start_time' => 5,
                    'end_time' => 7,
                    'title' => 'Untitled Recording',
                    'program_id' => null,
                    'priority' => Recorder::PRIORITY_NORMAL,
                    'user_id' => null,
                ];
            }))
            ->willReturn([]);

        $response = $this->controllerWith([Recorder::class => $recorder])
            ->createRecording(
                $this->post([
                    'channel_id' => 'c-1',
                    'start_time' => 5.5,
                    'end_time' => 7,
                    'title' => 42,
                    'program_id' => 11,
                    'priority' => 'high',
                ]),
                [],
            );

        self::assertSame(200, $response->statusCode);
    }

    /**
     * @return array<string, array{0: array<array-key, mixed>}>
     */
    public static function createRecordingRejectionProvider(): array
    {
        return [
            'empty body' => [[]],
            'blank channel id' => [['channel_id' => '', 'start_time' => 1, 'end_time' => 2]],
            'non-string channel id' => [['channel_id' => 7, 'start_time' => 1, 'end_time' => 2]],
            'non-numeric start' => [['channel_id' => 'c', 'start_time' => 'soon', 'end_time' => 2]],
            'missing end' => [['channel_id' => 'c', 'start_time' => 1]],
        ];
    }

    #[DataProvider('createRecordingRejectionProvider')]
    public function testCreateRecordingRejectsMissingRequiredFieldsBeforeTouchingTheRecorder(
        array $body,
    ): void {
        $resolved = new ArrayObject();
        $recorder = $this->createMock(Recorder::class);
        $recorder->expects(self::never())->method('scheduleRecording');

        $response = $this->controllerWith([Recorder::class => $recorder], $resolved)
            ->createRecording($this->post($body), []);

        self::assertSame(400, $response->statusCode);
        $decoded = $this->body($response);
        self::assertSame(['error', 'success', 'message'], array_keys($decoded));
        self::assertSame('channel_id, start_time, and end_time are required', $decoded['error']);
        self::assertArrayNotHasKey('detail', $decoded);
        self::assertSame([], $resolved->getArrayCopy(), 'validation must answer before the container is touched');
    }

    public function testCreateSeriesRuleForwardsOnlyExactTypedOptions(): void
    {
        $manager = $this->createMock(SeriesRuleManager::class);
        $manager
            ->expects(self::once())
            ->method('createRule')
            ->with(
                'st-trek',
                'c-2',
                self::callback(static function (array $options): bool {
                    return $options === [
                        'title' => 'Star Trek',
                        'priority' => 8,
                        'post_padding_seconds' => 300,
                    ];
                }),
            )
            ->willReturn(['id' => 'rule-1']);

        $response = $this->controllerWith([SeriesRuleManager::class => $manager])
            ->createSeriesRule(
                $this->post([
                    'series_id' => 'st-trek',
                    'channel_id' => 'c-2',
                    'title' => 'Star Trek',
                    'priority' => 8,
                    'pre_padding_seconds' => '10',
                    'post_padding_seconds' => 300,
                    'days_ahead' => '7',
                    'unrelated' => 'x',
                ]),
                [],
            );

        self::assertSame(200, $response->statusCode);
        $body = $this->body($response);
        self::assertSame(['success', 'rule'], array_keys($body));
        self::assertSame(['id' => 'rule-1'], $body['rule']);
    }

    public function testCreateSeriesRuleDefaultsTitleAndDropsNonStringTitle(): void
    {
        $absent = $this->createMock(SeriesRuleManager::class);
        $absent
            ->expects(self::once())
            ->method('createRule')
            ->with('s', 'c', ['title' => 'Series Recording'])
            ->willReturn([]);
        self::assertSame(200, $this->controllerWith([SeriesRuleManager::class => $absent])
            ->createSeriesRule($this->post(['series_id' => 's', 'channel_id' => 'c']), [])
            ->statusCode);

        $junkTitle = $this->createMock(SeriesRuleManager::class);
        $junkTitle
            ->expects(self::once())
            ->method('createRule')
            ->with('s', 'c', [])
            ->willReturn([]);
        self::assertSame(200, $this->controllerWith([SeriesRuleManager::class => $junkTitle])
            ->createSeriesRule($this->post(['series_id' => 's', 'channel_id' => 'c', 'title' => 42]), [])
            ->statusCode);
    }

    /**
     * @return array<string, array{0: array}>
     */
    public static function createSeriesRuleRejectionProvider(): array
    {
        return [
            'empty body' => [[]],
            'blank series id' => [['series_id' => '', 'channel_id' => 'c']],
            'missing channel id' => [['series_id' => 's']],
            'non-string channel id' => [['series_id' => 's', 'channel_id' => 3]],
        ];
    }

    #[DataProvider('createSeriesRuleRejectionProvider')]
    public function testCreateSeriesRuleRequiresBothIdentifiersBeforeTheManager(array $body): void
    {
        $resolved = new ArrayObject();
        $manager = $this->createMock(SeriesRuleManager::class);
        $manager->expects(self::never())->method('createRule');

        $response = $this->controllerWith([SeriesRuleManager::class => $manager], $resolved)
            ->createSeriesRule($this->post($body), []);

        self::assertSame(400, $response->statusCode);
        $decoded = $this->body($response);
        self::assertSame(['error', 'success', 'message'], array_keys($decoded));
        self::assertSame('series_id and channel_id are required', $decoded['error']);
        self::assertSame([], $resolved->getArrayCopy());
    }

    public function testDeleteRecordingFiresTheDestructiveArmExactlyOnce(): void
    {
        $recorder = $this->createMock(Recorder::class);
        $recorder->expects(self::once())->method('deleteRecording')->with('rec-1')->willReturn(true);

        $response = $this->controllerWith([Recorder::class => $recorder])
            ->deleteRecording(new Request(), ['id' => 'rec-1']);

        self::assertSame(200, $response->statusCode);
        self::assertSame(['success'], array_keys($this->body($response)));
    }

    public function testDeleteRecordingMapsFalsyResultToFourOhFourEnvelope(): void
    {
        $recorder = $this->createMock(Recorder::class);
        $recorder->expects(self::once())->method('deleteRecording')->with('nope')->willReturn(false);

        $response = $this->controllerWith([Recorder::class => $recorder])
            ->deleteRecording(new Request(), ['id' => 'nope']);

        self::assertSame(404, $response->statusCode);
        $decoded = $this->body($response);
        self::assertSame(['error', 'success', 'message'], array_keys($decoded));
        self::assertSame('Recording not found', $decoded['error']);
    }

    public function testDeleteRecordingMissingIdShortCircuitsTheContainer(): void
    {
        $resolved = new ArrayObject();
        $recorder = $this->createMock(Recorder::class);
        $recorder->expects(self::never())->method('deleteRecording');

        $response = $this->controllerWith([Recorder::class => $recorder], $resolved)
            ->deleteRecording(new Request(), ['id' => '']);

        self::assertSame(400, $response->statusCode);
        self::assertSame('Missing recording ID', $this->body($response)['error']);
        self::assertSame([], $resolved->getArrayCopy());
    }

    public function testDeleteTunerDeletesOnlyKnownTuners(): void
    {
        $manager = $this->createMock(LiveTvManager::class);
        $manager->method('getTuner')->with('t-1')->willReturn(['id' => 't-1']);
        $manager->expects(self::once())->method('deleteTuner')->with('t-1');

        $response = $this->controllerWith([LiveTvManager::class => $manager])
            ->deleteTuner(new Request(), ['id' => 't-1']);

        self::assertSame(200, $response->statusCode);
        self::assertTrue($this->body($response)['success']);
    }

    public function testDeleteTunerRefusesUnknownTunerWithoutDeleting(): void
    {
        $manager = $this->createMock(LiveTvManager::class);
        $manager->method('getTuner')->willReturn(null);
        $manager->expects(self::never())->method('deleteTuner');

        $response = $this->controllerWith([LiveTvManager::class => $manager])
            ->deleteTuner(new Request(), ['id' => 'ghost']);

        self::assertSame(404, $response->statusCode);
        self::assertSame('Tuner not found', $this->body($response)['error']);
    }

    public function testDeleteSeriesRuleArms(): void
    {
        $known = $this->createMock(SeriesRuleManager::class);
        $known->expects(self::once())->method('deleteRule')->with('rule-1')->willReturn(true);
        self::assertSame(
            200,
            $this->controllerWith([SeriesRuleManager::class => $known])
                ->deleteSeriesRule(new Request(), ['id' => 'rule-1'])
                ->statusCode,
        );

        $unknown = $this->createMock(SeriesRuleManager::class);
        $unknown->method('deleteRule')->willReturn(false);
        $response = $this->controllerWith([SeriesRuleManager::class => $unknown])
            ->deleteSeriesRule(new Request(), ['id' => 'ghost']);
        self::assertSame(404, $response->statusCode);
        $decoded = $this->body($response);
        self::assertSame(['error', 'success', 'message'], array_keys($decoded));
        self::assertSame('Series rule not found', $decoded['error']);

        $resolved = new ArrayObject();
        $absentId = $this->createMock(SeriesRuleManager::class);
        $absentId->expects(self::never())->method('deleteRule');
        $rejected = $this->controllerWith([SeriesRuleManager::class => $absentId], $resolved)
            ->deleteSeriesRule(new Request(), ['id' => '']);
        self::assertSame(400, $rejected->statusCode);
        self::assertSame('Missing rule ID', $this->body($rejected)['error']);
        self::assertSame([], $resolved->getArrayCopy());
    }

    public function testUpdateTunerForwardsBodyVerbatimAndEchoesRefreshedRow(): void
    {
        $store = ['t-1' => ['id' => 't-1', 'name' => 'old', 'enabled' => true]];
        $manager = $this->createMock(LiveTvManager::class);
        $manager->method('getTuner')->willReturnCallback(
            function (string $id) use (&$store): ?array {
                return $store[$id] ?? null;
            },
        );
        $manager
            ->expects(self::once())
            ->method('updateTuner')
            ->with(self::callback(static fn (string $id): bool => $id === 't-1'), self::callback(
                function (array $fields) use (&$store): bool {
                    // HTTP layer is transport-only: the body arrives untouched,
                    // including keys the manager will reject or coerce itself.
                    $ok = $fields === ['name' => 'new', 'driver' => 'hdhomerun', 'url' => 'http://evil/'];
                    $store['t-1'] = array_merge($store['t-1'], ['name' => 'new']);

                    return $ok;
                },
            ))
            ->willReturn(true);

        $response = $this->controllerWith([LiveTvManager::class => $manager])
            ->updateTuner(
                $this->put(['name' => 'new', 'driver' => 'hdhomerun', 'url' => 'http://evil/']),
                ['id' => 't-1'],
            );

        self::assertSame(200, $response->statusCode);
        $body = $this->body($response);
        self::assertSame(['success', 'tuner'], array_keys($body));
        self::assertSame(['id' => 't-1', 'name' => 'new', 'enabled' => true], $body['tuner']);
    }

    public function testUpdateTunerFallsBackToTheOriginalRowWhenTheRefetchVanishes(): void
    {
        $original = ['id' => 't-1', 'name' => 'old'];
        $calls = 0;
        $manager = $this->createMock(LiveTvManager::class);
        $manager->method('getTuner')->willReturnCallback(
            static function (string $id) use (&$calls, $original): ?array {
                $calls++;

                return $calls === 1 ? $original : null;
            },
        );
        $manager->method('updateTuner')->willReturn(true);

        $response = $this->controllerWith([LiveTvManager::class => $manager])
            ->updateTuner($this->put(['name' => 'new']), ['id' => 't-1']);

        self::assertSame(200, $response->statusCode);
        self::assertSame($original, $this->body($response)['tuner']);
    }

    public function testUpdateTunerRefusesUnknownTunerWithoutWriting(): void
    {
        $resolved = new ArrayObject();
        $manager = $this->createMock(LiveTvManager::class);
        $manager->method('getTuner')->willReturn(null);
        $manager->expects(self::never())->method('updateTuner');

        $response = $this->controllerWith([LiveTvManager::class => $manager], $resolved)
            ->updateTuner($this->put(['name' => 'x']), ['id' => 'ghost']);

        self::assertSame(404, $response->statusCode);
        self::assertSame('Tuner not found', $this->body($response)['error']);
        self::assertSame([LiveTvManager::class], $resolved->getArrayCopy());
    }

    public function testUpdateSeriesRuleForwardsBodyAndRefusesUnknownRule(): void
    {
        $known = $this->createMock(SeriesRuleManager::class);
        $known->expects(self::once())->method('updateRule')->with('rule-2', ['max_recordings' => 4])
            ->willReturn(['id' => 'rule-2', 'max_recordings' => 4]);
        $ok = $this->controllerWith([SeriesRuleManager::class => $known])
            ->updateSeriesRule($this->put(['max_recordings' => 4]), ['id' => 'rule-2']);
        self::assertSame(200, $ok->statusCode);
        self::assertSame(['success', 'rule'], array_keys($this->body($ok)));

        $ghost = $this->createMock(SeriesRuleManager::class);
        $ghost->method('updateRule')->willReturn(null);
        $missing = $this->controllerWith([SeriesRuleManager::class => $ghost])
            ->updateSeriesRule($this->put(['max_recordings' => 4]), ['id' => 'ghost']);
        self::assertSame(404, $missing->statusCode);
        $decoded = $this->body($missing);
        self::assertSame(['error', 'success', 'message'], array_keys($decoded));
        self::assertSame('Series rule not found', $decoded['error']);
    }

    /**
     * phlix-server-stream-015: streamChannel is a test probe with no later
     * stopTuning() caller, so it must arm the manager's auto-release deadline
     * on every tune — the TTL constant travels as the third argument, and the
     * reply stays the 302 redirect to the probe's stream URL.
     */
    public function testStreamChannelArmsProbeAutoReleaseDeadline(): void
    {
        $manager = $this->createMock(LiveTvManager::class);
        $manager
            ->expects(self::once())
            ->method('tuneToChannel')
            ->with('ch-7', null, LiveTvManager::PROBE_TUNE_TTL_SECONDS)
            ->willReturn([
                'id' => 'tr-1',
                'channel_id' => 'ch-7',
                'tuner_id' => 'hdhr_t1',
                'started_at' => 1000,
                'stream_url' => 'http://provider.example/live/1.ts',
                'expires_at' => 1060,
            ]);

        $response = $this->controllerWith([LiveTvManager::class => $manager])
            ->streamChannel(new Request(), ['id' => 'ch-7']);

        self::assertSame(302, $response->statusCode);
    }

    /**
     * @param array<class-string, object> $services
     */
    private function controllerWith(array $services, ?ArrayObject $resolved = null): AdminLiveTvController
    {
        $sink = $resolved ?? new ArrayObject();

        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->willReturnCallback(
            static function (string $id) use ($services, $sink): mixed {
                $sink->append($id);

                return $services[$id] ?? null;
            },
        );

        return new AdminLiveTvController($container);
    }

    /**
     * @param array<array-key, mixed> $body
     */
    private function post(array $body, ?string $userId = null): Request
    {
        $request = new Request();
        $request->method = 'POST';
        $request->body = $body;
        $request->userId = $userId;

        return $request;
    }

    /**
     * @param array<array-key, mixed> $body
     */
    private function put(array $body): Request
    {
        $request = new Request();
        $request->method = 'PUT';
        $request->body = $body;

        return $request;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function body(Response $response): array
    {
        $decoded = json_decode($response->body, true);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
