<?php

/**
 * FFmpeg configuration.
 *
 * This file contains ffmpeg-specific settings (paths, timeouts, concurrent limits)
 * as well as a deprecated hwaccel bridge.
 *
 * @deprecated The 'hwaccel' key below is deprecated. It now delegates to
 *             \Phlix\Config\HwAccelConfig::get() which provides the SINGLE SOURCE
 *             OF TRUTH for hardware acceleration settings. The method returns a
 *             merged config that combines hwaccel base settings with transcoding.php
 *             tone-map and preferred accelerator settings.
 *
 *             For runtime config, always use:
 *               $config = \Phlix\Config\HwAccelConfig::get();
 *
 *             Or in DI/container contexts that read from ffmpeg.php config array:
 *               $config['hwaccel'] = \Phlix\Config\HwAccelConfig::get();
 *
 * @since 0.1.0
 */

declare(strict_types=1);

use Phlix\Common\Env\EnvConfig;

// HwAccelConfig is now autoloaded from src/Config/HwAccelConfig.php via PSR-4.

return [
    'ffmpeg_path' => '/usr/bin/ffmpeg',
    'ffprobe_path' => '/usr/bin/ffprobe',
    'transcode_dir' => '/var/transcodes',
    'segment_dir' => '/var/segments',
    // INERT — kept for config/admin-UI compatibility only. No admission path enforces
    // it: on-demand jobs are never 'running', and a job is a playlist that costs no CPU
    // until a segment is requested. The real encode ceiling is
    // server.hls.max_concurrent_segments (HLS_MAX_CONCURRENT_SEGMENTS, default 8).
    'max_concurrent_transcodes' => 4,
    // Flat backstop (seconds; 0 disables the wrapper) for spawns WITHOUT a
    // scheduled window: the rolling time-shift buffer and FfmpegRunner's
    // detached transcode jobs. Scheduled DVR captures no longer take it —
    // since S-server-stream-02 their `timeout` wrapper is derived from the
    // programme's own effective end (end_time + post_padding) plus margin,
    // so captures longer than this value are not SIGTERM'd mid-flight while
    // a stuck capture still cannot hold a tuner forever.
    'transcode_timeout' => 7200,
    // Watchdog for detached on-demand SEGMENT encodes (SegmentProcessRegistry::sweep()).
    // A segment is 6 s of content. A healthy CMAF encode advances its progress
    // (out_time_us) every 0.2–2 s, but it writes no progress at all during its
    // end-of-input flush. Measured: 4.7 s at 720p veryslow on one thread. On the dev host (load
    // about 15), a 4K 1-thread veryslow flush is 30.6 s, and a 4K 1-thread encode takes 98.9 s
    // wall. So an encode with no progress for 90 s is killed.
    // That covers the measured 4K flush with about 3× margin. Under 2× contention the flush is
    // a linear projection of about 61 s, not a measurement, and 90 s covers that with about 1.5×
    // margin. A kill does not free the cap slot or the .part temp itself. The SIGKILL pass does,
    // 0.5 to 5.5 s after TERM (the grace, plus up to one 5 s watchdog tick). A temp and its slot
    // are held past that pass only under the rule below, which applies when the membership is
    // unknown at TERM (/proc unreadable then, or absent at registration so no start time was
    // recorded) or when the identity is unknown at the grace. Such a hold lasts until
    // transcode_timeout has passed since the TERM. The bound is measured from the TERM, not from
    // registration. A launch with a recorded start time, and with no membership snapshot or an
    // unknown identity at the grace, is held while its launched process is alive. An unchecked
    // launch (no start time) is held while its process group is alive, not while its PID is alive.
    // In a mixed record, a launch with a recorded start time is released at the grace once it has
    // been KILLed or is dead, unless it has no snapshot or its identity is unknown at the grace.
    // The 300 s wall cap is about 3× the measured 4K wall time.
    // Both bounds are far below transcode_timeout, which remains the last backstop.
    // Non-positive values fall back to the registry defaults.
    'segment_stall_seconds' => 90,
    'segment_max_wall_seconds' => 300,

    /**
     * playback-lag wave C: thread cap for the SOFTWARE libx264 segment encoder
     * (emitted as `-threads N` by FfmpegRunner::buildSegmentCommand() on the
     * libx264 branch only — never the copy branch, the audio builders, or any
     * hw-accel builder).
     *
     * WHY (the honest version): this is CONTENTION FAIRNESS, not throughput
     * magic. Left alone, x264 sizes its thread pool to the whole machine — and
     * the HEVC/hybrid decoder chain spawns its own pool on top — so each
     * concurrent software segment encode auto-launches roughly (cores + 2)
     * runnable threads. FIELD-hub-phlix measured the consequence on a
     * GPU-less 12-core prod host: 3.2–4.7 s per 6 s segment at the default
     * in-flight mix (worst 7.9 s on a segment the reader itself was waiting
     * for), i.e. every encode finishes, but each one runs 2–4x slower than it
     * alone would, and segments cross the client's fragment timeout that
     * produces the seek-cascade overlay. Capping per-encode threads leaves
     * cores in reserve for the OTHER encodes sharing the box; the sum of the
     * encodes' aggregate progress is unchanged, but each individual segment
     * lands predictably inside its own wall-time budget. Setting 0 (or a
     * negative) disables the flag entirely and restores x264's auto-sizing.
     *
     * This value is the budget CEILING for one segment encode. TranscodeManager sets
     * `encode_threads` on every launch to min(ceiling, max(2, cpus / in-flight encodes)), so a
     * lone encode on a 4-core host runs 4 threads, and each encode in a crowd gets a smaller
     * share, never more than the ceiling. A caller may also pass `encode_threads` in the
     * segment params for one launch (see FfmpegRunner::buildSegmentCommand()); that value is
     * clamped to 1..64 and is not capped by this ceiling. When no per-launch value is supplied,
     * FfmpegRunner uses this configured value, or its own default of 8 when nothing is wired
     * (hand-built runners and tests). A lone encode runs faster with more threads: measured on
     * hub.phlix, one 6 s 1080p segment with yuv420p took 6.3 s at 4 threads, 4.1 s at 8 and
     * 3.6 s at 12.
     *
     * Default: a fixed 8 on every host, regardless of core count. The literal 8 here must match
     * FfmpegRunner::DEFAULT_SEGMENT_ENCODE_THREADS; a test asserts that they are equal. Env
     * override: PHLIX_SEGMENT_ENCODE_THREADS (the `"0"`-survives rule, M-SERVER-34 —
     * this is why the helper is EnvConfig::integer and not `getenv() ?: `).
     */
    'segment_encode_threads' => EnvConfig::integer('PHLIX_SEGMENT_ENCODE_THREADS', 8),

    /**
     * perf #5: thread cap for the SOFTWARE decoder of a software segment encode.
     *
     * Emitted as an INPUT option, `-threads N` before `-i`, so it sizes the
     * decoder's frame-thread pool. `segment_encode_threads` above caps only the
     * output side (the x264 pool); without this the decoder auto-sizes to the whole
     * machine on every concurrent encode. Applies to the software builder's
     * non-copy video path only: a stream copy decodes nothing, and the hardware
     * decode paths are not touched.
     *
     * MEASURED (hub.phlix, 12-core EPYC, 30 s of 1080p H.264 at -ss 1800, output
     * `-threads 4` held fixed, two passes): decoder auto 10.3 s, 1 thread 10.4-10.6 s,
     * 2 threads 10.3-10.7 s, 4 threads 10.1-10.6 s wall. Every setting is within
     * run-to-run noise, so this cap showed no benefit on that clip.
     *
     * Default 0: the flag is off and the decoder auto-sizes, which is identical to the
     * behaviour before this knob existed. Enabling it is an opt-in for hosts that run
     * many concurrent software encodes of 4K-class sources, where the decoder's
     * auto-sized pool is expected to contend. Measure on your own host before enabling
     * it. A positive value bounds the decoder's frame-thread pool; 0 or a negative
     * value disables the flag. A value above 64 is clamped to 64 where it is read
     * (FfmpegRunner::MAX_SEGMENT_DECODE_THREADS), so an absurd value cannot reach ffmpeg as
     * `-threads` with a huge count. The encode cap above is not clamped by this. The env value
     * is read by EnvConfig::integer like every
     * other integer knob, so a non-numeric value reads as its (int) cast (`abc` is 0,
     * which is off; `4x` is 4). Env override: PHLIX_SEGMENT_DECODE_THREADS.
     */
    'segment_decode_threads' => EnvConfig::integer('PHLIX_SEGMENT_DECODE_THREADS', 0),

    /**
     * perf #11: directory for the persisted, cross-worker ffprobe cache
     * ({@see \Phlix\Media\Transcoding\ProbeCache}). One small JSON file per media
     * path, keyed by realpath and validated by size + mtime, so it survives worker
     * restarts and is shared by all 14 HTTP workers. Without it each worker re-probes
     * every file once and the first request after a restart pays for it.
     *
     * OPT-IN, OFF BY DEFAULT. The default is empty, so the container runs memo-only: no disk
     * writes, no directory creation and no prune timer. The cache is enabled only when
     * PHLIX_PROBE_CACHE_DIR is set to a non-empty absolute path. Why it is not on by default:
     * ffprobe tags are personal metadata (titles, file paths and similar), so enabling the cache
     * writes them to disk, even at mode 0600; and a first scan can write up to about 655 MB in the
     * worst case (10000 entries of 64 KiB each). The memo-only path loses only cold-start speed:
     * each worker probes each file once after a start, as it did before perf #11.
     *
     * Entries are written atomically (mode 0600) and bounded: entries over 64 KiB
     * are not stored. A background timer prunes the directory (never on a probe request)
     * only while it holds more than 10000 entries, down to 9000. One worker prunes per
     * interval, because all workers share the directory. A directory that cannot be
     * created or written is a cache miss, never a request failure.
     *
     * Trust: the cache is used only when the check passes. The path must be absolute (a
     * relative path, or one with a "." or ".." segment, disables the cache). The directory must be
     * a real directory, not a symlink, owned by the effective uid of the Phlix process, with no group or other write
     * bit. The realpath of the directory, and each ancestor of it up to /, must not be
     * writable by group or other unless it is sticky and owned by root or the effective uid, so a
     * symlinked ancestor is
     * judged by its target too. The location check runs once per worker at build. Each read
     * and write re-checks the directory and its device and inode. A directory that was
     * removed while the worker ran is recreated, and the whole location check runs again
     * before it is used. A replaced directory is adopted only if it passes the same checks; one that
     * fails them disables the cache for the process. Another local user could otherwise plant probe
     * results that drive copy/transcode decisions. A
     * failed check disables the disk cache (one warning per worker), and the server probes as
     * before.
     *
     * Residual race: PHP has no openat(2), so a directory swapped in the microseconds
     * between the check and the open or rename is not closed. The device-and-inode check
     * catches a swap that is still in place at the next operation. The system temp directory
     * is not the default any more. Point PHLIX_PROBE_CACHE_DIR at a directory owned by the service
     * user (e.g. under /var/phlix), which the operator creates, to enable the cache and keep it
     * across reboots. A reboot only costs re-probing.
     */
    'probe_cache_dir' => EnvConfig::text('PHLIX_PROBE_CACHE_DIR', ''),

    // S8: bounded fan-out cap for MediaScanner::scanFlat()'s concurrent ffprobe
    // pool (only active inside a Swoole coroutine — see MediaScanner). Mirrors
    // the max_concurrent_transcodes knob's style/placement.
    'max_concurrent_scan_probes' => 4,

    /**
     * Hardware acceleration settings.
     *
     * @deprecated Use \Phlix\Config\HwAccelConfig::get() instead.
     *             This key now delegates to hwaccel.php for the authoritative config.
     *             The merged config combines hwaccel base settings with
     *             transcoding.php tone-map mode and preferred accelerator settings.
     */
    'hwaccel' => \Phlix\Config\HwAccelConfig::get(),

    'hwaccel_profiles' => require __DIR__ . '/hwaccel_profiles.php',
    'subtitles' => require __DIR__ . '/subtitles.php',
    'dash' => [
        'enabled' => true,
        'segment_dir' => '/var/segments',
        'default_codecs' => [
            'video' => 'avc1.64001f',
            'audio' => 'mp4a.40.2',
        ],
    ],

    /**
     * SV-3.3: Loudness normalization settings (ebur128/loudnorm filter).
     *
     * When enabled, audio transcode jobs will apply loudness normalization.
     * Target values follow EBU R128 standard:
     *   - Podcast/Online: I=-16, LRA=11, TP=-1.5
     *   - Broadcast: I=-23, LRA=7, TP=-2.0
     *   - Streaming (Netflix-style): I=-27, LRA=2.0, TP=-2.0
     *
     * Set to null to disable, or an array with 'I', 'LRA', 'TP' keys to enable.
     *
     * OPERATOR NOTE: loudnorm applies ONLY to RE-ENCODED audio. Any rung that
     * copies the source audio stream (`-c:a copy`, e.g. the `original` variant)
     * and every direct-play session bypass loudness normalization BY DESIGN —
     * you cannot apply an audio filter to a copied (non-decoded) stream. To
     * normalize such content it must be transcoded (audio re-encode), not copied.
     *
     * REPLAYGAIN POSTURE (S035b): the scan pipeline persists each track's RAW
     * ReplayGain tags in `music_tracks.replay_gain_track` / `_album` (migration
     * 139) and the music API exposes them verbatim for CLIENT-side normalization
     * at playback time. That is the estate's only sanctioned gain path: this
     * `loudness` block remains TRANSCODE-TIME ONLY, the server never applies the
     * stored gains itself, and tag presence never triggers a re-encode nor
     * flips `loudness.enabled`. The copy/`original` rungs above keep source
     * levels by design — a client holding the tags restores perceived loudness
     * per track without any server work.
     */
    'loudness' => [
        'enabled' => false,
        'I' => -16,
        'LRA' => 11,
        'TP' => -1.5,
    ],
];
