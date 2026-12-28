<?php

/**
 * Phlix media server component: Transcoding tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Transcoding;

use PHPUnit\Framework\TestCase;
use Phlix\Media\Transcoding\FfmpegRunner;

/**
 * S-stream-14: every capture FfmpegRunner hands back is bounded in VOLUME at
 * the shell level (`| head -c CAP+1` inside runShellCapture()), on top of the
 * duration bound the probe command already carries. A command that prints
 * more than the cap fails the capture (null) WITHOUT the overspill ever
 * entering this process' memory. The raw `shell_exec` bypasses on the
 * libplacebo/version probes are retired: both run through ShellTimeout
 * (SIGTERM + SIGKILL escalation), the law the prereq commit welded.
 */
final class FfmpegRunnerBoundedCaptureTest extends TestCase
{
    /** Same ceiling the production class declares (kept in sync by test). */
    private const CAP_BYTES = 1048576;

    /** @var list<string> temp dirs to remove in tearDown */
    private array $tempDirs = [];

    public function testCapConstantMatchesTheProductionCeiling(): void
    {
        $reflection = new \ReflectionClass(FfmpegRunner::class);

        $this->assertTrue(
            $reflection->hasConstant('MAX_CAPTURED_OUTPUT_BYTES'),
            'the volume cap must stay a named ceiling on the class'
        );
        $this->assertSame(self::CAP_BYTES, $reflection->getConstant('MAX_CAPTURED_OUTPUT_BYTES'));
    }

    public function testSmallOutputIsReturnedVerbatim(): void
    {
        $runner = new CaptureRunner('/usr/bin/ffmpeg', '/usr/bin/ffprobe', '/tmp');

        $this->assertSame('hello-world', $runner->capture('printf hello-world'));
    }

    public function testOutputAtExactlyTheCapIsReturned(): void
    {
        $producer = self::phpProducer('echo str_repeat("a", ' . self::CAP_BYTES . ');');
        $runner = new CaptureRunner('/usr/bin/ffmpeg', '/usr/bin/ffprobe', '/tmp');

        $captured = $runner->capture($producer);

        $this->assertIsString($captured, 'exactly-at-cap output must not trip the over-cap sentinel');
        $this->assertSame(self::CAP_BYTES, strlen($captured));
    }

    /**
     * Acceptance: a command emitting more than the cap fails bounded — null,
     * and the megabytes never balloon PHP memory (head caps the pipe; the
     * producer dies on the broken pipe).
     */
    public function testOversizedOutputFailsBoundedWithoutBallooningMemory(): void
    {
        $spillBytes = 256 * 1048576;
        $producer = self::phpProducer('echo str_repeat("a", ' . $spillBytes . ');');
        $runner = new CaptureRunner('/usr/bin/ffmpeg', '/usr/bin/ffprobe', '/tmp');

        // Prime first so the measured window contains only the capture: class
        // load and one-time coverage-driver allocation land on the first run
        // (measured ~19 MiB of environment bookkeeping otherwise poisons the
        // peak and makes the bound prove nothing).
        $this->assertNotNull($runner->capture('printf prime'));

        memory_reset_peak_usage();
        $baseline = memory_get_usage();
        $captured = $runner->capture($producer);
        // DELTA over the process state at reset time, not the absolute peak:
        // memory_reset_peak_usage() resets the peak to the CURRENT usage, so
        // the serialized full run enters this test carrying hundreds of MB of
        // other tests' footprint and the absolute bound measures the suite,
        // not the capture (observed 2026-12-28 full legs: 347 MB on 8.3.38 /
        // 471 MB on 8.5.14 while the overspill read as null exactly as
        // designed — the shell-level cap held). The contract is "the 256 MiB
        // never enters PHP memory": a delta claim. [PHP 8.5 wave]
        $peakAfter = memory_get_peak_usage(false) - $baseline;

        $this->assertNull($captured, 'over-cap output must read as a failed capture');
        $this->assertLessThan(
            64 * 1048576,
            $peakAfter,
            'the 256 MiB overspill must never be slurped into PHP memory; the shell-level cap bounds it'
        );
    }

    /**
     * The detached-launch line (`nohup … & echo $!`) runs through the same
     * bounded capture; the `| head -c` sentinel must bind only to the trailing
     * echo and still hand back the child pid.
     */
    public function testDetachedLaunchLineStillYieldsItsPidThroughTheSentinel(): void
    {
        $runner = new CaptureRunner('/usr/bin/ffmpeg', '/usr/bin/ffprobe', '/tmp');

        $captured = $runner->capture('sleep 0.05 > /dev/null 2>&1 & echo $!');

        $this->assertIsString($captured);
        $this->assertGreaterThan(0, (int) trim($captured), 'pidFromLaunch reads (int) trim of this output');
    }

