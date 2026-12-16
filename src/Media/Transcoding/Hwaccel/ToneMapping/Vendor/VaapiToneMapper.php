<?php

/**
 * Phlix media server component: Vendor.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Media\Transcoding\Hwaccel\ToneMapping\Vendor;

use Phlix\Common\Env\EnvConfig;
use Phlix\Media\Transcoding\Hwaccel\ToneMapping\HdrMetadata;
use Phlix\Media\Transcoding\Hwaccel\ToneMapping\HwaccelToneMapperInterface;
use Phlix\Media\Transcoding\Hwaccel\ToneMapping\ToneMapFilterChain;

/**
 * VAAPI (Video Acceleration API) tone mapper.
 *
 * Uses VAAPI's built-in TONEMAP filter or falls back to zscale + format conversion.
 * VAAPI supports hardware-accelerated tone mapping on Intel and AMD GPUs.
 *
 * The '-hwaccel_device' render node honors the configured device the same way
 * the live HwaccelProfile stack does (configured value first, hardcoded
 * default only as the fallback): an injected device wins, else the
 * PHLIX_HWACCEL_RENDER_DEVICE environment variable, else the historical
 * '/dev/dri/renderD128'.
 *
 * @since 0.11.0
 */
final class VaapiToneMapper implements HwaccelToneMapperInterface
{
    /**
     * Environment variable carrying the configured Intel render node
     * (e.g. '/dev/dri/renderD128', '/dev/dri/renderD129'). Unset/empty → null.
     */
    public const RENDER_DEVICE_ENV = 'PHLIX_HWACCEL_RENDER_DEVICE';

    /** Default render node when nothing is configured — the historical behavior. */
    public const DEFAULT_RENDER_DEVICE = '/dev/dri/renderD128';

    /**
     * @param string|null $device Explicit render node override (takes precedence
     *                            over the env-configured device and the default)
     *
     * @since 0.11.0
     */
    public function __construct(
        private readonly ?string $device = null
    ) {
    }

    /**
     * Resolves the render node: injected override → env config → default.
     */
    private function resolveDevice(): string
    {
        return $this->device
            ?? EnvConfig::nullableText(self::RENDER_DEVICE_ENV)
            ?? self::DEFAULT_RENDER_DEVICE;
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function getVendor(): string
    {
        return 'vaapi';
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function supportsHardwareToneMapping(): bool
    {
        return true;
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function getFilterChain(HdrMetadata $hdr): ToneMapFilterChain
    {
        $desat = $hdr->getDesaturation();

        // VAAPI hardware tonemap - uses the vaapi tonemap filter
        // Scale and convert format
        $outputFilter = sprintf(
            'scale_vaapi=format=nv12|vaapi_upload,hwdownload,format=nv12'
        );

        // VAAPI tonemap filter (if available in FFmpeg build)
        $metadataFilter = sprintf(
            'tonemap_vaapi=transfer=bt2020:primaries=bt2020:tonemap=hable:desat=%.2f',
            $desat
        );

        // Input: upload to VAAPI surface
        $inputFilter = 'hwupload=extra_hw_frames=64';

        // Alternative zscale fallback path
        $zscaleFallback = sprintf(
            'zscale=transfer=bt709:param1=0.18:param2=0.14,format=nv12,hwupload'
        );

        return new ToneMapFilterChain(
            input_filtergraph: $inputFilter,
            output_filtergraph: $outputFilter,
            metadata_filter: $metadataFilter,
            ffmpeg_args: ['-hwaccel', 'vaapi', '-hwaccel_device', $this->resolveDevice()],
        );
    }
}
