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
use Phlix\Common\Uuid;
use Phlix\Common\Util\RowMap;
use Phlix\Media\Library\ItemRepository;
use Phlix\Media\Streaming\AbrLadder;
use Phlix\Media\Streaming\Dash\AdaptationSet;
use Phlix\Media\Streaming\Dash\DashStreamer;
use Phlix\Media\Streaming\Dash\Representation;
use Phlix\Media\Streaming\Dash\SegmentTemplate;
use Phlix\Media\Streaming\Rendition;
use Phlix\Media\Streaming\SourceProfile;
use Phlix\Media\Transcoding\Subtitles\SubtitleExtractor;
use Phlix\Server\Http\RequestContext;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Workerman\MySQL\Connection;

/**
 * Transcode Manager - Manages media transcoding jobs and lifecycle.
 *
 * Coordinates transcoding operations by creating FFmpeg jobs, tracking their
 * status, managing concurrent job limits, and cleaning up stale jobs.
 * Integrates with the streaming system to provide transcoded content.
 *
 * @author Phlix Media Server Team
 * @version 1.0.0
 * @description Job management for FFmpeg-based media transcoding with concurrency limits
 * @see FfmpegRunner For FFmpeg process execution
 */
class TranscodeManager
{
    /** @var Connection Database connection for job persistence */
    private Connection $db;

    /** @var FfmpegRunner FFmpeg execution engine */
    private FfmpegRunner $ffmpeg;

    /** @var string Base directory for HLS segments */
    private string $segmentDir;

    /**
     * S58 — the MPD authoring library, used to publish `manifest.mpd` beside the
     * HLS playlists.
     *
     * Constructed here rather than injected on purpose. The ctor's optional
     * parameters are exactly the shape PHP-DI's `autowire()` SKIPS, so a
     * `?DashStreamer $dashStreamer = null` would resolve to null under the
     * container and silently emit no manifest at all — the failure mode this
     * whole subsystem already suffered (`StreamManager::setDashStreamer()` has
     * never had a caller, which is why the library was dead). A hard `new` of a
     * dependency-free formatter cannot degrade.
     */
    private DashStreamer $dashStreamer;

    /**
     * @var int Retained for constructor/config compatibility ONLY. Not enforced:
     *          no admission path reads it (see {@see ensureHlsJob()}). The effective
     *          encode bound is the in-flight segment cap, {@see $maxConcurrentSegments}.
     */
    private int $maxConcurrentTranscodes;

    /**
     * Effective software-encode tunables behind `transcoding.preset`,
     * `transcoding.crf_h264` and `transcoding.audio_bitrate`.
     *
     * Read at param-assembly time (class (a) LIVE) at every site that builds an
     * encode `$params` array, and folded into the job key via
     * {@see EncodeSettings::fingerprint()} so a change is not masked by a
     * reused job.
     */
    private EncodeSettings $encodeSettings;

    /** @var int Target HLS segment duration in seconds */
    private int $segmentSeconds;

    /** @var int Ceiling on simultaneous on-demand segment encodes across all jobs */
    private int $maxConcurrentSegments;

    /** @var int Size budget (bytes) for the on-demand segment cache before LRU eviction */
    private int $cacheMaxBytes;

    /** @var int Age (seconds) after which an idle segment-job directory is reclaimed */
    private int $cacheMaxAgeSeconds;

    /** @var int Max time (ms) to wait for an on-demand segment encode before giving up */
    private int $segmentMaxWaitMs;

    /** @var int Minimum free bytes required on the segment cache filesystem */
    private int $minDiskSpaceBytes;

    /**
     * C6: number of top-rung segments a fresh job pre-generates at creation
     * (0 disables). See {@see self::PREWARM_SEGMENT_COUNT}.
     */
    private int $prewarmSegments;

    /**
     * SV-3.3(1A): loudness-normalization target params threaded from
     * `config/ffmpeg.php`'s `loudness` block via {@see \Phlix\Common\Container\Providers\TranscodeServicesProvider},
     * or null when loudnorm is disabled/unconfigured. Shape when set:
     * `['I'=>float, 'LRA'=>float, 'TP'=>float]`.
     *
     * INERT today: this is pure plumbing so a later sub-step (1B) can seed
     * `$params['loudnorm']` at the encode param-assembly sites (computeSegmentParams
     * / the ABR rendition branch / produceAudioSegment). Nothing in an encode path
     * reads it yet, so a populated value changes no behavior until 1B lands.
     *
     * @var array<string, float>|null
     */
    private readonly ?array $loudnormParams;

    /** @var LoggerInterface Logger instance */
    private LoggerInterface $logger;

    /** @var SubtitleExtractor Detects + builds extraction for embedded text subs */
    private SubtitleExtractor $subtitleExtractor;

    /** @var string Absolute php binary path used by the detached VTT cleaner step */
    private string $phpBinary;

    /** @var string Absolute path to the scripts/clean-vtt.php cleaner CLI */
    private string $cleanVttScript;

    /** @var int|null Unix timestamp of the last reaper run, or null if never run. */
    private ?int $lastReaperRun = null;

    /**
     * In-worker LRU cache of narrowed transcode_jobs rows, keyed by job id.
     *
     * A job row is written once at creation; thereafter only its `status`/`error`
     * change (completion, failure, reap), and every such write invalidates the entry
     * ({@see invalidateJobRowCache()}) — this class is the sole writer of the table —
     * so a cache hit is always coherent with the DB. The parsed `variants` ladder is
     * memoised alongside the raw row so per-segment readers ({@see ensureSegment()},
     * {@see getJobVariants()}) never re-`json_decode` it. Bounded by
     * {@see JOB_ROW_CACHE_MAX} with oldest-first eviction to cap memory in long-lived
     * workers.
     *
     * Coherence is guarded by {@see $jobRowEpoch}, not by any assumption about DB
     * query ordering: with the coroutine connection pool enabled a reader and a
     * writer hold DIFFERENT physical connections, so a miss's `SELECT` and a
     * concurrent state write are no longer mutex-serialised and can complete in
     * either order. {@see jobRowEntry()} therefore only populates the cache when the
     * epoch is unchanged across its query — see that method's docblock.
     *
     * @var array<string, array{row: array<string, mixed>, variants: array<mixed>|null}>
     */
    private array $jobRowCache = [];

    /**
     * Per-jobId monotonically-increasing invalidation epoch (implicitly 0 for any
     * jobId not yet present). {@see invalidateJobRowCache()} increments the jobId's
     * epoch on every state write; {@see jobRowEntry()} snapshots it before a
     * cache-miss `SELECT` and refuses to populate the cache if it changed while the
     * query was in flight — so a write that raced a reader's in-flight query can
     * never be overwritten by that reader's now-stale row.
     *
     * @var array<string, int>
     */
    private array $jobRowEpoch = [];

    /** @var int Max distinct job rows retained in the in-worker LRU before eviction. */
    private const JOB_ROW_CACHE_MAX = 256;

    /**
     * In-worker set of on-demand segment encodes THIS worker launched and believes
     * are still running, keyed by the absolute final segment path
     * (`.../{jobId}/seg-v{variant}-NNNNN.ts`, which embeds the (jobId, variant,
     * index) tuple) → `{at: monotonic launch-ms, gen: generation-token}`.
     *
     * Backs the memory-based per-segment DEDUP check
     * ({@see segmentEncodeInFlight()}) so a client retry of a slow segment (the
     * common hls.js first-byte-timeout re-request — by far the more frequent of the
     * two hot-path checks) no longer globs `{final}.part-*` per request. **The
     * GLOBAL CAP is NOT derived from this set** — it is the cross-worker slot ledger
     * (see {@see EncodeSlotLedger} and {@see admitSegmentLaunch()}). An entry is added
     * the instant an encode is launched and
     * removed when its launcher observes completion or failure
     * ({@see produceSegment()}'s `finally`, which now wraps the launch itself so the
     * removal is guaranteed on every exit path); any drift (e.g. a hard coroutine
     * kill that skips the `finally`) is corrected by
     * {@see reconcileInFlightSegments()}. Because the path carries the variant
     * prefix, accounting is naturally per (jobId, variant).
     *
     * SV-4.2-disconnect F1: each entry carries a unique `gen` ({@see $reservationSeq})
     * so the launcher's `finally` compare-and-clears (clears the reservation +
     * releases the registry ONLY while it still owns the current generation), and a
     * disconnect-kill invalidates the reservation via
     * {@see invalidateReservation()} so the next requester re-launches instead of
     * deduping onto the killed encode.
     *
     * @var array<string, array{at: int, gen: int}>
     */
    private array $segmentEncodesInFlight = [];

    /**
     * Monotonic per-worker counter minting a unique GENERATION token for each
     * segment-encode reservation (SV-4.2-disconnect F1). Stored in each
     * {@see $segmentEncodesInFlight} entry's `gen`, so a launcher can prove (via
     * compare-and-clear) that it still owns `$final` before its `finally` clears
     * the reservation and releases the registry. This stops a STALE launcher —
     * whose encode was reaped by a disconnect-kill and whose coroutine `finally`
     * only fires later, on its own poll-timeout — from clobbering a FRESHER
     * launcher's reservation and registry registration for the same segment path
     * (which would re-open the SV-4.1 double-encode race and cross-clobber the
     * registry). A bare launch-ms marker is NOT a safe token (ms resolution can
     * tie between two launchers); this counter cannot tie.
     */
    private int $reservationSeq = 0;

    /**
     * SV-4.2-disconnect (landmine guard): per-segment waiter ref-count, keyed by
     * final segment path. EVERY concurrent {@see produceSegment()} /
     * {@see produceAudioSegment()} call — the launcher that spawned the encode AND
     * every piggybacker that joined it — increments its `$final` on entry to the
     * poll wait and decrements in the `finally`, so the count reflects how many
     * clients are actively waiting on that exact segment right now. Consulted via
     * {@see hasOtherWaiter()} by {@see SegmentProcessRegistry::kill()} so a
     * cancel/disconnect kill skips (defers) an encode a SECOND client still wants,
     * rather than 404-ing that piggybacker.
     *
     * Bounded (Workerman resident memory): the map entry is removed the instant a
     * key's count returns to 0, and every increment is matched by a `finally`
     * decrement, so it can never leak.
     *
     * @var array<string, int>
     */
    private array $segmentWaiters = [];

    /**
     * Last global snapshot of EVERY worker's in-flight segment encodes, keyed by
     * absolute final segment path, refreshed by {@see reconcileInFlightSegments()}
     * at most once per {@see SEGMENT_INFLIGHT_RECONCILE_INTERVAL_MS}.
     *
     * Feeds the per-segment dedup ({@see segmentEncodeInFlight()}) only. Admission is not
     * decided from it: the global cap is the cross-worker slot ledger ({@see EncodeSlotLedger}),
     * which is one locked read per launch and so has no stale view of the other workers.
     *
     * @var array<string, true>
     */
    private array $globalInFlightSnapshot = [];

    /** @var int|null Monotonic ms of the last in-flight reconciliation glob, or null. */
    private ?int $lastInFlightReconcileMs = null;

    /**
     * Minimum spacing (ms) between in-flight reconciliation globs that refresh
     * {@see $globalInFlightSnapshot} (the DEDUP-only cross-worker view) and self-heal
     * {@see $segmentEncodesInFlight}. It does not govern admission, which is the slot
     * ledger ({@see admitSegmentLaunch()}).
     */
    private const SEGMENT_INFLIGHT_RECONCILE_INTERVAL_MS = 1000;

    /**
     * The per-worker registry of detached segment-encode process groups. The stall
     * and wall-clock watchdog ({@see SegmentProcessRegistry::sweep()}) runs on it, so
     * an encode whose poll gave up still has an owner that can reap it. Wired from the
     * container (TranscodeServicesProvider) via {@see setSegmentProcessRegistry()}.
     */
    private ?SegmentProcessRegistry $segmentRegistry = null;

    /** Workerman timer id of this worker's encode watchdog; null until armed (retried while unarmed). */
    private ?int $watchdogTimerId = null;

    /**
     * Test seam for the watchdog's timer add (see {@see setWatchdogTimerAdd()}). Untyped because
     * `callable` cannot be a property type. Null means Workerman's `Timer::add`.
     *
     * @var (callable(int, callable): (int|false))|null
     */
    private $watchdogTimerAdd = null;

    /** Monotonic ms of the last request-driven watchdog sweep (throttled). */
    private ?int $lastWatchdogSweepMs = null;

    /** Period (s) of the per-worker watchdog timer. */
    private const ENCODE_WATCHDOG_TICK_SECONDS = 5;

    /** Minimum spacing (ms) between request-driven watchdog sweeps. */
    private const ENCODE_WATCHDOG_REQUEST_SWEEP_MS = 1000;

    /**
     * Monotonic-nanosecond clock seam. Null means `hrtime(true)`. Tests inject a fake clock
     * through {@see setMonotonicNsSource()}. Used by the shared in-flight scan snapshot, the
     * early-exit grace and the segment-cache sweep throttle.
     *
     * @var (callable(): int)|null
     */
    private $monotonicNsSource = null;

    /**
     * The shared, time-bounded snapshot of the in-flight temps in the segment tree. It feeds the
     * dedup reconcile and the reaper/prune paths only. It does NOT decide admission: that is the
     * slot ledger ({@see EncodeSlotLedger}). Shape: `base` = untagged on-demand temp paths,
     * `prewarm` = `.part-p` temp paths, both post-purge. Null until the first scan.
     *
     * @var array{base: list<string>, prewarm: list<string>}|null
     */
    private ?array $inFlightScan = null;

    /** Monotonic ns at which {@see $inFlightScan} was taken, or null. */
    private ?int $inFlightScanNs = null;

    /**
     * Cross-worker admission ledger for on-demand and prewarm segment encodes. Built on first
     * use from the segment root and the encode wall bound, or injected by a test through
     * {@see setEncodeSlotLedger()}.
     */
    private ?EncodeSlotLedger $slotLedger = null;

    /**
     * Ledger tokens this worker admitted whose launch has not been released yet, keyed by final
     * path, then by token. The value is `at` (wall-clock admission time) and `pid` (the launched
     * process, 0 until settled). A token is released when its own launch is finished, when it ages
     * past the ledger lifetime, or when it is reaped (then it moves to {@see $reapedHeld}). The map
     * exists only to find a token from its final path. It never decides admission.
     *
     * @var array<string, array<string, array{at: int, pid: int}>>
     */
    private array $ledgerHeld = [];

    /**
     * Ledger tokens of REAPED launches, keyed by final path, then by reap id. One entry per
     * invalidation ({@see moveHeldToReaped()}), so each reap settles on its own. `settled` is null
     * while the reap is pending, true once the registry confirmed it gone (its tokens are then
     * released), and false once the registry settled it unconfirmed (its tokens keep their slots
     * until their lines age out, and no later confirmed settle of the key can release them).
     * See {@see onSegmentKeySettled()}.
     *
     * @var array<string, array<int, array{settled: ?bool, tokens: array<string, array{at: int, pid: int}>}>>
     */
    private array $reapedHeld = [];

    /** Monotonic id of the next reap recorded in {@see $reapedHeld}. */
    private int $reapSeq = 0;

    /**
     * Failed ledger releases awaiting a retry on the next reconcile tick, keyed by token, with the
     * number of attempts so far. A release is retried at most RELEASE_MAX_ATTEMPTS times.
     *
     * @var array<string, int>
     */
    private array $releasePending = [];

    /** Attempts before a failed ledger release is logged and dropped. The age expiry then reclaims it. */
    private const RELEASE_MAX_ATTEMPTS = 3;

    /** Minimum spacing (ns) between shared in-flight scans. */
    private const SEGMENT_INFLIGHT_SCAN_INTERVAL_NS = 1_000_000_000;

    /**
     * Grace (ns) from launch before the wait loop may stop polling for a segment whose encode
     * is no longer alive. Keeps a just-spawned encode (no temp or tracked pid yet) from being
     * abandoned early.
     */
    private const SEGMENT_ABANDON_GRACE_NS = 2_000_000_000;

    /**
     * Test seam for the per-launch wait loop's liveness check: (final path) => bool. Null
     * means the registry's read-only {@see SegmentProcessRegistry::keyAlive()} for a key this
     * worker launched, or "alive" for any other key and when no registry is wired.
     *
     * @var (callable(string): bool)|null
     */
    private $encodeLivenessProbe = null;

    /** Test seam for the per-launch thread budget: the configured ceiling, or null = config. */
    private ?int $encodeThreadCeilingOverride = null;

    /**
     * Test seam for the CPU count the thread budget divides. Null means
     * {@see EnvConfig::availableCpuCount()}.
     *
     * @var (callable(): int)|null
     */
    private $cpuCountProbe = null;

    /** Minimum spacing (ns) between detached segment-cache sweeps, per worker. */
    private const SEGMENT_CACHE_SWEEP_INTERVAL_NS = 10_000_000_000;

    /** Monotonic ns of the last detached segment-cache sweep launch, or null. */
    private ?int $lastCacheSweepNs = null;

    /**
     * Test seam for the detached sweep launch: receives the argv list (script path first) and
     * returns true when the process was started. Null means the real `nice`/`exec` launch.
     *
     * @var (callable(list<string>): bool)|null
     */
    private $sweepLauncher = null;

    /**
     * Absolute path of `nice` for the detached sweep, resolved once per worker on first use
     * (a PATH walk with is_executable, no fork). Null when no candidate is executable.
     */
    private ?string $niceBinary = null;

    /** True once {@see $niceBinary} has been resolved (or set by a test seam). */
    private bool $niceResolved = false;

    /** Test seam: the sweep script path. Null means the shipped scripts/sweep-segment-cache.php. */
    private ?string $sweepScript = null;

    /**
     * Test seam: replaces the shell exec of the detached launch. Receives the full command line
     * and returns [exit status, output lines]. Null means the real exec().
     *
     * @var (callable(string): array{0: int, 1: list<string>})|null
     */
    private $execSeam = null;

    /** Name of the per-cache-dir lock file the detached sweep flocks (non-blocking). */
    public const SEGMENT_SWEEP_LOCK_FILE = '.sweep.lock';

    /**
     * Seconds added to the wall-clock cap when deciding whether a temp is still a live
     * encode to join ({@see joinWindowSeconds()}). It covers the sweep cadence (a 5 s
     * timer and a 1 s request throttle), the SIGTERM→SIGKILL grace and the wrapper's
     * own `-k` grace.
     */
    private const SEGMENT_JOIN_SLACK_SECONDS = 30;

    /**
     * Slots kept free for interactive (reader-driven) encodes. A prewarm launch is
     * refused once the in-flight count would leave fewer than this many slots, so
     * prewarm yields to a seek before the seek is refused. See {@see prewarmFirstSegments()}.
     */
    private const INTERACTIVE_HEADROOM_SLOTS = 2;

    /**
     * Grace (ms) before a tracked encode with neither a live `.part-*` temp nor a
     * finished segment on disk is treated as dead and dropped from
     * {@see $segmentEncodesInFlight}. Covers the brief launch→temp-file-appears
     * latency so a just-launched encode is never mistaken for a dead one.
     */
    private const SEGMENT_INFLIGHT_STALE_GRACE_MS = 5000;

    /**
     * Glob (relative to a job directory) matching exactly the atomic-write temps
     * of in-flight segment encodes. Feeds the shared scan snapshot
     * ({@see inFlightSnapshot()}, reaper and prune only; admission is the slot ledger)
     * and the cross-worker dedup snapshot
     * ({@see reconcileInFlightSegments()}).
     *
     * ⚠ S56 replaced the previous `seg-*.ts.part-*` with this. Two reasons, and
     * both are correctness rather than tidiness:
     *
     *  1. `.ts` was hardcoded, so on the CMAF branch (`seg-…m4s.part-<hex>`) the
     *     cap would have counted ZERO encodes in flight — the
     *     `SEGMENT_MAX_INFLIGHT_GLOBAL` backpressure that fixed the seek cascade
     *     would have been silently inert for every flagged job.
     *  2. The trailing `*` had to become the EXACT eight characters
     *     `bin2hex(random_bytes(4))` produces, because the CMAF encode writes
     *     `<tmp>.i`, `<tmp>.s0` and `<tmp>.m3u8` beside the temp; `seg-*.part-*`
     *     would have matched all four and inflated the count fourfold. `????????`
     *     matches the eight-hex temp and nothing else, since a glob pattern must
     *     match the whole basename.
     *
     * For an MPEG-TS temp the two patterns select an identical set — every temp
     * is `{final}.part-{8 hex}` — which is what
     * `TranscodeManagerSegmentFormatTest::testInFlightGlobSelectsTheSameMpegtsTempsAsThePreS56Pattern()`
     * pins.
     */
    private const INFLIGHT_TEMP_GLOB = 'seg-*.part-????????';

    /**
     * Glob matching ONLY the atomic-write temps of prewarm-INITIATED (C6 head
     * start) segment encodes — playback-lag wave A′. `FfmpegRunner::
     * startSegmentEncode()` tags those temps `{final}.part-p{8 hex}`: the leading
     * `p` is NOT a hex digit, so this family and {@see INFLIGHT_TEMP_GLOB} are
     * DISJOINT (a random 8-hex suffix can never collide with the tag), and the
     * TOTAL cap counts BOTH globs summed — prewarm encodes remain full weight
     * against the ceiling while their own share is separately countable
     * (the prewarm rules of {@see admitSegmentLaunch()}), which is what lets prewarm be
     * budgeted to half the box without the count lying about the whole. The exact
     * `-p????????` length anchor keeps the CMAF `<tmp>.i`/`.s0`/`.m3u8` siblings
     * out for the same reason S56 anchored the base pattern.
     */
    private const INFLIGHT_PREWARM_TEMP_GLOB = 'seg-*.part-p????????';

    /**
     * Fix A′′′ (2026-11-06) — slack ADDED to the detached-encode wrapper timeout
     * before a `.part-*` / `.part-p*` atomic-write temp is declared DEAD and
     * purged from every in-flight accounting site
     * ({@see purgeDeadInFlightTemps()}).
     *
     * The bound must be provable, and only the wrapper proves death: a
     * detached segment encode runs under
     * `timeout -k 10 -s TERM <ffmpeg.transcode_timeout>`
     * ({@see FfmpegRunner::getTranscodeTimeout()}, single source), so once a
     * temp is older than timeout + this margin, NO process can legitimately
     * own it any more — TERM fired (with its 10 s KILL grace) and the reap
     * slack is accounted. What this cures: an orphan — a group TERM (client-
     * abort disconnect kill, launcher teardown) that skipped the chain's
     * `rm`/`; rm -f` publish tail while its registry entry was already gone —
     * used to occupy a global-cap slot, a prewarm-budget slot, and the dedup
     * snapshot for the LIFETIME of the job directory (LRU sweep is idle-based,
     * an active title never ages out). Enough orphans meant 503 theater for
     * every seek on the box. What this must NOT be: anything derived from
     * `segmentMaxWaitMs` — a merely SLOW encode (the SV-4.2 finding-#2 law:
     * slow-but-wanted finishes, it is not cancelled) writes an MPEG-TS temp by
     * fd for the whole encode; unlinking it early kills a publish the player
     * is still waiting on. Hence the wrapper, never the reader patience.
     */
    private const INFLIGHT_TEMP_DEATH_MARGIN_SECONDS = 300;

    /**
     * Columns {@see getJobRow()} selects — the exact set its callers read. Narrowed
     * from `SELECT *` so the per-segment hot path never fetches the wide row under the
     * serialized DB mutex on a cache miss.
     *
     * S-server-http-18 (phlix-server-http-036): `media_item_id` joins the list so the
     * parental over-cap re-check ({@see getJobMediaItemId()}) rides the same
     * {@see jobRowEntry()} LRU instead of issuing its own uncached SELECT. The column
     * never changes after job creation, so it cannot go stale through the epoch guard —
     * status-write invalidations stay conservative (they only cost a refetch).
     */
    private const JOB_ROW_COLUMNS =
        'id, status, input_path, hls_dir, duration_seconds, segment_seconds, '
        . 'segment_params, subtitle_tracks, variants, media_item_id';

    /**
     * Profile resolution caps used to decide downscaling for HLS jobs.
     *
     * Mirrors {@see \Phlix\Media\Streaming\QualitySelector}'s max_resolution per
     * profile so a job can be encoded for a device class without coupling to the
     * full selector. Unknown profiles fall back to 'web'.
     *
     * @var array<string, array{0: int, 1: int}>
     */
    private const PROFILE_MAX_RESOLUTION = [
        'generic' => [3840, 2160],
        'mobile-low' => [854, 480],
        'mobile-high' => [1280, 720],
        'web' => [1920, 1080],
        'tv-4k' => [3840, 2160],
    ];

    /**
     * Format-version component of the job reuse key
     * (`sha1(media|profile|JOB_KEY_VERSION)`, see {@see ensureHlsJob()}).
     *
     * Bump this whenever the persisted job artefacts change shape incompatibly so
     * every job created before the change stops matching {@see findReusableJob()}
     * and simply ages out via the cache sweep. `v3` = multi-audio HLS: shared
     * AUDIO GROUP-ID master, audio-relative track indexes, real audio-only /
     * video-only segments, and the always-present `original` variant — a pre-v3
     * job's master playlist and variants JSON are all incompatible with the new
     * segment producers.
     *
     * `v4` = 8-bit browser-safe forcing on the hwaccel path's SOFTWARE-encoder
     * fallback (FfmpegRunner::buildHwaccelSegmentCommand). Jobs created before the
     * fix may hold CACHED 10-bit H.264 ("High 10") segments transcoded from 10-bit
     * HEVC sources, which no browser can decode; bumping the version forces those
     * jobs to be re-created so every segment is regenerated as genuine 8-bit
     * `avc1.640029` (High) that matches the master playlist's advertised codec.
     *
     * `v5` = browser-safe STEREO forcing on every re-encoded audio stream
     * (FfmpegRunner::browserSafeAudioChannels). Jobs created before the fix may
     * hold CACHED AAC with `channel_configuration=0` (from a 5.1(side) AC-3
     * source, which the native `aac` encoder writes as a PCE); hls.js cannot
     * parse that config, so the audio MSE SourceBuffer never builds and the
     * whole player load errors on otherwise-valid 8-bit H.264 video. Bumping the
     * version forces those jobs to regenerate as stereo (`channel_configuration=2`).
     *
     * v7 (ABR ladder de-collapse): {@see \Phlix\Media\Streaming\AbrLadder} now
     * prunes source-bitrate-cap-collapsed rungs to a strictly-decreasing
     * BANDWIDTH gradient and folds a re-encoded "Original" that duplicates the
     * top rung — so a low-bitrate source no longer emits several
     * identical-BANDWIDTH variants. The ladder OUTPUT (persisted `variants`
     * JSON + master playlist) changes, so pre-v7 jobs must regenerate.
     *
     * `v8` = the all-intra encode fix (`-force_key_frames expr:eq(n,0)` instead of
     * `expr:gte(t,0)`, which was true for EVERY frame), true per-track Matroska
     * `BPS` bitrate reads, and a codec-equivalence-compensated source clamp. Jobs
     * created before it hold CACHED all-intra segments encoded under the rung's VBV
     * ceiling — heavy vertical smearing at 1080p — and a ladder built from a
     * mis-read (whole-mux) source bitrate; both must regenerate.
     *
     * `v9` (S49) = "Original" is ALWAYS emitted. The v7 fold that dropped a
     * re-encoded "Original" duplicating the top rung is gone
     * ({@see \Phlix\Media\Streaming\LadderResult::streamVariants()}), so every job
     * now writes a real `media_voriginal.m3u8`; the duplicate-BANDWIDTH protection
     * moved to the master's SV-4.6 switchable filter ({@see switchableVariants()}),
     * which withholds that duplicate from the ADVERTISED LEVELS only. The master's
     * level set itself is unchanged from v8 — a pre-v9 job's DIRECTORY is simply
     * missing the Original media playlist, and its persisted ladder was written
     * under the old rules, so it must not be reused.
     *
     * `v10` (S60) = **fMP4 is the default container**
     * ({@see EncodeSettings::DEFAULT_SEGMENT_FORMAT}). This bump is not
     * cosmetic and it is not optional: {@see EncodeSettings::fingerprint()}
     * returns `''` whenever every setting sits at its shipped default, and the
     * container is folded in as a suffix that is empty AT the default — so the
     * instant the default moved to `fmp4`, `fingerprint()` began returning the
     * old MPEG-TS value (`''`) for the NEW default. Without this bump
     * {@see findReusableJob()} would hand every pre-existing `.ts` job straight
     * back for an fMP4 request, and the server would serve `.ts` bytes against
     * `.m4s` playlists. `sha1(…|v9…)` and `sha1(…|v10…)` cannot collide, which
     * is what closes it.
     *
     * ⚠ **Operational cost, stated plainly:** on the deploy that carries this,
     * EVERY install's segment cache is orphaned. The first playback of every
     * item re-encodes from scratch (CPU burst, first-play latency) and the v9
     * directories linger until {@see sweepSegmentCache()} reclaims them — after
     * {@see $cacheMaxAgeSeconds} idle (3 h by default) or under the LRU byte
     * budget. That sweep globs `{$segmentDir}/*` and is therefore
     * version-agnostic: it reaps a v9 directory exactly as it reaps a v10 one.
     * Peak disk is both generations at once.
     *
     * ⚠ **Reverting the flip must revert THIS constant too, and the reason is
     * the opposite of "a second re-encode".** Revert
     * {@see EncodeSettings::DEFAULT_SEGMENT_FORMAT} and the
     * `config/transcoding.php` literal to `mpegts` but leave this at `v10`, and
     * {@see EncodeSettings::fingerprint()} returns `''` again — the same `''` the
     * fMP4 default produces — so the key is byte-identical to the one the
     * existing fMP4 jobs were inserted under. {@see findReusableJob()} keys on
     * nothing else, so it hands those fMP4 jobs back and the install keeps
     * serving `.m4s` while its config says `mpegts`: no orphaning, no re-encode,
     * a rollback that looks deployed and is not. All three constants move
     * together (this one back to `v9`) or the revert is a no-op on every item
     * that has already been played. The supported rollback needs no code change
     * at all — `PUT transcoding.segment_format = mpegts` moves the fingerprint
     * and therefore the key. Both claims are measured in
     * `tests/Unit/Media/Transcoding/TranscodeManagerRollbackKeyTest.php`; see
     * also the S60 note in {@see EncodeSettings::fingerprint()}.
     */
    private const JOB_KEY_VERSION = 'v10';

    /**
     * S58 — the VOD DASH manifest published in a job directory.
     *
     * The name `DashController::getManifest()` already advertises
     * (`/dash/{job}/manifest.mpd`) and the one `TranscodeFileServer` already
     * types as `application/dash+xml`.
     */
    public const MPD_FILENAME = 'manifest.mpd';

    /**
     * Byte capacity of the `transcode_jobs.subtitle_tracks` TEXT column — the
     * ceiling the persisted track-list JSON is fitted under at job creation
     * (S-server-stream-12; see fitSubtitleTracksIntoColumn()).
     */
    private const SUBTITLE_TRACKS_JSON_MAX_BYTES = 65535;

    /**
     * Fallback segment length (seconds) used when a caller supplies a
     * non-positive one.
     *
     * ONE constant, because the HLS playlist timeline and the DASH
     * `SegmentTemplate@duration` must agree exactly: a client derives the
     * segment COUNT from `ceil(duration / segmentLength)` in both protocols, so
     * two builders disagreeing about the fallback would hand DASH and HLS
     * clients different timelines over identical files.
     */
    private const FALLBACK_SEGMENT_SECONDS = 6;

    /**
     * The codecs a LEGACY single-variant job (`variants IS NULL`, pre-A5) is
     * assumed to carry: H.264 High@4.1 — the segment encode target — plus AAC-LC.
     *
     * One constant so the legacy master playlist's `CODECS=` and the legacy MPD
     * Representation's `@codecs` name the same thing; a multi-variant job takes
     * its codecs from the persisted {@see Rendition} instead.
     *
     * @since S58
     */
    private const LEGACY_CODECS = 'avc1.640029,mp4a.40.2';

    /**
     * Nominal bandwidth advertised for a legacy single-variant job whose row
     * carries no `variant_bandwidth`. Shared by the master playlist and the MPD
     * for the same reason as {@see LEGACY_CODECS}.
     *
     * @since S58
     */
    private const LEGACY_BANDWIDTH = 3000000;

    /**
     * Fallback for the INERT job-count knob (see the constructor's
     * `$maxConcurrentTranscodes`). Mirrors `config/ffmpeg.php`'s
     * `max_concurrent_transcodes` default, which is kept so the shipped
     * value and the class fallback agree.
     */
    public const DEFAULT_MAX_CONCURRENT_TRANSCODES = 4;

    // Job status constants — SH-022 schema-truth (measured at the 126-era tip; the
    // live DB writers are the getJobReadiness() marker sync, the on-demand job INSERT
    // (seeds 'completed' directly) and reapStaleRunningJobs(); full disposition table
    // in docs/data-model.md "Dead schema facts"):
    //  - STATUS_PENDING: dead AND unrepresentable — 'pending' is NOT a member of the
    //    001 `ENUM('queued','running','completed','failed','cancelled')`, and nothing
    //    in src/ or tests/ references this constant. Kept for external API stability
    //    only; do not build against it.
    //  - STATUS_RUNNING: read-side only today (cache normalisation defaults); no
    //    writer since the on-demand cutover — the reaper's `AND status = 'running'`
    //    exists precisely to retire such legacy corpses.
    //  - STATUS_CANCELLED: enum member with NO writer today (no cancel endpoint or
    //    flow produces it). The read-side carve-out in getJobReadiness() and the
    //    SH-021 predecessor guards are deliberately pre-armed for a future cancel
    //    flow so a 'cancelled' row is never silently resurrected or overwritten.
    //  - 'queued' (enum DEFAULT) is likewise never written by current code.
    public const STATUS_PENDING = 'pending';
    public const STATUS_RUNNING = 'running';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED = 'failed';
    public const STATUS_CANCELLED = 'cancelled';

    /**
     * Creates a new TranscodeManager instance.
     *
     * @param Connection $db Database connection
     * @param FfmpegRunner $ffmpeg FFmpeg execution engine
     * @param string $segmentDir Directory for HLS segments
     * @param LoggerInterface|null $logger Optional PSR logger
     * @param int $segmentSeconds Target HLS segment duration in seconds (default 6)
     * @param array<string, float>|null $loudnormParams SV-3.3(1A) loudness-normalization
     *                                  target params (`['I'=>float,'LRA'?=>float,'TP'?=>float]`)
     *                                  from `config/ffmpeg.php`'s `loudness` block, or null when
     *                                  disabled/unconfigured. Stored only — INERT until sub-step 1B
     *                                  consumes it at the encode param-assembly sites.
     * @param int|null $maxConcurrentTranscodes INERT, retained for compatibility. Resolved
     *                                  by TranscodeServicesProvider from
     *                                  `ffmpeg.max_concurrent_transcodes` and stored, but no
     *                                  admission path enforces it: the on-demand job row is
     *                                  never 'running', so a job-count gate cannot count live
     *                                  encodes. The effective ceiling is
     *                                  `server.hls.max_concurrent_segments`
     *                                  ({@see $maxConcurrentSegments}). Null → the default.
     * @param int|null $prewarmSegments C6 head-start window: top-rung segments the
     *                                  creation path pre-generates in the background
     *                                  (see {@see self::PREWARM_SEGMENT_COUNT}). Null →
     *                                  the shipped default; 0 → disabled (pure read-time
     *                                  producer, the pre-C6 behavior).
     *
     * @example
     * ```php
     * $manager = new TranscodeManager($db, $ffmpeg, '/var/segments');
     * ```
     */
    public function __construct(
        Connection $db,
        FfmpegRunner $ffmpeg,
        string $segmentDir,
        ?LoggerInterface $logger = null,
        int $segmentSeconds = 6,
        ?SubtitleExtractor $subtitleExtractor = null,
        ?string $phpBinary = null,
        ?string $cleanVttScript = null,
        ?int $maxConcurrentSegments = null,
        ?int $cacheMaxBytes = null,
        ?int $cacheMaxAgeSeconds = null,
        ?int $segmentMaxWaitMs = null,
        ?int $minDiskSpaceBytes = null,
        ?array $loudnormParams = null,
        ?int $maxConcurrentTranscodes = null,
        ?EncodeSettings $encodeSettings = null,
        ?int $prewarmSegments = null
    ) {
        // NULL degrades to the shipped literals, so direct-construction call
        // sites (tests, CLI) behave exactly as before. PHP-DI skips optional
        // ctor params during autowiring, so TranscodeServicesProvider names
        // this explicitly — without that every `transcoding.*` encode key
        // would be inert (read-path class (g)).
        $this->encodeSettings = $encodeSettings ?? new EncodeSettings();
        $this->db = $db;
        $this->ffmpeg = $ffmpeg;
        $this->segmentDir = $segmentDir;
        // S58: the MPD writer resolves its own output path from the job dir it
        // is handed, so DashStreamer's own segmentDir/baseUrl are unused by
        // writeVodMpd(); they are passed for the sake of the class's other
        // (dead, S59-owned) helpers.
        $this->dashStreamer = new DashStreamer($segmentDir, '');
        $this->maxConcurrentTranscodes = ($maxConcurrentTranscodes !== null && $maxConcurrentTranscodes > 0)
            ? $maxConcurrentTranscodes
            : self::DEFAULT_MAX_CONCURRENT_TRANSCODES;
        $this->logger = $logger ?? new NullLogger();
        $this->segmentSeconds = $segmentSeconds > 0 ? $segmentSeconds : 6;
        $this->maxConcurrentSegments = ($maxConcurrentSegments !== null && $maxConcurrentSegments > 0)
            ? $maxConcurrentSegments
            : self::SEGMENT_MAX_INFLIGHT_GLOBAL;
        $this->cacheMaxBytes = ($cacheMaxBytes !== null && $cacheMaxBytes > 0)
            ? $cacheMaxBytes
            : self::SEGMENT_CACHE_MAX_BYTES;
        $this->cacheMaxAgeSeconds = ($cacheMaxAgeSeconds !== null && $cacheMaxAgeSeconds > 0)
            ? $cacheMaxAgeSeconds
            : self::SEGMENT_CACHE_MAX_AGE;
        // Primarily a test seam so the segment poll ceiling can be shortened.
        $this->segmentMaxWaitMs = ($segmentMaxWaitMs !== null && $segmentMaxWaitMs > 0)
            ? $segmentMaxWaitMs
            : self::SEGMENT_MAX_WAIT_MS;
        $this->minDiskSpaceBytes = ($minDiskSpaceBytes !== null && $minDiskSpaceBytes > 0)
            ? $minDiskSpaceBytes
            : self::SEGMENT_CACHE_MIN_FREE_BYTES;
        // C6: null → shipped default; anything at/below zero (incl. negative,
        // clamped) disables the head start and leaves the read-time producer
        // exactly as it was.
        $this->prewarmSegments = max(0, $prewarmSegments ?? self::PREWARM_SEGMENT_COUNT);
        // SV-3.3(1A): stored verbatim (the provider is the sole normaliser). Kept
        // INERT — no encode path reads it yet; sub-step 1B will.
        $this->loudnormParams = $loudnormParams;
        $this->subtitleExtractor = $subtitleExtractor ?? new SubtitleExtractor();
        // PHP_BINARY is the absolute path to the running interpreter, used by the
        // detached job to invoke the VTT-cleaner CLI.
        $this->phpBinary = $phpBinary ?? PHP_BINARY;
        $this->cleanVttScript = $cleanVttScript ?? (dirname(__DIR__, 3) . '/scripts/clean-vtt.php');
    }

