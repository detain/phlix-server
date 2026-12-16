<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Transcoding;

use PHPUnit\Framework\TestCase;
use Phlix\Media\Transcoding\FfmpegRunner;
use Phlix\Media\Transcoding\Hwaccel\HwaccelCapability;
use Phlix\Media\Transcoding\Hwaccel\HwaccelRegistry;

/**
 * SV-1.6 gap #3: {@see FfmpegRunner::buildSegmentCommand()} and
 * {@see FfmpegRunner::buildHwaccelSegmentCommand()} — the REAL per-segment
 * builders used by {@see FfmpegRunner::startSegmentEncode()} — wire subtitle
 * burn-in ({@see \Phlix\Media\Transcoding\Subtitles\SubtitleBurner}) into the
 * live per-segment transcode pipeline; previously they never referenced
 * subtitles at all.
 *
 * These tests assert a per-segment command built with subtitle burn-in
 * enabled (via the new `subtitle_burn_in` segment param) actually includes
 * the (colon/comma/backslash-escaping-corrected) subtitle filter in its
 * `-vf` filter chain, for both the software and HW-accelerated segment
 * builders — and, since S-server-stream-13, that the chain lands in a
 * shell single-quoted context (no live `$`/backtick expansion) while style
 * payloads outside the seam allowlist are refused outright.
 */
