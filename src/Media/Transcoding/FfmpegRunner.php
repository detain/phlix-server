<?php

/**
 * Phlix media server component: Transcoding.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Media\Transcoding;

use Phlix\Common\Env\EnvConfig;
use Phlix\Common\Process\Detached;
use Phlix\Media\Streaming\Trickplay\TrickplayArtefacts;
use Phlix\Media\Transcoding\Hwaccel\HwaccelCapability;
use Phlix\Media\Transcoding\Hwaccel\HwaccelProfileFactory;
use Phlix\Media\Transcoding\Hwaccel\HwaccelRegistry;
use Phlix\Media\Transcoding\Hwaccel\ShellTimeout;
use Phlix\Media\Transcoding\HardwareAccelerator;
use Phlix\Media\Transcoding\Subtitles\SubtitleBurner;
use Phlix\Media\Transcoding\Subtitles\SubtitleFormat;
use Phlix\Media\Transcoding\Subtitles\SubtitleTrack;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * FFmpeg Runner - Executes FFmpeg and FFprobe commands for media transcoding.
 *
 * Provides a clean interface for probing media files and running transcode
 * operations with proper process management and error handling.
 *
 * @author Phlix Media Server Team
 * @version 1.0.0
 * @description FFmpeg/FFprobe process execution with command building and error handling
 * @see https://ffmpeg.org/documentation.html
 */
class FfmpegRunner
{
    /**
     * Grace (seconds) `timeout` waits after its initial SIGTERM before it
     * escalates to SIGKILL of the encode's process group (SV-4.2 finding #4:
     * `timeout -k <grace> -s TERM`). Short — a stuck segment encode is
     * disposable and should die quickly once the transcode timeout fires.
     */
    private const TIMEOUT_KILL_GRACE_SECONDS = 10;

    /**
     * Wall-clock limit (seconds) for one ffprobe run in {@see probe()}, enforced with
     * `timeout -k <PROBE_KILL_GRACE_SECONDS> <PROBE_TIMEOUT_SECONDS>`. A probe that
     * overruns is killed and reads as a failed probe (null), the same as an unreadable
     * file. It never raises. The run is bounded to about 12 s (10 s plus the 2 s KILL grace), so a
     * wedged ffprobe cannot hold a worker indefinitely; on the non-Swoole shell_exec path that bound
     * is a blocking wait of up to about 12 s. Duration was always the only bound — output volume is
     * capped separately by {@see MAX_CAPTURED_OUTPUT_BYTES} in {@see runShellCapture()}, so a probe
     * that finishes in time but prints a pathological blob fails the same way instead of ballooning
     * worker memory.
     */
    private const PROBE_TIMEOUT_SECONDS = 10;

    /** Grace (seconds) between `timeout`'s TERM and its KILL for the probe. */
    private const PROBE_KILL_GRACE_SECONDS = 2;

    /**
     * Hard ceiling (bytes) on what {@see runShellCapture()} hands back to PHP.
     *
     * Every captured line runs through a `| head -c <LIMIT+1>` sentinel at the
     * shell level: bytes past the cap never reach this process (the producer
     * dies on the broken pipe instead of being slurped), and the extra witness
     * byte distinguishes "at the cap" from "over the cap". A capture over the
     * cap reads as a failed run (null) — for a probe that is the same
     * fail-closed path as a timeout, so a multi-megabyte pathological
     * `-show_format -show_streams` blob is never json_decoded in a worker.
     * 1 MiB sits far above any legitimate probe: even a maximal multi-stream
     * JSON stays well under it.
     */
    private const MAX_CAPTURED_OUTPUT_BYTES = 1048576;

    /**
     * `-hls_time` for the fMP4 branch. The on-demand encode already bounds its
     * own window with `-ss`/`-t`, so the HLS muxer must NEVER cut a second
     * segment out of it — a value far above any conceivable segment length is
     * how you say "one fragment per run" to that muxer. (It has no "do not
     * split" switch; `-hls_time 0` splits at every keyframe instead.)
     *
     * @since S56
     */
    private const FMP4_NEVER_SPLIT_SECONDS = 86400;

    /**
     * Suffix appended to the `.part-<hex>` temp for the init segment ffmpeg
     * writes beside the fragment. `-hls_fmp4_init_filename` is resolved
     * RELATIVE TO THE PLAYLIST'S DIRECTORY (measured, not assumed), so only the
     * basename is passed to ffmpeg and the file lands in the job dir.
     *
     * @since S56
     */
    public const FMP4_INIT_TMP_SUFFIX = '.i';

    /**
     * Suffix + `%d` for the media fragment. The HLS muxer REFUSES a segment
     * filename with no number template ("Invalid segment filename template"),
     * so the fragment cannot be written straight to the `.part-<hex>` temp;
     * with `-start_number 0` and no split, exactly `<tmp>.s0` is produced.
     *
     * @since S56
     */
    public const FMP4_MEDIA_TMP_SUFFIX = '.s';

    /**
     * Suffix appended to the `.part-<hex>` temp for ffmpeg's `-progress` report
     * (fMP4 branch only). The CMAF muxer writes NOTHING to the temp family until
     * the whole segment is encoded (`-hls_time 86400`, measured: 0 bytes for the
     * first 4 s of a 720p encode, then one write), so the byte size of the family
     * is no progress signal. ffmpeg rewrites a `key=value` block about every 0.5 s
     * into this file, and its `out_time_us` advances as the encode proceeds. The
     * stall watchdog ({@see SegmentProcessRegistry}) reads it. It is a sibling of
     * the temp, so it falls under the `{tmp}.*` cleanup and the publish `rm -f`.
     *
     * @since S56 (progress watchdog)
     */
    public const FMP4_PROGRESS_TMP_SUFFIX = '.prog';

    /**
     * Suffix for the throwaway playlist the HLS muxer insists on writing. S57
     * generates the real media playlists; this one is discarded at publish.
     *
     * @since S56
     */
    public const FMP4_PLAYLIST_TMP_SUFFIX = '.m3u8';

    /** @var string Path to FFmpeg binary */
    private string $ffmpegPath;

    /** @var string Path to FFprobe binary */
    private string $ffprobePath;

    /** @var string Default directory for transcoded output */
    private string $transcodeDir;

    /** @var LoggerInterface Logger instance */
    private LoggerInterface $logger;

    /** @var HwaccelRegistry|null Hardware acceleration registry */
    private ?HwaccelRegistry $hwaccelRegistry = null;

    /** @var HwaccelProfileFactory|null Lazily-built factory for per-vendor encoder profiles */
    private ?HwaccelProfileFactory $hwaccelProfileFactory = null;

    /** @var bool Whether hardware acceleration has been probed */
    private static bool $hwaccelProbed = false;

    /** @var array<string, HardwareAccelerator>|null Cached hardware accelerators */
    private ?array $hardwareAccelerators = null;

    /** @var string|null Preferred accelerator name from config (e.g., 'cuda', 'qsv') */
    private ?string $preferredAccelerator = null;

    /** @var array<mixed, mixed> Transcoding configuration */
    private array $config = [];

    /**
     * Per-worker probe memoization cache: keyed by "path:mtime:size:ctime:inode", value is the
     * cached probe result. Caps ffprobe invocations to at most one per file per
     * worker lifetime — critical for the tone-map decision path where multiple
     * segment encodes can ask about the same file in quick succession. Bounded at
     * {@see self::PROBE_MEMO_LIMIT} ENTRIES, a count and not a byte size. The memo keeps
     * each probe result in full, with no byte bound per entry: the 64 KiB bound in
     * {@see ProbeCache::MAX_ENTRY_BYTES} applies to disk entries only. The persisted
     * {@see ProbeCache} sits beneath it and survives restarts (perf #11).
     *
     * @var array<string, array{streams: array<int, array<string, mixed>>, format: array<string, mixed>}|null>
     */
    private array $probeMemo = [];

    /**
     * Maximum in-process probe memo ENTRIES per worker (a count, not bytes; the oldest
     * entry is evicted first). A probe result has no byte bound in the memo, so the memory
     * held is the count times the size of the largest result seen, not 512 times a fixed size.
     */
    private const PROBE_MEMO_LIMIT = 512;

    /**
     * Largest value the software-decode cap (`segment_decode_threads` / PHLIX_SEGMENT_DECODE_THREADS)
     * reaches ffmpeg with. A larger value is clamped to this where it is read, so an absurd knob cannot
     * become `-threads PHP_INT_MAX`. The encode cap has no such bound and is not changed by this.
     */
    public const MAX_SEGMENT_DECODE_THREADS = 64;

    /**
     * FfmpegRunner's own default libx264 `-threads` count for a software segment encode. It applies
     * only when a launch supplies no `encode_threads` value and no configured `segment_encode_threads`
     * is wired, which is the case for hand-built runners (tests, scripts).
     *
     * In production the configured `segment_encode_threads` is the budget CEILING, not this default.
     * TranscodeManager sets `encode_threads` on every launch to min(ceiling, max(2, cpus / in-flight
     * encodes)), so the live per-launch count can be lower than 8 (a lone encode on a 4-core host runs
     * 4 threads). config/ffmpeg.php cannot import this class, so its literal `8` is kept in step with
     * this constant by a test (FfmpegRunnerEncodeThreadsTest).
     *
     * A launch may override it with the `encode_threads` segment param; that override is clamped to
     * 1..64. Measured on hub.phlix, one 6 s 1080p segment with yuv420p took 6.3 s at 4 threads, 4.1 s
     * at 8 and 3.6 s at 12.
     *
     * @since playback-lag wave C
     */
    public const DEFAULT_SEGMENT_ENCODE_THREADS = 8;

    /**
     * Optional persisted probe cache shared across workers (perf #11), or null for
     * the memo-only behaviour. Wired by the container; see {@see setProbeCache()}.
     */
    private ?ProbeCache $probeCache = null;

    /**
     * Wall clock, in whole seconds, that the racy-stat guard compares file timestamps against.
     * Null uses time(). Set only by tests (see {@see setWallClock()}).
     *
     * @var (\Closure(): int)|null
     */
    private ?\Closure $wallClock = null;

    /** @var bool|null Whether FFmpeg has libplacebo filter support (null = not yet checked) */
    private ?bool $hasLibplacebo = null;

    /**
     * Lazily-built {@see SubtitleBurner} used by {@see resolveSubtitleBurnInFilter()}
     * to turn a `subtitle_burn_in` segment param into a filtergraph-escaped
     * `subtitles=`/`ass=` filter fragment for the LIVE per-segment pipeline
     * (SV-1.6). Constructed on first use rather than injected, since
     * {@see SubtitleBurner}'s only dependency on this class
     * ({@see extractSubtitle()}) is unused by the filter-building path this
     * consumes — avoiding any circular-construction concern.
     */
    private ?SubtitleBurner $subtitleBurner = null;

    /**
     * Per-worker registry of detached segment-encode PIDs, keyed by cancel key,
     * so an abandoned/timed-out on-demand encode can be killed instead of
     * running to completion (SV-4.2 [S-F23]). Null until wired via
     * {@see setSegmentProcessRegistry()}; when null, segment PID tracking is a
     * no-op (the `timeout <n>` wrapper still bounds the encode).
     */
    private ?SegmentProcessRegistry $segmentRegistry = null;

    /**
     * Thread cap for the software libx264 segment encode (playback-lag wave C),
     * or null to resolve it at build time from `PHLIX_SEGMENT_ENCODE_THREADS` /
     * the computed default — see {@see resolveSegmentEncodeThreads()}. Wired by
     * {@see setSegmentEncodeThreads()} from `config/ffmpeg.php`; the config
     * value and the fallback chain agree, so wired and unwired venues behave
     * identically under the same env.
     */
    private ?int $segmentEncodeThreads = null;

    /**
     * Thread cap for the software DECODER of a software segment encode (perf #5),
     * or null to resolve it at build time from `PHLIX_SEGMENT_DECODE_THREADS` / the
     * default — see {@see resolveSegmentDecodeThreads()}. Wired by
     * {@see setSegmentDecodeThreads()} from `config/ffmpeg.php`.
     */
    private ?int $segmentDecodeThreads = null;

