<?php

/**
 * Phlix media server component: Dlna.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Dlna;

/**
 * The `<res protocolInfo="…">` value advertised for one media item.
 *
 * ## What was wrong before (S53)
 *
 * `ContentDirectory::getProtocolInfo()` owned a four-arm `match` over the
 * item's `type`:
 *
 * ```php
 * 'video', 'movie' => 'DLNA.ORG_PN=AVC_MP4_MP_HD',
 * 'audio', 'music' => 'DLNA.ORG_PN=AAC_ADTS',
 * 'image', 'photo' => 'DLNA.ORG_PN=JPEG_LRG',
 * default          => '',
 * ```
 *
 * Three defects, all of which a renderer sees:
 *
 * 1. **`DLNA.ORG_PN` is a claim about the BITSTREAM, not about the row's
 *    type.** `AVC_MP4_MP_HD` was advertised unconditionally for anything typed
 *    `video`/`movie` — including a `.mkv`, a `.avi` or an MPEG-2 `.ts`. A
 *    renderer that trusts a `DLNA.ORG_PN` starts a decoder for that exact
 *    profile and fails mid-stream when the bytes are something else. Guessing
 *    wrong is strictly worse than not claiming a profile at all, which the
 *    spec permits.
 * 2. **Non-exhaustive over the 13-member `media_items.type` ENUM.** `episode`,
 *    `track` and `audiobook` — the types the TV/music/audiobook scanners
 *    actually write — all fell to `default => ''`.
 * 3. **A dead `'image'` arm.** The ENUM member is `photo`; `image` has never
 *    been a column value (see {@see \Phlix\Media\MediaItemType}).
 *
 * ## What was still wrong after S53 (devices-023, S-server-devices-19)
 *
 * S53 moved the guess from `type` to MIME, which is better but still a guess:
 * the CONTAINER never determines the CODEC. A `.mp4` holding HEVC advertised
 * `AVC_MP4_MP_HD` — the exact mid-decode failure the original narrative
 * warns about — and an `.mp4` holding anything else off-profile (AV1, VP9)
 * claimed AVC just as loudly. Meanwhile the scanner ALREADY knows the real
 * answer: `metadata_json.$.source.video_codec` / `.audio_codec` (ffmpeg
 * `codec_name` values, written by {@see \Phlix\Media\Library\MediaScanner}),
 * and hydrated rows reach this class with that blob attached. On the CDS
 * browse path the row is flattened first, so
 * {@see LibraryBridge::itemToCdsObject()} copies the probe summary onto
 * top-level `video_codec` / `audio_codec` keys — the flattened object keeps
 * the fact.
 *
 * ## What it does now
 *
 * The MIME comes from {@see DlnaMimeTypes} — the same table
 * {@see \Phlix\Server\Http\Controllers\Dlna\DlnaStreamController} serves the
 * bytes under, resolved through the same decisions in the same order (see
 * {@see self::mimeFor()}), so the advertised type and the delivered
 * `Content-Type` cannot drift. The `DLNA.ORG_PN` is then keyed from the
 * item's ACTUAL stream codec when the row carries one
 * ({@see self::CODEC_PN_BY_MIME}):
 *
 * - codec known and matched → that profile (HEVC-in-mp4 advertises the HEVC
 *   profile, AVC-in-mp4 advertises `AVC_MP4_MP_HD`);
 * - codec present but having no profile this server can honestly name → NO
 *   profile is claimed. A present codec fact REPLACES the container guess;
 *   that is the whole point of keying from it;
 * - no codec information at all (older unprobed rows, images) → the
 *   container-tiebreaker table {@see self::MIME_TO_DLNA_PN}, exactly the S53
 *   behavior. Bridge-flattened objects are NOT in that bucket any more: the
 *   probe summary rides out on top-level keys, which {@see firstStringAt()}
 *   reads first.
 *
 * ## What this deliberately does NOT do
 *
 * An item the stream route would answer `415` for still gets a `<res>`, just an
 * honestly-unplayable one (`application/octet-stream`, fourth field `*`).
 * Suppressing the element entirely for those rows is a defensible further
 * step — renderers surface a 415 poorly — but it changes what a Browse
 * response CONTAINS rather than what it CLAIMS, so it is left as a separate
 * decision (plan S53, the carried-forward reviewer proposals) rather than
 * folded in here.
 *
 * The flags are facts about {@see DlnaRoutes::STREAM_PATTERN}, not decoration:
 *
 * - `DLNA.ORG_OP=01` — byte-range seek yes, time-seek no. S52's controller
 *   parses `Range` and answers 206/416, and implements no `TimeSeekRange`.
 * - `DLNA.ORG_CI=0` — the bytes are the source file, not transcoded. S52 is
 *   direct-play only; it answers 415 rather than converting.
 *
 * @package Phlix\Dlna
 * @since 1.7.0
 */