    /**
     * SV-3.3(1A): returns the configured loudness-normalization target params, or
     * null when loudnorm is disabled/unconfigured.
     *
     * Sub-step 1B will call this to seed `$params['loudnorm']` at the encode
     * param-assembly sites; it returns null in every production config today
     * (`config/ffmpeg.php`'s `loudness.enabled` defaults false), so consuming it is
     * behavior-inert until that step lands.
     *
     * @return array<string, float>|null
     */
    public function getLoudnormParams(): ?array
    {
        return $this->loudnormParams;
    }

    /**
     * Ensures an HLS transcode job exists for a media item + device profile.
     *
     * This is the entry point the playback layer calls when a file can't be
     * direct-played. It is idempotent: a still-valid job for the same
     * (media item, profile) is reused rather than spawning a duplicate FFmpeg.
     * Otherwise it probes the source, decides per-stream copy-vs-encode, creates
     * the job directory under the shared segment dir, records the row and launches
     * a DETACHED ffmpeg CMAF encode (one pass → both DASH `.mpd` and HLS `.m3u8`
     * from shared `.m4s` segments), so the event loop never blocks.
     *
     * @param string $mediaItemId Media item to transcode.
     * @param string $profileName Device profile name (e.g. 'web', 'mobile-high').
     * @param array<string, mixed> $options Optional settings:
     *                                        - 'client_capabilities' (ClientCapabilities): SV-3.3
     *                                          Client decoder capabilities. When provided and the source
     *                                          audio codec is not supported by the client, the audio
     *                                          will be transcoded to AAC instead of copied.
     *                                        - 'subtitle_burn_in_index' (?int) / 'force_subtitle_burn_in'
     *                                          (bool, default false): SV-1.6. When `subtitle_burn_in_index`
     *                                          is set, every produced segment for this job burns in the
     *                                          text-subtitle track at that (per-type, `sub-{index}.vtt`)
     *                                          ordinal — the SAME index {@see SubtitleExtractor::detectTextTracks()}
     *                                          assigns. Resolved lazily per segment against the sidecar's
     *                                          on-disk presence (extraction runs detached in the background,
     *                                          so a very-early segment request degrades to "no burn-in yet"
     *                                          rather than failing). This shape matches
     *                                          {@see \Phlix\Media\Streaming\StreamManager::getSubtitleBurnInConfig()}'s
     *                                          return keys 1:1, so a caller with a live StreamManager-tracked
     *                                          stream can spread that config straight into `$options`.
     *
     * @return array{
     *     job_id: string, status: string, master_url: string, hls_url: string, dash_url: string|null, reused: bool,
     *     subtitles: list<array{index: int, language: string, label: string, default: bool, url: string}>
     * }
     *     `dash_url` (S59, restoring what S11 removed) is the job's `manifest.mpd`
     *     URL, or **null** when the job published no manifest. ⚠ S60 inverted which
     *     is the common case: `fmp4` is the shipped default and every fMP4 job
     *     publishes a manifest, so an untouched install now returns a URL here where
     *     it used to return null. Null is left for an `mpegts` job (the rollback) and
     *     for every job created before the flip. See {@see dashManifestUrl()}.
     *
     * @throws \InvalidArgumentException If the media item is not found.
     * @throws \RuntimeException If concurrency is exhausted, probing fails, or the
     *                          encode could not be launched.
     *
     * @since 0.23.0
     */
    public function ensureHlsJob(string $mediaItemId, string $profileName = 'web', array $options = []): array
    {
        // The encode-settings fingerprint MUST be part of the key. A job
        // persists the params it was built with (`segment_params`) and
        // findReusableJob() hands that job back for every later request with
        // the same key — so without this, changing `transcoding.preset` would
        // silently keep serving the old encode for anything already watched,
        // i.e. exactly the content an admin would test the change against.
        //
        // fingerprint() is '' while every value is at its shipped default, so
        // this hash is byte-identical to the pre-settings one on an install
        // that has never changed a knob: deploying it does NOT invalidate the
        // transcode cache. The key only diverges once a setting actually
        // changes, which is precisely when the cached segments are stale.
        $keyHash = sha1(
            $mediaItemId . '|' . $profileName . '|' . self::JOB_KEY_VERSION
            . $this->encodeSettings->fingerprint()
        );

        // Self-heal first: drop any dead 'running' ghosts so a fresh play request
        // is not refused by the previous worker's leftovers (see reapStaleRunningJobs).
        $this->reapStaleRunningJobs();

        $existing = $this->findReusableJob($keyHash);
        if ($existing !== null) {
            return [
                'job_id' => $existing,
                'status' => $this->statusOf($existing),
                'master_url' => "/hls/{$existing}/master.m3u8",
                'hls_url' => "/hls/{$existing}/master.m3u8",
                'dash_url' => $this->dashManifestUrl($existing),
                'reused' => true,
                'subtitles' => $this->subtitleTracksFor($existing),
            ];
        }

        // No job-count admission gate here. The on-demand model creates a job as a
        // playlist row (status 'completed') and spends CPU only when a segment is
        // requested, so a job is not a unit of encode work. The real encode bound is
        // the in-flight SEGMENT cap (`server.hls.max_concurrent_segments`, default 8),
        // enforced in produceSegment()/ensureSegmentInternal() with a 503 + Retry-After.
        // See {@see $maxConcurrentTranscodes} for why the job-count knob is inert.

        $item = $this->getMediaItem($mediaItemId);
        if (!$item) {
            throw new \InvalidArgumentException('Media item not found');
        }
        $itemPath = is_string($item['path'] ?? null) ? (string) $item['path'] : '';
        if ($itemPath === '') {
            throw new \RuntimeException('Media item has no source path');
        }

        // S6: reuse A1's persisted source metadata when it is fresh (real dimensions
        // + a stored duration), so play-start no longer HARD-depends on a live probe.
        // The probe below is still issued — it is now coroutine-friendly / non-blocking
        // (see FfmpegRunner::probe()), so it never stalls the worker — because embedded
        // TEXT-subtitle detection needs the live stream list, which A1 does not persist.
        // But when persisted metadata is fresh, the source duration comes straight from
        // the scan (no probe dependency, no redundant persist write), the ABR ladder is
        // built from the persisted profile (see sourceProfileForItem()), and a probe
        // FAILURE is tolerated (we degrade to no embedded-subtitle sidecars) rather than
        // refusing playback for an item we already know how to describe.
        $metadataFresh = $this->sourceMetadataFresh($item);

        $probe = $this->ffmpeg->probe($itemPath);
        if ($probe === null && !$metadataFresh) {
            throw new \RuntimeException('Failed to probe media file');
        }
        // Downstream extractors treat an empty probe as "no streams / no subtitles";
        // this only occurs on the tolerated fresh-metadata + probe-failure path.
        $probe ??= [];

        // On-demand seek-aware VOD. The media playlist is published COMPLETE up front
        // (the full title duration, every segment, EXT-X-ENDLIST) and each MPEG-TS
        // segment is transcoded ONLY when the player fetches it (see ensureSegment()).
        // The player therefore reports the true total length immediately and can seek
        // anywhere — including far past what has been produced — instead of the old
        // single linear CMAF encode's live, ever-growing playlist (which made the
        // duration keep climbing and seeking snap back to the buffered region).
        if ($metadataFresh) {
            // Source length is authoritative from the scan; skip the probe-derived
            // value and the idempotent persist write entirely.
            $duration = $this->persistedDurationSeconds($item);
        } else {
            // Record the precise source duration so the UI shows a correct length.
            $this->persistProbedDuration($mediaItemId, $item, $probe);
            $duration = $this->probedDurationSeconds($probe);
        }
        if ($duration <= 0.0) {
            throw new \RuntimeException('Could not determine media duration for HLS playlist');
        }

        // Legacy single-variant params are still persisted in `segment_params` for
        // BC (older readers + the reuse filter). A5 additionally builds the true
        // multi-variant ABR ladder below and persists it in `variants`.
        $rawClientCapabilities = $options['client_capabilities'] ?? null;
        $clientCapabilities = $rawClientCapabilities instanceof \Phlix\Media\Streaming\ClientCapabilities ?
            $rawClientCapabilities : null;
        // SV-1.6: job-level subtitle burn-in toggle (see docblock above).
        $rawSubtitleBurnInIndex = $options['subtitle_burn_in_index'] ?? null;
        $subtitleBurnInIndex = is_int($rawSubtitleBurnInIndex) && $rawSubtitleBurnInIndex >= 0
            ? $rawSubtitleBurnInIndex
            : null;
        $forceSubtitleBurnIn = ($options['force_subtitle_burn_in'] ?? false) === true;
        // SV-1.1(a): source the HDR tone-map decision from the persisted
        // media_streams color columns (migration 073) for scanned items, so the
        // decision (and the resolved tone_map_filter) contributes ZERO probes.
        // Null for pre-073 / un-rescanned rows → computeHlsParams() falls back to
        // extractColorMetadata($probe). This does NOT remove the probe() at :420
        // above — that is still required for embedded subtitle/audio detection, so
        // the observable probe count per job stays at exactly 1.
        $persistedColorMeta = $this->persistedVideoColorMetadata($mediaItemId);
        $segParams = $this->computeSegmentParams(
            $probe,
            $profileName,
            $clientCapabilities,
            $subtitleBurnInIndex,
            $forceSubtitleBurnIn,
            $persistedColorMeta
        );
        $segSeconds = $this->segmentSeconds;

        // A5: resolve the ABR ladder. Prefer A1's persisted source metadata blob
        // (metadata_json['source']) when it carries real dimensions; otherwise derive
        // a SourceProfile from the live probe we already have in hand.
        $sourceProfile = $this->sourceProfileForItem($item, $probe);
        $ladder = (new AbrLadder())->build($sourceProfile, $profileName);
        $streamVariants = $ladder->streamVariants();
        $topVariant = $streamVariants[0] ?? null;
        if ($topVariant === null) {
            // AbrLadder always emits at least one rung; defensive only.
            throw new \RuntimeException('ABR ladder produced no variants');
        }
        // P3B-S3: extract ALL audio streams from the probe for multi-audio HLS.
        // Descriptors carry BOTH the audio-relative `index` (drives `-map 0:a:N`
        // and the media_a{N}.m3u8 filenames) and the global ffprobe `stream_index`.
        // Persisted alongside the ladder (variants JSON `audio_tracks` key) so the
        // per-segment producers know the job carries a shared audio group.
        $audioStreams = $this->allStreamsOfType($probe, 'audio');
        $audioTracks = count($audioStreams) > 1 ? $this->buildAudioTrackDescriptors($audioStreams) : null;

        $ladderArray = $ladder->toArray();
        // AUDIO-DECLARATION law (2026-11-06): persist the source's audio-stream
        // COUNT so the playlist writers can tell a muxed single-audio job (rung
        // segments genuinely carry AAC — CODECS must keep claiming `mp4a.40.2`)
        // from a silent source (`-map 0:a:0?` mapped NOTHING — CODECS must stop
        // claiming it). The `audio_tracks` group mechanism above stays `> 1`-
        // gated BY LAW: persisting a one-element group would flip every rung
        // `-an` ({@see audioTracksOf()}'s non-null rule) while no `media_a`
        // rendition exists to carry the sound — guaranteed silence. The count
        // is inert to every existing reader ({@see audioTracksOf()} reads
        // `audio_tracks`, {@see getJobVariants()} reads `renditions`/
        // `original`); rows written before this law lack the key entirely and
        // keep their pre-law bytes (absent = unknown, never "zero").
        $ladderArray['audio_stream_count'] = count($audioStreams);
        if ($audioTracks !== null) {
            $ladderArray['audio_tracks'] = $audioTracks;
        }
        $variantsJson = json_encode($ladderArray);
        if ($variantsJson === false) {
            throw new \RuntimeException('Failed to encode ABR ladder');
        }

        $jobId = $this->generateUuid();
        $hlsDir = "{$this->segmentDir}/{$jobId}";
        if (!mkdir($hlsDir, 0755, true) && !is_dir($hlsDir)) {
            throw new \RuntimeException("Failed to create HLS directory: {$hlsDir}");
        }

        // The single-variant descriptor columns (variant_width/height/bandwidth) are
        // kept for BC with anything still reading them directly, populated from the
        // TOP (highest, first) master variant.
        $width = $topVariant->width;
        $height = $topVariant->height;
        $bandwidth = $topVariant->bandwidth();
        $playlistPath = "{$hlsDir}/master.m3u8";

        // Publish the complete VOD master (every variant) + one media playlist per
        // variant now — no encode is needed to know the timeline, so this is
        // instantaneous. Segments themselves are produced on demand per variant.
        // $audioTracks was built above (before the ladder JSON was persisted).
        $this->writeVodPlaylists(
            $hlsDir,
            $duration,
            $segSeconds,
            $width,
            $height,
            $bandwidth,
            $streamVariants,
            $audioTracks,
            // S57: the container from the params THIS job is being created with —
            // the same array that is about to be persisted as `segment_params` and
            // read back per segment by segmentFormatOf(). Reading
            // EncodeSettings::segmentFormat() again here would open a window in
            // which an admin flipping the setting between computeSegmentParams()
            // and this line wrote playlists for a container the job will never
            // produce.
            self::segmentFormatOf($segParams),
            // AUDIO-DECLARATION law: the same truth just persisted, from the
            // same in-hand probe — creation bytes and regen bytes of a silent
            // job must agree by construction, not by re-derivation.
            count($audioStreams)
        );

        // Detect embedded TEXT subtitle tracks (ASS/SRT/mov_text — bitmap PGS/VobSub
        // are skipped). Detection is a cheap parse of the in-memory probe; extraction
        // runs in a detached job below (video no longer needs a background encode).
        //
        // S6 SCOPE NOTE — do not delete the probe call above on the strength of the
        // fresh-metadata skip. The probe above is retained specifically to feed THIS
        // call: A1 persists only the video + primary-audio summary in
        // `metadata_json['source']`/`media_streams` (see sourceMetadataFresh() /
        // persistedSourceMetadata()), never subtitle stream descriptors. So even on
        // the "fresh metadata" fast path (duration + ABR ladder skip the probe
        // entirely), `$probe` is still needed here — `detectTextTracks()` has no
        // other source for the stream list. If a future change persists subtitle
        // descriptors at scan time (the follow-up flagged in S6's changelog entry),
        // THAT is the point at which this call could be removed/short-circuited —
        // removing it first, without that persistence, would silently drop embedded
        // subtitles for every backfilled item that hits the fresh-metadata path.
        // S-server-stream-12: bound the fan-out BEFORE any command is built. The
        // extractor caps the DETECTED list at its constructor ceiling; the fit
        // pass below is the backstop that makes the persisted `subtitle_tracks`
        // JSON provably fit the 64 KiB TEXT column regardless of what detection
        // returned (long ffprobe title tags can inflate even a capped list past
        // it). Both shrink from the TAIL, so every retained entry keeps its
        // 0:s:N index — the 1:1 burn-in law at applySubtitleBurnIn() holds
        // unchanged — and a dropped tail track simply never gets a sidecar, which
        // the reader's disk-presence fail-soft already degrades silently. The
        // extract commands are built from the FINAL fitted list, so what runs on
        // disk always matches exactly what was persisted.
        $tracks = $this->fitSubtitleTracksIntoColumn(
            $this->subtitleExtractor->detectTextTracks($probe)
        );
        $extractCmds = [];
        foreach ($tracks as $track) {
            $extractCmds[] = $this->subtitleExtractor->buildExtractCommand(
                $this->ffmpeg->getFfmpegPath(),
                $this->phpBinary,
                $this->cleanVttScript,
                $itemPath,
                $hlsDir,
                $track['index']
            );
        }
        $tracksJson = $tracks === [] ? null : json_encode($tracks);
        $segParamsJson = json_encode($segParams);
        // $variantsJson was built above from the resolved ABR ladder.

        // Status is 'completed': the job's deliverable — the full VOD playlist — is
        // ready the instant it's written, and segments are produced lazily on request.
        // Marking it completed (not 'running') keeps the stale-job reaper — which only
        // reaps 'running' rows — from tearing the job down while someone is watching.
        $this->db->query(
            "INSERT INTO transcode_jobs
                (id, media_item_id, input_path, output_path, hls_dir, status, progress, profile, key_hash,
                 variant_width, variant_height, variant_bandwidth, subtitle_tracks,
                 duration_seconds, segment_seconds, segment_params, variants, started_at, completed_at)
             VALUES (?, ?, ?, ?, ?, 'completed', 100, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())",
            [$jobId, $mediaItemId, $itemPath, $playlistPath, $hlsDir, $profileName, $keyHash,
                $width, $height, $bandwidth, $tracksJson,
                (int) round($duration), $segSeconds, $segParamsJson, $variantsJson]
        );

        // Extract subtitles in the background (best-effort). A harmless `true` primary
        // writes the `.complete` marker and the extract commands run after it; because
        // `true` always succeeds, a failing extract can never write `.failed` (which
        // would wrongly mark the whole job failed) — each extract is internally `|| true`.
        if ($extractCmds !== []) {
            $this->ffmpeg->startDetached('true', $hlsDir, $extractCmds);
        }

        // C6 (playback-lag): background head start — commit is done, the
        // playlists exist, so begin encoding the top rung's first window NOW
        // instead of making the first reader build it inline (FIELD: 3.0–6.6 s
        // per 6 s segment on a cache-cold boot). Best-effort by construction:
        // every failure mode inside stops the window and leaves creation
        // untouched (see {@see prewarmFirstSegments()}).
        $prewarmed = $this->prewarmFirstSegments($jobId);

        $this->logger->info('On-demand HLS job created', [
            'job_id' => $jobId,
            'media_item_id' => $mediaItemId,
            'profile' => $profileName,
            'duration' => (int) round($duration),
            'segment_seconds' => $segSeconds,
            'video_codec' => $segParams['video_codec'] ?? null,
            'audio_codec' => $segParams['audio_codec'] ?? null,
            'subtitle_tracks' => count($tracks),
            'prewarmed_segments' => $prewarmed,
            // Surfaced so an operator can see the configured job ceiling is not enforced.
            'configured_job_ceiling_inert' => $this->maxConcurrentTranscodes,
        ]);

        return [
            'job_id' => $jobId,
            'status' => self::STATUS_COMPLETED,
            'master_url' => "/hls/{$jobId}/master.m3u8",
            'hls_url' => "/hls/{$jobId}/master.m3u8",
            // writeVodPlaylists() has already run against $hlsDir, so the
            // manifest either exists now or was never going to (mpegts job).
            'dash_url' => $this->dashManifestUrlIn($jobId, $hlsDir),
            'reused' => false,
            'subtitles' => $this->subtitleTrackUrls($jobId, $tracks),
        ];
    }

    /**
     * Interval (ms) between polls while waiting for an on-demand segment to encode.
     * Uses a coroutine-yielding sleep (SWOOLE_HOOK_SLEEP is in the curated hook set),
     * so a waiting request does not block the worker.
     */
    private const SEGMENT_POLL_INTERVAL_MS = 100;

    /**
     * Max time (ms) to wait for a single on-demand segment before giving up (404).
     * A 6 s segment encodes in ~1–3 s at `veryfast` when the box is idle, but a
     * heavy source (e.g. HEVC → H.264) under load can take longer, so the ceiling
     * is generous. Pair it with a matching client fragment first-byte timeout —
     * the server sends nothing until the whole segment is encoded, so first-byte
     * latency equals encode time.
     */
    private const SEGMENT_MAX_WAIT_MS = 30000;

    /**
     * C6 (playback-lag): how many top-rung segments a freshly created job
     * pre-generates in the background before anyone asks for them.
     *
     * FIELD-hub-phlix measured the cold-cache cost of the read-time-only
     * producer: 6 s segments building 3.0–6.6 s INLINE inside the reader's own
     * request, right after every deploy/restart wipes the temp-dir cache. A
     * job's first window is the ONLY part of the timeline whose timing the
     * server controls — the client will request segments 0..N within a second
     * of the playlist landing — so the creation path kicks the SAME producer
     * (same reservation/cap/dedup machinery, `waitForEncode=false`) for this
     * many fragments now instead of paying for them at read time. The init
     * segment rides along: the fMP4 publish chain writes `init-v{id}.m4s`
     * before the first fragment (S56 invariant), so pre-generating segment 0
     * pre-generates the init too.
     *
     * 3 ≈ 18 s of content — enough for a player to start and buffer while the
     * rest of the timeline's demand becomes genuinely client-shaped (seek
     * targets are unpredictable; the first window is not). Overridable via
     * `config['hls']['prewarm_segments']` / env `PHLIX_SEGMENT_PREWARM_SEGMENTS`;
     * 0 disables the head start (read-time producer unchanged).
     *
     * Wave A′ (playback-lag): the window is additionally BUDGETED — prewarm
     * encodes may occupy at most floor(maxConcurrentSegments / 2) of the
     * global in-flight slots (see {@see prewarmInFlightBudget()}), so on
     * prod's cap=4 box a 3-segment window launches at most 2 while the
     * reader is arriving and the third rides the read-time producer. FIELD
     * measured the ungoverned window's cost: creation stacked its full 3
     * against the ceiling ahead of the first request and seg0 stalled 7.9 s
     * INLINE for the very viewer whose head start it was.
     */
    private const PREWARM_SEGMENT_COUNT = 3;

    /**
     * Head-start window for a TRANSCODE target rung (not stream-copy), in segments.
     * A transcode segment is a full CPU encode; warming only the first keeps the
     * start-latency win and drops the other encodes that would otherwise run at
     * job creation for a rung the player may never start on. See
     * {@see prewarmFirstSegments()}.
     */
    private const PREWARM_TRANSCODE_SEGMENT_COUNT = 1;

    /**
     * Default ceiling on simultaneous on-demand segment encodes across ALL jobs.
     *
     * Each segment is a full decode+encode; letting an unbounded number run at
     * once (many viewers, or one viewer's timed-out retries each re-launching an
     * encode) saturates the CPU so every encode slows past the client's fragment
     * timeout, and the failures cascade into the "can't play" overlay. Requests
     * over this ceiling fast-fail with {@see SegmentBusyException} (→ HTTP 503 +
     * Retry-After) so the CPU stays free for the encodes already in flight.
     * Overridable via `config['hls']['max_concurrent_segments']`.
     */
    private const SEGMENT_MAX_INFLIGHT_GLOBAL = 8;

    /**
     * Default size budget (bytes) for the on-demand segment cache. On-demand
     * segments accumulate in a (often RAM-backed / tmpfs) directory with no natural
     * lifecycle; without a ceiling they grow until the filesystem fills and every
     * encode then fails with ENOSPC. When the cache exceeds this, the least-recently
     * used job directories are evicted. Overridable via `config['hls']['cache_max_bytes']`.
     */
    private const SEGMENT_CACHE_MAX_BYTES = 8 * 1024 * 1024 * 1024; // 8 GiB

    /**
     * Default age (seconds) after which an idle segment-job directory is reclaimed
     * regardless of the size budget — a session nobody has touched for this long is
     * almost certainly abandoned. Overridable via `config['hls']['cache_max_age']`.
     */
    private const SEGMENT_CACHE_MAX_AGE = 10800; // 3 hours

    /**
     * A job directory touched within this window (seconds) is considered actively
     * watched and is never evicted by the size-budget sweep, so a live session is
     * not pulled out from under a viewer.
     */
    private const SEGMENT_CACHE_ACTIVE_WINDOW = 1800; // 30 minutes

    /**
     * Minimum free bytes required on the segment cache filesystem before an
     * on-demand encode is attempted. When disk_free_space() falls below this
     * threshold, {@see SegmentCacheFullException} is thrown proactively rather
     * than letting FFmpeg hit ENOSPC and cascade into silent 404s at the player.
     * Overridable via constructor.
     */
    private const SEGMENT_CACHE_MIN_FREE_BYTES = 500 * 1024 * 1024; // 500 MiB

    /**
     * Ensures the Nth MPEG-TS segment of an on-demand HLS job exists on disk,
     * transcoding it if necessary, and returns its absolute path (or null).
     *
     * This is the seek-anywhere core: because the VOD playlist advertises every
     * segment up front, the player may fetch ANY segment — including one far past
     * whatever has been produced so far. A cache hit returns immediately; otherwise
     * a short `-ss` fast-seek encode of exactly this segment's window is launched
     * (detached, written atomically) and the request polls — with a coroutine-
     * yielding sleep — until the file appears or the wait ceiling is hit.
     *
     * A5 made this variant-aware. A job whose `variants` column is populated (created
     * on or after A5) resolves the requested `$variant` (a Rendition id such as
     * `1080p` / `original`) against the persisted ABR ladder and encodes that rung's
     * `seg-v{variant}-NNNNN.ts`. A legacy job (`variants IS NULL`, created before A5)
     * ignores `$variant`, reads the single `segment_params` column, and writes the
     * unprefixed `seg-NNNNN.ts` exactly as before.
     *
     * P3B-S3 adds `$audioId` for audio-only segment production: when `$audioId`
     * is set (e.g. `a0`) and `$variant` is null, produces `seg-a0-NNNNN.ts` —
     * an audio-only segment for multi-language HLS playback.
     *
     * @param string      $jobId   Transcode job id.
     * @param string|null $variant Rendition id for a multi-variant job (e.g. `720p`,
     *                             `original`); `null` for the legacy single-variant path.
     * @param int         $index   Zero-based segment index.
     * @param string|null $audioId Audio group id (e.g. `a0`) for audio-only segments (P3B-S3).
     *
     * @return string|null Absolute path to the ready segment, or null when the job
     *                     is not on-demand, the variant is unknown/not advertised, the
     *                     index is out of range, or the encode did not finish within
     *                     {@see self::SEGMENT_MAX_WAIT_MS}.
     *
     * @throws SegmentBusyException When the global segment-encode ceiling is reached
     *                     and this segment is not already encoding — a transient,
     *                     retryable state the caller surfaces as HTTP 503.
     * @throws SegmentCacheFullException When the segment cache filesystem is low on
     *                     disk space (SV-1.9). The caller should sweep and retry.
     * @throws \InvalidArgumentException When the job's persisted `segment_params`
     *                     row holds a value outside the ffmpeg argv allowlist — the
     *                     synchronous command build inside this call (via
     *                     {@see \Phlix\Media\Transcoding\FfmpegRunner::argvParam()})
     *                     refuses it (INV-A P3, playback-lag cure C2). Transient
     *                     for the player: the HLS/DASH serve arms answer the same
     *                     retryable 503 envelope as the two arms above.
     */
    public function ensureSegment(string $jobId, ?string $variant, int $index, ?string $audioId = null): ?string
    {
        return $this->ensureSegmentInternal($jobId, $variant, $index, $audioId, true);
    }

    /**
     * C6 (playback-lag): the request-facing `ensureSegment()` semantics with the
     * WAIT folded out. `waitForEncode=false` is the pre-generation mode used by
     * {@see prewarmFirstSegments()}: produce (or dedup) the segment and return
     * as soon as the encode is launched — the caller is a background head
     * start, not a client whose request is blocked on the bytes. The audio-
     * rendition branch has no launch-only mode (pre-gen never passes
     * `$audioId`; see the scope note at the {@see prewarmFirstSegments()} call
     * site in `ensureHlsJob()`).
     */
    private function ensureSegmentInternal(
        string $jobId,
        ?string $variant,
        int $index,
        ?string $audioId,
        bool $waitForEncode
    ): ?string {
        $entry = $this->jobRowEntry($jobId);
        if ($entry === null || $index < 0) {
            return null;
        }
        $row = $entry['row'];

        // P3B-S3: audio-only segment when $audioId is set and $variant is null.
        if ($audioId !== null && $variant === null) {
            return $this->produceAudioSegment($jobId, $row, $audioId, $index, $this->audioTracksOf($entry));
        }

        $variantsRaw = $row['variants'] ?? null;
        if (is_string($variantsRaw) && $variantsRaw !== '') {
            // Multi-variant (A5+) job: resolve the rung from the persisted ladder,
            // reusing the parse memoised in the cache entry.
            $decoded = $entry['variants'];
            if (!is_array($decoded)) {
                return null;
            }
            $rendition = $this->findRenditionArray($decoded, $variant);
            if ($rendition === null) {
                return null; // unknown / non-advertised variant → 404 (mirrors out-of-range)
            }
            $segParams = $this->segmentParamsForRendition($rendition);
            // P3B-S3: when the master carries a shared audio GROUP, video variant
            // segments are VIDEO-ONLY (-an) — sound plays from the audio renditions,
            // so muxing a track here would duplicate (and possibly desync) it.
            if ($this->audioTracksOf($entry) !== null) {
                $segParams['video_only'] = true;
            }
            // SV-1.1(b′): segmentParamsForRendition() likewise rebuilds params fresh
            // per-rendition and carries NEITHER the job-level require_hdr_tone_map nor
            // the resolved tone_map_filter STRING — so without this merge every ABR
            // rendition segment would re-derive the HDR decision per segment via
            // needsToneMapping()/getToneMappingProfile() (the per-segment re-derive
            // SV-1.1 kills). Merge the flag+filter (resolved ONCE at job creation by
            // computeSegmentParams()) back in from the row's persisted base
            // segment_params so every rendition uses the threaded string directly.
            $segParams = $this->applyToneMap($row, $segParams);
            // SV-1.6: segmentParamsForRendition() rebuilds params fresh per-rendition
            // from the ABR ladder and therefore does NOT carry the job-level
            // subtitle_burn_in_index/force_subtitle_burn_in persisted in the row's
            // base segment_params — resolve+merge it back in here so every rendition
            // of a multi-variant job honours the same job-wide burn-in toggle.
            $segParams = $this->applySubtitleBurnIn($row, $segParams);
            // SV-3.3(1B): segmentParamsForRendition() likewise rebuilds params fresh
            // per-rendition and carries NO loudnorm target — merge the configured one
            // back in (parallel to applyToneMap/applySubtitleBurnIn above) so every
            // ABR video segment's audio re-encode is loudness-normalized. Inert when
            // unconfigured; also inert on a video_only (-an) rung, where the audio-only
            // renditions carry the normalized sound instead.
            $segParams = $this->applyLoudnorm($segParams);
            // S56: segmentParamsForRendition() rebuilds params from the ABR ladder
            // and so carries NO job-level container either — merge the persisted
            // `segment_format` back in (see applySegmentFormat()).
            $segParams = $this->applySegmentFormat($row, $segParams);
            return $this->produceSegment($jobId, $row, $variant, $index, $segParams, $waitForEncode);
        }

        // Legacy single-variant job (variants IS NULL) — byte-identical to pre-A5:
        // ignore $variant, read segment_params, write unprefixed seg-NNNNN.ts.
        $segParamsRaw = $row['segment_params'] ?? null;
        if (!is_string($segParamsRaw) || $segParamsRaw === '') {
            return null; // not an on-demand job (e.g. a legacy CMAF job)
        }
        $decodedParams = json_decode($segParamsRaw, true);
        if (!is_array($decodedParams)) {
            return null;
        }
        // Normalise to string keys so the encode-param contract holds (JSON objects
        // always decode with string keys; this makes that explicit for the type).
        $segParams = [];
        foreach ($decodedParams as $paramKey => $paramValue) {
            $segParams[(string) $paramKey] = $paramValue;
        }
        // SV-1.6: resolve the job-level subtitle_burn_in_index (already present in
        // $segParams here, since it's the raw persisted segment_params) to a
        // concrete subtitle_burn_in path/format FfmpegRunner consumes.
        $segParams = $this->applySubtitleBurnIn($row, $segParams);

        return $this->produceSegment($jobId, $row, null, $index, $segParams, $waitForEncode);
    }

    /**
     * Merges the job-level HDR tone-map decision — `require_hdr_tone_map` plus the
     * resolved `tone_map_filter` STRING (SV-1.1(b)) — from the job row's persisted
     * base `segment_params` JSON into a per-rendition `$segParams` (SV-1.1(b′)).
     *
     * The multi-variant/ABR path rebuilds `$segParams` fresh per-rendition via
     * {@see segmentParamsForRendition()}, which carries NEITHER key. Without this
     * merge, every ABR rendition segment falls into the legacy per-segment
     * re-derive in {@see FfmpegRunner::buildSegmentCommand()} /
     * {@see FfmpegRunner::buildHwaccelSegmentCommand()} — i.e. a
     * {@see FfmpegRunner::needsToneMapping()} +
     * {@see FfmpegRunner::getToneMappingProfile()} call PER SEGMENT (the exact
     * re-derive SV-1.1 exists to eliminate). Threading the flag+filter — resolved
     * ONCE at job creation by {@see computeSegmentParams()} via the single source
     * of truth {@see FfmpegRunner::resolveToneMapFilterFromProbe()} and persisted
     * in the same base `segment_params` — lets the ABR builders use the threaded
     * string DIRECTLY, byte-identically to the legacy single-variant path, with
     * ZERO per-segment probe.
     *
     * The tone-map graph is codec/color-driven, not resolution-driven, so the one
     * resolved string is correct for every rung: every transcode rendition encodes
     * with libx264 — the same FINAL codec {@see computeSegmentParams()} resolved
     * the base filter with. A copy (`original`) rendition ignores it entirely
     * ({@see FfmpegRunner::buildSegmentCommand()} emits no `-vf` on the `-c:v copy`
     * path), so the merge is inert there. When the base `segment_params` carries
     * no flag/filter (a pre-SV-1.1(b′) persisted job / un-rescanned item), nothing
     * is merged and the builders keep their legacy per-segment fallback.
     *
     * @param array<string, mixed> $row       Job row (needs `segment_params`).
     * @param array<string, mixed> $segParams Per-rendition segment params to augment.
     *
     * @return array<string, mixed> `$segParams`, with the tone-map flag+filter added when present.
     *
     * @since SV-1.1(b′)
     */
    private function applyToneMap(array $row, array $segParams): array
    {
        $segParamsRaw = $row['segment_params'] ?? null;
        if (!is_string($segParamsRaw) || $segParamsRaw === '') {
            return $segParams;
        }
        $decoded = json_decode($segParamsRaw, true);
        if (!is_array($decoded)) {
            return $segParams;
        }
        if (($decoded['require_hdr_tone_map'] ?? false) !== true) {
            return $segParams;
        }

        $segParams['require_hdr_tone_map'] = true;
        $filter = $decoded['tone_map_filter'] ?? null;
        if (is_string($filter) && $filter !== '') {
            $segParams['tone_map_filter'] = $filter;
        }

        return $segParams;
    }

    /**
     * Resolves a job-level `subtitle_burn_in_index` (SV-1.6; see
     * {@see ensureHlsJob()}'s `$options` docblock) into the concrete
     * `subtitle_burn_in` param {@see FfmpegRunner::buildSegmentCommand()} /
     * {@see FfmpegRunner::buildHwaccelSegmentCommand()} consume.
     *
     * Always reads the index from the JOB ROW's persisted base
     * `segment_params` JSON (written once by {@see computeSegmentParams()} at
     * job-creation time for BOTH the legacy and multi-variant paths) rather
     * than from `$segParams`, because the multi-variant path's `$segParams`
     * is rebuilt fresh per-rendition by {@see segmentParamsForRendition()}
     * and never carries this job-level key.
     *
     * The index corresponds 1:1 with {@see SubtitleExtractor::detectTextTracks()}'s
     * per-type text-track ordinal, i.e. the same `sub-{index}.vtt` sidecar
     * {@see SubtitleExtractor::buildExtractCommand()} writes into the job's
     * `hls_dir`. Extraction runs detached in the background at job creation
     * (see {@see ensureHlsJob()}), so the sidecar may not exist yet for a very
     * early segment request — this degrades to "no burn-in for this segment"
     * rather than failing the encode, mirroring the class's existing
     * best-effort subtitle-extraction tolerance.
     *
     * @param array<string, mixed> $row       Job row (needs `hls_dir` + `segment_params`).
     * @param array<string, mixed> $segParams Segment params to augment.
     *
     * @return array<string, mixed> `$segParams`, with `subtitle_burn_in` added when resolvable.
     *
     * @since SV-1.6
     */
    private function applySubtitleBurnIn(array $row, array $segParams): array
    {
        $index = null;
        $segParamsRaw = $row['segment_params'] ?? null;
        if (is_string($segParamsRaw) && $segParamsRaw !== '') {
            $decoded = json_decode($segParamsRaw, true);
            if (is_array($decoded) && is_int($decoded['subtitle_burn_in_index'] ?? null)) {
                $index = $decoded['subtitle_burn_in_index'];
            }
        }
        if ($index === null || $index < 0) {
            return $segParams;
        }

        $dir = RowMap::str($row, 'hls_dir', '');
        if ($dir === '') {
            return $segParams;
        }

        $vttPath = $dir . '/sub-' . $index . '.vtt';
        if (!is_file($vttPath)) {
            // Not extracted (yet), or the requested index has no text track —
            // degrade silently rather than emitting a filter arg for a
            // nonexistent file.
            return $segParams;
        }

        $segParams['subtitle_burn_in'] = ['path' => $vttPath, 'format' => 'vtt'];

        return $segParams;
    }

    /**
     * Merges the configured loudness-normalization target (SV-3.3(1B)) into a
     * per-segment `$segParams` array so {@see FfmpegRunner::buildLoudnormFilter()}
     * — already wired into {@see FfmpegRunner::buildSegmentCommand()} and
     * {@see FfmpegRunner::buildAudioSegmentCommand()} — receives an
     * `-af "loudnorm=…"` target on the audio RE-ENCODE branch.
     *
     * Reads the ctor-threaded {@see self::$loudnormParams} (SV-3.3(1A): the
     * `config/ffmpeg.php` `loudness` block, validated+normalised once by
     * {@see \Phlix\Common\Container\Providers\TranscodeServicesProvider}). It is
     * null (loudness disabled/unconfigured — the shipped default) unless an
     * operator opts in, in which case NO key is added and every produced command
     * is byte-identical to pre-SV-3.3.
     *
     * Called at ALL THREE param-assembly sites — {@see computeSegmentParams()}
     * (the base assembler persisted to `segment_params`, read back by the legacy
     * single-variant {@see ensureSegment()} path), the ABR per-rendition video
     * branch in {@see ensureSegment()} (which rebuilds `$segParams` fresh via
     * {@see segmentParamsForRendition()} and so carries NO loudnorm target), and
     * the multi-audio audio-only path in {@see produceAudioSegment()} (a fresh
     * `$segParams` that never reads `segment_params`) — because injecting at only
     * one site would silently miss the others (the SV-3.3 landmine).
     *
     * The filter can only apply on a REAL audio encode — a `-c:a copy` stream
     * cannot be filtered — so it is inherently inert on copy/`original` audio and
     * on `-an` video-only (audio-group) segments; that is correct, the audio-only
     * renditions carry the normalized sound in a multi-audio job.
     *
     * @param array<string, mixed> $segParams Segment params to augment.
     *
     * @return array<string, mixed> `$segParams`, with `loudnorm` added when configured.
     *
     * @since SV-3.3(1B)
     */
    private function applyLoudnorm(array $segParams): array
    {
        if ($this->loudnormParams !== null) {
            $segParams['loudnorm'] = $this->loudnormParams;
        }

        return $segParams;
    }

