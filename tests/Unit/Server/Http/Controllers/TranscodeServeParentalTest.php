<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Http\Controllers;

use Phlix\Auth\UserProfileManager;
use Phlix\Auth\UserRepository;
use Phlix\Media\Library\ItemRepository;
use Phlix\Media\Library\RatingGate;
use Phlix\Media\Streaming\HlsStreamer;
use Phlix\Media\Streaming\QualitySelector;
use Phlix\Media\Transcoding\TranscodeManager;
use Phlix\Server\Http\Controllers\DashController;
use Phlix\Server\Http\Controllers\HlsController;
use Phlix\Server\Http\Request;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Serve-time parental re-check for the HLS/DASH file servers (Finding 1b,
 * defense-in-depth). Even with a valid (leaked/replayed) signed URL, a capped
 * session must not reach an over-cap job's bytes: the controller maps the job
 * back to its media item and 404s BEFORE producing/serving any segment. The
 * owner / un-capped / unauthenticated request is never gated.
 */
class TranscodeServeParentalTest extends TestCase
{
    private string $segmentDir;

    #[\Override]
    protected function setUp(): void
    {
        $this->segmentDir = sys_get_temp_dir() . '/phlix_serveparental_' . uniqid();
        mkdir($this->segmentDir, 0755, true);
        // S-http-004: the over-cap verdict memo is a per-WORKER trait static, so it
        // outlives one test in a shared PHPUnit process. Clear both rails' copies
        // before every case so no test inherits another's verdict.
        $this->resetOverCapMemos();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->resetOverCapMemos();
        $this->rrmdir($this->segmentDir);
    }

    /**
     * Empty the serve-time over-cap memo on both controllers that use the trait.
     * A trait static is copied into EACH using class, so both copies are reset.
     */
    private function resetOverCapMemos(): void
    {
        foreach ([HlsController::class, DashController::class] as $class) {
            $prop = new ReflectionProperty($class, 'overCapVerdictMemo');
            $prop->setValue(null, []);
        }
    }

