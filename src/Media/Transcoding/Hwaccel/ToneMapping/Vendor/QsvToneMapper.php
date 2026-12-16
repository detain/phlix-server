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
 * Intel Quick Sync Video (QSV) tone mapper.
 *
 * Uses Intel's Video Processing Proxy (VPP) for hardware-accelerated tone-mapping
 * via the vpp tone_mapping filter. Falls back to zscale if needed.
 *
 * The '-qsv_device' render node honors the configured device the same way the
 * live HwaccelProfile stack does (configured value first, hardcoded default
 * only as the fallback): an injected device wins, else the
 * PHLIX_HWACCEL_RENDER_DEVICE environment variable, else the historical
 * '/dev/dri/renderD128'.
 *
 * @since 0.11.0
 */
final class QsvToneMapper implements HwaccelToneMapperInterface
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
        return 'qsv';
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
        $maxLuminance = $hdr->max_luminance;

        // QSV VPP tone mapping - mode 1 = filmic tone mapping curve
        $outputFilter = sprintf(
            'vpp_tonemap=mode=1:desat=%.2f:peak=%.1f,scale_qsv=format=nv12',
            $desat,
            $maxLuminance / 100.0
        );

        // Input: QSV hardware upload
        $inputFilter = 'hwupload=extra_hw_frames=32';

        // Alternative: scale_qsv for resolution change
        $scaleFilter = 'scale_qsv=format=nv12';

        // Fallback zscale chain
        $metadataFilter = sprintf(
            'zscale=transfer=bt709:min_luminance=%.2f:max_luminance=%.2f',
            $hdr->avg_luminance / 100.0,
            $maxLuminance / 100.0
        );

        return new ToneMapFilterChain(
            input_filtergraph: $inputFilter,
            output_filtergraph: $outputFilter,
            metadata_filter: $metadataFilter,
            ffmpeg_args: ['-hwaccel', 'qsv', '-qsv_device', $this->resolveDevice()],
        );
    }
}
