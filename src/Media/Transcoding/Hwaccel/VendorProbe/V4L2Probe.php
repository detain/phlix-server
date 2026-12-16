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
 * V4L2 (Video4Linux2) hardware acceleration probe.
 *
 * Detects V4L2 encode/decode support for various codecs.
 *
 * @since 0.11.0
 */
class V4L2Probe implements VendorProbeInterface
{
    use CodecEncoderMapping;

    private const VENDOR_NAME = 'v4l2';

    /** Every V4L2 m2m encoder ffmpeg lists is named `<codec>` + this suffix. */
    private const ENCODER_SUFFIX = '_v4l2m2m';

    /** The codec whose encoder names the capability's default line. */
    private const PRIMARY_CODEC = 'h264';

    #[\Override]
    public function getVendorName(): string
    {
        return self::VENDOR_NAME;
    }

    #[\Override]
    public function isAvailable(): bool
    {
        if (!is_dir('/dev/media0') && !is_dir('/dev/media1')) {
            $devices = glob('/dev/media*');
            if ($devices === false || $devices === []) {
                return false;
            }
        }

        $output = ShellTimeout::gpuTool('v4l2-ctl --list-devices 2>/dev/null || true');

        return is_string($output) && trim($output) !== '';
    }

    #[\Override]
    public function probe(string $ffmpeg_path, ?LoggerInterface $logger = null): ?HwaccelCapability
    {
        if (!$this->isAvailable()) {
            $logger?->debug('V4L2 not available: no media devices found');
            return null;
        }

        $encoders = $this->getEncoders($ffmpeg_path);
        if ($encoders === []) {
            $logger?->debug('V4L2 encoders not found in ffmpeg');
            return null;
        }

        // `ffmpeg -encoders` lists names ALPHABETICALLY: h264 leads the m2m
        // set today, but the selection must not depend on that accident —
        // key the capability by codec. See the encoderForCodec() docblock on
        // HwaccelCapability for the av1_vaapi-first footgun law.
        $encoders_by_codec = $this->mapEncodersByCodec($encoders);
        $primary_encoder = $this->primaryCodecEncoder($encoders_by_codec, $encoders);
        $supported_codecs = $this->detectSupportedCodecs($encoders);

        return new HwaccelCapability(
            vendor: self::VENDOR_NAME,
            encoder: $primary_encoder,
            decoder: $primary_encoder,
            supports_hdr_tone_mapping: false,
            supported_codecs: $supported_codecs,
            supported_profiles: ['main', 'high'],
            max_resolution_w: 1920,
            max_resolution_h: 1080,
            max_bitrate: 20000000,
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

        $output_file = sys_get_temp_dir() . '/v4l2_test_' . uniqid() . '.mp4';

        try {
            $cmd = sprintf(
                '%s -y -i %s -c:v h264_v4l2m2m -t 1 -frames 1 %s 2>&1',
                escapeshellarg($ffmpeg_path),
                escapeshellarg($test_clip_path),
                escapeshellarg($output_file)
            );

            $logger?->debug('Running V4L2 acceptance test', ['command' => $cmd]);

            exec($cmd, $output, $exit_code);
            $success = $exit_code === 0 && file_exists($output_file);

            if (file_exists($output_file)) {
                unlink($output_file);
            }

            return $success;
        } catch (\Throwable $e) {
            $logger?->error('V4L2 acceptance test failed', ['error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * @return array<string>
     */
    private function getEncoders(string $ffmpeg_path): array
    {
        $cmd = sprintf('%s -encoders 2>/dev/null | grep v4l2m2m', escapeshellarg($ffmpeg_path));
        $output = ShellTimeout::ffmpegProbe($cmd);
        $encoders = [];

        if (is_string($output) && preg_match_all('/([\w]+_v4l2m2m)\s/', $output, $matches)) {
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

        foreach ($encoders as $iterableValue) {
            $encoder = $iterableValue;
            if (str_starts_with($encoder, 'h264_v4l2m2m')) {
                $codecs[] = 'h264';
            }
            if (str_starts_with($encoder, 'hevc_v4l2m2m')) {
                $codecs[] = 'hevc';
            }
            if (str_starts_with($encoder, 'vp8_v4l2m2m')) {
                $codecs[] = 'vp8';
            }
            if (str_starts_with($encoder, 'vp9_v4l2m2m')) {
                $codecs[] = 'vp9';
            }
            if (str_starts_with($encoder, 'mpeg4_v4l2m2m')) {
                $codecs[] = 'mpeg4';
            }
            if (str_starts_with($encoder, 'mpeg2_v4l2m2m')) {
                $codecs[] = 'mpeg2';
            }
        }

        return $codecs !== [] ? $codecs : ['h264'];
    }
}
