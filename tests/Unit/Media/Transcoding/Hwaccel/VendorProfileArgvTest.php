<?php

/**
 * Phlix media server component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Transcoding\Hwaccel;

use Phlix\Media\Transcoding\Hwaccel\HwaccelCapability;
use Phlix\Media\Transcoding\Hwaccel\Profiles\AmfProfile;
use Phlix\Media\Transcoding\Hwaccel\Profiles\V4L2Profile;
use Phlix\Media\Transcoding\Hwaccel\Profiles\VideoToolboxProfile;
use PHPUnit\Framework\TestCase;

/**
 * S-server-stream-20: argv-construction pins for the three vendor encoder
 * profiles (AMF / V4L2 / VideoToolbox).
 *
 * The vendor profiles translate a probe capability and a quality request into
 * the ffmpeg flag strings the encoder command is built from. None of it had a
 * test before this step, so every flag below is now pinned as observable
 * behavior: device-argument shapes, codec-argument strings, preset maps,
 * bitrate arms (AMF's maxrate vs V4L2's bare -b:v vs VideoToolbox's
 * quality-mode -q:v 70 fallback), the shared filter-chain builder, the
 * per-vendor concurrency ceilings, and the AbstractHwaccelProfile codec-map
 * fallback (unknown codec codes to the hardcoded 'h264_nvenc' name — a real
 * quirk this suite pins as CURRENT truth rather than silently wishing away;
 * it is only reachable when a caller asks a profile for a codec outside its
 * map, which the capability probe never advertises).
 *
 * @see AmfProfile
 * @see V4L2Profile
 * @see VideoToolboxProfile
 */
final class VendorProfileArgvTest extends TestCase
{
    private function amfCapability(array $extraArgs = []): HwaccelCapability
    {
        return new HwaccelCapability('amf', 'h264_amf', 'h264_amf', false, ['h264', 'hevc'], [], 1920, 1080, 0, $extraArgs);
    }

    public function test_amf_device_argument_ignores_the_device_and_pins_d3d11va(): void
    {
        $profile = new AmfProfile();

        $this->assertSame('amf', $profile->getVendor());
        $this->assertSame(' -hwaccel d3d11va', $profile->getInputDeviceArgs($this->amfCapability()));
        $this->assertSame(
            ' -hwaccel d3d11va',
            $profile->getInputDeviceArgs($this->amfCapability(['device' => '/dev/ignored-by-amf'])),
            'AMF derives its device from the D3D11 runtime; a passed-through device path must not leak into argv.',
        );
    }

    public function test_amf_codec_and_quality_arguments(): void
    {
        $profile = new AmfProfile();

        $this->assertSame(' -c:v h264_amf', $profile->getCodecArg($this->amfCapability(), 'h264'));
        // Zero bitrate: preset only — no -b:v, no -maxrate, no -bf on this vendor.
        $this->assertSame(' -preset quality', $profile->getQualityArgs('medium', 0));
        $this->assertSame(' -preset speed', $profile->getQualityArgs('ultra', 0));
        $this->assertSame(' -preset balanced', $profile->getQualityArgs('high', 0));
        $this->assertSame(' -preset speed', $profile->getQualityArgs('low', 0));
        $this->assertSame(' -preset quality', $profile->getQualityArgs('nonsense', 0));
        // Bitrate arm: maxrate is the 1.5x int-cast of the target.
        $this->assertSame(' -preset balanced -b:v 4000000 -maxrate 6000000', $profile->getQualityArgs('high', 4_000_000));
    }

    public function test_amf_encoder_name_map_and_the_hardcoded_fallback(): void
    {
        $profile = new AmfProfile();

        $this->assertSame('h264_amf', $profile->getEncoderName('h264'));
        $this->assertSame('hevc_amf', $profile->getEncoderName('HEVC'), 'lookup is case-folded');
        // Pinned CURRENT behavior: the abstract fallback names the NVENC
        // encoder for every vendor. Reachable only for codecs the probe never
        // advertises; recorded here so a future change is a disclosed one.
        $this->assertSame('h264_nvenc', $profile->getEncoderName('av1'));
    }

    public function test_vendor_profiles_share_the_filter_chain_builder(): void
    {
        foreach ([new AmfProfile(), new V4L2Profile(), new VideoToolboxProfile()] as $profile) {
            $this->assertSame('', $profile->getFilterArgs([]), $profile->getVendor() . ': no filters, no flag');
            $this->assertSame(
                ' -vf "deinterlace=1,hqdn3d,scale=-2:720,foo"',
                $profile->getFilterArgs(['deinterlace', 'denoise', 'scale', 'foo']),
                $profile->getVendor() . ': requested filters map and unknown names pass through, comma-joined.',
            );
        }
    }