    /**
     * A gate whose ItemRepository COUNTS every effectiveContentRatingsForIds()
     * call — the DB walk this step memoises. With a string media id, isAllowed()
     * runs that method on the request path; the counter is the conviction.
     *
     * @param array{allowedRatings: list<string>, allowUnrated: bool}|null $filter
     * @param array<string, string|null> $effective id => effective rating
     * @param int                        $ratingWalks out: number of DB walks issued
     * @param-out int $ratingWalks
     */
    private function countingGate(
        ?array $filter,
        array $effective,
        bool $isAdmin,
        ?int &$ratingWalks
    ): RatingGate {
        $ratingWalks = 0;
        $items = $this->createMock(ItemRepository::class);
        $items->method('effectiveContentRatingsForIds')->willReturnCallback(
            static function (array $ids) use ($effective, &$ratingWalks): array {
                $ratingWalks++;
                $out = [];
                foreach ($ids as $id) {
                    $out[$id] = $effective[$id] ?? null;
                }
                return $out;
            }
        );
        $pm = $this->createMock(UserProfileManager::class);
        $pm->method('getActiveRatingFilter')->willReturn($filter);
        $users = $this->createMock(UserRepository::class);
        $users->method('findById')->willReturn(['id' => 'u1', 'is_admin' => $isAdmin ? 1 : 0]);

        return new RatingGate($items, $pm, $users);
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->rrmdir($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    /**
     * @param array{allowedRatings: list<string>, allowUnrated: bool}|null $filter
     * @param array<string, string|null>                                   $effective id => effective rating
     */
    private function gate(?array $filter, bool $isAdmin = false, array $effective = []): RatingGate
    {
        $items = $this->createMock(ItemRepository::class);
        $items->method('effectiveContentRatingsForIds')->willReturnCallback(
            static function (array $ids) use ($effective): array {
                $out = [];
                foreach ($ids as $id) {
                    $out[$id] = $effective[$id] ?? null;
                }
                return $out;
            }
        );
        $pm = $this->createMock(UserProfileManager::class);
        $pm->method('getActiveRatingFilter')->willReturn($filter);
        $users = $this->createMock(UserRepository::class);
        $users->method('findById')->willReturn(['id' => 'u1', 'is_admin' => $isAdmin ? 1 : 0]);

        return new RatingGate($items, $pm, $users);
    }

    /**
     * @return array{allowedRatings: list<string>, allowUnrated: bool}
     */
    private function pg13Filter(): array
    {
        return ['allowedRatings' => ['G', 'PG', 'PG-13'], 'allowUnrated' => true];
    }

    private function cappedRequest(): Request
    {
        $req = new Request();
        $req->userId = 'u1';
        return $req;
    }

    private function writeSeg(string $jobId, string $file): void
    {
        $dir = "{$this->segmentDir}/{$jobId}";
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        file_put_contents("{$dir}/{$file}", 'TSDATA');
    }

    public function testHlsServeBlocksOverCapJobBeforeProducingSegment(): void
    {
        $manager = $this->createMock(TranscodeManager::class);
        $manager->method('getJobMediaItemId')->with('ac162bda-8cd3-4125-b506-2c3508f44a6b')->willReturn('m-mature');
        // Security invariant: no segment is produced for an over-cap job.
        $manager->expects($this->never())->method('ensureSegment');

        $streamer = new HlsStreamer($this->segmentDir, 'http://localhost:8096', new QualitySelector());
        $controller = new HlsController(
            $streamer,
            $manager,
            $this->gate($this->pg13Filter(), false, ['m-mature' => 'R'])
        );

        $resp = $controller->serveFile($this->cappedRequest(), ['job_id' => 'ac162bda-8cd3-4125-b506-2c3508f44a6b', 'file' => 'seg-v1080p-00000.ts']);
        $this->assertSame(404, $resp->statusCode);
    }

    /**
     * S310 — the gate must bite on the fMP4 names too, not just `\.ts$`.
     *
     * The check runs before the filename router, so widening the router could
     * not have bypassed it by construction — but "could not by construction" is
     * an argument, and this step's whole premise is that an argument like that
     * went unchecked for four steps. Both fMP4 shapes are asserted, INIT FIRST:
     * the init is the first byte-bearing request an fMP4 client makes, so it is
     * the one a leaked signed URL would replay.
     *
     * `ensureSegment` is `never()`: an over-cap job must not even be encoded,
     * which is the security invariant, not merely the 404.
     */
    public function testHlsServeBlocksOverCapJobForFmp4InitAndSegment(): void
    {
        foreach (['init-v1080p.m4s', 'seg-v1080p-00000.m4s'] as $file) {
            $manager = $this->createMock(TranscodeManager::class);
            $manager->method('getJobMediaItemId')->with('ac162bda-8cd3-4125-b506-2c3508f44a6b')->willReturn('m-mature');
            $manager->expects($this->never())->method('ensureSegment');

            $streamer = new HlsStreamer($this->segmentDir, 'http://localhost:8096', new QualitySelector());
            $controller = new HlsController(
                $streamer,
                $manager,
                $this->gate($this->pg13Filter(), false, ['m-mature' => 'R'])
            );

            $resp = $controller->serveFile($this->cappedRequest(), ['job_id' => 'ac162bda-8cd3-4125-b506-2c3508f44a6b', 'file' => $file]);
            $this->assertSame(404, $resp->statusCode, "{$file} must be gated");
        }
    }

    /**
     * The positive control for the case above: the SAME two fMP4 names on a
     * WITHIN-cap job do reach the producer and are served. Without this, the
     * 404s above would be satisfied just as well by a controller that refused
     * every `.m4s` — which is precisely what master did before S310.
     */
    public function testHlsServeAllowsFmp4InitAndSegmentForAWithinCapJob(): void
    {
        foreach (['init-v1080p.m4s', 'seg-v1080p-00000.m4s'] as $file) {
            $manager = $this->createMock(TranscodeManager::class);
            $manager->method('getJobMediaItemId')->with('ff7fd4a5-c000-4841-9701-9b0d6f211b82')->willReturn('m-family');
            $manager->expects($this->once())
                ->method('ensureSegment')
                ->willReturnCallback(function () use ($file): string {
                    $this->writeSeg('ff7fd4a5-c000-4841-9701-9b0d6f211b82', $file);
                    return "{$this->segmentDir}/ff7fd4a5-c000-4841-9701-9b0d6f211b82/{$file}";
                });

            $streamer = new HlsStreamer($this->segmentDir, 'http://localhost:8096', new QualitySelector());
            $controller = new HlsController(
                $streamer,
                $manager,
                $this->gate($this->pg13Filter(), false, ['m-family' => 'PG'])
            );

            $resp = $controller->serveFile($this->cappedRequest(), ['job_id' => 'ff7fd4a5-c000-4841-9701-9b0d6f211b82', 'file' => $file]);
            $this->assertSame(200, $resp->statusCode, "{$file} must be served for a within-cap job");
        }
    }

    public function testHlsServeAllowsWithinCapJob(): void
    {
        $this->writeSeg('ff7fd4a5-c000-4841-9701-9b0d6f211b82', 'master.m3u8');

        $manager = $this->createMock(TranscodeManager::class);
        $manager->method('getJobMediaItemId')->with('ff7fd4a5-c000-4841-9701-9b0d6f211b82')->willReturn('m-family');

        $streamer = new HlsStreamer($this->segmentDir, 'http://localhost:8096', new QualitySelector());
        $controller = new HlsController(
            $streamer,
            $manager,
            $this->gate($this->pg13Filter(), false, ['m-family' => 'PG'])
        );

        // A playlist file (no segment production) is served for an allowed job.
        $resp = $controller->serveFile($this->cappedRequest(), ['job_id' => 'ff7fd4a5-c000-4841-9701-9b0d6f211b82', 'file' => 'master.m3u8']);
        $this->assertSame(200, $resp->statusCode);
    }

    public function testHlsServeUnfilteredForOwner(): void
    {
        $this->writeSeg('ff7fd4a5-c000-4841-9701-9b0d6f211b82', 'master.m3u8');

        $manager = $this->createMock(TranscodeManager::class);
        // Owner → null filter → job→media lookup never happens.
        $manager->expects($this->never())->method('getJobMediaItemId');

        $streamer = new HlsStreamer($this->segmentDir, 'http://localhost:8096', new QualitySelector());
        $controller = new HlsController(
            $streamer,
            $manager,
            $this->gate($this->pg13Filter(), true, ['m-mature' => 'NC-17'])
        );

        $resp = $controller->serveFile($this->cappedRequest(), ['job_id' => 'ff7fd4a5-c000-4841-9701-9b0d6f211b82', 'file' => 'master.m3u8']);
        $this->assertSame(200, $resp->statusCode);
    }

    public function testDashServeBlocksOverCapJob(): void
    {
        $this->writeSeg('ac162bda-8cd3-4125-b506-2c3508f44a6b', 'manifest.mpd');

        $manager = $this->createMock(TranscodeManager::class);
        $manager->method('getJobMediaItemId')->with('ac162bda-8cd3-4125-b506-2c3508f44a6b')->willReturn('m-mature');

        $controller = new DashController(
            $this->segmentDir,
            $manager,
            $this->gate($this->pg13Filter(), false, ['m-mature' => 'R'])
        );

        $resp = $controller->serveFile($this->cappedRequest(), ['job_id' => 'ac162bda-8cd3-4125-b506-2c3508f44a6b', 'file' => 'manifest.mpd']);
        $this->assertSame(404, $resp->statusCode);
    }

    public function testDashServeAllowsWithinCapJob(): void
    {
        $this->writeSeg('ff7fd4a5-c000-4841-9701-9b0d6f211b82', 'manifest.mpd');

        $manager = $this->createMock(TranscodeManager::class);
        $manager->method('getJobMediaItemId')->with('ff7fd4a5-c000-4841-9701-9b0d6f211b82')->willReturn('m-family');

        $controller = new DashController(
            $this->segmentDir,
            $manager,
            $this->gate($this->pg13Filter(), false, ['m-family' => 'PG'])
        );

        $resp = $controller->serveFile($this->cappedRequest(), ['job_id' => 'ff7fd4a5-c000-4841-9701-9b0d6f211b82', 'file' => 'manifest.mpd']);
        $this->assertSame(200, $resp->statusCode);
    }

    /**
     * 🔓 S235 regression pin for the DELIBERATE opt-out.
     *
     * `/hls/{job}/{file}` sits behind {@see SignedUrlMiddleware}: a request that
     * reaches this handler with no `userId` has already presented a valid
     * signature (the `<video>`/hls.js manifest fetch can attach no Bearer
     * header). S235 made the gate fail CLOSED for an unidentified request, which
     * — had `transcodeJobOverCap()` kept calling `resolveFilterForUser()` —
     * would have 404'd every transcoded stream on the server. It calls
     * `resolveFilterForSignedRequest()` instead; this test reddens if that is
     * ever "tidied" back.
     *
     * `getJobMediaItemId` is asserted NEVER called: the gate must short-circuit,
     * not merely happen to allow.
     */
    public function testAnAnonymousSignedHlsFetchIsStillServed(): void
    {
        $this->writeSeg('ff7fd4a5-c000-4841-9701-9b0d6f211b82', 'master.m3u8');

        $manager = $this->createMock(TranscodeManager::class);
        $manager->expects($this->never())->method('getJobMediaItemId');

        $streamer = new HlsStreamer($this->segmentDir, 'http://localhost:8096', new QualitySelector());
        $controller = new HlsController(
            $streamer,
            $manager,
            $this->gate($this->pg13Filter(), false, ['m-mature' => 'NC-17'])
        );

        $anonymous = new Request();
        $this->assertNull($anonymous->userId, 'fixture must really be anonymous');

        $resp = $controller->serveFile($anonymous, ['job_id' => 'ff7fd4a5-c000-4841-9701-9b0d6f211b82', 'file' => 'master.m3u8']);
        $this->assertSame(200, $resp->statusCode);
    }

    /**
     * The DASH half of the same opt-out (both controllers share the trait).
     */
    public function testAnAnonymousSignedDashFetchIsStillServed(): void
    {
        $this->writeSeg('ff7fd4a5-c000-4841-9701-9b0d6f211b82', 'manifest.mpd');

        $manager = $this->createMock(TranscodeManager::class);
        $manager->expects($this->never())->method('getJobMediaItemId');

        $controller = new DashController(
            $this->segmentDir,
            $manager,
            $this->gate($this->pg13Filter(), false, ['m-mature' => 'NC-17'])
        );

        $anonymous = new Request();
        $resp = $controller->serveFile($anonymous, ['job_id' => 'ff7fd4a5-c000-4841-9701-9b0d6f211b82', 'file' => 'manifest.mpd']);
        $this->assertSame(200, $resp->statusCode);
    }

    public function testDashServeUnfilteredWhenGateUnwired(): void
    {
        $this->writeSeg('ff7fd4a5-c000-4841-9701-9b0d6f211b82', 'manifest.mpd');

        // Legacy construction (no manager / no gate) → strict no-op serve.
        $controller = new DashController($this->segmentDir);

        $resp = $controller->serveFile($this->cappedRequest(), ['job_id' => 'ff7fd4a5-c000-4841-9701-9b0d6f211b82', 'file' => 'manifest.mpd']);
        $this->assertSame(200, $resp->statusCode);
    }

    /**
     * S-http-004 conviction (phlix-server-http-004): a capped profile streaming N
     * segments of ONE over-cap job must pay the effective-rating DB walk ONCE per
     * memo window, not once per segment. Before this step transcodeJobOverCap()
     * handed isAllowed() the media id as a STRING, which always runs
     * ItemRepository::effectiveContentRatingsForIds() — the filter memo and the
     * S-server-http-18 job-row memo did not cover it. The counting fake below is
     * the proof: 3 segments, 1 walk.
     */
    public function testRepeatOverCapSegmentsWalkTheEffectiveRatingOncePerWindow(): void
    {
        $manager = $this->createMock(TranscodeManager::class);
        $manager->method('getJobMediaItemId')->willReturn('m-mature');
        $manager->expects($this->never())->method('ensureSegment');

        $gate = $this->countingGate($this->pg13Filter(), ['m-mature' => 'R'], false, $walks);
        $streamer = new HlsStreamer($this->segmentDir, 'http://localhost:8096', new QualitySelector());
        $controller = new HlsController($streamer, $manager, $gate);

        for ($i = 0; $i < 3; $i++) {
            $resp = $controller->serveFile($this->cappedRequest(), [
                'job_id' => 'ac162bda-8cd3-4125-b506-2c3508f44a6b',
                'file' => "seg-v1080p-0000{$i}.ts",
            ]);
            $this->assertSame(404, $resp->statusCode, "segment {$i} of an over-cap job must be denied");
        }

        $this->assertSame(
            1,
            $walks,
            'the effective-rating walk must run at most once per memo window, not once per segment '
            . '(pre-memo this counted 3: this assertion is the red-at-parent conviction)'
        );
    }

    /**
     * The positive control: the same memoisation on a WITHIN-cap job. Three served
     * segments pay one walk, and every one still returns 200 — the memo must not
     * turn a fast path into a wrong answer.
     */
    public function testRepeatWithinCapSegmentsWalkTheEffectiveRatingOncePerWindow(): void
    {
        $jobId = 'ff7fd4a5-c000-4841-9701-9b0d6f211b82';
        foreach (['master.m3u8', 'media_0.m3u8', 'playlist2.m3u8'] as $file) {
            $this->writeSeg($jobId, $file);
        }

        $manager = $this->createMock(TranscodeManager::class);
        $manager->method('getJobMediaItemId')->willReturn('m-family');

        $gate = $this->countingGate($this->pg13Filter(), ['m-family' => 'PG'], false, $walks);
        $streamer = new HlsStreamer($this->segmentDir, 'http://localhost:8096', new QualitySelector());
        $controller = new HlsController($streamer, $manager, $gate);

        foreach (['master.m3u8', 'media_0.m3u8', 'playlist2.m3u8'] as $file) {
            $resp = $controller->serveFile($this->cappedRequest(), ['job_id' => $jobId, 'file' => $file]);
            $this->assertSame(200, $resp->statusCode, "{$file} of a within-cap job must be served");
        }

        $this->assertSame(1, $walks, 'a within-cap verdict is memoised exactly like a denial');
    }

    /**
     * The memo key carries the resolved cap, so two DIFFERENT caps for the SAME
     * media never share a verdict: a switched session that resolves a tighter cap
     * recomputes rather than inheriting the looser profile's allow. Each distinct
     * (media, user, cap) pays exactly one walk.
     */
    public function testADifferentCapForTheSameMediaNeverReusesTheMemoVerdict(): void
    {
        $manager = $this->createMock(TranscodeManager::class);
        $manager->method('getJobMediaItemId')->willReturn('m-mature');
        $manager->expects($this->never())->method('ensureSegment');

        // R is over-cap under both, but they are different caps → different keys.
        $pg13 = ['allowedRatings' => ['G', 'PG', 'PG-13'], 'allowUnrated' => true];
        $gOnly = ['allowedRatings' => ['G'], 'allowUnrated' => false];

        // Two users, two caps: the memo is keyed per (media, user, cap), so each
        // combination walks once. The same user under the same cap would hit.
        $gateP = $this->countingGate($pg13, ['m-mature' => 'R'], false, $walksP);
        $streamer = new HlsStreamer($this->segmentDir, 'http://localhost:8096', new QualitySelector());
        $controller = new HlsController($streamer, $manager, $gateP);

        $resp = $controller->serveFile($this->cappedRequest(), [
            'job_id' => 'ac162bda-8cd3-4125-b506-2c3508f44a6b',
            'file' => 'seg-v1080p-00000.ts',
        ]);
        $this->assertSame(404, $resp->statusCode);
        $this->assertSame(1, $walksP, 'the first decision for a (media,user,cap) pays exactly one walk');

        // A second decision for the SAME user + cap is a memo hit (no new walk).
        $resp = $controller->serveFile($this->cappedRequest(), [
            'job_id' => 'ac162bda-8cd3-4125-b506-2c3508f44a6b',
            'file' => 'seg-v1080p-00001.ts',
        ]);
        $this->assertSame(404, $resp->statusCode);
        $this->assertSame(1, $walksP, 'the same (media,user,cap) inside the window is a memo hit');

        // A DIFFERENT cap for the same user+media must MISS, not inherit the
        // memoised verdict. The memo is the trait static shared by every
        // HlsController, so with the window still live (no reset here), a tighter
        // cap resolving a different fingerprint recomputes — proving the cap is
        // part of the key. A key that ignored the cap would return the first
        // verdict and count zero walks on this second gate.
        $gateG = $this->countingGate($gOnly, ['m-mature' => 'R'], false, $walksG);
        $controllerG = new HlsController($streamer, $manager, $gateG);
        $resp = $controllerG->serveFile($this->cappedRequest(), [
            'job_id' => 'ac162bda-8cd3-4125-b506-2c3508f44a6b',
            'file' => 'seg-v1080p-00000.ts',
        ]);
        $this->assertSame(404, $resp->statusCode);
        $this->assertSame(1, $walksG, 'a different cap must not reuse the memo verdict for the same media+user');
    }
}
