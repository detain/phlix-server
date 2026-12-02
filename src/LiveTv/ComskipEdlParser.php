<?php

/**
 * Phlix media server component: LiveTv.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\LiveTv;

use Phlix\Media\Markers\ChapterMarker;

/**
 * Parser for Comskip EDL (Edit Decision List) files.
 *
 * Comskip outputs EDL files with 3 tab-separated columns:
 *   start_seconds  end_seconds  scene_description
 *
 * The scene_description field contains a type indicator:
 *   0 = cut (commercial)
 *   1 = mute
 *   2 = scene change
 *   3 = commercial (main detection type)
 *
 * This parser converts EDL entries into ChapterMarker DTOs,
 * filtering out segments shorter than the configured minimum length.
 *
 * @since 0.12.0
 */
class ComskipEdlParser
{
    /**
     * @var int Upper bound, in bytes, on the EDL file this parser will buffer.
     *          A full EDL is a few hundred short tab-separated lines — even an
     *          aggressive dense one stays orders of magnitude below a megabyte.
     *          Anything past the cap is not comskip output worth reading, and
     *          the uncapped file_get_contents let any file dressed up as an
     *          .edl size the worker's memory.
     */
    private const MAX_EDL_BYTES = 1_048_576;

    /**
     * @var int Largest timestamp, in seconds, parseSeconds() accepts — one
     *          year. Real recordings sit far below this; the clamp exists so
     *          '1e400' and hundred-digit clock fields cannot lean on a
     *          float-to-int cast whose overflow behaviour is undefined.
     */
    private const MAX_EDL_SECONDS = 31_536_000;

    /** @var int Minimum commercial length in seconds to consider */
    private int $minCommercialLength;

    /**
     * Create a new ComskipEdlParser.
     *
     * @param int $minCommercialLength Minimum length in seconds for a segment
     *                                to be considered a commercial (default: 30)
     *
     * @since 0.12.0
     */
    public function __construct(int $minCommercialLength = 30)
    {
        $this->minCommercialLength = $minCommercialLength;
    }

    /**
     * Parse a Comskip EDL file and return chapter markers.
     *
     * @param string $edlPath Absolute path to the .edl file
     *
     * @return ChapterMarker[] Array of chapter markers derived from commercial segments
     *
     * @throws \RuntimeException If the EDL file cannot be read
     *
     * @since 0.12.0
     */
    public function parse(string $edlPath): array
    {
        if (!file_exists($edlPath)) {
            throw new \RuntimeException("EDL file not found: {$edlPath}");
        }

        // Bounded read, the idiom every LiveTv body fetch shares: one byte over
        // the cap is taken so "exactly at the limit" is distinguishable from
        // "over it", and an oversized file can never be fully buffered.
        $handle = @fopen($edlPath, 'rb');

        if ($handle === false) {
            throw new \RuntimeException("Failed to read EDL file: {$edlPath}");
        }

        try {
            $content = BoundedBodyReader::read($handle, self::MAX_EDL_BYTES);
        } finally {
            fclose($handle);
        }

        if (strlen($content) > self::MAX_EDL_BYTES) {
            throw new \RuntimeException(
                "EDL file exceeds the " . self::MAX_EDL_BYTES . " byte read cap: {$edlPath}"
            );
        }

        return $this->parseString($content);
    }

    /**
     * Parse EDL content from a string.
     *
     * This method is useful for testing with raw EDL data.
     *
     * @param string $edlContent Raw EDL file content
     *
     * @return ChapterMarker[] Array of chapter markers
     *
     * @since 0.12.0
     */
    public function parseString(string $edlContent): array
    {
        $chapters = [];
        $lines = explode("\n", trim($edlContent));

        foreach ($lines as $line) {
            $line = trim($line);

            if ($line === '' || $line === "\r") {
                continue;
            }

            $parts = preg_split('/\t+/', $line);

            if (!is_array($parts) || count($parts) < 3) {
                continue;
            }

            [$startStr, $endStr, $typeStr] = $parts;

            $startSeconds = $this->parseSeconds($startStr);
            $endSeconds = $this->parseSeconds($endStr);

            // Skip invalid ranges
            if ($startSeconds === null || $endSeconds === null) {
                continue;
            }

            if ($startSeconds >= $endSeconds) {
                continue;
            }

            // Skip segments that are too short (likely not a commercial)
            $length = $endSeconds - $startSeconds;
            if ($length < $this->minCommercialLength) {
                continue;
            }

            // Type 3 indicates a detected commercial
            // Types 0, 1, 2 are cut, mute, scene change respectively
            // We include all types as potential chapters. An unreadable type
            // used to fall back silently to 0, which dressed the row up as a
            // 'Cut' the file never claimed; it now stays null and the title
            // says the honest 'Segment'.
            $type = $this->parseType($typeStr);

            $chapters[] = new ChapterMarker(
                start_seconds: (int) $startSeconds,
                end_seconds: (int) $endSeconds,
                title: $this->buildChapterTitle($type, $startSeconds, $endSeconds),
            );
        }

        return $chapters;
    }

