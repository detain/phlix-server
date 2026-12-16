<?php

/**
 * Phlix media server component: VendorProbe.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Media\Transcoding\Hwaccel\VendorProbe;

use Phlix\Media\Transcoding\Hwaccel\HwaccelCapability;
use Phlix\Media\Transcoding\Hwaccel\ShellTimeout;
use Phlix\Media\Transcoding\Hwaccel\VendorProbeInterface;
use Psr\Log\LoggerInterface;

/**
 * VAAPI (Video Acceleration API) hardware acceleration probe.
 *
 * Detects VAAPI support via libva /dev nodes and VA-API drivers.
 *
 * @since 0.11.0
 */
class VaapiProbe implements VendorProbeInterface
{
    use CodecEncoderMapping;

    private const VENDOR_NAME = 'vaapi';

    /** Every VAAPI encoder ffmpeg lists is named `<codec>` + this suffix. */
    private const ENCODER_SUFFIX = '_vaapi';

    /** The codec whose encoder names the capability's default line. */
    private const PRIMARY_CODEC = 'h264';

    /**
     * Stdout marker the bounded acceptance command echoes iff ffmpeg exits 0.
     *
     * {@see ShellTimeout::exec()} reports stdout only (the exit code is lost
     * behind `timeout`), so success self-attests through this sentinel: the
     * `&&` chain short-circuits on a failed or time-killed encode and the
     * marker never prints.
     */
    private const ACCEPTANCE_SENTINEL = 'vaapi_acceptance_ok';

    #[\Override]
    public function getVendorName(): string
    {
        return self::VENDOR_NAME;
    }

    #[\Override]
    public function isAvailable(): bool
    {
        if (!is_dir('/dev/dri')) {
            return false;
        }

        $devices = glob('/dev/dri/render*');
        if ($devices === false || $devices === []) {
            return false;
        }

        $output = ShellTimeout::gpuTool('vainfo 2>/dev/null || true');

        return is_string($output) && trim($output) !== '';
    }

    #[\Override]
    public function probe(string $ffmpeg_path, ?LoggerInterface $logger = null): ?HwaccelCapability
    {
        if (!$this->isAvailable()) {
            $logger?->debug('VAAPI not available: no render devices or vainfo failed');
            return null;
        }

        $encoders = $this->getEncoders($ffmpeg_path);
        if ($encoders === []) {
            $logger?->debug('VAAPI encoders not found in ffmpeg');
            return null;
        }

        // `ffmpeg -encoders` lists names ALPHABETICALLY, so $encoders[0] is
        // av1_vaapi on a full-featured VAAPI box (production-verified order:
        // av1_vaapi h264_vaapi hevc_vaapi mjpeg_vaapi mpeg2_vaapi vp8_vaapi
        // vp9_vaapi, ffmpeg 8.0.1-3ubuntu2) — never splice it as the default.
        // Key the capability by codec instead; see encoderForCodec() on why.
        $encoders_by_codec = $this->mapEncodersByCodec($encoders);
        $primary_encoder = $this->primaryCodecEncoder($encoders_by_codec, $encoders);
        $supported_codecs = $this->detectSupportedCodecs($encoders);
        $hdr_tone_mapping = $this->checkHdrSupport($ffmpeg_path);

        return new HwaccelCapability(
            vendor: self::VENDOR_NAME,
            encoder: $primary_encoder,
            decoder: $primary_encoder,
            supports_hdr_tone_mapping: $hdr_tone_mapping,
            supported_codecs: $supported_codecs,
            supported_profiles: ['main', 'main10', 'main12'],
            max_resolution_w: 7680,
            max_resolution_h: 4320,
            max_bitrate: 40000000,
            extra_args: [],
            encoders_by_codec: $encoders_by_codec,
        );
    }

    #[\Override]
    public function runAcceptanceTest(
        string $ffmpeg_path,
        string $test_clip_path,
        ?LoggerInterface $logger = null
    ): bool {
        if (!file_exists($test_clip_path)) {
            $logger?->warning('Test clip not found', ['path' => $test_clip_path]);
            return false;
        }

        $output_file = sys_get_temp_dir() . '/vaapi_test_' . uniqid() . '.mp4';

        try {
            $cmd = sprintf(
                '%s -y -vaapi_device /dev/dri/renderD128 -i %s -vf "format=nv12,hwupload"'
                . ' -c:v hevc_vaapi -t 1 -frames 1 %s 2>/dev/null',
                escapeshellarg($ffmpeg_path),
                escapeshellarg($test_clip_path),
                escapeshellarg($output_file)
            );

            $logger?->debug('Running VAAPI acceptance test', ['command' => $cmd]);

            // Bounded exactly like the sibling getEncoders() below: a hung GPU
            // acceptance run cannot pin a worker forever, because `timeout`
            // terms (then SIGKILLs) it. The encode's own exit status is lost
            // behind ShellTimeout's stdout-only interface, so success reads
            // the sentinel (echoed only on exit 0) plus the produced file.
            $output = ShellTimeout::ffmpegProbe($cmd . ' && echo ' . self::ACCEPTANCE_SENTINEL);
            $success = is_string($output)
                && trim($output) === self::ACCEPTANCE_SENTINEL
                && file_exists($output_file);

            if (file_exists($output_file)) {
                unlink($output_file);
            }

            return $success;
        } catch (\Throwable $e) {
            $logger?->error('VAAPI acceptance test failed', ['error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * @return array<int, string>
     */
    private function getEncoders(string $ffmpeg_path): array
    {
        $cmd = sprintf('%s -encoders 2>/dev/null | grep vaapi', escapeshellarg($ffmpeg_path));
        $output = ShellTimeout::ffmpegProbe($cmd);
        $encoders = [];

        if (is_string($output) && preg_match_all('/([\w]+_vaapi)\s/', $output, $matches)) {
            $encoders = $matches[1];
        }

        return array_unique($encoders);
    }

    /**
     * @param array<int, string> $encoders
     * @return array<int, string>
     */
    private function detectSupportedCodecs(array $encoders): array
    {
        $codecs = [];

        foreach ($encoders as $encoder) {
            if (str_starts_with($encoder, 'h264_vaapi')) {
                $codecs[] = 'h264';
            }
            if (str_starts_with($encoder, 'hevc_vaapi')) {
                $codecs[] = 'hevc';
            }
            if (str_starts_with($encoder, 'vp9_vaapi')) {
                $codecs[] = 'vp9';
            }
            if (str_starts_with($encoder, 'vp8_vaapi')) {
                $codecs[] = 'vp8';
            }
            if (str_starts_with($encoder, 'av1_vaapi')) {
                $codecs[] = 'av1';
            }
            if (str_starts_with($encoder, 'mjpeg_vaapi')) {
                $codecs[] = 'mjpeg';
            }
        }

        return $codecs !== [] ? $codecs : ['h264', 'hevc'];
    }

    private function checkHdrSupport(string $ffmpeg_path): bool
    {
        $vainfo = ShellTimeout::gpuTool('vainfo 2>/dev/null || true');

        if (!is_string($vainfo)) {
            return false;
        }

        $lower = strtolower($vainfo);

        return str_contains($lower, '10bit')
            || str_contains($lower, '10-bit')
            || str_contains($lower, 'main10');
    }
}
