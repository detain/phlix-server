<?php

/**
 * Phlix media server component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Transcoding;

use Phlix\Media\Transcoding\HardwareAccelerator;
use PHPUnit\Framework\TestCase;

/**
 * S-server-stream-20: behavior pins for the HardwareAccelerator DTO.
 *
 * The probe layer hands one of these to every encoder-command builder; the
 * two predicates below are what decide whether a codec takes the hardware
 * path at all. They had zero test coverage before this step. The strictness
 * facts are the point: {@see HardwareAccelerator::hasEncoder()} is exact-name
 * membership (no prefix games — a caller asking about 'h264' must not be
 * answered true by an 'h264_nvenc' row), while
 * {@see HardwareAccelerator::supportsCodec()} is the prefix scan (an encoder
 * named h264_* IS an h264 encoder). Both directions are pinned, plus the
 * serialized shape the status surface publishes.
 *
 * @see \Phlix\Media\Transcoding\TranscodeManager
 */
final class HardwareAcceleratorTest extends TestCase
{
    public function test_has_encoder_is_exact_name_membership(): void
    {
        $accel = new HardwareAccelerator('nvenc', ['h264_nvenc', 'hevc_nvenc']);

        $this->assertTrue($accel->hasEncoder('h264_nvenc'));
        $this->assertFalse($accel->hasEncoder('av1_nvenc'));
        $this->assertFalse(
            $accel->hasEncoder('h264'),
            'the bare codec name is NOT one of the encoder names — the predicates must not blur.',
        );
    }

    public function test_supports_codec_is_the_encoder_prefix_scan(): void
    {
        $accel = new HardwareAccelerator('nvenc', ['h264_nvenc', 'hevc_nvenc']);

        $this->assertTrue($accel->supportsCodec('h264'));
        $this->assertTrue($accel->supportsCodec('hevc'));
        $this->assertFalse($accel->supportsCodec('av1'));
    }

    public function test_empty_encoder_list_refuses_everything(): void
    {
        $accel = new HardwareAccelerator('none', []);

        $this->assertFalse($accel->hasEncoder('h264_nvenc'));
        $this->assertFalse($accel->supportsCodec('h264'));
    }

    public function test_software_flag_and_serialized_shape(): void
    {
        $accel = new HardwareAccelerator('libx264', ['libx264'], false);

        $this->assertFalse($accel->isHardware, 'a probe may name an encoder set the caller flags as software.');
        $this->assertSame(
            ['name' => 'libx264', 'encoders' => ['libx264'], 'isHardware' => false],
            $accel->toArray(),
        );
        // The default is hardware — the probes only ever list real adapters,
        // and a flipped default would silently mark every adapter software.
        $this->assertTrue((new HardwareAccelerator('nvenc', []))->isHardware);
    }
}