    /**
     * Parse a timestamp string to seconds.
     *
     * Handles formats: integer seconds, or HH:MM:SS.mmm
     *
     * @param string $value The timestamp value from EDL
     *
     * @return int|null Seconds as integer, or null if invalid
     *
     * @since 0.12.0
     */
    private function parseSeconds(string $value): ?int
    {
        $value = trim($value);

        // Already in seconds (integer or float as string). The old path ran
        // every is_numeric() value through a direct float-to-int cast, where
        // '1e400' becomes INF and the cast's overflow behaviour is undefined;
        // negatives sailed through unclamped. Clamped to [0, MAX_EDL_SECONDS],
        // out of range rejects the row rather than forging a marker.
        if (is_numeric($value)) {
            $seconds = (float) $value;

            if (!is_finite($seconds) || $seconds < 0 || $seconds > self::MAX_EDL_SECONDS) {
                return null;
            }

            return (int) floor($seconds);
        }

        // HH:MM:SS or HH:MM:SS.mmm format. Accumulated as floats for the same
        // reason: a hundred-digit hour field must not lean on an int cast.
        if (preg_match('/^(\d+):(\d+):(\d+(?:\.\d+)?)$/', $value, $matches)) {
            $seconds = (float) $matches[1] * 3600 + (float) $matches[2] * 60 + (float) $matches[3];

            if ($seconds > self::MAX_EDL_SECONDS) {
                return null;
            }

            return (int) floor($seconds);
        }

        return null;
    }

    /**
     * Parse the EDL type column without the silent fallback to 0.
     *
     * @param string $value Raw type field from the EDL line
     *
     * @return int|null The type code, or null when the field is not a usable
     *                  non-negative integer (non-numeric, fractional, negative,
     *                  or beyond the clamp)
     *
     * @since S-server-stream-29
     */
    private function parseType(string $value): ?int
    {
        $value = trim($value);

        if (!is_numeric($value)) {
            return null;
        }

        $type = (float) $value;

        if (!is_finite($type) || $type < 0 || $type !== floor($type) || $type > self::MAX_EDL_SECONDS) {
            return null;
        }

        return (int) $type;
    }

    /**
     * Build a human-readable chapter title.
     *
     * @param int|null $type Commercial type (0=cut, 1=mute, 2=scene, 3=commercial),
     *                       or null when the row's type field was not usable —
     *                       titled 'Segment' rather than borrowed from a known code
     * @param int $startSeconds Start time in seconds
     * @param int $endSeconds End time in seconds
     *
     * @return string Chapter title
     *
     * @since 0.12.0
     */
    private function buildChapterTitle(?int $type, int $startSeconds, int $endSeconds): string
    {
        $typeLabels = [
            0 => 'Cut',
            1 => 'Mute',
            2 => 'Scene',
            3 => 'Commercial',
        ];

        $typeLabel = $type === null ? 'Segment' : ($typeLabels[$type] ?? 'Segment');
        $length = $endSeconds - $startSeconds;
        $startFormatted = $this->formatTimestamp($startSeconds);

        return "{$typeLabel} @ {$startFormatted} ({$length}s)";
    }

    /**
     * Format a timestamp as HH:MM:SS.
     *
     * @param int $seconds Total seconds
     *
     * @return string Formatted timestamp
     *
     * @since 0.12.0
     */
    private function formatTimestamp(int $seconds): string
    {
        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $secs = $seconds % 60;

        return sprintf('%02d:%02d:%02d', $hours, $minutes, $secs);
    }
}
