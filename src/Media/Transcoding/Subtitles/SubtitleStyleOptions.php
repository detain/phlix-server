<?php

/**
 * Phlix media server component: Subtitles.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Media\Transcoding\Subtitles;

/**
 * Styling options for subtitle burn-in rendering.
 *
 * Provides configurable appearance settings including font family,
 * size, colors, outline/border, position, and margin. Supports both
 * ASS-style advanced styling and limited SRT styling.
 *
 * S-server-stream-13: this object is THE seam. toAssStyle() splices
 * font_name and the two colour tokens verbatim into the ASS style string
 * that lands inside the ffmpeg `-vf` filtergraph, so every string token is
 * whitelist-validated in the constructor and anything outside its family
 * throws before a filter fragment can ever be composed. The allowlists
 * exclude every character that could break out of the filtergraph quoting
 * (`'` `,` `:` `\`) or of the shell single-quoted `-vf` context
 * (`$` backtick `"` `;` `|` `&` `<` `>` `(` `)`, whitespace metasequences).
 * The offending payload is deliberately never echoed into the exception
 * message — mirroring the FfmpegRunner argv-boundary house law.
 *
 * @since 0.11.0
 */
final class SubtitleStyleOptions
{
    /**
     * Font family names: alphanumerics plus space, dot, underscore and
     * hyphen; 1-64 chars. Covers every realistic family ('Times New Roman',
     * 'Noto Sans JP', 'Open Sans') while rejecting all separators, quotes
     * and shell/graph metacharacters.
     */
    private const FONT_NAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9 ._-]{0,63}$/D';

    /**
     * libass colour literals: '&H' + 6-8 hex digits (BBGGRR or AABBGGRR).
     */
    private const COLOR_PATTERN = '/^&H[0-9A-Fa-f]{6,8}$/D';

    /**
     * Creates a new SubtitleStyleOptions with default values.
     *
     * Default styling produces white Arial 24pt subtitles with
     * a 2px black outline, positioned at the bottom with 10px margin.
     *
     * @throws \InvalidArgumentException When a spliced string token is
     *                                   outside its allowlist (fail loud,
     *                                   never sanitize).
     *
     * @since 0.11.0
     */
    public function __construct(
        public readonly string $font_name = 'Arial',
        public readonly int $font_size = 24,
        public readonly string $primary_color = '&H00FFFFFF', // ARGB hex (white)
        public readonly string $outline_color = '&H00000000', // ARGB hex (black outline)
        public readonly int $outline_thickness = 2,
        public readonly string $position = 'bottom', // 'top' | 'bottom' | anything else maps to bottom
        public readonly int $margin = 10,
    ) {
        if (preg_match(self::FONT_NAME_PATTERN, $this->font_name) !== 1) {
            throw new \InvalidArgumentException(
                'subtitle style font_name is outside the ffmpeg filtergraph allowlist; refusing to build the ASS style'
            );
        }
        if (preg_match(self::COLOR_PATTERN, $this->primary_color) !== 1) {
            throw new \InvalidArgumentException(
                'subtitle style primary_color is outside the ARGB-hex allowlist; refusing to build the ASS style'
            );
        }
        if (preg_match(self::COLOR_PATTERN, $this->outline_color) !== 1) {
            throw new \InvalidArgumentException(
                'subtitle style outline_color is outside the ARGB-hex allowlist; refusing to build the ASS style'
            );
        }
    }

    /**
     * Converts options to an ASS style string for use with force_style.
     *
     * Produces a comma-separated list of ASS style overrides that
     * can be passed to FFmpeg's subtitles filter via force_style parameter.
     *
     * @return string ASS-style formatted string
     *
     * @since 0.11.0
     */
    public function toAssStyle(): string
    {
        $parts = [
            sprintf('FontName=%s', $this->font_name),
            sprintf('FontSize=%d', $this->font_size),
            sprintf('PrimaryColour=%s', $this->primary_color),
            sprintf('OutlineColour=%s', $this->outline_color),
            sprintf('Outline=%d', $this->outline_thickness),
            sprintf('MarginV=%d', $this->margin),
        ];

        if ($this->position === 'top') {
            $parts[] = 'Alignment=5'; // Top center
        } elseif ($this->position === 'bottom') {
            $parts[] = 'Alignment=2'; // Bottom center
        } else {
            $parts[] = 'Alignment=2'; // Default to bottom
        }

        return implode(',', $parts);
    }

    /**
     * Converts options to a limited SRT-style string.
     *
     * SRT format has very limited styling capabilities - only basic
     * text formatting is supported. This returns an empty string as SRT
     * does not support font styling via FFmpeg. Use ASS for advanced styling.
     *
     * @return string Empty string (SRT has no style support)
     *
     * @since 0.11.0
     */
    public function toSrtStyle(): string
    {
        // SRT format in FFmpeg doesn't support force_style for fonts
        // Return empty - callers should use ASS for styled subtitles
        return '';
    }
}
