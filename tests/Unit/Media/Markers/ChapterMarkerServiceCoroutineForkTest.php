<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Markers;

use Phlix\Common\Process\Bounded;
use Phlix\Media\Markers\ChapterMarkerService;
use Phlix\Media\Transcoding\FfmpegRunner;
use Phlix\Tests\Support\Coroutine\RunsInCoroutine;
use PHPUnit\Framework\TestCase;

/**
 * S196 — the `ChapterMarkerService::runCommand()` coroutine fork on both arms.
 *
 * `runCommand()` executes via `Swoole\Coroutine\System::exec()` inside a
 * coroutine and via the `Bounded` SSOT outside one. The class had NO test file
 * at all, so the coroutine arm (the one a production worker's chapter
 * extraction executes) was unexecuted by the suite.
 *
 * S-server-library-10 bounds BOTH arms. The production command is wrapped in
 * coreutils `timeout -k` (the coroutine arm has no timeout parameter), and the
 * non-coroutine arm runs through `Bounded::run()` — a real wall-clock deadline,
 * a SIGTERM→grace→SIGKILL ladder, and a 1 MiB output cap — replacing the bare
 * unbounded CLI exec it used to fall back to.
 *
 * Branch identity is OBSERVED through a measured, deterministic difference
 * between the two arms for the same input: an unexecutable command yields
 * `['code' => 127, 'output' => '']` from `Coroutine\System::exec` (measured
 * 2026-08-25 on swoole 6.2.1/PHP 8.3.6), which runCommand maps to `''`, while
 * the bounded arm maps the same failure to `null`. That divergence is benign
 * for the only caller (`extractFromFile()` treats `null` and `''` identically)
 * and is PINNED as S403 — see the contract test
 * `CoroutineShellExecDivergenceContractTest` — rather than patched, because
 * no code-based rule can make the arms identical for every input without
 * inventing a new contract (a real command may legitimately exit 127, and
 * `Bounded::run()` returns output even for non-zero exit codes).
 */
final class ChapterMarkerServiceCoroutineForkTest extends TestCase
{
    use RunsInCoroutine;

    private function buildService(): ChapterMarkerService
    {
        $ffmpeg = $this->createMock(FfmpegRunner::class);
        $ffmpeg->method('getFfprobePath')->willReturn('/bin/echo');

        return new ChapterMarkerService($ffmpeg);
    }

    /**
     * INSIDE a real coroutine, runCommand() must take the
     * Coroutine\System::exec arm: an unexecutable command surfaces as '' (the
     * exec array's empty output), NOT null.
     */
    public function testCoroutineArmRunsExecAndReportsEmptyOutput(): void
    {
        if (!extension_loaded('swoole')) {
            $this->markTestSkipped('ext-swoole is required to execute the coroutine branch.');
        }

        $service = $this->buildService();
        $runCommand = new \ReflectionMethod(ChapterMarkerService::class, 'runCommand');

        $output = $this->runInCoroutine(
            fn () => $runCommand->invoke($service, 'definitely-not-a-real-command-12345 2>/dev/null')
        );

        $this->assertSame('', $output, 'the exec arm must report the empty output of an unexecutable command');
    }

    /**
     * INSIDE a real coroutine, a working command's output must flow back
     * through the exec arm unchanged.
     */
    public function testCoroutineArmReturnsCapturedStdout(): void
    {
        if (!extension_loaded('swoole')) {
            $this->markTestSkipped('ext-swoole is required to execute the coroutine branch.');
        }

        $service = $this->buildService();
        $runCommand = new \ReflectionMethod(ChapterMarkerService::class, 'runCommand');

        $output = $this->runInCoroutine(
            fn () => $runCommand->invoke($service, "echo '{\"chapters\":[]}'")
        );

        $this->assertIsString($output);
        $this->assertStringContainsString('chapters', $output);
    }

    /**
     * OUTSIDE a coroutine the same unexecutable command must take the
     * bounded arm: non-zero exit with empty stdout maps to null, the
     * documented failure shape (S403-pinned divergence from the exec arm).
     */
    public function testBlockingArmReportsNullForUnexecutableCommand(): void
    {
        $service = $this->buildService();
        $runCommand = new \ReflectionMethod(ChapterMarkerService::class, 'runCommand');

        $output = $runCommand->invoke($service, 'definitely-not-a-real-command-12345 2>/dev/null');

        $this->assertNull($output, 'the bounded arm must report null for an unexecutable command');
    }

    /**
     * S-server-library-10 (-010): the production probe command must carry the
     * coreutils deadline wrapper (same `timeout -k <grace> <deadline>` shape
     * as FfmpegRunner::probe()) — the coroutine exec primitive has no timeout
     * parameter, so the bound lives in the command itself.
     */
    public function testProbeCommandCarriesTheTimeoutWrapper(): void
    {
        $ffmpeg = $this->createMock(FfmpegRunner::class);
        $ffmpeg->method('getFfprobePath')->willReturn('/usr/bin/ffprobe');
        $service = new ChapterMarkerService($ffmpeg);

        $buildProbeCommand = new \ReflectionMethod(ChapterMarkerService::class, 'buildProbeCommand');
        $cmd = $buildProbeCommand->invoke($service, '/tmp/x.mkv');

        $this->assertStringStartsWith('timeout -k 2 10 ', $cmd);
        $this->assertStringContainsString("'/usr/bin/ffprobe'", $cmd);
        $this->assertStringContainsString("'/tmp/x.mkv'", $cmd);
        $this->assertStringContainsString('2>/dev/null', $cmd);
    }

    /**
     * S-server-library-10 (-010) acceptance: a wedged probe (sleep-forever
     * command) on the blocking arm must RETURN via the Bounded deadline,
     * never hang the resident process. The test seam shrinks the probe
     * deadline to 1 s (Bounded deadline = 1 + 2*grace), the ladder reaps the
     * sleep, and the empty-stdout failure maps to null.
     */
    public function testBlockingArmReturnsViaDeadlineOnWedgedProbe(): void
    {
        $ffmpeg = $this->createMock(FfmpegRunner::class);
        $ffmpeg->method('getFfprobePath')->willReturn('/bin/echo');
        $service = new ChapterMarkerService($ffmpeg, 1);
        $runCommand = new \ReflectionMethod(ChapterMarkerService::class, 'runCommand');

        $start = hrtime(true);
        $output = $runCommand->invoke($service, 'sleep 30 2>/dev/null');
        $elapsedSeconds = (hrtime(true) - $start) / 1e9;

        $this->assertNull($output, 'a wedged probe must return null via the deadline, never hang');
        $this->assertLessThan(
            10,
            $elapsedSeconds,
            'the Bounded deadline (1 s + grace slack) must end the wedged spawn promptly'
        );
    }

    /**
     * S-server-library-10 (-010): the blocking arm caps captured stdout at the
     * Bounded 1 MiB discipline — a flood returns the exact byte prefix, not an
     * unbounded string.
     */
    public function testBlockingArmCapsCapturedStdout(): void
    {
        $service = $this->buildService();
        $runCommand = new \ReflectionMethod(ChapterMarkerService::class, 'runCommand');

        $output = $runCommand->invoke($service, "head -c 2000000 /dev/zero | tr '\\0' 'x'");

        $this->assertIsString($output, 'a capped-but-non-empty stdout must flow back, not map to null');
        $this->assertSame(Bounded::DEFAULT_CAP_BYTES, strlen($output));
    }
}