    public function test_v4l2_device_argument_uses_the_probe_device_with_a_default(): void
    {
        $profile = new V4L2Profile();

        $this->assertSame('v4l2', $profile->getVendor());
        $this->assertSame(
            ' -input_format h264 -i /dev/video9',
            $profile->getInputDeviceArgs(new HwaccelCapability(
                'v4l2',
                'h264_v4l2m2m',
                'h264_v4l2m2m',
                false,
                ['h264'],
                [],
                1920,
                1080,
                0,
                ['device' => '/dev/video9'],
            )),
        );
        $this->assertSame(
            ' -input_format h264 -i /dev/video0',
            $profile->getInputDeviceArgs(new HwaccelCapability(
                'v4l2',
                'h264_v4l2m2m',
                'h264_v4l2m2m',
                false,
                ['h264'],
                [],
                1920,
                1080,
                0,
            )),
            'A probe without an extra device argument still codes the historical default.',
        );
    }

    public function test_v4l2_codec_and_quality_arguments_carry_no_maxrate(): void
    {
        $profile = new V4L2Profile();

        $this->assertSame(' -c:v h264_v4l2m2m -output_fmt yuv420p', $profile->getCodecArg(
            new HwaccelCapability('v4l2', 'h264_v4l2m2m', 'h264_v4l2m2m', false, ['h264'], [], 1920, 1080, 0),
            // r1 review cure: the V4L2 builder takes the codec EXPLICITLY
            // (HwaccelCapability, string $codec) — unlike the AMF leg this
            // method never infers it from the capability. Passing one argument
            // was an ArgumentCountError, not a behavior fact.
            'h264',
        ));
        $this->assertSame(' -preset slow', $profile->getQualityArgs('medium', 0));
        $this->assertSame(' -preset fast', $profile->getQualityArgs('ultra', 0));
        $this->assertSame(' -preset medium', $profile->getQualityArgs('high', 0));
        $this->assertSame(' -preset ultrafast', $profile->getQualityArgs('low', 0));
        $this->assertSame(' -preset slow', $profile->getQualityArgs('nonsense', 0));
        $this->assertSame(' -preset medium -b:v 2500000', $profile->getQualityArgs('high', 2_500_000));
        $this->assertStringNotContainsString('-maxrate', $profile->getQualityArgs('high', 2_500_000));
    }

    public function test_videotoolbox_codec_and_quality_arguments_fall_back_to_constant_quality(): void
    {
        $profile = new VideoToolboxProfile();

        $this->assertSame('videotoolbox', $profile->getVendor());
        $this->assertSame(' -hwaccel videotoolbox', $profile->getInputDeviceArgs($this->amfCapability()));
        $this->assertSame(' -c:v hevc_videotoolbox', $profile->getCodecArg(
            new HwaccelCapability('videotoolbox', 'hevc_videotoolbox', 'hevc_videotoolbox', false, ['hevc'], [], 1920, 1080, 0),
            'hevc',
        ));
        $this->assertSame(' -preset quality -q:v 70', $profile->getQualityArgs('medium', 0));
        $this->assertSame(' -preset fast -q:v 70', $profile->getQualityArgs('ultra', 0));
        $this->assertSame(' -preset real-time -q:v 70', $profile->getQualityArgs('low', 0));
        $this->assertSame(' -preset balanced -b:v 8000000', $profile->getQualityArgs('high', 8_000_000));
        $this->assertStringNotContainsString('-q:v', $profile->getQualityArgs('high', 8_000_000));
    }

    public function test_per_vendor_concurrency_ceilings_are_pinned(): void
    {
        // These are capacity facts the scheduler composes with — AMF sustains
        // two parallel encodes, V4L2 one, VideoToolbox defers to its own
        // pool (0 = unlimited-by-this-knob). A silent change reshapes
        // simultaneous-encode load, so each value is pinned literally.
        $this->assertSame(2, (new AmfProfile())->getMaxConcurrent());
        $this->assertSame(1, (new V4L2Profile())->getMaxConcurrent());
        $this->assertSame(0, (new VideoToolboxProfile())->getMaxConcurrent());
    }
}