final class DlnaProtocolInfo
{
    /**
     * MIME → `DLNA.ORG_PN` profile name, the CONTAINER tiebreaker, used only
     * when the item carries no usable codec information (see the class
     * docblock — a known codec always takes precedence over this table).
     *
     * Deliberately SHORT. A `DLNA.ORG_PN` names a constrained profile (codec,
     * level, bitrate ceiling), so it may only be asserted where the container
     * leaves no room for doubt. `video/mp4` is listed as `AVC_MP4_MP_HD`
     * because that is the profile Phlix's own transcode presets produce and the
     * one an `.mp4` in a media library overwhelmingly is; `video/x-matroska`,
     * `video/mp2t`, `video/x-msvideo` and friends are deliberately ABSENT,
     * because their contents genuinely could be anything.
     *
     * @var array<string, string>
     */
    private const MIME_TO_DLNA_PN = [
        'video/mp4'  => 'AVC_MP4_MP_HD',
        'audio/mpeg' => 'MP3',
        'audio/mp4'  => 'AAC_ISO',
        'audio/aac'  => 'AAC_ADTS',
        'audio/wav'  => 'LPCM',
        'image/jpeg' => 'JPEG_LRG',
        'image/png'  => 'PNG_LRG',
        'image/gif'  => 'GIF_LRG',
    ];

    /**
     * container MIME → stream codec → `DLNA.ORG_PN` profile name.
     *
     * Keyed from the scanner's ffmpeg `codec_name` values
     * (`metadata_json.$.source.{video,audio}_codec`), normalized by
     * {@see self::normalizeCodec()}. Codec names cover the usual aliases the
     * ecosystem writes: `h264`/`avc`, `hevc`/`h265`, `aac`/`mp4a`.
     *
     * `HEVC_MP4_MP_HD`: DLNA never standardized an HEVC profile name, so this
     * follows the `AVC_MP4_MP_HD` naming convention the estate already uses
     * (family, container, chroma-class, resolution class) rather than leaving
     * HEVC-in-mp4 advertising an AVC profile it cannot play — the devices-023
     * defect. The exact string is pinned by
     * `DlnaProtocolInfoTest::testHevcInMp4AdvertisesHevcProfileName`.
     *
     * Containers/codecs deliberately absent here get NO profile when the
     * codec is known (honest silence, per the class docblock) and the
     * container tiebreaker when it is not.
     *
     * @var array<string, array<string, string>>
     */
    private const CODEC_PN_BY_MIME = [
        'video/mp4'  => [
            'h264' => 'AVC_MP4_MP_HD',
            'avc'  => 'AVC_MP4_MP_HD',
            'hevc' => 'HEVC_MP4_MP_HD',
            'h265' => 'HEVC_MP4_MP_HD',
        ],
        'audio/mp4'  => [
            'aac'  => 'AAC_ISO',
            'mp4a' => 'AAC_ISO',
        ],
        'audio/mpeg' => [
            'mp3'  => 'MP3',
        ],
        'audio/aac'  => [
            'aac'  => 'AAC_ADTS',
        ],
        'audio/wav'  => [
            'pcm_s16le' => 'LPCM',
            'pcm_s24le' => 'LPCM',
            'pcm_f32le' => 'LPCM',
        ],
    ];

    /**
     * Operation flags for the S52 stream route: byte-seek yes, time-seek no,
     * conversion no.
     */
    private const OPERATION_FLAGS = 'DLNA.ORG_OP=01;DLNA.ORG_CI=0';

    /**
     * The `protocolInfo` string for one `media_items` row.
     *
     * @param array<string, mixed> $item A hydrated row / CDS object.
     *
     * @return string `http-get:*:{mime}:{fourth-field}`.
     */
    public static function forItem(array $item): string
    {
        return sprintf('http-get:*:%s:%s', self::mimeFor($item), self::fourthField($item));
    }

    /**
     * The MIME this item is advertised — and served — under.
     *
     * Mirrors {@see \Phlix\Server\Http\Controllers\Dlna\DlnaStreamController}
     * decision for decision, because the whole value of this string to a
     * renderer is that it predicts the `Content-Type` the bytes arrive with:
     *
     *  1. **The direct-play gate first.** The controller gates on the
     *     CONTAINER — `DlnaMimeTypes::forPath($real) === FALLBACK` means 415, no
     *     bytes at all — so a row whose extension this server does not
     *     recognise must not be advertised as playable, however its `type`
     *     column reads. Before S53 a `.iso` row typed `movie` advertised
     *     `video/mp4` and then 415'd on fetch.
     *  2. **Then the row-level resolution**, `mime_type` → extension → type.
     *  3. **Then the same junk-value rejection**: a hand-edited `mime_type`
     *     that does not name media falls back to the container's own type,
     *     exactly as the controller does, so the two agree on the substituted
     *     value as well as on the happy one.
     *
     * @param array<string, mixed> $item
     */
    public static function mimeFor(array $item): string
    {
        $pathRaw = $item['path'] ?? null;
        $path = is_string($pathRaw) ? $pathRaw : '';

        if ($path !== '' && DlnaMimeTypes::forPath($path) === DlnaMimeTypes::FALLBACK) {
            return DlnaMimeTypes::FALLBACK;
        }

        $mime = DlnaMimeTypes::forItem($item);
        if (DlnaMimeTypes::isMediaType($mime)) {
            return $mime;
        }

        return $path !== '' ? DlnaMimeTypes::forPath($path) : DlnaMimeTypes::FALLBACK;
    }