    /**
     * Creates a new FFmpegRunner instance.
     *
     * @param string $ffmpegPath Path to FFmpeg binary (default: /usr/bin/ffmpeg)
     * @param string $ffprobePath Path to FFprobe binary (default: /usr/bin/ffprobe)
     * @param string $transcodeDir Default output directory (default: /var/transcodes)
     * @param LoggerInterface|null $logger Optional PSR logger
     *
     * @example
     * ```php
     * $runner = new FfmpegRunner('/usr/local/bin/ffmpeg', '/usr/local/bin/ffprobe', '/tmp/transcodes');
     * ```
     */
    public function __construct(
        string $ffmpegPath = '/usr/bin/ffmpeg',
        string $ffprobePath = '/usr/bin/ffprobe',
        string $transcodeDir = '/var/transcodes',
        ?LoggerInterface $logger = null
    ) {
        $this->ffmpegPath = $ffmpegPath;
        $this->ffprobePath = $ffprobePath;
        $this->transcodeDir = $transcodeDir;
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * Wire the per-worker segment-process registry used to track and cancel
     * detached on-demand encodes (SV-4.2 [S-F23]).
     *
     * Injected via a setter (mirroring {@see setConfig()}) so the constructor
     * signature — relied on by tests and both bootstraps — is unchanged.
     *
     * @param SegmentProcessRegistry $registry Shared per-worker registry.
     *
     * @since SV-4.2
     */
    public function setSegmentProcessRegistry(SegmentProcessRegistry $registry): void
    {
        $this->segmentRegistry = $registry;
    }

    /**
     * Wire the software-encode thread cap (playback-lag wave C).
     *
     * Injected via a setter (mirroring {@see setSegmentProcessRegistry()}) so
     * the constructor signature stays untouched. Null re-enables the build-time
     * resolution chain (`PHLIX_SEGMENT_ENCODE_THREADS` env → computed default).
     * A value <= 0 disables the `-threads` flag on the libx264 branch (x264
     * auto-sizing, the pre-wave-C behavior).
     *
     * @since playback-lag wave C
     */
    public function setSegmentEncodeThreads(?int $threads): void
    {
        $this->segmentEncodeThreads = $threads;
    }

    /**
     * Wire the software-decode thread cap (perf #5). Same contract as
     * {@see setSegmentEncodeThreads()}: null re-enables the build-time chain
     * (`PHLIX_SEGMENT_DECODE_THREADS` env → default 0, i.e. off); a value <= 0 drops the
     * input-side `-threads` flag so the decoder auto-sizes.
     *
     * @since perf #5
     */
    public function setSegmentDecodeThreads(?int $threads): void
    {
        $this->segmentDecodeThreads = $threads;
    }

    /**
     * Resolve the libx264 `-threads` value: wired config value first, else the
     * same env → default chain `config/ffmpeg.php` applies, so a hand-built
     * runner (tests, scripts) gets production semantics for free.
     */
    private function resolveSegmentEncodeThreads(): int
    {
        return $this->segmentEncodeThreads ?? EnvConfig::integer(
            'PHLIX_SEGMENT_ENCODE_THREADS',
            self::DEFAULT_SEGMENT_ENCODE_THREADS
        );
    }

    /**
     * Resolve the libx264 `-threads` value for ONE launch (the output-side encode cap).
     *
     * A positive `encode_threads` segment param sets the thread count for this launch only,
     * clamped to 1..64. TranscodeManager sets it to the per-launch budget, which is at most the
     * configured ceiling. An absent key, or a value of 0 or below, uses the configured value from
     * {@see resolveSegmentEncodeThreads()} as before. A configured value of 0 or below still drops
     * the flag, because the caller only chooses a value when it is positive.
     *
     * @param array<string, mixed> $params Segment params (see {@see buildSegmentCommand()}).
     */
    private function resolveLaunchEncodeThreads(array $params): int
    {
        $override = self::paramInt($params, 'encode_threads');
        if ($override === null || $override <= 0) {
            return $this->resolveSegmentEncodeThreads();
        }

        return min(max($override, 1), 64);
    }

    /**
     * Resolve the input-side software-decode `-threads` value (perf #5): the wired
     * config value first, else `PHLIX_SEGMENT_DECODE_THREADS`, else 0 (off). Mirrors
     * {@see resolveSegmentEncodeThreads()} so a hand-built runner behaves like production.
     */
    private function resolveSegmentDecodeThreads(): int
    {
        $threads = $this->segmentDecodeThreads ?? EnvConfig::integer('PHLIX_SEGMENT_DECODE_THREADS', 0);

        // Clamped where it is read, so neither the wired value nor the env value can exceed the documented
        // maximum. A value of 0 or below is untouched and still drops the flag.
        return min($threads, self::MAX_SEGMENT_DECODE_THREADS);
    }

    /**
     * Drop the tracked PID(s) for a completed segment encode without killing
     * (the caller observed the segment published on its own). No-op when no
     * registry is wired. Callers MUST invoke this (or kill the encode via the
     * registry) for every launched cancel key so the registry never leaks.
     *
     * @param string $cancelKey The key passed to {@see startSegmentEncode()}.
     *
     * @since SV-4.2
     */
    public function releaseSegmentProcess(string $cancelKey): void
    {
        $this->segmentRegistry?->release($cancelKey);
    }

    /**
     * Wait-timeout release for the transcode poll loop: stop tracking the encode
     * WE launched but do NOT kill it — a single request's poll wait timing out is
     * not abandonment, so a slow-but-wanted encode is left to finish and publish
     * for a retrying requester (SV-4.2 finding #2). If the encode already died
     * without publishing, its orphaned `.part-*` temp is cleaned (finding #1).
     * No-op when no registry is wired.
     *
     * @param string $cancelKey The key passed to {@see startSegmentEncode()}.
     *
     * @since SV-4.2
     */
    public function releaseSegmentProcessAfterWaitTimeout(string $cancelKey): void
    {
        $this->segmentRegistry?->releaseAfterWaitTimeout($cancelKey);
    }

    /**
     * Returns the configured FFprobe binary path.
     *
     * @return string Absolute path to the ffprobe binary.
     *
     * @since 0.13.0
     */
    public function getFfprobePath(): string
    {
        return $this->ffprobePath;
    }

    /**
     * Probes a media file for technical information.
     *
     * Uses FFprobe to extract stream details and format information. The actual
     * command execution is delegated to {@see runProbeCommand()}, which is
     * coroutine-aware (non-blocking under Swoole, S6) — this method's parsing and
     * return shape are unaffected by that and have not changed.
     *
     * @param string $inputPath Path to the media file to probe
     *
     * @return array{
     *     streams: array<int, array<string, mixed>>,
     *     format: array<string, mixed>
     * }|null Probe results or null if probing fails
     *
     * A racy stamp (see {@see ProbeCache::isRacy()}) is neither memoized nor persisted, so for that
     * file each call runs ffprobe again, with or without the disk cache. A stamp is racy when its mtime
     * or ctime is at most {@see ProbeCache::RACY_WINDOW_SECONDS} older than now, or is ahead of now by
     * no more than {@see ProbeCache::MAX_FUTURE_SKEW_SECONDS}. A stamp further ahead than that is not
     * racy when it is probed, and is memoized and persisted as an old one is. So a racy file costs one
     * ffprobe launch per call until the clock passes its stamp plus the window. For a stamp that was
     * beyond the cap when probed, the racy span starts at stamp minus one day, so it is not bounded from
     * the probe time (see Exception 13). Callers on the segment path call this one or more times per
     * segment build; see Exception 13 in docs/dev/BLOCKING_IO_EXCEPTIONS.md for the count on each path.
     * The 10 s probe cap can also return null for a legitimately slow cold NFS or SMB probe; that null
     * is not memoized as a hit, so the next call retries it. The timeout value is deliberately unchanged.
     * A missing coreutils `timeout` binary makes probe() read as null, so deployments need
     * coreutils (the segment launcher already requires it); there is no fallback.
     *
     * @example
     * ```php
     * $info = $runner->probe('/path/to/video.mkv');
     * $videoStream = $info['streams'][0] ?? null;
     * ```
     */
    public function probe(string $inputPath): ?array
    {
        // Memoize by path + size + mtime so at most one probe per file per worker
        // lifetime, except a racy stamp (below), which is re-probed on every call.
        // The size/mtime guard handles a file that changes on disk (e.g.
        // after a re-encode). A failed probe is memoized as null but is retried.
        $stamp = $this->probeFileStamp($inputPath);
        // Racy-stat guard: a file whose mtime or ctime is at most ProbeCache::RACY_WINDOW_SECONDS older than now,
        // or is ahead of now by no more than ProbeCache::MAX_FUTURE_SKEW_SECONDS, can be rewritten in place without
        // changing its stamp, so this probe's result is neither persisted nor memoized, and the next call runs
        // ffprobe again. A stamp further ahead than the cap is not racy when it is probed (see ProbeCache::isRacy()).
        // The racy decision is made once, before either lookup, and reused for the store below. A racy stamp
        // is answered by neither cache, not even one written while the stamp was non-racy, so every probe of a
        // racy file runs ffprobe (the policy in the docblock above and in Exception 13).
        $racy = $stamp !== null && ProbeCache::isRacy($stamp['mtime'], $stamp['ctime'], $this->probeClock());
        $cacheKey = $inputPath . ':' . ($stamp === null ? '' : implode(':', [
            $stamp['mtime'],
            $stamp['size'],
            $stamp['ctime'],
            $stamp['inode'],
        ]));
        // A non-racy stamp keeps its memo entry (it is not cleared here), so a later non-racy probe still hits it.
        if (!$racy && isset($this->probeMemo[$cacheKey])) {
            return $this->probeMemo[$cacheKey];
        }

        // perf #11: a persisted result for this exact file (realpath, size, mtime, ctime
        // and inode) skips the ffprobe run, and it is shared with every other worker.
        // Only a non-racy stamp reads the disk cache; a racy one always runs ffprobe.
        if (!$racy && $stamp !== null && $this->probeCache !== null) {
            $persisted = $this->probeCache->read(
                $stamp['realpath'],
                $stamp['size'],
                $stamp['mtime'],
                $stamp['ctime'],
                $stamp['inode']
            );
            if ($persisted !== null) {
                $this->rememberProbe($cacheKey, $persisted);
                return $persisted;
            }
        }

        // Bounded by `timeout`, the same wrapper the segment launcher uses. A kill leaves
        // stdout empty or partial, which parseProbeOutput() turns into null (the failed-probe
        // result). A null is stored in the memo, but isset() treats a stored null as a miss,
        // so the next call runs ffprobe again.
        $cmd = sprintf(
            'timeout -k %d %d %s -v quiet -print_format json -show_format -show_streams %s 2>/dev/null',
            self::PROBE_KILL_GRACE_SECONDS,
            self::PROBE_TIMEOUT_SECONDS,
            escapeshellarg($this->ffprobePath),
            escapeshellarg($inputPath)
        );

        $result = $this->parseProbeOutput($this->runProbeCommand($cmd));
        if (!$racy) {
            $this->rememberProbe($cacheKey, $result);
        }

        // Only a successful, non-racy probe is persisted; a failure may be transient and is retried.
        if ($result !== null && !$racy && $stamp !== null && $this->probeCache !== null) {
            $this->probeCache->write(
                $stamp['realpath'],
                $stamp['size'],
                $stamp['mtime'],
                $stamp['ctime'],
                $stamp['inode'],
                $result
            );
        }

        return $result;
    }

    /**
     * Wire the persisted, cross-worker ffprobe cache (perf #11). Null (the default,
     * and what CLI scripts and unit tests get) keeps the in-process memo only.
     *
     * @since perf #11
     */
    public function setProbeCache(?ProbeCache $cache): void
    {
        $this->probeCache = $cache;
    }

    /**
     * Replace the wall clock the racy-stat guard uses, in whole seconds. Null restores time().
     * This is a test seam: production never calls it, and the guard only compares file
     * timestamps against it.
     *
     * @param (\Closure(): int)|null $clock
     */
    public function setWallClock(?\Closure $clock): void
    {
        $this->wallClock = $clock;
    }

    /**
     * The wall clock, in whole seconds, for the racy-stat guard. time() is correct here: the value is
     * compared with file mtime and ctime, which are wall-clock timestamps, not an elapsed interval.
     */
    private function probeClock(): int
    {
        return $this->wallClock !== null ? ($this->wallClock)() : time();
    }

    /**
     * The realpath, size, mtime, ctime and inode a probe result is keyed on, or null
     * when the path is not a readable regular file. ctime and inode are included
     * because mtime is whole seconds: a same-size rewrite in the same second, or a
     * replace-by-rename, must not be a stale hit.
     *
     * @return array{realpath: string, size: int, mtime: int, ctime: int, inode: int}|null
     */
    private function probeFileStamp(string $inputPath): ?array
    {
        // Drop PHP's cached stat for this path first: a long-lived worker must key the
        // probe on the file as it is now, not on the last stat() it happened to make.
        clearstatcache(true, $inputPath);
        if (!is_file($inputPath)) {
            return null;
        }
        $realPath = realpath($inputPath);
        if ($realPath === false) {
            return null;
        }
        clearstatcache(true, $realPath);
        $st = @stat($realPath);
        if ($st === false) {
            return null;
        }

        return [
            'realpath' => $realPath,
            'size' => $st['size'],
            'mtime' => $st['mtime'],
            'ctime' => $st['ctime'],
            'inode' => $st['ino'],
        ];
    }

    /**
     * Store a probe result in the in-process memo, evicting the oldest entry once the
     * per-worker cap is reached so a long-lived worker's memo cannot grow without bound.
     *
     * @param array{streams: array<int, array<string, mixed>>, format: array<string, mixed>}|null $result
     */
    private function rememberProbe(string $cacheKey, ?array $result): void
    {
        $this->probeMemo[$cacheKey] = $result;
        if (count($this->probeMemo) > self::PROBE_MEMO_LIMIT) {
            array_shift($this->probeMemo);
        }
    }

    /**
     * Normalize ffprobe's JSON stdout into the probe shape, or null when it is empty
     * or malformed.
     *
     * @return array{streams: array<int, array<string, mixed>>, format: array<string, mixed>}|null
     */
    private function parseProbeOutput(?string $output): ?array
    {
        if ($output === null || $output === '') {
            return null;
        }

        $data = json_decode($output, true);
        if (!is_array($data)) {
            return null;
        }

        $rawStreams = $data['streams'] ?? [];
        $rawFormat = $data['format'] ?? [];
        if (!is_array($rawStreams) || !is_array($rawFormat)) {
            return null;
        }

        $streams = [];
        foreach ($rawStreams as $stream) {
            if (!is_array($stream)) {
                continue;
            }
            $normalized = [];
            foreach ($stream as $key => $value) {
                if (is_string($key)) {
                    $normalized[$key] = $value;
                }
            }
            $streams[] = $normalized;
        }

        $format = [];
        foreach ($rawFormat as $key => $value) {
            if (is_string($key)) {
                $format[$key] = $value;
            }
        }

        return [
            'streams' => $streams,
            'format' => $format,
        ];
    }

    /**
     * Executes an ffprobe command, coroutine-friendly under the Swoole runtime.
     *
     * The phlix server runs on Workerman with a Swoole coroutine event loop and a
     * deliberately curated hook mask ({@see \Phlix\Server\Runtime\SwooleRuntime})
     * that intentionally does NOT hook `proc_open`/`exec`/`shell_exec` — so a plain
     * `shell_exec()` here would block the whole worker (every concurrent connection)
     * for the full duration of the ffprobe process. That stall is exactly what S6
     * removes: on the hot paths (`ensureHlsJob` on play-start, the scanner per file)
     * ffprobe can take tens to hundreds of milliseconds.
     *
     * When running inside a coroutine, {@see \Swoole\Coroutine\System::exec()} is
     * used instead. It drives the child process through Swoole's async scheduler and
     * yields to the event loop while ffprobe runs, so other connections keep being
     * served. It is a native coroutine primitive and therefore works regardless of
     * the runtime hook mask (it does not rely on the `proc_open` hook being enabled).
     *
     * Outside a coroutine — the CLI scanner/backfill, unit tests, or any non-Swoole
     * runtime — it falls back to a blocking `shell_exec()`, which is correct there
     * (no event loop to stall). Both paths run the command via `/bin/sh -c`, so the
     * `escapeshellarg()`-quoted arguments and the `2>/dev/null` redirect behave
     * identically; only stdout (the ffprobe JSON) is captured.
     *
     * @param string $cmd Fully built, shell-escaped ffprobe command line.
     *
     * @return string|null Captured stdout, or null when execution failed, timed
     *                     out, or printed more than {@see MAX_CAPTURED_OUTPUT_BYTES}.
     */
    private function runProbeCommand(string $cmd): ?string
    {
        return $this->runShellCapture($cmd);
    }

    /**
     * Runs a shell command line and returns its captured stdout, coroutine-aware.
     *
     * Shared by the ffprobe path ({@see runProbeCommand()}) and the detached
     * segment launch ({@see launchDetachedSegment()}). Inside a Swoole coroutine it
     * uses {@see \Swoole\Coroutine\System::exec()}, which yields to the event loop
     * until the command exits; outside one (CLI scanners, unit tests) it falls back
     * to a blocking `shell_exec()`, which is correct where there is no event loop
     * to stall. Both paths run the line via `/bin/sh -c`. It is protected only so a test double can
     * stand in for the launch; no production code overrides it.
     *
     * The capture is bounded at the shell level: the line runs as
     * `<cmd> | head -c <MAX_CAPTURED_OUTPUT_BYTES + 1>`, so bytes past the cap never
     * enter this process' memory (the producer dies on the broken pipe), and output
     * that overstepped the cap returns null — the same failed-read shape as a
     * timeout or an unreadable file. On a backgrounded launch line
     * (`nohup … & echo $!`) the pipeline binds only to the trailing `echo`, so the
     * detached pid still comes back untouched. The pipeline's exit status is head's;
     * every caller here reads content only, never status.
     *
     * @param string $cmd Fully built, shell-escaped command line.
     *
     * @return string|null Captured stdout (at most {@see MAX_CAPTURED_OUTPUT_BYTES}
     *                     bytes), or null when execution failed or the command
     *                     printed more than the cap.
     */
    protected function runShellCapture(string $cmd): ?string
    {
        $line = $cmd . ' | head -c ' . (self::MAX_CAPTURED_OUTPUT_BYTES + 1);

        if (
            extension_loaded('swoole')
            && class_exists(\Swoole\Coroutine::class)
            && \Swoole\Coroutine::getCid() > 0
        ) {
            /** @var array{code?: int, signal?: int, output?: string}|false $result */
            $result = \Swoole\Coroutine\System::exec($line);
            if (is_array($result) && isset($result['output']) && is_string($result['output'])) {
                return strlen($result['output']) > self::MAX_CAPTURED_OUTPUT_BYTES ? null : $result['output'];
            }
            return null;
        }

        $output = shell_exec($line);
        if (!is_string($output)) {
            return null;
        }

        return strlen($output) > self::MAX_CAPTURED_OUTPUT_BYTES ? null : $output;
    }

    /**
     * Runs an FFmpeg command in a coroutine-aware manner.
     *
     * When inside a Swoole coroutine (getCid() > 0), uses
     * {@see \Swoole\Coroutine\System::exec()} to avoid blocking the worker
     * event loop. In CLI/testing contexts (getCid() <= 0), falls back to
     * blocking {@see exec()}.
     *
     * @param string       $cmd      Fully built, shell-escaped ffmpeg command line.
     * @param list<string> &$output  Captured stdout lines (passthrough for exec compat).
     * @param int          &$exitCode Process exit code (passthrough for exec compat).
     *
     * @return bool True when the process exited with code 0.
     */
    private function runCoroutineAwareCommand(string $cmd, array &$output, int &$exitCode): bool
    {
        if (
            extension_loaded('swoole')
            && class_exists(\Swoole\Coroutine::class)
            && \Swoole\Coroutine::getCid() > 0
        ) {
            /** @var array{code?: int, signal?: int, output?: string} $result */
            $result = \Swoole\Coroutine\System::exec($cmd);
            $exitCode = self::exitCodeFromSystemExec($result);
            $output = (isset($result['output']) && $result['output'] !== '') ? explode("\n", $result['output']) : [];
            return $exitCode === 0;
        }

        exec($cmd, $output, $exitCode);
        return $exitCode === 0;
    }

    /**
     * Reduces a Swoole `System::exec()` result to one exit code, counting a signal kill as failure.
     *
     * A process killed by a signal can come back with `code` 0 and a non-zero `signal`.
     * Reading the code alone would let a killed pass count as a clean exit. A non-zero
     * signal therefore always gives a non-zero result: the reported code when it is already
     * non-zero, else 128 + the signal number, the shell's convention for a signal death.
     *
     * @param array{code?: int, signal?: int, output?: string} $result The array System::exec() returned.
     *
     * @return int 0 only for a clean exit with no signal.
     */
    public static function exitCodeFromSystemExec(array $result): int
    {
        $code = (int) ($result['code'] ?? 1);
        $signal = abs((int) ($result['signal'] ?? 0));
        if ($signal !== 0) {
            return $code !== 0 ? $code : 128 + $signal;
        }

        return $code;
    }

    /**
     * Runs an FFmpeg command returning output as a string, in a coroutine-aware manner.
     *
     * Same as {@see runCoroutineAwareCommand()} but returns the full stdout string
     * instead of exit code, for commands where only the output matters.
     *
     * @param string $cmd Fully built, shell-escaped ffmpeg command line.
     *
     * @return string|null Captured stdout string, or null when execution failed.
     */
    private function runCoroutineAwareShellExec(string $cmd): ?string
    {
        if (
            extension_loaded('swoole')
            && class_exists(\Swoole\Coroutine::class)
            && \Swoole\Coroutine::getCid() > 0
        ) {
            /** @var array{code?: int, signal?: int, output?: string} $result */
            $result = \Swoole\Coroutine\System::exec($cmd);
            return $result['output'] ?? null;
        }

        $output = shell_exec($cmd);
        return is_string($output) ? $output : null;
    }

    /**
     * Checks if a media file requires HDR tone mapping.
     *
     * Probes the file's color metadata to determine if it contains
     * HDR content (HLG or HDR10) that needs tone mapping for SDR displays.
     *
     * @param string $inputPath Path to the media file to check
     *
     * @return bool True if the input is HDR (HLG or HDR10) and needs tone mapping
     *
     * @example
     * ```php
     * if ($runner->needsToneMapping('/path/to/hdr-video.mkv')) {
     *     // Apply tone mapping filter
     * }
     * ```
     *
     * @since 0.36.0
     */
    public function needsToneMapping(string $inputPath): bool
    {
        $probe = $this->probe($inputPath);
        if ($probe === null) {
            return false;
        }

        return $this->isHdrColorMeta($this->extractColorMetadata($probe));
    }

    /**
     * Decides whether a probe's color metadata identifies HDR content that
     * needs tone-mapping to SDR — WITHOUT re-probing.
     *
     * HDR content is identified by bt2020 color space/primaries paired with an
     * HDR transfer function:
     *  - HLG: arib-std-b67 transfer
     *  - HDR10: smpte2084 (PQ) transfer
     *
     * Extracted from {@see needsToneMapping()} so the identical decision can be
     * made from an already-known probe (SV-1.1(b): the tone-map filter is
     * resolved once at job-creation time from the probe already in hand, instead
     * of being re-derived — with a fresh probe — for every segment).
     *
     * @param array<string, mixed> $colorMeta Color metadata from {@see extractColorMetadata()}.
     *
     * @return bool True when the content is HDR (HLG or HDR10) and needs tone mapping.
     */
    private function isHdrColorMeta(array $colorMeta): bool
    {
        $isHdr = in_array($colorMeta['color_transfer'], ['smpte2084', 'arib-std-b67'], true);
        $isBt2020 = $colorMeta['color_primaries'] === 'bt2020'
            || $colorMeta['color_space'] === 'bt2020nc'
            || $colorMeta['color_space'] === 'bt2020_ncl';

        return $isHdr && $isBt2020;
    }

    /**
     * Generates the HDR tone mapping filter profile for a transcode operation.
     *
     * For HDR content (HLG or HDR10), generates the appropriate zscale/tonemap
     * filter chain to convert to SDR. Returns null if no tone mapping is needed
     * or if tone mapping mode is disabled.
     *
     * The filter chain is determined by the configured tone_mapping_mode:
     *  - 'zscale': Uses zscale for CPU-based HDR→SDR conversion
     *  - 'libplacebo': Uses libplacebo for high-quality tone mapping (if available)
     *
     * @param string $inputPath  Source file path
     * @param string $outputPath Destination file path
     * @param string $codec      Video codec being used for encoding
     *
     * @return string|null FFmpeg video filter chain for tone mapping, or null if not needed
     *
     * @example
     * ```php
     * $toneMapFilter = $runner->getToneMappingProfile($input, $output, 'libx264');
     * if ($toneMapFilter !== null) {
     *     $cmd .= ' -vf ' . escapeshellarg($toneMapFilter);
     * }
     * ```
     *
     * @since 0.36.0
     */
    public function getToneMappingProfile(string $inputPath, string $outputPath, string $codec): ?string
    {
        // SV-1.1(b): the resolution logic now lives in
        // resolveToneMapFilterFromProbe() so the exact same filter STRING can be
        // computed either from a path (this legacy, per-segment fallback — which
        // probes, memoised by path+mtime) OR from an already-known probe at
        // job-creation time ({@see \Phlix\Media\Transcoding\TranscodeManager}),
        // which threads the result through segment_params so no per-segment
        // re-derive happens. `$outputPath` is (and always was) unused.
        return $this->resolveToneMapFilterFromProbe($this->probe($inputPath), $codec);
    }

    /**
     * Resolves the HDR tone-map filter STRING from an ALREADY-KNOWN ffprobe
     * result — without probing.
     *
     * This is the single source of truth for the tone-map graph;
     * {@see getToneMappingProfile()} is simply the path-based (probing) wrapper
     * around it. The output is byte-identical to {@see getToneMappingProfile()}
     * for the same probe + codec — SV-1.1(b) relies on that equality so that
     * threading the string through `segment_params` yields the exact same ffmpeg
     * `-vf` graph as the legacy per-segment re-derive.
     *
     * @param array<string, mixed>|null $probe Raw ffprobe result (as returned by
     *                                          {@see probe()}), or null.
     * @param string                     $codec Video codec being used for encoding.
     *
     * @return string|null FFmpeg video filter chain for tone mapping, or null if
     *                     not needed / not HDR / probe unavailable.
     *
     * @since SV-1.1(b)
     */
    public function resolveToneMapFilterFromProbe(?array $probe, string $codec): ?string
    {
        return $this->resolveToneMapFilterFromColorMeta(
            $probe === null ? null : $this->extractColorMetadata($probe),
            $codec
        );
    }

    /**
     * Resolves the HDR tone-map filter STRING from ALREADY-KNOWN color metadata —
     * without probing.
     *
     * This is the color-metadata core that {@see resolveToneMapFilterFromProbe()}
     * delegates to (that method just runs {@see extractColorMetadata()} first).
     * SV-1.1(a) calls it directly with the metadata sourced from the persisted
     * `media_streams` color columns
     * ({@see \Phlix\Media\Library\ItemRepository::getVideoStreamColorMetadata()}),
     * so a scanned item's tone-map filter is resolved with ZERO probe involvement.
     * Because the filter graph is decided by {@see isHdrColorMeta()} + config +
     * codec — NOT by the specific color values (both {@see buildZscaleToneMapFilter()}
     * and {@see buildLibplaceboToneMapFilter()} ignore them) — the string this
     * returns for column-sourced metadata is byte-identical to the probe-derived
     * string for the same file.
     *
     * @param array<string, mixed>|null $colorMeta Color metadata as returned by
     *     {@see extractColorMetadata()} /
     *     {@see \Phlix\Media\Library\ItemRepository::getVideoStreamColorMetadata()}, or null.
     * @param string                     $codec    Video codec being used for encoding.
     *
     * @return string|null FFmpeg video filter chain for tone mapping, or null if
     *                     not needed / not HDR / metadata unavailable.
     *
     * @since SV-1.1(a)
     */
    public function resolveToneMapFilterFromColorMeta(?array $colorMeta, string $codec): ?string
    {
        if ($colorMeta === null) {
            return null;
        }
        if (!$this->isHdrColorMeta($colorMeta)) {
            return null;
        }

        // Determine tone mapping mode from config (default: zscale)
        $toneMapMode = $this->config['tone_mapping_mode'] ?? 'zscale';

        // If prefer_hdr_output is true and codec supports HDR, return null
        // (output will be HDR10 instead of SDR tone mapping)
        if (($this->config['prefer_hdr_output'] ?? false) === true) {
            // Check if codec can handle HDR (hevc Main 10 or similar)
            if (in_array($codec, ['libx265', 'hevc_nvenc', 'hevc_vaapi', 'hevc_qsv'], true)) {
                return null;
            }
        }

        if ($toneMapMode === 'none') {
            return null;
        }

        // Generate the appropriate tone mapping filter chain
        return match ($toneMapMode) {
            'zscale' => $this->buildZscaleToneMapFilter($colorMeta),
            'libplacebo' => $this->buildLibplaceboToneMapFilter($colorMeta),
            default => null,
        };
    }

    /**
     * Detects whether FFmpeg was built with libplacebo filter support.
     *
     * Checks by running `ffmpeg -filters 2>/dev/null` and looking for the
     * libplacebo filter in the output. Result is cached after first check.
     * The run goes through {@see ShellTimeout} — SIGTERM at 10 s with SIGKILL
     * escalation after — so a hung ffmpeg cannot pin the caller indefinitely;
     * no output (failure, timeout, or missing `timeout` binary) reads as
     * "no libplacebo", the same direction the old unwrapped shell_exec fell
     * to when the binary was missing.
     *
     * @return bool True if libplacebo filter is available
     *
     * @since 0.36.0
     */
    private function detectLibplacebo(): bool
    {
        if ($this->hasLibplacebo !== null) {
            return $this->hasLibplacebo;
        }

        $output = ShellTimeout::ffmpegProbe(escapeshellarg($this->ffmpegPath) . ' -filters 2>/dev/null');

        $this->hasLibplacebo = is_string($output)
            && preg_match('/\blibplacebo\b/', $output) === 1;

        $this->logger->debug('Libplacebo detection', [
            'available' => $this->hasLibplacebo,
            'ffmpeg' => $this->ffmpegPath,
        ]);

        return $this->hasLibplacebo;
    }

    /**
     * Builds a zscale-based tone mapping filter chain.
     *
     * @param array<string, mixed> $colorMeta Color metadata from extractColorMetadata()
     *
     * @return string FFmpeg filter chain for zscale tone mapping
     *
     * @since 0.36.0
     */
    private function buildZscaleToneMapFilter(array $colorMeta): string
    {
        // Full HDR→SDR tone-map graph using zscale + hable tonemap:
        // 1. zscale=t=linear:npl=100   — convert to linear with npl (normalized peak light)
        // 2. format=gbrpf32le         — 32-bit float planar RGB for precision
        // 3. zscale=p=bt709           — set output primaries to BT.709
        // 4. tonemap=hable:desat=0    — hable tonemap curve, no desaturation
        // 5. zscale=t=bt709:m=bt709:r=tv — convert transfer & matrix to BT.709 TV range
        // 6. format=yuv420p          — 8-bit 4:2:0 for browser compatibility
        return 'zscale=t=linear:npl=100,format=gbrpf32le,'
            . 'zscale=p=bt709,tonemap=hable:desat=0,'
            . 'zscale=t=bt709:m=bt709:r=tv,format=yuv420p';
    }

    /**
     * Builds a libplacebo-based tone mapping filter chain.
     *
     * When FFmpeg was built with libplacebo support, emits a real
     * `libplacebo=tonemapping=...` filter graph for high-quality GPU-assisted
     * HDR→SDR tone mapping. When libplacebo is not available, falls back to
     * the zscale+tonemap software filter chain from SV-1.4.
     *
     * SV-1.5 fix: the previous graph used `peak=`/`input_color_space=`/
     * `input_primaries=`/`input_trc=`/`output_color_space=`/
     * `output_primaries=`/`output_trc=` — NONE of these option names exist on
     * the real `libplacebo` filter (confirmed on this box by running
     * `ffmpeg -h filter=libplacebo` and by actually executing the old filter
     * against a synthetic HDR-tagged input, which failed immediately with
     * `Error applying option 'peak' to filter 'libplacebo': Option not
     * found`). The real filter:
     *  - has NO `input_*`/`output_*` split — it reads the input color tags
     *    (space/primaries/transfer) directly off the decoded frame, and the
     *    `colorspace=`/`color_primaries=`/`color_trc=` options instead select
     *    the DESIRED OUTPUT tagging (mirroring what {@see buildZscaleToneMapFilter()}
     *    achieves with `zscale=t=bt709:m=bt709`), plus `range=` for the
     *    output color range (`tv` = legal/limited range, matching the zscale
     *    graph's trailing `r=tv`);
     *  - does NOT support manually setting a `peak` luminance value at all —
     *    peak detection is automatic via the (default-on) `peak_detect`
     *    option, so no peak option is emitted here.
     * `tonemapping=hable` is kept (the same filmic tone-mapping curve
     * {@see buildZscaleToneMapFilter()} uses via `tonemap=hable`).
     *
     * Verified end-to-end (not just option parsing) by constructing a
     * synthetic BT.2020/PQ-tagged test source and running this exact filter
     * string through real ffmpeg with a Vulkan device available
     * (`ffmpeg -f lavfi -i "testsrc,setparams=color_primaries=bt2020:
     * color_trc=smpte2084:colorspace=bt2020nc" -vf "<this filter>" -f null -`):
     * it exits 0 and produces `yuv420p(tv, bt709, progressive)` output — a
     * real, successful HDR→SDR tone-map, not merely a parseable command line.
     *
     * @param array<string, mixed> $colorMeta Color metadata from extractColorMetadata()
     *                                        (unused here — the real filter reads
     *                                        the input's own color tags from the
     *                                        frame rather than a manually-supplied
     *                                        input_* option; kept for signature
     *                                        parity with the zscale builder and
     *                                        potential future use, e.g. a
     *                                        source-primaries-aware output choice).
     *
     * @return string FFmpeg filter chain for libplacebo tone mapping (or zscale fallback)
     *
     * @since 0.36.0
     */
    private function buildLibplaceboToneMapFilter(array $colorMeta): string
    {
        // Fall back to zscale+tonemap if FFmpeg lacks libplacebo support.
        // The zscale path is the same software graph used by SV-1.4.
        if (!$this->detectLibplacebo()) {
            return $this->buildZscaleToneMapFilter($colorMeta);
        }

        // Real, verified libplacebo tone-mapping graph: `tonemapping=hable`
        // selects the tone-map curve; `colorspace=`/`color_primaries=`/
        // `color_trc=bt709` + `range=tv` request BT.709 SDR legal-range
        // output (peak luminance is auto-detected — no `peak` option exists).
        return 'libplacebo=tonemapping=hable:colorspace=bt709:'
            . 'color_primaries=bt709:color_trc=bt709:range=tv,format=yuv420p';
    }

    /**
     * Lazily builds the {@see SubtitleBurner} used for per-segment burn-in.
     *
     * @since SV-1.6
     */
    private function subtitleBurner(): SubtitleBurner
    {
        return $this->subtitleBurner ??= new SubtitleBurner($this);
    }

    /**
     * Resolves a `subtitle_burn_in` segment param into a filtergraph-escaped
     * `subtitles=`/`ass=` filter fragment for the LIVE per-segment pipeline
     * (SV-1.6) — wires {@see SubtitleBurner} into
     * {@see buildSegmentCommand()} / {@see buildHwaccelSegmentCommand()},
     * which previously never referenced subtitles at all.
     *
     * Gated on the caller supplying `$params['subtitle_burn_in']` — an array
     * shaped `['path' => string, 'format' => ?string, 'style' =>
     * ?array<string, mixed>]` — populated by
     * {@see \Phlix\Media\Transcoding\TranscodeManager} from a job's
     * (optional) `subtitle_burn_in_index` option, resolved against the
     * already-extracted `sub-{index}.vtt` sidecar. When the sidecar has not
     * been extracted yet (a background, best-effort step) this degrades
     * silently to "no burn-in for this segment" rather than failing the
     * encode, mirroring the existing subtitle-extraction failure tolerance.
     *
     * @param array<string, mixed> $params Segment params (see {@see buildSegmentCommand()}).
     *
     * @return string|null The burn-in filter fragment (e.g. `subtitles=/path/to/sub.vtt`),
     *                      or null when burn-in is not configured or the subtitle file
     *                      is not (yet) available on disk.
     *
     * @since SV-1.6
     */
    private function resolveSubtitleBurnInFilter(array $params): ?string
    {
        $burnIn = $params['subtitle_burn_in'] ?? null;
        if (!is_array($burnIn)) {
            return null;
        }

        $path = $burnIn['path'] ?? null;
        if (!is_string($path) || $path === '' || !is_file($path)) {
            return null;
        }

        $formatValue = $burnIn['format'] ?? null;
        $format = is_string($formatValue) ? SubtitleFormat::tryFrom($formatValue) : null;
        $format ??= SubtitleFormat::VTT;

        $style = $burnIn['style'] ?? [];
        if (!is_array($style)) {
            $style = [];
        }
        /** @var array{
         *     font_name?: string,
         *     font_size?: int,
         *     primary_color?: string,
         *     outline_color?: string,
         *     outline_thickness?: int,
         *     position?: string,
         *     margin?: int
         * } $style
         */
        $track = new SubtitleTrack(
            index: '0',
            language: 'und',
            label: '',
            format: $format,
            path: $path,
        );

        return $this->subtitleBurner()->getBurnInFilter($track, $style);
    }

    // S59 REMOVED the orphaned linear-CMAF path that used to sit here:
    // `buildCmafCommand()`, `startCmafTranscode()` and
    // `startCmafTranscodeWithSubtitles()`.
    //
    // It ran ONE `-f dash -hls_playlist 1` encode of the whole file up front,
    // emitting `manifest.mpd` + `master.m3u8` + `init-$RepresentationID$.m4s` +
    // `chunk-…m4s`. Nothing in `src/` had called it since the pipeline moved to
    // per-segment on-demand encodes: {@see TranscodeManager} launches every
    // encode through {@see self::startSegmentEncode()}, and its filenames
    // (`seg-v{id}-NNNNN.m4s` / `init-v{id}.m4s`, S56) are a different scheme
    // from the `chunk-` one this emitted, so the two could never have served
    // one job directory between them.
    //
    // It survived this long only as the best available REFERENCE for correct
    // CMAF output, pinned by one integration test. S56's
    // `Fmp4SegmentProductionTest` (real ffmpeg, parsed boxes) and S58's
    // `VodMpdSegmentResolutionTest` (real segments, every template expansion,
    // `ffmpeg -i manifest.mpd`) replaced that reference with one over the code
    // that actually runs, so the orphan went with S59.

    /**
     * Launches an FFmpeg command fully detached from the PHP process.
     *
     * Phlix runs on a long-lived Workerman event loop, so the synchronous
     * {@see self::probe()} (runProbeCommand() → runShellCapture(), timeout-wrapped)
     * MUST NOT be used in the request path — it would block the worker for the
     * entire encode. This backgrounds the command with `nohup ... &`, captures
     * output to `$outDir/ffmpeg.log`, and writes a `.complete` / `.failed`
     * marker on exit so readiness can be polled from disk (surviving worker
     * reloads, which an in-memory process handle would not).
     *
     * The marker decision uses an unambiguous `if <command>; then ...; else ...; fi`
     * form so it reflects ONLY the primary command's exit status, regardless of
     * `set -e` state. `$trailingCmds` (e.g. subtitle extraction) run inside the
     * `then` branch AFTER `.complete` is written — so they execute only on a
     * successful primary command and their own exit status can never flip the
     * job to `.complete`/`.failed`. (Contrast the old `cmd && extract || true &&
     * touch .complete` chain, where a left-associative `|| true` after the
     * extract group could mask a FAILED primary command and still touch
     * `.complete`.)
     *
     * Launch path (perf #10): the shell line goes through {@see runShellCapture()}, which
     * is coroutine-aware inside a Swoole coroutine and a blocking shell_exec() outside
     * one. This method is reached from the HTTP request path (TranscodeController →
     * ensureHlsJob(), when subtitle extraction is queued), so keep it inside a coroutine
     * there. Never replace the launch with a plain blocking call on that path.
     *
     * @param string             $command      The full primary FFmpeg command to run.
     * @param string             $outDir       Directory for the log and completion markers.
     * @param array<int, string> $trailingCmds Commands to run after a SUCCESSFUL primary
     *                                          command (each should be internally `|| true`
     *                                          so it cannot abort the post-success sequence).
     *
     * @return int OS process id of the background job (0 if launch failed).
     *
     * @since 0.23.0
     * @since SV-4.2 Applies transcode_timeout wrapper via buildDetachedCommand.
     */
    public function startDetached(string $command, string $outDir, array $trailingCmds = []): int
    {
        $timeoutSecs = $this->getTranscodeTimeout();
        $full = $this->buildDetachedCommand($command, $outDir, $trailingCmds, $timeoutSecs);

        $this->logger->debug('Starting detached HLS transcode', [
            'command' => $command,
            'timeout_secs' => $timeoutSecs,
        ]);

        // perf #10: the same coroutine-aware launch as the segment encode (see
        // launchDetachedSegment()). The line only forks and every output stream is
        // redirected, so this returns at the fork inside a coroutine, and it is no
        // longer a blocking shell_exec() on the HTTP request path.
        // An empty or whitespace-only result is a failed launch, the same as launchDetachedSegment():
        // the line always echoes the pid of the fork, so no output means the launch did not happen.
        $pid = $this->runShellCapture($full);
        if (!is_string($pid) || trim($pid) === '') {
            $this->logger->error('Failed to launch detached transcode');
            return 0;
        }

        return Detached::pidFromLaunch($pid);
    }

    /**
     * Get the configured transcode timeout in seconds.
     *
     * Reads the EFFECTIVE `config/ffmpeg.php` — file default merged with any
     * admin `ffmpeg.transcode_timeout` override — via
     * {@see \Phlix\Config\EffectiveConfig::file()}, which memoises the loaded
     * file per bootstrap generation. This replaced a direct `include` cached in
     * a method-level `static`, which bypassed the settings store entirely and
     * made the setting's schema `"restart": true` promise false.
     *
     * PUBLIC since Fix A′′′ (2026-11-06) for a second consumer:
     * {@see \Phlix\Media\Transcoding\TranscodeManager}'s dead-`.part`-temp purge
     * derives the provable death bound of an orphaned atomic-write temp from
     * THIS same value — the wrapper a detached encode actually runs under — so
     * the two can never disagree by configuration drift. (Mockability of this
     * seam in tests is the secondary, honest benefit.)
     *
     * @return int Timeout in seconds (0 = no timeout)
     *
     * @since SV-4.2
     */
    public function getTranscodeTimeout(): int
    {
        /** @var mixed $timeoutSecs */
        $timeoutSecs = \Phlix\Config\EffectiveConfig::file('ffmpeg')['transcode_timeout'] ?? null;

        return match (true) {
            is_int($timeoutSecs) => $timeoutSecs,
            is_string($timeoutSecs) && is_numeric($timeoutSecs) => (int) $timeoutSecs,
            default => 0,
        };
    }

    /**
     * Builds the full backgrounded launch string used by {@see self::startDetached()}.
     *
     * Factored out so the unambiguous marker structure can be asserted in tests
     * without actually spawning a process. The marker decision is an
     * `if <command>; then touch .complete; <trailing...>; else touch .failed; fi`
     * form: `.complete` is written ONLY when `$command` exits 0, and the
     * `$trailingCmds` (subtitle extraction) run inside `then` AFTER `.complete`,
     * so neither a `|| true` extract wrapper nor a failing extract can ever bridge
     * a FAILED primary command to `.complete`, nor flip a success to `.failed`.
     *
     * The entire command chain is wrapped in `timeout -k <grace> -s TERM
     * <seconds>` so the transcode is killed if it exceeds the configured
     * timeout and, since S-server-stream-01, escalates to SIGKILL of its
     * own process group after the grace window (SV-4.2: detached-ffmpeg
     * cancellation + apply transcode_timeout). Cancelling a whole-file
     * transcode IS that expiry escalation: the spawn runs under setsid,
     * so wrapper, shell and ffmpeg die together as one group.
     *
     * @param string             $command      The primary command.
     * @param string             $outDir       Marker / log directory.
     * @param array<int, string> $trailingCmds Post-success commands (each internally `|| true`).
     * @param int                $timeoutSecs Timeout in seconds (0 = no timeout).
     *
     * @return string The full `nohup setsid timeout -k <grace> -s TERM <secs> sh -c ... & echo $!` launch string.
     *
     * @since 0.25.0
     * @since SV-4.2 Applies transcode_timeout wrapper.
     * @since S-server-stream-01 Applies setsid + kill-after grace (grammar in Detached).
     *
     * @see \Phlix\Common\Process\Detached::buildLaunch() E-12 canonical grammar.
     */
    public function buildDetachedCommand(
        string $command,
        string $outDir,
        array $trailingCmds = [],
        int $timeoutSecs = 0
    ): string {
        // E-12: the sentinel if/then/else + trailing-chain + timeout/nohup grammar
        // is the shared spawn SSOT; this site opts INTO sentinels by passing
        // $outDir. Pinned byte-for-byte against the pre-migration capture, then
        // re-pinned for the S-server-stream-01 setsid/-k grammar by
        // tests/Unit/Common/Process/SpawnSiteCorpusTest.php.
        return Detached::buildLaunch(
            $command,
            $outDir . '/ffmpeg.log',
            $timeoutSecs,
            $outDir,
            $trailingCmds
        );
    }

    /**
     * Checks whether a process id is still running.
     *
     * Uses `posix_kill($pid, 0)` when ext-posix is present, otherwise probes
     * `/proc/{pid}`. Returns false for non-positive pids.
     *
     * @param int $pid Process id to check.
     *
     * @return bool True if the process appears to be alive.
     *
     * @since 0.23.0
     */
    public function isProcessRunning(int $pid): bool
    {
        // E-12: pid-liveness probe lives in the spawn-grammar SSOT.
        return Detached::isAlive($pid);
    }

    /**
     * Output strictness flag carried by EVERY mjpeg/image2 output this class builds.
     *
     * JPEG is inherently full-range YUV. Since ffmpeg 7.1 the mjpeg encoder
     * refuses limited-range (yuv420p) frames at default strictness —
     * "Non full-range YUV is non-standard, set strict_std_compliance to at
     * most unofficial to use it" — and treats the failed encoder-open as FATAL.
     * The case that made this a production break (not merely a strictness
     * debate): an output that flushes EMPTY — e.g. a batch entry whose input-side
     * `-ss` lands past EOF — never delivers a frame, so its encoder is opened at
     * the EOF flush with the default yuv420p and the WHOLE process aborts with
     * exit 234, killing sibling outputs that were writing fine. On 6.x/7.0 builds
     * the same check was a warning, exit 0, and the S-F19 partial-success contract
     * ("reachable frames written, out-of-range ones simply absent") held.
     * Measured 2026-10-08 against the exact command shapes: pre-7.1 builds exit 0
     * with or without this flag; 7.1+/master (N-127252) exit 234 without it and
     * exit 0 with it — restoring the documented partial-success semantics.
     *
     * Scope law: attached ONLY to mjpeg/image2 outputs (single thumbnail,
     * thumbnail batch, trickplay sprite sheet, BIF frames) — never to HLS/segment/
     * audio/subtitle commands, so relaxing compliance here cannot mask conformance
     * problems in streaming encodes. Pinned by the negative assertions in
     * {@see \Phlix\Tests\Unit\Media\Transcoding\FfmpegRunnerThumbnailBatchTest}.
     */
    private const MJPEG_STRICTNESS_ARGS = '-strict unofficial';

    /**
     * Builds the FFmpeg command line for a single-frame {@see generateThumbnail()}.
     *
     * Public builder (the {@see buildThumbnailBatchCommand()} grammar) so the
     * command SHAPE — including the mjpeg strictness flag — is testable without
     * invoking a real FFmpeg binary.
     *
     * @param string $inputPath  Source video path
     * @param string $outputPath Destination image path
     * @param int    $timeSeconds Timestamp to capture
     *
     * @return string The fully built, shell-escaped FFmpeg command line.
     *
     * @since SV-0.9 Extracted from generateThumbnail(); gains MJPEG_STRICTNESS_ARGS
     */
    public function buildThumbnailCommand(string $inputPath, string $outputPath, int $timeSeconds): string
    {
        return sprintf(
            '%s -y -hide_banner -loglevel error -i %s -ss %d -vframes 1 -q:v 2 %s -f image2 %s',
            escapeshellarg($this->ffmpegPath),
            escapeshellarg($inputPath),
            $timeSeconds,
            self::MJPEG_STRICTNESS_ARGS,
            escapeshellarg($outputPath)
        );
    }

    /**
     * Generates a thumbnail image from a video.
     *
     * @param string $inputPath Source video path
     * @param string $outputPath Destination image path
     * @param int|array<int> $timeSeconds Timestamp(s) to capture frame (default: 10)
     *
     * @return bool True if thumbnail generation succeeded
     *
     * @example
     * ```php
     * $success = $runner->generateThumbnail('/video.mkv', '/thumb.jpg', 30);
     * ```
     *
     * @since 0.11.0 Supports array of timestamps for batch extraction
     */
    public function generateThumbnail(string $inputPath, string $outputPath, int|array $timeSeconds = 10): bool
    {
        if (is_array($timeSeconds)) {
            return $this->generateThumbnailBatch($inputPath, $timeSeconds, $outputPath);
        }

        $cmd = $this->buildThumbnailCommand($inputPath, $outputPath, $timeSeconds);

        $output = [];
        $exitCode = 0;
        $this->runCoroutineAwareCommand($cmd, $output, $exitCode);
        return $exitCode === 0;
    }

    /**
     * Builds the FFmpeg command line for {@see generateThumbnailBatch()}.
     *
     * Extracted as its own public builder (matching {@see buildSegmentCommand()}
     * / {@see buildAudioSegmentCommand()} etc.) so the command SHAPE is directly
     * testable without invoking a real FFmpeg binary. (It used to name
     * `buildCmafCommand()` first; S59 deleted that orphan.)
     *
     * Each timestamp gets its **own** `-ss <timestamp> -i <inputPath>` pair so
     * every seek stays **input-side** (fast, demuxer-level keyframe seeking)
     * even though all N frames are pulled by a single FFmpeg process — FFmpeg
     * supports repeating `-i` for the same file with different per-input
     * options. All output groups are declared after every input, each pinned
     * to its own input occurrence via an explicit `-map <index>:v:0`; without
     * that, FFmpeg's default per-output stream auto-selection is free to pick
     * *any* already-open input, and since every input here is literally the
     * same file re-opened at a different offset, an unmapped output could
     * silently grab the wrong (or a duplicate) timestamp's frame.
     *
     * Every output group carries {@see self::MJPEG_STRICTNESS_ARGS}: an
     * out-of-range `-ss` leaves that output empty, and on ffmpeg 7.1+ the mjpeg
     * encoder-open at the EOF flush hard-aborts the WHOLE batch (exit 234) —
     * without the flag, one unreachable timestamp would poison every reachable
     * one. The pre-7.1 partial-success semantics the S-F19 contract documents
     * (reachable frames written, others absent) require the relaxation.
     *
     * @param string $inputPath Source video path
     * @param array<int> $timestamps Array of timestamps (seconds) to capture
     * @param string $outputDir Directory for output images (named frame_00000.jpg, frame_00001.jpg, etc.)
     *
     * @return string The fully built, shell-escaped FFmpeg command line.
     *
     * @since SV-0.9
     */
    public function buildThumbnailBatchCommand(string $inputPath, array $timestamps, string $outputDir): string
    {
        $timestamps = array_values($timestamps);

        $inputArgs = '';
        $outputArgs = '';
        foreach ($timestamps as $index => $timestamp) {
            $framePath = $outputDir . '/' . self::batchFrameFileName($index);

            // Input-side seek: `-ss` before its own `-i` re-open of the same
            // file performs a fast demuxer-level seek instead of decoding
            // from the start of the stream.
            $inputArgs .= sprintf(' -ss %d -i %s', (int) $timestamp, escapeshellarg($inputPath));

            // Explicit map ties this output to the input occurrence that
            // carries its matching seek offset (see docblock above). The
            // strictness flag leads the group (output options bind to the
            // filename that follows; placing it before -map keeps every
            // contiguous `-map … -vframes 1 …` shape pin intact).
            // `-q:v 2` is the same JPEG quality {@see buildThumbnailCommand()} uses for a
            // single frame. Without it the batch wrote frames about a third smaller than
            // the one-process-per-chapter path it replaced.
            $outputArgs .= sprintf(
                ' -q:v 2 %s -map %d:v:0 -vframes 1 %s',
                self::MJPEG_STRICTNESS_ARGS,
                $index,
                escapeshellarg($framePath)
            );
        }

        // Same background limits as the trickplay pass. A batch runs up to 20 inputs
        // in one process, and without a thread cap each decoder takes automatic
        // threads on the media-asset worker, competing with live playback.
        return sprintf(
            'nice -n %d %s -y -hide_banner -loglevel error -threads %d%s%s',
            self::TRICKPLAY_NICE_LEVEL,
            escapeshellarg($this->ffmpegPath),
            self::TRICKPLAY_DECODE_THREADS,
            $inputArgs,
            $outputArgs
        );
    }

    /**
     * File name {@see generateThumbnailBatch()} writes for the frame at a position.
     *
     * Public so a caller that renames the frames into their own names (the
     * chapter-thumbnail job does) reads the same spelling the batch writes.
     *
     * @param int $index Position of the timestamp in the batch, from 0.
     *
     * @return string `frame_NNNNN.jpg`
     */
    public static function batchFrameFileName(int $index): string
    {
        return 'frame_' . str_pad((string) $index, 5, '0', STR_PAD_LEFT) . '.jpg';
    }

    /**
     * Generates multiple thumbnails at different timestamps in a single command.
     *
     * Uses FFmpeg's capability to open the same input multiple times (once per
     * requested timestamp, each with its own fast input-side `-ss`) and emit
     * one image per input via an explicit `-map`, so N frames are captured by
     * a single FFmpeg process invocation. See {@see buildThumbnailBatchCommand()}
     * for the exact command shape.
     *
     * @param string $inputPath Source video path
     * @param array<int> $timestamps Array of timestamps to capture
     * @param string $outputDir Directory for output images (images named frame_00000.jpg, frame_00001.jpg, etc.)
     *
     * @return bool Best-effort / partial-success: true if at least one requested
     *              timestamp produced a non-empty frame file — so a batch mixing
     *              in-range and out-of-range timestamps still returns true, with
     *              only the reachable frames written. False only when the ffmpeg
     *              process failed outright (exit != 0) or not a single requested
     *              frame was written.
     *
     * @since 0.11.0
     * @since SV-0.9 Fixed the multi-timestamp command shape (all seek/output
     *        groups were previously bunched before one shared `-i`, which relied
     *        on ffmpeg's lenient tolerance of an input declared after the outputs
     *        plus a slow output-side seek — an arrangement not guaranteed correct
     *        by ffmpeg's documented option ordering; it did still render frames on
     *        ffmpeg 6.1.1, just via that non-guaranteed, slower path). Also
     *        verified at least one output file was actually written: FFmpeg exits
     *        0 even when every requested `-ss` lands past end-of-file (it just
     *        logs "Output file is empty" and skips that output), so exit code
     *        alone is not a reliable success signal for this command shape.
     */
    public function generateThumbnailBatch(string $inputPath, array $timestamps, string $outputDir): bool
    {
        if (empty($timestamps)) {
            return true;
        }

        $timestamps = array_values($timestamps);
        $cmd = $this->buildThumbnailBatchCommand($inputPath, $timestamps, $outputDir);

        $output = [];
        $exitCode = 0;
        $this->runCoroutineAwareCommand($cmd, $output, $exitCode);
        if ($exitCode !== 0) {
            return false;
        }

        foreach (array_keys($timestamps) as $index) {
            $framePath = $outputDir . '/' . self::batchFrameFileName($index);
            if (is_file($framePath) && filesize($framePath) > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Gets the configured FFmpeg binary path.
     *
     * @return string Path to the FFmpeg binary
     *
     * @since 0.11.0
     */
    public function getFfmpegPath(): string
    {
        return $this->ffmpegPath;
    }

    /**
     * Extracts a subtitle stream to a file.
     *
     * @param string $inputPath Source video path
     * @param string $outputPath Destination subtitle file path
     * @param int $streamIndex Subtitle stream index (default: 0)
     *
     * @return bool True if extraction succeeded
     *
     * @example
     * ```php
     * $success = $runner->extractSubtitle('/video.mkv', '/subs.srt', 0);
     * ```
     */
    public function extractSubtitle(string $inputPath, string $outputPath, int $streamIndex = 0): bool
    {
        $cmd = sprintf(
            '%s -y -hide_banner -loglevel error -i %s -map 0:s:%d -c:s copy %s',
            escapeshellarg($this->ffmpegPath),
            escapeshellarg($inputPath),
            $streamIndex,
            escapeshellarg($outputPath)
        );

        $output = [];
        $exitCode = 0;
        $this->runCoroutineAwareCommand($cmd, $output, $exitCode);
        return $exitCode === 0;
    }

    /**
     * Extracts one embedded TEXT subtitle stream to a WebVTT file, transcoding
     * the subtitle codec (ASS/SRT/mov_text → WebVTT) rather than copying it.
     *
     * Used by the on-demand subtitle endpoint so a direct-play client can fetch
     * a selectable caption track without a full transcode. Bitmap subtitles
     * (PGS/VobSub) have no text and will fail (return false).
     *
     * @param string $inputPath   Source media path
     * @param string $outputPath  Destination .vtt path
     * @param int    $streamIndex Per-type subtitle ordinal (the `0:s:{index}` selector)
     *
     * @return bool True when ffmpeg exits cleanly
     */
    public function extractSubtitleVtt(string $inputPath, string $outputPath, int $streamIndex = 0): bool
    {
        $cmd = sprintf(
            '%s -y -hide_banner -loglevel error -i %s -map 0:s:%d -c:s webvtt -f webvtt %s',
            escapeshellarg($this->ffmpegPath),
            escapeshellarg($inputPath),
            $streamIndex,
            escapeshellarg($outputPath)
        );

        $output = [];
        $exitCode = 0;
        $this->runCoroutineAwareCommand($cmd, $output, $exitCode);
        return $exitCode === 0;
    }

    /**
     * Checks if FFmpeg is available and executable.
     *
     * @return bool True if FFmpeg binary exists and is executable
     *
     * @example
     * ```php
     * if (!$runner->isAvailable()) {
     *     throw new RuntimeException('FFmpeg not installed');
     * }
     * ```
     */
    public function isAvailable(): bool
    {
        return file_exists($this->ffmpegPath) && is_executable($this->ffmpegPath);
    }

    /**
     * Gets the FFmpeg version string.
     *
     * The run goes through {@see ShellTimeout} — SIGTERM at 10 s with SIGKILL
     * escalation after, stderr quieted — so a hung binary cannot pin the
     * caller. Use the configured binary path — never a bare `ffmpeg` — so a
     * missing/invalid configured path reports null rather than silently
     * resolving a different binary on PATH. This also covers the old
     * `!isAvailable()` shell fallback: a binary `is_executable()` refuses to
     * see in a restricted web context still runs here through `/bin/sh`, and
     * a genuinely broken path still reads null (the merged-stderr trick that
     * fallback used could never satisfy the version regex, so quieting stderr
     * changes nothing observable).
     *
     * @return string|null Version string or null if unavailable
     *
     * @example
     * ```php
     * $version = $runner->getVersion(); // "6.1"
     * ```
     */
    public function getVersion(): ?string
    {
        $output = ShellTimeout::ffmpegProbe(escapeshellarg($this->ffmpegPath) . ' -version 2>/dev/null');
        if (!is_string($output)) {
            return null;
        }
        if (preg_match('/ffmpeg version (\S+)/', $output, $matches) === 1) {
            return $matches[1];
        }
        return null;
    }

    /**
     * Probes hardware acceleration capabilities and populates the registry.
     *
     * This method should be called at startup to detect available hardware
     * acceleration. It initializes the HwaccelRegistry singleton with the
     * detected capabilities.
     *
     * @param HwaccelRegistry|null $registry Optional custom registry (uses singleton if null)
     *
     * @return array<string, HwaccelCapability> Map of vendor name to capability
     *
     * @since 0.11.0
     */
    public function probeHardwareAcceleration(?HwaccelRegistry $registry = null): array
    {
        // Per-instance wiring runs regardless of the process-wide probe flag: every
        // runner must reference the (singleton) registry and honour its preferred-
        // accelerator config. Skipping this on the "already probed" fast path left
        // later-constructed runners with a null registry, so buildHwaccelSegmentCommand()
        // silently fell back to software even when hardware was available.
        $activeRegistry = $registry ?? HwaccelRegistry::getInstance();
        $this->hwaccelRegistry = $activeRegistry;

        // Set preferred accelerator from merged config if specified.
        // This affects getBestAcceleratorForCodec() selection order.
        $preferredAccelerator = $this->config['preferred_accelerator'] ?? null;
        if (is_string($preferredAccelerator) && $preferredAccelerator !== '') {
            $this->setPreferredAccelerator($preferredAccelerator);
        }

        $capabilities = $activeRegistry->getAll();

        if (self::$hwaccelProbed) {
            return $capabilities;
        }

        $this->logger->info('Hardware acceleration probed', [
            'vendors' => array_keys($capabilities),
            'preferred' => $preferredAccelerator,
        ]);

        self::$hwaccelProbed = true;

        return $capabilities;
    }

    /**
     * Gets the hardware acceleration registry.
     *
     * @return HwaccelRegistry|null
     *
     * @since 0.11.0
     */
    public function getHwaccelRegistry(): ?HwaccelRegistry
    {
        return $this->hwaccelRegistry;
    }

    /**
     * Extracts color metadata from a probe result.
     *
     * Parses the ffprobe JSON output to extract HDR-related color
     * information from the video stream.
     *
     * @param array<string, mixed> $probeResult Result from probe()
     *
     * @return array{
     *     color_space: string,
     *     color_transfer: string,
     *     color_primaries: string,
     *     max_luminance: float,
     *     avg_luminance: float
     * } Color metadata or defaults if not present
     *
     * @since 0.11.0
     */
    public function extractColorMetadata(array $probeResult): array
    {
        // Find the video stream
        $videoStream = null;
        $streams = $probeResult['streams'] ?? [];
        if (is_array($streams)) {
            foreach ($streams as $stream) {
                if (!is_array($stream)) {
                    continue;
                }
                if (($stream['codec_type'] ?? '') === 'video') {
                    $videoStream = $stream;
                    break;
                }
            }
        }

        if ($videoStream === null) {
            return [
                'color_space' => 'bt2020nc',
                'color_transfer' => 'bt709',
                'color_primaries' => 'bt2020',
                'max_luminance' => 1000.0,
                'avg_luminance' => 200.0,
            ];
        }

        $colorSpace = is_string($videoStream['color_space'] ?? null)
            ? $videoStream['color_space']
            : 'bt2020nc';
        $colorTransfer = is_string($videoStream['color_transfer'] ?? null)
            ? $videoStream['color_transfer']
            : 'bt709';
        $colorPrimaries = is_string($videoStream['color_primaries'] ?? null)
            ? $videoStream['color_primaries']
            : 'bt2020';

        // Default luminance values
        $maxLuminance = 1000.0;
        $avgLuminance = 200.0;

        // Try to extract luminance from side data or tags
        $tags = $videoStream['tags'] ?? null;
        if (is_array($tags)) {
            $masteringLuminance = $tags['mastering_display_luminance'] ?? null;
            if (is_string($masteringLuminance)) {
                if (preg_match('/max:(\d+(\.\d+)?)/', $masteringLuminance, $matches)) {
                    $maxLuminance = (float) $matches[1];
                }
            }

            $ambientLuminance = $tags['ambient_luminance'] ?? null;
            if (is_string($ambientLuminance)) {
                if (preg_match('/avg:(\d+(\.\d+)?)/', $ambientLuminance, $matches)) {
                    $avgLuminance = (float) $matches[1];
                }
            }
        }

        // Also check for max_luminance directly (some FFmpeg versions)
        if (isset($videoStream['max_luminance']) && is_numeric($videoStream['max_luminance'])) {
            $maxLuminance = (float) $videoStream['max_luminance'];
        }

        if (isset($videoStream['avg_luminance']) && is_numeric($videoStream['avg_luminance'])) {
            $avgLuminance = (float) $videoStream['avg_luminance'];
        }

        return [
            'color_space' => $colorSpace,
            'color_transfer' => $colorTransfer,
            'color_primaries' => $colorPrimaries,
            'max_luminance' => $maxLuminance,
            'avg_luminance' => $avgLuminance,
        ];
    }

    /**
     * Gets the configured default transcode output directory.
     *
     * @return string Transcode output directory
     *
     * @since 0.11.0
     */
    public function getTranscodeDir(): string
    {
        return $this->transcodeDir;
    }

    /**
     * Browser-safe pixel-format / profile flags for a software H.264/H.265 encode.
     *
     * Browser Media Source Extensions (and hls.js) can only decode 8-bit 4:2:0
     * H.264 (Baseline/Main/High). A 10-bit (High 10) or 4:2:2/4:4:4 source —
     * common for HEVC "Main 10" remuxes — would otherwise produce an output the
     * player loads but cannot decode, surfacing as "couldn't prepare a playable
     * version". Forcing `-pix_fmt yuv420p` (8-bit 4:2:0) plus an H.264
     * `-profile:v`/`-level` guarantees a decodable stream. Callers may override
     * any of `pix_fmt` / `profile` / `level` via $params (e.g. an HDR profile).
     *
     * @param array<string, mixed> $params
     */
    private function browserSafeVideoFlags(string $videoCodec, array $params): string
    {
        if ($videoCodec === 'libx264') {
            return ' -pix_fmt ' . ($this->argvParam($params, 'pix_fmt') ?? 'yuv420p')
                . ' -profile:v ' . ($this->argvParam($params, 'profile') ?? 'high')
                . ' -level ' . ($this->argvParam($params, 'level') ?? '4.1');
        }
        if ($videoCodec === 'libx265') {
            $pixFmt = $this->argvParam($params, 'pix_fmt');
            return $pixFmt !== null ? ' -pix_fmt ' . $pixFmt : '';
        }
        return '';
    }

    /**
     * The boundary every {@code segment_params} string must clear before it is
     * interpolated UNESCAPED into the ffmpeg argv (minors M-SERVER-77).
     *
     * Today the sole producer of these params is TranscodeManager
     * ({@code computeSegmentParams()} / {@code segmentParamsForRendition()}),
     * whose codec/preset values come from constants and the
     * {@see EncodeSettings} allow-list and whose `tone_map_filter` is one of
     * the two house filter graphs — every legitimate value is inside-domain by
     * construction. That trust-by-writer convention is exactly what this gate
     * refuses to depend on: one future param writer wired to request input, or
     * one hand-edited `transcode_jobs.segment_params` row, would otherwise
     * become argument injection inside the shell string (and inside the
     * `-vf` filter context — shell-verbatim single-quoted since
     * S-server-stream-13, where a metacharacter only survives as graph
     * poison rather than shell payload, but is still rejected outright).
     * A value outside its slot's family is
     * REJECTED before any command is built: fail loud, never sanitize. The
     * offending payload is deliberately never logged verbatim — it is the
     * injection attempt itself — only the slot name is.
     *
     * Subtitle burn-in fragments are NOT read here: they are assembled by
     * {@see SubtitleBurner} with its own filtergraph escaping.
     *
     * @param array<string, mixed> $params Segment params.
     * @param string               $key    Slot name, one of {@see self::ARGV_PARAM_BOUNDARIES}.
     *
     * @return string|null The validated value, or null when the slot is absent/empty.
     *
     * @throws \InvalidArgumentException When the value is outside the slot's allowlist.
     */
    private function argvParam(array $params, string $key): ?string
    {
        $value = self::paramString($params, $key);
        if ($value === null) {
            return null;
        }

        $pattern = self::ARGV_PARAM_BOUNDARIES[$key];
        if (preg_match($pattern, $value) === 1) {
            return $value;
        }

        $this->logger->error('Segment param rejected at the ffmpeg argv boundary', [
            'param' => $key,
        ]);
        throw new \InvalidArgumentException(sprintf(
            'transcode segment param "%s" is outside the ffmpeg argv allowlist; refusing to build the command',
            $key
        ));
    }

    /**
     * Browser-safe channel count (`-ac`) for a RE-ENCODED audio stream.
     *
     * Browser MSE / hls.js reliably parse only the STANDARD AAC channel
     * configurations. A 5.1(side) AC-3 source (side channels SL/SR) does NOT
     * map to AAC's standard `channel_configuration=6`: FFmpeg's native `aac`
     * encoder emits a PCE and writes `channel_configuration=0` in the ADTS
     * header, which hls.js cannot parse — it fails to build the audio MSE
     * SourceBuffer and the whole player load errors even on valid 8-bit H.264
     * video. Stereo (`channel_configuration=2`) is universally browser-safe,
     * and surround-in-browser is unreliable anyway, so we DEFAULT a re-encode to
     * stereo whenever the caller did not already pin a browser-safe channel
     * count (a positive value <= 2). This mirrors how browserSafeVideoFlags()
     * guarantees 8-bit output regardless of the caller, so any future producer
     * that forgets `audio_channels` still yields a browser-decodable stream.
     *
     * NOTE: a clean alternative would be to normalize a 5.1(side) layout to
     * standard 5.1 (`-af aformat=channel_layouts=5.1` / channelmap) so the ADTS
     * carries `channel_configuration=6` and surround is preserved; we DEFAULT to
     * stereo for safety and only keep an explicit browser-safe channel pin.
     * Callers must NOT invoke this on the `audio_codec === 'copy'` (passthrough /
     * direct-play) path — a stream copy keeps the source layout untouched.
     *
     * @param array<string, mixed> $params
     */
    private static function browserSafeAudioChannels(array $params): int
    {
        $channels = self::paramInt($params, 'audio_channels');
        if ($channels !== null && $channels > 0 && $channels <= 2) {
            return $channels;
        }
        return 2;
    }

    /**
     * Per-slot allowlists for every segment param read into the argv unescaped
     * ({@see self::argvParam()}, minors M-SERVER-77). Families mirror the
     * legitimate producers' closed sets: ffmpeg codec/encoder names, x264/x265
     * preset words, pixel-format and profile tokens are `[A-Za-z0-9_]+`;
     * `level` is numeric (`4.1` or `41`); audio bitrates are `<digits>` with an
     * optional k/K/m/M suffix (`128k`); the threaded `tone_map_filter` is an
     * ffmpeg filtergraph restricted to the shell- and quote-safe token set the
     * two house graphs (zscale/libplacebo) actually use — letters, digits,
     * `_ = : % ,` — which excludes every character (`" ' \ $ ` ; space & | < >`)
     * that could break out of the `-vf` quoting at the shell level (single-
     * quoted verbatim since S-server-stream-13; the allowlist predates and
     * independently outlives that change as the graph-level belt) or splice
     * an extra filter onto the graph. Length caps
     * keep a bloated row from smearing across the process table.
     *
     * @var array<string, string>
     */
    private const ARGV_PARAM_BOUNDARIES = [
        'video_codec' => '/^[A-Za-z0-9_]{1,64}$/',
        'audio_codec' => '/^[A-Za-z0-9_]{1,64}$/',
        'preset' => '/^[A-Za-z0-9_]{1,64}$/',
        'pix_fmt' => '/^[A-Za-z0-9_]{1,64}$/',
        'profile' => '/^[A-Za-z0-9_]{1,64}$/',
        'level' => '/^[0-9]{1,3}(\.[0-9]{1,3})?$/',
        'audio_bitrate' => '/^[0-9]{1,7}[kKmM]?$/',
        'tone_map_filter' => '/^[A-Za-z0-9_=:%,]{1,4096}$/',
    ];

    /**
     * Extracts a string value from a mixed parameter array.
     *
     * Returns the value when it is a non-empty string; otherwise null. Numeric
     * scalars are coerced to their string form to remain backwards-compatible
     * with callers that pass numbers as strings (e.g. '128k').
     *
     * NOTE (minors M-SERVER-77): reading through this helper is FINE for
     * comparison/dispatch (callers test the value, they do not splice it).
     * Anything that reaches the ffmpeg argv UNESCAPED must instead go through
     * {@see self::argvParam()} — the boundary allowlist.
     *
     * @param array<string, mixed> $params
     */
    public static function paramString(array $params, string $key): ?string
    {
        $value = $params[$key] ?? null;
        if (is_string($value)) {
            return $value !== '' ? $value : null;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        return null;
    }

    /**
     * Extracts an integer value from a mixed parameter array.
     *
     * Returns the value when it is an int or a numeric string; otherwise null.
     *
     * @param array<string, mixed> $params
     */
    public static function paramInt(array $params, string $key): ?int
    {
        $value = $params[$key] ?? null;
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }
        if (is_float($value)) {
            return (int) $value;
        }
        return null;
    }

    /**
     * E-12: the canonical fit-scale filter fragment (both original call sites
     * were byte-identical; folded without touching an emitted byte).
     */
    private static function scaleToFitFilter(int $width, int $height): string
    {
        return "scale={$width}:{$height}:force_original_aspect_ratio=decrease:force_divisible_by=2";
    }

    /**
     * E-12: canonical `-vf` assembly for a composed filter list.
     *
     * S-server-stream-13: the graph is emitted inside a shell SINGLE-quoted
     * context via escapeshellarg(), so its bytes reach ffmpeg verbatim. The
     * former double-quoted `-vf "…"` shape left every `$` and backtick that
     * made it through the upstream whitelists shell-live in the spawned
     * command string; single-quoting closes that whole character class at
     * the shell boundary, and escapeshellarg's own `'\''` surgery keeps the
     * filtergraph-level quotes (e.g. force_style='…') byte-intact. Graph-
     * level integrity (no smuggled `,`/`:`/`'` separators) remains the
     * whitelists' and SubtitleBurner's filtergraphEscape()'s job.
     *
     * @param array<int, string> $filters
     */
    private static function videoFilterArg(array $filters): string
    {
        return ' -vf ' . escapeshellarg(implode(',', $filters));
    }

    /**
     * Builds an FFmpeg command that produces ONE on-demand HLS segment.
     *
     * This backs the seek-aware VOD pipeline: instead of a single linear encode
     * that grows a live playlist, the media playlist is published complete up front
     * and each MPEG-TS segment is produced only when the player fetches it. Any
     * segment — including one far past what has been produced so far — is produced
     * directly by fast-seeking the source, so the user can seek anywhere.
     *
     * Two segment shapes are produced, selected per-stream by the codec params:
     *
     * 1. TRANSCODED RUNG (the ABR-ladder default; validated on 10-bit HEVC MKVs).
     *    Video is re-encoded with a capped-CRF recipe:
     *      - `-ss {start} -i input` — accurate fast input seek to the segment start.
     *      - `-t {duration}` — encode exactly this segment's window.
     *      - `-preset`/`-crf` — quality-driven encode (libx264/libx265 defaults kept
     *        when the caller omits them, so legacy callers are unaffected).
     *      - `-maxrate`/`-bufsize` — a hard VBV ceiling derived by A2's
     *        `Rendition::maxrate()` (≈1.07×target) / `Rendition::bufsize()` (2×maxrate)
     *        so the stream never exceeds the rung's advertised `BANDWIDTH`. Emitted
     *        ONLY when the caller passes `maxrate`/`bufsize`; absent them the encode
     *        stays CRF-only (unchanged legacy behaviour). A bare `-b:v` is
     *        deliberately NOT set — it would disable CRF mode; the cap is the VBV pair.
     *      - `-vf scale=…` — the per-rung downscale (`width`/`height`).
     *      - `-force_key_frames expr:eq(n,0)` — the first output frame is an IDR, so
     *        every segment is independently decodable (EXT-X-INDEPENDENT-SEGMENTS).
     *        The expression matches frame INDEX zero. It must NOT be a time-based
     *        `gte(t,0)`: that predicate is true for every frame, so ffmpeg emits an
     *        ALL-INTRA stream, and under the rung's `-maxrate` VBV ceiling the encoder
     *        pins QP at maximum — visible as heavy vertical column smearing.
     *      - `browserSafeVideoFlags()` — `-pix_fmt`/`-profile:v`/`-level` (the `level`
     *        is honoured per-rung from `params['level']`).
     *    The `-force_key_frames`, `-t`, `-output_ts_offset`, and `-muxdelay`/
     *    `-muxpreload` framing are IDENTICAL across every transcoded rung — only the
     *    scale/bitrate/level differ — so hls.js can ABR-switch between rungs at any
     *    segment boundary seamlessly.
     *
     * 2. STREAM-COPY "Original" (plan §1 D4). When `video_codec` is `copy` the segment
     *    is a genuine `-c:v copy` (near-zero CPU): no `-preset`/`-crf`/scale/`-maxrate`/
     *    `-bufsize`/`browserSafeVideoFlags()`, and — critically — NO `-force_key_frames`
     *    (a stream copy cannot synthesise a keyframe at an arbitrary point). Because
     *    `-ss` before `-i` fast-seeks to the nearest PRECEDING source keyframe, a copy
     *    segment's actual start may drift up to one source GOP length from the nominal
     *    boundary. That is acceptable for a manually-pinned "Original" variant (the
     *    source is already HLS-safe H.264 + AAC) but is exactly why copy is NOT used
     *    for the ABR-switching rungs, which must stay frame-aligned. `-output_ts_offset`
     *    and `-muxdelay 0 -muxpreload 0` still apply to anchor the segment's PTS for
     *    playlist concatenation.
     *
     * Audio mirrors the same split: `audio_codec = copy` → `-c:a copy` (no
     * `-b:a`/`-ac`); otherwise re-encode to AAC (re-encoding avoids priming/alignment
     * artefacts at the boundary a fast-seek copy would introduce). The video and audio
     * codec decisions are INDEPENDENT, so mixed segments are fully supported — an
     * H.264 source with non-AAC audio yields video copy + audio re-encode, and the
     * reverse yields video re-encode + audio copy.
     *
     * @param string               $inputPath Source media file.
     * @param string               $outFile   Absolute path to write the .ts segment to.
     * @param float                $start     Segment start offset in seconds.
     * @param float                $duration  Segment length in seconds.
     * @param array<string, mixed> $params    Encode params: `video_codec`
     *                                         (`libx264`/`libx265`/`copy`), `preset`,
     *                                         `crf`, `video_bitrate`/`maxrate`/`bufsize`
     *                                         (bps; capped-CRF VBV ceiling — `-maxrate`/
     *                                         `-bufsize` are emitted, never a bare
     *                                         `-b:v`), `pix_fmt`/`profile`/`level`,
     *                                         `width`/`height` (downscale),
     *                                         `audio_codec` (`aac`/…/`copy`),
     *                                         `audio_bitrate`, `audio_channels`,
     *                                         `encode_threads` (optional int; a positive
     *                                         value sets the libx264 `-threads` for this
     *                                         launch only, clamped to 1..64; absent or
     *                                         <= 0 uses `segment_encode_threads`),
     *                                         `subtitle_burn_in` (SV-1.6; optional
     *                                         `['path' => string, 'format' => ?string,
     *                                         'style' => ?array]` — see
     *                                         {@see resolveSubtitleBurnInFilter()}).
     *
     * @return string The complete FFmpeg segment command.
     */
    public function buildSegmentCommand(
        string $inputPath,
        string $outFile,
        float $start,
        float $duration,
        array $params
    ): string {
        $startArg = self::seconds($start);
        $durArg = self::seconds($duration);

        // P3B multi-audio: when the master carries a shared AUDIO group, every video
        // variant segment is VIDEO-ONLY (`-an`) — sound travels in the audio-only
        // renditions instead, so muxing a (possibly wrong) audio track here would
        // duplicate and desync it.
        $videoOnly = ($params['video_only'] ?? false) === true;

        // Accurate input seek BEFORE -i so the decode starts at the segment boundary.
        $cmd = sprintf('%s -nostdin -y -hide_banner -loglevel error', escapeshellarg($this->ffmpegPath));
        $cmd .= ' -ss ' . $startArg;
        // perf #5: an INPUT-side `-threads` caps the software decoder's frame-thread
        // pool (the output-side cap below only sizes the encoder). A stream copy
        // decodes nothing, so it takes no flag. The hardware builders are separate
        // methods and never reach this line.
        if ($this->argvParam($params, 'video_codec') !== 'copy') {
            $decodeThreads = $this->resolveSegmentDecodeThreads();
            if ($decodeThreads > 0) {
                $cmd .= ' -threads ' . $decodeThreads;
            }
        }
        $cmd .= ' -i ' . escapeshellarg($inputPath);
        $cmd .= ' -t ' . $durArg;

        // Video: first video track always. Audio: either a specific AUDIO-RELATIVE
        // stream index (P3B-S3 multi-audio, via audio_stream_index param — the N of
        // `-map 0:a:N`, NOT the global ffprobe index) or the first audio track.
        $audioStreamIndex = self::paramInt($params, 'audio_stream_index');
        $cmd .= ' -map 0:v:0';
        if (!$videoOnly) {
            if ($audioStreamIndex !== null && $audioStreamIndex >= 0) {
                // Map the Nth AUDIO stream (audio-relative, e.g. -map 0:a:1 = second audio track).
                $cmd .= sprintf(' -map 0:a:%d', $audioStreamIndex);
            } else {
                // Default: first audio track (backward compatible).
                $cmd .= ' -map 0:a:0?';
            }
        }
        $cmd .= ' -dn -sn';

        // Video: a transcoded rung (capped-CRF) OR a genuine stream copy for "Original".
        $videoCodec = $this->argvParam($params, 'video_codec') ?? 'libx264';
        if ($videoCodec === 'copy') {
            // Genuine passthrough: no encoder/scale flags and NO force_key_frames
            // (a copy cannot synthesise a keyframe mid-GOP). See the method docblock
            // for why this is Original-only and never used for ABR-switching rungs.
            $cmd .= ' -c:v copy';
        } else {
            $cmd .= ' -c:v ' . $videoCodec;
            if ($videoCodec === 'libx264' || $videoCodec === 'libx265') {
                $cmd .= ' -preset ' . ($this->argvParam($params, 'preset') ?? 'veryfast');
                $defaultCrf = $videoCodec === 'libx265' ? 28 : 23;
                $cmd .= ' -crf ' . (self::paramInt($params, 'crf') ?? $defaultCrf);
            }
            // playback-lag wave C: cap the thread pool on the SOFTWARE libx264
            // encode only (contention fairness — see config/ffmpeg.php's
            // segment_encode_threads). Deliberately absent on the copy branch
            // (nothing to cap), the audio builders, libx265 rungs, and every
            // hw-accel builder (GPU venues are not the starved ones).
            if ($videoCodec === 'libx264') {
                $encodeThreads = $this->resolveLaunchEncodeThreads($params);
                if ($encodeThreads > 0) {
                    $cmd .= ' -threads ' . $encodeThreads;
                }
            }
            // Per-rung VBV ceiling (capped CRF): a quality-driven encode that still
            // never exceeds the rung's advertised BANDWIDTH. Emitted only when the
            // caller supplies the rung cap; no bare -b:v (it would disable CRF mode).
            $maxrate = self::paramInt($params, 'maxrate');
            if ($maxrate !== null && $maxrate > 0) {
                $cmd .= ' -maxrate ' . $maxrate;
            }
            $bufsize = self::paramInt($params, 'bufsize');
            if ($bufsize !== null && $bufsize > 0) {
                $cmd .= ' -bufsize ' . $bufsize;
            }
            $width = self::paramInt($params, 'width');
            $height = self::paramInt($params, 'height');

            // P6: HDR tone-mapping — apply when hwaccel is enabled (passed in params) and
            // the source is HDR. Software encoders (libx264/libx265) output 8-bit 4:2:0 and
            // cannot encode HDR directly, so HDR sources always need tone-mapping to SDR.
            // This mirrors the logic in buildHwaccelSegmentCommand for the fallback path
            // when hwaccel is enabled but temporarily unavailable (returns null).
            $require_hdr_tone_map = ($params['require_hdr_tone_map'] ?? false) === true;
            $filters = [];
            // SV-1.1(b): prefer the tone-map filter STRING resolved ONCE at
            // job-creation time (TranscodeManager::computeSegmentParams) and
            // threaded through segment_params — using it directly means ZERO
            // per-segment probe()/needsToneMapping()/getToneMappingProfile()
            // re-derivation (which is what caused the per-segment ffprobe storm).
            $threadedToneMapFilter = $this->argvParam($params, 'tone_map_filter');
            if ($require_hdr_tone_map && $threadedToneMapFilter !== null) {
                $filters[] = $threadedToneMapFilter;
            } elseif ($require_hdr_tone_map || $this->needsToneMapping($inputPath)) {
                // Legacy fallback: pre-SV-1.1(b) persisted params / un-rescanned
                // items where the filter string was not threaded. Re-derive from
                // the input. probe() is memoised by path+stamp, so this is at most
                // one ffprobe per file per worker lifetime, except for a racy stamp
                // (a mtime or ctime within ProbeCache::RACY_WINDOW_SECONDS of now, or
                // ahead of it by no more than ProbeCache::MAX_FUTURE_SKEW_SECONDS),
                // which is not memoised: then each probe() call runs one ffprobe until
                // the clock passes the stamp plus the window. When require_hdr_tone_map
                // is unset, an HDR source calls probe() twice, once through
                // needsToneMapping() above and once through getToneMappingProfile() here,
                // so a racy HDR file costs two launches per segment build.
                $toneMapFilter = $this->getToneMappingProfile($inputPath, $outFile, $videoCodec);
                if ($toneMapFilter !== null && $toneMapFilter !== '') {
                    $filters[] = $toneMapFilter;
                }
            }
            // SV-1.6: subtitle burn-in — a software (libass) filter, so it must run
            // BEFORE any scale (scale operates on the already-composited frame) and,
            // for the hwaccel builder below, before the hardware-surface hwupload.
            $subtitleBurnInFilter = $this->resolveSubtitleBurnInFilter($params);
            if ($subtitleBurnInFilter !== null) {
                $filters[] = $subtitleBurnInFilter;
            }
            if ($width !== null && $height !== null) {
                $filters[] = self::scaleToFitFilter($width, $height);
            }
            if (!empty($filters)) {
                $cmd .= self::videoFilterArg($filters);
            }
            // IDR at the segment start → independently decodable, frame-aligned segment.
            // MUST be `eq(n,0)` (frame INDEX zero), not `gte(t,0)`: `t >= 0` holds for
            // EVERY frame, which forces an all-intra encode. Under the rung's VBV cap
            // that starves each intra frame of bits and produces gross vertical column
            // artefacts. See buildHwaccelSegmentCommand() for the mirrored expression.
            $cmd .= ' -force_key_frames ' . escapeshellarg('expr:eq(n,0)');
            $cmd .= $this->browserSafeVideoFlags($videoCodec, $params);
        }

        // Audio: dropped entirely for a video-only (audio-group) variant segment,
        // else re-encode to AAC by default, or a genuine stream copy when asked.
        if ($videoOnly) {
            $cmd .= ' -an';
        } else {
            $audioCodec = $this->argvParam($params, 'audio_codec') ?? 'aac';
            if ($audioCodec === 'copy') {
                $cmd .= ' -c:a copy';
            } else {
                $cmd .= ' -c:a ' . $audioCodec;
                $cmd .= ' -b:a ' . ($this->argvParam($params, 'audio_bitrate') ?? '128k');
                // Force a browser-safe channel layout (stereo by default) so a
                // 5.1(side) AC-3 source can't yield channel_configuration=0 AAC
                // that hls.js refuses to parse. See browserSafeAudioChannels().
                $cmd .= ' -ac ' . self::browserSafeAudioChannels($params);

                // SV-3.3: loudness normalization (ebur128/loudnorm filter)
                $loudnormFilter = $this->buildLoudnormFilter($params);
                if ($loudnormFilter !== null) {
                    $cmd .= ' -af "' . $loudnormFilter . '"';
                }
            }
        }

        $cmd .= self::muxerTail($params, $outFile, $startArg);

        return $cmd;
    }

    /**
     * Builds an FFmpeg command that produces ONE on-demand AUDIO-ONLY HLS segment
     * (P3B multi-audio: the `seg-a{N}-NNNNN.ts` renditions behind each
     * `#EXT-X-MEDIA:TYPE=AUDIO` entry).
     *
     * Contract: `-vn` (no video decode/encode at all — an audio segment must be
     * near-free to produce), `-map 0:a:{n}` where `n` is the AUDIO-RELATIVE stream
     * index (`audio_stream_index` param, default 0), AAC at `audio_bitrate`
     * (default 128k), muxed as MPEG-TS with the same `-ss`/`-t`/`-output_ts_offset`
     * segment framing as {@see buildSegmentCommand()} so audio and video segments
     * stay aligned on the shared VOD timeline.
     *
     * @param string               $inputPath Source media file.
     * @param string               $outFile   Absolute path to write the .ts segment to.
     * @param float                $start     Segment start offset in seconds.
     * @param float                $duration  Segment length in seconds.
     * @param array<string, mixed> $params    `audio_stream_index` (audio-relative),
     *                                        `audio_codec` (default aac),
     *                                        `audio_bitrate` (default 128k),
     *                                        `audio_channels` (optional).
     *
     * @return string The complete FFmpeg audio-only segment command.
     */
    public function buildAudioSegmentCommand(
        string $inputPath,
        string $outFile,
        float $start,
        float $duration,
        array $params
    ): string {
        $startArg = self::seconds($start);
        $durArg = self::seconds($duration);
        $audioStreamIndex = self::paramInt($params, 'audio_stream_index') ?? 0;
        if ($audioStreamIndex < 0) {
            $audioStreamIndex = 0;
        }

        $cmd = sprintf('%s -nostdin -y -hide_banner -loglevel error', escapeshellarg($this->ffmpegPath));
        $cmd .= ' -ss ' . $startArg;
        $cmd .= ' -i ' . escapeshellarg($inputPath);
        $cmd .= ' -t ' . $durArg;
        // No video at all; map exactly the requested audio track (audio-relative N).
        $cmd .= ' -vn -dn -sn';
        $cmd .= sprintf(' -map 0:a:%d', $audioStreamIndex);

        $audioCodec = $this->argvParam($params, 'audio_codec') ?? 'aac';
        if ($audioCodec === 'copy') {
            // Audio renditions must stay AAC so every #EXT-X-MEDIA entry matches the
            // advertised mp4a.40.2 — a copy could smuggle a non-HLS codec through.
            $audioCodec = 'aac';
        }
        $cmd .= ' -c:a ' . $audioCodec;
        $cmd .= ' -b:a ' . ($this->argvParam($params, 'audio_bitrate') ?? '128k');
        // Force a browser-safe channel layout (stereo by default) so a 5.1(side)
        // AC-3 source can't yield channel_configuration=0 AAC that hls.js refuses
        // to parse. See browserSafeAudioChannels().
        $cmd .= ' -ac ' . self::browserSafeAudioChannels($params);

        // SV-3.3: loudness normalization (ebur128/loudnorm filter)
        $loudnormFilter = $this->buildLoudnormFilter($params);
        if ($loudnormFilter !== null) {
            $cmd .= ' -af "' . $loudnormFilter . '"';
        }

        // Same timeline anchoring / container selection as the video segments.
        $cmd .= self::muxerTail($params, $outFile, $startArg);

        return $cmd;
    }

    /**
     * Builds an FFmpeg loudnorm filter string for audio loudness normalization.
     *
     * The loudnorm filter performs EBU R128 loudness normalization. It can be
     * used in single-pass mode (with target values only) or two-pass mode
     * (first pass measures, second pass applies with measured values).
     *
     * Common target values:
     *   - Podcast/Online: I=-16, LRA=11, TP=-1.5
     *   - Broadcast: I=-23, LRA=7, TP=-2.0
     *   - Streaming (Netflix-style): I=-27, LRA=2.0, TP=-2.0
     *
     * @param array<string, mixed> $params Params with 'loudnorm' key:
     *                                      - I (float): Integrated loudness target (dB LUFS)
     *                                      - LRA (float): Loudness range target (dB LU)
     *                                      - TP (float): True peak maximum (dBTP)
     *                                      - measured_I (float): Measured integrated (2nd pass)
     *                                      - measured_LRA (float): Measured LRA (2nd pass)
     *                                      - measured_TP (float): Measured true peak (2nd pass)
     *                                      - measured_thresh (float): Measured threshold (2nd pass)
     *
     * @return string|null FFmpeg audio filter string, or null when not configured
     *
     * @since 0.74.0
     */
    public function buildLoudnormFilter(array $params): ?string
    {
        $loudnorm = $params['loudnorm'] ?? null;
        if (!is_array($loudnorm)) {
            return null;
        }

        $integrated = $loudnorm['I'] ?? null;
        if (!is_numeric($integrated)) {
            return null;
        }

        $parts = [];
        $parts[] = 'I=' . (float) $integrated;

        if (isset($loudnorm['LRA']) && is_numeric($loudnorm['LRA'])) {
            $parts[] = 'LRA=' . (float) $loudnorm['LRA'];
        }
        if (isset($loudnorm['TP']) && is_numeric($loudnorm['TP'])) {
            $parts[] = 'TP=' . (float) $loudnorm['TP'];
        }

        // Second-pass measured values (from first pass analysis)
        if (isset($loudnorm['measured_I']) && is_numeric($loudnorm['measured_I'])) {
            $parts[] = 'measured_I=' . (float) $loudnorm['measured_I'];
        }
        if (isset($loudnorm['measured_LRA']) && is_numeric($loudnorm['measured_LRA'])) {
            $parts[] = 'measured_LRA=' . (float) $loudnorm['measured_LRA'];
        }
        if (isset($loudnorm['measured_TP']) && is_numeric($loudnorm['measured_TP'])) {
            $parts[] = 'measured_TP=' . (float) $loudnorm['measured_TP'];
        }
        if (isset($loudnorm['measured_thresh']) && is_numeric($loudnorm['measured_thresh'])) {
            $parts[] = 'measured_thresh=' . (float) $loudnorm['measured_thresh'];
        }

        return 'loudnorm=' . implode(':', $parts);
    }

    /**
     * Builds a hardware-accelerated segment encode command.
     *
     * Uses the hwaccel registry to select the best encoder for the codec,
     * and builds the appropriate command with hardware-specific flags for
     * segment production. Falls back to null if no hardware encoder is
     * available.
     *
     * HDR tone-mapping is applied when:
     * - The source content is HDR (HLG or HDR10)
     * - AND either `require_hdr_tone_map` is set in params, OR the hardware
     *   encoder does not natively support HDR output (all current hwaccel
     *   encoders output 8-bit 4:2:0, so HDR content always needs tone-map)
     *
     * @param string $inputPath Source media file path
     * @param string $outFile Absolute final segment path
     * @param float $start Segment start offset in seconds
     * @param float $duration Segment length in seconds
     * @param array<string, mixed> $params Encode params (same as buildSegmentCommand)
     *
     * @return string|null The complete FFmpeg segment command, or null if hwaccel unavailable
     *
     * @since 0.36.0
     */
    public function buildHwaccelSegmentCommand(
        string $inputPath,
        string $outFile,
        float $start,
        float $duration,
        array $params
    ): ?string {
        $capability = $this->resolveHwaccelCapability($params);
        if ($capability === null) {
            return null;
        }

        return $this->assembleHwaccelSegmentCommand($capability, $inputPath, $outFile, $start, $duration, $params);
    }

    /**
     * Concrete rung codec → generic registry codec key. One table shared by the
     * capability resolution and the assembler, so the two can never disagree
     * about which codec a rung requests.
     */
    private const GENERIC_CODEC_BY_RUNG = ['libx264' => 'h264', 'libx265' => 'hevc'];

    /**
     * Resolves the capability the hwaccel path would splice for these params.
     *
     * Single source of truth for the probe trigger + codec mapping + registry
     * lookup, shared by {@see buildHwaccelSegmentCommand()} (direct callers)
     * and the runtime launch selection ({@see resolveSegmentEncodeCommand()})
     * — so the selection's vendor gate can never diverge from what the builder
     * itself would resolve. Emits the same warning the builder has always
     * logged when the probe resolves nothing for the rung's codec.
     *
     * @param array<string, mixed> $params Encode params (same as buildSegmentCommand)
     *
     * @return HwaccelCapability|null The resolved capability, or null when the
     *                                probe resolves none
     */
    private function resolveHwaccelCapability(array $params): ?HwaccelCapability
    {
        // Ensure hardware acceleration has been probed before we consult the
        // capability registry. The probe is idempotent (guarded by $hwaccelProbed),
        // so this is a one-time cost per worker even though this resolution is on
        // the per-segment hot path. Logged at debug level only.
        if (!self::$hwaccelProbed) {
            $this->logger->debug('hwaccel capability resolution triggering probeHardwareAcceleration (was not probed)');
            $this->probeHardwareAcceleration();
        } else {
            $this->logger->debug('hwaccel capability resolution skipping probe (already probed)');
        }

        $videoCodec = self::paramString($params, 'video_codec') ?? 'libx264';
        $codec = self::GENERIC_CODEC_BY_RUNG[$videoCodec] ?? 'h264';
        $require_hdr_tone_map = ($params['require_hdr_tone_map'] ?? false) === true;

        $capability = $this->hwaccelRegistry?->getEncoder($codec, $require_hdr_tone_map);
        if ($capability === null) {
            $this->logger->warning('No hardware encoder found', ['codec' => $codec]);
            return null;
        }

        return $capability;
    }

    /**
     * Assembles the hwaccel-shaped segment command for a RESOLVED capability.
     *
     * This is the exact body {@see buildHwaccelSegmentCommand()} has always run
     * once the registry lookup succeeded — extracted, not modified, so the
     * runtime selection ({@see resolveSegmentEncodeCommand()}) can gate on the
     * capability's vendor without paying the registry lookup twice. Same
     * (capability, params) in, same command string out, byte for byte.
     *
     * @param HwaccelCapability    $capability The resolved (non-null) capability
     * @param string               $inputPath  Source media file path
     * @param string               $outFile    Absolute final segment path
     * @param float                $start      Segment start offset in seconds
     * @param float                $duration   Segment length in seconds
     * @param array<string, mixed> $params     Encode params (same as buildSegmentCommand)
     *
     * @return string The complete FFmpeg segment command
     */
    private function assembleHwaccelSegmentCommand(
        HwaccelCapability $capability,
        string $inputPath,
        string $outFile,
        float $start,
        float $duration,
        array $params
    ): string {
        $videoCodec = self::paramString($params, 'video_codec') ?? 'libx264';
        $codec = self::GENERIC_CODEC_BY_RUNG[$videoCodec] ?? 'h264';
        $require_hdr_tone_map = ($params['require_hdr_tone_map'] ?? false) === true;

        $startArg = self::seconds($start);
        $durArg = self::seconds($duration);

        // Base FFmpeg invocation with hardware input flags
        $cmd = sprintf(
            '%s -nostdin -y -hide_banner -loglevel error',
            escapeshellarg($this->ffmpegPath)
        );
        $cmd .= $this->buildHwaccelInputFlags($capability);
        $cmd .= ' -ss ' . $startArg;
        $cmd .= ' -i ' . escapeshellarg($inputPath);
        $cmd .= ' -t ' . $durArg;

        // Map video (first video track) and audio (first audio track, optional).
        // A video-only (audio-group) variant segment maps/encodes NO audio at all —
        // sound travels in the separate audio-only renditions.
        $videoOnly = ($params['video_only'] ?? false) === true;
        $audioStreamIndex = self::paramInt($params, 'audio_stream_index');
        $cmd .= ' -map 0:v:0';
        if (!$videoOnly) {
            if ($audioStreamIndex !== null && $audioStreamIndex >= 0) {
                // Audio-relative index: -map 0:a:N selects the Nth AUDIO stream.
                $cmd .= sprintf(' -map 0:a:%d', $audioStreamIndex);
            } else {
                $cmd .= ' -map 0:a:0?';
            }
        }
        $cmd .= ' -dn -sn';

        // Hardware video encoder — the codec-correct one FOR THIS RUNG. The
        // probe boundary records every `<codec>_<vendor>` name it saw, so an
        // H.264 rung splices h264_vaapi and an HEVC rung hevc_vaapi even
        // though `ffmpeg -encoders` listed av1_vaapi first alphabetically
        // (see HwaccelCapability::encoderForCodec()).
        $cmd .= ' -c:v ' . $capability->encoderForCodec($codec);

        // Vendor-specific preset tuning.
        //
        // These vendor literals are the SHIPPED tuning and stay authoritative
        // unless an administrator has actually moved `transcoding.preset` off
        // its default. That condition is deliberate: NVENC's namespace is
        // p1..p7 rather than the x264 names, and vaapi/qsv were tuned to
        // `fast` independently of the software path's `veryfast`, so blindly
        // forwarding the software preset would silently RETUNE every GPU
        // encode the moment this setting shipped — a behaviour change nobody
        // asked for, on the one path hardest to test.
        //
        // Once the admin does change it, honouring it is the whole point: a
        // preset control that only moved software transcodes would be a
        // control that lies on any box with a GPU.
        $requestedPreset = self::paramString($params, 'preset');
        $adminOverrode = $requestedPreset !== null
            && $requestedPreset !== EncodeSettings::DEFAULT_PRESET
            && in_array($requestedPreset, EncodeSettings::PRESETS, true);

        if ($adminOverrode) {
            $cmd .= ' -preset:v ' . ($capability->vendor === 'nvenc'
                ? (EncodeSettings::NVENC_PRESET_MAP[$requestedPreset] ?? 'p4')
                : $requestedPreset);
        } else {
            switch ($capability->vendor) {
                case 'nvenc':
                    $cmd .= ' -preset:v p4';
                    break;
                case 'vaapi':
                case 'qsv':
                    $cmd .= ' -preset:v fast';
                    break;
                default:
                    $cmd .= ' -preset:v medium';
            }
        }

        // Rate control: CRF when supplied, and VBV ceiling when supplied
        $crf = self::paramInt($params, 'crf');
        if ($crf !== null) {
            $cmd .= ' -crf ' . $crf;
        }
        $maxrate = self::paramInt($params, 'maxrate');
        if ($maxrate !== null && $maxrate > 0) {
            $cmd .= ' -maxrate ' . $maxrate;
        }
        $bufsize = self::paramInt($params, 'bufsize');
        if ($bufsize !== null && $bufsize > 0) {
            $cmd .= ' -bufsize ' . $bufsize;
        }

        // Determine if HDR tone-mapping is needed:
        // All current hardware encoders (nvenc/vaapi/qsv/videotoolbox/amf/v4l2)
        // output 8-bit 4:2:0, so HDR content always requires tone-mapping to SDR.
        $hdrCapableEncoders = [
            'hevc_nvenc',
            'hevc_vaapi',
            'hevc_qsv',
            'hevc_videotoolbox',
            'hevc_amf',
        ];
        // Build filter chain: tone-mapping (if needed) + scale (if dimensions supplied)
        $filters = [];

        // SV-1.1(b): prefer the tone-map filter STRING resolved ONCE at
        // job-creation time (TranscodeManager::computeSegmentParams) and threaded
        // through segment_params — using it directly means ZERO per-segment
        // probe()/needsToneMapping()/getToneMappingProfile() re-derivation.
        $threadedToneMapFilter = $this->argvParam($params, 'tone_map_filter');
        if ($require_hdr_tone_map && $threadedToneMapFilter !== null) {
            $filters[] = $threadedToneMapFilter;
        } else {
            // Legacy fallback: pre-SV-1.1(b) persisted params / un-rescanned items
            // where the filter string was not threaded. Re-derive from the input.
            // probe() is memoised by path+stamp, so this is at most one ffprobe per
            // file per worker lifetime, except a racy stamp (see ProbeCache::isRacy(),
            // which covers a stamp up to ProbeCache::MAX_FUTURE_SKEW_SECONDS ahead of
            // the clock): then each probe() call runs one ffprobe until the clock passes
            // the stamp plus the window. When require_hdr_tone_map is unset, an HDR
            // source on an encoder that is not HDR-capable calls probe() twice
            // (needsToneMapping() and getToneMappingProfile()), so a racy file costs
            // two launches per segment build.
            // HDR-capable hardware encoders pass HDR through directly, so they
            // only tone-map when the job-level
            // require_hdr_tone_map flag forces it.
            $needsToneMap = $require_hdr_tone_map || (
                $this->needsToneMapping($inputPath)
                && !in_array($capability->encoderForCodec($codec), $hdrCapableEncoders, true)
            );
            if ($needsToneMap) {
                $toneMapFilter = $this->getToneMappingProfile($inputPath, $outFile, $videoCodec);
                if ($toneMapFilter !== null && $toneMapFilter !== '') {
                    $filters[] = $toneMapFilter;
                }
            }
        }

        // SV-1.6: subtitle burn-in — a software (libass) filter that MUST run
        // before the frame is uploaded to a hardware surface (a VAAPI/QSV hw
        // surface cannot be processed by a software filter — the same ordering
        // fix applied to SubtitleBurner's own VAAPI branch), so it is inserted
        // here, before both the scale filter and the hwupload filter below.
        $subtitleBurnInFilter = $this->resolveSubtitleBurnInFilter($params);
        if ($subtitleBurnInFilter !== null) {
            $filters[] = $subtitleBurnInFilter;
        }

        $width = self::paramInt($params, 'width');
        $height = self::paramInt($params, 'height');
        if ($width !== null && $height !== null) {
            $filters[] = self::scaleToFitFilter($width, $height);
        }

        // Upload the (system-memory) frames to a HW surface for encoders that
        // require it (VAAPI/QSV). This MUST come after the software scale/tonemap
        // filters and is emitted even when no other filter is present (the decode
        // path no longer keeps frames on a HW surface). NVENC/etc. return ''.
        $uploadFilter = $this->hwaccelUploadFilter($capability->vendor);
        if ($uploadFilter !== '') {
            $filters[] = $uploadFilter;
        }

        if (!empty($filters)) {
            $cmd .= self::videoFilterArg($filters);
        }

        // IDR at the segment start for independently decodable segments. `eq(n,0)`
        // matches frame INDEX zero only — see buildSegmentCommand() for why `gte(t,0)`
        // is wrong (it matches every frame and forces an all-intra encode).
        $cmd .= ' -force_key_frames ' . escapeshellarg('expr:eq(n,0)');

        // Browser-safe 8-bit forcing for the SOFTWARE encoder on the hwaccel path.
        // When hwaccel is *enabled* but the best available encoder resolves to the
        // software vendor — e.g. VAAPI probes as present yet its encoder is a
        // non-functional stub, so getEncoder() falls back to libx264/libx265 — the
        // decoded frames are NEVER uploaded to a HW surface (hwaccelUploadFilter()
        // returns '' for 'software'), so nothing here forces 8-bit 4:2:0. A 10-bit
        // HEVC source (yuv420p10le / Main 10) would then be re-encoded to 10-bit
        // H.264 ("High 10" / yuv420p10le), which NO browser can decode — playback
        // dies after hls.js downloads every (200-OK) segment. Mirror
        // buildSegmentCommand() and force the SAME browser-safe 8-bit output
        // (`-pix_fmt yuv420p -profile:v high -level 4.1`). TRUE hardware encoders
        // (VAAPI/QSV/NVENC/…) keep relying on their own 8-bit output (nv12 hwupload
        // filter above for VAAPI/QSV) and must NOT receive these libx264-only flags.
        if ($capability->vendor === 'software') {
            $cmd .= $this->browserSafeVideoFlags($capability->encoder, $params);
        }

        // Audio: dropped for a video-only (audio-group) variant segment, else
        // re-encode to AAC by default, or stream copy when requested
        if ($videoOnly) {
            $cmd .= ' -an';
        } else {
            $audioCodec = $this->argvParam($params, 'audio_codec') ?? 'aac';
            if ($audioCodec === 'copy') {
                $cmd .= ' -c:a copy';
            } else {
                $cmd .= ' -c:a ' . $audioCodec;
                $cmd .= ' -b:a ' . ($this->argvParam($params, 'audio_bitrate') ?? '128k');
                // Force a browser-safe channel layout (stereo by default) so a
                // 5.1(side) AC-3 source can't yield channel_configuration=0 AAC
                // that hls.js refuses to parse. See browserSafeAudioChannels().
                $cmd .= ' -ac ' . self::browserSafeAudioChannels($params);

                // SV-3.3: loudness normalization (ebur128/loudnorm filter). This
                // mirrors the software builders (buildSegmentCommand /
                // buildAudioSegmentCommand) so a GPU-preferred inline-audio segment
                // is normalized identically to the software path. loudnorm is an
                // AUDIO filter (`-af`), fully independent of the video `-vf` filter
                // chain (tone-map/scale/hwupload) assembled above — the two never
                // collide. Emitted ONLY on the re-encode branch; a `-c:a copy`
                // stream cannot be filtered.
                $loudnormFilter = $this->buildLoudnormFilter($params);
                if ($loudnormFilter !== null) {
                    $cmd .= ' -af "' . $loudnormFilter . '"';
                }
            }
        }

        $cmd .= self::muxerTail($params, $outFile, $startArg);

        return $cmd;
    }

    /**
     * Builds the ffmpeg INPUT/decode hardware-acceleration flags for a segment
     * encode by delegating to the resolved vendor profile.
     *
     * These flags are placed BEFORE `-i` (input-side). Rather than re-deriving
     * per-vendor flags here (which historically diverged from the profiles and
     * emitted `-hwaccel_output_format cuda`/`vaapi`, forcing decoded frames to
     * stay as HARDWARE surfaces incompatible with the software `scale=`/tonemap
     * filters the segment command appends), this delegates to the resolved
     * profile's
     * {@see \Phlix\Media\Transcoding\Hwaccel\Profiles\HwaccelEncoderProfileInterface::getInputDeviceArgs()}
     * as the single source of truth for per-vendor input-device flags, so the
     * segment command's input-side flags cannot drift from the profiles.
     *
     * None of the profiles emit `-hwaccel_output_format`, so decoded frames land
     * in system memory where the software scale/tonemap filters are valid. Any
     * re-upload required by a HW encoder (VAAPI/QSV) is added to the filter
     * chain by {@see hwaccelUploadFilter()}, not here.
     *
     * @param HwaccelCapability $capability The probed hardware capability
     *
     * @return string The leading input-side hwaccel flags (empty for software)
     *
     * @since 0.36.0
     */
    private function buildHwaccelInputFlags(HwaccelCapability $capability): string
    {
        if ($this->hwaccelRegistry === null) {
            return '';
        }

        $this->hwaccelProfileFactory ??= new HwaccelProfileFactory($this->hwaccelRegistry);

        $profile = $this->hwaccelProfileFactory->getProfileForVendor($capability->vendor);
        if ($profile === null) {
            return '';
        }

        return $profile->getInputDeviceArgs($capability);
    }

    /**
     * Returns the filter needed to upload system-memory frames to a hardware
     * frames context for encoders that cannot consume system-memory frames.
     *
     * After the input flags decode into system memory (no
     * `-hwaccel_output_format`) and the software scale/tonemap filters run,
     * VAAPI and QSV encoders (`h264_vaapi`, `h264_qsv`, …) still require the
     * frames to be uploaded to a HW surface. NVENC / VideoToolbox / AMF
     * encoders accept system-memory frames directly, so no upload is needed and
     * an empty string is returned.
     *
     * @param string $vendor The hardware vendor identifier
     *
     * @return string The trailing filter (empty when no upload is required)
     *
     * @since 0.36.0
     */
    private function hwaccelUploadFilter(string $vendor): string
    {
        return match (strtolower($vendor)) {
            'vaapi' => 'format=nv12,hwupload',
            'qsv' => 'format=nv12,hwupload=extra_hw_frames=64',
            default => '',
        };
    }

    /**
     * Returns a summary of the probed hardware-acceleration state, suitable for
     * a one-time boot log of the chosen accelerator.
     *
     * @return array{
     *     enabled: bool,
     *     prefer_hardware: bool,
     *     available: list<string>,
     *     preferred: string|null,
     *     chosen_vendor: string|null,
     *     chosen_encoder: string|null
     * }
     *
     * @since 0.36.0
     */
    public function getHardwareAccelerationSummary(): array
    {
        $enabled = ($this->config['enabled'] ?? false) === true;
        $preferHardware = ($this->config['prefer_hardware'] ?? true) === true;

        $available = [];
        $chosenVendor = null;
        $chosenEncoder = null;

        if ($this->hwaccelRegistry !== null) {
            $available = array_values(array_map(
                static fn(HwaccelCapability $cap): string => $cap->vendor,
                $this->hwaccelRegistry->getAll()
            ));

            $best = $this->hwaccelRegistry->getEncoder('h264');
            if ($best !== null) {
                $chosenVendor = $best->vendor;
                $chosenEncoder = $best->encoder;
            }
        }

        return [
            'enabled' => $enabled,
            'prefer_hardware' => $preferHardware,
            'available' => $available,
            'preferred' => $this->preferredAccelerator,
            'chosen_vendor' => $chosenVendor,
            'chosen_encoder' => $chosenEncoder,
        ];
    }

    /**
     * Launches an on-demand segment encode as a detached background process,
     * writing atomically so a reader never sees a half-written segment.
     *
     * FFmpeg writes to a unique `.part` temp file; on success it is `mv`'d to the
     * final path (an atomic rename on the same filesystem), on failure the temp is
     * removed. The caller therefore treats `is_file($outFile)` as "segment ready".
     * The launch itself returns immediately (the `& echo $!` backgrounds ffmpeg),
     * so the worker never blocks on the encode — the caller polls for the file with
     * a coroutine-yielding sleep.
     *
     * @param string               $inputPath Source media file.
     * @param string               $outFile   Absolute final segment path.
     * @param float                $start     Segment start offset in seconds.
     * @param float                $duration  Segment length in seconds.
     * @param array<string, mixed> $params    Encode params (see buildSegmentCommand()).
     * @param string|null          $cancelKey Optional cancel key: when a segment
     *                                         registry is wired, the spawned PID is
     *                                         tracked under this key so the encode
     *                                         can be released on wait-timeout and
     *                                         killed on cancel (SV-4.2). Defaults
     *                                         to $outFile.
     * @param string|null          $cancelGroup Optional cancel-group id (the relay
     *                                         channel/request id) so an HTTP_CANCEL
     *                                         can kill the encode by channel id
     *                                         (SV-4.2 / X1). Null for direct-LAN
     *                                         requests.
     * @param bool                 $prewarm    True for a launch-only (C6 head
     *                                         start) encode: its atomic-write temp
     *                                         is tagged `.part-p<hex>`, so the temp
     *                                         is visibly a prewarm one. The prewarm
     *                                         budget is counted by the slot ledger's
     *                                         `p` tokens ({@see TranscodeManager::admitSegmentLaunch()}),
     *                                         not by a temp glob. Untagged temps keep
     *                                         the exact 8-hex shape.
     *
     * @return int OS process id of the launched job (0 if launch failed).
     *
     * @since SV-4.2 Wraps the encode in `timeout <transcode_timeout>` (launched
     *        under setsid) and tracks the process-group PID for cancellation.
     */
    public function startSegmentEncode(
        string $inputPath,
        string $outFile,
        float $start,
        float $duration,
        array $params,
        ?string $cancelKey = null,
        ?string $cancelGroup = null,
        bool $prewarm = false
    ): int {
        $tmp = $outFile . '.part-' . ($prewarm ? 'p' : '') . bin2hex(random_bytes(4));
        $cancelKey ??= $outFile;

        // S56: on the CMAF branch the encode also emits the variant's init
        // segment, which is published from the same atomic chain. `init_file` is
        // the FINAL init path resolved by TranscodeManager (it is per-variant, not
        // per-segment); null keeps the pre-S56 single-file publish.
        $initFile = self::wantsFmp4($params) ? self::paramString($params, 'init_file') : null;

        $encode = $this->resolveSegmentEncodeCommand($inputPath, $tmp, $start, $duration, $params);

        return $this->launchDetachedSegment($encode, $tmp, $outFile, $cancelKey, $cancelGroup, $initFile, $start);
    }

    /**
     * Assembles the encode command for one on-demand segment — the FULL runtime
     * builder-selection chain, extracted from {@see startSegmentEncode()} so
     * the selection itself can be asserted without spawning a process (the same
     * precedent that factored out {@see buildDetachedSegmentCommand()} in SV-4.2).
     *
     * Selection, in order:
     *  - an audio-only rendition (P3B multi-audio) never touches the video
     *    pipeline — the audio builder owns it;
     *  - with hwaccel enabled AND preferred, a capability that resolves to a
     *    REAL hardware vendor goes to the hwaccel builder's shape;
     *  - everything else — disabled, not preferred, no capability at all, or a
     *    capability that resolves to the `software` vendor — goes to the full
     *    software builder.
     *
     * The software-vendor arm routing to the SOFTWARE builder is the
     * playback-lag wave C follow-up (2026-11-06, measured on live production
     * argv, not inferred from code): a GPU-less box with the shipped
     * `enabled + prefer_hardware=true` defaults resolved the probe to the
     * `software` capability, the hwaccel builder happily assembled it, and
     * production therefore ran EVERY on-demand software rung with the builder's
     * hardcoded `-preset:v medium` fallback and WITHOUT the wave C `-threads`
     * contention cap — neither the operator's configured preset nor the knob
     * ever reached the process. The hwaccel builder's software shape predates
     * both. `vendor === 'software'` now means software SEMANTICS: the software
     * builder owns `-threads` (wave C), the configured-preset default, the crf
     * defaults, and the copy-rung contract. The builder's own public shape is
     * untouched for its direct callers and pinned suites.
     *
     * @param string               $inputPath Source media file.
     * @param string               $outFile   The `.part-*` temp the encode writes.
     * @param float                $start     Segment start offset in seconds.
     * @param float                $duration  Segment length in seconds.
     * @param array<string, mixed> $params    Encode params (see buildSegmentCommand()).
     *
     * @return string The assembled FFmpeg encode command.
     */
    public function resolveSegmentEncodeCommand(
        string $inputPath,
        string $outFile,
        float $start,
        float $duration,
        array $params
    ): string {
        // P3B multi-audio: an audio-only rendition segment never touches the video
        // pipeline (no hwaccel, no -c:v) — it is a cheap -vn AAC extract/encode.
        if (($params['audio_only'] ?? false) === true) {
            return $this->buildAudioSegmentCommand($inputPath, $outFile, $start, $duration, $params);
        }

        // Try hardware acceleration first if enabled AND preferred in config.
        // prefer_hardware=false means prefer software even if hwaccel is available.
        // The merged HwAccelConfig is flat (enabled, prefer_hardware at root level).
        $hwaccelEnabled = ($this->config['enabled'] ?? false) === true;
        $preferHardware = ($this->config['prefer_hardware'] ?? true) === true;

        if ($hwaccelEnabled && $preferHardware) {
            $capability = $this->resolveHwaccelCapability($params);
            // The gate: a capability that resolves to the SOFTWARE vendor is
            // software work wearing an hwaccel config — hand it to the software
            // builder, which owns the wave C `-threads` cap, the configured-
            // preset default, the crf defaults, and the copy-rung contract.
            // (See the method docblock for the live-argv measurement that
            // motivated this.) A null capability falls through the same way the
            // builder's own null return always did.
            if ($capability !== null && $capability->vendor !== 'software') {
                return $this->assembleHwaccelSegmentCommand(
                    $capability,
                    $inputPath,
                    $outFile,
                    $start,
                    $duration,
                    $params
                );
            }
        }

        // Fall back to software encoding if hwaccel is disabled, unavailable,
        // resolved to the software vendor, or the probe returned no capability.
        return $this->buildSegmentCommand($inputPath, $outFile, $start, $duration, $params);
    }

    /**
     * Launches a built segment encode command detached, with the shared
     * atomic-publish tail (mv temp → final on success, rm temp on failure).
     *
     * SV-4.2 ([S-F23]): the atomic-publish chain is wrapped in
     * `timeout <transcode_timeout>` so an abandoned scrub-storm encode can never
     * run unbounded, and the spawned PID is registered under `$cancelKey` so the
     * poll loop / a cancel hook can kill it early. Without a wired registry the
     * `timeout` wrapper alone still bounds the encode.
     *
     * Launch path (perf #10): the shell line goes through {@see runShellCapture()}, the
     * coroutine-aware helper {@see startDetached()} also uses. Inside a coroutine the
     * fork yields to the event loop. Outside one it is a blocking shell_exec(), which is
     * acceptable only for CLI and tests. The line is `nohup setsid … >> log 2>&1 & echo $!`,
     * so stdout and stderr go to the segment log: the background encode does not hold the
     * captured pipe, and the call returns at the fork. Keep the on-demand path in a
     * coroutine; {@see startDetached()} must stay off the request path as well.
     *
     * @param string      $encode      The complete FFmpeg command writing to `$tmp`.
     * @param string      $tmp         The `.part-*` temp path the command writes.
     * @param string      $outFile     The final segment path published on success.
     * @param string|null $cancelKey   Key to track the PID under (null = $outFile).
     * @param string|null $cancelGroup Cancel-group id (relay channel/request id).
     * @param string|null $initFile    S56: final `init-v{V}.m4s` path for the CMAF
     *                                 branch; null keeps the pre-S56 single-file publish.
     * @param float       $start       S56: the segment's start on the VOD timeline,
     *                                 handed to the fragment rebaser.
     *
     * @return int OS process id of the launched job (0 if launch failed).
     */
    private function launchDetachedSegment(
        string $encode,
        string $tmp,
        string $outFile,
        ?string $cancelKey = null,
        ?string $cancelGroup = null,
        ?string $initFile = null,
        float $start = 0.0
    ): int {
        $full = $this->buildDetachedSegmentCommand(
            $encode,
            $tmp,
            $outFile,
            $this->getTranscodeTimeout(),
            $initFile,
            $start
        );

        // perf #10: the launch line only forks the encode (`nohup setsid … & echo $!`)
        // and the shell exits at once, but a blocking shell_exec() still stalls the
        // worker for that fork + shell start. Inside a coroutine this goes through
        // Swoole's async exec, so other connections keep being served; the encode
        // itself is detached either way and outlives the request.
        $pid = $this->runShellCapture($full);
        if (!is_string($pid) || trim($pid) === '') {
            $this->logger->error('Failed to launch on-demand segment encode', ['segment' => $outFile]);
            return 0;
        }

        $childPid = (int) trim($pid);
        if ($childPid > 0) {
            // The PID is the `setsid` group leader (PGID == PID), so the registry
            // can signal the whole group and reach ffmpeg directly. Thread this
            // launcher's OWN `.part-<hex>` temp so a kill/dead-release removes only
            // this exact temp, never the whole `{$final}.part-*` family — a sibling
            // worker's live temp for the same final path must survive (SV-4.2
            // re-review Low).
            $this->segmentRegistry?->register($cancelKey ?? $outFile, $childPid, $cancelGroup, $tmp);
        }
        return $childPid;
    }

    /**
     * Builds the backgrounded launch string for a detached on-demand segment
     * encode. Factored out so the `timeout` wrapper and atomic-publish tail can
     * be asserted in tests without spawning a process (SV-4.2).
     *
     * The atomic-publish chain (`encode && mv || rm`) runs inside a single
     * `sh -c`; that whole `sh -c` is wrapped in `timeout -k <grace> -s TERM
     * <seconds>` when a positive timeout is configured, so a hung/abandoned
     * encode is TERM'd and then force-KILLed by `timeout` itself after the grace
     * (SV-4.2 finding #4 — `timeout` self-escalates rather than relying on an
     * external SIGKILL reaching only the wrapper).
     *
     * The whole command runs under `setsid` so it becomes its own process-group
     * leader (PGID == the returned PID). This lets a cancel/disconnect signal the
     * whole group (negative PID) and reach the ffmpeg grandchild directly, not
     * just the `timeout`/`sh` wrapper. The launch itself is `nohup ... & echo $!`,
     * so the worker never blocks on the encode.
     *
     * NOTE: when `timeout` (or an external signal) terminates the chain, the
     * trailing `|| rm` does NOT run — the shell is killed mid-flight — so the
     * `.part-*` temp survives. Callers clean it explicitly on kill / dead release
     * (see {@see SegmentProcessRegistry::kill()} /
     * {@see SegmentProcessRegistry::releaseAfterWaitTimeout()}). The `|| rm` only
     * fires when ffmpeg exits nonzero on its own.
     *
     * @param string      $encode      The FFmpeg command writing to `$tmp`.
     * @param string      $tmp         The `.part-*` temp path.
     * @param string      $outFile     The final published segment path.
     * @param int         $timeoutSecs Timeout in seconds (0 = no timeout wrapper).
     * @param string|null $initFile    S56: when set, the CMAF publish chain is
     *                                 emitted instead. **Null reproduces the
     *                                 pre-S56 string byte-for-byte** — that is the
     *                                 contract `FfmpegRunnerDetachedCommandTest`
     *                                 pins, and it is what makes "flag off ⇒
     *                                 unchanged" a claim about the shell chain and
     *                                 not just about the ffmpeg arguments.
     * @param float       $start       S56: segment start on the VOD timeline,
     *                                 passed to the fragment rebaser.
     *
     * @return string The full `nohup setsid ... & echo $!` launch string.
     *
     * @since SV-4.2
     */
    public function buildDetachedSegmentCommand(
        string $encode,
        string $tmp,
        string $outFile,
        int $timeoutSecs = 0,
        ?string $initFile = null,
        float $start = 0.0
    ): string {
        // Atomic publish: rename on success, clean the temp on failure.
        $inner = $initFile === null
            ? $encode
                . ' && mv -f ' . escapeshellarg($tmp) . ' ' . escapeshellarg($outFile)
                . ' || rm -f ' . escapeshellarg($tmp)
            : self::fmp4PublishChain($encode, $tmp, $outFile, $initFile, $start);

        // SV-4.2: wrap in timeout to enforce transcode_timeout for on-demand
        // segment encodes (previously only whole-file/CMAF/recording paths did).
        // `-k <grace> -s TERM` makes timeout escalate to SIGKILL of its own child
        // group if the encode ignores the TERM (finding #4 backstop).
        if ($timeoutSecs > 0) {
            $launched = 'timeout -k ' . self::TIMEOUT_KILL_GRACE_SECONDS . ' -s TERM '
                . $timeoutSecs . ' sh -c ' . escapeshellarg($inner);
        } else {
            $launched = 'sh -c ' . escapeshellarg($inner);
        }

        $log = dirname($outFile) . '/ffmpeg-segments.log';
        // `setsid` → own process group so a cancel can group-signal ffmpeg directly.
        return sprintf('nohup setsid %s >> %s 2>&1 & echo $!', $launched, escapeshellarg($log));
    }

    /**
     * The CMAF variant of the atomic-publish chain (S56).
     *
     * ```
     * touch <tmp>
     *   && <ffmpeg>                              # writes <tmp>.s0, <tmp>.i, <tmp>.m3u8
     *   && php fmp4-rebase-segment.php <tmp>.s0 <tmp>.i <start>
     *   && mv -f <tmp>.i  <initFile>             # init FIRST — see below
     *   && mv -f <tmp>.s0 <outFile>
     * ; rm -f <tmp> <tmp>.i <tmp>.s0 <tmp>.m3u8 <tmp>.prog
     * ```
     *
     * The `<tmp>.prog` progress file ({@see FMP4_PROGRESS_TMP_SUFFIX}) is removed
     * on both the success and the failure path, by the same `;` rm as the others.
     *
     * Four things here are load-bearing:
     *
     *  1. **`touch <tmp>` up front.** The `.part-<hex>` temp is the marker that
     *     the encode is running, and the watchdog's progress and identity checks
     *     read it ({@see SegmentProcessRegistry}). The global in-flight cap is not
     *     a glob. It is the slot ledger ({@see TranscodeManager::admitSegmentLaunch()}),
     *     so the cap does not depend on this file. On this branch ffmpeg writes
     *     `<tmp>.s0`, never `<tmp>`, so the explicit marker keeps the temp present
     *     while the encode runs. The marker is removed by the trailing `rm` exactly
     *     when the encode is over.
     *  2. **The rebase runs BEFORE any `mv`.** Once a fragment is published a
     *     sibling worker may already be streaming it, so it must never be
     *     visible with the wrong `tfdt`. Non-zero exit from the rebaser breaks
     *     the `&&` chain and nothing is published — the same outcome as a failed
     *     encode, which the poll already handles by timing out and retrying.
     *  3. **The init is published BEFORE the media segment.** That gives the
     *     invariant "if `seg-v{V}-NNNNN.m4s` exists then `init-v{V}.m4s` exists",
     *     which is what lets S57/S59 serve an `EXT-X-MAP` target without any
     *     extra orchestration. The init is byte-identical for every segment
     *     index (see {@see muxerTail()}), so re-`mv`ing it per segment is an
     *     idempotent atomic overwrite, not a race.
     *  4. **`;` rather than `|| ` for the cleanup**, so the three auxiliary
     *     temps are removed on the success path too. As with the MPEG-TS chain,
     *     a `timeout`/signal kill skips this entirely; the launcher's own temps
     *     are then cleaned by {@see SegmentProcessRegistry}'s temp cleaner.
     *
     * @param string $encode   The FFmpeg command.
     * @param string $tmp      The `.part-<hex>` temp stem.
     * @param string $outFile  Final media segment path.
     * @param string $initFile Final init segment path.
     * @param float  $start    Segment start on the VOD timeline.
     *
     * @since S56
     */
    private static function fmp4PublishChain(
        string $encode,
        string $tmp,
        string $outFile,
        string $initFile,
        float $start
    ): string {
        $initTmp = $tmp . self::FMP4_INIT_TMP_SUFFIX;
        // `-start_number 0` with no split means the one fragment is always `…s0`.
        $mediaTmp = $tmp . self::FMP4_MEDIA_TMP_SUFFIX . '0';
        $playlistTmp = $tmp . self::FMP4_PLAYLIST_TMP_SUFFIX;
        $progressTmp = $tmp . self::FMP4_PROGRESS_TMP_SUFFIX;

        $rebase = escapeshellarg(self::phpBinary())
            . ' ' . escapeshellarg(self::rebaseScriptPath())
            . ' ' . escapeshellarg($mediaTmp)
            . ' ' . escapeshellarg($initTmp)
            . ' ' . self::seconds($start);

        return 'touch ' . escapeshellarg($tmp)
            . ' && ' . $encode
            . ' && ' . $rebase
            . ' && mv -f ' . escapeshellarg($initTmp) . ' ' . escapeshellarg($initFile)
            . ' && mv -f ' . escapeshellarg($mediaTmp) . ' ' . escapeshellarg($outFile)
            . ' ; rm -f ' . escapeshellarg($tmp)
            . ' ' . escapeshellarg($initTmp)
            . ' ' . escapeshellarg($mediaTmp)
            . ' ' . escapeshellarg($playlistTmp)
            . ' ' . escapeshellarg($progressTmp);
    }

    /**
     * The PHP CLI binary to run {@see rebaseScriptPath()} with.
     *
     * `PHP_BINARY` is the interpreter this worker is itself running under, so it
     * is the one guaranteed to have the extensions the autoloader needs. Same
     * resolution {@see TranscodeManager} already uses for its `clean-vtt`
     * helper (`$phpBinary ?? PHP_BINARY`), rather than a second convention.
     *
     * @since S56
     */
    private static function phpBinary(): string
    {
        return PHP_BINARY;
    }

    /**
     * Absolute path to the fragment rebaser CLI, resolved from this file rather
     * than from a config key so it cannot drift out of sync with the class it
     * wraps.
     *
     * @since S56
     */
    private static function rebaseScriptPath(): string
    {
        return dirname(__DIR__, 3) . '/scripts/fmp4-rebase-segment.php';
    }

    /**
     * True when `$params` asks for CMAF fragmented-MP4 segments rather than the
     * shipped MPEG-TS ones.
     *
     * The key is threaded through `segment_params` by
     * {@see TranscodeManager::computeSegmentParams()}, which writes it only for
     * `fmp4`. An unflagged job's params array — and therefore the persisted
     * `transcode_jobs.segment_params` JSON — is byte-identical to pre-S56.
     *
     * ⚠ S60 inverted which jobs those are. The key was ABSENT at the shipped
     * default until the flip; `fmp4` is the default now, so it is PRESENT on every
     * job an untouched install creates, and absent only for an `mpegts` job (the
     * rollback) and for every job created before the flip. Absence therefore means
     * MPEG-TS as a fact about persisted data — never "whatever the default is".
     *
     * @param array<string, mixed> $params
     *
     * @since S56
     */
    public static function wantsFmp4(array $params): bool
    {
        return ($params['segment_format'] ?? null) === EncodeSettings::FORMAT_FMP4;
    }

    /**
     * The muxer half of a segment command — the ONLY part that differs between
     * the MPEG-TS and CMAF fMP4 containers. Shared by all three segment
     * builders ({@see buildSegmentCommand()},
     * {@see buildAudioSegmentCommand()}, {@see buildHwaccelSegmentCommand()})
     * so a container can never be wired into two of them and forgotten in the
     * third.
     *
     * ## MPEG-TS branch (default)
     *
     * Byte-identical to the three hardcoded tails this replaced:
     * `-muxdelay 0 -muxpreload 0 -output_ts_offset <start> -f mpegts <out>`.
     *
     * ## fMP4 branch
     *
     * `-f hls -hls_segment_type fmp4` was chosen over `-f dash` and over a bare
     * `-f mp4 -movflags +frag_keyframe+empty_moov`, on measured output rather
     * than on documentation:
     *
     *  - `-f mp4 -movflags +frag_keyframe+empty_moov` writes `ftyp`+`moov` into
     *    EVERY media segment, which is non-conformant for a DASH
     *    `SegmentTemplate@initialization` setup and forfeits the whole
     *    one-segment-set-serves-HLS-and-DASH prize.
     *  - `-f dash` rejects a `-seg_duration` large enough to guarantee a single
     *    fragment (its range caps at 2147.48) and names outputs per
     *    representation, which collides when video and audio share one run.
     *  - `-f hls -hls_segment_type fmp4` produced exactly the wanted split: the
     *    init is `ftyp`+`moov` only, and the fragment is
     *    `styp`+`sidx`+`moof`+`mdat` with NO `ftyp`/`moov`.
     *
     * **`-output_ts_offset` is deliberately NOT emitted here** — that is not an
     * oversight, it is the measurement. With it, the offset does not reach the
     * fragment's `tfdt` at all; it reaches the `moov`'s `elst` as an empty
     * edit, i.e. it is baked into the INIT segment, which is shared by every
     * segment of the variant. Producing the init from segment 42 would then
     * shift segments 0..41 by 42 × segment_seconds. Dropping it makes the init
     * byte-identical whatever the segment index (verified by md5 across
     * `-ss 0` and `-ss 6`), and the timeline position is written into the
     * fragment afterwards by {@see Fmp4SegmentRebaser}. See that class for the
     * six muxer configurations that were measured before this was accepted.
     *
     * @param array<string, mixed> $params   Encode params (`segment_format`).
     * @param string               $outFile  The `.part-<hex>` temp the encode targets.
     * @param string               $startArg Segment start, already formatted by {@see seconds()}.
     *
     * @return string The leading-space-prefixed muxer arguments.
     *
     * @since S56
     */
    private static function muxerTail(array $params, string $outFile, string $startArg): string
    {
        // Anchor PTS to the absolute timeline position; no mux pre-roll.
        $tail = ' -muxdelay 0 -muxpreload 0';

        if (!self::wantsFmp4($params)) {
            $tail .= ' -output_ts_offset ' . $startArg;
            $tail .= ' -f mpegts ' . escapeshellarg($outFile);

            return $tail;
        }

        // Progress report for the stall watchdog: the CMAF muxer writes nothing to
        // the temp family until the segment is done, so a progress file is the only
        // live signal. Global option, placed before the muxer args. The MPEG-TS
        // branch has no progress file: its temp grows continuously.
        $tail .= ' -progress ' . escapeshellarg($outFile . self::FMP4_PROGRESS_TMP_SUFFIX);
        $tail .= ' -f hls';
        $tail .= ' -hls_time ' . self::FMP4_NEVER_SPLIT_SECONDS;
        $tail .= ' -hls_playlist_type vod -hls_list_size 0 -hls_segment_type fmp4 -start_number 0';
        // Init filename is resolved against the playlist's directory, so pass a
        // BASENAME here and put the playlist in the job dir beside it.
        $tail .= ' -hls_fmp4_init_filename '
            . escapeshellarg(basename($outFile) . self::FMP4_INIT_TMP_SUFFIX);
        $tail .= ' -hls_segment_filename '
            . escapeshellarg($outFile . self::FMP4_MEDIA_TMP_SUFFIX . '%d');
        $tail .= ' ' . escapeshellarg($outFile . self::FMP4_PLAYLIST_TMP_SUFFIX);

        return $tail;
    }

    /**
     * Formats a seconds value for an FFmpeg time argument (millisecond precision,
     * no scientific notation, trimmed trailing zeros). Negative inputs clamp to 0.
     */
    private static function seconds(float $value): string
    {
        if ($value < 0) {
            $value = 0.0;
        }
        $formatted = rtrim(rtrim(sprintf('%.3f', $value), '0'), '.');
        return $formatted === '' ? '0' : $formatted;
    }

    /**
     * File name of the trickplay sprite sheet inside an item's trickplay dir.
     *
     * Public because it is the only way a CONSUMER can ask "does this item
     * already have a sprite?" without re-spelling the literal. S284's re-enqueue
     * skips items whose artefacts already exist, and a second spelling of
     * `sprite.jpg` there would silently stop matching the moment this one moved.
     */
    public const SPRITE_FILENAME = 'sprite.jpg';

    /** File name of the trickplay timeline written beside {@see self::SPRITE_FILENAME}. */
    public const TIMELINE_FILENAME = 'timeline.json';

    /**
     * Generation stamp written beside the sprite. It holds the pass's generation token and
     * must equal the `generation` field of every timeline entry and the BIF's stamp, or the
     * item is incomplete. See {@see TrickplayArtefacts::isComplete()}.
     */
    public const SPRITE_GENERATION_FILENAME = 'sprite.gen';

    /**
     * Prefix of the temporary name a trickplay artefact is written under before it
     * is renamed onto its final name. The temporary sits in the same directory, so
     * the rename is atomic, and a reader never sees a partly written file.
     */
    public const TEMP_FILE_PREFIX = '.tmp-';

    /**
     * Name, under {@see self::TEMP_FILE_PREFIX}, of the framemd5 file a trickplay pass
     * writes so the sprite's slot count can be read back. It is deleted on every path.
     */
    private const SLOT_COUNT_FILENAME = 'slots.framemd5';

    /** Sprite-sheet columns; rows are derived from the requested thumb count. */
    private const TRICKPLAY_SPRITE_COLUMNS = 6;

    /** Sprite-sheet thumbnail width in pixels. */
    private const TRICKPLAY_THUMB_WIDTH = 160;

    /** Sprite-sheet thumbnail height in pixels. */
    private const TRICKPLAY_THUMB_HEIGHT = 90;

    /** Outer border the `tile` filter leaves around the whole sheet, in pixels. */
    private const TRICKPLAY_MARGIN = 2;

    /** Gap the `tile` filter leaves between adjacent thumbnails, in pixels. */
    private const TRICKPLAY_PADDING = 1;

    /**
     * Decoder thread cap for a trickplay pass.
     *
     * Measured on the sample file (1080p H.264, 30 s window, `-f null`): the
     * single-pass CPU cost is about the same at 2, 4 or auto threads (about
     * 0.23 CPU-s per second of video), but wall time falls from about 0.13 to
     * 0.08 real-s per second of video between 2 and 4 threads. 4 keeps a
     * feature-length title near the wall time the old two passes took while
     * still capping the burst well below a 12-core host.
     */
    private const TRICKPLAY_DECODE_THREADS = 4;

    /**
     * `nice` level for a trickplay pass. Trickplay is background work on the
     * media-asset worker, so it must yield to live transcodes and playback.
     */
    private const TRICKPLAY_NICE_LEVEL = 19;

    /**
     * Formats a positive, finite seconds value for use inside an FFmpeg filter
     * string, where shell quoting is not available.
     *
     * {@see seconds()}'s output is digits and at most one dot, so it is safe to
     * interpolate — but only if the input was finite. An `INF`/`NAN` duration
     * would make `sprintf('%.3f')` emit `inf`/`nan`, which is neither a number
     * nor something to hand to a filtergraph. Returns null instead.
     *
     * @param float $value Seconds.
     *
     * @return string|null A bare decimal literal, or null if $value is unusable.
     */
    private static function filterSeconds(float $value): ?string
    {
        if (!\is_finite($value) || $value <= 0.0) {
            return null;
        }

        $formatted = self::seconds($value);

        return \preg_match('/^[0-9]+(\.[0-9]{1,3})?$/', $formatted) === 1 ? $formatted : null;
    }

    /**
     * Generates trickplay sprite sheets for chapter-based scrubbing preview.
     *
     * Produces a 6-column sprite sheet grid (default 60 thumbs = 6x10) at 160x90
     * each, plus a JSON timeline mapping each thumbnail index to its (x, y)
     * position within the sprite and the video timestamp it represents. A thin
     * wrapper over {@see generateTrickplayArtefacts()} with no BIF branch.
     *
     * @param string $videoPath  Source video file path.
     * @param string $outputDir  Directory to write sprite.jpg and timeline.json.
     * @param int    $count      Number of thumbnails to generate (default 60).
     *
     * @return array{0: string, 1: string}|null Absolute paths to [sprite, timeline]
     *         on success, or null on failure (missing FFmpeg, probe error, encode error).
     *
     * @since 0.35.0
     */
    public function generateTrickplaySprites(string $videoPath, string $outputDir, int $count = 60): ?array
    {
        // This entry point has no caller that holds the item lock, so it takes it here. A
        // held lock means another pass is writing this directory: skip without waiting.
        $lock = TrickplayArtefacts::tryLock($outputDir);
        if ($lock === null) {
            $this->logger->info('Trickplay sprite pass skipped: another pass holds the item', [
                'output_dir' => $outputDir,
            ]);

            return null;
        }

        try {
            $result = $this->generateTrickplayArtefacts($videoPath, $outputDir, $count, 0);
        } finally {
            TrickplayArtefacts::unlock($lock);
        }
        if ($result === null || $result['sprite'] === null || $result['timeline'] === null) {
            return null;
        }

        return [$result['sprite'], $result['timeline']];
    }

    /**
     * Produces the sprite sheet, its timeline and the Roku BIF frames in ONE FFmpeg pass.
     *
     * The sprite and the BIF used to be two commands, and each decoded the whole
     * file: the `fps` sampler sits after the decoder, so nothing can skip the
     * frames it will discard. Both outputs now hang off a single decode. The
     * input is split once and each branch keeps its own `trim` + `fps` sampler,
     * because the two grids differ (the sprite samples `duration / 60`, the BIF
     * samples `duration / bifCount`). The decoder is NOT switched to keyframe-only
     * (`-skip_frame nokey`): that snaps every sample to the nearest keyframe, which
     * for a 9.5 s GOP is a mean 1.6 s / max 5.1 s timing error on the BIF grid, and
     * it would misalign the scrub preview with the timestamps the player shows.
     *
     * One input seek is shared, so it sits at the earliest sample offset. Each
     * branch trims to its own offset and then shifts its clock by that offset
     * (`setpts=PTS-<t>/TB`), so its `fps` grid is anchored on the same instant the
     * two-pass code anchored it on. Resetting the clock to the first kept frame
     * (`setpts=PTS-STARTPTS`) moves the grid by up to one frame, which changed
     * which frame some samples picked; it is therefore not used. Verified
     * byte-identical against the two-pass output on a local clip.
     *
     * The pass runs under `nice -n 19` with a decoder thread cap, because it is
     * background work on the media-asset worker.
     *
     * @param string $videoPath Source video file path.
     * @param string $outputDir Directory for sprite.jpg, timeline.json and bifframe_NNNNN.jpg.
     * @param int    $spriteCount Sprite thumbnails (0 = no sprite branch).
     * @param int    $bifCount    BIF frames (0 = no BIF branch; otherwise >= 2).
     * @param int    $bifWidth    BIF frame width in pixels; height follows the aspect ratio.
     *
     * @param array<string, mixed> $logContext Extra fields for the failure log (e.g. item_id).
     *
     * @return array{
     *     sprite: string|null,
     *     timeline: string|null,
     *     bif_frames: list<string>,
     *     bif_interval_ms: int,
     *     generation: string
     * }|null
     *         Null when the probe fails, the request is invalid, ffmpeg exits
     *         non-zero, or any requested artefact is incomplete (sprite missing,
     *         or fewer BIF frames than `$bifCount`). A null result publishes
     *         nothing: everything the pass wrote is removed. The caller owns any
     *         returned BIF frame files. `generation` is the token this pass stamped
     *         into the sprite and timeline; the caller passes it to
     *         {@see TrickplayArtefacts::writeBif()} so the BIF carries the same stamp.
     *
     * The caller must hold the item's `.trickplay.lock` for the whole pass, including the
     * BIF write that follows it. The pass sweeps the directory's temporaries, so a second
     * pass running beside it would delete the first pass's files. The two entry points that
     * have no such caller, generateTrickplaySprites() and generateBifFrames(), take the lock
     * themselves.
     *
     * @since 0.103.0
     */
    public function generateTrickplayArtefacts(
        string $videoPath,
        string $outputDir,
        int $spriteCount = 60,
        int $bifCount = 0,
        int $bifWidth = 320,
        array $logContext = []
    ): ?array {
        $wantSprite = $spriteCount > 0;
        $wantBif = $bifCount > 0;
        if (!$wantSprite && !$wantBif) {
            return null;
        }
        if ($wantBif && ($bifCount < 2 || $bifWidth < 2)) {
            return null;
        }

        // The sprite is a grid of whole rows. A count that is not a multiple of the
        // column count leaves cells the sampler never fills: with 61 the sheet has 66
        // cells and 5 of them are black, and the slot count (61 slots) still matches.
        // Refuse it here rather than publish a sheet with black cells.
        if ($wantSprite && $spriteCount % self::TRICKPLAY_SPRITE_COLUMNS !== 0) {
            $this->logger->warning('Trickplay pass refused: sprite count is not a whole number of grid rows', [
                'sprite_count' => $spriteCount,
                'columns' => self::TRICKPLAY_SPRITE_COLUMNS,
            ]);

            return null;
        }

        $probe = $this->probe($videoPath);
        if (!is_array($probe)) {
            return null;
        }

        $format = $probe['format'] ?? null;
        if (!is_array($format)) {
            return null;
        }

        $rawDuration = $format['duration'] ?? null;
        if (!is_numeric($rawDuration)) {
            return null;
        }

        $duration = (float) $rawDuration;
        if ($duration <= 0) {
            return null;
        }

        // Sample the MIDPOINT OF EACH INTERVAL rather than its start. That keeps
        // the original intent — thumbnail 0 is not the black slate at t=0 — while
        // still covering the whole file. The previous `-ss (duration / 2)` seeked
        // to the middle of the VIDEO, so the sheet only ever showed its second
        // half at twice the labelled time and the bottom rows came out empty.
        $spriteInterval = $wantSprite ? $duration / $spriteCount : 0.0;
        $spriteOffset = $spriteInterval / 2.0;
        $bifInterval = $wantBif ? $duration / $bifCount : 0.0;
        $bifOffset = $bifInterval / 2.0;

        // Each grid is anchored on its offset AS WRITTEN into the command (3 dp), so
        // the shared seek and every branch's trim are computed from those same
        // rounded values. The sample instants then match the two-pass code exactly.
        $spriteOriginArg = $wantSprite ? self::filterSeconds($spriteOffset) : null;
        $bifOriginArg = $wantBif ? self::filterSeconds($bifOffset) : null;
        $origins = [];
        if ($spriteOriginArg !== null) {
            $origins[] = (float) $spriteOriginArg;
        }
        if ($bifOriginArg !== null) {
            $origins[] = (float) $bifOriginArg;
        }
        $seek = $origins === [] ? 0.0 : min($origins);
        $seekArg = $origins === [] ? null : self::filterSeconds($seek);

        $spriteIntervalArg = $wantSprite ? self::filterSeconds($spriteInterval) : null;
        $spriteTrimArg = $spriteOriginArg === null
            ? null
            : self::filterOffset(max(0.0, (float) $spriteOriginArg - $seek));
        $bifIntervalArg = $wantBif ? self::filterSeconds($bifInterval) : null;
        $bifTrimArg = $bifOriginArg === null
            ? null
            : self::filterOffset(max(0.0, (float) $bifOriginArg - $seek));

        $spriteUsable = !$wantSprite || ($spriteIntervalArg !== null && $spriteTrimArg !== null);
        $bifUsable = !$wantBif || ($bifIntervalArg !== null && $bifTrimArg !== null);
        if ($seekArg === null || !$spriteUsable || !$bifUsable) {
            return null;
        }

        if (!is_dir($outputDir)) {
            if (!mkdir($outputDir, 0755, true) && !is_dir($outputDir)) {
                return null;
            }
        }

        $spritePath = $wantSprite ? $outputDir . '/' . self::SPRITE_FILENAME : null;
        $timelinePath = $wantSprite ? $outputDir . '/' . self::TIMELINE_FILENAME : null;
        $bifPattern = $wantBif ? $outputDir . '/bifframe_%05d.jpg' : null;

        // The sprite and timeline are written under temporary names and renamed
        // onto the final names only after the whole pass has been checked. The
        // sprite temporary keeps its .jpg extension, which selects the image muxer.
        $tempPrefix = $outputDir . '/' . self::TEMP_FILE_PREFIX;
        $spriteTemp = $spritePath === null ? null : $tempPrefix . self::SPRITE_FILENAME;
        $timelineTemp = $timelinePath === null ? null : $tempPrefix . self::TIMELINE_FILENAME;

        // One token per pass. The sprite stamp, every timeline entry and the BIF stamp carry
        // it, so a crash that leaves a new sprite beside an old timeline (or the reverse) is
        // detected by isComplete() instead of being accepted as a pair. The token is random,
        // so two passes never share one.
        $generation = bin2hex(random_bytes(8));
        $spriteGenPath = $spritePath === null ? null : $outputDir . '/' . self::SPRITE_GENERATION_FILENAME;
        $spriteGenTemp = $spriteGenPath === null ? null : $tempPrefix . self::SPRITE_GENERATION_FILENAME;

        $cols = self::TRICKPLAY_SPRITE_COLUMNS;
        $thumbW = self::TRICKPLAY_THUMB_WIDTH;
        $thumbH = self::TRICKPLAY_THUMB_HEIGHT;
        $margin = self::TRICKPLAY_MARGIN;
        $padding = self::TRICKPLAY_PADDING;

        // `tile`'s layout option is an IMAGE SIZE — `6x10`, not `6:10`. Written
        // with a colon it is parsed positionally as layout="6", which ffmpeg
        // rejects with "Unable to parse option value \"6\" as image size" and
        // the whole filtergraph fails, so NO sprite was ever produced.
        // Interpolated bare, not via escapeshellarg(): the values sit inside the
        // double-quoted -filter_complex argument, where the single quotes
        // escapeshellarg() adds would reach ffmpeg verbatim. filterSeconds() and
        // filterOffset() have already restricted them to digits and one dot.
        // `eof_action=pass` on both `fps` samplers. Measured with ffmpeg 6.1.1 on a
        // 120 s MKV and a 120 s MP4: `round` and `pass` gave the same 60 slots and
        // identical per-frame checksums of the sampled frames (framemd5). On a 118 s
        // MKV whose video ends early, both gave 59 slots, and the slot-count check
        // rejects that pass. The 59-of-60 result that first motivated `pass` was not
        // reproduced in that re-measurement, so the option is kept as the explicit
        // end-of-input behaviour, not as a claimed fix.
        $spriteChain = null;
        if ($wantSprite) {
            $spriteChain = sprintf(
                'trim=start=%s,setpts=PTS-%s/TB,fps=1/%s:eof_action=pass,'
                . 'scale=%d:%d,tile=%dx%d:margin=%d:padding=%d[sprite]',
                $spriteTrimArg,
                $spriteTrimArg,
                $spriteIntervalArg,
                $thumbW,
                $thumbH,
                $cols,
                (int) ceil($spriteCount / $cols),
                $margin,
                $padding
            );
        }
        // The slot counter is the sprite's own sampler, written out as one framemd5 line
        // per slot. A pass that ends before the last sample leaves fewer slots than
        // cells, and `tile` then fills the missing cells black with exit 0. The count is
        // what catches that; the sprite bytes cannot show it.
        $slotChain = null;
        if ($wantSprite) {
            $slotChain = sprintf(
                'trim=start=%s,setpts=PTS-%s/TB,fps=1/%s:eof_action=pass,scale=16:9[slots]',
                $spriteTrimArg,
                $spriteTrimArg,
                $spriteIntervalArg
            );
        }
        $bifChain = null;
        if ($wantBif) {
            $bifChain = sprintf(
                'trim=start=%s,setpts=PTS-%s/TB,fps=1/%s:eof_action=pass,scale=%d:-2[bif]',
                $bifTrimArg,
                $bifTrimArg,
                $bifIntervalArg,
                $bifWidth
            );
        }

        // One decode, fanned out: the input is split once, and each branch reads its own
        // labelled copy. A single branch needs no split.
        $branches = array_filter(
            ['sprite' => $spriteChain, 'slots' => $slotChain, 'bif' => $bifChain],
            static fn (?string $chain): bool => $chain !== null
        );
        if (count($branches) === 1) {
            $graph = '[0:v]' . (string) reset($branches);
        } else {
            $inputs = '';
            $parts = [];
            foreach ($branches as $name => $chain) {
                $inputs .= '[in_' . $name . ']';
                $parts[] = '[in_' . $name . ']' . $chain;
            }
            $graph = '[0:v]split=' . count($branches) . $inputs . ';' . implode(';', $parts);
        }

        $slotsTemp = $spriteTemp === null ? null : $tempPrefix . self::SLOT_COUNT_FILENAME;
        $cmd = $this->buildTrickplayArtefactsCommand(
            $videoPath,
            (string) $seekArg,
            $graph,
            $spriteTemp,
            $bifPattern,
            $bifCount,
            $slotsTemp
        );

        // Nothing a previous pass left may count towards this one. A crash leaves temporaries
        // and BIF frames behind, and an exit-0 run that writes nothing would otherwise
        // publish them. Callers hold the item's trickplay lock for the whole pass, so no
        // other pass is writing the directory while this one clears it.
        $this->clearStaleTrickplayFiles($outputDir, $bifPattern, $bifCount);

        $outputLines = [];
        $exitCode = 0;
        $slotCount = null;
        try {
            $this->runTrickplayCommand($cmd, $outputLines, $exitCode);
            $slotCount = $slotsTemp === null ? null : self::countFramemd5Frames($slotsTemp);
        } catch (\Throwable $e) {
            // A launch that throws part way leaves partial temporaries; discard them too.
            $this->discardTrickplayPass($spriteTemp, $timelineTemp, $bifPattern, $bifCount, $spriteGenTemp);
            throw $e;
        } finally {
            // The slot file is only a measurement. It is removed on every path, including
            // a thrown run, so it never outlives the pass.
            if ($slotsTemp !== null) {
                self::removeTrickplayFile($slotsTemp);
            }
        }

        // The pass is all-or-nothing. A non-zero exit, a sprite that is missing, or
        // a BIF with fewer frames than requested fails the whole pass and removes
        // everything it wrote. The exit code alone is not enough: a BIF cut short by
        // a mid-pass output error still leaves a complete-looking sprite, and the
        // BIF count is the only thing that shows the shortfall.
        $context = $logContext + [
            'video' => $videoPath,
            'exit_code' => $exitCode,
            'output' => implode("\n", $outputLines),
        ];

        if ($exitCode !== 0) {
            $this->logger->warning('Trickplay pass failed: ffmpeg exited non-zero', $context);
            $this->discardTrickplayPass($spriteTemp, $timelineTemp, $bifPattern, $bifCount, $spriteGenTemp);

            return null;
        }

        // Exit 0 is not proof of a complete read. A truncated Matroska input still
        // exits 0 and prints "File ended prematurely", and its sprite then carries
        // black cells over the missing tail. The command runs at `-loglevel error`,
        // so any output at all is an error report.
        if (self::reportedFfmpegError($outputLines)) {
            $this->logger->warning('Trickplay pass failed: ffmpeg reported an error', $context);
            $this->discardTrickplayPass($spriteTemp, $timelineTemp, $bifPattern, $bifCount, $spriteGenTemp);

            return null;
        }

        // A sprite whose sampler produced fewer slots than cells is a clip that ended
        // early: its last cells would be black. Each slot is one sample, so the count
        // must be exact. A missing count (no file) is treated as a mismatch.
        if ($spriteTemp !== null && $slotCount !== $spriteCount) {
            $this->logger->warning('Trickplay sprite has the wrong number of cells; pass discarded', $context + [
                'slot_count' => $slotCount,
                'expected_slots' => $spriteCount,
            ]);
            $this->discardTrickplayPass($spriteTemp, $timelineTemp, $bifPattern, $bifCount, $spriteGenTemp);

            return null;
        }

        if ($spriteTemp !== null && (!is_file($spriteTemp) || filesize($spriteTemp) === 0)) {
            $this->logger->warning('Trickplay sprite generation failed', $context);
            $this->discardTrickplayPass($spriteTemp, $timelineTemp, $bifPattern, $bifCount, $spriteGenTemp);

            return null;
        }

        $frames = [];
        $intervalMs = 0;
        if ($bifPattern !== null) {
            $frames = $this->collectBifFrames($bifPattern, $bifCount);
            // The same rounded seconds value the sampler's fps filter was given, so the
            // archive's labels and the frames' real spacing cannot disagree.
            $intervalMs = (int) round((float) $bifIntervalArg * 1000.0);
            if (count($frames) !== $bifCount || $intervalMs < 1) {
                $this->logger->warning('Trickplay BIF frames incomplete; pass discarded', $context + [
                    'expected_frames' => $bifCount,
                    'frames' => count($frames),
                    'interval_ms' => $intervalMs,
                ]);
                $this->discardTrickplayPass($spriteTemp, $timelineTemp, $bifPattern, $bifCount, $spriteGenTemp);

                return null;
            }
        }

        // The timeline is labelled with the sampler's rounded interval (the same value the fps
        // filter received), not the unrounded quotient, so the labels cannot drift from the grid.
        if ($timelineTemp !== null && $spriteGenTemp !== null) {
            $timelineWritten = $this->writeTrickplayTimeline(
                $timelineTemp,
                $spriteCount,
                (float) $spriteIntervalArg,
                $generation
            );
            $stamped = $timelineWritten && self::writeWholeFile($spriteGenTemp, $generation);
            if (!$stamped) {
                $this->logger->warning('Trickplay timeline could not be written; pass discarded', $context);
                $this->discardTrickplayPass($spriteTemp, $timelineTemp, $bifPattern, $bifCount, $spriteGenTemp);

                return null;
            }
        }

        // The stamp is published first and the timeline last. The timeline is the commit point:
        // a crash before it leaves a stamp that differs from the old timeline, so the pair is
        // incomplete rather than accepted.
        $published = $this->publishTrickplayFiles([
            [$spriteGenTemp, $spriteGenPath],
            [$spriteTemp, $spritePath],
            [$timelineTemp, $timelinePath],
        ]);
        if (!$published) {
            $this->logger->warning('Trickplay artefacts could not be published; pass discarded', $context);
            $this->discardTrickplayPass($spriteTemp, $timelineTemp, $bifPattern, $bifCount, $spriteGenTemp);

            return null;
        }

        return [
            'sprite' => $spritePath,
            'timeline' => $timelinePath,
            'bif_frames' => $frames,
            'bif_interval_ms' => $intervalMs,
            'generation' => $generation,
        ];
    }

    /**
     * Builds the single FFmpeg command line for a trickplay pass.
     *
     * Public builder (the {@see buildThumbnailBatchCommand()} grammar) so the
     * command SHAPE is testable without a real binary. There is exactly one `-i`:
     * the decode happens once and `-filter_complex` fans it out. Each image output
     * is an mjpeg output and therefore carries {@see self::MJPEG_STRICTNESS_ARGS}.
     * The process runs under `nice` at {@see self::TRICKPLAY_NICE_LEVEL} with the
     * decoder capped at {@see self::TRICKPLAY_DECODE_THREADS} threads.
     *
     * @param string      $videoPath  Source video path.
     * @param string      $seekArg    Pre-built bare-decimal input seek (filterSeconds()-restricted).
     * @param string      $filterGraph Complete `-filter_complex` graph, whose outputs are labelled
     *                                `[sprite]` and/or `[bif]`.
     * @param string|null $spritePath Absolute destination sheet path, or null to omit the sprite output.
     * @param string|null $bifPattern printf-style BIF frame pattern (…/bifframe_%05d.jpg), or null.
     * @param int         $bifCount   BIF frame cap for the `[bif]` output.
     * @param string|null $slotsPath  Absolute framemd5 path for the `[slots]` output, or null to omit it.
     *
     * @return string The fully built, shell-escaped FFmpeg command line.
     *
     * @since 0.103.0
     */
    public function buildTrickplayArtefactsCommand(
        string $videoPath,
        string $seekArg,
        string $filterGraph,
        ?string $spritePath,
        ?string $bifPattern,
        int $bifCount,
        ?string $slotsPath = null
    ): string {
        $outputs = '';
        if ($spritePath !== null) {
            $outputs .= sprintf(
                ' -map "[sprite]" -frames:v 1 %s %s',
                self::MJPEG_STRICTNESS_ARGS,
                escapeshellarg($spritePath)
            );
        }
        if ($slotsPath !== null) {
            $outputs .= sprintf(' -map "[slots]" -f framemd5 %s', escapeshellarg($slotsPath));
        }
        if ($bifPattern !== null) {
            $outputs .= sprintf(
                ' -map "[bif]" -frames:v %d -qscale:v 4 %s %s',
                $bifCount,
                self::MJPEG_STRICTNESS_ARGS,
                escapeshellarg($bifPattern)
            );
        }

        return sprintf(
            'nice -n %d %s -y -hide_banner -loglevel error -threads %d -ss %s -i %s '
            . '-filter_complex "%s"%s 2>&1',
            self::TRICKPLAY_NICE_LEVEL,
            escapeshellarg($this->ffmpegPath),
            self::TRICKPLAY_DECODE_THREADS,
            escapeshellarg($seekArg),
            escapeshellarg($videoPath),
            $filterGraph,
            $outputs
        );
    }

    /**
     * Executes one trickplay pass.
     *
     * Kept as its own protected seam so a test can capture the built command and
     * stand in for ffmpeg, which is what makes the pass's orchestration (gating,
     * timeline, BIF cleanup) unit-testable without a binary.
     *
     * @param string       $cmd      Fully built command line.
     * @param list<string> &$output  Captured output lines.
     * @param int          &$exitCode Process exit code.
     */
    protected function runTrickplayCommand(string $cmd, array &$output, int &$exitCode): void
    {
        $this->runCoroutineAwareCommand($cmd, $output, $exitCode);
    }

    /**
     * Formats a non-negative seconds offset for a filter argument.
     *
     * Unlike {@see filterSeconds()} this accepts zero, which is the correct value
     * for a branch that starts at the shared seek point.
     *
     * @param float $value Seconds, >= 0.
     *
     * @return string|null A bare decimal literal, or null if $value is unusable.
     */
    private static function filterOffset(float $value): ?string
    {
        if (!\is_finite($value) || $value < 0.0) {
            return null;
        }

        $formatted = self::seconds($value);

        return \preg_match('/^[0-9]+(\.[0-9]{1,3})?$/', $formatted) === 1 ? $formatted : null;
    }

    /**
     * Writes the sprite timeline: each entry maps a thumbnail index to its pixel
     * offset within the sheet and the time of the instant the thumbnail was sampled
     * at, the midpoint of its interval (`(i + 0.5) * interval`). The BIF labels its
     * frames at the interval start instead, so the two artefacts differ by half an
     * interval.
     *
     * The `tile` filter lays a thumbnail's top-left corner at
     * `margin + index * (size + padding)` — the margin is an outer border
     * applied ONCE, not per cell. Measured against a real sheet: 6 columns of
     * 160 px with margin 2 / padding 1 is 6*160 + 5*1 + 2*2 = 969 px wide,
     * and column 5 begins at 2 + 5*161 = 807. The previous
     * `index * (size + margin + padding)` drifted by `margin` per step and
     * put column 5 at 815, so every preview after the first column was
     * showing a slice of the wrong thumbnails.
     *
     * Each entry also carries the pass's `generation` token, which ties the timeline to the
     * sprite stamp and the BIF stamp of the same pass (see {@see TrickplayArtefacts::isComplete()}).
     */
    private function writeTrickplayTimeline(string $timelinePath, int $count, float $interval, string $generation): bool
    {
        $cols = self::TRICKPLAY_SPRITE_COLUMNS;
        $thumbW = self::TRICKPLAY_THUMB_WIDTH;
        $thumbH = self::TRICKPLAY_THUMB_HEIGHT;
        $margin = self::TRICKPLAY_MARGIN;
        $padding = self::TRICKPLAY_PADDING;

        $timeline = [];
        for ($i = 0; $i < $count; $i++) {
            $row = (int) floor($i / $cols);
            $col = $i % $cols;
            $x = $margin + $col * ($thumbW + $padding);
            $y = $margin + $row * ($thumbH + $padding);
            // Labelled at the MIDPOINT of the interval it covers: the sampler's offset is
            // interval / 2, so this is the instant the thumbnail is taken at. The BIF
            // labels its frames at the interval start (i * multiplier); that is unchanged.
            $time = ($i + 0.5) * $interval;
            // The generation stamp of the pass that wrote this entry. isComplete() requires
            // every entry to carry the same value as the sprite stamp and the BIF stamp.
            $timeline[] = ['time' => $time, 'x' => $x, 'y' => $y, 'generation' => $generation];
        }

        return self::writeWholeFile($timelinePath, json_encode($timeline, JSON_THROW_ON_ERROR));
    }

    /**
     * Writes a whole string to a file, true only when every byte was written.
     */
    private static function writeWholeFile(string $path, string $contents): bool
    {
        $bytes = @file_put_contents($path, $contents);

        return $bytes === strlen($contents);
    }

    /**
     * Returns the BIF frame paths that exist, in capture order, stopping at the first gap.
     *
     * ffmpeg's image2 muxer numbers from 1. Stopping at the first gap means a short
     * tail (rounding, or a file that ends early) yields the frames that DO exist
     * rather than a hole in the middle of the index.
     *
     * @return list<string>
     */
    private function collectBifFrames(string $pattern, int $count): array
    {
        $paths = [];
        for ($i = 1; $i <= $count; $i++) {
            $framePath = sprintf($pattern, $i);
            if (!is_file($framePath) || filesize($framePath) === 0) {
                break;
            }
            $paths[] = $framePath;
        }

        return $paths;
    }

    /**
     * Deletes every BIF frame a pass may have left behind, gap or no gap.
     */
    private function removeBifFrames(string $pattern, int $count): void
    {
        for ($i = 1; $i <= $count; $i++) {
            $framePath = sprintf($pattern, $i);
            if (is_file($framePath)) {
                @unlink($framePath);
            }
        }
    }

    /**
     * Deletes what an earlier pass left in an item directory: every temporary and
     * every BIF frame, including frames numbered past this pass's count from a larger
     * earlier run. Published artefacts under their final names are not touched.
     *
     * The directory sweep covers the pass's own frame range too; {@see removeBifFrames()}
     * is kept for that range so it is still cleared if the listing fails.
     */
    private function clearStaleTrickplayFiles(string $outputDir, ?string $bifPattern, int $bifCount): void
    {
        $names = scandir($outputDir);
        foreach ($names === false ? [] : $names as $name) {
            if (str_starts_with($name, self::TEMP_FILE_PREFIX) || str_starts_with($name, 'bifframe_')) {
                self::removeTrickplayFile($outputDir . '/' . $name);
            }
        }

        if ($bifPattern !== null) {
            $this->removeBifFrames($bifPattern, $bifCount);
        }
    }

    /**
     * Whether a trickplay pass's captured output reports an error.
     *
     * The pass runs at `-loglevel error` with stderr merged into the output, so a
     * clean run prints nothing. Any non-blank line is an error report, for example
     * "File ended prematurely" or "Invalid data found when processing input".
     *
     * @param list<string> $outputLines Captured output lines.
     */
    private static function reportedFfmpegError(array $outputLines): bool
    {
        foreach ($outputLines as $line) {
            if (trim($line) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Counts the frames a framemd5 file lists: one line per frame, after `#` headers.
     *
     * @return int|null The frame count, or null when the file is missing or unreadable.
     */
    private static function countFramemd5Frames(string $path): ?int
    {
        $lines = is_file($path) ? @file($path, FILE_IGNORE_NEW_LINES) : false;
        if ($lines === false) {
            return null;
        }

        $frames = 0;
        foreach ($lines as $line) {
            if ($line !== '' && $line[0] !== '#') {
                $frames++;
            }
        }

        return $frames;
    }

    /**
     * Deletes one file or symlink if it exists. Most callers are cleanup and ignore the result;
     * the rollback checks it.
     *
     * @return bool True when no file or symlink remains at the path.
     */
    private static function removeTrickplayFile(string $path): bool
    {
        if (!is_file($path) && !is_link($path)) {
            return true;
        }

        return @unlink($path);
    }

    /**
     * Removes the temporary artefacts and BIF frames of a failed trickplay pass.
     *
     * The final names are never touched here: a failed pass leaves the previous
     * complete artefacts (if any) in place, and nothing it wrote is published.
     *
     * @param string|null $spriteTemp   Sprite temporary, or null.
     * @param string|null $timelineTemp Timeline temporary, or null.
     */
    private function discardTrickplayPass(
        ?string $spriteTemp,
        ?string $timelineTemp,
        ?string $bifPattern,
        int $bifCount,
        ?string $spriteGenTemp = null
    ): void {
        foreach ([$spriteTemp, $timelineTemp, $spriteGenTemp] as $path) {
            if ($path !== null && (is_file($path) || is_link($path))) {
                @unlink($path);
            }
        }
        if ($bifPattern !== null) {
            $this->removeBifFrames($bifPattern, $bifCount);
        }
    }

    /**
     * Publishes the verified temporaries onto their final names, all or nothing.
     *
     * Each pair is [temporary, final], applied in order; a null pair is skipped. An
     * existing final keeps its old bytes under a previous-copy name, made as a hard link
     * (or a plain copy where links are not supported), and the temporary is then renamed
     * over the final name in one rename(). rename() replaces an existing target atomically
     * on the same filesystem, which the generation stamps already rely on. So the final name
     * is never absent during a publish: a reader sees the old whole file or the new whole
     * file, never "not found" and never a partial one.
     *
     * If any step fails, the replacements already made are undone, newest first: each
     * previous copy is renamed back over the new file, or the new file is removed when
     * there was no previous one. That removal is the only time a final name is absent. It
     * happens only when a later pair of the same pass fails and the name had no previous
     * copy, so the name was absent before the pass too. An item that was complete before the
     * pass keeps its complete artefacts. The previous copies are deleted once everything is
     * in place.
     *
     * A rollback puts old bytes back under a name whose validators a reader may already
     * have taken from the new file. {@see TrickplayController::serveArtefact()} documents
     * that residual window.
     *
     * A restore can also fail: its rename or removal is refused. The rollback then stops at
     * that name and logs a warning naming the file. It stops rather than carrying on, so the
     * stamp, which is published first and therefore restored last, still holds the new pass's
     * token. The timeline is published last, so a failed publish never renames it and it still
     * holds the old token. The two disagree, and isComplete() reports the item as torn until it
     * is regenerated. The name that failed keeps its new bytes, and its previous copy stays
     * under the previous-copy name until the next pass sweeps it. Serving is unchanged: the
     * controller still serves whichever files exist (see TrickplayArtefacts::isComplete()).
     *
     * @param list<array{string|null, string|null}> $pairs [temporary, final] in publish order.
     *
     * @return bool True when every artefact is published; false with the previous state restored.
     */
    private function publishTrickplayFiles(array $pairs): bool
    {
        $replaced = [];
        foreach ($pairs as [$temp, $final]) {
            if ($temp === null || $final === null) {
                continue;
            }

            $previous = null;
            if (is_file($final)) {
                $previous = dirname($final) . '/' . self::TEMP_FILE_PREFIX . 'previous-' . basename($final);
                self::removeTrickplayFile($previous);
                if (!$this->keepPreviousCopy($final, $previous)) {
                    $this->restoreTrickplayFiles($replaced);

                    return false;
                }
            }

            if (!$this->renameTrickplayPath($temp, $final)) {
                // The final name still holds its previous bytes, so only the extra name goes.
                if ($previous !== null) {
                    self::removeTrickplayFile($previous);
                }
                $this->restoreTrickplayFiles($replaced);

                return false;
            }
            $replaced[] = [$final, $previous];
        }

        foreach ($replaced as [, $previous]) {
            if ($previous !== null) {
                self::removeTrickplayFile($previous);
            }
        }

        return true;
    }

    /**
     * Gives an existing final a second name for its current bytes, so a rollback can restore them.
     *
     * A hard link costs no I/O and leaves the final name where it is. Where links are not
     * supported the bytes are copied instead. Either way the final name itself is not touched.
     *
     * @param string $final    The published name that holds the old bytes.
     * @param string $previous The previous-copy name to create.
     *
     * @return bool True when the previous copy exists.
     */
    private function keepPreviousCopy(string $final, string $previous): bool
    {
        if ($this->linkTrickplayPath($final, $previous) || @copy($final, $previous)) {
            return true;
        }
        self::removeTrickplayFile($previous);

        return false;
    }

    /**
     * Gives a path a second name as a hard link. Keeping the previous copy goes through this seam
     * so a test can refuse the link and check the copy fallback. Production behaviour is plain link().
     *
     * @return bool True when the link was made.
     */
    protected function linkTrickplayPath(string $target, string $link): bool
    {
        return @link($target, $link);
    }

    /**
     * Renames one path onto another. Publishing goes through this seam so a test can make
     * one rename fail and check the rollback. Production behaviour is plain rename().
     *
     * @return bool True when the rename succeeded.
     */
    protected function renameTrickplayPath(string $from, string $to): bool
    {
        return @rename($from, $to);
    }

    /**
     * Undoes the replacements of a publish that failed part way, newest first.
     *
     * Stops at the first restore that is refused and logs a warning naming the file; see
     * {@see publishTrickplayFiles()} for what that leaves torn.
     *
     * @param list<array{string, string|null}> $replaced Pairs of [final path, previous copy or null].
     */
    private function restoreTrickplayFiles(array $replaced): void
    {
        foreach (array_reverse($replaced) as [$final, $previous]) {
            $restored = $previous !== null
                ? $this->renameTrickplayPath($previous, $final)
                : self::removeTrickplayFile($final);
            if (!$restored) {
                $this->logger->warning('Trickplay rollback could not restore a file; item left torn', [
                    'file' => $final,
                    'previous' => $previous,
                ]);

                return;
            }
        }
    }

    /**
     * Extracts the individual JPEG frames a Roku BIF archive is built from.
     *
     * A BIF is a container of whole JPEG files, so the frames cannot be carved
     * out of `sprite.jpg`: that sheet is 160x90 per cell (half Roku's smallest
     * recommended trickplay size) and re-encoding an already-compressed tile
     * would compound the loss. The frames are sampled at Roku's recommended width
     * and, like the sprite, at the midpoint of each interval.
     *
     * A thin wrapper over {@see generateTrickplayArtefacts()} with no sprite
     * branch. Production calls the combined pass so the two outputs share one
     * decode; this entry point is kept for callers that want the BIF alone.
     *
     * The caller owns the returned files and is expected to delete them once the
     * archive is written.
     *
     * @param string $videoPath Source video file path.
     * @param string $outputDir Directory to write the frames into.
     * @param int    $count     Number of frames to extract (default 60).
     * @param int    $width     Frame width in pixels; height follows the source
     *                          aspect ratio, rounded to an even number.
     *
     * @return array{0: list<string>, 1: int}|null `[frame paths in capture order,
     *         milliseconds between consecutive frames]`, or null on failure.
     *
     * @since 0.103.0
     */
    public function generateBifFrames(
        string $videoPath,
        string $outputDir,
        int $count = 60,
        int $width = 320
    ): ?array {
        if ($count < 2 || $width < 2) {
            return null;
        }

        // Same as generateTrickplaySprites(): no caller holds the item lock, so this takes it.
        $lock = TrickplayArtefacts::tryLock($outputDir);
        if ($lock === null) {
            $this->logger->info('Trickplay BIF pass skipped: another pass holds the item', [
                'output_dir' => $outputDir,
            ]);

            return null;
        }

        try {
            $result = $this->generateTrickplayArtefacts($videoPath, $outputDir, 0, $count, $width);
        } finally {
            TrickplayArtefacts::unlock($lock);
        }
        if ($result === null || $result['bif_frames'] === []) {
            return null;
        }

        return [$result['bif_frames'], $result['bif_interval_ms']];
    }

    /**
     * Sets the preferred hardware accelerator from configuration.
     *
     * When set, {@see getBestAcceleratorForCodec()} will prefer this accelerator
     * over others when it supports the requested codec.
     *
     * @param string|null $name Accelerator name (e.g., 'cuda', 'qsv', 'vaapi') or null to clear
     *
     * @since 0.36.0
     */
    public function setPreferredAccelerator(?string $name): void
    {
        $this->preferredAccelerator = $name;
    }

    /**
     * Sets the transcoding configuration.
     *
     * Configuration should include:
     *  - tone_mapping_mode: 'none' | 'zscale' | 'libplacebo'
     *  - prefer_hdr_output: bool
     *
     * @param array<mixed, mixed> $config Transcoding configuration array
     *
     * @since 0.36.0
     */
    public function setConfig(array $config): void
    {
        $this->config = $config;
    }

    /**
     * Loads transcoding configuration from the config file.
     *
     * @param string $configPath Path to the transcoding.php config file
     *
     * @return void
     *
     * @since 0.36.0
     */
    public function loadConfig(string $configPath): void
    {
        if (is_file($configPath) && is_readable($configPath)) {
            $config = include $configPath;
            if (is_array($config)) {
                $this->config = $config;
            }
        }
    }

    /**
     * Returns the current transcoding configuration.
     *
     * @return array<string, mixed>
     *
     * @since 0.36.0
     */
    public function getConfig(): array
    {
        return $this->config;
    }

    /**
     * Returns the preferred accelerator name from configuration.
     *
     * @return string|null
     *
     * @since 0.36.0
     */
    public function getPreferredAccelerator(): ?string
    {
        return $this->preferredAccelerator;
    }

    /**
     * Detects and returns all available hardware accelerators on this machine.
     *
     * Runs `ffmpeg -hide_banner -hwaccels` to discover available hwaccel methods,
     * then probes each for specific encoders using `ffmpeg -hide_banner -encoders`.
     *
     * Results are cached after the first call.
     *
     * @return array<string, HardwareAccelerator> Map of accelerator name to accelerator object
     *
     * @since 0.36.0
     */
    public function getHardwareAccelerators(): array
    {
        if ($this->hardwareAccelerators !== null) {
            return $this->hardwareAccelerators;
        }

        $accelerators = [];

        // Get list of available hwaccels from ffmpeg
        $cmd = sprintf(
            '%s -hide_banner -hwaccels 2>/dev/null',
            escapeshellarg($this->ffmpegPath)
        );

        $output = $this->runCoroutineAwareShellExec($cmd);
        if (!is_string($output)) {
            $this->hardwareAccelerators = [];
            return [];
        }

        $lines = explode("\n", trim($output));
        // First line is "Hardware accelerator methods:" or empty, skip it
        $hwaccelNames = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || $line === 'Hardware accelerator methods:') {
                continue;
            }
            $hwaccelNames[] = $line;
        }

        // Get all available encoders in one shot
        $encodersCmd = sprintf(
            '%s -hide_banner -encoders 2>/dev/null',
            escapeshellarg($this->ffmpegPath)
        );
        $encodersOutput = $this->runCoroutineAwareShellExec($encodersCmd);
        $allEncoders = is_string($encodersOutput) ? $encodersOutput : '';

        // Map hwaccel name → encoder suffixes to check
        $encoderMap = [
            'cuda'          => ['h264_nvenc', 'hevc_nvenc'],
            'qsv'           => ['h264_qsv', 'hevc_qsv'],
            'vaapi'         => ['h264_vaapi', 'hevc_vaapi'],
            'opencl'        => ['hevc_cl'],
            'videotoolbox'  => ['h264_videotoolbox', 'hevc_videotoolbox'],
            'amf'           => ['h264_amf', 'hevc_amf'],
            'd3d11va'       => ['h264_d3d11va', 'hevc_d3d11va'],
            'dxva2'         => ['h264_dxva2', 'hevc_dxva2'],
            'v4l2m2m'       => ['h264_v4l2m2m', 'hevc_v4l2m2m'],
        ];

        foreach ($hwaccelNames as $name) {
            if (!isset($encoderMap[$name])) {
                // Unknown hwaccel — still expose it with no known encoders
                $accelerators[$name] = new HardwareAccelerator($name, [], true);
                continue;
            }

            $encoderSuffixes = $encoderMap[$name];
            $foundEncoders = [];

            foreach ($encoderSuffixes as $suffix) {
                if (str_contains($allEncoders, $suffix)) {
                    $foundEncoders[] = $suffix;
                }
            }

            $accelerators[$name] = new HardwareAccelerator($name, $foundEncoders, true);
        }

        $this->hardwareAccelerators = $accelerators;
        $this->logger->info('Hardware accelerators detected', [
            'accelerators' => array_keys($accelerators),
        ]);

        return $accelerators;
    }

    /**
     * Returns all available hardware accelerators as a flat array.
     *
     * Alias for {@see getHardwareAccelerators()} for callers that need a list.
     *
     * @return array<string, HardwareAccelerator>
     *
     * @since 0.36.0
     */
    public function getAvailableHardwareAccelerators(): array
    {
        return $this->getHardwareAccelerators();
    }

    /**
     * Returns the accelerator with the given name, or null if not available.
     *
     * @param string $name Accelerator name (e.g., 'cuda', 'qsv', 'vaapi')
     *
     * @return HardwareAccelerator|null
     *
     * @since 0.36.0
     */
    public function getAcceleratorByName(string $name): ?HardwareAccelerator
    {
        $accelerators = $this->getHardwareAccelerators();

        return $accelerators[$name] ?? null;
    }

    /**
     * Returns the best accelerator for a given codec.
     *
     * Preference order:
     *  1. Configured preferred accelerator (if it supports the codec)
     *  2. First available accelerator that has an encoder for the codec
     *
     * @param string $codec Codec name (e.g., 'h264', 'hevc', 'av1')
     *
     * @return HardwareAccelerator|null Best matching accelerator or null if none support the codec
     *
     * @since 0.36.0
     */
    public function getBestAcceleratorForCodec(string $codec): ?HardwareAccelerator
    {
        $accelerators = $this->getHardwareAccelerators();

        // Prefer configured preferred accelerator first
        if ($this->preferredAccelerator !== null) {
            $preferred = $accelerators[$this->preferredAccelerator] ?? null;
            if ($preferred !== null && $preferred->supportsCodec($codec)) {
                return $preferred;
            }
        }

        // Fall back to first accelerator that has an encoder for this codec
        foreach ($accelerators as $accelerator) {
            if ($accelerator->supportsCodec($codec)) {
                return $accelerator;
            }
        }

        return null;
    }
}