    /**
     * Produce-or-serve one on-demand segment given already-resolved encode params.
     *
     * Shared tail of {@see ensureSegment()} for both the legacy single-variant and
     * the multi-variant path — the ONLY difference between the two is the resolved
     * `$segParams` and the `$variantId` that prefixes the segment filename; the
     * timeline (segment count / boundaries / duration) is identical across every
     * variant of a job. The dedup ({@see segmentEncodeInFlight()}), global cap
     * ({@see admitSegmentLaunch()} → {@see SegmentBusyException}), the
     * coroutine-yielding poll, and the LRU touch are unchanged from pre-A5.
     *
     * @param string               $jobId     Transcode job id.
     * @param array<string, mixed>  $row       The transcode_jobs row.
     * @param string|null           $variantId Rendition id (null = legacy unprefixed name).
     * @param int                   $index     Zero-based segment index.
     * @param array<string, mixed>  $segParams Encode params for FfmpegRunner::buildSegmentCommand().
     */
    private function produceSegment(
        string $jobId,
        array $row,
        ?string $variantId,
        int $index,
        array $segParams,
        bool $waitForEncode = true
    ): ?string {
        $segSeconds = RowMap::intFromNumeric($row, 'segment_seconds', $this->segmentSeconds);
        $segSeconds = $segSeconds > 0 ? $segSeconds : $this->segmentSeconds;
        $duration = RowMap::floatFromNumeric($row, 'duration_seconds', 0.0);
        if ($duration <= 0.0) {
            return null;
        }

        $total = (int) ceil($duration / $segSeconds);
        if ($index >= $total) {
            return null;
        }

        $dir = RowMap::nullableNonEmptyStr($row, 'hls_dir') ?? "{$this->segmentDir}/{$jobId}";
        // S56: the container is a property of the JOB (see segmentFormatOf()), so
        // it decides both the cache-hit filename below and, on the CMAF branch,
        // the per-variant init the encode publishes alongside the fragment.
        $format = self::segmentFormatOf($segParams);
        $final = $dir . '/' . self::segmentFileName($variantId, $index, null, $format);
        if ($format === EncodeSettings::FORMAT_FMP4) {
            $segParams['init_file'] = $dir . '/' . self::initSegmentFileName($variantId, null);
        }

        if (is_file($final)) {
            $this->touchJobDir($dir); // mark the session active for the LRU sweep
            return $final; // cache hit
        }

        $inputPath = RowMap::str($row, 'input_path', '');
        if ($inputPath === '' || !is_file($inputPath)) {
            return null;
        }

        $start = (float) ($index * $segSeconds);
        $segLen = min((float) $segSeconds, $duration - $start);
        if ($segLen <= 0.0) {
            return null;
        }

        // The job dir can be missing here even for a `completed` job: a restart
        // wipes a PrivateTmp /tmp, and the LRU sweep can evict an idle session.
        // Recreate it so an on-demand re-encode still lands somewhere (the DB row,
        // and thus the advertised playlist, still references this segment).
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        // Refresh the dedup snapshot from the shared segment tree at most once per reconcile
        // window (see reconcileInFlightSegments()). It feeds the dedup check only. Admission
        // is decided by the slot ledger, not by this snapshot.
        $this->reconcileInFlightSegments();

        // Order: the dedup reservation is placed before the ledger admission, with no yield
        // between the dedup check and the reservation, so a second request in this worker sees
        // this launch. A refused admission rolls the reservation back in the finally block
        // (compare-and-clear by generation). Admission itself is one locked ledger access, and
        // it does not glob the segment tree (see admitSegmentLaunch()).
        $reserved = false;
        $overCap = false;
        $myGen = 0;
        $slot = null; // ledger grant for this call's launch, if it admitted one
        if (!$this->segmentEncodeInFlight($final)) {
            // Record the launch in-worker BEFORE the yieldable glob. The add and the
            // dedup check above run with no coroutine yield between them, so this
            // worker's own view is atomic. A sibling worker's view is eventually-
            // consistent (bounded by reconcileInFlightSegments's 1s window), which is
            // acceptable: a missed dedup merely costs one redundant duplicate encode.
            // SV-4.2-disconnect F1: stamp a unique generation token so the finally
            // below can compare-and-clear (a stale launcher whose encode was reaped
            // by a disconnect-kill must not clobber a fresher launcher's reservation
            // for the same $final).
            $myGen = ++$this->reservationSeq;
            $this->segmentEncodesInFlight[$final] = ['at' => $this->monotonicMs(), 'gen' => $myGen];
            $reserved = true;

            // Global ceiling: bound total concurrent encodes so a burst of cold seeks
            // (many viewers, or one frantic scrub) can't saturate the CPU. Over the
            // ceiling we fast-fail (503 + Retry-After) rather than pile on. Admission is
            // the cross-worker slot ledger (EncodeSlotLedger): one locked read-modify-write
            // per launch, so the cap is hard across all HTTP workers. Prewarm launches go
            // through the same ledger with the prewarm rules (see admitSegmentLaunch()).
            $this->watchdogTick();
            $slot = $this->admitSegmentLaunch(!$waitForEncode);
            if ($slot === null) {
                // (8a) A sibling worker may already be encoding this exact segment. Check the
                // shared tree for this segment only. If it is being encoded, join it as a waiter
                // instead of refusing the seek. Only a segment nobody is encoding is refused, so
                // the cap stays a real bound.
                $overCap = !$this->liveEncodeExistsFor($final);
                // Roll back the reservation immediately — the finally below never
                // runs on this throw (it precedes the try), so the rollback must
                // happen here. Compare-and-clear on our own generation so it stays
                // correct even in the (guaranteed-safe here) event of concurrency.
                $this->clearReservationIfMine($final, $myGen);
                if ($overCap) {
                    if (!$waitForEncode) {
                        // A prewarm launch stands down silently. Its caller stops the head start.
                        return null;
                    }
                    throw new SegmentBusyException(
                        'Segment encode capacity reached (' . $this->maxConcurrentSegments . ' in flight)'
                    );
                }
                $reserved = false; // join the live encode below, as a dedup hit
            }
        }

        // C6 (playback-lag): LAUNCH-ONLY mode — the background head start.
        // Everything above (dedup snapshot, SV-4.1 reserve-before-glob, the SV
        // capacity ceiling) already ran, so a pre-gen launch cannot double-
        // build, and a saturated box answers with the SAME SegmentBusyException
        // the read path uses (the pre-gen loop catches it and stops; job
        // creation never fails on it). Wave A′ adds ONE prewarm-only rule below:
        // the head start's own floor(cap/2) budget, silent-skip on over-budget.
        // Unlike the inline branch below, this
        // mode:
        //  - takes NO waiter slot (nobody is waiting), so disconnect-kill
        //    ref-counting is untouched,
        //  - registers the encode with NO relay cancel group — the create
        //    request disconnecting must not kill the pre-generation that
        //    exists to outlive it; `timeout <n>` remains the stuck-encode
        //    backstop exactly as on the piggyback path,
        //  - LEAVES the reservation + registry entry in place: the documented
        //    reconcile self-heal (completed file → unset + releaseSegmentProcess)
        //    retires it, and the cache-hit branch above this block fires on the
        //    published file long before any lingering record matters.
        // If a sibling encode for this exact final is already in flight
        // (!$reserved), the head start simply gives up — the reader will meet
        // the same wait-fast piggyback it meets today.
        if (!$waitForEncode) {
            if (!$reserved) {
                return null;
            }
            // playback-lag wave A′: the head start may occupy AT MOST
            // floor(cap/2) of the global in-flight slots — and when it is over
            // its budget it SKIPS SILENTLY (this branch's null is the loop's
            // stop signal, :1688's family), never a SegmentBusyException, never
            // a failure: the worst case degrades to the pre-C6 world the reader
            // already handles (an inline build at read time). The reader's own
            // path below keeps the FULL ceiling untouched — prewarm yields the
            // back half of the box to demand. This is what ends the measured
            // 7.9 s seg0-inline stall: creation could previously stack its
            // whole window against the ceiling ahead of the first real request.
            // (8b) Prewarm yields to interactive demand BEFORE a seek is refused. The ledger's
            // prewarm rules (admitSegmentLaunch()) hold back the interactive headroom and the
            // prewarm budget. A refused prewarm launch already stood down above, so an admitted
            // one reaches this point with its slot granted.
            if ($slot === null) {
                return null;
            }
            try {
                $this->touchJobDir($dir);
                $this->ensureDiskSpace();
                $segParams = $this->withEncodeThreads($segParams, $slot['inFlight']);
                $pid = $this->ffmpeg->startSegmentEncode(
                    $inputPath,
                    $final,
                    $start,
                    $segLen,
                    $segParams,
                    $final,
                    null,
                    prewarm: true,
                );
                $this->settleLaunch($final, $slot['token'], $pid); // a failed launch (0) releases its slot
            } catch (\Throwable $e) {
                // The reservation and the slot must not leak when the launch itself fails —
                // mirrors the inline finally's compare-and-clear.
                $this->clearReservationIfMine($final, $myGen);
                $this->releaseSlot($slot['token']);
                throw $e;
            }
            return $final;
        }

        $launched = false;
        $slotToken = null; // this call's ledger token while its encode is still in flight
        $waitStartNs = $this->nowNs();
        try {
            // SV-4.2-disconnect (SS-1): count this client as an active waiter on
            // $final for BOTH the launcher and the piggyback branch, BEFORE any
            // launch/yield, so a concurrent cancel/disconnect kill can tell that a
            // SECOND client still wants this exact segment (the finally decrements).
            $this->incrementSegmentWaiter($final);
            if (!$reserved || $slot === null) {
                // segmentEncodeInFlight was true — an encode for this exact segment
                // is already running; piggyback on it rather than spawning a duplicate.
                // SV-4.2-disconnect F6 (ACCEPTED TRADEOFF): a piggybacker registers
                // NO registry PID and NO cancel group of its own, so its disconnect
                // is a no-op reap. If the launcher AND every piggybacker on a shared
                // encode all disconnect, neither disconnect reaps it. This is
                // intentional and NOT a bug: startSegmentEncode encodes a single
                // bounded segment (~segment_seconds), so it self-limits — it
                // completes and publishes within seconds while the abandoned
                // coroutines keep polling (they exit on is_file, and the launcher's
                // finally plain-releases the registry entry). The `timeout <n>`
                // wrapper remains the ONLY backstop for a genuinely STUCK (not merely
                // abandoned) shared encode. We deliberately do NOT build
                // reap-on-last-waiter machinery for this bounded case.
                $this->touchJobDir($dir);
            } else {
                // We hold the reservation and the ledger slot. Launch the encode.
                $launched = true;
                $this->touchJobDir($dir);
                try {
                    // SV-1.9: ENOSPC guard — check disk space before spawning FFmpeg.
                    // Throws SegmentCacheFullException if below threshold; the HLS
                    // controller catches it, sweeps the cache, and returns 503.
                    $this->ensureDiskSpace();
                    $segParams = $this->withEncodeThreads($segParams, $slot['inFlight']);
                    // SV-4.2: pass $final as the cancel key so the spawned ffmpeg PID
                    // is tracked, and the relay cancel group (the hub channel/request
                    // id, when this dispatch is servicing a relayed request) so an
                    // HTTP_CANCEL can kill the encode by channel id (X1).
                    $pid = $this->ffmpeg->startSegmentEncode(
                        $inputPath,
                        $final,
                        $start,
                        $segLen,
                        $segParams,
                        $final,
                        RequestContext::getRelayCancelGroup(),
                    );
                    $slotToken = $this->settleLaunch($final, $slot['token'], $pid) ? $slot['token'] : null;
                } catch (\Throwable $e) {
                    // A launch that fails before the encode runs releases its slot at once.
                    $this->releaseSlot($slot['token']);
                    throw $e;
                }
            }

            // Poll using non-blocking sleep when in Swoole coroutine context.
            // Falls back to usleep when not in coroutine (e.g., Swoole hooks disabled).
            $waited = 0;
            while (!is_file($final) && $waited < $this->segmentMaxWaitMs) {
                if ($this->encodeAbandoned($final, $waitStartNs)) {
                    break; // the encode died without output: stop polling, take the timeout path
                }
                if (class_exists(\Swoole\Coroutine::class) && \Swoole\Coroutine::getCid() > 0) {
                    \Swoole\Coroutine::sleep(self::SEGMENT_POLL_INTERVAL_MS / 1000.0);
                } else {
                    usleep(self::SEGMENT_POLL_INTERVAL_MS * 1000);
                }
                $waited += self::SEGMENT_POLL_INTERVAL_MS;
            }
        } finally {
            // SV-4.2-disconnect (SS-1): this client is no longer waiting on $final;
            // decrement unconditionally (the launcher AND a piggyback both
            // incremented) so the ref-count returns to 0 with no leak. Runs before
            // the launched-only registry release below; both execute synchronously
            // in this coroutine (no yield between), so no concurrent cancel can
            // observe an inconsistent waiter/registry state.
            $this->decrementSegmentWaiter($final);
            // Ledger slot (EncodeSlotLedger): free it when the encode published, or when it is
            // dead without output. A still-running encode after the poll gave up keeps its slot.
            // Its line is released when it is reaped, when it publishes, or when it ages out.
            // This check runs BEFORE releaseSegmentProcessAfterWaitTimeout(), which stops
            // tracking the key, and after that point a live key reads as "alive".
            // The decision uses THIS launch's own identity (its token and pid), not the key-wide view,
            // so a sibling launch's death or publish cannot free this token. See launchFinished().
            if ($slotToken !== null && $this->launchFinished($final, $slotToken)) {
                $this->releaseSlot($slotToken);
                $slotToken = null;
            }
            // Release this worker's fast-path record for the encode WE launched,
            // whether it completed, failed before/while launching, timed out, or the
            // poll threw. Always removing it here means a launched increment can
            // never leak (no permanent over-count that would wrongly 503 forever).
            // $launched only flips true AFTER the increment, so a throw from the cap
            // check (SegmentBusyException) or anything before it leaves $launched
            // false and this is a correct no-op — nothing was ever recorded to
            // release. A still-running or slow encode does NOT free its ledger slot here:
            // the slot stays held (see $ledgerHeld) until the encode publishes, is reaped,
            // or ages out of the ledger, so the cap keeps counting it. The reconcile self-heal remains only a safety
            // net for the dedup-only snapshot (the rare case this finally never runs,
            // e.g. a hard coroutine kill).
            if ($launched) {
                // SV-4.2-disconnect F1 (compare-and-clear): clear OUR reservation +
                // release the registry ONLY while we still own the current
                // generation for $final. If a disconnect-kill reaped this encode and
                // a FRESHER launcher then re-reserved $final, this (now stale)
                // finally must be a complete no-op — otherwise it would clobber the
                // fresh launcher's reservation AND drop its registry registration
                // (re-opening the SV-4.1 double-encode race + losing the fresh
                // launcher's cancel tracking). Our generation is superseded by one of
                // two paths, and BOTH already released OUR registry entry, so a no-op
                // here leaks nothing: (a) a disconnect-kill reaped this encode (dropped
                // our entry + cleaned our temp) and a fresher launcher then re-reserved
                // $final; or (b) reconcileInFlightSegments() cleared our completed/stale
                // reservation with NO kill and performed the matching registry release
                // itself (releaseSegmentProcess / releaseSegmentProcessAfterWaitTimeout).
                if (($this->segmentEncodesInFlight[$final]['gen'] ?? null) === $myGen) {
                    unset($this->segmentEncodesInFlight[$final]);
                    // SV-4.2 ([S-F23]): stop tracking the encode WE launched so the
                    // registry never leaks. This is a WAIT RELEASE, not a cancel — a
                    // single request's poll wait timing out is NOT abandonment, so we
                    // must NOT kill a still-running encode: a slow-but-wanted software
                    // 4K/HEVC transcode has to finish and publish for the retrying
                    // requester (the on-demand-seek design). `timeout <n>` is the
                    // backstop for a genuinely stuck encode; genuine abandonment
                    // (client cancel / disconnect) kills promptly via
                    // RelayConsumer::onHttpCancel. `is_file($final)` true means the
                    // encode already renamed + exited → plain release; false means the
                    // poll gave up → release-and-clean-temp-only-if-the-encode-is-dead
                    // (a live encode + its live `.part-*` are left untouched;
                    // finding #1/#2).
                    if (is_file($final)) {
                        $this->ffmpeg->releaseSegmentProcess($final);
                    } else {
                        $this->ffmpeg->releaseSegmentProcessAfterWaitTimeout($final);
                    }
                }
            }
        }

        return is_file($final) ? $final : null;
    }

    /**
     * C6 (playback-lag): the creation-time head start — pre-generate the top
     * rung's init segment + first window in the background.
     *
     * Kicks the SAME producer a reader would (`ensureSegmentInternal()` with
     * `waitForEncode=false`), so every existing law holds unchanged: the
     * SV-4.1 reserve-before-glob dedup means a pre-gen can never double-build
     * a segment some other worker is already encoding; the SV capacity ceiling
     * answers over-capacity with `SegmentBusyException`, which this loop treats
     * as STOP EARLY — job creation must never fail because the optional head
     * start could not be launched, and a busy box simply delivers the old
     * read-time behavior. `SegmentCacheFullException` (ENOSPC guard) and the
     * argv-allowlist `InvalidArgumentException` (C2) likewise stop the loop:
     * they are real signals the next READER will surface honestly via its own
     * 503 arms — the pre-gen must not sweep or rewrite anything on its way
     * past them (the controller arms own the cache sweep law).
     *
     * Scope (deliberate, minimal): the TOP rung only (`original` — the id
     * FIELD's traces show the client requesting first), video-bearing segments
     * only (an audio-group rendition's fragments are not the cold-start
     * blocker: the first read pays for what is requested, and hls.js starts
     * from the top variant), and the window length depends on the rung's cost:
     * `original` stream-copy → the full {@see $prewarmSegments} (a remux is
     * near-free); `original` transcode (or a legacy single-variant job) →
     * {@see self::PREWARM_TRANSCODE_SEGMENT_COUNT} (segment 0 only). Lower rungs
     * and the rest of the timeline stay purely demand-shaped.
     *
     * Failures here are INVISIBLE to the play request by design: the worst
     * case is exactly the pre-C6 world (cold inline build at read time).
     *
     * @return int number of encodes actually launched (0 in the disabled,
     *              reused-row, non-advertised, capped, capped-early or
     *              A′-budget-spent cases; the budget can stop the window below
     *              the knob without any of the exceptions firing)
     */
    private function prewarmFirstSegments(string $jobId): int
    {
        if ($this->prewarmSegments <= 0) {
            return 0;
        }

        $entry = $this->jobRowEntry($jobId);
        if ($entry === null) {
            return 0; // defensive: the row we just committed is not visible
        }
        $row = $entry['row'];

        // Resolve the pre-gen target rung exactly the way `ensureSegmentInternal`
        // will: multi-variant jobs take the ladder's `original` rung; legacy
        // single-variant rows (variants IS NULL) take the unprefixed null rung.
        $variantId = null;
        // Window length. A stream-copy rung is a `-c copy` remux (cheap), so it keeps the
        // full head start. A transcode rung (HEVC/AC3/etc. source, or any legacy
        // single-variant job, whose segments are always encoded) is a full libx264 encode
        // per segment, so it warms only the first segment: that is the one whose latency
        // the viewer feels (3.0–6.6 s cold inline), and later segments encode on demand
        // faster than real time once playback starts.
        $windowSegments = self::PREWARM_TRANSCODE_SEGMENT_COUNT;
        $variantsRaw = $row['variants'] ?? null;
        if (is_string($variantsRaw) && $variantsRaw !== '') {
            $decoded = $entry['variants'];
            if (!is_array($decoded)) {
                return 0;
            }
            $original = $decoded['original'] ?? null;
            if (!is_array($original) || !is_string($original['id'] ?? null)) {
                return 0; // not a ladder shape we recognise — hands off
            }
            $variantId = $original['id'];
            if (($original['is_copy'] ?? false) === true) {
                $windowSegments = $this->prewarmSegments;
            }
        }
        $windowSegments = min($windowSegments, $this->prewarmSegments);

        $launched = 0;
        try {
            for ($i = 0; $i < $windowSegments; $i++) {
                if ($this->ensureSegmentInternal($jobId, $variantId, $i, null, false) === null) {
                    break; // out of range / sibling holds it / cap / A′ budget — stop
                }
                $launched++;
            }
        } catch (SegmentBusyException | SegmentCacheFullException | \InvalidArgumentException $e) {
            $this->logger->info('HLS prewarm window stopped early', [
                'job_id' => $jobId,
                'segments_launched' => $launched,
                'reason' => $e->getMessage(),
            ]);
            return $launched;
        } catch (\Throwable $e) {
            // Creation must survive ANY pre-gen defect: the play request is
            // already served by the committed row + playlists.
            $this->logger->info('HLS prewarm window aborted', [
                'job_id' => $jobId,
                'segments_launched' => $launched,
                'reason' => $e->getMessage(),
            ]);
            return $launched;
        }

        return $launched;
    }

    /**
     * The persisted audio-track descriptors of a job's cache entry, or null when
     * the job carries no shared audio group (single-audio or pre-multi-audio job).
     *
     * @param array{row: array<string, mixed>, variants: array<mixed>|null} $entry
     *
     * @return non-empty-list<array<string, mixed>>|null
     */
    private function audioTracksOf(array $entry): ?array
    {
        $decoded = $entry['variants'];
        if (!is_array($decoded)) {
            return null;
        }
        $tracks = $decoded['audio_tracks'] ?? null;
        if (!is_array($tracks) || $tracks === []) {
            return null;
        }
        $out = [];
        foreach ($tracks as $track) {
            if (!is_array($track)) {
                return null; // malformed persisted descriptors → treat as no group
            }
            $normalized = [];
            foreach ($track as $key => $value) {
                $normalized[(string) $key] = $value;
            }
            $out[] = $normalized;
        }
        return $out;
    }

    /**
     * Produce or serve one on-demand audio-only segment for multi-audio HLS (P3B-S3).
     *
     * Mirrors the tail of {@see produceSegment()} but for audio-only segments:
     * the filename is `seg-a{N}-NNNNN.ts` where N is the AUDIO-RELATIVE stream
     * index (0 = first audio stream — the same N ffmpeg's `-map 0:a:N` selects),
     * and the encode is a genuine `-vn` audio-only AAC transcode
     * ({@see FfmpegRunner::buildAudioSegmentCommand()}), never a video encode.
     *
     * @param string                                 $jobId       Transcode job id.
     * @param array<string, mixed>                    $row         The transcode_jobs row.
     * @param string                                 $audioId     Audio rendition id (e.g. `a0`).
     * @param int                                    $index       Zero-based segment index.
     * @param list<array<string, mixed>>|null         $audioTracks Persisted audio-track
     *                                    descriptors, or null when the job has no audio group
     *                                    (in which case no audio-only segment is advertised → null/404).
     *
     * @return string|null Absolute path to the ready segment, or null on failure.
     */
    private function produceAudioSegment(
        string $jobId,
        array $row,
        string $audioId,
        int $index,
        ?array $audioTracks
    ): ?string {
        // Only a job that actually advertises a shared audio group serves audio-only
        // segments, and only for an advertised audio-relative track index.
        $suffix = substr($audioId, 1);
        if (
            $audioTracks === null
            || !str_starts_with($audioId, 'a')
            || $suffix === ''
            || !ctype_digit($suffix)
        ) {
            return null;
        }
        $audioStreamIndex = (int) $suffix;
        if ($audioStreamIndex >= count($audioTracks)) {
            return null;
        }

        $segSeconds = RowMap::intFromNumeric($row, 'segment_seconds', $this->segmentSeconds);
        $segSeconds = $segSeconds > 0 ? $segSeconds : $this->segmentSeconds;
        $duration = RowMap::floatFromNumeric($row, 'duration_seconds', 0.0);
        if ($duration <= 0.0) {
            return null;
        }

        $total = (int) ceil($duration / $segSeconds);
        if ($index >= $total) {
            return null;
        }

        $dir = RowMap::nullableNonEmptyStr($row, 'hls_dir') ?? "{$this->segmentDir}/{$jobId}";
        $inputPath = RowMap::str($row, 'input_path', '');
        if ($inputPath === '' || !is_file($inputPath)) {
            return null;
        }
        // Recreate an evicted/wiped job dir (mirrors produceSegment()) so an
        // audio segment re-encode still lands somewhere after a restart/sweep.
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $format = self::segmentFormatOf($this->applySegmentFormat($row, []));
        $final = "{$dir}/" . self::segmentFileName(null, $index, $audioId, $format);
        $start = (float) $index * $segSeconds;
        $segLen = min((float) $segSeconds, $duration - $start);
        if ($segLen <= 0.0) {
            return null;
        }

        // P3B-S3: audio-only encode params. `audio_only` routes FfmpegRunner to the
        // dedicated -vn command; `audio_stream_index` is the AUDIO-RELATIVE index N
        // (already parsed from 'a{N}' above) that `-map 0:a:{N}` expects.
        $segParams = [
            'audio_only' => true,
            'audio_codec' => 'aac',
            'audio_bitrate' => $this->encodeSettings->audioBitrate(),
            'audio_stream_index' => $audioStreamIndex,
        ];
        // S56: this array is built fresh and never reads segment_params, so the
        // job's container has to be merged back in here too — otherwise a flagged
        // job would write `.m4s` video segments and `.ts` audio segments.
        $segParams = $this->applySegmentFormat($row, $segParams);
        if (self::segmentFormatOf($segParams) === EncodeSettings::FORMAT_FMP4) {
            $segParams['init_file'] = "{$dir}/" . self::initSegmentFileName(null, $audioId);
        }
        // SV-3.3(1B): in a multi-audio job the video segments are `-an`, so loudness
        // normalization can ONLY happen on this audio-only path — this $segParams is
        // built fresh here and never reads segment_params, so the target must be
        // merged in directly. buildAudioSegmentCommand always re-encodes to AAC, so
        // the filter always applies when configured. Inert (null) by default.
        $segParams = $this->applyLoudnorm($segParams);

        // Refresh the dedup snapshot (same as produceSegment).
        $this->reconcileInFlightSegments();

        // SV-4.1: Reserve the slot BEFORE the yieldable glob to close the double-encode
        // race. See produceSegment() for the full explanation.
        $reserved = false;
        $overCap = false;
        $myGen = 0;
        $slot = null; // ledger grant for this call's launch, if it admitted one
        if (!$this->segmentEncodeInFlight($final)) {
            // SV-4.2-disconnect F1: generation-stamped reservation (see produceSegment).
            $myGen = ++$this->reservationSeq;
            $this->segmentEncodesInFlight[$final] = ['at' => $this->monotonicMs(), 'gen' => $myGen];
            $reserved = true;

            $this->watchdogTick();
            $slot = $this->admitSegmentLaunch(false);
            if ($slot === null) {
                // (8a) As in produceSegment(): join a live sibling encode of this exact
                // segment instead of refusing it. Only an unclaimed segment is refused.
                $overCap = !$this->liveEncodeExistsFor($final);
                $this->clearReservationIfMine($final, $myGen);
                if ($overCap) {
                    throw new SegmentBusyException(
                        'Segment encode capacity reached (' . $this->maxConcurrentSegments . ' in flight)'
                    );
                }
                $reserved = false; // join the live encode below, as a dedup hit
            }
        }

        $launched = false;
        $slotToken = null; // this call's ledger token while its encode is still in flight
        $waitStartNs = $this->nowNs();
        try {
            // SV-4.2-disconnect (SS-1): count this client as an active waiter on
            // $final (launcher AND piggyback), BEFORE any launch/yield, so a
            // concurrent cancel/disconnect kill sees a second still-wanting client.
            $this->incrementSegmentWaiter($final);
            if (!$reserved || $slot === null) {
                // Dedup hit — an encode for this exact segment is already running.
                $this->touchJobDir($dir);
            } else {
                $launched = true;
                $this->touchJobDir($dir);
                try {
                    // SV-1.9: ENOSPC guard — check disk space before spawning FFmpeg.
                    // Throws SegmentCacheFullException if below threshold; the HLS
                    // controller catches it, sweeps the cache, and returns 503.
                    $this->ensureDiskSpace();
                    $segParams = $this->withEncodeThreads($segParams, $slot['inFlight']);
                    // SV-4.2: track the spawned PID under $final, plus the relay cancel
                    // group (hub channel/request id) so an HTTP_CANCEL kills by channel
                    // id (X1).
                    $pid = $this->ffmpeg->startSegmentEncode(
                        $inputPath,
                        $final,
                        $start,
                        $segLen,
                        $segParams,
                        $final,
                        RequestContext::getRelayCancelGroup(),
                    );
                    $slotToken = $this->settleLaunch($final, $slot['token'], $pid) ? $slot['token'] : null;
                } catch (\Throwable $e) {
                    // A launch that fails before the encode runs releases its slot at once.
                    $this->releaseSlot($slot['token']);
                    throw $e;
                }
            }

            $waited = 0;
            while (!is_file($final) && $waited < $this->segmentMaxWaitMs) {
                if ($this->encodeAbandoned($final, $waitStartNs)) {
                    break; // the encode died without output: stop polling, take the timeout path
                }
                if (class_exists(\Swoole\Coroutine::class) && \Swoole\Coroutine::getCid() > 0) {
                    \Swoole\Coroutine::sleep(self::SEGMENT_POLL_INTERVAL_MS / 1000.0);
                } else {
                    usleep(self::SEGMENT_POLL_INTERVAL_MS * 1000);
                }
                $waited += self::SEGMENT_POLL_INTERVAL_MS;
            }
        } finally {
            // SV-4.2-disconnect (SS-1): drop this client's waiter ref-count for
            // $final (unconditional — launcher and piggyback both incremented) so
            // the map returns to 0 with no leak.
            $this->decrementSegmentWaiter($final);
            // Ledger slot: same rule as produceSegment()'s finally. Free it when the encode
            // published or is dead, before the registry hand-off below.
            // The decision uses THIS launch's own identity (its token and pid), not the key-wide view,
            // so a sibling launch's death or publish cannot free this token. See launchFinished().
            if ($slotToken !== null && $this->launchFinished($final, $slotToken)) {
                $this->releaseSlot($slotToken);
                $slotToken = null;
            }
            if ($launched) {
                // SV-4.2-disconnect F1 (compare-and-clear): only clear + release
                // while we still own the current generation for $final — see the
                // identical block in produceSegment() for the full rationale (a
                // reaped-and-superseded launcher's late finally must not clobber a
                // fresher launcher's reservation/registry).
                if (($this->segmentEncodesInFlight[$final]['gen'] ?? null) === $myGen) {
                    unset($this->segmentEncodesInFlight[$final]);
                    // SV-4.2 ([S-F23]): WAIT RELEASE, not cancel — see the identical
                    // block in the multi-variant path above. Do NOT kill a still-running
                    // encode on a poll wait-timeout (a slow-but-wanted encode must
                    // publish for the retrying requester); only stop tracking it and, if
                    // it already died without publishing, clean the orphaned `.part-*`
                    // temp. Genuine abandonment kills via RelayConsumer::onHttpCancel;
                    // `timeout <n>` is the stuck-encode backstop (findings #1/#2).
                    if (is_file($final)) {
                        $this->ffmpeg->releaseSegmentProcess($final);
                    } else {
                        $this->ffmpeg->releaseSegmentProcessAfterWaitTimeout($final);
                    }
                }
            }
        }

        return is_file($final) ? $final : null;
    }

    /**
     * Whether a client OTHER than the one being cancelled is still actively
     * waiting on the given final segment path — the SV-4.2-disconnect landmine
     * guard consulted by {@see SegmentProcessRegistry::kill()}.
     *
     * The launcher that spawned an encode is itself a waiter (it stays in its
     * poll loop until the segment publishes or its wait-timeout), and a kill only
     * ever reaches a still-tracked key while that launcher is present — so the
     * launcher contributes exactly 1 to the count. A count above 1 therefore
     * means at least one PIGGYBACKER joined the same in-flight encode and still
     * wants the segment, so the shared encode must not be killed.
     *
     * This guard only NARROWS the shared-encode 404 window (it protects a
     * piggybacker that is ALREADY parked at kill time). It does not, on its own,
     * cover a requester that arrives just AFTER a genuine reap — that case is
     * handled separately by {@see invalidateReservation()} (F1), invoked from the
     * registry's reap callback on the signalled kill branch.
     *
     * @param string $final Final segment path (the registry cancel key).
     *
     * @return bool True when more than one waiter is present (a piggybacker exists).
     */
    public function hasOtherWaiter(string $final): bool
    {
        return ($this->segmentWaiters[$final] ?? 0) > 1;
    }

    /**
     * The number of clients currently waiting on the given final segment path
     * (launcher + piggybackers). Exposed for observability and leak assertions in
     * tests; returns to 0 once every waiter's `finally` has run.
     *
     * @param string $final Final segment path.
     */
    public function waiterCount(string $final): int
    {
        return $this->segmentWaiters[$final] ?? 0;
    }

    /**
     * Record that a client has entered the poll wait for `$final`
     * (SV-4.2-disconnect SS-1). Called for BOTH the launcher and the piggyback
     * branch, before any launch/yield.
     *
     * @param string $final Final segment path.
     */
    private function incrementSegmentWaiter(string $final): void
    {
        $this->segmentWaiters[$final] = ($this->segmentWaiters[$final] ?? 0) + 1;
    }

    /**
     * Record that a client has left the poll wait for `$final`; drops the map
     * entry once the count returns to 0 so the ref-count map never leaks
     * (SV-4.2-disconnect SS-1).
     *
     * @param string $final Final segment path.
     */
    private function decrementSegmentWaiter(string $final): void
    {
        $remaining = ($this->segmentWaiters[$final] ?? 0) - 1;
        if ($remaining > 0) {
            $this->segmentWaiters[$final] = $remaining;
        } else {
            unset($this->segmentWaiters[$final]);
        }
    }

    /**
     * Clear the dedup reservation for `$final` ONLY if it still carries the given
     * generation token (SV-4.2-disconnect F1 compare-and-clear). A no-op when a
     * newer launcher already re-reserved `$final` (a different `gen`) or the
     * reservation is already gone.
     *
     * @param string $final Final segment path.
     * @param int    $gen   The launcher's own generation token.
     */
    private function clearReservationIfMine(string $final, int $gen): void
    {
        if (($this->segmentEncodesInFlight[$final]['gen'] ?? null) === $gen) {
            unset($this->segmentEncodesInFlight[$final]);
        }
    }

    /**
     * Invalidate the dedup reservation for a segment whose in-flight encode was
     * just REAPED by {@see SegmentProcessRegistry::kill()} (SV-4.2-disconnect F1).
     *
     * Wired as the registry's reap callback ({@see SegmentProcessRegistry::setReapCallback()}).
     * Clears BOTH the in-worker reservation and the ≤1s-stale cross-worker
     * snapshot entry for `$final` so the very next requester (the common
     * disconnect-then-reconnect / second-device case) re-launches a fresh encode
     * instead of deduping onto the killed corpse — which would otherwise 404 until
     * the reservation self-heals via the reaped launcher's own poll-timeout
     * `finally` or {@see reconcileInFlightSegments()} (up to ~5s). The registry
     * invokes this only on a GENUINE reap (never on the waiter-aware defer, where
     * the encode is still wanted) and BEFORE its terminate yield, so it can only
     * ever clear the reaped launcher's reservation; a fresher re-launch's
     * reservation is created afterwards and its generation-guarded `finally`
     * protects it from the reaped launcher.
     *
     * The ledger slots are NOT freed here. The reap sends only a TERM, and the process can keep
     * running through the registry's grace. Its tokens move to {@see $reapedHeld}, and they are
     * released only when the registry confirms the key's processes are gone, through
     * {@see onSegmentKeySettled()}. An unconfirmed kill keeps its slot until the line ages out. So a
     * reaped encode never lets a new admission past the cap while it can still run. See the
     * Exception 11 note.
     *
     * @param string $final Final segment path (the reaped registry cancel key).
     */
    public function invalidateReservation(string $final): void
    {
        unset($this->segmentEncodesInFlight[$final], $this->globalInFlightSnapshot[$final]);
        $this->moveHeldToReaped($final);
    }

    /**
     * Resolve a variant id against a decoded `variants` ladder to its Rendition array.
     *
     * Searches the clamped rungs (`renditions`) first, then the `original`
     * descriptor. `original` resolves regardless of `is_copy`:
     * {@see \Phlix\Media\Streaming\LadderResult::streamVariants()} now ALWAYS emits
     * it into the job's STREAM-VARIANT set (stream-copy when the source is HLS-safe,
     * else a genuine transcode at source resolution) and it therefore always has a
     * media playlist, so `seg-voriginal-*` requests must always be servable — even
     * for the variants {@see switchableVariants()} keeps out of the MASTER.
     *
     * @param array<mixed>  $decoded LadderResult::toArray() shape: `{renditions:[...], original:{...}}`.
     * @param string|null   $variant Requested Rendition id.
     *
     * @return array<string, mixed>|null The matching Rendition array, or null when not found/advertised.
     */
    private function findRenditionArray(array $decoded, ?string $variant): ?array
    {
        if ($variant === null || $variant === '') {
            return null;
        }

        $renditions = $decoded['renditions'] ?? null;
        if (is_array($renditions)) {
            foreach ($renditions as $rung) {
                if (is_array($rung) && ($rung['id'] ?? null) === $variant) {
                    /** @var array<string, mixed> $rung */
                    return $rung;
                }
            }
        }

        $original = $decoded['original'] ?? null;
        if (is_array($original) && ($original['id'] ?? null) === $variant) {
            /** @var array<string, mixed> $original */
            return $original;
        }

        return null;
    }