final class FfmpegRunnerSubtitleBurnInTest extends TestCase
{
    private string $vttPath;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        HwaccelRegistry::reset();
        // S439: tempnam()'s own file is orphaned by the '.vtt' suffix — drop it.
        $rawPath = tempnam(sys_get_temp_dir(), 'phlix_sub_');
        @unlink($rawPath);
        $this->vttPath = $rawPath . '.vtt';
        file_put_contents($this->vttPath, "WEBVTT\n\n00:00:00.000 --> 00:00:02.000\nHello\n");
    }

    #[\Override]
    protected function tearDown(): void
    {
        HwaccelRegistry::reset();
        if (is_file($this->vttPath)) {
            unlink($this->vttPath);
        }
        parent::tearDown();
    }

    /**
     * @param array<string, HwaccelCapability> $capabilities
     */
    private function seedRegistry(array $capabilities): HwaccelRegistry
    {
        HwaccelRegistry::reset();
        $registry = HwaccelRegistry::getInstance();

        $ref = new \ReflectionObject($registry);
        $capProp = $ref->getProperty('capabilities');
        $capProp->setValue($registry, $capabilities);

        $initProp = $ref->getProperty('initialized');
        $initProp->setValue($registry, true);

        return $registry;
    }

    private function vaapiCapability(): HwaccelCapability
    {
        return new HwaccelCapability(
            vendor: 'vaapi',
            encoder: 'h264_vaapi',
            decoder: 'h264_vaapi',
            supports_hdr_tone_mapping: false,
            supported_codecs: ['h264', 'hevc'],
            supported_profiles: ['main', 'high'],
            max_resolution_w: 3840,
            max_resolution_h: 2160,
            max_bitrate: 100000000,
            extra_args: ['device' => '/dev/dri/renderD128'],
        );
    }

    public function testBuildSegmentCommandOmitsSubtitleFilterWhenNotConfigured(): void
    {
        $runner = new FfmpegRunner('/usr/bin/ffmpeg', '/usr/bin/ffprobe', '/tmp');

        $cmd = $runner->buildSegmentCommand('/input.mkv', '/tmp/out.ts', 0.0, 6.0, [
            'video_codec' => 'libx264',
        ]);

        $this->assertStringNotContainsString('subtitles=', $cmd);
    }

    public function testBuildSegmentCommandIncludesSubtitleFilterWhenEnabled(): void
    {
        $runner = new FfmpegRunner('/usr/bin/ffmpeg', '/usr/bin/ffprobe', '/tmp');

        $cmd = $runner->buildSegmentCommand('/input.mkv', '/tmp/out.ts', 0.0, 6.0, [
            'video_codec' => 'libx264',
            'width' => 1280,
            'height' => 720,
            'subtitle_burn_in' => ['path' => $this->vttPath, 'format' => 'vtt'],
        ]);

        // S-server-stream-13: the emitted -vf graph is shell single-quoted
        // (escapeshellarg), never the old double-quoted shell-live context.
        $this->assertStringContainsString("-vf '", $cmd);
        $this->assertStringNotContainsString('-vf "', $cmd);
        $this->assertStringContainsString('subtitles=' . $this->vttPath, $cmd);
        // Subtitle burn-in (a software filter) must precede the scale filter in
        // the chain, matching the established software-filter-before-scale ordering.
        $subtitlesPos = strpos($cmd, 'subtitles=');
        $scalePos = strpos($cmd, 'scale=1280:720');
        $this->assertNotFalse($subtitlesPos);
        $this->assertNotFalse($scalePos);
        $this->assertLessThan($scalePos, $subtitlesPos);
    }

    public function testBuildSegmentCommandSkipsSubtitleFilterWhenFileMissing(): void
    {
        $runner = new FfmpegRunner('/usr/bin/ffmpeg', '/usr/bin/ffprobe', '/tmp');

        $cmd = $runner->buildSegmentCommand('/input.mkv', '/tmp/out.ts', 0.0, 6.0, [
            'video_codec' => 'libx264',
            // Extraction hasn't produced this sidecar yet (or never will) —
            // must degrade silently rather than emitting a bogus filter arg.
            'subtitle_burn_in' => ['path' => '/tmp/does-not-exist-phlix.vtt', 'format' => 'vtt'],
        ]);

        $this->assertStringNotContainsString('subtitles=', $cmd);
    }

    public function testBuildHwaccelSegmentCommandIncludesSubtitleFilterBeforeHwupload(): void
    {
        $registry = $this->seedRegistry(['vaapi' => $this->vaapiCapability()]);

        $runner = new FfmpegRunner('/usr/bin/ffmpeg', '/usr/bin/ffprobe', '/tmp');
        $runner->setConfig(['enabled' => true, 'prefer_hardware' => true]);
        $runner->probeHardwareAcceleration($registry);

        $cmd = $runner->buildHwaccelSegmentCommand('/input.mkv', '/tmp/out.ts', 0.0, 6.0, [
            'video_codec' => 'libx264',
            'subtitle_burn_in' => ['path' => $this->vttPath, 'format' => 'vtt'],
        ]);

        $this->assertNotNull($cmd);
        $this->assertStringContainsString('-c:v h264_vaapi', $cmd);
        $this->assertStringContainsString('subtitles=' . $this->vttPath, $cmd);
        $this->assertStringContainsString('hwupload', $cmd);

        // A hardware surface cannot be processed by the software subtitles
        // filter, so subtitles= must appear BEFORE hwupload in the chain.
        $subtitlesPos = strpos($cmd, 'subtitles=');
        $hwuploadPos = strpos($cmd, 'hwupload');
        $this->assertNotFalse($subtitlesPos);
        $this->assertNotFalse($hwuploadPos);
        $this->assertLessThan($hwuploadPos, $subtitlesPos);
    }

    public function testBuildHwaccelSegmentCommandOmitsSubtitleFilterWhenNotConfigured(): void
    {
        $registry = $this->seedRegistry(['vaapi' => $this->vaapiCapability()]);

        $runner = new FfmpegRunner('/usr/bin/ffmpeg', '/usr/bin/ffprobe', '/tmp');
        $runner->setConfig(['enabled' => true, 'prefer_hardware' => true]);
        $runner->probeHardwareAcceleration($registry);

        $cmd = $runner->buildHwaccelSegmentCommand('/input.mkv', '/tmp/out.ts', 0.0, 6.0, [
            'video_codec' => 'libx264',
        ]);

        $this->assertNotNull($cmd);
        $this->assertStringNotContainsString('subtitles=', $cmd);
    }

    /**
     * S-server-stream-13 executed conviction: a sidecar path that carries the
     * shell metacharacters `$(`…`)` is passed to ffmpeg verbatim and INERT —
     * the emitted `-vf` argument is shell single-quoted, so re-parsing the
     * built command fragment with the real shell yields the literal filter
     * graph, never a command-substituted one. The pre-fix double-quoted form
     * (`-vf "…"`) lets the shell expand `$(pwned)` at this very step.
     */
    public function testBuildSegmentCommandShellContextIsInertToCommandSubstitutionInPath(): void
    {
        $hostilePath = '/tmp/phlix_$(pwned)_' . uniqid('', true) . '.vtt';
        file_put_contents($hostilePath, "WEBVTT\n\n00:00:00.000 --> 00:00:02.000\nHi\n");
        try {
            $runner = new FfmpegRunner('/usr/bin/ffmpeg', '/usr/bin/ffprobe', '/tmp');

            $cmd = $runner->buildSegmentCommand('/input.mkv', '/tmp/out.ts', 0.0, 6.0, [
                'video_codec' => 'libx264',
                'subtitle_burn_in' => ['path' => $hostilePath, 'format' => 'vtt'],
            ]);

            // The graph rides through untouched (no metacharacter is a
            // filtergraph escape target) inside a single-quoted -vf argument.
            $this->assertStringContainsString(
                " -vf '" . 'subtitles=' . $hostilePath . "'",
                $cmd
            );

            // Executed proof: hand the emitted `-vf '<graph>'` fragment to a
            // real shell and confirm it word-splits to the literal graph.
            $this->assertSame(1, preg_match("/ -vf '[^']*'/", $cmd, $match));
            $resolved = shell_exec('set -- ' . $match[0] . ' 2>/dev/null; printf %s "$2"');
            $this->assertSame('subtitles=' . $hostilePath, $resolved);
        } finally {
            if (is_file($hostilePath)) {
                unlink($hostilePath);
            }
        }
    }

    /**
     * The ffprobe beside the configured ffmpeg, else the one on PATH — the
     * house availability gate (mirrors SegmentEncodeStallWatchdogRealFfmpegTest):
     * null means the executed legs below skip instead of assuming /usr/bin.
     */
    private function ffmpegPath(): ?string
    {
        $path = trim((string) shell_exec('command -v ffmpeg 2>/dev/null'));

        return $path === '' ? null : $path;
    }

    /**
     * S-server-stream-13 r1 fix — EXECUTED graph-layer round trip: real
     * sidecars named with ';' (filterchain separator) and '['/']' (link-label
     * delimiters) must burn from their TRUE path through the production-built
     * command. Two-sided conviction, all against the real ffmpeg binary:
     * (a) the emitted, double-escaped graph exits 0 (and the bare-splice
     *     error strings are absent);
     * (b) the pre-fix raw form of the same path is convicted non-zero —
     *     ';' mis-tokenizes as a second chain ('No such filter'), '[]' as
     *     'Trailing garbage after a filter' — so this pin has teeth against a
     *     future strip of the new escape arms.
     * The video is a 1s lavfi testsrc; commands are executed as shell STRINGS
     * with the -vf fragment re-parsed through escapeshellarg, the same
     * composition (and mechanism disclosure) the shell-inertness pin above
     * demonstrates.
     */
    public function testBuildSegmentCommandRealFfmpegOpensSemicolonAndBracketNamedSidecars(): void
    {
        $ffmpeg = $this->ffmpegPath();
        if ($ffmpeg === null) {
            self::markTestSkipped('ffmpeg is not installed');
        }

        $dir = sys_get_temp_dir();
        $video = $dir . '/phlix_burnin_' . uniqid('', true) . '.mp4';
        exec(
            escapeshellarg($ffmpeg) . ' -y -hide_banner -loglevel error -f lavfi'
            . ' -i testsrc=size=160x120:rate=5:duration=1 -c:v libx264 -pix_fmt yuv420p '
            . escapeshellarg($video) . ' 2>&1',
            $buildOut,
            $buildExit
        );
        $this->assertSame(0, $buildExit, 'lavfi test video build failed: ' . implode("\n", $buildOut));

        // path => the exact error signature the UNESCAPED (pre-fix) form provokes
        $cases = [
            'phlix_chain;negate_' . uniqid('', true) . '.vtt' => 'No such filter',
            'phlix_[in]link_' . uniqid('', true) . '.vtt' => 'Trailing garbage',
        ];

        $runner = new FfmpegRunner('/usr/bin/ffmpeg', '/usr/bin/ffprobe', '/tmp');
        try {
            foreach ($cases as $name => $rawFailSignature) {
                $sidecar = $dir . '/' . $name;
                file_put_contents($sidecar, "WEBVTT\n\n00:00:00.000 --> 00:00:01.000\nHi\n");

                $cmd = $runner->buildSegmentCommand($video, '/tmp/out.ts', 0.0, 1.0, [
                    'video_codec' => 'libx264',
                    'subtitle_burn_in' => ['path' => $sidecar, 'format' => 'vtt'],
                ]);

                // The path's separator must reach ffmpeg only in the escaped
                // double-pass shape the burner emits — never bare inside -vf.
                $burner = new \Phlix\Media\Transcoding\Subtitles\SubtitleBurner($runner);
                $expectedFilter = $burner->getBurnInFilter(new \Phlix\Media\Transcoding\Subtitles\SubtitleTrack(
                    index: '2',
                    language: 'eng',
                    label: 'English',
                    format: \Phlix\Media\Transcoding\Subtitles\SubtitleFormat::VTT,
                    path: $sidecar
                ));
                $this->assertSame(1, preg_match("/ -vf '[^']*'/", $cmd, $match));
                $this->assertStringNotContainsString('subtitles=' . $sidecar, $match[0]);
                $this->assertStringContainsString($expectedFilter, $match[0]);

                // (a) executed post-fix: shell re-parse, then the REAL burn-in
                // must exit 0 (the genuine sidecar opens and renders).
                // NOTE the exec() output arrays are RESET each iteration —
                // reusing them across iterations glues the previous run's
                // output (no trailing newline) onto this one.
                $graphOut = [];
                exec('set -- ' . $match[0] . ' 2>/dev/null; printf %s "$2"', $graphOut);
                $graph = trim(implode('', $graphOut));
                $runOut = [];
                exec(
                    escapeshellarg($ffmpeg) . ' -y -hide_banner -loglevel error -i ' . escapeshellarg($video)
                    . ' -vf ' . escapeshellarg($graph) . ' -f null - 2>&1',
                    $runOut,
                    $runExit
                );
                $this->assertSame(
                    0,
                    $runExit,
                    'escaped graph failed on real ffmpeg for ' . $sidecar . ': ' . implode("\n", $runOut)
                );

                // (b) executed conviction: the same file addressed by its RAW
                // (pre-fix) graph text must FAIL at the filtergraph tokenizer.
                $rawOut = [];
                exec(
                    escapeshellarg($ffmpeg) . ' -y -hide_banner -loglevel error -i ' . escapeshellarg($video)
                    . ' -vf ' . escapeshellarg('subtitles=' . $sidecar) . ' -f null - 2>&1',
                    $rawOut,
                    $rawExit
                );
                $this->assertNotSame(
                    0,
                    $rawExit,
                    'unescaped graph unexpectedly succeeded for ' . $sidecar . ' — pin is vacuous'
                );
                $this->assertStringContainsString($rawFailSignature, implode("\n", $rawOut));

                unlink($sidecar);
            }
        } finally {
            if (is_file($video)) {
                unlink($video);
            }
        }
    }

    /**
     * S-server-stream-13: a backtick-bearing font name in the burn-in style
     * is rejected at the SubtitleStyleOptions seam before any filtergraph is
     * built — the builder must throw, not splice the payload into `-vf`.
     */
    public function testBuildSegmentCommandRefusesBacktickStyleFontName(): void
    {
        $runner = new FfmpegRunner('/usr/bin/ffmpeg', '/usr/bin/ffprobe', '/tmp');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('font_name is outside the ffmpeg filtergraph allowlist');

        $runner->buildSegmentCommand('/input.mkv', '/tmp/out.ts', 0.0, 6.0, [
            'video_codec' => 'libx264',
            'subtitle_burn_in' => [
                'path' => $this->vttPath,
                'format' => 'srt',
                'style' => ['font_name' => 'Arial`touch /tmp/phlix-pwned`'],
            ],
        ]);
    }

    /**
     * S-server-stream-13: a `$(…)` command-substitution font name is refused
     * at the seam as well (the payload never reaches the emitted command).
     */
    public function testBuildSegmentCommandRefusesCommandSubstitutionStyleFontName(): void
    {
        $runner = new FfmpegRunner('/usr/bin/ffmpeg', '/usr/bin/ffprobe', '/tmp');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('font_name is outside the ffmpeg filtergraph allowlist');

        $runner->buildSegmentCommand('/input.mkv', '/tmp/out.ts', 0.0, 6.0, [
            'video_codec' => 'libx264',
            'subtitle_burn_in' => [
                'path' => $this->vttPath,
                'format' => 'srt',
                'style' => ['font_name' => '$(touch /tmp/phlix-pwned)'],
            ],
        ]);
    }
}