    /**
     * probe() over the same line: a fake ffprobe printing a pathological
     * multi-megabyte but VALID JSON blob (which would parse into a memory
     * balloon without the cap — the stream-025 scenario) fails bounded.
     * Because the blob is valid JSON, a null here can only come from the
     * volume cap rejecting the capture, never from a decode failure.
     */
    public function testProbeFailsBoundedOnGiantValidJson(): void
    {
        $json = '{"streams":[{"codec_type":"video","blob":"' . str_repeat('a', 4194304) . '"}],'
            . '"format":{"duration":"1.000000"}}';
        $fake = $this->writeFakeBinary(
            "#!/bin/sh\ncat <<'PHLIX_EOF'\n" . $json . "\nPHLIX_EOF\n"
        );
        $runner = new FfmpegRunner('/usr/bin/ffmpeg', $fake, '/tmp');

        $this->assertNull($runner->probe('/whatever.mkv'));
    }

    /** The legit path stays green: a small valid probe still parses. */
    public function testProbeStillParsesLegitimateJson(): void
    {
        $json = '{"streams":[{"codec_type":"video","width":640,"height":360}],'
            . '"format":{"duration":"12.500000","format_name":"matroska"}}';
        $fake = $this->writeFakeBinary(
            "#!/bin/sh\ncat <<'PHLIX_EOF'\n" . $json . "\nPHLIX_EOF\n"
        );
        $runner = new FfmpegRunner('/usr/bin/ffmpeg', $fake, '/tmp');

        $result = $runner->probe('/whatever.mkv');

        $this->assertIsArray($result);
        $this->assertSame(640, $result['streams'][0]['width'] ?? null);
        $this->assertSame('12.500000', $result['format']['duration'] ?? null);
    }

    /** stream-039: getVersion runs through the bounded ShellTimeout family. */
    public function testGetVersionReadsThroughTheBoundedFamily(): void
    {
        $fake = $this->writeFakeBinary(
            "#!/bin/sh\necho 'ffmpeg version 9.9.9-bounded Copyright (c) 2000-2026 the FFmpeg developers'\n"
        );
        $runner = new FfmpegRunner($fake, '/usr/bin/ffprobe', '/tmp');

        $this->assertSame('9.9.9-bounded', $runner->getVersion());
    }

    /** stream-039: detectLibplacebo keeps its semantics under ShellTimeout. */
    public function testDetectLibplaceboStillDetectsThroughTheBoundedFamily(): void
    {
        $fake = $this->writeFakeBinary(
            "#!/bin/sh\necho ' ... libplacebo          T->. tone map via libplacebo'\n"
        );
        $runner = new FfmpegRunner($fake, '/usr/bin/ffprobe', '/tmp');

        $detected = $this->invokeDetectLibplacebo($runner);

        $this->assertTrue($detected);
    }

    public function testDetectLibplaceboReadsFalseOnMismatchingOutput(): void
    {
        $fake = $this->writeFakeBinary(
            "#!/bin/sh\necho ' ...Tonemap T->. tone map using the Tonemap filter'\n"
        );
        $runner = new FfmpegRunner($fake, '/usr/bin/ffprobe', '/tmp');

        $this->assertFalse($this->invokeDetectLibplacebo($runner));
    }

    private function invokeDetectLibplacebo(FfmpegRunner $runner): bool
    {
        $method = new \ReflectionMethod(FfmpegRunner::class, 'detectLibplacebo');
        /** @var bool $result */
        $result = $method->invoke($runner);
        return $result;
    }

    /**
     * `php -r <code>` command line for a producer of arbitrary stdout,
     * shell-escaped so the whole -r payload is one argument.
     */
    private static function phpProducer(string $code): string
    {
        return escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code);
    }

    private function writeFakeBinary(string $script): string
    {
        $dir = sys_get_temp_dir() . '/phlix_bounded_capture_' . bin2hex(random_bytes(4));
        if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
            $this->fail('Could not create temp dir for fake binary');
        }
        $this->tempDirs[] = $dir;

        $bin = $dir . '/fake-ffmpeg';
        file_put_contents($bin, $script);
        chmod($bin, 0755);

        return $bin;
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            foreach ((array) glob($dir . '/*') as $file) {
                if (is_string($file)) {
                    @unlink($file);
                }
            }
            @rmdir($dir);
        }
        $this->tempDirs = [];

        parent::tearDown();
    }
}

/**
 * Test double that exposes the protected bounded capture without standing in
 * for it — the real body (and its `| head -c` sentinel) must run.
 */
class CaptureRunner extends FfmpegRunner
{
    public function capture(string $cmd): ?string
    {
        return $this->runShellCapture($cmd);
    }
}