    /**
     * Build the {@see FfmpegRunner::buildSegmentCommand()} params for one Rendition array.
     *
     * A copy rung yields the minimal `-c copy` contract (A4 skips every other flag on
     * the copy path). A transcode rung yields the capped-CRF H.264 / AAC contract:
     * per-rung scale (`width`/`height`), MB-derived `level` (from the advertised
     * CODECS), and the VBV ceiling (`maxrate`/`bufsize`) derived from the rung's
     * `video_bitrate` via {@see Rendition::MAXRATE_MULTIPLIER} / ::BUFSIZE_MULTIPLIER.
     *
     * @param array<string, mixed> $rendition A Rendition::toArray() shape.
     *
     * @return array<string, mixed> Encode params for FfmpegRunner::buildSegmentCommand().
     */
    // NOT static: reads the effective encode settings, which the ABR rungs
    // must share with the legacy and copy-upgrade paths.
    private function segmentParamsForRendition(array $rendition): array
    {
        if (($rendition['is_copy'] ?? false) === true) {
            // Genuine passthrough: A4 emits only `-c:v copy` / `-c:a copy` and skips
            // every other flag on the copy path, so nothing else belongs here.
            return ['video_codec' => 'copy', 'audio_codec' => 'copy'];
        }

        $videoBitrate = self::renditionInt($rendition, 'video_bitrate');
        $codecs = is_string($rendition['codecs'] ?? null) ? (string) $rendition['codecs'] : '';
        $maxrate = (int) round($videoBitrate * Rendition::MAXRATE_MULTIPLIER);
        $bufsize = $maxrate * Rendition::BUFSIZE_MULTIPLIER;

        return [
            'video_codec' => 'libx264',
            // Effective encode settings, not literals — every ABR rung must
            // agree with the legacy and copy-upgrade paths below.
            'preset' => $this->encodeSettings->preset(),
            'crf' => $this->encodeSettings->crfH264(),
            'pix_fmt' => 'yuv420p',
            'profile' => 'high',
            'level' => self::ffmpegLevelFromCodecs($codecs),
            // Always pass the target scale — even at source resolution an explicit
            // -vf scale is harmless and keeps the command uniform across rungs.
            'width' => self::renditionInt($rendition, 'width'),
            'height' => self::renditionInt($rendition, 'height'),
            // Informational (A4 does not turn this into a bare -b:v).
            'video_bitrate' => $videoBitrate,
            'maxrate' => $maxrate,
            'bufsize' => $bufsize,
            'audio_codec' => 'aac',
            'audio_bitrate' => $this->encodeSettings->audioBitrate(),
            // Informational only: FfmpegRunner emits no `-ar`, so the output sample
            // rate follows the source and is NOT pinned to 48 kHz by this key.
            'audio_sample_rate' => 48000,
            // Force stereo on the re-encode: a 5.1(side) AC-3 source otherwise
            // produces channel_configuration=0 AAC that hls.js cannot parse (the
            // audio SourceBuffer fails and the whole player load errors). This is
            // a no-op given FfmpegRunner::browserSafeAudioChannels() defaults to
            // stereo, but documents intent at the ABR-ladder producer.
            'audio_channels' => 2,
        ];
    }

    /**
     * Derive the ffmpeg `-level` string (e.g. `4.1`) from an HLS CODECS string.
     *
     * The CODECS produced by {@see \Phlix\Media\Streaming\AbrLadder::h264Codecs()} is
     * always `avc1.6400{LL},mp4a.40.2` where `64`=High profile_idc, `00`=constraint
     * flags, and `LL` is the level_idc as two hex digits. The table mirrors
     * `AbrLadder::H264_LEVELS` as decimal-level strings. Falls back to `4.1`
     * defensively (unreachable given AbrLadder only ever emits these seven strings).
     *
     * @param string $codecs HLS CODECS string.
     */
    private static function ffmpegLevelFromCodecs(string $codecs): string
    {
        $map = [
            '1E' => '3.0',
            '1F' => '3.1',
            '20' => '3.2',
            '29' => '4.1',
            '2A' => '4.2',
            '32' => '5.0',
            '33' => '5.1',
        ];
        // Capture the level_idc: the two hex digits after `avc1.` + profile/constraint.
        if (preg_match('/avc1\.[0-9A-Fa-f]{4}([0-9A-Fa-f]{2})/', $codecs, $m) === 1) {
            $level = strtoupper($m[1]);
            if (isset($map[$level])) {
                return $map[$level];
            }
        }

        return '4.1';
    }

    /**
     * Rehydrate a {@see \Phlix\Media\Streaming\Rendition} from its persisted
     * {@see \Phlix\Media\Streaming\Rendition::toArray()} shape (the `variants`
     * column's `renditions[]` entries and its `original`).
     *
     * Every field is defensively coerced: a malformed/partial descriptor yields a
     * zeroed Rendition rather than a TypeError, because the only caller
     * ({@see ensurePlaylistRegenerated()}) is a self-heal path that must never
     * throw on a legacy or hand-edited row.
     *
     * @param array<string, mixed> $rendition A Rendition::toArray() shape.
     */
    private static function renditionFromArray(array $rendition): \Phlix\Media\Streaming\Rendition
    {
        return new \Phlix\Media\Streaming\Rendition(
            id: is_string($rendition['id'] ?? null) ? $rendition['id'] : '',
            label: is_string($rendition['label'] ?? null) ? $rendition['label'] : '',
            width: self::renditionInt($rendition, 'width'),
            height: self::renditionInt($rendition, 'height'),
            bitrate: self::renditionInt($rendition, 'bitrate'),
            videoBitrate: self::renditionInt($rendition, 'video_bitrate'),
            codecs: is_string($rendition['codecs'] ?? null) ? $rendition['codecs'] : '',
            isOriginal: ($rendition['is_original'] ?? false) === true,
            isCopy: ($rendition['is_copy'] ?? false) === true,
        );
    }

