<?php

/**
 * Phlix media server component: Markers.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Media\Markers;

use Phlix\Common\Process\Bounded;
use Phlix\Media\Transcoding\FfmpegRunner;

/**
 * Extracts chapter markers from MKV/MP4/WebM container files using FFprobe.
 *
 * FFmpeg can read chapter metadata from all three formats using the same
 * {@see extractFromFile()} command, which invokes:
 *
 *   timeout -k 2 10 ffprobe -show_chapters -print_format json <file>
 *
 * The probe carries the same coreutils `timeout -k` deadline wrapper that
 * {@see FfmpegRunner::probe()} uses, and the non-coroutine fallback rides the
 * E-12 {@see Bounded::run()} SSOT, so a wedged ffprobe can never park a
 * resident worker (neither its coroutine nor its blocking fallback) forever.
 *
 * The extracted chapters are returned as {@see ChapterMarker} DTOs and can
 * be stored via {@see MarkerService::storeChapters()}.
 *
 * Domain: CONTAINER CHAPTER EXTRACTION — ffprobe `-show_chapters` against an
 * MKV/MP4/WebM file. Pure file-to-DTO: it never touches the database.
 *
 * Consumers: `Phlix\Media\MediaAsset\MediaAssetGenerationJob::extractChapters()`
 * (whose own docblock already disambiguates this pair, the precedent for these
 * headers) and `scripts/backfill-chapters.php`.
 *
 * ## Naming twin — read before importing
 *
 * `ChapterMarkerService` is declared twice in this repo, in unrelated domains.
 * This is the container-extraction one. The other is
 * `Phlix\LiveTv\Recording\ChapterMarkerService`
 * (`src/LiveTv/Recording/ChapterMarkerService.php`), which converts Comskip EDL
 * segments of a recording into HLS chapters and persists them through
 * `ItemRepository`. A third carrier of the same short name exists as an ALIAS:
 * `MediaItemController` imports `Phlix\Media\MarkerService` (the row-CRUD
 * class) `as ChapterMarkerService`. The twins share no constructor and no
 * return type, so a wrong import is not a static error and surfaces only at
 * runtime. Renames are the owner-elected follow-up wave; this header is the
 * stopgap (phlix-server-library-047).
 *
 * @since 0.13.0
 */
class ChapterMarkerService
{
    /**
     * Probe deadline seconds carried by the `timeout -k` wrapper.
     *
     * Same values as FfmpegRunner's PROBE_TIMEOUT_SECONDS /
     * PROBE_KILL_GRACE_SECONDS so the chapter probe and the format probe
     * expire under identical budgets.
     */
    private const PROBE_TIMEOUT_SECONDS = 10;

    /** @var int SIGTERM-to-SIGKILL grace seconds for the `timeout -k` wrapper */
    private const PROBE_KILL_GRACE_SECONDS = 2;

    /** @var FfmpegRunner FFprobe runner for executing commands */
    private FfmpegRunner $ffmpeg;

    /** @var int Effective probe deadline seconds (PROBE_TIMEOUT_SECONDS unless overridden) */
    private int $probeTimeoutSeconds;

    /**
     * Create a new ChapterMarkerService.
     *
     * @param FfmpegRunner $ffmpeg FFmpeg/FFprobe runner (injected for testability)
     * @param int|null $probeTimeoutSeconds Probe deadline override (test seam,
     *                                      ComskipRunner precedent); null or
     *                                      non-positive = PROBE_TIMEOUT_SECONDS.
     *
     * @since 0.13.0
     */
    public function __construct(FfmpegRunner $ffmpeg, ?int $probeTimeoutSeconds = null)
    {
        $this->ffmpeg = $ffmpeg;
        $this->probeTimeoutSeconds = ($probeTimeoutSeconds !== null && $probeTimeoutSeconds > 0)
            ? $probeTimeoutSeconds
            : self::PROBE_TIMEOUT_SECONDS;
    }