    /**
     * The item's real video stream codec, normalized — the value a
     * `DLNA.ORG_PN` claim about this item must be keyed from.
     *
     * Reads, in order, the candidates a `media_items` row reaches this class
     * with: a top-level field (tests / hand-built arrays), then the decoded
     * `metadata` blob {@see \Phlix\Media\Library\ItemRepository::hydrateItem()}
     * attaches, then the scanner's `metadata.source` summary
     * ({@see \Phlix\Media\Library\MediaScanner}, the ffmpeg probe result).
     *
     * @param array<string, mixed> $item
     *
     * @return string Lowercased codec name, or `''` when the item carries no
     *                codec information.
     */
    public static function videoCodecFor(array $item): string
    {
        return self::normalizeCodec(self::firstStringAt($item, 'video_codec'));
    }

    /**
     * The item's real audio stream codec, normalized. Same candidate order as
     * {@see self::videoCodecFor()}.
     *
     * @param array<string, mixed> $item
     */
    public static function audioCodecFor(array $item): string
    {
        return self::normalizeCodec(self::firstStringAt($item, 'audio_codec'));
    }

    /**
     * The fourth `protocolInfo` field — the `DLNA.ORG_*` parameter list, or `*`
     * when nothing can honestly be claimed.
     *
     * @param array<string, mixed> $item
     */
    private static function fourthField(array $item): string
    {
        $mime = self::mimeFor($item);

        // An unrecognised container is exactly what the stream route answers
        // 415 for. Advertising seek/no-convert flags for bytes that will never
        // be served is a promise this server cannot keep.
        if (!DlnaMimeTypes::isMediaType($mime)) {
            return '*';
        }

        $profile = self::profileName($item, $mime);
        if ($profile === null) {
            return self::OPERATION_FLAGS;
        }

        return 'DLNA.ORG_PN=' . $profile . ';' . self::OPERATION_FLAGS;
    }

    /**
     * The honest `DLNA.ORG_PN` for this item under this container MIME, or
     * `null` to advertise no profile.
     *
     * A KNOWN codec is authoritative: it either resolves to a profile in
     * {@see self::CODEC_PN_BY_MIME} or refuses the claim entirely (devices-023
     * — an AV1-in-mp4 row must not advertise AVC). Only an item with no codec
     * information falls through to the container tiebreaker
     * {@see self::MIME_TO_DLNA_PN}, which is S53's table unchanged.
     *
     * Video containers are keyed from the video codec, audio containers from
     * the audio codec; images name no codec profile at all.
     *
     * @param array<string, mixed> $item
     */
    private static function profileName(array $item, string $mime): ?string
    {
        $codec = self::codecForContainer($item, $mime);

        if ($codec !== '') {
            return self::CODEC_PN_BY_MIME[$mime][$codec] ?? null;
        }

        return self::MIME_TO_DLNA_PN[$mime] ?? null;
    }

    /**
     * The codec a profile claim for this container should be keyed from:
     * video streams for `video/*`, audio streams for `audio/*`, nothing for
     * `image/*` (no per-image codec profile is claimed here).
     *
     * @param array<string, mixed> $item
     */
    private static function codecForContainer(array $item, string $mime): string
    {
        if (str_starts_with($mime, 'video/')) {
            return self::videoCodecFor($item);
        }

        if (str_starts_with($mime, 'audio/')) {
            return self::audioCodecFor($item);
        }

        return '';
    }

    /**
     * First non-empty string found at $key among the item's candidate layers
     * (top level, `metadata`, `metadata.source`).
     *
     * @param array<string, mixed> $item
     */
    private static function firstStringAt(array $item, string $key): string
    {
        $direct = $item[$key] ?? null;
        if (is_string($direct) && trim($direct) !== '') {
            return $direct;
        }

        $metadata = $item['metadata'] ?? null;
        if (is_array($metadata)) {
            $fromMetadata = $metadata[$key] ?? null;
            if (is_string($fromMetadata) && trim($fromMetadata) !== '') {
                return $fromMetadata;
            }

            $source = $metadata['source'] ?? null;
            if (is_array($source)) {
                $fromSource = $source[$key] ?? null;
                if (is_string($fromSource) && trim($fromSource) !== '') {
                    return $fromSource;
                }
            }
        }

        return '';
    }

    /**
     * Normalize an ffmpeg-style codec name: trim, lowercase.
     */
    private static function normalizeCodec(string $codec): string
    {
        return strtolower(trim($codec));
    }

    /**
     * Prevent instantiation — this class is a static builder only.
     */
    private function __construct()
    {
    }
}