    /**
     * True when a persisted rendition `id` is safe to interpolate into a playlist
     * filename / master URI: a non-empty `[a-z0-9]+` token, the same allowlist the
     * segment serve path enforces on `seg-v{id}-NNNNN.ts`
     * ({@see \Phlix\Server\Http\Controllers\HlsController::serveFile()}). Every id
     * {@see \Phlix\Media\Streaming\AbrLadder} emits satisfies it; a corrupt or
     * hand-edited `variants` blob cannot escape the job directory through it.
     */
    private static function isUsableRenditionId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[a-z0-9]+$/', $id) === 1;
    }

    /**
     * Coerce a Rendition-array field to a non-negative int (0 when absent/non-numeric).
     *
     * @param array<string, mixed> $rendition
     */
    private static function renditionInt(array $rendition, string $key): int
    {
        $value = $rendition[$key] ?? null;
        if (is_int($value)) {
            return $value;
        }
        if (is_numeric($value)) {
            return (int) $value;
        }

        return 0;
    }

    /**
     * True when an on-demand encode for exactly this segment is already running.
     *
     * DEDUP ONLY (does not gate the global cap — see {@see admitSegmentLaunch()}).
     * Reads purely from the in-worker bookkeeping — this worker's exact
     * {@see $segmentEncodesInFlight} launches plus the last global snapshot of every
     * worker's `.part-*` temps ({@see $globalInFlightSnapshot}) — so this,
     * the MORE FREQUENT of the two hot-path checks (every retry of a slow segment
     * hits it, not just genuine new-encode launches), no longer globs
     * `{final}.part-*` on every cache-miss. A same-worker retry (the common hls.js
     * first-byte-timeout re-request) is deduplicated immediately; a sibling worker's
     * in-flight encode is deduplicated eventually-consistently, as of the last
     * {@see reconcileInFlightSegments()} — acceptable staleness here because a missed
     * dedup only costs one redundant duplicate encode of the same segment, never a
     * cap breach. Callers refresh the snapshot (throttled) via
     * reconcileInFlightSegments() immediately before consulting this.
     *
     * @param string $final Absolute path of the target segment (`.../seg-…NNNNN.ts`).
     */
    private function segmentEncodeInFlight(string $final): bool
    {
        return isset($this->segmentEncodesInFlight[$final])
            || isset($this->globalInFlightSnapshot[$final]);
    }

    /**
     * Admit one segment launch through the cross-worker slot ledger ({@see EncodeSlotLedger}).
     *
     * This replaces the old count-based decision. That count was a directory scan refreshed at
     * most once per second, plus local launch bookkeeping, so across W workers it could overshoot
     * the cap by W x cap. The ledger is one locked read-modify-write per launch, and it never
     * scans the tree.
     *
     * Rules, all on the same ledger:
     *  - on-demand (reader): live entries < cap, where cap is server.hls.max_concurrent_segments;
     *  - prewarm: the reader's rule, plus live entries < cap - interactiveHeadroom() (prewarm
     *    yields the headroom to a seek), plus live prewarm entries < prewarmInFlightBudget()
     *    (floor(cap / 2)).
     *
     * A refusal is null, and it is also the fail-closed answer when the ledger cannot be locked.
     *
     * @return array{token: string, inFlight: int}|null The ledger token to hold for this launch
     *         and the live count including it, or null when refused.
     */
    private function admitSegmentLaunch(bool $prewarm): ?array
    {
        // A published or dead encode frees its slot before this decision, not at the next
        // throttled reconcile. The sweep reads only the few slots this worker holds (at most
        // the cap), with one is_file() each and a liveness probe for a running one.
        $this->sweepHeldSlots();
        $ledger = $this->slotLedger();
        if (!$prewarm) {
            return $ledger->acquire($this->maxConcurrentSegments);
        }

        return $ledger->acquire(
            $this->maxConcurrentSegments,
            true,
            $this->maxConcurrentSegments - $this->interactiveHeadroom(),
            $this->prewarmInFlightBudget(),
        );
    }

    /**
     * The ledger this manager admits through. Built once per worker from the segment cache root
     * and the encode wall bound, unless a test injected one.
     */
    private function slotLedger(): EncodeSlotLedger
    {
        return $this->slotLedger ??= new EncodeSlotLedger(
            $this->segmentDir . '/' . EncodeSlotLedger::FILE_NAME,
            EncodeSlotLedger::lifetimeFor($this->segmentMaxWallSeconds()),
            $this->logger,
        );
    }

    /**
     * Inject the admission ledger. A test uses it to pass a ledger with a fake clock or lock.
     */
    public function setEncodeSlotLedger(EncodeSlotLedger $ledger): void
    {
        $this->slotLedger = $ledger;
    }

    /**
     * The encode wall bound in seconds (`ffmpeg.segment_max_wall_seconds`). A launch's ledger
     * line is held at most this long, plus the ledger's margin.
     */
    private function segmentMaxWallSeconds(): int
    {
        // The one normalisation of this value: the registry watchdog takes the same int (see
        // TranscodeServicesProvider), so the ledger lifetime and the registry's cap cannot disagree.
        return EncodeSlotLedger::wallSecondsFrom(
            \Phlix\Config\EffectiveConfig::file('ffmpeg')['segment_max_wall_seconds'] ?? null,
            (int) SegmentProcessRegistry::DEFAULT_MAX_WALL_SECONDS,
        );
    }

    /**
     * Record the outcome of a launch in the slot bookkeeping. A launch that started (positive
     * PID) keeps its ledger token held until its encode publishes, dies, or is reaped. A failed
     * launch (0) releases its token at once. Returns true when the token stays held.
     */
    private function settleLaunch(string $final, string $token, int $pid): bool
    {
        if ($pid > 0) {
            $this->ledgerHeld[$final][$token] = ['at' => time(), 'pid' => $pid];
            // Record the pid on the line, so the ledger keeps it past its lifetime while it runs.
            // A failed write leaves the pid at 0: the line then expires by age, as before.
            $this->slotLedger()->attachPid($token, $pid);

            return true;
        }
        $this->releaseSlot($token);

        return false;
    }

    /**
     * Release one launch's ledger token, from its own launch path (the finished check, the
     * sweep's age expiry, or a failed launch). A token that is in {@see $reapedHeld} is NEVER
     * released here: a reaped launch's slot is released only by the settle gate
     * ({@see onSegmentKeySettled()}), because its process may still run through the registry's
     * grace, whatever the new encode of the same key has done since.
     */
    private function releaseSlot(string $token): void
    {
        if ($this->isReapedToken($token)) {
            return;
        }
        $this->releaseLedgerToken($token);
    }

    /**
     * The ledger release itself, used by {@see releaseSlot()} and by the settle gate. Idempotent: a
     * token that is already released, expired, or unknown is a no-op in the ledger.
     *
     * A release that failed on a write, or on the lock, stays pending and is retried by the next
     * reconcile tick, at most RELEASE_MAX_ATTEMPTS times. The false return means "deferred", and the
     * caller stops its pass. The token is kept in the held maps, so it is not dropped. After the last
     * attempt it is logged and forgotten here, and its line expires by age. A false return with no
     * failure is the idempotent no-op, and is not retried.
     *
     * @return bool False when the release was deferred to the retry queue, true otherwise.
     */
    private function releaseLedgerToken(string $token): bool
    {
        $ledger = $this->slotLedger();
        $ledger->release($token);
        if ($ledger->lastFailed()) {
            $attempts = ($this->releasePending[$token] ?? 0) + 1;
            if ($attempts < self::RELEASE_MAX_ATTEMPTS) {
                $this->releasePending[$token] = $attempts;

                return false; // kept in the held maps, retried by sweepHeldSlots()
            }
            $this->logger->warning('Encode slot release failed repeatedly; the line expires by age', [
                'attempts' => $attempts,
            ]);
        }
        unset($this->releasePending[$token]);

        foreach ($this->ledgerHeld as $final => $tokens) {
            if (isset($tokens[$token])) {
                unset($this->ledgerHeld[$final][$token]);
                if ($this->ledgerHeld[$final] === []) {
                    unset($this->ledgerHeld[$final]);
                }
            }
        }
        foreach ($this->reapedHeld as $final => $reaps) {
            foreach ($reaps as $reapId => $reap) {
                if (isset($reap['tokens'][$token])) {
                    unset($this->reapedHeld[$final][$reapId]['tokens'][$token]);
                    if ($this->reapedHeld[$final][$reapId]['tokens'] === []) {
                        unset($this->reapedHeld[$final][$reapId]);
                    }
                }
            }
            if (($this->reapedHeld[$final] ?? []) === []) {
                unset($this->reapedHeld[$final]);
            }
        }

        return true;
    }

    /** True when the token belongs to a reap in {@see $reapedHeld}. */
    private function isReapedToken(string $token): bool
    {
        foreach ($this->reapedHeld as $reaps) {
            foreach ($reaps as $reap) {
                if (isset($reap['tokens'][$token])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * True when the token belongs to a reap that is not confirmed settled (pending, or unconfirmed). Only
     * a confirmed settle lets the settle gate free such a token. A token of a confirmed reap is not held
     * by this check, so its deferred release can still be retried.
     */
    private function isUnsettledReapedToken(string $token): bool
    {
        foreach ($this->reapedHeld as $reaps) {
            foreach ($reaps as $reap) {
                if (isset($reap['tokens'][$token]) && $reap['settled'] !== true) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether a held launch is finished, judged from its OWN identity: its token's pid, read through
     * the registry. A key-wide answer is used only where it is all there is:
     *  - the launch's pid is tracked under the key (or as an orphan): finished when that pid is no
     *    longer a live process. A dead or published sibling of the same key does not change it;
     *  - the key is untracked by this worker (no registry record, or no registry wired): the only
     *    signal left is the published file, so finished means the final exists. This is the case that
     *    keeps the pre-existing behaviour.
     * A test seam ({@see setEncodeLivenessProbe()}) answers for the key, as it did before.
     */
    private function launchFinished(string $final, string $token): bool
    {
        if ($this->encodeLivenessProbe !== null) {
            return is_file($final) || !(bool) ($this->encodeLivenessProbe)($final);
        }
        $pid = $this->ledgerHeld[$final][$token]['pid'] ?? 0;
        $alive = $this->segmentRegistry?->launchAlive($final, (int) $pid);
        if ($alive === null) {
            return is_file($final);
        }
        // A token with no pid (a reaped token, whose ledgerHeld entry has moved on, or one whose launch
        // never recorded a pid) is not known to be finished. launchAlive() reads it as not alive, which would
        // release it. Only the settle gate or the age bound frees such a token.
        if ((int) $pid <= 0) {
            return false;
        }

        return !$alive;
    }

    /**
     * Move a reaped key's held tokens to {@see $reapedHeld}, under a new reap id. They stay held
     * until the registry settles the key. A reap stops the key's processes, but TERM is not a
     * confirmed stop, so the slots are not freed here. Each reap settles on its own, so an earlier
     * unconfirmed reap's tokens are never released by a later reap's confirmed settle.
     */
    private function moveHeldToReaped(string $final): void
    {
        $tokens = $this->ledgerHeld[$final] ?? [];
        unset($this->ledgerHeld[$final]);
        if ($tokens === []) {
            return;
        }
        $this->reapSeq++;
        $this->reapedHeld[$final][$this->reapSeq] = ['settled' => null, 'tokens' => $tokens];
    }

    /**
     * Registry callback ({@see SegmentProcessRegistry::setSettledCallback()}). Fired once no reaped
     * launch of `$final` remains in the registry. The settle applies to the key's PENDING reaps only,
     * that is the ones not yet settled:
     *  - `$confirmed` true: every pending reap's tokens are released through the ledger;
     *  - `$confirmed` false: the pending reaps are marked unconfirmed. Their tokens keep their slots
     *    until their lines age out, and no later confirmed settle of this key can release them.
     * A reap recorded after a settle is pending again, so its own settle decides only its own tokens.
     */
    public function onSegmentKeySettled(string $final, bool $confirmed): void
    {
        if (!isset($this->reapedHeld[$final])) {
            return;
        }
        foreach ($this->reapedHeld[$final] as $reapId => $reap) {
            if ($reap['settled'] !== null) {
                continue;
            }
            if (!$confirmed) {
                $this->reapedHeld[$final][$reapId]['settled'] = false;
                continue;
            }
            $this->reapedHeld[$final][$reapId]['settled'] = true;
            foreach (array_keys($reap['tokens']) as $token) {
                if (!$this->releaseLedgerToken((string) $token)) {
                    return; // deferred: retried by sweepHeldSlots() while the reap stays settled
                }
            }
        }
    }

    /**
     * Release held ledger tokens whose encode has finished or died, and expire the ones older
     * than the ledger lifetime. Runs from the reconcile tick, once per window. A token is kept
     * only while its encode is still running. Pending failed releases are retried first. A reaped
     * key's tokens are released only once the registry has confirmed it.
     */
    private function sweepHeldSlots(): void
    {
        $now = time();
        $lifetime = EncodeSlotLedger::lifetimeFor($this->segmentMaxWallSeconds());

        // A deferred release (the ledger is contended or unwritable) ends this pass at once, so a
        // held lock costs one bounded attempt per tick, not one per token. The rest waits for the next tick.
        foreach (array_keys($this->releasePending) as $token) {
            // A deferred release is retried through the same guard as releaseSlot(). A token that was
            // reaped after its release failed is released only by its settle gate, never by this retry.
            if ($this->isUnsettledReapedToken((string) $token)) {
                continue;
            }
            if (!$this->releaseLedgerToken((string) $token)) {
                return;
            }
        }

        foreach ($this->ledgerHeld as $final => $tokens) {
            foreach ($tokens as $token => $held) {
                if (isset($this->releasePending[(string) $token])) {
                    continue; // handled by the retry pass above
                }
                $aged = ($now - $held['at']) >= $lifetime;
                if (
                    ($aged || $this->launchFinished((string) $final, (string) $token))
                    && !$this->releaseLedgerToken((string) $token)
                ) {
                    return;
                }
            }
        }

        foreach ($this->reapedHeld as $final => $reaps) {
            foreach ($reaps as $reapId => $reap) {
                if ($reap['settled'] === true) {
                    // Settled confirmed, but the release was deferred earlier: retry it here.
                    foreach (array_keys($reap['tokens']) as $token) {
                        if (
                            !isset($this->releasePending[(string) $token])
                            && !$this->releaseLedgerToken((string) $token)
                        ) {
                            return;
                        }
                    }
                    continue;
                }
                // Pending or unconfirmed: nothing is released here. Forget the reap once every token
                // is past its lifetime, since the ledger has expired those lines by then.
                $expired = true;
                foreach ($reap['tokens'] as $held) {
                    if (($now - $held['at']) < $lifetime) {
                        $expired = false;
                        break;
                    }
                }
                if ($expired) {
                    unset($this->reapedHeld[$final][$reapId]);
                }
            }
            if (($this->reapedHeld[$final] ?? []) === []) {
                unset($this->reapedHeld[$final]);
            }
        }
    }

    /**
     * The shared in-flight snapshot: one segment-tree scan, refreshed at most once per
     * {@see self::SEGMENT_INFLIGHT_SCAN_INTERVAL_NS} on the monotonic clock. The dedup reconcile
     * and the reaper/prune paths read it. Admission does NOT read it: that is the slot ledger.
     *
     * @return array{base: list<string>, prewarm: list<string>}
     *         Post-purge temp paths per family.
     */
    private function inFlightSnapshot(): array
    {
        $now = $this->nowNs();
        if (
            $this->inFlightScan !== null
            && $this->inFlightScanNs !== null
            && ($now - $this->inFlightScanNs) < self::SEGMENT_INFLIGHT_SCAN_INTERVAL_NS
        ) {
            return $this->inFlightScan;
        }

        $this->inFlightScanNs = $now;
        $families = $this->scanInFlightTemps();
        $base = $this->purgeDeadInFlightTemps($families['base']);
        $prewarm = $this->purgeDeadInFlightTemps($families['prewarm']);

        $this->inFlightScan = ['base' => $base, 'prewarm' => $prewarm];

        return $this->inFlightScan;
    }


    /**
     * Every in-flight atomic-write temp in the shared segment tree, split into the
     * two families (`base` = untagged on-demand, `prewarm` = `.part-p{8 hex}`),
     * read from disk by one scan per {@see self::SEGMENT_INFLIGHT_SCAN_INTERVAL_NS} window
     * (the result is cached by {@see inFlightSnapshot()}, so it is up to 1 s old).
     *
     * Replaces the former whole-tree globs (`{segmentDir}/*\/seg-*.part-…`, one per
     * family, on every launch decision, plus the reconcile pass). A glob over
     * `{segmentDir}/*\/…` lists every segment of every job on the box, so its cost
     * grows with the cache, not with the load: hundreds of jobs × hundreds of
     * segments, twice, per cache miss. This scan instead:
     *
     *   1. lists only the top-level job directories (names, no per-file listing);
     *   2. skips a job directory whose mtime is older than the temp death bound
     *      ({@see inflightTempDeathSeconds()}). A temp is created inside its job
     *      directory, which bumps that directory's mtime to at least the temp's
     *      creation time, so any directory holding a temp younger than the bound has
     *      mtime >= now - bound. A skipped directory can hold only temps the purge
     *      already treats as dead, so the result is the same set of LIVE temps the
     *      whole-tree glob produced;
     *   3. globs the surviving directories once, for both families together.
     *
     * When the death bound is unset (`ffmpeg.transcode_timeout` <= 0) no bound is
     * provable and the purge stands down, so every directory is scanned, exactly as
     * before.
     *
     * Family split: the base pattern matches an 8-char suffix after `.part-` and the
     * prewarm pattern matches a 9-char suffix starting with `p`, so the two are
     * disjoint by length. The split uses the same rule.
     *
     * @return array{base: list<string>, prewarm: list<string>}
     */
    private function scanInFlightTemps(): array
    {
        $families = ['base' => [], 'prewarm' => []];
        $dirs = glob(self::globEscape($this->segmentDir) . '/*', GLOB_ONLYDIR);
        if (!is_array($dirs) || $dirs === []) {
            return $families;
        }

        $deathSeconds = $this->inflightTempDeathSeconds();
        $cutoff = $deathSeconds > 0 ? time() - $deathSeconds : null;
        foreach ($dirs as $dir) {
            // GLOB_ONLYDIR matches a symlink to a directory. Following it would list temps outside the
            // cache root, and the purge would then unlink them, so a link is skipped before any glob or stat.
            if (is_link($dir)) {
                continue;
            }
            if ($cutoff !== null) {
                $mtime = @filemtime($dir);
                if ($mtime === false || $mtime < $cutoff) {
                    continue; // no temp in here can be younger than the death bound
                }
            }
            // Two plain globs, not one GLOB_BRACE pattern: brace expansion would split a job
            // directory whose name contains a brace group, and globEscape() does not escape braces.
            // The result order is the same as the brace form (base first, then prewarm).
            $parts = array_merge(
                glob(self::globEscape($dir) . '/' . self::INFLIGHT_TEMP_GLOB) ?: [],
                glob(self::globEscape($dir) . '/' . self::INFLIGHT_PREWARM_TEMP_GLOB) ?: [],
            );
            foreach ($parts as $part) {
                if (is_link($part)) {
                    continue; // a linked file is not an atomic-write temp of this cache
                }
                $suffix = substr($part, (int) strrpos($part, '.part-') + 6);
                if (strlen($suffix) === 9) {
                    $families['prewarm'][] = $part;
                } else {
                    $families['base'][] = $part;
                }
            }
        }

        return $families;
    }

    /**
     * Fix A′′′ (2026-11-06) — the dead-temp law behind the orphan cure.
     *
     * Filters a freshly-globbed list of `.part-*` atomic-write temps down to
     * the LIVE ones, UNLINKING each temp whose age exceeds the provable death
     * bound ({@see INFLIGHT_TEMP_DEATH_MARGIN_SECONDS}): such a file has
     * outlived its `timeout` wrapper and nobody can be writing it. A sidecar
     * family (CMAF writes `<tmp>.i`, `<tmp>.s0`, `<tmp>.m3u8` beside the
     * marker) is unlinked with its temp — keyed to THIS temp's unique hex
     * suffix, exactly the per-temp doctrine of
     * {@see SegmentProcessRegistry::defaultTempCleaner()}; never a
     * `{final}.part-*` family glob, which could reach a SIBLING live temp of
     * the same final segment.
     *
     * The bound is the wrapper, never reader patience: a live-but-slow encode
     * holds its MPEG-TS temp by fd for the whole encode (SV-4.2 finding #2 —
     * slow-but-wanted must finish), and only `timeout <N>` expiry proves a
     * writer is gone. When the wrapper timeout is unset (`0`) there is NO
     * provable bound, so the purge stands down entirely and behavior is
     * byte-for-byte today's — stale-lock tax and all (disclosed in the
     * CHANGELOG entry; the shipped config default is a finite timeout).
     *
     * Residual race: the {@see isInsideSegmentRoot()} check and the unlink() are separate calls, so a
     * path swapped between them (a directory component replaced by a symlink, for instance) can
     * redirect the unlink. Exploiting that requires write access to the cache root, which already
     * permits deleting cache contents.
     *
     * @param list<string> $parts Globbed absolute temp paths (either family).
     *
     * @return list<string> The subset still plausibly owned by a live encode.
     */
    private function purgeDeadInFlightTemps(array $parts): array
    {
        $deathSeconds = $this->inflightTempDeathSeconds();
        if ($deathSeconds <= 0 || $parts === []) {
            return $parts;
        }

        $now = time();
        $live = [];
        foreach ($parts as $part) {
            $mtime = @filemtime($part);
            if ($mtime !== false && ($now - $mtime) <= $deathSeconds) {
                $live[] = $part; // young — genuinely (or plausibly) encoding
                continue;
            }
            // Dead (past the wrapper bound, or vanished between glob and stat —
            // the unlink is then a no-op and counting it would only re-charge
            // the tax to a different segment's launch).
            if (!$this->isInsideSegmentRoot($part)) {
                $this->logger->warning('Segment cache purge skipped a temp outside the cache root', [
                    'segment_dir' => $this->segmentDir,
                    'temp' => $part,
                ]);
                continue;
            }
            @unlink($part);
            foreach (glob(self::globEscape($part) . '.*') ?: [] as $sidecar) {
                if (!$this->isInsideSegmentRoot($sidecar)) {
                    continue;
                }
                @unlink($sidecar);
            }
        }

        return $live;
    }

    /**
     * True when the real directory holding $path sits under the real segment cache root, using the
     * same prefix rule as {@see removeJobDirUnder()}. A path whose directory cannot be resolved
     * counts as outside. Called before every purge unlink.
     *
     * Only the candidate's DIRECTORY is resolved; the candidate itself is never realpath()ed. A
     * dangling file link, or a file link whose target lies outside the cache, therefore passes this
     * check and is unlinked as a link: unlink() removes the link and never follows the final
     * component, so the target is untouched. A directory component that resolves outside the root
     * (a symlinked parent) fails the check and is skipped.
     *
     * @param string $path Absolute path of a temp or sidecar.
     */
    private function isInsideSegmentRoot(string $path): bool
    {
        $root = realpath($this->segmentDir);
        $dir = realpath(dirname($path));
        if ($root === false || $dir === false) {
            return false;
        }

        return str_starts_with($dir, $root . DIRECTORY_SEPARATOR);
    }

    /**
     * The death bound in seconds for {@see purgeDeadInFlightTemps()}, or 0
     * when no bound is provable (wrapper disabled → purge disabled). Reads
     * the SAME effective config the detached wrapper was built from
     * ({@see FfmpegRunner::getTranscodeTimeout()}), per-worker, cheap
     * (EffectiveConfig::file memoises).
     */
    private function inflightTempDeathSeconds(): int
    {
        $timeout = $this->ffmpeg->getTranscodeTimeout();
        if ($timeout <= 0) {
            return 0;
        }

        return $timeout + self::INFLIGHT_TEMP_DEATH_MARGIN_SECONDS;
    }

    /**
     * The wave A′ budget: how many of the global in-flight segment slots the C6
     * prewarm head start may occupy AT MOST, leaving at least
     * `cap - floor(cap/2)` slots for reader-driven (on-demand) encodes. The
     * on-demand path keeps the FULL ceiling; prewarm yields the back half.
     *
     * cap=4 (prod env) → 2, cap=8 (default) → 4. A cap=1 box budgets 0 — every
     * slot belongs to demand; the head start stands down entirely, which is the
     * honest reading of "never starve the reader you exist to serve".
     */
    private function prewarmInFlightBudget(): int
    {
        return intdiv($this->maxConcurrentSegments, 2);
    }

    /**
     * Slots the interactive (reader) path keeps free from prewarm: the fixed
     * {@see self::INTERACTIVE_HEADROOM_SLOTS}, but never more than the reader's own
     * half of the ceiling, ceil(cap / 2). So a 2-slot box still lets prewarm hold its
     * one slot (the wave A′ law), and a 1-slot box stands prewarm down entirely.
     */
    private function interactiveHeadroom(): int
    {
        return min(self::INTERACTIVE_HEADROOM_SLOTS, intdiv($this->maxConcurrentSegments + 1, 2));
    }

    /**
     * Reconcile the in-worker DEDUP bookkeeping against the shared segment tree —
     * throttled to at most one glob per {@see SEGMENT_INFLIGHT_RECONCILE_INTERVAL_MS}.
     * Its output ({@see $globalInFlightSnapshot}) does not feed the global cap, which reads the
     * slot ledger (see {@see admitSegmentLaunch()}); this only keeps
     * {@see segmentEncodeInFlight()}'s cross-worker dedup view fresh and self-heals
     * {@see $segmentEncodesInFlight}.
     *
     * Two jobs:
     *   1. Refresh {@see $globalInFlightSnapshot} — the set of live `.part-*` temp
     *      files across every worker — so cross-worker dedup keeps working without a
     *      per-request tree glob.
     *   2. Self-heal {@see $segmentEncodesInFlight}: drop any entry whose encode is
     *      provably finished (its final segment exists) or dead (no `.part-*`, no
     *      final, past {@see SEGMENT_INFLIGHT_STALE_GRACE_MS}). An entry still backed
     *      by a live `.part-*` is kept — it is genuinely encoding. This is a secondary
     *      safety net for the dedup set (the `finally` in {@see produceSegment()} is
     *      the primary guard against a leaked increment — this only covers the rare
     *      case that `finally` itself never ran, e.g. a hard coroutine kill).
     */
    private function reconcileInFlightSegments(): void
    {
        $now = $this->monotonicMs();
        if (
            $this->lastInFlightReconcileMs !== null
            && ($now - $this->lastInFlightReconcileMs) < self::SEGMENT_INFLIGHT_RECONCILE_INTERVAL_MS
        ) {
            return; // throttled — the gate is served from memory between refreshes
        }
        // Stamp BEFORE globbing: if the glob yields (hooked file IO) and another
        // coroutine reaches here, it sees the throttle and skips its own glob,
        // keeping each gate decision synchronous and atomic within the worker.
        $this->lastInFlightReconcileMs = $now;

        $snapshot = [];
        // Wave A′: BOTH temp families feed the DEDUP snapshot — a reader must
        // piggyback on an in-flight PREWARM encode of the exact segment it wants
        // (never double-build it), and the strip regex removes the optional `p`
        // tag so the snapshot keys are final paths for both families.
        // Fix A′′′: through the same dead-temp purge as the cap counts, so an
        // orphaned temp stops keying dedup-once-dead at the very latest one
        // reconcile tick after its wrapper timeout provably expired — the
        // fresh requester then RESERVES and re-encodes instead of riding a
        // ≤30 s piggyback poll into a 404 forever.
        // Nit (finding 6): this reads the shared scan snapshot, which is up to 1 s old, and
        // this tick runs on a 1 s cadence, so the dedup view can lag a live sibling by about 2 s.
        $families = $this->inFlightSnapshot();
        $allParts = array_merge($families['base'], $families['prewarm']);
        foreach ($allParts as $part) {
            $final = preg_replace('/\.part-p?[0-9a-f]+$/', '', $part);
            if (is_string($final) && $final !== $part) {
                $snapshot[$final] = true;
            }
        }
        $this->globalInFlightSnapshot = $snapshot;

        // Ledger slots this worker holds: release the ones whose encode published or died, and
        // expire the ones past the ledger lifetime. Admission itself never reads this snapshot.
        $this->sweepHeldSlots();

        foreach ($this->segmentEncodesInFlight as $final => $entry) {
            if (isset($snapshot[$final])) {
                continue; // a live `.part-*` → still encoding, keep counting it
            }
            if (is_file($final)) {
                unset($this->segmentEncodesInFlight[$final]); // completed
                // SV-4.2 (reconcile-supersede — F1 leak regression fix): the
                // launcher's gen-gated `finally` releases the registry ONLY while it
                // still owns $final's generation. Clearing the reservation here
                // supersedes that generation, so the launcher's `finally` becomes a
                // no-op and would otherwise NEVER release its registry entry — leaving
                // an orphaned dead PID / temp / group link (a resident-memory leak in
                // the long-running worker). Perform the launcher's own completed-case
                // release here so exactly ONE release still happens. Safe: this branch
                // only fires when no live `.part-*` for $final is in the snapshot, so a
                // fresher launcher mid-encode (which has a live temp) already hit the
                // `continue` above — we can only ever release the stale/completed
                // launcher's own entry, never a fresher one's. release()/drop() are
                // idempotent, so the launcher's now-superseded `finally` is harmless.
                $this->ffmpeg->releaseSegmentProcess($final);
                continue;
            }
            // SV-4.2-disconnect F1: the reservation entry is now
            // `{at: launch-ms, gen: token}`; the stale check reads the launch ms.
            $launchedAtMs = $entry['at'];
            if (($now - $launchedAtMs) > self::SEGMENT_INFLIGHT_STALE_GRACE_MS) {
                unset($this->segmentEncodesInFlight[$final]); // died without cleanup
                // SV-4.2 (reconcile-supersede — F1 leak regression fix): same
                // rationale as the completed branch. Clearing this stale reservation
                // supersedes the launcher's generation and no-ops its `finally`, so
                // perform the wait-timeout release here — mirroring the launcher's
                // non-`is_file` branch (stop tracking + clean the dead encode's
                // orphaned `.part-*` only if it is actually dead).
                $this->ffmpeg->releaseSegmentProcessAfterWaitTimeout($final);
            }
        }
    }

    /**
     * Monotonic millisecond clock for in-flight bookkeeping — immune to wall-clock
     * jumps (NTP / DST), per the repo's `hrtime(true)` convention.
     */
    private function monotonicMs(): int
    {
        return (int) (hrtime(true) / 1_000_000);
    }

    /**
     * Monotonic nanosecond clock for the shared scan snapshot, the early-exit grace and the
     * sweep throttle. Uses the injected seam when set (tests), else `hrtime(true)`.
     */
    private function nowNs(): int
    {
        return $this->monotonicNsSource !== null
            ? (int) ($this->monotonicNsSource)()
            : (int) hrtime(true);
    }

    /**
     * Test seam: replace the monotonic-nanosecond clock. Null restores `hrtime(true)`.
     *
     * @param (callable(): int)|null $source Returns the current monotonic time in nanoseconds.
     */
    public function setMonotonicNsSource(?callable $source): void
    {
        $this->monotonicNsSource = $source;
    }

    /**
     * Test seam: inject the thread-budget inputs. `$ceiling` overrides the configured
     * `segment_encode_threads` (0 disables the key, as the config does); `$cpuCount` replaces
     * {@see EnvConfig::availableCpuCount()}. Pass null for either to keep the production source.
     *
     * @param int|null               $ceiling  Configured per-encode thread ceiling, or null for config.
     * @param (callable(): int)|null $cpuCount Usable CPU count provider, or null for the real one.
     */
    public function setEncodeThreadBudget(?int $ceiling, ?callable $cpuCount): void
    {
        $this->encodeThreadCeilingOverride = $ceiling;
        $this->cpuCountProbe = $cpuCount;
    }

    /**
     * Returns `$segParams` with `encode_threads` set for this launch, unless the budget
     * is disabled (ceiling <= 0), in which case the key is left unset and the runner's own
     * default applies.
     *
     * @param array<string, mixed> $segParams  Encode params for this launch.
     * @param int                  $concurrent Segment encodes in flight, including this one.
     *
     * @return array<string, mixed>
     */
    private function withEncodeThreads(array $segParams, int $concurrent): array
    {
        $threads = $this->segmentEncodeThreadsFor($concurrent);
        if ($threads !== null) {
            $segParams['encode_threads'] = $threads;
        }

        return $segParams;
    }

    /**
     * The per-launch libx264 thread budget: the CPU count split across the in-flight encodes,
     * clamped to [2, ceiling]. The floor of 2 keeps a crowded box from running one thread per
     * encode, and the ceiling is the configured `segment_encode_threads`. Null when the ceiling
     * is <= 0 (the runner default applies).
     *
     * @param int $concurrent Segment encodes in flight, including this one (N >= 1).
     */
    private function segmentEncodeThreadsFor(int $concurrent): ?int
    {
        $ceiling = $this->encodeThreadCeiling();
        if ($ceiling <= 0) {
            return null;
        }

        $cpus = $this->cpuCountProbe !== null
            ? (int) ($this->cpuCountProbe)()
            : EnvConfig::availableCpuCount();
        $share = intdiv($cpus, max(1, $concurrent));

        return min($ceiling, max(2, $share));
    }

    /**
     * The configured `segment_encode_threads` ceiling (the same key TranscodeServicesProvider
     * reads). A missing or non-integer value is 0, which disables the per-launch key.
     */
    private function encodeThreadCeiling(): int
    {
        if ($this->encodeThreadCeilingOverride !== null) {
            return $this->encodeThreadCeilingOverride;
        }

        $configured = \Phlix\Config\EffectiveConfig::file('ffmpeg')['segment_encode_threads'] ?? null;

        return is_int($configured) ? $configured : 0;
    }

    /**
     * Test seam: replace the per-launch liveness check the wait loop consults. Receives the
     * final segment path (the cancel key) and returns whether its encode is still alive.
     * Null restores the registry's read-only liveness, or "alive" when no registry is wired.
     *
     * @param (callable(string): bool)|null $probe Liveness check, or null for production.
     */
    public function setEncodeLivenessProbe(?callable $probe): void
    {
        $this->encodeLivenessProbe = $probe;
    }

    /**
     * Whether the wait loop for `$final` should stop polling early. True only when all of:
     * the grace since the wait began has elapsed, `$final` is still absent, the encode for
     * this cancel key is no longer alive, and no `.part-` marker for this segment remains.
     * Otherwise false, so polling continues exactly as before while the encode is alive.
     *
     * @param string $final       Final segment path.
     * @param int    $waitStartNs Monotonic ns at which this wait began.
     */
    private function encodeAbandoned(string $final, int $waitStartNs): bool
    {
        if ($this->nowNs() - $waitStartNs < self::SEGMENT_ABANDON_GRACE_NS) {
            return false;
        }
        if (is_file($final)) {
            return false;
        }
        if ($this->encodeAlive($final)) {
            return false;
        }

        return !$this->partMarkerExists($final);
    }

    /**
     * Liveness of the encode keyed by `$final`, as far as this worker can tell. The verdict is
     * "dead" only for an encode this worker launched (the registry tracks its key) and whose
     * process is gone. For any other key, including a piggyback on a sibling worker's launch,
     * the answer is "alive": this worker has no PID to check, and the `.part-` marker only
     * appears once ffmpeg opens its output, so an early exit there would be a premature 404.
     * Such a waiter keeps polling until the normal timeout. With no registry wired the answer is
     * "alive", which keeps the pre-existing wait behaviour.
     */
    private function encodeAlive(string $final): bool
    {
        if ($this->encodeLivenessProbe !== null) {
            return (bool) ($this->encodeLivenessProbe)($final);
        }
        if ($this->segmentRegistry === null || !$this->segmentRegistry->tracksKey($final)) {
            return true;
        }

        return $this->segmentRegistry->keyAlive($final);
    }

    /**
     * Whether an encode's `.part-<hex>` (or `.part-p<hex>`) marker exists beside `$final`.
     * Sidecars (`.i`, `.s0`, `.m3u8`, `.prog`) do not count: a reaped encode can leave them
     * behind, and they must not keep a dead wait alive.
     */
    private function partMarkerExists(string $final): bool
    {
        $hits = glob(self::globEscape($final) . '.part-*');
        if (!is_array($hits)) {
            return false;
        }
        foreach ($hits as $hit) {
            if (preg_match('/\.part-p?[0-9a-f]{8}$/', $hit) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Wire the per-worker segment-process registry the encode watchdog sweeps. Null
     * disables the watchdog (the request-driven sweep and the timer both stand down).
     */
    public function setSegmentProcessRegistry(?SegmentProcessRegistry $registry): void
    {
        $this->segmentRegistry = $registry;
        // The registry tells this manager when a reaped key is confirmed gone, which is when its
        // ledger slots are freed (see onSegmentKeySettled()).
        $registry?->setSettledCallback(
            fn (string $key, bool $confirmed) => $this->onSegmentKeySettled($key, $confirmed)
        );
    }

    /**
     * Inject the timer-add the watchdog arms through (tests use it to exercise the success path
     * outside Workerman). Null restores Workerman's `Timer::add`.
     *
     * @param (callable(int, callable): (int|false))|null $timerAdd Receives the period and the tick callback.
     */
    public function setWatchdogTimerAdd(?callable $timerAdd): void
    {
        $this->watchdogTimerAdd = $timerAdd;
    }

    /**
     * Run before every launch decision: arm the per-worker watchdog timer once, and
     * run a throttled sweep so slots held by stalled or over-age encodes are freed
     * even when no timer tick has fired yet. Cheap when there is nothing to reap.
     */
    private function watchdogTick(): void
    {
        $this->armEncodeWatchdog();

        if ($this->segmentRegistry === null) {
            return;
        }
        $now = $this->monotonicMs();
        if (
            $this->lastWatchdogSweepMs !== null
            && ($now - $this->lastWatchdogSweepMs) < self::ENCODE_WATCHDOG_REQUEST_SWEEP_MS
        ) {
            return;
        }
        $this->lastWatchdogSweepMs = $now;
        $this->segmentRegistry->sweep();
    }

    /**
     * Arm this worker's Workerman timer that sweeps the segment registry every
     * {@see self::ENCODE_WATCHDOG_TICK_SECONDS}, so a stalled encode is reaped even
     * when no request arrives. Armed once per worker; a failed attempt is retried on the
     * next watchdogTick(). Outside a Workerman runtime (CLI, unit tests) Timer::add()
     * throws on every attempt, and the request-driven sweep alone carries the watchdog.
     */
    private function armEncodeWatchdog(): void
    {
        if ($this->watchdogTimerId !== null || $this->segmentRegistry === null) {
            return;
        }

        $registry = $this->segmentRegistry;
        $logger = $this->logger;
        $timerAdd = $this->watchdogTimerAdd ?? [\Workerman\Timer::class, 'add'];
        try {
            $this->watchdogTimerId = (int) $timerAdd(
                self::ENCODE_WATCHDOG_TICK_SECONDS,
                static function () use ($registry, $logger): void {
                    try {
                        $registry->sweep();
                    } catch (\Throwable $e) {
                        // A watchdog failure must never stop the timer or reach the event loop.
                        $logger->warning('HLS encode watchdog sweep failed', ['exception' => $e->getMessage()]);
                    }
                },
            );
        } catch (\Throwable) {
            // Leave the id null, so the next watchdogTick() (every launch decision) tries again.
            // A 0 sentinel would latch the failure for the life of the worker, and escalation
            // would then depend only on the request-driven sweep.
        }
    }

    /**
     * True when a LIVE encode for exactly this segment exists in the shared tree,
     * whichever worker launched it. Scoped to this one job directory, so it costs a
     * single directory listing rather than a tree scan. Used to piggyback on a
     * sibling worker's in-flight encode instead of refusing the request with
     * SegmentBusyException (the in-worker dedup cannot see it: its snapshot is up to
     * one reconcile interval stale).
     *
     * "Live" means younger than {@see joinWindowSeconds()}. An encode launched by THIS
     * worker since its last start is reaped by its owner within the wall-clock cap, or
     * killed by the `timeout` wrapper, so an older temp from it is a corpse. An UNTRACKED
     * encode (launched before this worker's last restart or deploy) has no owner. It runs
     * up to the wrapper timeout (7200 s by default), so a LIVE untracked encode older than
     * the window also counts as dead here. A request at the cap then gets an immediate 503
     * instead of joining it. This is a known bound, listed in the open items of
     * {@see SegmentProcessRegistry}. Joining a corpse made the request wait the full poll
     * and then 404, where a refusal is an immediate 503. A corpse is also not purged here
     * (no side effect on the join path). The dead-temp purge in {@see inFlightSnapshot()} bounds
     * it, and the slot ledger's age expiry frees the slot of a corpse (see EncodeSlotLedger).
     *
     * @param string $final Absolute path of the target segment.
     */
    private function liveEncodeExistsFor(string $final): bool
    {
        $pattern = self::globEscape(dirname($final))
            . '/' . self::globEscape(basename($final)) . '.part-*';
        $hits = glob($pattern);
        if (!is_array($hits) || $hits === []) {
            return false;
        }

        // File mtimes are wall-clock by nature, so the age is taken against time(). An
        // hrtime cannot be stored in a file. The slack in joinWindowSeconds() absorbs a
        // clock step.
        $window = $this->joinWindowSeconds();
        $now = time();
        foreach ($hits as $hit) {
            // Only the `.part-<hex>` marker means an encode is running. Its siblings
            // (`.i`, `.s0`, `.m3u8`, `.prog`) are the same glob's hits. A sidecar outlives
            // its marker when a killed ffmpeg writes its trailer after the cleanup, so a
            // fresh sidecar must not make a dead encode look live.
            if (preg_match('/\.part-p?[0-9a-f]{8}$/', $hit) !== 1) {
                continue;
            }
            $mtime = @filemtime($hit);
            if ($mtime !== false && ($now - $mtime) <= $window) {
                return true;
            }
        }

        return false;
    }

    /**
     * The age in seconds up to which a temp still counts as a LIVE encode for a join.
     *
     * An encode this worker launched is reaped within the wall-clock cap by the watchdog,
     * or killed by the `timeout` wrapper, whichever comes first. An UNTRACKED encode (one
     * launched before this worker's last restart) is not in the watchdog. It is bounded
     * only by the wrapper, so a live untracked encode older than this window is treated as
     * dead. That is the open item noted in {@see SegmentProcessRegistry}. A temp older than
     * the window, plus a small slack for the sweep cadence and the SIGKILL grace, is treated
     * as dead. A wrapper timeout of 0 means none, so the cap alone applies.
     */
    private function joinWindowSeconds(): int
    {
        $wall = $this->segmentRegistry?->maxWallSeconds() ?? SegmentProcessRegistry::DEFAULT_MAX_WALL_SECONDS;
        $timeout = $this->ffmpeg->getTranscodeTimeout();
        $bound = $timeout > 0 ? min($wall, (float) $timeout) : $wall;

        return (int) ceil($bound) + self::SEGMENT_JOIN_SLACK_SECONDS;
    }

    /**
     * Bumps a job directory's mtime so the LRU sweep ({@see sweepSegmentCache()})
     * treats the session as recently active. Called whenever a segment is served
     * or launched, since serving a cached segment does not otherwise touch the dir.
     *
     * @param string $dir Job directory.
     */
    private function touchJobDir(string $dir): void
    {
        if (is_dir($dir)) {
            @touch($dir);
        }
    }

    /**
     * Reclaims on-demand segment directories to bound the segment cache.
     *
     * On-demand segments pile up in a shared (frequently tmpfs / RAM-backed)
     * directory with no natural lifecycle — the jobs are marked `completed` the
     * moment their VOD playlist is written, so nothing ever deletes their segments.
     * Left unchecked the directory grows until the filesystem fills and every encode
     * then fails with ENOSPC. This runs on the reaper tick and:
     *
     *   1. removes any job directory idle longer than {@see $cacheMaxAgeSeconds}
     *      (an abandoned session), then
     *   2. if the total is still over {@see $cacheMaxBytes}, evicts the
     *      least-recently-used directories — skipping any touched within
     *      {@see self::SEGMENT_CACHE_ACTIVE_WINDOW} so a live watch is never pulled
     *      out from under a viewer — until back under budget.
     *
     * Eviction is safe: {@see ensureSegment()} recreates a missing directory and
     * re-encodes on demand, and the sweep only ever touches paths under
     * {@see $segmentDir}.
     *
     * @return int Number of directories reclaimed.
     */
    public function sweepSegmentCache(): int
    {
        // Per-worker throttle: the 503 path (HlsController / DashController) and the
        // reaper timer both land here, so a 503 storm cannot re-walk the cache on every
        // request. At most one launch per SEGMENT_CACHE_SWEEP_INTERVAL_NS.
        $now = $this->nowNs();
        if (
            $this->lastCacheSweepNs !== null
            && ($now - $this->lastCacheSweepNs) < self::SEGMENT_CACHE_SWEEP_INTERVAL_NS
        ) {
            return 0;
        }
        $this->lastCacheSweepNs = $now;

        $sweepArgs = $this->sweepArgv();
        if ($this->launchSegmentCacheSweep($sweepArgs)) {
            return 0; // the walk runs in a detached, niced CLI process; the count is logged there
        }

        // Detached launch impossible here (exec unavailable): fall back to the in-process walk
        // so the cache is still bounded. This is the only path that walks on the event loop.
        $this->logger->warning('Detached segment-cache sweep could not start; sweeping in-process', [
            'segment_dir' => $this->segmentDir,
        ]);

        return $this->sweepSegmentCacheNow();
    }

    /**
     * Synchronous, in-process cache sweep. Walks and stats the whole segment cache on the
     * calling thread. Production goes through {@see sweepSegmentCache()}, which runs the same
     * walk detached. Kept public for the CLI, the fallback path and tests.
     *
     * @return int Number of directories reclaimed.
     */
    public function sweepSegmentCacheNow(): int
    {
        return self::sweepCacheTree(
            $this->segmentDir,
            $this->cacheMaxBytes,
            $this->cacheMaxAgeSeconds,
            $this->logger,
        );
    }

    /**
     * The effective cache budgets for configured values. A positive value is used as given. Any
     * other value falls back to the default, the same rule the constructor applies. The detached
     * CLI uses this too, so both paths read a bad budget the same way.
     *
     * @return array{0: int, 1: int} [max bytes, max age seconds]
     */
    public static function effectiveCacheBudgets(int $maxBytes, int $maxAgeSeconds): array
    {
        return [
            $maxBytes > 0 ? $maxBytes : self::SEGMENT_CACHE_MAX_BYTES,
            $maxAgeSeconds > 0 ? $maxAgeSeconds : self::SEGMENT_CACHE_MAX_AGE,
        ];
    }

    /**
     * The cache-sweep walk, free of instance state, so the detached CLI
     * (`scripts/sweep-segment-cache.php`) runs the identical logic. It needs only the
     * directory and the two budgets. It has no DB, container or registry dependency.
     *
     * Reclaims job directories: first any idle past `$cacheMaxAgeSeconds`, then the least
     * recently used (skipping those touched within the active window) until the total is
     * back under `$cacheMaxBytes`.
     *
     * @param string          $segmentDir       Segment cache root.
     * @param int             $cacheMaxBytes    Size budget.
     * @param int             $cacheMaxAgeSeconds Hard TTL for an idle job directory.
     * @param LoggerInterface $logger           Receives the one info line when anything is reclaimed.
     *
     * @return int Number of directories reclaimed.
     */
    public static function sweepCacheTree(
        string $segmentDir,
        int $cacheMaxBytes,
        int $cacheMaxAgeSeconds,
        LoggerInterface $logger,
    ): int {
        $dirs = glob(self::globEscape($segmentDir) . '/*', GLOB_ONLYDIR);
        if (!is_array($dirs) || $dirs === []) {
            return 0;
        }

        $now = time();
        $ageCutoff = $now - $cacheMaxAgeSeconds;
        $activeCutoff = $now - self::SEGMENT_CACHE_ACTIVE_WINDOW;

        /** @var list<array{path: string, mtime: int, size: int}> $entries */
        $entries = [];
        $totalBytes = 0;
        $reaped = 0;

        foreach ($dirs as $dir) {
            // A symlink in the cache root is never followed. filemtime(), dirSize() and the reclaim
            // would all resolve to its target, which may be another live job. The link is unlinked
            // as a link; its target is not touched.
            if (is_link($dir)) {
                $logger->warning('Segment cache sweep removed a symlink in the cache root', [
                    'entry' => $dir,
                ]);
                @unlink($dir);
                continue;
            }
            $mtime = @filemtime($dir);
            if ($mtime === false) {
                continue;
            }
            // 1) Hard TTL: an idle session past the age cutoff is abandoned.
            if ($mtime < $ageCutoff) {
                $reaped += self::removeJobDirUnder($segmentDir, $dir, $logger) ? 1 : 0;
                continue;
            }
            $size = self::dirSize($dir);
            $totalBytes += $size;
            $entries[] = ['path' => $dir, 'mtime' => $mtime, 'size' => $size];
        }

        // 2) Size budget: evict least-recently-used until under the ceiling,
        // never touching an actively-watched (recently-touched) session.
        if ($totalBytes > $cacheMaxBytes) {
            usort($entries, static fn(array $a, array $b): int => $a['mtime'] <=> $b['mtime']);
            foreach ($entries as $entry) {
                if ($totalBytes <= $cacheMaxBytes) {
                    break;
                }
                if ($entry['mtime'] >= $activeCutoff) {
                    continue; // live session — leave it alone
                }
                if (self::removeJobDirUnder($segmentDir, $entry['path'], $logger)) {
                    $totalBytes -= $entry['size'];
                    $reaped++;
                }
            }
        }

        if ($reaped > 0) {
            $logger->info('Swept on-demand segment cache', [
                'reclaimed_dirs' => $reaped,
                'remaining_bytes' => $totalBytes,
            ]);
        }

        return $reaped;
    }

    /**
     * The argv for the detached sweep: the script, then the segment dir and both budgets.
     *
     * @return list<string>
     */
    private function sweepArgv(): array
    {
        return [
            $this->sweepScript ?? dirname(__DIR__, 3) . '/scripts/sweep-segment-cache.php',
            $this->segmentDir,
            (string) $this->cacheMaxBytes,
            (string) $this->cacheMaxAgeSeconds,
        ];
    }

    /**
     * Starts the sweep CLI detached: `nice -n 19`, output to /dev/null, backgrounded, and not
     * waited on. The CLI takes a non-blocking flock on the segment dir's lock file, so
     * concurrent launches from several workers coalesce into one walk.
     *
     * @param list<string> $argv Script path followed by its arguments.
     *
     * @return bool True when the launch was accepted (the walk runs on its own).
     */
    private function launchSegmentCacheSweep(array $argv): bool
    {
        if ($this->sweepLauncher !== null) {
            return (bool) ($this->sweepLauncher)($argv);
        }
        if (!function_exists('exec')) {
            return false;
        }

        // exec()'s status is the status of the backgrounded shell, which is 0 even when the
        // binary is missing. So every file the detached process needs is checked up front, and
        // the launch is accepted only when the shell prints the background PID. The script
        // and the autoloader it requires (dirname(script, 2) . '/vendor/autoload.php', the same
        // path scripts/sweep-segment-cache.php requires) are both checked: a missing one makes
        // php exit 1 after the PID is already printed.
        $script = (string) ($argv[0] ?? '');
        if ($script === '' || !is_file($script) || !is_file(dirname($script, 2) . '/vendor/autoload.php')) {
            return false;
        }
        $nice = $this->resolveNiceBinary();
        if ($nice === null || !is_executable($nice)) {
            return false;
        }
        if (!is_file($this->phpBinary) || !is_executable($this->phpBinary)) {
            return false;
        }

        $parts = array_map('escapeshellarg', array_merge([$nice, '-n', '19', $this->phpBinary], $argv));
        // `& echo $!` prints the PID of the detached job. It is not waited on.
        $command = implode(' ', $parts) . ' >/dev/null 2>&1 & echo $!';
        if ($this->execSeam !== null) {
            [$status, $lines] = ($this->execSeam)($command);
        } else {
            $lines = [];
            $status = 1;
            exec($command, $lines, $status);
        }
        $pid = trim((string) ($lines[0] ?? ''));

        return $status === 0 && ctype_digit($pid) && (int) $pid > 0;
    }

    /**
     * The absolute path of `nice`, resolved once per worker: the PATH entries first, then the
     * usual system locations. Null when no candidate is an executable file.
     */
    private function resolveNiceBinary(): ?string
    {
        if (!$this->niceResolved) {
            $this->niceBinary = self::findExecutable('nice');
            $this->niceResolved = true;
        }

        return $this->niceBinary;
    }

    /**
     * The first executable file named `$name` on PATH, then in /usr/bin and /bin. A pure
     * is_executable walk, so it never forks.
     */
    private static function findExecutable(string $name): ?string
    {
        $path = getenv('PATH');
        $dirs = is_string($path) && $path !== '' ? explode(PATH_SEPARATOR, $path) : [];
        array_push($dirs, '/usr/bin', '/bin');
        foreach ($dirs as $dir) {
            if ($dir === '') {
                continue;
            }
            $candidate = rtrim($dir, '/') . '/' . $name;
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Test seam: set the `nice` binary the detached launch uses. A path that does not exist makes
     * the launch fail, which exercises the in-process fallback. Null restores the PATH lookup.
     *
     * @param string|null $path Absolute path to `nice`, or null for production.
     */
    public function setNiceBinary(?string $path): void
    {
        $this->niceBinary = $path;
        $this->niceResolved = $path !== null;
    }

    /**
     * Test seam: replace the detached sweep launch. Receives the argv (script path first) and
     * returns whether the launch was accepted. Null restores the real `nice`/`exec` launch.
     *
     * @param (callable(list<string>): bool)|null $launcher Launch hook, or null for production.
     */
    public function setSweepLauncher(?callable $launcher): void
    {
        $this->sweepLauncher = $launcher;
    }

    /**
     * Test seam: the sweep script the detached launch runs (its autoloader is derived from it).
     * A path that does not exist makes the launch refuse before any exec, which exercises the
     * in-process fallback. Null restores the shipped script.
     *
     * @param string|null $path Absolute path to the sweep script, or null for production.
     */
    public function setSweepScriptPath(?string $path): void
    {
        $this->sweepScript = $path;
    }

    /**
     * Test seam: replaces the shell exec of the detached launch. Receives the full command line
     * and returns [exit status, output lines], so a test can assert the argv shape without
     * spawning. Null restores the real exec().
     *
     * @param (callable(string): array{0: int, 1: list<string>})|null $exec Exec hook, or null.
     */
    public function setExecSeam(?callable $exec): void
    {
        $this->execSeam = $exec;
    }

    /**
     * Escapes a path for use as the literal part of a glob() pattern, so a `[`, `*`, `?`, `]` or
     * `\` in a directory name matches itself instead of a character class or wildcard.
     */
    private static function globEscape(string $path): string
    {
        return addcslashes($path, '*?[]\\');
    }

    /**
     * Total byte size of the files directly inside a job directory. A symlink counts as 0 bytes
     * and its target is never measured, so a link cannot inflate or deflate the size budget.
     *
     * @param string $dir Job directory.
     */
    private static function dirSize(string $dir): int
    {
        $files = glob(self::globEscape($dir) . '/*');
        if (!is_array($files)) {
            return 0;
        }
        $bytes = 0;
        foreach ($files as $file) {
            if (is_link($file)) {
                continue; // a link counts as 0 bytes: its target is not part of this job
            }
            $size = @filesize($file);
            if ($size !== false) {
                $bytes += $size;
            }
        }
        return $bytes;
    }

    /**
     * Ensure sufficient disk space exists before launching a segment encode.
     *
     * SV-1.9: When disk_free_space() on the segment cache filesystem falls below
     * {@see $minDiskSpaceBytes}, throws {@see SegmentCacheFullException} rather
     * than letting FFmpeg hit ENOSPC and cascade into silent 404s at the player.
     * The HLS controller catches this and triggers an opportunistic sweep so a
     * subsequent retry after the sweep may succeed.
     *
     * @throws SegmentCacheFullException When free space is below the threshold.
     */
    private function ensureDiskSpace(): void
    {
        $free = @disk_free_space($this->segmentDir);
        if ($free === false) {
            // Cannot determine free space — assume it's fine rather than
            // blocking the encode. The actual ENOSPC will surface in FFmpeg.
            $this->logger->warning('Unable to determine disk free space for segment cache', [
                'segment_dir' => $this->segmentDir,
            ]);
            return;
        }

        if ($free < $this->minDiskSpaceBytes) {
            $this->logger->warning('Segment cache filesystem low on space', [
                'segment_dir' => $this->segmentDir,
                'free_bytes' => $free,
                'threshold_bytes' => $this->minDiskSpaceBytes,
            ]);
            throw new SegmentCacheFullException(
                'Segment cache filesystem has insufficient free space: '
                . $free . ' bytes free, ' . $this->minDiskSpaceBytes . ' bytes required'
            );
        }
    }

    /**
     * Deletes a job directory and its contents. Tolerant of concurrent deletion by another worker.
     *
     * The leading is_link() guard is a defensive guard: it unlinks a symlinked job directory as a
     * link and never descends into it, so the target is untouched. Current callers never reach it,
     * because {@see sweepCacheTree()} unlinks a symlink in the cache root before calling here. It is
     * kept so that a future caller is safe by default. Containment is checked on REAL paths. A real
     * directory that resolves outside the cache root is skipped and logged, and nothing under it is
     * touched. Inside a job directory, every symbolic link is unlinked as a link and never followed,
     * whether it dangles, resolves outside the root, or resolves inside it; only the link is removed,
     * so its target survives and the directory can still be reclaimed. Any other entry whose real path
     * is not inside the root is skipped and logged, and the directory then stays.
     *
     * Residual race: each check and the unlink()/rmdir() that acts on it are separate calls, so a path
     * swapped in between (a directory component replaced by a symlink, for instance) can redirect the
     * act. Exploiting that requires write access to the cache root, which already permits deleting
     * cache contents.
     *
     * @param string          $segmentDir Segment cache root.
     * @param string          $dir        Job directory to remove.
     * @param LoggerInterface $logger     Receives a warning for each entry that is skipped.
     *
     * @return bool True if the directory was removed.
     */
    private static function removeJobDirUnder(string $segmentDir, string $dir, LoggerInterface $logger): bool
    {
        if (is_link($dir)) {
            // A symlinked job directory is unlinked as a link and never descended into, so the
            // directory it points at (possibly another live job) is not emptied or removed.
            $logger->warning('Segment cache sweep removed a symlinked job entry', [
                'entry' => $dir,
            ]);
            @unlink($dir);

            return false;
        }

        $root = realpath($segmentDir);
        $real = realpath($dir);
        $prefix = $root === false ? null : $root . DIRECTORY_SEPARATOR;
        if ($prefix === null || $real === false || !str_starts_with($real, $prefix)) {
            $logger->warning('Segment cache sweep skipped a directory outside the cache root', [
                'segment_dir' => $segmentDir,
                'dir' => $dir,
            ]);

            return false;
        }

        $files = glob(self::globEscape($real) . '/*');
        if (is_array($files)) {
            foreach ($files as $file) {
                if (is_link($file)) {
                    // A link is removed as a link only: unlink() never follows it, so its target is
                    // never touched, whether the target is outside the root, missing, or inside.
                    // Removing it here is what lets a dangling link stop blocking the directory.
                    $target = realpath($file);
                    if ($target === false || !str_starts_with($target, $prefix)) {
                        $logger->warning('Segment cache sweep removed a dangling or outside-root link', [
                            'entry' => $file,
                        ]);
                    }
                    @unlink($file);
                    continue;
                }
                $target = realpath($file);
                if ($target === false || !str_starts_with($target, $prefix)) {
                    $logger->warning('Segment cache sweep skipped an entry that resolves outside the cache root', [
                        'entry' => $file,
                    ]);
                    continue; // leave it alone; the directory then stays because it is not empty
                }
                @unlink($file);
            }
        }

        return @rmdir($real);
    }

    /**
     * The on-demand segment filename for a variant + zero-based index.
     *
     * Legacy single-variant jobs (`$variantId === null`) use the unprefixed
     * `seg-00042.ts` — byte-identical to pre-A5. Multi-variant jobs prefix the
     * Rendition id: `seg-v1080p-00042.ts`. Segments stay FLAT in the job dir (no
     * `v{id}/` subdirectory): the `/hls/{job_id}/{file}` route's `{file}` placeholder
     * is `[^/]+`, so a nested path would never match.
     *
     * P3B-S3 audio-only segments: `seg-a{audioIndex}-NNNNN.ts` (e.g. `seg-a0-00042.ts`).
     * When both `$variantId` and `$audioId` are set, produces video+audio muxed
     * segment (the standard ABR case). When only `$audioId` is set, produces an
     * audio-only segment for the multi-audio HLS path.
     *
     * S56 adds the container: the stems are unchanged, only the extension moves
     * (`.ts` → `.m4s`) when the job was created with `transcoding.segment_format
     * = fmp4`. Keeping the stems identical is what lets ONE segment set serve
     * both HLS (S57) and DASH (S58).
     *
     * @param string|null $variantId Rendition id (e.g. `1080p`, `original`) or null (legacy).
     * @param int         $index     Zero-based segment index.
     * @param string|null $audioId   Audio group id (e.g. `a0`) for audio-only segments (P3B-S3).
     * @param string      $format    `mpegts` or `fmp4` (S56). The parameter default is
     *                               `mpegts` — a statement about a job whose container was
     *                               never stamped, NOT about the shipped default, which S60
     *                               moved to `fmp4`. Every production caller passes it
     *                               explicitly, each time from the JOB's own resolution.
     */
    private static function segmentFileName(
        ?string $variantId,
        int $index,
        ?string $audioId = null,
        string $format = EncodeSettings::FORMAT_MPEGTS
    ): string {
        $ext = self::segmentExtension($format);

        if ($variantId === null && $audioId === null) {
            return sprintf('seg-%05d.%s', $index, $ext);
        }

        // P3B-S3: audio-only segment when a variantId is not set but audioId is.
        if ($variantId === null && $audioId !== null) {
            return sprintf('seg-%s-%05d.%s', $audioId, $index, $ext);
        }

        // Standard video+audio variant segment.
        return sprintf('seg-v%s-%05d.%s', $variantId, $index, $ext);
    }

    /**
     * The CMAF init-segment filename for a variant or audio rendition (S56).
     *
     * One init per rendition, shared by every one of its media segments — it is
     * what `#EXT-X-MAP:URI=` (S57) and `SegmentTemplate@initialization` (S58)
     * will point at. Mirrors {@see self::segmentFileName()}'s three shapes so a
     * legacy single-variant job gets a bare `init.m4s`.
     *
     * Only ever meaningful on the fMP4 branch: an MPEG-TS segment is
     * self-contained and has no init.
     *
     * @param string|null $variantId Rendition id, or null (legacy / audio-only).
     * @param string|null $audioId   Audio group id (e.g. `a0`), or null.
     *
     * @since S56
     */
    private static function initSegmentFileName(?string $variantId, ?string $audioId = null): string
    {
        if ($variantId === null && $audioId === null) {
            return 'init.m4s';
        }
        if ($variantId === null) {
            return sprintf('init-%s.m4s', $audioId);
        }

        return sprintf('init-v%s.m4s', $variantId);
    }

    /**
     * Filename extension for an on-demand segment container. Anything other
     * than the fMP4 sentinel degrades to the shipped `.ts`, so a corrupted or
     * hand-edited `segment_params` can never invent a third naming scheme.
     *
     * @since S56
     */
    private static function segmentExtension(string $format): string
    {
        return $format === EncodeSettings::FORMAT_FMP4 ? 'm4s' : 'ts';
    }

    /**
     * The container a JOB was created with, read from its persisted
     * `segment_params` — deliberately NOT from the live setting.
     *
     * A job's playlists, its already-cached segments and its directory are all
     * committed to one container at creation time. Reading the live setting per
     * segment instead would mean an admin flipping `transcoding.segment_format`
     * mid-playback silently changed the filename an in-progress job produces,
     * 404ing every subsequent segment for viewers already on it. The flip is
     * instead handled at the job-key level: it changes
     * {@see EncodeSettings::fingerprint()}, so the NEXT `ensureHlsJob()` gets a
     * different key, a fresh job id and a fresh directory.
     *
     * ⚠ **The absent-key answer is the LITERAL `mpegts`, not
     * {@see EncodeSettings::DEFAULT_SEGMENT_FORMAT}** (S60). It used to be the
     * constant, which was indistinguishable while the constant WAS `mpegts`.
     * The two are not the same claim: this method answers "what container is
     * already on disk for this job?", and every job created before S60 persisted
     * `segment_params` with no `segment_format` key at all — because
     * {@see computeSegmentParams()} only ever writes the key for `fmp4`. Reading
     * the absence through the constant would have re-labelled every one of those
     * `.ts` job directories as fMP4 on the deploy that flipped it: their
     * playlists would regenerate naming `.m4s` (via {@see segmentFormatOfRow()}),
     * and every `.ts` request from a player already mid-session would burn an
     * encode and then 404. `mpegts` here is a statement about persisted DATA and
     * must never track the live default again.
     *
     * @param array<string, mixed> $segParams Resolved params for this segment.
     *
     * @return string `mpegts` or `fmp4`.
     *
     * @since S56
     */
    private static function segmentFormatOf(array $segParams): string
    {
        return ($segParams['segment_format'] ?? null) === EncodeSettings::FORMAT_FMP4
            ? EncodeSettings::FORMAT_FMP4
            : EncodeSettings::FORMAT_MPEGTS;
    }

    /**
     * Merges the JOB's persisted segment container into a freshly-rebuilt
     * `$segParams`.
     *
     * The exact SV-3.3 landmine this codebase keeps hitting: `$segParams`
     * reaches {@see produceSegment()} by three different routes and only ONE of
     * them (the legacy single-variant path) is the persisted `segment_params`
     * array itself. {@see segmentParamsForRendition()} rebuilds params from the
     * ABR ladder and {@see produceAudioSegment()} builds a fresh array — neither
     * carries a job-level setting unless it is merged back in, exactly as
     * {@see applyToneMap()}, {@see applySubtitleBurnIn()} and
     * {@see applyLoudnorm()} already do. Wiring only one site would produce
     * `.m4s` video segments beside `.ts` audio segments in one job.
     *
     * ⚠ S60 inverted this. Until the flip the merge was inert for every job at the
     * shipped default, which is what kept the params array byte-identical to
     * pre-S56. `fmp4` is the default now, so the merge FIRES for a job created at
     * the default and is inert only for the two populations that hold `.ts` bytes:
     * jobs created before S60, and jobs created under the `mpegts` rollback.
     *
     * @param array<string, mixed> $row       The transcode_jobs row.
     * @param array<string, mixed> $segParams Segment params to augment.
     *
     * @return array<string, mixed> `$segParams`, with `segment_format` when the job has one.
     *
     * @since S56
     */
    private function applySegmentFormat(array $row, array $segParams): array
    {
        if (self::segmentFormatOfRow($row) === EncodeSettings::FORMAT_FMP4) {
            $segParams['segment_format'] = EncodeSettings::FORMAT_FMP4;
        }

        return $segParams;
    }

    /**
     * The container a JOB was created with, read straight off its
     * `transcode_jobs` row.
     *
     * The row-level peer of {@see segmentFormatOf()}, for the two callers that
     * hold a row rather than a resolved `$segParams` array — S57's playlist
     * regeneration ({@see ensurePlaylistRegenerated()}) and
     * {@see applySegmentFormat()}. Both must agree with the per-segment
     * resolution or a regenerated playlist would advertise one container while
     * the producer wrote the other, so they share this ONE decode of the
     * persisted JSON rather than each parsing it their own way.
     *
     * Anything unparseable degrades to MPEG-TS, matching
     * {@see segmentExtension()}: a corrupt `segment_params` can never invent a
     * third naming scheme, and it must not be read as a flip either — see the
     * S60 paragraph on {@see segmentFormatOf()} for why the literal, and not
     * {@see EncodeSettings::DEFAULT_SEGMENT_FORMAT}, is the right answer here.
     *
     * @param array<string, mixed> $row The transcode_jobs row.
     *
     * @return string `mpegts` or `fmp4`.
     *
     * @since S57
     */
    private static function segmentFormatOfRow(array $row): string
    {
        $raw = $row['segment_params'] ?? null;
        if (!is_string($raw) || $raw === '') {
            return EncodeSettings::FORMAT_MPEGTS;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return EncodeSettings::FORMAT_MPEGTS;
        }

        // The VALUE is lifted here; the DECISION stays in segmentFormatOf(), so
        // there is still exactly one place that says what counts as `fmp4`.
        return self::segmentFormatOf(['segment_format' => $decoded['segment_format'] ?? null]);
    }

    /**
     * Extracts the source duration (seconds) from a raw ffprobe result.
     *
     * @param array<string, mixed> $probe Raw ffprobe result (expects format.duration).
     *
     * @return float Duration in seconds, or 0.0 when not determinable.
     */
    private function probedDurationSeconds(array $probe): float
    {
        $format = is_array($probe['format'] ?? null) ? $probe['format'] : [];
        $raw = $format['duration'] ?? null;
        return is_numeric($raw) ? (float) $raw : 0.0;
    }

    /**
     * Computes the per-segment encode parameters for an on-demand HLS job.
     *
     * Starts from {@see self::computeHlsParams()} but forces a real encode: on-demand
     * segments cannot stream-copy (a copy can't force a keyframe at each segment
     * boundary), so a `'copy'` decision is upgraded to a browser-safe H.264 / AAC
     * encode. The variant_width/height/bandwidth descriptors are preserved for the
     * master playlist.
     *
     * @param array<string, mixed>                 $probe             Raw ffprobe result.
     * @param string                                $profileName       Device profile name.
     * @param \Phlix\Media\Streaming\ClientCapabilities|null $clientCapabilities SV-3.3
     *                                                                           Client decoder capabilities.
     * @param int|null                              $subtitleBurnInIndex SV-1.6 job-level burn-in
     *                                                                    toggle (per-type text-track
     *                                                                    ordinal), or null to disable.
     * @param bool                                  $forceSubtitleBurnIn SV-1.6 force flag (carried
     *                                                                    through for parity with
     *                                                                    {@see \Phlix\Media\Streaming\StreamManager::getSubtitleBurnInConfig()};
     *                                                                    not yet consumed by the
     *                                                                    encode path itself).
     * @param array<string, mixed>|null             $persistedColorMeta SV-1.1(a) persisted video-stream
     *                                                                   color metadata (migration 073),
     *                                                                   or null to derive HDR from the
     *                                                                   live probe.
     *
     * @return array<string, mixed> Parameters for {@see FfmpegRunner::buildSegmentCommand()}.
     */
    private function computeSegmentParams(
        array $probe,
        string $profileName,
        ?\Phlix\Media\Streaming\ClientCapabilities $clientCapabilities = null,
        ?int $subtitleBurnInIndex = null,
        bool $forceSubtitleBurnIn = false,
        ?array $persistedColorMeta = null
    ): array {
        $params = $this->computeHlsParams($probe, $profileName, $clientCapabilities, $persistedColorMeta);

        if (($params['video_codec'] ?? null) === 'copy') {
            $params['video_codec'] = 'libx264';
            $params['preset'] = is_string($params['preset'] ?? null)
                ? $params['preset']
                : $this->encodeSettings->preset();
            $params['crf'] = is_numeric($params['crf'] ?? null)
                ? (int) $params['crf']
                : $this->encodeSettings->crfH264();
            $params['pix_fmt'] = 'yuv420p';
            $params['profile'] = 'high';
            $params['level'] = '4.1';
        }
        if (($params['audio_codec'] ?? null) === 'copy') {
            $params['audio_codec'] = 'aac';
            $params['audio_bitrate'] = is_string($params['audio_bitrate'] ?? null)
                ? $params['audio_bitrate']
                : $this->encodeSettings->audioBitrate();
        }

        // SV-3.3(1B): thread the configured loudness-normalization target (if any)
        // into the base params. This array is persisted verbatim to segment_params
        // and read straight back by the LEGACY single-variant ensureSegment() path,
        // so populating it here is what puts `-af "loudnorm=…"` on that path's audio
        // re-encode (the copy→aac upgrade above guarantees a real encode to filter).
        // Inert (null) by default → byte-identical to pre-SV-3.3.
        $params = $this->applyLoudnorm($params);

        // S56: stamp the container the job is being CREATED with, so every later
        // segment of this job resolves its filename from the job rather than from
        // the live setting (see segmentFormatOf()).
        //
        // ⚠ S60 INVERTED WHICH SIDE IS STAMPED. This comment used to read "written
        // only when the flag is on, so at the shipped default the persisted JSON is
        // unchanged" — true while the default was `mpegts`, and now false in the
        // one direction that matters. `fmp4` IS the shipped default, so every job
        // created from here on DOES carry the key, and only two populations lack
        // it: jobs created before S60, and jobs created under the `mpegts`
        // rollback. Both hold `.ts` bytes on disk.
        //
        // ⚠ Therefore "no `segment_format` key" must NEVER be read as "the shipped
        // default". segmentFormatOf() resolves the absence to the LITERAL
        // `FORMAT_MPEGTS` for exactly that reason (see its docblock): resolving it
        // through DEFAULT_SEGMENT_FORMAT would have re-labelled every pre-S60 `.ts`
        // directory as fMP4 on the deploy that flipped the default, regenerating
        // its playlists as `.m4s` and 404ing every mid-session player.
        if ($this->encodeSettings->segmentFormat() === EncodeSettings::FORMAT_FMP4) {
            $params['segment_format'] = EncodeSettings::FORMAT_FMP4;
        }

        // SV-1.1(b): when computeHlsParams() flagged this item as needing HDR
        // tone-mapping, resolve the tone-map filter STRING once — here, from the
        // SAME probe/color metadata the require_hdr_tone_map flag was derived from
        // — and thread it through segment_params. FfmpegRunner::buildSegmentCommand
        // / buildHwaccelSegmentCommand then use the threaded string directly, so
        // NO per-segment probe()/needsToneMapping()/getToneMappingProfile()
        // re-derive runs (killing the per-segment ffprobe storm). The string is
        // resolved with the FINAL video codec (post copy→libx264 upgrade above) so
        // it is byte-identical to what the per-segment fallback would emit. When it
        // cannot be resolved (e.g. tone_mapping_mode='none'), the flag alone rides
        // through and the builders fall back to the legacy per-segment path.
        if (($params['require_hdr_tone_map'] ?? false) === true) {
            $videoCodec = FfmpegRunner::paramString($params, 'video_codec') ?? 'libx264';
            // SV-1.1(a): when the decision was sourced from the persisted columns,
            // resolve the filter STRING from the SAME column-sourced color metadata
            // (0 probes) — byte-identical to the probe-derived string for the same
            // file, since the graph is decided by isHdr + config + codec, not by the
            // specific color values. Otherwise (pre-073 / un-rescanned) resolve from
            // the in-hand probe exactly as sub-step (b) did.
            $toneMapFilter = $persistedColorMeta !== null
                ? $this->ffmpeg->resolveToneMapFilterFromColorMeta($persistedColorMeta, $videoCodec)
                : $this->ffmpeg->resolveToneMapFilterFromProbe($probe, $videoCodec);
            if (is_string($toneMapFilter) && $toneMapFilter !== '') {
                $params['tone_map_filter'] = $toneMapFilter;
            }
        }

        // SV-1.6: persisted job-level (not per-rendition) burn-in toggle. Every
        // rendition's segParams gets this merged back in by
        // {@see subtitleBurnInFromRow()} at segment-production time (both the
        // legacy single-variant path, which reuses this array directly, and the
        // multi-variant/ABR path, which otherwise rebuilds segParams fresh
        // per-rendition and would silently drop it).
        $params['subtitle_burn_in_index'] = $subtitleBurnInIndex;
        $params['force_subtitle_burn_in'] = $forceSubtitleBurnIn;

        return $params;
    }

    /**
     * Writes the complete VOD master + media playlists for an on-demand HLS job.
     *
     * All are static: each media playlist lists every segment with its EXTINF,
     * `EXT-X-PLAYLIST-TYPE:VOD`, and a closing `EXT-X-ENDLIST`, so the player knows
     * the true duration and full seekable range immediately. Segments themselves are
     * produced on demand per variant.
     *
     * Multi-variant path (A5+): `$variants` is the highest-first list from
     * {@see \Phlix\Media\Streaming\LadderResult::streamVariants()} — one
     * `media_v{id}.m3u8` per variant (segment TIMING is IDENTICAL across variants;
     * only the encode target differs) plus its Fix A′′ mini-master index
     * `media_v{id}_master.m3u8`, and a master listing the ABR-SWITCHABLE
     * subset of them ({@see switchableVariants()}: every variant except a copy and
     * except a transcode `original` that duplicates the top rung — both of which
     * still get their own playlist for explicit selection). Legacy path
     * (`$variants === null`): the single-variant `master.m3u8` + `media_0.m3u8`
     * write, byte-identical to pre-A5.
     *
     * Multi-audio path (P3B-S3): when `$audioTracks` is non-empty, emits ALL
     * `#EXT-X-MEDIA:TYPE=AUDIO` renditions under ONE shared `GROUP-ID="aud"` in
     * the master (NAME/LANGUAGE/DEFAULT/AUTOSELECT per track), writes one
     * audio-only playlist per track keyed on its AUDIO-RELATIVE index
     * (`media_a0.m3u8` = first audio stream), and ties every video variant to
     * the shared group via `AUDIO="aud"` on each `#EXT-X-STREAM-INF`. Fix A′′
     * (2026-11-06, superseding Fix 3's same-day in-rung emit): the writer also
     * emits a per-rung mini-master index `media_v{id}_master.m3u8` for EVERY
     * video rung — the master's exact shape restricted to that one variant —
     * because a direct rung load (the pinned-'Original'/quality path; copy
     * rungs never appear in the master at all) can only discover the group
     * through a MASTER-parsed document: hls.js 1.7.4's media-playlist parser
     * has no `EXT-X-MEDIA` case at all. The index and the master share
     * {@see audioGroupRenditionLines()}, so the two views of the group cannot
     * drift. The bare VIDEO and audio-only playlists carry NO group lines and
     * keep their pre-Fix-3 bytes for every job shape.
     *
     * fMP4 path (S57): `$segmentFormat` selects the container flavour, and the
     * branch is INSIDE the builders rather than at a call site — this method has
     * two callers (job creation and {@see ensurePlaylistRegenerated()}), and a
     * regeneration that emitted the other flavour would 404 an evicted job for
     * the rest of its life. The container is always the JOB's
     * ({@see segmentFormatOf()} / {@see segmentFormatOfRow()}), never
     * {@see EncodeSettings::segmentFormat()}: reading the live setting here
     * would let an admin flipping it mid-playback rewrite a running job's
     * playlists to name segments it will never produce.
     *
     * ⚠ With `fmp4` the resulting playlists name files the HLS serve path still
     * rejects — `HlsController::serveFile()` matches only `\.ts$` — so a flagged
     * job is playlist-correct and segment-correct but still 404s end to end
     * until S59 routes `.m4s`. See {@see buildMediaPlaylist()}.
     *
     * @param string                           $dir         Job directory.
     * @param float                            $duration    Source duration in seconds.
     * @param int                              $segSeconds  Target segment (EXTINF) length in seconds.
     * @param int|null                         $width       Variant pixel width (master RESOLUTION), or null.
     * @param int|null                         $height      Variant pixel height, or null.
     * @param int|null                         $bandwidth   Variant nominal bandwidth (master BANDWIDTH), or null.
     * @param list<Rendition>|null             $variants    Multi-variant list (highest-first), or null for legacy.
     * @param list<array{
     *     index:int, stream_index:int, language:string, label:string, default:bool, codec:string
     * }>|null $audioTracks Audio-track descriptors ({@see buildAudioTrackDescriptors()}),
     *     or null when the source has only one audio track.
     * @param string $segmentFormat The JOB's container ({@see segmentFormatOf()} /
     *     {@see segmentFormatOfRow()}) — NEVER {@see EncodeSettings::segmentFormat()},
     *     see the S57 note above.
     * @param int|null $sourceAudioStreamCount The count of SOURCE audio streams
     *     persisted in the ladder JSON (`audio_stream_count`, both production
     *     callers) — see the AUDIO-DECLARATION law below. Null (legacy rows
     *     written before the law) leaves every byte exactly as it was.
     */
    private function writeVodPlaylists(
        string $dir,
        float $duration,
        int $segSeconds,
        ?int $width,
        ?int $height,
        ?int $bandwidth,
        ?array $variants = null,
        ?array $audioTracks = null,
        string $segmentFormat = EncodeSettings::FORMAT_MPEGTS,
        ?int $sourceAudioStreamCount = null
    ): void {
        if ($variants === null) {
            // Legacy single-variant path (BC for pre-A5 jobs / callers).
            file_put_contents(
                "{$dir}/master.m3u8",
                $this->buildMasterPlaylist($width, $height, $bandwidth, $segmentFormat)
            );
            file_put_contents(
                "{$dir}/media_0.m3u8",
                $this->buildMediaPlaylist($duration, $segSeconds, null, $segmentFormat)
            );
            $this->writeVodMpd($dir, $duration, $segSeconds, $width, $height, $bandwidth, null, null, $segmentFormat);
            return;
        }

        // P3B-S3 multi-audio: emit audio groups + audio-only playlists when available.
        $hasMultiAudio = is_array($audioTracks) && count($audioTracks) > 1;
        // Fix A′′: ONE group decision feeds all renderers (master, the per-rung
        // mini-master indexes, MPD), so what an index advertises and what the
        // master advertises cannot disagree by construction.
        $audioGroup = $hasMultiAudio ? $audioTracks : null;

        // AUDIO-DECLARATION law (2026-11-06): with no shared group, the rung
        // segments are audio's only possible home — and for a source with ZERO
        // audio streams they carry none (`-map 0:a:0?` is optional by design).
        // Such a job must stop advertising `mp4a.40.2`: the client contract
        // reads CODECS as "this media has an audio track" (phlix-ui 3174b805's
        // codecStringCarriesAudio → a synthesized single 'Original' entry), and
        // a phantom declaration renders a track that can never play. ONE flag
        // gates the master AND every mini-master (same builder, same call
        // decision) so the two views can never disagree about silence either.
        $declareSilentVideo = $audioGroup === null && $sourceAudioStreamCount === 0;

        // SV-4.6: restrict the master's switchable ABR set — see switchableVariants().
        $switchableVariants = self::switchableVariants($variants);

        // S58: the MPD gets the switchable set BEFORE the degenerate fallback
        // below, so it stays empty when nothing is ABR-safe. HLS must remain
        // playable at any cost and therefore falls back; DASH would have to
        // claim `segmentAlignment="true"` over stream-copy segments that do not
        // align, so it declines to publish instead. See writeVodMpd().
        $mpdVariants = $switchableVariants;

        // Degenerate case: if NOTHING is switchable, fall back to all variants
        // (shouldn't happen in practice — AbrLadder always emits ≥1 transcode rung
        // that is neither a copy nor the original).
        if ($switchableVariants === []) {
            $switchableVariants = $variants;
        }

        $masterPlaylist = $this->buildMultiVariantMaster(
            $switchableVariants,
            $audioGroup,
            $segmentFormat,
            $declareSilentVideo
        );
        file_put_contents("{$dir}/master.m3u8", $masterPlaylist);

        // Write audio-only playlists first (referenced by the video playlists).
        if ($hasMultiAudio) {
            foreach ($audioTracks as $track) {
                $audioId = 'a' . $track['index'];
                file_put_contents(
                    "{$dir}/media_{$audioId}.m3u8",
                    $this->buildAudioMediaPlaylist($duration, $segSeconds, $audioId, $segmentFormat)
                );
            }
        }

        // Write one media playlist per video variant — plus ONE mini-master
        // INDEX per rung (Fix A′′, 2026-11-06, superseding Fix 3's in-rung
        // emit). The rung playlist keeps its original no-group bytes: hls.js
        // parses media playlists with NO `#EXT-X-MEDIA` handling at all, so
        // Fix 3's lines sat there inert (proven live: rung-direct playback
        // stayed silent with them emitted). Sound for a DIRECT rung load is
        // discoverable only from a master-shaped document — the index is
        // exactly `buildMultiVariantMaster()` over a one-rung set: single
        // level (no-op for ABR), the identical `aud` group when the job has
        // one, and this rung as its only URI. ALWAYS emitted: with no group
        // (single-audio/muxed) it is a legal one-variant master, so the
        // client needs one uniform `media_v{id}_master.m3u8` rule for both
        // shapes. The copy-'original' rung withheld from the master by
        // SV-4.6 gets one too — it is precisely the rung whose pinned direct
        // load caused the silence.
        foreach ($variants as $variant) {
            file_put_contents(
                "{$dir}/media_v{$variant->id}.m3u8",
                $this->buildMediaPlaylist($duration, $segSeconds, $variant->id, $segmentFormat)
            );
            file_put_contents(
                "{$dir}/media_v{$variant->id}_master.m3u8",
                $this->buildMultiVariantMaster([$variant], $audioGroup, $segmentFormat, $declareSilentVideo)
            );
        }

        // S58: the DASH view of the SAME files, from the SAME arguments. See
        // writeVodMpd() for why it lives inside the writer rather than beside
        // the writer's two call sites.
        $this->writeVodMpd(
            $dir,
            $duration,
            $segSeconds,
            $width,
            $height,
            $bandwidth,
            $mpdVariants,
            $audioGroup,
            $segmentFormat,
            $sourceAudioStreamCount
        );
    }

    /**
     * S58 — publishes the VOD DASH manifest (`manifest.mpd`) for a job, when the
     * job's container makes one possible.
     *
     * **Why here.** `writeVodPlaylists()` has two production callers
     * ({@see ensureHlsJob()} at job creation and
     * {@see ensurePlaylistRegenerated()} after an LRU eviction) and S57 put the
     * container branch INSIDE the writer for exactly this reason: a manifest
     * written at one call site and not the other, or written from
     * independently-recomputed arguments, is a manifest that can disagree with
     * the playlists over the same bytes. Everything below is derived from the
     * arguments the playlists were just built from — the same `$duration`, the
     * same `$segSeconds`, the same `$switchableVariants` the master advertises,
     * the same audio descriptors — so the two views cannot diverge without the
     * playlists diverging too.
     *
     * **Only fMP4.** DASH carries ISO-BMFF segments; an MPEG-TS job's
     * `seg-v720p-00000.ts` files have no `SegmentTemplate` expression at all and
     * no init segment to point `@initialization` at. So this method writes NOTHING
     * for an MPEG-TS job — such a directory is byte-for-byte what it was before
     * S58, with no `manifest.mpd` in it. ⚠ S60 inverted which case that is: until
     * the flip it was the shipped default and the manifest was the exception; the
     * default is `fmp4` now, so every default job publishes one and the empty case
     * is the `mpegts` rollback (and every pre-S60 job).
     *
     * **Only ABR-switchable renditions.** The Representation set is exactly the
     * master playlist's `#EXT-X-STREAM-INF` level set
     * ({@see switchableVariants()}), which already withholds every stream-COPY
     * rendition. That is not a convenience: `@segmentAlignment="true"` and a
     * shared `SegmentTemplate@duration` are only true of encodes that force an
     * IDR at each nominal boundary, and a `-c copy` rendition drifts to the
     * nearest SOURCE GOP instead. Unlike the master playlist, which falls back
     * to the full variant list when nothing is switchable (HLS must remain
     * playable), a degenerate ladder here yields NO manifest — a DASH client has
     * no way to be told "these boundaries are approximate", so an absent
     * manifest is strictly better than a lying one.
     *
     * ✅ **The files this manifest names are servable.** S59 gave
     * `DashController::serveFile()` its on-demand trigger and S310 gave
     * `HlsController::serveFile()` the matching `.m4s` arms; both now route
     * through the shared
     * {@see \Phlix\Server\Http\Controllers\SegmentRequestParser}, so every
     * reference in this manifest — and every reference in the sibling HLS
     * playlists over the SAME segment files — produces on demand and serves.
     * ✅ **S60 shipped the flip**: `fmp4` is the default
     * ({@see EncodeSettings::DEFAULT_SEGMENT_FORMAT} +
     * `config/transcoding.php`), carried by the {@see self::JOB_KEY_VERSION}
     * `v9` → `v10` bump that flip required. So this method now writes a manifest
     * for every job an untouched install creates, and writes nothing only for an
     * `mpegts` job (the rollback, and every pre-S60 job). The client verification
     * that accompanied the flip was hls.js through the real HLS route (S315) and a
     * real DASH client over this manifest (S58); the native clients (Roku, Tizen,
     * iOS, Android) were not exercised by it.
     *
     * Failure is swallowed and logged: the manifest is an addition to a job
     * whose HLS deliverable is already written, and DASH has no client in this
     * product today, so an MPD bug must never be able to fail job creation.
     *
     * @param string                              $dir            Job directory.
     * @param float                               $duration       Source duration in seconds.
     * @param int                                 $segSeconds     Target segment length in seconds.
     * @param int|null                            $width          Legacy single-variant width.
     * @param int|null                            $height         Legacy single-variant height.
     * @param int|null                            $bandwidth      Legacy single-variant bandwidth (bps).
     * @param list<Rendition>|null                $variants       ABR-switchable variants, or null for legacy.
     * @param list<array<string, mixed>>|null     $audioTracks    Audio descriptors when the job has an audio group.
     * @param string                              $segmentFormat  The job's container (`mpegts` | `fmp4`).
     * @param int|null                            $sourceAudioStreamCount AUDIO-DECLARATION law — see
     *     {@see writeVodPlaylists()}; null (legacy) keeps every byte as it was.
     *
     * @since S58
     */
    private function writeVodMpd(
        string $dir,
        float $duration,
        int $segSeconds,
        ?int $width,
        ?int $height,
        ?int $bandwidth,
        ?array $variants,
        ?array $audioTracks,
        string $segmentFormat,
        ?int $sourceAudioStreamCount = null
    ): void {
        if ($segmentFormat !== EncodeSettings::FORMAT_FMP4) {
            return;
        }

        try {
            $sets = $this->buildMpdAdaptationSets(
                $segSeconds,
                $width,
                $height,
                $bandwidth,
                $variants,
                $audioTracks,
                $sourceAudioStreamCount
            );
            if ($sets === []) {
                $this->logger->warning('No DASH adaptation set could be built; manifest.mpd not written', [
                    'dir' => $dir,
                ]);
                return;
            }

            // The job directory is named for the job id at both call sites
            // (ensureHlsJob() creates `{$segmentDir}/{$jobId}`; the row's
            // `hls_dir` is that same path), so the basename is the job id.
            $xml = $this->dashStreamer->generateMasterMpd(basename($dir), $sets, $duration);
            file_put_contents("{$dir}/" . self::MPD_FILENAME, $xml);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to write DASH manifest', [
                'dir' => $dir,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Builds the AdaptationSets for a job's VOD manifest: one video set holding
     * every ABR rung, plus one audio set per audio track when the job carries a
     * shared audio group.
     *
     * **One video AdaptationSet, N Representations — not N AdaptationSets.** A
     * DASH client adapts BETWEEN the Representations of a single AdaptationSet;
     * separate AdaptationSets are alternative content and are never switched
     * automatically. Emitting one set per rung (which is what the plan's wording
     * says, and what the pre-S58 `AdaptationSet` class produced) yields a
     * manifest with no adaptation in it whatsoever.
     *
     * **One AdaptationSet per audio TRACK, though** — for the mirror-image
     * reason. Two languages inside one set would let a player switch languages
     * on a bandwidth dip. Each carries its own `@lang` and a `Role` of `main`
     * (the default track) or `alternate`, which is DASH's expression of the HLS
     * `DEFAULT=YES`/`NO` the master playlist emits from the SAME
     * {@see defaultAudioPosition()}.
     *
     * The templates expand to the names S56 produces and S57's playlists
     * advertise: `seg-v{id}-NNNNN.m4s` / `init-v{id}.m4s` for video,
     * `seg-a{N}-NNNNN.m4s` / `init-a{N}.m4s` for audio, and the legacy
     * unprefixed `seg-NNNNN.m4s` / `init.m4s` for a pre-A5 single-variant job.
     *
     * @param int                             $segSeconds  Target segment length in seconds.
     * @param int|null                        $width       Legacy single-variant width.
     * @param int|null                        $height      Legacy single-variant height.
     * @param int|null                        $bandwidth   Legacy single-variant bandwidth (bps).
     * @param list<Rendition>|null            $variants    ABR-switchable variants, or null for legacy.
     * @param list<array<string, mixed>>|null $audioTracks Audio descriptors, or null when audio is muxed.
     * @param int|null                        $sourceAudioStreamCount AUDIO-DECLARATION law — see
     *     {@see writeVodPlaylists()}; null (legacy) keeps every byte as it was.
     *
     * @return list<AdaptationSet> Video set first, then one per audio track. Empty when nothing is describable.
     *
     * @since S58
     */
    private function buildMpdAdaptationSets(
        int $segSeconds,
        ?int $width,
        ?int $height,
        ?int $bandwidth,
        ?array $variants,
        ?array $audioTracks,
        ?int $sourceAudioStreamCount = null
    ): array {
        $segSeconds = self::normalizedSegmentSeconds($segSeconds);
        // A separate audio group means the video renditions were encoded `-an`
        // (see segmentParamsForRendition()'s `video_only`), so their CODECS must
        // not keep advertising the AAC track that is no longer in them. The
        // AUDIO-DECLARATION law adds the sibling case: a source with ZERO audio
        // streams has nothing muxed either, and DASH reads `@codecs` as the
        // exhaustive contents of each Representation even more strictly than
        // HLS reads STREAM-INF CODECS.
        $hasAudioGroup = $audioTracks !== null && $audioTracks !== [];
        $stripAudioCodec = $hasAudioGroup || $sourceAudioStreamCount === 0;

        $video = $this->buildMpdVideoAdaptationSet(
            $segSeconds,
            $width,
            $height,
            $bandwidth,
            $variants,
            $stripAudioCodec
        );
        if ($video === null) {
            return [];
        }

        $sets = [$video];
        if ($audioTracks === null) {
            return $sets;
        }

        $defaultPos = self::defaultAudioPosition($audioTracks);
        $nextId = 1;
        foreach ($audioTracks as $position => $track) {
            $relIndex = is_int($track['index'] ?? null) ? $track['index'] : $position;
            $audioId = 'a' . $relIndex;
            $sets[] = new AdaptationSet(
                $nextId++,
                'audio',
                'audio/mp4',
                SegmentTemplate::fromSeconds(
                    $segSeconds,
                    0,
                    'seg-$RepresentationID$-$Number%05d$.m4s',
                    'init-$RepresentationID$.m4s'
                ),
                [new Representation(
                    $audioId,
                    // Every audio-only rendition is re-encoded to AAC-LC stereo
                    // by buildAudioSegmentCommand(), whatever the source codec
                    // in the descriptor says.
                    Rendition::AUDIO_CODEC,
                    Rendition::AUDIO_BANDWIDTH
                )],
                self::mpdLanguage($track['language'] ?? null),
                $position === $defaultPos ? AdaptationSet::ROLE_MAIN : AdaptationSet::ROLE_ALTERNATE
            );
        }

        return $sets;
    }

    /**
     * The single video AdaptationSet of a job's manifest, or null when the job
     * has nothing DASH can describe.
     *
     * @param int                  $segSeconds    Normalised segment length in seconds.
     * @param int|null             $width         Legacy single-variant width.
     * @param int|null             $height        Legacy single-variant height.
     * @param int|null             $bandwidth     Legacy single-variant bandwidth (bps).
     * @param list<Rendition>|null $variants      ABR-switchable variants, or null for legacy.
     * @param bool                 $stripAudioCodec True when the video Representations carry no
     *     audio — either a shared audio group owns the sound ({@see buildMpdAdaptationSets()})
     *     or the AUDIO-DECLARATION law proved the source silent.
     *
     * @since S58
     */
    private function buildMpdVideoAdaptationSet(
        int $segSeconds,
        ?int $width,
        ?int $height,
        ?int $bandwidth,
        ?array $variants,
        bool $stripAudioCodec
    ): ?AdaptationSet {
        if ($variants === null) {
            // Legacy single-variant job: `media_0.m3u8` over unprefixed
            // `seg-NNNNN.m4s`, so the template carries no $RepresentationID$ and
            // the representation id is the playlist's own `0`.
            $representations = [new Representation(
                '0',
                $stripAudioCodec ? self::videoOnlyCodecs(self::LEGACY_CODECS) : self::LEGACY_CODECS,
                $bandwidth !== null && $bandwidth > 0 ? $bandwidth : self::LEGACY_BANDWIDTH,
                $width !== null && $width > 0 ? $width : 0,
                $height !== null && $height > 0 ? $height : 0
            )];
            $template = SegmentTemplate::fromSeconds($segSeconds, 0, 'seg-$Number%05d$.m4s', 'init.m4s');
        } else {
            if ($variants === []) {
                return null;
            }
            $representations = [];
            foreach ($variants as $variant) {
                $representations[] = new Representation(
                    $variant->id,
                    $stripAudioCodec ? self::videoOnlyCodecs($variant->codecs) : $variant->codecs,
                    $variant->bandwidth(),
                    $variant->width,
                    $variant->height
                );
            }
            $template = SegmentTemplate::fromSeconds(
                $segSeconds,
                0,
                'seg-v$RepresentationID$-$Number%05d$.m4s',
                'init-v$RepresentationID$.m4s'
            );
        }

        return new AdaptationSet(
            0,
            'video',
            'video/mp4',
            $template,
            $representations,
            null,
            AdaptationSet::ROLE_MAIN
        );
    }

    /**
     * Strips the audio codec from an HLS `CODECS` string.
     *
     * Two truthful cases: a multi-audio job's video segments are encoded `-an`,
     * so a Representation over them must not claim `mp4a.40.2` — on the MPD a
     * DASH client reads `@codecs` as the exhaustive list of what the
     * Representation's segments contain and will set up a decoder (and, on some
     * players, a `MediaSource` sourceBuffer) for an audio track that never
     * arrives; on the HLS side the AUDIO-DECLARATION law applies the same strip
     * to silent-source jobs (zero audio streams, no group), where the claim
     * would synthesize a phantom track client-side. A multi-audio job's HLS
     * master keeps the full string because there `CODECS` describes the variant
     * PLUS its `AUDIO=` group.
     *
     * Falls back to the input when stripping would leave nothing, so a future
     * audio-only rendition can never end up with an empty `@codecs`.
     *
     * @since S58
     */
    private static function videoOnlyCodecs(string $codecs): string
    {
        $kept = array_values(array_filter(
            array_map('trim', explode(',', $codecs)),
            static fn (string $codec): bool => $codec !== '' && $codec !== Rendition::AUDIO_CODEC
        ));

        return $kept === [] ? $codecs : implode(',', $kept);
    }

    /**
     * An audio descriptor's language as a value the MPD schema accepts, or null
     * to omit `@lang`.
     *
     * `AdaptationSet@lang` is `xs:language`, so an empty or malformed tag does
     * not degrade — it makes the WHOLE manifest schema-invalid, where HLS would
     * merely have emitted an odd `LANGUAGE=` attribute. `und` (ffprobe's
     * "undetermined") is dropped for the same reason the playlist writer drops
     * it: it carries no information.
     *
     * @param mixed $language Raw descriptor value.
     *
     * @since S58
     */
    private static function mpdLanguage(mixed $language): ?string
    {
        if (!is_string($language) || $language === '' || $language === 'und') {
            return null;
        }

        return preg_match('/^[A-Za-z]{1,8}(-[A-Za-z0-9]{1,8})*$/', $language) === 1 ? $language : null;
    }

    /**
     * The `#EXT-X-VERSION` a playlist of this container must declare.
     *
     * `EXT-X-MAP` in a Media Playlist that contains Media Segments requires
     * protocol version **6** (RFC 8216 §7 / §4.3.2.5), so the shipped `3` is
     * illegal the moment the fMP4 branch emits one — a compliant client is
     * entitled to reject the whole playlist. **7** rather than the bare minimum
     * 6 because that is Apple's HLS Authoring Specification floor for fMP4
     * (§2.1: "EXT-X-VERSION MUST be 7 or higher" for fragmented MP4), and
     * every client that can play CMAF at all supports it.
     *
     * The Master Playlist is bumped in lockstep even though it carries no
     * `EXT-X-MAP` itself: a Master declaring a LOWER version than the Media
     * Playlists it references would tell a client the presentation is
     * compatible with a protocol version its own media playlists are not.
     *
     * MPEG-TS keeps `3` exactly — that is the whole MPEG-TS guarantee, and since
     * S60 that means the rollback and every pre-flip job rather than the shipped
     * default. A version bump alone is a fatal, silent regression for old clients,
     * so it must never leak across the branch.
     *
     * @param string $format `mpegts` or `fmp4`.
     *
     * @since S57
     */
    private static function playlistVersion(string $format): int
    {
        return $format === EncodeSettings::FORMAT_FMP4 ? 7 : 3;
    }

    /**
     * The segment length a timeline builder must actually use.
     *
     * Behaviour-identical to the `$segSeconds > 0 ? $segSeconds : 6` guard that
     * {@see buildMediaPlaylist()} and {@see buildAudioMediaPlaylist()} each
     * carried; S58 lifted it out so the DASH `SegmentTemplate@duration` cannot
     * fall back to a different number than the HLS `#EXTINF` grid it must line
     * up with. See {@see FALLBACK_SEGMENT_SECONDS}.
     *
     * @since S58
     */
    private static function normalizedSegmentSeconds(int $segSeconds): int
    {
        return $segSeconds > 0 ? $segSeconds : self::FALLBACK_SEGMENT_SECONDS;
    }

    /**
     * Position (list offset, NOT the audio-relative index) of the audio track
     * that is the presentation's default.
     *
     * Exactly one rendition may be the default. The first descriptor flagged
     * `default`, else the first track — defensive, since
     * {@see buildAudioTrackDescriptors()} already guarantees one.
     *
     * S58 lifted this out of {@see buildMultiVariantMaster()} so the HLS
     * `DEFAULT=YES` rendition and the MPD's `Role value="main"` AdaptationSet are
     * decided by ONE piece of code. Two independent "pick the default"
     * implementations over the same descriptor list is precisely how a job ends
     * up defaulting to English on hls.js and to French on a DASH client.
     *
     * @param list<array<string, mixed>> $audioTracks Audio-track descriptors.
     *
     * @return int|null The default track's position, or null for an empty list.
     *
     * @since S58
     */
    private static function defaultAudioPosition(array $audioTracks): ?int
    {
        foreach ($audioTracks as $position => $track) {
            if (($track['default'] ?? false) === true) {
                return $position;
            }
        }

        return array_key_first($audioTracks);
    }

    /**
     * SV-4.6 — the ABR-SWITCHABLE subset of a job's stream variants: exactly the
     * `#EXT-X-STREAM-INF` levels the master playlist advertises.
     *
     * Two (and ONLY two) kinds of variant are withheld from the master. Both keep
     * their own `media_v{id}.m3u8`, which is what makes them explicitly selectable:
     *
     *  - A COPY variant, ALWAYS. Its segment boundaries can drift off the uniform
     *    timeline (input-side `-ss` seeking with no `-force_key_frames`, so copy
     *    segments start at source GOP boundaries rather than nominal ones), which
     *    would break ABR switching mid-stream.
     *  - A TRANSCODE `original` that {@see Rendition::duplicatesForAbr()} the top
     *    rung — same frame, effectively the same BANDWIDTH, hence the same CODECS.
     *    That happens whenever a low-bitrate source caps both to the source bitrate,
     *    and advertising both would give the player two indistinguishable levels it
     *    simply merges, leaving ABR no gradient to climb (the v7 defect).
     *
     * A transcode `original` that is NOT such a duplicate IS advertised — it is a
     * genuine, ABR-safe extra top level (it goes through
     * {@see segmentParamsForRendition()}'s non-copy branch, so it gets the same
     * `-force_key_frames` and the same uniform boundaries as every rung), and it is
     * the master's top level for the large class of sources whose original height
     * matches no canonical rung (2.39:1 crops, DCI-2K, …). S49 fix round 1: an
     * earlier revision excluded EVERY `original` here, which silently removed that
     * top level, halved the auto-ABR ceiling for ordinary non-copy sources, and —
     * because `phlix-ui` resolves "Original" by matching a master level of the same
     * height — HID the very quality option S49 exists to restore. The rule below
     * reproduces the pre-S49 master level set exactly, while still writing the
     * Original media playlist that S49 added.
     *
     * @param list<Rendition> $variants Stream variants, highest-first, `original` first.
     *
     * @return list<Rendition> The subset to advertise, in the caller's order.
     */
    private static function switchableVariants(array $variants): array
    {
        // The top rung = the highest-BANDWIDTH variant that is neither a copy nor
        // the `original` — i.e. `LadderResult::renditions[0]`, the same reference
        // the pre-S49 fold compared against.
        $topRung = null;
        foreach ($variants as $variant) {
            if (!$variant->isCopy && !$variant->isOriginal) {
                $topRung = $variant;
                break;
            }
        }

        return array_values(array_filter(
            $variants,
            static function (\Phlix\Media\Streaming\Rendition $v) use ($topRung): bool {
                if ($v->isCopy) {
                    return false;
                }

                return !($v->isOriginal && $topRung !== null && $v->duplicatesForAbr($topRung));
            }
        ));
    }

    /**
     * Builds the single-variant HLS master playlist text (legacy / pre-A5 jobs).
     *
     * S57: the CODECS string is container-independent (`avc1.*`/`mp4a.40.2`
     * name the codecs, not the packaging), so only the version moves —
     * see {@see playlistVersion()}.
     *
     * @param int|null $width     Variant pixel width, or null to omit RESOLUTION.
     * @param int|null $height    Variant pixel height, or null to omit RESOLUTION.
     * @param int|null $bandwidth Nominal variant bandwidth (bits/sec).
     * @param string   $format    The job's container (`mpegts` | `fmp4`).
     *
     * @return string Master playlist text.
     */
    private function buildMasterPlaylist(
        ?int $width,
        ?int $height,
        ?int $bandwidth,
        string $format = EncodeSettings::FORMAT_MPEGTS
    ): string {
        // avc1.640029 = H.264 High@4.1 (the segment encode target); mp4a.40.2 = AAC-LC.
        $attrs = 'BANDWIDTH=' . ($bandwidth !== null && $bandwidth > 0 ? $bandwidth : self::LEGACY_BANDWIDTH);
        if ($width !== null && $height !== null && $width > 0 && $height > 0) {
            $attrs .= ",RESOLUTION={$width}x{$height}";
        }
        $attrs .= ',CODECS="' . self::LEGACY_CODECS . '"';

        return "#EXTM3U\n"
            . '#EXT-X-VERSION:' . self::playlistVersion($format) . "\n"
            . "#EXT-X-STREAM-INF:{$attrs}\n"
            . "media_0.m3u8\n";
    }

    /**
     * The `#EXT-X-MEDIA:TYPE=AUDIO` rendition lines of the shared `aud` group.
     *
     * SINGLE SOURCE OF TRUTH for those lines' exact bytes: the master
     * ({@see buildMultiVariantMaster()}) and every per-rung mini-master index
     * (the same builder invoked with a one-rung set from
     * {@see writeVodPlaylists()}) render the group through this one method, so
     * the two can never drift — an index advertising a different attribute
     * set, order, or DEFAULT pick than its own master is precisely the class
     * of defect that leaves hls.js with an empty track list on one path and
     * two conflicting ones on another. The rendering is lifted verbatim out of
     * the master builder: the master's shipped bytes (pinned by S57 flag-off
     * goldens in
     * {@see \Phlix\Tests\Unit\Media\Transcoding\TranscodeManagerPlaylistFormatTest})
     * do not move.
     *
     * Why per-rung indexes need the lines at all: a multi-audio job encodes
     * every video rung `-an` ({@see ensureSegmentInternal()}'s `video_only`),
     * and the lines are ONLY ever parsed from a master-shaped document —
     * hls.js 1.7.4's media-playlist parser has no `EXT-X-MEDIA` case, so the
     * Fix 3 experiment of emitting them inside the bare rungs played exactly
     * as silent as not emitting them (live-confirmed: zero `media_a`/`seg-a`
     * requests against rung-carrying playlists). A client that selects a rung
     * DIRECTLY — the pinned-'Original'/quality path, whose variant is learned
     * from the POST /transcode JSON and which SV-4.6 may withhold from the
     * master entirely — therefore loads this group's index instead. The
     * `URI=` values are relative and the audio-only playlists live in the SAME
     * job directory, so the lines carry over unchanged.
     *
     * @param list<array{
     *     index:int, stream_index?:int, language:string, label:string, default:bool, codec:string
     * }> $audioTracks Audio-track descriptors ({@see buildAudioTrackDescriptors()}).
     *
     * @return list<string> One `#EXT-X-MEDIA:` line per track, in descriptor
     *     order — exactly one carries `DEFAULT=YES` ({@see defaultAudioPosition()}).
     */
    private static function audioGroupRenditionLines(array $audioTracks): array
    {
        // Exactly one DEFAULT=YES — see defaultAudioPosition(), which the
        // MPD's `Role value="main"` audio set also uses (S58).
        $defaultPos = self::defaultAudioPosition($audioTracks);
        $lines = [];
        foreach ($audioTracks as $position => $track) {
            // The AUDIO-RELATIVE index keys the per-track playlist filename
            // (media_a0.m3u8 = first audio stream). Fall back to the list
            // position defensively.
            $relIndex = is_int($track['index'] ?? null) ? $track['index'] : $position;
            $lang = is_string($track['language'] ?? null) ? $track['language'] : 'und';
            $name = is_string($track['label'] ?? null) && $track['label'] !== ''
                ? $track['label']
                : ('Track ' . ($relIndex + 1));
            $isDefault = $position === $defaultPos;
            $attrs = 'TYPE=AUDIO'
                . ',GROUP-ID="aud"'
                . ',NAME="' . self::m3u8Attr($name) . '"';
            if ($lang !== '' && $lang !== 'und') {
                $attrs .= ',LANGUAGE="' . self::m3u8Attr($lang) . '"';
            }
            $attrs .= ',DEFAULT=' . ($isDefault ? 'YES' : 'NO')
                . ',AUTOSELECT=YES'
                // URI is required for hls.js to locate the audio-only playlist;
                // relative, so the client requests /hls/{job}/media_a{N}.m3u8.
                . ',URI="media_a' . $relIndex . '.m3u8"';
            $lines[] = '#EXT-X-MEDIA:' . $attrs;
        }

        return $lines;
    }

    /**
     * Builds the multi-variant HLS master playlist text.
     *
     * Emits one `#EXT-X-STREAM-INF` (with BANDWIDTH / RESOLUTION / CODECS from the
     * Rendition) + `media_v{id}.m3u8` per variant, preserving the caller's order
     * (highest-first per {@see \Phlix\Media\Streaming\LadderResult::streamVariants()}).
     * TWO products come from this one builder ({@see writeVodPlaylists()}): the
     * job's `master.m3u8` over the ABR-switchable set, and — Fix A′′ — each rung's
     * `media_v{id}_master.m3u8` mini-master index over a ONE-rung set, which is
     * what makes a DIRECT rung load able to discover the `aud` group at all
     * (hls.js parses `#EXT-X-MEDIA` only on the master path). A one-variant set
     * is legal HLS: single-level "ABR" is simply a fixed rendition.
     *
     * When `$audioTracks` is non-null (P3B-S3), emits ALL audio renditions as
     * `#EXT-X-MEDIA:TYPE=AUDIO` entries under ONE shared `GROUP-ID="aud"` before
     * the video variants, and ties every video variant to that group via
     * `AUDIO="aud"`. A single shared group is what makes the tracks SELECTABLE:
     * hls.js (and every HLS client) exposes exactly the renditions of the group
     * the playing variant references — the pre-fix one-group-per-track layout
     * (a0, a1, …) meant the variants referenced only one group, so clients ever
     * saw a single audio track. Exactly one rendition carries `DEFAULT=YES` (the
     * source's default-disposition track, else the first); all carry
     * `AUTOSELECT=YES` so language-matching clients can auto-pick them.
     *
     * @param list<Rendition> $variants Variants in master order (not re-sorted).
     * @param list<array{
     *     index:int, stream_index?:int, language:string, label:string, default:bool, codec:string
     * }>|null $audioTracks Audio-track descriptors ({@see buildAudioTrackDescriptors()}),
     *     or null for single-audio.
     * @param string $format The job's container (`mpegts` | `fmp4`) — S57. Only the
     *     `#EXT-X-VERSION` moves: BANDWIDTH/RESOLUTION/CODECS and every `#EXT-X-MEDIA`
     *     URI are identical in both containers, which is what lets the client code
     *     (`phlix-ui`'s quality menu, which resolves levels by height) stay untouched.
     * @param bool $declareSilentVideo AUDIO-DECLARATION law ({@see writeVodPlaylists()}):
     *     true strips the audio codec entry from every STREAM-INF CODECS, because the
     *     rung segments provably carry no audio (zero source audio streams, no group
     *     to carry it). False — including every legacy null — keeps shipped bytes.
     *
     * @return string Master playlist text.
     */
    private function buildMultiVariantMaster(
        array $variants,
        ?array $audioTracks = null,
        string $format = EncodeSettings::FORMAT_MPEGTS,
        bool $declareSilentVideo = false
    ): string {
        $lines = ['#EXTM3U', '#EXT-X-VERSION:' . self::playlistVersion($format)];

        // P3B-S3: one shared audio group, one rendition per track, before the
        // video stream infs. Fix A′′: rendered by audioGroupRenditionLines() —
        // the single source of truth shared with the per-rung mini-master
        // indexes (same builder, one-rung set).
        if (is_array($audioTracks)) {
            foreach (self::audioGroupRenditionLines($audioTracks) as $renditionLine) {
                $lines[] = $renditionLine;
            }
        }

        foreach ($variants as $variant) {
            // AUDIO-DECLARATION law: a silent job's CODECS must not claim an
            // audio entry — hls.js surfaces STREAM-INF `audioCodec` to the
            // client contract (phlix-ui codecStringCarriesAudio), so the claim
            // IS the advertisement. Same strip helper the MPD uses, so video-
            // only codec hygiene has one definition across both manifests.
            $codecs = $declareSilentVideo ? self::videoOnlyCodecs($variant->codecs) : $variant->codecs;
            $attrs = 'BANDWIDTH=' . $variant->bandwidth()
                . ',RESOLUTION=' . $variant->resolution()
                . ',CODECS="' . $codecs . '"';
            // P3B-S3: every variant references the ONE shared audio group.
            if (is_array($audioTracks)) {
                $attrs .= ',AUDIO="aud"';
            }
            $lines[] = '#EXT-X-STREAM-INF:' . $attrs;
            $lines[] = 'media_v' . $variant->id . '.m3u8';
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * Sanitise a string for use inside a double-quoted M3U8 attribute value:
     * double quotes, CR and LF are stripped (they would terminate/corrupt the
     * attribute list per RFC 8216 §4.2).
     */
    private static function m3u8Attr(string $value): string
    {
        return str_replace(['"', "\r", "\n"], '', $value);
    }

    /**
     * Builds the complete VOD media playlist text for a title of the given duration.
     *
     * Emits one `#EXTINF` + segment entry per segment (the last shorter when the
     * duration is not a whole multiple of the segment length), tagged VOD and
     * terminated with `#EXT-X-ENDLIST` so the player treats it as a fixed-length,
     * fully-seekable stream. The segment TIMELINE (count / EXTINF / duration) is
     * identical for every variant — only the segment FILENAME prefix differs — so
     * hls.js can ABR-switch between variants at any boundary.
     *
     * S57 — the fMP4 flavour. When the job's container is `fmp4` the playlist
     * additionally carries ONE `#EXT-X-MAP:URI="init-v{id}.m4s"`, placed after
     * the header tags and BEFORE the first `#EXTINF`: per RFC 8216 §4.3.2.5 an
     * `EXT-X-MAP` applies to every Media Segment that follows it, so exactly one
     * is needed for a VOD playlist whose segments all share an init. The init is
     * byte-identical for every index of a variant (S56 dropped
     * `-output_ts_offset` on the CMAF branch precisely so that would hold), so
     * one URI per playlist is correct and not merely convenient. The segment
     * names change extension only ({@see segmentFileName()}); the TIMELINE —
     * count, `#EXTINF` values, `#EXT-X-TARGETDURATION` — is byte-identical
     * across containers AND across variants, which is what keeps ABR switching
     * working and what S58's shared `SegmentTemplate@duration` will rely on.
     *
     * ✅ **S310 made the segments this playlist names servable.**
     * `HlsController::serveFile()` routes both containers through the shared
     * {@see \Phlix\Server\Http\Controllers\SegmentRequestParser}, so a `.m4s`
     * segment reaches {@see self::ensureSegment()} exactly as a `.ts` one does,
     * and `init-v{id}.m4s` is produced by the index-0 arm — which is what a
     * client's FIRST request (`#EXT-X-MAP`) resolves to. Between S57 and S310
     * that was not true: every `.m4s` fell through to a static lookup and 404'd,
     * and the init had no producer at all.
     *
     * ✅ **S60 made the fMP4 flavour the DEFAULT** (`config/transcoding.php` +
     * {@see EncodeSettings::DEFAULT_SEGMENT_FORMAT}), carried by the
     * {@see self::JOB_KEY_VERSION} `v9` → `v10` bump that flip required. So the
     * `#EXT-X-MAP` branch above is what an untouched install now emits, and the
     * `mpegts` flavour is the rollback (`PUT transcoding.segment_format = mpegts`)
     * plus every job created before the flip.
     *
     * @param float       $duration   Source duration in seconds.
     * @param int         $segSeconds Target segment length in seconds.
     * @param string|null $variantId  Rendition id for `seg-v{id}-NNNNN.ts`, or null
     *                                for the legacy unprefixed `seg-NNNNN.ts`.
     * @param string      $format     The job's container (`mpegts` | `fmp4`).
     *
     * @return string Media playlist text.
     */
    private function buildMediaPlaylist(
        float $duration,
        int $segSeconds,
        ?string $variantId,
        string $format = EncodeSettings::FORMAT_MPEGTS
    ): string {
        $segSeconds = self::normalizedSegmentSeconds($segSeconds);
        $count = (int) ceil($duration / $segSeconds);

        $lines = [
            '#EXTM3U',
            '#EXT-X-VERSION:' . self::playlistVersion($format),
            '#EXT-X-PLAYLIST-TYPE:VOD',
            '#EXT-X-TARGETDURATION:' . $segSeconds,
            '#EXT-X-MEDIA-SEQUENCE:0',
            '#EXT-X-INDEPENDENT-SEGMENTS',
        ];
        if ($format === EncodeSettings::FORMAT_FMP4) {
            $lines[] = '#EXT-X-MAP:URI="' . self::initSegmentFileName($variantId) . '"';
        }
        for ($i = 0; $i < $count; $i++) {
            $start = $i * $segSeconds;
            $len = min((float) $segSeconds, $duration - $start);
            if ($len <= 0.0) {
                break;
            }
            $lines[] = '#EXTINF:' . number_format($len, 6, '.', '') . ',';
            $lines[] = self::segmentFileName($variantId, $i, null, $format);
        }
        $lines[] = '#EXT-X-ENDLIST';

        return implode("\n", $lines) . "\n";
    }

    /**
     * Builds an audio-only HLS VOD media playlist (no video).
     *
     * Used by P3B-S3 for per-language audio tracks. The playlist references
     * audio segments via {@see self::segmentFileName()} with the audio group id.
     *
     * S57: on the fMP4 branch the audio rendition gets its OWN
     * `#EXT-X-MAP:URI="init-a{N}.m4s"` — the audio-only encode is a separate
     * ffmpeg run producing a separate init, so pointing an audio playlist at a
     * video variant's init (or omitting the tag because the video playlist
     * already carries one) yields an unplayable audio group.
     *
     * @param float  $duration   Source duration in seconds.
     * @param int    $segSeconds Target segment length in seconds.
     * @param string $audioId    Audio group identifier, e.g. `a0`, `a1`.
     * @param string $format     The job's container (`mpegts` | `fmp4`).
     *
     * @return string Audio media playlist text.
     */
    private function buildAudioMediaPlaylist(
        float $duration,
        int $segSeconds,
        string $audioId,
        string $format = EncodeSettings::FORMAT_MPEGTS
    ): string {
        $segSeconds = self::normalizedSegmentSeconds($segSeconds);
        $count = (int) ceil($duration / $segSeconds);

        $lines = [
            '#EXTM3U',
            '#EXT-X-VERSION:' . self::playlistVersion($format),
            '#EXT-X-PLAYLIST-TYPE:VOD',
            '#EXT-X-TARGETDURATION:' . $segSeconds,
            '#EXT-X-MEDIA-SEQUENCE:0',
            '#EXT-X-INDEPENDENT-SEGMENTS',
        ];
        if ($format === EncodeSettings::FORMAT_FMP4) {
            $lines[] = '#EXT-X-MAP:URI="' . self::initSegmentFileName(null, $audioId) . '"';
        }
        for ($i = 0; $i < $count; $i++) {
            $start = $i * $segSeconds;
            $len = min((float) $segSeconds, $duration - $start);
            if ($len <= 0.0) {
                break;
            }
            $lines[] = '#EXTINF:' . number_format($len, 6, '.', '') . ',';
            // Audio-only segments: null variant + audio group id → seg-a{N}-NNNNN.ts
            $lines[] = self::segmentFileName(null, $i, $audioId, $format);
        }
        $lines[] = '#EXT-X-ENDLIST';

        return implode("\n", $lines) . "\n";
    }

    /**
     * Builds the public subtitle-track descriptors for a job from detector output.
     *
     * Maps each detected track to the playable shape the API returns: the sidecar
     * `url` points at the same /hls/{job}/{file} route that serves the segments.
     *
     * @param string $jobId Job identifier.
     * @param list<array{
     *     index: int, language: string, label: string, default: bool, codec: string, filename: string
     * }> $tracks
     *
     * @return list<array{index: int, language: string, label: string, default: bool, url: string}>
     */
    private function subtitleTrackUrls(string $jobId, array $tracks): array
    {
        $out = [];
        foreach ($tracks as $track) {
            $out[] = [
                'index' => $track['index'],
                'language' => $track['language'],
                'label' => $track['label'],
                'default' => $track['default'],
                'url' => "/hls/{$jobId}/{$track['filename']}",
            ];
        }
        return $out;
    }

    /**
     * Reads the stored subtitle-track descriptors for an existing job.
     *
     * Decodes the `subtitle_tracks` JSON persisted at job creation and maps it to
     * the public {index, language, label, default, url} shape. Returns an empty
     * list when the job has no text subtitles or the column is empty.
     *
     * @param string $jobId Job identifier.
     *
     * @return list<array{index: int, language: string, label: string, default: bool, url: string}>
     */
    public function subtitleTracksFor(string $jobId): array
    {
        $row = $this->getJobRow($jobId);
        if ($row === null) {
            return [];
        }
        return $this->decodeSubtitleTracks($jobId, $row);
    }

    /**
     * Shrinks a detected subtitle-track list from the tail until its JSON
     * encoding fits the `transcode_jobs.subtitle_tracks` TEXT column
     * (self::SUBTITLE_TRACKS_JSON_MAX_BYTES), so a source carrying many/large
     * ffprobe title tags can never overflow the column — and never gets silently
     * truncated under a non-strict sql mode either (S-server-stream-12).
     *
     * Returns the longest PREFIX that encodes within the ceiling: dropping from
     * the tail preserves the 0:s:N index coherence of every retained entry (the
     * 1:1 burn-in/sidecar law is untouched). A list that cannot encode at all
     * (json_encode() === false — e.g. invalid UTF-8 in a tag) shrinks too, down
     * to empty; an empty result just means nothing is advertised, the same
     * fail-soft posture the reader already applies to missing sidecars.
     *
     * @param list<array{
     *     index: int, language: string, label: string, default: bool, codec: string, filename: string
     * }> $tracks
     *
     * @return list<array{
     *     index: int, language: string, label: string, default: bool, codec: string, filename: string
     * }>
     */
    private function fitSubtitleTracksIntoColumn(array $tracks): array
    {
        while ($tracks !== []) {
            $json = json_encode($tracks);
            if (is_string($json) && strlen($json) <= self::SUBTITLE_TRACKS_JSON_MAX_BYTES) {
                return $tracks;
            }
            array_pop($tracks);
        }

        return [];
    }

    /**
     * Decodes a job row's `subtitle_tracks` JSON into public track descriptors.
     *
     * Subtitle extraction runs detached/async AFTER the encode (and a track may
     * fail to convert), so the persisted descriptor list can advertise more
     * tracks than actually materialized. To guarantee every advertised `url`
     * resolves (no 404s), a track is only returned when its `sub-{index}.vtt`
     * sidecar exists on disk in the job directory at response time.
     *
     * Fail-soft also means fail-SAFE: an entry is only honoured when its
     * `filename` is exactly the canonical `sub-{index}.vtt` shape its own
     * `index` implies (S-server-stream-12). Every row this code writes satisfies
     * it; a tampered or legacy row carrying a foreign/traversal filename is
     * dropped instead of being interpolated into the sidecar path and url.
     *
     * @param string               $jobId Job identifier (for the sidecar URLs).
     * @param array<string, mixed> $row   The transcode_jobs row.
     *
     * @return list<array{index: int, language: string, label: string, default: bool, url: string}>
     */
    private function decodeSubtitleTracks(string $jobId, array $row): array
    {
        $raw = $row['subtitle_tracks'] ?? null;
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }

        $dir = RowMap::nullableNonEmptyStr($row, 'hls_dir') ?? "{$this->segmentDir}/{$jobId}";

        $out = [];
        foreach ($decoded as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $index = is_int($entry['index'] ?? null)
                ? $entry['index']
                : (is_numeric($entry['index'] ?? null) ? (int) $entry['index'] : null);
            $filename = is_string($entry['filename'] ?? null) ? $entry['filename'] : null;
            if ($index === null || $filename === null) {
                continue;
            }
            // Canonical-shape guard (S-server-stream-12): the filename must be
            // exactly what the index implies before it is used in a filesystem
            // path or served url. Rows written by this pipeline always satisfy
            // it; a mismatched/tampered/legacy entry is dropped, fail-soft.
            if ($filename !== "sub-{$index}.vtt") {
                continue;
            }
            // Only advertise a track whose .vtt actually exists on disk so the
            // returned url is guaranteed to resolve (extraction is async/may fail).
            if (!file_exists($dir . '/' . $filename)) {
                continue;
            }
            $out[] = [
                'index' => $index,
                'language' => is_string($entry['language'] ?? null) ? $entry['language'] : 'und',
                'label' => is_string($entry['label'] ?? null) ? $entry['label'] : 'Unknown',
                'default' => (bool) ($entry['default'] ?? false),
                'url' => "/hls/{$jobId}/{$filename}",
            ];
        }
        return $out;
    }

    /**
     * Reports on-disk readiness of an HLS job for client polling.
     *
     * Reads the completion markers and segment directory written by the detached
     * FFmpeg process (no in-memory process handle is needed, so this survives
     * worker reloads) and syncs the DB row's status on terminal transitions.
     *
     * @param string $jobId Job identifier.
     *
     * @return array{job_id: string, status: string, segments: int, playlist_ready: bool, progress: float,
     *     subtitles: list<array{index: int, language: string, label: string, default: bool, url: string}>}
     *
     * @since 0.23.0
     */
    public function getJobReadiness(string $jobId): array
    {
        $row = $this->getJobRow($jobId);
        if ($row === null) {
            return [
                'job_id' => $jobId,
                'status' => 'not_found',
                'segments' => 0,
                'playlist_ready' => false,
                'progress' => 0.0,
                'subtitles' => [],
            ];
        }

        $dir = RowMap::str($row, 'hls_dir', "{$this->segmentDir}/{$jobId}");
        $dbStatus = RowMap::str($row, 'status', self::STATUS_RUNNING);

        $segments = $this->countSegments($dir);
        // The VOD master playlist is written at job creation (before ensureHlsJob
        // returns), so its presence alone means the player can start — segments are
        // produced on demand (see ensureSegment()), so do NOT require any to exist yet.
        $playlistReady = file_exists("{$dir}/master.m3u8");

        $status = $dbStatus;
        // A completed job never regresses. An on-demand job is 'completed' from
        // creation (its complete VOD playlist IS the deliverable); the disk markers
        // below only describe a legacy linear encode that is still in flight.
        if ($dbStatus === self::STATUS_COMPLETED) {
            $status = self::STATUS_COMPLETED;
        } elseif ($dbStatus !== self::STATUS_CANCELLED) {
            if (file_exists("{$dir}/.failed")) {
                $status = self::STATUS_FAILED;
            } elseif (file_exists("{$dir}/.complete")) {
                $status = self::STATUS_COMPLETED;
            } elseif ($playlistReady) {
                $status = self::STATUS_RUNNING;
            }
        }

        if ($status !== $dbStatus) {
            // SH-021: the $dbStatus short-circuit above is a CHECK, and the
            // UPDATE below is a separate ACT — with nothing between them but
            // disk I/O, a concurrent writer (reaper, another poller) can land
            // a terminal transition in the gap and an unguarded write would
            // CLOBBER it. Both syncs therefore carry the predecessor guard
            // mirroring the read-side short-circuit exactly: only a row that
            // is STILL neither 'completed' nor 'cancelled' at write time may
            // be moved. NOT IN over the two terminal states, rather than the
            // reaper's `= 'running'` (TranscodeManager's stale-job reaper,
            // the CAS exemplar), because the readiness sync must still be able
            // to persist the legitimate recovery a reaped-then-actually-
            // finished job needs: 'failed' → 'completed' when the `.complete`
            // marker shows up after the reaper already gave up on the row.
            // 0 affected rows is the guard WORKING (someone else reached a
            // terminal state first) — tolerated, and the row cache is
            // invalidated either way so the next read re-derives from truth.
            if ($status === self::STATUS_COMPLETED) {
                $this->db->query(
                    "UPDATE transcode_jobs SET status = 'completed', progress = 100, completed_at = NOW()"
                    . " WHERE id = ? AND status NOT IN ('completed', 'cancelled')",
                    [$jobId]
                );
                $this->invalidateJobRowCache($jobId);
            } elseif ($status === self::STATUS_FAILED) {
                $error = $this->readFailureReason($dir);
                $this->db->query(
                    "UPDATE transcode_jobs SET status = 'failed', error = ?"
                    . " WHERE id = ? AND status NOT IN ('completed', 'cancelled')",
                    [$error, $jobId]
                );
                $this->invalidateJobRowCache($jobId);
            }
        }

        $progress = $status === self::STATUS_COMPLETED
            ? 100.0
            : ($playlistReady ? min(95.0, (float) $segments) : 0.0);

        return [
            'job_id' => $jobId,
            'status' => $status,
            'segments' => $segments,
            'playlist_ready' => $playlistReady,
            'progress' => $progress,
            'subtitles' => $this->decodeSubtitleTracks($jobId, $row),
        ];
    }

    /**
     * Returns the PLAYABLE variant list for a job, or null for a legacy
     * (`variants IS NULL`) job.
     *
     * The single source of truth clients read to build a quality picker. It
     * mirrors {@see \Phlix\Media\Streaming\LadderResult::streamVariants()} exactly:
     * "original" is ALWAYS a distinct variant — stream-copy when the source is
     * HLS-safe, else a transcode at source resolution — prepended as the highest
     * entry, so the client contract is that the list contains
     * `{id: 'original', height: <source height>, ...}`. Each entry is a flat
     * {@see \Phlix\Media\Streaming\Rendition::toArray()} shape with `url` filled to
     * that variant's own media-playlist path and `playlist_url` to its mini-master
     * index (`media_v{id}_master.m3u8`) — both relative + UNSIGNED; the caller,
     * {@see \Phlix\Server\Http\Controllers\TranscodeController}, signs them the same
     * as `master_url`/`hls_url`.
     *
     * Reads the persisted `variants` column (A5 writes exactly
     * {@see \Phlix\Media\Streaming\LadderResult::toArray()}:
     * `{renditions: [...highest-first], original: {...}}`). Defensive against a
     * missing/empty/corrupt column: any of those yields `null` rather than an
     * exception, so a malformed DB row can never blow up the request.
     *
     * @param string $jobId Transcode job id.
     *
     * @return list<array<string, mixed>>|null The playable variants (each with a
     *                                          relative unsigned `url` and
     *                                          `playlist_url`), or null for a
     *                                          legacy/malformed job.
     */
    public function getJobVariants(string $jobId): ?array
    {
        $cacheEntry = $this->jobRowEntry($jobId);
        if ($cacheEntry === null) {
            return null;
        }
        $row = $cacheEntry['row'];

        $variantsRaw = $row['variants'] ?? null;
        if (!is_string($variantsRaw) || $variantsRaw === '') {
            return null; // legacy single-variant job (variants IS NULL / empty)
        }

        $decoded = $cacheEntry['variants']; // parse memoised at cache population
        if (!is_array($decoded)) {
            return null; // corrupt/malformed JSON — never crash the request
        }

        // Collect the clamped rungs (highest-first, exactly as persisted).
        $playable = [];
        $rungs = $decoded['renditions'] ?? null;
        if (is_array($rungs)) {
            foreach ($rungs as $rung) {
                if (is_array($rung)) {
                    $playable[] = $rung;
                }
            }
        }

        // Mirror LadderResult::streamVariants(): `original` is ALWAYS its own
        // playable variant (stream-copy or transcode-at-source-resolution) → it is
        // prepended whenever the persisted descriptor is well-formed. S49 removed
        // the old duplicate-of-top-rung fold that used to drop it here: a folded
        // original never got a media playlist written either, so "Original"
        // 404'd for every HEVC/non-AAC title. Every entry in this list now has a
        // real `media_v{id}.m3u8` on disk. Old rows whose `original` lacks an id
        // (or whose JSON predates this shape) simply don't get the extra entry.
        $original = $decoded['original'] ?? null;
        if (is_array($original) && is_string($original['id'] ?? null) && $original['id'] !== '') {
            array_unshift($playable, $original);
        }

        // Fill each entry's own media-playlist url (relative, unsigned).
        $out = [];
        foreach ($playable as $entry) {
            $variantId = $entry['id'] ?? null;
            $variantId = is_string($variantId) ? $variantId : (is_scalar($variantId) ? (string) $variantId : '');
            // Normalise to string keys (JSON objects always decode with string keys;
            // this makes the array<string, mixed> shape explicit for the type checker).
            $normalized = [];
            foreach ($entry as $key => $value) {
                $normalized[(string) $key] = $value;
            }
            $normalized['url'] = "/hls/{$jobId}/media_v{$variantId}.m3u8";
            // The rung's MINI-MASTER index beside the bare playlist (the file
            // `writeVodPlaylists()` always emits; hls.js needs its
            // EXT-X-MEDIA audio group for pinned-quality loads). Ship the name
            // on the wire so clients use it VERBATIM instead of surgically
            // editing the signed master URL — that append-after-`?sig=` surgery
            // is what 404'd every pinned-quality pick on 2026-11-06.
            $normalized['playlist_url'] = "/hls/{$jobId}/media_v{$variantId}_master.m3u8";
            $out[] = $normalized;
        }

        return $out;
    }

    /**
     * Computes HLS encode parameters from a probe + device profile.
     *
     * Copies a browser-compatible stream when possible (h264 video without a
     * downscale, AAC audio) for a fast remux, otherwise encodes to H.264 / AAC.
     *
     * @param array<string, mixed> $probe Raw ffprobe result.
     * @param string $profileName Device profile name.
     * @param \Phlix\Media\Streaming\ClientCapabilities|null $clientCapabilities SV-3.3 client decoder
     *     capabilities. When provided and the source audio codec is not supported by the client,
     *     audio will be transcoded to AAC.
     * @param array<string, mixed>|null $persistedColorMeta SV-1.1(a) persisted video-stream color
     *     metadata (migration 073); when non-null the HDR decision is sourced from it (0 probes)
     *     instead of extractColorMetadata($probe).
     *
     * @return array<string, mixed> Parameters for {@see FfmpegRunner::buildHlsCommand()}
     *                              plus variant_width/height/bandwidth descriptors.
     */
    private function computeHlsParams(
        array $probe,
        string $profileName,
        ?\Phlix\Media\Streaming\ClientCapabilities $clientCapabilities = null,
        ?array $persistedColorMeta = null
    ): array {
        $video = $this->firstStreamOfType($probe, 'video');
        $audio = $this->firstStreamOfType($probe, 'audio');

        $srcV = strtolower(is_string($video['codec_name'] ?? null) ? (string) $video['codec_name'] : '');
        $srcA = strtolower(is_string($audio['codec_name'] ?? null) ? (string) $audio['codec_name'] : '');
        $srcPixFmt = strtolower(is_string($video['pix_fmt'] ?? null) ? (string) $video['pix_fmt'] : '');
        $srcProfile = strtolower(is_string($video['profile'] ?? null) ? (string) $video['profile'] : '');
        $width = $this->intVal($video['width'] ?? null);
        $height = $this->intVal($video['height'] ?? null);
        $channels = $this->intVal($audio['channels'] ?? null);

        [$maxW, $maxH] = self::PROFILE_MAX_RESOLUTION[$profileName] ?? self::PROFILE_MAX_RESOLUTION['web'];

        $needScale = ($width > 0 && $height > 0) && ($width > $maxW || $height > $maxH);
        $targetW = $needScale ? $maxW : $width;
        $targetH = $needScale ? $maxH : $height;

        $params = [
            'variant_index' => 0,
            'segment_seconds' => $this->segmentSeconds,
            // VOD, not 'event': the source is a fixed-length file, so the HLS
            // playlist must advertise EXT-X-PLAYLIST-TYPE:VOD and terminate with
            // EXT-X-ENDLIST. An 'event' (live) playlist makes hls.js treat the
            // stream as open-ended, so the player reports a duration that only
            // grows as segments arrive instead of the real total.
            'playlist_type' => 'vod',
        ];

        // SV-1.1(a): Pre-determine HDR tone-mapping need from the persisted
        // media_streams color columns (migration 073) when they are available for
        // this scanned item — so the decision contributes ZERO probes and is
        // correct even on the tolerated probe-failure path (where $probe is empty).
        // The persisted metadata is a byte-identical drop-in for
        // extractColorMetadata()'s output (same keys, same per-field defaults), so
        // the require_hdr_tone_map decision — and the tone_map_filter resolved from
        // it in computeSegmentParams() — match the probe-derived path exactly.
        // For pre-073 / un-rescanned items the columns are unpopulated
        // ($persistedColorMeta === null) and this falls back to the in-hand probe.
        // NOTE: this sources the HDR *decision* from columns; it does NOT remove the
        // single probe() at ensureHlsJob() (still needed for subtitle/audio stream
        // detection), so the observable probe count per job stays at exactly 1.
        $colorMeta = $persistedColorMeta ?? $this->ffmpeg->extractColorMetadata($probe);
        $isHdr = in_array($colorMeta['color_transfer'], ['smpte2084', 'arib-std-b67'], true);
        $isBt2020 = $colorMeta['color_primaries'] === 'bt2020'
            || $colorMeta['color_space'] === 'bt2020nc'
            || $colorMeta['color_space'] === 'bt2020_ncl';
        if ($isHdr && $isBt2020) {
            $params['require_hdr_tone_map'] = true;
        }

        // Remux (copy) only a stream the browser can actually decode: 8-bit 4:2:0
        // H.264. A 10-bit (High 10) or 4:2:2/4:4:4 H.264 source copied as-is would
        // load but fail to decode in MSE/hls.js, so it must be re-encoded.
        if ($srcV === 'h264' && self::isBrowserSafeH264($srcPixFmt, $srcProfile) && !$needScale) {
            $params['video_codec'] = 'copy';
        } else {
            $params['video_codec'] = 'libx264';
            $params['preset'] = $this->encodeSettings->preset();
            $params['crf'] = $this->encodeSettings->crfH264();
            // 8-bit 4:2:0 High@4.1 — the browser-decodable baseline (see
            // FfmpegRunner::browserSafeVideoFlags). Explicit here so the policy
            // lives with the rest of the encode decision.
            $params['pix_fmt'] = 'yuv420p';
            $params['profile'] = 'high';
            $params['level'] = '4.1';
            if ($needScale) {
                $params['width'] = $maxW;
                $params['height'] = $maxH;
            }
        }

        // SV-3.3: Check if client can decode the source audio codec.
        // If client capabilities indicate the source codec is unsupported, force
        // transcode to AAC to avoid silent audio on the client side.
        $clientCanDecodeAudio = $clientCapabilities === null
            || $clientCapabilities->supportsCodec($srcA);

        if ($srcA === 'aac' && $clientCanDecodeAudio) {
            $params['audio_codec'] = 'copy';
        } else {
            $params['audio_codec'] = 'aac';
            $params['audio_bitrate'] = $this->encodeSettings->audioBitrate();
            // Informational only: FfmpegRunner emits no `-ar`, so the output sample
            // rate follows the source and is NOT pinned to 48 kHz by this key.
            $params['audio_sample_rate'] = 48000;
            // Force stereo on the re-encode (covers the audio-only group path):
            // a 5.1(side) AC-3 source otherwise yields channel_configuration=0
            // AAC that hls.js cannot parse. Mirrors FfmpegRunner's browser-safe
            // default; surround-in-browser is unreliable regardless.
            $params['audio_channels'] = $channels > 0 ? min($channels, 2) : 2;
        }

        $params['variant_width'] = $targetW > 0 ? $targetW : null;
        $params['variant_height'] = $targetH > 0 ? $targetH : null;
        $params['variant_bandwidth'] = self::estimateBandwidth($targetH > 0 ? $targetH : 720);

        return $params;
    }

    /**
     * Estimates a nominal HLS variant bandwidth (bits/sec) from height.
     *
     * Advisory only — used for the master playlist's BANDWIDTH attribute.
     *
     * @param int $height Variant pixel height.
     *
     * @return int Nominal bandwidth in bits per second.
     */
    private static function estimateBandwidth(int $height): int
    {
        return match (true) {
            $height >= 2160 => 16000000,
            $height >= 1080 => 5000000,
            $height >= 720 => 2800000,
            $height >= 480 => 1100000,
            default => 700000,
        };
    }

    /**
     * Finds a reusable (running or completed) job whose output still exists.
     *
     * @param string $keyHash sha1(media_item_id|profile|JOB_KEY_VERSION) reuse key.
     *                        The version component means a job persisted under an
     *                        older format version can never match — it is simply
     *                        never reused and ages out via the cache sweep.
     *
     * @return string|null Job id to reuse, or null when none is usable.
     */
    private function findReusableJob(string $keyHash): ?string
    {
        // Only reuse ON-DEMAND jobs (segment_params IS NOT NULL). A legacy linear
        // CMAF job with the same key_hash left in the table across the upgrade must
        // NOT be reused — its playlist is the old live, ever-growing one — so it is
        // skipped here and a fresh on-demand job is created instead.
        $result = $this->db->query(
            "SELECT id, hls_dir, status FROM transcode_jobs
             WHERE key_hash = ? AND status IN ('running', 'completed') AND segment_params IS NOT NULL
             ORDER BY started_at DESC LIMIT 1",
            [$keyHash]
        );
        $rows = RowMap::listFromMixed($result);
        if ($rows === []) {
            return null;
        }
        $row = $rows[0];
        $id = RowMap::str($row, 'id', '');
        $dir = RowMap::str($row, 'hls_dir', '');
        if ($id === '' || $dir === '' || !is_dir($dir)) {
            return null;
        }
        return $id;
    }

    /**
     * The DASH manifest URL for a job, or null when the job has no manifest.
     *
     * S11 removed `dash_url` from the transcode payloads because it always
     * pointed at a `/dash/{job}/manifest.mpd` that 404'd — no producer wrote an
     * MPD and no serve path could have produced one. S58 built the producer and
     * S59 the serve path, so the field is back — but it is back **gated on the
     * manifest actually existing**, which is what makes re-introducing it safe:
     *
     *  - a `segment_format=mpegts` job gets NO manifest ({@see writeVodMpd()}
     *    returns early), so it advertises `null`. ⚠ S60 made `fmp4` the shipped
     *    default, so that is now the rollback and the pre-flip jobs rather than
     *    the common case;
     *  - so does an fMP4 job whose ladder was too degenerate to describe;
     *  - only a job with a real `manifest.mpd` on disk advertises a URL.
     *
     * A file check, not a flag check, is deliberate: it is the same question the
     * client is about to ask, so the answer cannot disagree with what the DASH
     * route will serve. (And when the job dir has merely been swept,
     * {@see \Phlix\Server\Http\Controllers\DashController::serveFile()}
     * regenerates the manifest on the miss anyway.)
     *
     * @param string $jobId Job identifier.
     *
     * @return string|null `/dash/{jobId}/manifest.mpd`, or null when unpublished.
     *
     * @since S59
     */
    public function dashManifestUrl(string $jobId): ?string
    {
        if ($jobId === '') {
            return null;
        }

        $row = $this->getJobRow($jobId) ?? [];
        $dir = RowMap::nullableNonEmptyStr($row, 'hls_dir') ?? "{$this->segmentDir}/{$jobId}";

        return $this->dashManifestUrlIn($jobId, $dir);
    }

    /**
     * {@see dashManifestUrl()} for a caller that already knows the job directory
     * (the fresh-job branch of {@see ensureHlsJob()} has just written into it),
     * so no row read is needed.
     *
     * @param string $jobId Job identifier.
     * @param string $dir   The job's output directory.
     *
     * @since S59
     */
    private function dashManifestUrlIn(string $jobId, string $dir): ?string
    {
        return is_file("{$dir}/" . self::MPD_FILENAME)
            ? "/dash/{$jobId}/" . self::MPD_FILENAME
            : null;
    }

    /**
     * Reads a single transcode_jobs row as an associative array.
     *
     * @param string $jobId Job identifier.
     *
     * @return array<string, mixed>|null The row, or null if not found.
     */
    private function getJobRow(string $jobId): ?array
    {
        $entry = $this->jobRowEntry($jobId);
        return $entry === null ? null : $entry['row'];
    }

    /**
     * Fetches a job's cache entry (narrowed row + parsed variants ladder), populating
     * the in-worker LRU on a miss.
     *
     * Coroutine-safe under the connection pool via an epoch guard (NOT via any DB
     * query-ordering assumption). With `pool_enabled` a reader coroutine and a writer
     * coroutine hold DIFFERENT physical connections, so a cache-miss `SELECT` and a
     * concurrent state write (this class carries exactly two DB writers — the
     * {@see getJobReadiness()} marker sync and the stale-job reaper in
     * {@see reapStaleRunningJobs()}; there is no `completeJob()` method, SH-022) are
     * no longer serialised by a shared connection mutex and may complete in either
     * order. The danger is a
     * reader whose in-flight `SELECT` returns AFTER a writer already invalidated the
     * cache: without a guard the reader would re-poison the cache with its pre-write
     * row, and — this cache has no TTL — that stale row would persist until the next
     * write on the same jobId (e.g. a completed job still reading `running` forever).
     *
     * Guard: snapshot the jobId's {@see $jobRowEpoch} BEFORE issuing the `SELECT`;
     * after the query returns, re-read the epoch. If unchanged, populate the LRU as
     * usual (including {@see JOB_ROW_CACHE_MAX} eviction). If it changed, a write
     * raced in during the query, so DO NOT populate — return the freshly-fetched row
     * to this one caller as a one-shot read and let the next caller retry the cache.
     * The "read epoch → conditionally mutate the cache array" step has no yield point,
     * so it is atomic relative to every other coroutine under Swoole's cooperative
     * scheduler even though the DB queries themselves are no longer mutex-serialised.
     *
     * @param string $jobId Job identifier.
     *
     * @return array{row: array<string, mixed>, variants: array<mixed>|null}|null
     *         The cache entry, or null if the job does not exist.
     */
    private function jobRowEntry(string $jobId): ?array
    {
        if (isset($this->jobRowCache[$jobId])) {
            $entry = $this->jobRowCache[$jobId];
            unset($this->jobRowCache[$jobId]);
            $this->jobRowCache[$jobId] = $entry; // move to MRU position for LRU eviction
            return $entry;
        }

        // Snapshot the epoch BEFORE the query yields, so a write that invalidates
        // this jobId while our SELECT is in flight is detectable on return.
        $epochAtQuery = $this->jobRowEpoch[$jobId] ?? 0;

        $result = $this->db->query(
            'SELECT ' . self::JOB_ROW_COLUMNS . ' FROM transcode_jobs WHERE id = ?',
            [$jobId]
        );
        $rows = RowMap::listFromMixed($result);
        $row = $rows[0] ?? null;
        if ($row === null) {
            return null;
        }

        $variants = null;
        $variantsRaw = $row['variants'] ?? null;
        if (is_string($variantsRaw) && $variantsRaw !== '') {
            $decoded = json_decode($variantsRaw, true);
            $variants = is_array($decoded) ? $decoded : null;
        }

        $entry = ['row' => $row, 'variants' => $variants];

        // Atomic (no yield below): only cache the row if no write invalidated this
        // jobId while our SELECT was in flight. If one did, this row may be stale —
        // serve it once to this caller and let the next reader repopulate cleanly.
        if (($this->jobRowEpoch[$jobId] ?? 0) === $epochAtQuery) {
            $this->jobRowCache[$jobId] = $entry;
            if (count($this->jobRowCache) > self::JOB_ROW_CACHE_MAX) {
                $oldest = array_key_first($this->jobRowCache);
                if ($oldest !== null) {
                    unset($this->jobRowCache[$oldest]);
                }
            }
        }

        return $entry;
    }

    /**
     * Drops a job's cached row so the next read re-fetches from the DB, and bumps the
     * job's {@see $jobRowEpoch}. Called on every status write (completion, failure,
     * reap) to keep the cache coherent with the persisted terminal state.
     *
     * The epoch increment is what makes this correct under the connection pool: a
     * reader whose cache-miss `SELECT` is in flight when this runs will see the epoch
     * changed on return ({@see jobRowEntry()}) and refuse to re-poison the cache with
     * its now-stale pre-write row.
     *
     * @param string $jobId Job identifier.
     */
    private function invalidateJobRowCache(string $jobId): void
    {
        unset($this->jobRowCache[$jobId]);
        $this->jobRowEpoch[$jobId] = ($this->jobRowEpoch[$jobId] ?? 0) + 1;
    }

    /**
     * Returns the current DB status of a job (defaults to 'running').
     *
     * @param string $jobId Job identifier.
     *
     * @return string Status string.
     */
    private function statusOf(string $jobId): string
    {
        $row = $this->getJobRow($jobId) ?? [];
        return RowMap::str($row, 'status', self::STATUS_RUNNING);
    }

    /**
     * Resolve the `media_item_id` a transcode job was created for.
     *
     * The parental ACCESS gate ({@see \Phlix\Media\Library\RatingGate}) uses this
     * to re-check a job's effective content rating at status/serve time — so a
     * capped profile that somehow presents a signed HLS/DASH URL for an over-cap
     * job (leaked/replayed token) is still denied, not just at the minting
     * endpoints. The lookup rides {@see jobRowEntry()}'s memoized job-row cache —
     * the narrowed select carries the immutable `media_item_id` column
     * (S-server-http-18), so a capped profile streaming N segments of one job
     * pays exactly one SELECT instead of one per segment, and the epoch guard
     * covers it like every other cached column.
     *
     * @param string $jobId Transcode job id.
     *
     * @return string|null The media item id, or null when the job does not exist
     *                      (or carries no media id — a malformed row).
     */
    public function getJobMediaItemId(string $jobId): ?string
    {
        if ($jobId === '') {
            return null;
        }

        $row = $this->getJobRow($jobId);
        $mediaId = $row['media_item_id'] ?? null;

        return is_string($mediaId) && $mediaId !== '' ? $mediaId : null;
    }

    /**
     * Counts produced CMAF media segments in a job directory.
     *
     * @param string $dir Job output directory.
     *
     * @return int Number of chunk-*.m4s files (across all representations).
     */
    private function countSegments(string $dir): int
    {
        // Legacy linear CMAF jobs write `chunk-*.m4s`; on-demand jobs write
        // `seg-*.ts` (or, S56 flagged, `seg-*.m4s`) as they are requested. The
        // `.part-<hex>` temps do not match either extension glob, so half-written
        // segments are not counted. `init-*.m4s` is deliberately excluded — it is
        // one shared header per rendition, not a media segment, and counting it
        // would overstate progress by the number of renditions.
        $cmaf = glob(self::globEscape($dir) . '/chunk-*.m4s');
        $ts = glob(self::globEscape($dir) . '/seg-*.ts');
        $fmp4 = glob(self::globEscape($dir) . '/seg-*.m4s');
        return (is_array($cmaf) ? count($cmaf) : 0)
            + (is_array($ts) ? count($ts) : 0)
            + (is_array($fmp4) ? count($fmp4) : 0);
    }

    /**
     * Reads a short failure reason from the job's ffmpeg log.
     *
     * The return value is written straight into `transcode_jobs.error` (TEXT on
     * a utf8mb4 table), so it MUST be valid UTF-8 — MySQL rejects anything else
     * with error 1366 ("Incorrect string value"), which would turn a job that
     * merely failed into a job whose failure cannot even be recorded.
     *
     * Two things are therefore deliberate:
     *
     *  - the tail is taken with `mb_substr`, NOT `substr`. A byte-wise `-500`
     *    lands mid-sequence whenever the last 500 bytes begin inside a multibyte
     *    character, leaving a dangling *leading* continuation byte. ffmpeg logs
     *    the input path and the container's stream/metadata tags, so non-ASCII
     *    in that window is ordinary, not exotic: sliding the window across a log
     *    containing a non-ASCII filename put 5 of 60 offsets on a broken
     *    boundary.
     *  - the content is scrubbed FIRST, because the log is a file on disk with
     *    no encoding guarantee of its own; scrubbing before the cut means the
     *    character count is taken over already-valid text.
     *
     * 500 is now a CHARACTER bound rather than a byte bound. That is well within
     * TEXT's 65,535 bytes even for 4-byte characters, and the column exists to
     * hold a short human-readable reason rather than a fixed-width field.
     *
     * @param string $dir Job HLS directory.
     *
     * @return string Trimmed tail of the ffmpeg log, or a generic message.
     */
    private function readFailureReason(string $dir): string
    {
        $log = "{$dir}/ffmpeg.log";
        if (is_file($log)) {
            $content = file_get_contents($log);
            if (is_string($content) && $content !== '') {
                $clean = (string) mb_convert_encoding(trim($content), 'UTF-8', 'UTF-8');
                return mb_substr($clean, -500, null, 'UTF-8');
            }
        }
        return 'Transcode failed';
    }

    /**
     * Whether an H.264 stream is one browsers can decode via MSE/hls.js.
     *
     * Browser H.264 decoders handle only 8-bit 4:2:0 (Baseline/Main/High). A
     * 10-/12-bit pixel format (e.g. `yuv420p10le`), a 4:2:2/4:4:4 chroma layout,
     * or a "High 10 / High 4:2:2 / High 4:4:4" profile cannot be decoded and must
     * be re-encoded rather than copied. Unknown/empty values are treated as safe
     * to preserve the fast copy path for ordinary 8-bit files (ffprobe reliably
     * reports `pix_fmt` for H.264, so empty only happens when probing failed).
     */
    private static function isBrowserSafeH264(string $pixFmt, string $profile): bool
    {
        $pix = strtolower($pixFmt);
        if (str_contains($pix, '10') || str_contains($pix, '12')) {
            return false; // 10-/12-bit
        }
        if (str_starts_with($pix, 'yuv422') || str_starts_with($pix, 'yuv444')) {
            return false; // non-4:2:0 chroma
        }
        $prof = strtolower($profile);
        foreach (['high 10', 'high 4:2:2', 'high 4:4:4'] as $unsafe) {
            if (str_contains($prof, $unsafe)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Returns the first stream of the given codec type from a raw probe.
     *
     * @param array<string, mixed> $probe Raw ffprobe result.
     * @param string               $type  'video' or 'audio'.
     *
     * @return array<string, mixed> The stream, or an empty array.
     */
    private function firstStreamOfType(array $probe, string $type): array
    {
        $streams = $probe['streams'] ?? [];
        if (!is_array($streams)) {
            return [];
        }
        foreach ($streams as $stream) {
            if (is_array($stream) && ($stream['codec_type'] ?? null) === $type) {
                /** @var array<string, mixed> $stream */
                return $stream;
            }
        }
        return [];
    }

    /**
     * Returns ALL streams of the given codec type from a raw probe.
     *
     * P3B-S3: needed for multi-audio HLS where we need every audio stream,
     * not just the first one, to build the #EXT-X-MEDIA:TYPE=AUDIO groups.
     *
     * @param array<string, mixed> $probe Raw ffprobe result.
     * @param string               $type  'video' or 'audio'.
     *
     * @return list<array<string, mixed>> All matching streams, in ffprobe order.
     */
    private function allStreamsOfType(array $probe, string $type): array
    {
        $streams = $probe['streams'] ?? [];
        if (!is_array($streams)) {
            return [];
        }
        $out = [];
        foreach ($streams as $stream) {
            if (is_array($stream) && ($stream['codec_type'] ?? null) === $type) {
                /** @var array<string, mixed> $stream */
                $out[] = $stream;
            }
        }
        return $out;
    }

    /**
     * Builds an audio-track descriptor array from ffprobe audio streams for
     * use in multi-audio HLS manifest generation (P3B-S3).
     *
     * Each descriptor carries BOTH indexes:
     *  - `index` — the 0-based position among the AUDIO streams only. This is
     *    what ffmpeg's `-map 0:a:{N}` selector expects and what keys the audio
     *    rendition filenames (`media_a0.m3u8` / `seg-a0-*.ts` = first audio
     *    stream). Using the global ffprobe index here (the pre-fix bug) made
     *    `-map 0:a:{global}` select the WRONG stream — or fail outright — for
     *    any file whose audio streams don't start at stream 0.
     *  - `stream_index` — the global ffprobe stream index, kept for diagnostics
     *    and any consumer that needs to correlate back to the probe.
     *
     * Plus language (ISO code or 'und'), label (title tag → language → "Track N"),
     * default flag, and codec. EXACTLY ONE track is marked default: the first
     * stream with `disposition.default`, else the first audio stream.
     *
     * @param list<array<string, mixed>> $audioStreams All audio streams from ffprobe.
     *
     * @return list<array{index: int, stream_index: int, language: string, label: string, default: bool, codec: string}>
     *         Audio track descriptors in audio-stream order.
     */
    private function buildAudioTrackDescriptors(array $audioStreams): array
    {
        $tracks = [];
        $hasDefault = false;
        $relativeIndex = 0;
        foreach ($audioStreams as $stream) {
            $streamIndex = $this->intVal($stream['index'] ?? null);
            // Determine language: use explicit language code, fall back to 'und'.
            $tags = is_array($stream['tags'] ?? null) ? $stream['tags'] : [];
            $rawLang = $this->probeString($tags['language'] ?? null)
                ?? ($stream['language'] ?? null);
            if (!is_string($rawLang) || $rawLang === '') {
                $lang = 'und';
            } else {
                $lang = strtolower(trim($rawLang));
                if ($lang === '') {
                    $lang = 'und';
                }
            }
            // Label: the stream's title tag, then the language code, then "Track N".
            $label = $this->probeString($tags['title'] ?? null);
            if ($label === null || $label === '') {
                $label = $lang !== 'und' ? $lang : ('Track ' . ($relativeIndex + 1));
            }
            // Exactly one default: the FIRST stream carrying disposition.default.
            $disposition = is_array($stream['disposition'] ?? null) ? $stream['disposition'] : [];
            $isDefault = !$hasDefault && ($disposition['default'] ?? 0) === 1;
            if ($isDefault) {
                $hasDefault = true;
            }
            $codec = $this->probeString($stream['codec_name'] ?? null) ?? 'unknown';
            $tracks[] = [
                'index' => $relativeIndex,
                'stream_index' => $streamIndex,
                'language' => $lang,
                'label' => $label,
                'default' => $isDefault,
                'codec' => $codec,
            ];
            $relativeIndex++;
        }
        // If no stream carried a default disposition, the first track is default.
        if (!$hasDefault && count($tracks) > 0) {
            $tracks[0]['default'] = true;
        }
        return $tracks;
    }

    /**
     * Coerces a mixed probe value to a non-negative int (0 when not numeric).
     *
     * @param mixed $value Raw value.
     *
     * @return int Parsed int, or 0.
     */
    private function intVal(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }
        return 0;
    }

    /**
     * Resolve the {@see SourceProfile} the ABR ladder is built from.
     *
     * Prefers A1's persisted `metadata_json['source']` blob when it carries real
     * dimensions (width + height both > 0), so the ladder is built without leaning on
     * the live probe. Falls back to deriving the profile from the probe we already
     * have in hand for older items that predate the A1 backfill.
     *
     * @param array<string, mixed> $item  The media_items row (carries metadata_json).
     * @param array<string, mixed> $probe Raw ffprobe result.
     */
    private function sourceProfileForItem(array $item, array $probe): SourceProfile
    {
        $source = $this->persistedSourceMetadata($item);
        if (
            $source !== null
            && $this->intVal($source['width'] ?? null) > 0
            && $this->intVal($source['height'] ?? null) > 0
        ) {
            return SourceProfile::fromSourceMetadata($source);
        }

        return $this->sourceProfileFromProbe($probe);
    }

    /**
     * Whether A1's persisted source metadata is fresh enough to build the HLS job
     * without leaning on a live probe.
     *
     * "Fresh" means the scan captured real source dimensions (width + height both
     * > 0, mirroring {@see sourceProfileForItem()}'s gate so the ladder source and
     * the skip decision never disagree) AND a positive source duration is stored
     * under `metadata_json['duration_seconds']`. Older items that predate the A1
     * backfill fail this test and fall back to the (now non-blocking) probe.
     *
     * @param array<string, mixed> $item The media_items row (carries metadata_json).
     */
    private function sourceMetadataFresh(array $item): bool
    {
        $source = $this->persistedSourceMetadata($item);
        if (
            $source === null
            || $this->intVal($source['width'] ?? null) <= 0
            || $this->intVal($source['height'] ?? null) <= 0
        ) {
            return false;
        }

        return $this->persistedDurationSeconds($item) > 0.0;
    }

    /**
     * Read the persisted source duration (seconds) from `metadata_json`.
     *
     * Reads the same `duration_seconds` key {@see persistProbedDuration()} writes,
     * so the scan- and transcode-time paths agree on the stored length. Returns
     * 0.0 when absent or non-positive.
     *
     * @param array<string, mixed> $item The media_items row (carries metadata_json).
     */
    private function persistedDurationSeconds(array $item): float
    {
        $metaRaw = $item['metadata_json'] ?? null;
        $meta = null;
        if (is_string($metaRaw) && $metaRaw !== '') {
            $decoded = json_decode($metaRaw, true);
            if (is_array($decoded)) {
                $meta = $decoded;
            }
        } elseif (is_array($metaRaw)) {
            $meta = $metaRaw;
        }
        if ($meta === null) {
            return 0.0;
        }

        $raw = $meta['duration_seconds'] ?? null;
        $seconds = is_numeric($raw) ? (float) $raw : 0.0;

        return $seconds > 0.0 ? $seconds : 0.0;
    }

    /**
     * Extract A1's persisted `metadata_json['source']` descriptor from a media_items row.
     *
     * @param array<string, mixed> $item The media_items row.
     *
     * @return array<string, mixed>|null The source blob, or null when absent/malformed.
     */
    private function persistedSourceMetadata(array $item): ?array
    {
        $metaRaw = $item['metadata_json'] ?? null;
        $meta = null;
        if (is_string($metaRaw) && $metaRaw !== '') {
            $decoded = json_decode($metaRaw, true);
            if (is_array($decoded)) {
                $meta = $decoded;
            }
        } elseif (is_array($metaRaw)) {
            $meta = $metaRaw;
        }
        if ($meta === null) {
            return null;
        }

        $source = $meta['source'] ?? null;
        if (!is_array($source)) {
            return null;
        }

        // Normalise to string keys for the SourceProfile contract.
        $out = [];
        foreach ($source as $key => $value) {
            $out[(string) $key] = $value;
        }

        return $out;
    }

    /**
     * Derive a {@see SourceProfile} from a live ffprobe result.
     *
     * Mirrors {@see computeHlsParams()}'s field extraction: first video/audio stream
     * codec name / dimensions / pix_fmt, plus per-stream bitrates. Absent or
     * non-positive fields map to null so the ladder's source-clamp sees "unknown".
     *
     * Bitrate resolution order per stream (see {@see streamBitrate()}): the stream's
     * own `bit_rate`, then its Matroska `BPS` tag, and only then — for VIDEO alone —
     * `format.bit_rate`. That last fallback is the whole-container rate (video PLUS
     * audio plus overhead), so it OVERSTATES the video bitrate; it is kept only
     * because a totally unknown video bitrate disables the ladder's source-clamp
     * entirely, which is worse. Audio gets no such fallback: `format.bit_rate` is
     * nowhere near an audio-stream rate, and null simply means "unknown".
     *
     * @param array<string, mixed> $probe Raw ffprobe result.
     */
    private function sourceProfileFromProbe(array $probe): SourceProfile
    {
        $video = $this->firstStreamOfType($probe, 'video');
        $audio = $this->firstStreamOfType($probe, 'audio');
        $format = is_array($probe['format'] ?? null) ? $probe['format'] : [];

        $width = $this->intVal($video['width'] ?? null);
        $height = $this->intVal($video['height'] ?? null);
        $videoBitrate = $this->streamBitrate($video);
        if ($videoBitrate <= 0) {
            $videoBitrate = $this->intVal($format['bit_rate'] ?? null);
        }
        $audioBitrate = $this->streamBitrate($audio);

        return new SourceProfile(
            width: $width > 0 ? $width : null,
            height: $height > 0 ? $height : null,
            videoCodec: $this->probeString($video['codec_name'] ?? null),
            videoBitrate: $videoBitrate > 0 ? $videoBitrate : null,
            audioCodec: $this->probeString($audio['codec_name'] ?? null),
            audioBitrate: $audioBitrate > 0 ? $audioBitrate : null,
            pixFmt: $this->probeString($video['pix_fmt'] ?? null),
        );
    }

    /**
     * Resolve a single ffprobe stream's own bitrate in bits/sec, or 0 when unknown.
     *
     * Matroska does NOT store a per-stream bitrate in the container header, so
     * ffprobe reports NO `bit_rate` on an MKV stream — every rung would then fall
     * back to `format.bit_rate`, the whole-mux rate, and treat video-plus-audio as
     * if it were the video alone. For a 1.08 Mbps HEVC + 448 kbps AC-3 file that
     * over-reads the video by ~40 %, inflating every rung's target and the
     * advertised BANDWIDTH.
     *
     * mkvmerge/ffmpeg do however write a per-track `BPS` tag (and language-suffixed
     * variants such as `BPS-eng`), which IS the true per-stream rate. Prefer the
     * real `bit_rate`, then any `BPS*` tag; return 0 so the caller can decide
     * whether a container-level fallback is appropriate for that stream type.
     *
     * @param array<string, mixed> $stream One ffprobe stream entry.
     */
    private function streamBitrate(array $stream): int
    {
        $bitrate = $this->intVal($stream['bit_rate'] ?? null);
        if ($bitrate > 0) {
            return $bitrate;
        }

        $tags = is_array($stream['tags'] ?? null) ? $stream['tags'] : [];
        foreach ($tags as $key => $value) {
            // `BPS`, `BPS-eng`, `bps-en`, … — match the tag family case-insensitively.
            if (!is_string($key) || stripos($key, 'BPS') !== 0) {
                continue;
            }
            $tagged = $this->intVal($value);
            if ($tagged > 0) {
                return $tagged;
            }
        }

        return 0;
    }

    /**
     * Coerce a mixed probe value to a non-empty string, or null.
     */
    private function probeString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Returns the configured HLS segment directory.
     *
     * @return string Base directory where segments are written by external HLS
     *                writers when transcoding to HLS variants.
     */
    public function getSegmentDir(): string
    {
        return $this->segmentDir;
    }

    /**
     * Interval (seconds) between reaper runs — keeps the concurrency gate clean.
     */
    public const REAPER_INTERVAL = 45;

    /**
     * Age after which a still-'running' job is considered stale and reaped.
     *
     * Defaults to 120 s so a wedged encode frees its concurrency slot promptly
     * without being so aggressive that a legitimately slow encode (e.g. 4K on
     * a low-power machine) is killed mid-flight.
     *
     * @var int
     */
    public const STALE_JOB_MAX_AGE = 120;

    /**
     * Window (seconds) within which at least one CMAF segment must appear.
     *
     * A job that has been running longer than this without producing any
     * segment is almost certainly wedged — ffmpeg is stuck and will never make
     * progress, so the slot is freed immediately rather than waiting for the
     * stale-age timer to fire.
     *
     * @var int
     */
    public const SEGMENT_PRODUCTION_TIMEOUT = 60;

    /**
     * Reap DB-recorded 'running' jobs that are no longer alive, marking them
     * 'failed' so the status column tells the truth.
     *
     * Nothing writes 'running' on the on-demand path any more (the job INSERT seeds
     * 'completed'), so this reaps only legacy rows left by an older build or a
     * crashed writer. It no longer gates admission: the job-count gate that used to
     * read these rows was removed because it was inert (see {@see ensureHlsJob()}).
     * A job is considered dead when:
     *
     *   - its working directory is gone (a live job creates that dir before it
     *     inserts the row, so a 'running' row without one is a corpse), or
     *   - it started more than STALE_JOB_MAX_AGE seconds ago (a wedged/abandoned
     *     encode that has been running too long without completing), or
     *   - it started more than SEGMENT_PRODUCTION_TIMEOUT seconds ago and has
     *     produced zero segments (ffmpeg is stuck at the very beginning).
     *
     * @param int $maxAgeSeconds Age after which a still-'running' job is stale
     *                           (default STALE_JOB_MAX_AGE; pass a higher value
     *                           to override for one call only).
     *
     * @return int Number of jobs reaped.
     */
    public function reapStaleRunningJobs(int $maxAgeSeconds = self::STALE_JOB_MAX_AGE): int
    {
        $result = $this->db->query(
            "SELECT id, hls_dir, output_path, started_at FROM transcode_jobs WHERE status = 'running'"
        );
        $rows = RowMap::listFromMixed($result);
        $cutoff = time() - max(0, $maxAgeSeconds);
        $segmentTimeoutCutoff = time() - self::SEGMENT_PRODUCTION_TIMEOUT;
        $reaped = 0;

        foreach ($rows as $row) {
            $id = RowMap::str($row, 'id', '');
            if ($id === '') {
                continue;
            }

            $dir = RowMap::nullableNonEmptyStr($row, 'hls_dir')
                ?? (is_string($row['output_path'] ?? null) ? dirname((string) $row['output_path']) : '');
            $dirGone = $dir !== '' && !is_dir($dir);

            $startedAt = is_string($row['started_at'] ?? null) ? strtotime((string) $row['started_at']) : false;
            $tooOld = $startedAt !== false && $startedAt < $cutoff;

            // No segment produced within the timeout window → wedged at startup.
            // SV-4.12: check both CMAF chunk-*.m4s (legacy linear jobs) and
            // on-demand seg-*.ts files (current production path).
            $noSegmentWithinTimeout = false;
            if (!$dirGone && $startedAt !== false && $startedAt < $segmentTimeoutCutoff) {
                $segmentFiles = array_merge(
                    glob(self::globEscape($dir) . '/chunk-*.m4s') ?: [],
                    glob(self::globEscape($dir) . '/seg-*.ts') ?: [],
                );
                $noSegmentWithinTimeout = count($segmentFiles) === 0;
            }

            if (!$dirGone && !$tooOld && !$noSegmentWithinTimeout) {
                continue;
            }

            $error = match (true) {
                $dirGone => 'reaped: working directory missing (dead process)',
                $noSegmentWithinTimeout => 'reaped: no segment produced within ' . self::SEGMENT_PRODUCTION_TIMEOUT .
                    's (wedged)',
                default => 'reaped: exceeded max age',
            };

            $this->db->query(
                "UPDATE transcode_jobs SET status = 'failed', error = ? WHERE id = ? AND status = 'running'",
                [$error, $id]
            );
            $this->invalidateJobRowCache($id);
            $reaped++;
        }

        if ($reaped > 0) {
            $this->logger->warning('Reaped stale transcode jobs', ['count' => $reaped]);
        }

        // F6: track when the reaper last ran.
        $this->lastReaperRun = time();

        return $reaped;
    }

    /**
     * Return statistics about currently-running transcode jobs.
     *
     * F6: Back the /admin/health/jobs endpoint. Returns the count of jobs in
     * the `running` state and the age of the oldest one.
     *
     * @return array{running: int, oldest_age_seconds: int|null, oldest_started_at: string|null}
     *         running: Number of jobs currently in `running` state.
     *         oldest_age_seconds: Seconds since the oldest running job started, or null if none.
     *         oldest_started_at: ISO-8601 timestamp of the oldest running job, or null.
     *
     * @since F6
     */
    public function getTranscodeJobStats(): array
    {
        $result = $this->db->query(
            "SELECT id, started_at FROM transcode_jobs WHERE status = 'running' ORDER BY started_at ASC"
        );
        $rows = RowMap::listFromMixed($result);
        $running = count($rows);

        if ($running === 0) {
            return [
                'running' => 0,
                'oldest_age_seconds' => null,
                'oldest_started_at' => null,
            ];
        }

        $oldestRow = $rows[0];
        $startedAt = is_string($oldestRow['started_at'] ?? null)
            ? strtotime((string) $oldestRow['started_at'])
            : false;

        return [
            'running' => $running,
            'oldest_age_seconds' => $startedAt !== false ? time() - $startedAt : null,
            'oldest_started_at' => $startedAt !== false
                ? date('c', $startedAt)
                : null,
        ];
    }

    /**
     * Return the Unix timestamp of when the reaper last ran, or null if never.
     *
     * F6: Surface the last reaper run time in the /admin/health/jobs response.
     *
     * @return int|null Unix timestamp, or null if reapStaleRunningJobs() has
     *                  never been called in this process lifetime.
     *
     * @since F6
     */
    public function getLastReaperRun(): ?int
    {
        return $this->lastReaperRun;
    }

    /**
     * Persist the precise source duration (seconds) probed at transcode time onto
     * the media item's metadata, so the rest of the app has an authoritative
     * length without re-probing. Stored under `duration_seconds` to avoid
     * clobbering TMDB's `runtime` (which is in minutes). Idempotent: a value that
     * is already present is left untouched.
     *
     * @param string               $mediaItemId Media item UUID.
     * @param array<string, mixed> $item        The media_items row (carries metadata_json).
     * @param array<string, mixed> $probe       Raw ffprobe result (expects format.duration).
     */
    private function persistProbedDuration(string $mediaItemId, array $item, array $probe): void
    {
        $format = is_array($probe['format'] ?? null) ? $probe['format'] : [];
        $rawDuration = $format['duration'] ?? null;
        if (!is_numeric($rawDuration)) {
            return;
        }
        $duration = (int) round((float) $rawDuration);
        if ($duration <= 0) {
            return;
        }

        $metaRaw = $item['metadata_json'] ?? null;
        $meta = [];
        if (is_string($metaRaw) && $metaRaw !== '') {
            $decoded = json_decode($metaRaw, true);
            if (is_array($decoded)) {
                $meta = $decoded;
            }
        } elseif (is_array($metaRaw)) {
            $meta = $metaRaw;
        }

        if (isset($meta['duration_seconds']) && is_numeric($meta['duration_seconds'])) {
            return;
        }
        $meta['duration_seconds'] = $duration;

        $encoded = json_encode($meta);
        if ($encoded === false) {
            return;
        }

        $this->db->query(
            "UPDATE media_items SET metadata_json = ? WHERE id = ?",
            [$encoded, $mediaItemId]
        );
    }

    /**
     * Retrieves media item from database.
     *
     * @param string $itemId Media item identifier
     *
     * @return array<string, mixed>|null Media item row or null
     */
    private function getMediaItem(string $itemId): ?array
    {
        $result = $this->db->query("SELECT * FROM media_items WHERE id = ?", [$itemId]);
        $rows = RowMap::listFromMixed($result);
        return $rows[0] ?? null;
    }

    /**
     * SV-1.1(a): reads a scanned item's persisted VIDEO-stream color metadata
     * (migration 073) so {@see computeHlsParams()} can source the HDR tone-map
     * decision from the scan instead of the live ffprobe.
     *
     * Returns null for pre-073 / un-rescanned items (unpopulated color columns),
     * whereupon the decision falls back to {@see FfmpegRunner::extractColorMetadata()}.
     * The {@see ItemRepository} is built from the shared Connection here rather than
     * injected — no constructor/DI change, so the single live (start.php daemon)
     * runtime path is unaffected.
     *
     * @param string $mediaItemId Media item identifier
     *
     * @return array<string, mixed>|null extractColorMetadata()-shaped color metadata, or null.
     */
    private function persistedVideoColorMetadata(string $mediaItemId): ?array
    {
        return (new ItemRepository($this->db))->getVideoStreamColorMetadata($mediaItemId);
    }

    /**
     * Starts a periodic timer that reaps stale transcode jobs.
     *
     * Runs every REAPER_INTERVAL seconds indefinitely via Workerman's
     * Timer::add. Safe to call multiple times — the timer is self-de-duplicating
     * by interval on the Workerman side. Logs any reaper errors so a stuck
     * reaper can never crash the worker.
     *
     * @param int|null $interval Override the interval in seconds
     *
     * @return void
     *
     * @since 0.26.0
     */
    public function startReaperTimer(?int $interval = null): void
    {
        $intervalSeconds = $interval ?? self::REAPER_INTERVAL;

        \Workerman\Timer::add(
            $intervalSeconds,
            function (): void {
                try {
                    $this->reapStaleRunningJobs();
                    $this->sweepSegmentCache();
                } catch (\Throwable $e) {
                    $this->logger->error('Reaper timer failed', [
                        'error' => $e->getMessage(),
                    ]);
                }
            },
        );
    }

    /**
     * Ensures the VOD master playlist (and per-variant media playlists) exist in
     * the job directory, regenerating them if the directory was evicted by the LRU
     * sweep but the DB row still references the job.
     *
     * The regenerated set must be IDENTICAL to what {@see ensureHlsJob()} wrote:
     * the same `original`-first variant list (S49) and the same multi-audio group,
     * both rebuilt from the persisted `variants` ladder JSON and handed to the same
     * {@see writeVodPlaylists()} writer. Anything this method fails to reconstruct
     * becomes a permanent 404 for the rest of the job's life, because the master is
     * written first and its presence — with the Fix A′′ rung↔index count —
     * short-circuits every later call to this method.
     *
     * Returns true if playlists are present (either pre-existing or successfully
     * regenerated), false if the job row doesn't exist or lacks the data needed to
     * reconstruct the playlists.
     *
     * @param string $jobId Transcode job id.
     *
     * @return bool True if playlists exist (or were regenerated), false otherwise.
     */
    public function ensurePlaylistRegenerated(string $jobId): bool
    {
        $dir = "{$this->segmentDir}/{$jobId}";

        // Already present — nothing to do. Fix A′′: master presence alone is no
        // longer "present": a PRE-FIX directory (master + rungs, zero per-rung
        // mini-master indexes) would short-circuit forever here, and its
        // silent-rung defect could never heal — the HlsController rail only
        // ever calls this when a playlist file is MISSING, and the missing
        // `media_v{id}_master.m3u8` is exactly the file whose absence keeps an
        // existing title silent. The cheap rung↔index COUNT below (a dir-name
        // scan, no content reads) is what turns a client's first index request
        // into a full idempotent rewrite of the set.
        if (is_file("{$dir}/master.m3u8") && self::miniMasterSetComplete($dir)) {
            return true;
        }

        // Load the job row to reconstruct the playlists.
        $cacheEntry = $this->jobRowEntry($jobId);
        if ($cacheEntry === null) {
            return false;
        }
        $row = $cacheEntry['row'];

        // Ensure the directory exists (may have been evicted by LRU sweep).
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
            if (!is_dir($dir)) {
                return false;
            }
        }

        $variantsRaw = $row['variants'] ?? null;
        // S57: an evicted job dir must regenerate the playlists of the container
        // the job was CREATED with, whatever the live setting says now. Both
        // branches below take it from this one read of the persisted row, so a
        // regenerated playlist can never disagree with the segments
        // segmentFormatOf() will go on producing.
        $segmentFormat = self::segmentFormatOfRow($row);
        $duration = RowMap::floatFromNumeric($row, 'duration_seconds', 0.0);
        $segSeconds = RowMap::intFromNumeric($row, 'segment_seconds', $this->segmentSeconds);

        if ($duration <= 0.0) {
            return false;
        }

        if (is_string($variantsRaw) && $variantsRaw !== '') {
            // Multi-variant (A5+) job: decode persisted ladder and reconstruct.
            $decoded = $cacheEntry['variants'];
            if (!is_array($decoded)) {
                return false;
            }

            $renditionArrays = $decoded['renditions'] ?? null;
            if (!is_array($renditionArrays)) {
                return false;
            }

            // Build Rendition objects from the stored array data. `original` FIRST,
            // exactly as LadderResult::streamVariants() ordered them when the job
            // was created — a regeneration must reproduce the SAME set of files.
            //
            // S49: this method used to rebuild `$variants` from `renditions` ONLY,
            // silently dropping `original`. So after an LRU eviction
            // ({@see sweepSegmentCache()}) the regenerated directory had no
            // `media_voriginal.m3u8` — a hard 404 for any client on "Original",
            // even for a never-folded stream-COPY original that the ladder had
            // always emitted correctly on first write.
            //
            // A descriptor whose `id` is not a plain `[a-z0-9]+` token is skipped
            // rather than hydrated: the id is interpolated straight into a path
            // (`media_v{id}.m3u8`) and into a master URI, so an empty or
            // hand-edited/corrupt id would write `media_v.m3u8` at best and outside
            // the job dir at worst. This is the SAME allowlist the serve side applies
            // to `seg-v{id}-NNNNN.ts` ({@see \Phlix\Server\Http\Controllers\HlsController::serveFile()}),
            // and every id `AbrLadder` produces (`240p`…`2160p`, `{h}p`, `original`)
            // satisfies it.
            $variants = [];
            $originalArr = $decoded['original'] ?? null;
            if (is_array($originalArr) && self::isUsableRenditionId($originalArr['id'] ?? null)) {
                $variants[] = self::renditionFromArray($originalArr);
            }
            foreach ($renditionArrays as $rArr) {
                if (!is_array($rArr) || !self::isUsableRenditionId($rArr['id'] ?? null)) {
                    continue;
                }
                $variants[] = self::renditionFromArray($rArr);
            }

            // Nothing usable in the persisted ladder: writing the playlists anyway
            // would emit a master with ZERO `#EXT-X-STREAM-INF` levels — an
            // unplayable file whose mere existence then short-circuits every later
            // call to this method (see the docblock), i.e. a permanent failure. Fail
            // honestly instead and leave the directory empty so a later attempt (or a
            // fresh job) can still succeed.
            if ($variants === []) {
                return false;
            }

            // Top variant drives the master playlist metadata (the guard above
            // guarantees there is one, so no null-safety dance is needed).
            $topVariant = $variants[0];
            $width = $topVariant->width;
            $height = $topVariant->height;
            $bandwidth = $topVariant->bandwidth();

            // Audio tracks live INSIDE the persisted ladder JSON (`variants`), keyed
            // `audio_tracks` — see the ensureHlsJob() write path. They are NOT a
            // `transcode_jobs` column: this used to read `$row['audio_tracks']`,
            // which no migration ever created and JOB_ROW_COLUMNS never selects, so
            // multi-audio jobs regenerated with NO `#EXT-X-MEDIA` audio group and no
            // `media_a{N}.m3u8` playlists at all. Validate the structure for PHPStan.
            $audioTracks = null;
            $decodedTracks = $decoded['audio_tracks'] ?? null;
            if (is_array($decodedTracks)) {
                $audioTracks = [];
                foreach ($decodedTracks as $track) {
                    if (
                        is_array($track)
                        && array_key_exists('index', $track)
                        && array_key_exists('stream_index', $track)
                        && array_key_exists('language', $track)
                        && array_key_exists('label', $track)
                        && array_key_exists('default', $track)
                        && array_key_exists('codec', $track)
                    ) {
                        $audioTracks[] = [
                            'index' => is_numeric($track['index']) ? (int) $track['index'] : 0,
                            'stream_index' => is_numeric($track['stream_index']) ? (int) $track['stream_index'] : 0,
                            'language' => is_string($track['language']) ? $track['language'] : '',
                            'label' => is_string($track['label']) ? $track['label'] : '',
                            'default' => $track['default'] === true,
                            'codec' => is_string($track['codec']) ? $track['codec'] : '',
                        ];
                    }
                }
                if ($audioTracks === []) {
                    $audioTracks = null;
                }
            }

            // AUDIO-DECLARATION law: the persisted source truth. ABSENT (any
            // non-numeric shape, including every pre-law row) stays null —
            // "unknown", never "zero" — so a legacy job regenerates byte-for-
            // byte what it always did.
            $audioStreamCount = is_numeric($decoded['audio_stream_count'] ?? null)
                ? (int) $decoded['audio_stream_count']
                : null;

            $this->writeVodPlaylists(
                $dir,
                $duration,
                $segSeconds,
                $width,
                $height,
                $bandwidth,
                $variants,
                $audioTracks,
                $segmentFormat,
                $audioStreamCount
            );

            return is_file("{$dir}/master.m3u8");
        }

        // Legacy single-variant job (variants IS NULL): use segment_params.
        $segParamsRaw = $row['segment_params'] ?? null;
        if (!is_string($segParamsRaw) || $segParamsRaw === '') {
            return false;
        }
        $segParams = json_decode($segParamsRaw, true);
        if (!is_array($segParams)) {
            return false;
        }

        $width = is_numeric($segParams['width'] ?? null) ? (int) $segParams['width'] : null;
        $height = is_numeric($segParams['height'] ?? null) ? (int) $segParams['height'] : null;
        $bandwidth = is_numeric($segParams['bandwidth'] ?? null) ? (int) $segParams['bandwidth'] : null;

        $this->writeVodPlaylists(
            $dir,
            $duration,
            $segSeconds,
            $width,
            $height,
            $bandwidth,
            null,
            null,
            $segmentFormat
        );

        return is_file("{$dir}/master.m3u8");
    }

    /**
     * Fix A′′ — does the job directory's video-rung set carry its full
     * per-rung mini-master index set?
     *
     * The cheap completeness law behind {@see ensurePlaylistRegenerated()}'s
     * early return: the writer emits EXACTLY one `media_v{id}_master.m3u8`
     * per `media_v{id}.m3u8`, so equal COUNTS of the two families mean the
     * set is complete (an id whose rung exists but whose index does not is
     * precisely what the heal must rewrite). Counts are taken from directory
     * entries only — no content reads, no stat per file — and the rung
     * pattern excludes indexes by construction (`_master` contains an
     * underscore, which the rung id class `[a-z0-9]` never does; the id
     * allowlist is {@see isUsableRenditionId()}, mirrored by the serve
     * side). A legacy single-variant directory holds zero of each family —
     * equal counts — and short-circuits exactly as the pre-Fix-A′′
     * master-only check did.
     */
    private static function miniMasterSetComplete(string $dir): bool
    {
        $entries = scandir($dir);
        if (!is_array($entries)) {
            // Unreadable: not "complete" — fall through and let the regen
            // body make the honest call (it mkdirs or returns false).
            return false;
        }

        $rungs = 0;
        $indexes = 0;
        foreach ($entries as $entry) {
            if (preg_match('/^media_v[a-z0-9]+\.m3u8$/i', $entry) === 1) {
                $rungs++;
            } elseif (preg_match('/^media_v[a-z0-9]+_master\.m3u8$/i', $entry) === 1) {
                $indexes++;
            }
        }

        return $rungs === $indexes;
    }

    /**
     * Generates a UUID v4 identifier.
     *
     * @return string UUID string
     */
    private function generateUuid(): string
    {
        return Uuid::v4();
    }
}