    /**
     * Extract chapter markers from a media file using FFprobe.
     *
     * Runs {@see buildProbeCommand()}'s deadline-wrapped
     * `ffprobe -show_chapters -print_format json <filePath>` and parses the JSON
     * output into {@see ChapterMarker} DTOs. Supports MKV, MP4, and WebM
     * containers, as FFmpeg reads chapter metadata from all three with the same
     * command.
     *
     * Each returned ChapterMarker carries:
     *   - start_seconds: chapter start time in seconds (integer)
     *   - end_seconds:   chapter end time in seconds (integer)
     *   - title:         chapter title string (null when no title is set)
     *
     * When ffprobe returns no chapters or the file cannot be probed, an empty
     * array is returned. This method never throws.
     *
     * @param string $filePath Absolute filesystem path to the media file.
     *
     * @return ChapterMarker[] Array of chapter markers (may be empty).
     *
     * @since 0.13.0
     */
    public function extractFromFile(string $filePath): array
    {
        $output = $this->runCommand($this->buildProbeCommand($filePath));

        if ($output === null || $output === '') {
            return [];
        }

        $data = json_decode($output, true);
        if (!is_array($data)) {
            return [];
        }

        $rawChapters = $data['chapters'] ?? null;
        if (!is_array($rawChapters)) {
            return [];
        }

        /** @var ChapterMarker[] $chapters */
        $chapters = [];

        foreach ($rawChapters as $raw) {
            if (!is_array($raw)) {
                continue;
            }

            // FFprobe START/END are in nanoseconds; convert to seconds.
            $startNs = $raw['start_time'] ?? null;
            $endNs = $raw['end_time'] ?? null;

            if (!is_numeric($startNs) || !is_numeric($endNs)) {
                continue;
            }

            $startSeconds = (int) floor((float) $startNs / 1_000_000_000);
            $endSeconds = (int) floor((float) $endNs / 1_000_000_000);

            // Skip malformed ranges
            if ($startSeconds >= $endSeconds) {
                $endSeconds = $startSeconds + 1;
            }

            $title = null;
            $tags = $raw['tags'] ?? null;
            if (is_array($tags) && array_key_exists('title', $tags)) {
                $rawTitle = $tags['title'];
                if (is_string($rawTitle) && $rawTitle !== '') {
                    $title = $rawTitle;
                }
            }

            $chapters[] = new ChapterMarker(
                start_seconds: $startSeconds,
                end_seconds: $endSeconds,
                title: $title,
            );
        }

        return $chapters;
    }

    /**
     * Build the deadline-wrapped chapter probe command.
     *
     * Same `timeout -k <grace> <deadline>` construction as
     * {@see FfmpegRunner::probe()}: the coroutine exec primitive takes no
     * timeout parameter, so the production-path bound lives in the command
     * itself. On hosts without coreutils timeout the wrapper fails to exec
     * and the probe reads as no output — FfmpegRunner's documented posture,
     * mirrored here.
     *
     * @param string $filePath Absolute filesystem path to the media file.
     *
     * @return string Fully shell-escaped probe command.
     */
    private function buildProbeCommand(string $filePath): string
    {
        return sprintf(
            'timeout -k %d %d %s -v quiet -print_format json -show_chapters %s 2>/dev/null',
            self::PROBE_KILL_GRACE_SECONDS,
            $this->probeTimeoutSeconds,
            escapeshellarg($this->ffmpeg->getFfprobePath()),
            escapeshellarg($filePath)
        );
    }

    /**
     * Run a shell command, coroutine-aware under Swoole.
     *
     * Makes good on the pattern this class always claimed to mirror (the
     * private runProbeCommand() in FfmpegRunner): inside a coroutine the
     * command runs through {@see \Swoole\Coroutine\System::exec()}, duration
     * bounded by the `timeout -k` wrapper the production call site carries
     * (see {@see buildProbeCommand()}); outside one the command rides the
     * E-12 {@see Bounded::run()} SSOT — a real wall-clock deadline, a
     * SIGTERM→grace→SIGKILL ladder, and the 1 MiB output cap — replacing the
     * old unbounded bare shell_exec() fallback. The Bounded deadline is
     * padded by two kill-grace windows so the inner `timeout` wins first and
     * the ladder stays the backstop.
     *
     * The historical arm-shape divergence for unexecutable commands (''
     * in-coroutine vs null on the blocking arm) is preserved and pinned as
     * S403 by tests/Unit/Support/Coroutine/CoroutineShellExecDivergenceContractTest.
     *
     * @param string $cmd Fully shell-escaped command to execute.
     *
     * @return string|null Captured stdout, or null on failure/timeout.
     */
    private function runCommand(string $cmd): ?string
    {
        if (
            extension_loaded('swoole')
            && class_exists(\Swoole\Coroutine::class)
            && \Swoole\Coroutine::getCid() > 0
        ) {
            /** @var array{code?: int, signal?: int, output?: string}|false $result */
            $result = \Swoole\Coroutine\System::exec($cmd);
            if (is_array($result) && isset($result['output']) && is_string($result['output'])) {
                return $result['output'];
            }

            return null;
        }

        $result = Bounded::run(
            $cmd,
            null,
            $this->probeTimeoutSeconds + 2 * self::PROBE_KILL_GRACE_SECONDS,
            self::PROBE_KILL_GRACE_SECONDS
        );

        if ($result === null || $result->timedOut) {
            return null;
        }

        if ($result->exitCode !== 0 && $result->stdout === '') {
            return null;
        }

        return $result->stdout;
    }
}
