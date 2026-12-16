<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Transcoding\Hwaccel\ToneMapping\Vendor;

use PHPUnit\Framework\TestCase;
use Phlix\Media\Transcoding\Hwaccel\ToneMapping\HdrMetadata;
use Phlix\Media\Transcoding\Hwaccel\ToneMapping\Vendor\VaapiToneMapper;

class VaapiToneMapperTest extends TestCase
{
    private VaapiToneMapper $toneMapper;

    #[\Override]
    protected function setUp(): void
    {
        putenv(VaapiToneMapper::RENDER_DEVICE_ENV);
        $this->toneMapper = new VaapiToneMapper();
    }

    #[\Override]
    protected function tearDown(): void
    {
        putenv(VaapiToneMapper::RENDER_DEVICE_ENV);
    }

    public function test_vendor_name(): void
    {
        $this->assertSame('vaapi', $this->toneMapper->getVendor());
    }

    public function test_supports_hardware_tone_mapping(): void
    {
        $this->assertTrue($this->toneMapper->supportsHardwareToneMapping());
    }

    public function test_vaapi_tonemap_args(): void
    {
        $hdr = new HdrMetadata(
            color_space: 'bt2020nc',
            color_transfer: 'smpte2084',
            color_primaries: 'bt2020',
            max_luminance: 1000.0,
            avg_luminance: 200.0
        );

        $chain = $this->toneMapper->getFilterChain($hdr);

        $this->assertStringContainsString('tonemap_vaapi', $chain->metadata_filter);
        $this->assertStringContainsString('hwupload', $chain->input_filtergraph);
        $this->assertContains('-hwaccel', $chain->ffmpeg_args);
        $this->assertContains('vaapi', $chain->ffmpeg_args);
    }

    public function test_scale_vaapi_output(): void
    {
        $hdr = new HdrMetadata(
            color_space: 'bt2020nc',
            color_transfer: 'smpte2084',
            color_primaries: 'bt2020',
            max_luminance: 1000.0,
            avg_luminance: 200.0
        );

        $chain = $this->toneMapper->getFilterChain($hdr);

        $this->assertStringContainsString('scale_vaapi', $chain->output_filtergraph);
    }

    public function test_hwaccel_device_in_args(): void
    {
        $hdr = new HdrMetadata(
            color_space: 'bt2020nc',
            color_transfer: 'smpte2084',
            color_primaries: 'bt2020',
            max_luminance: 1000.0,
            avg_luminance: 200.0
        );

        $chain = $this->toneMapper->getFilterChain($hdr);

        $this->assertContains('-hwaccel_device', $chain->ffmpeg_args);
        $this->assertContains('/dev/dri/renderD128', $chain->ffmpeg_args);

        $deviceIndex = array_search('-hwaccel_device', $chain->ffmpeg_args, true);
        $this->assertIsInt($deviceIndex);
        $this->assertSame('/dev/dri/renderD128', $chain->ffmpeg_args[$deviceIndex + 1]);
    }

    public function test_injected_device_replaces_the_default_render_node(): void
    {
        $hdr = new HdrMetadata(
            color_space: 'bt2020nc',
            color_transfer: 'smpte2084',
            color_primaries: 'bt2020',
            max_luminance: 1000.0,
            avg_luminance: 200.0
        );

        $chain = (new VaapiToneMapper('/dev/dri/renderD130'))->getFilterChain($hdr);

        $deviceIndex = array_search('-hwaccel_device', $chain->ffmpeg_args, true);
        $this->assertIsInt($deviceIndex);
        $this->assertSame('/dev/dri/renderD130', $chain->ffmpeg_args[$deviceIndex + 1]);
        $this->assertNotContains('/dev/dri/renderD128', $chain->ffmpeg_args);
    }

    public function test_env_configured_device_is_honored(): void
    {
        $hdr = new HdrMetadata(
            color_space: 'bt2020nc',
            color_transfer: 'smpte2084',
            color_primaries: 'bt2020',
            max_luminance: 1000.0,
            avg_luminance: 200.0
        );

        putenv(VaapiToneMapper::RENDER_DEVICE_ENV . '=/dev/dri/renderD131');

        $chain = (new VaapiToneMapper())->getFilterChain($hdr);

        $deviceIndex = array_search('-hwaccel_device', $chain->ffmpeg_args, true);
        $this->assertIsInt($deviceIndex);
        $this->assertSame('/dev/dri/renderD131', $chain->ffmpeg_args[$deviceIndex + 1]);
        $this->assertNotContains('/dev/dri/renderD128', $chain->ffmpeg_args);
    }
}
