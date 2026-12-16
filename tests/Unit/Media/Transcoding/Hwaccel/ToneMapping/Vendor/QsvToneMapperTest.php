<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Transcoding\Hwaccel\ToneMapping\Vendor;

use PHPUnit\Framework\TestCase;
use Phlix\Media\Transcoding\Hwaccel\ToneMapping\HdrMetadata;
use Phlix\Media\Transcoding\Hwaccel\ToneMapping\Vendor\QsvToneMapper;

class QsvToneMapperTest extends TestCase
{
    private QsvToneMapper $toneMapper;

    #[\Override]
    protected function setUp(): void
    {
        putenv(QsvToneMapper::RENDER_DEVICE_ENV);
        $this->toneMapper = new QsvToneMapper();
    }

    #[\Override]
    protected function tearDown(): void
    {
        putenv(QsvToneMapper::RENDER_DEVICE_ENV);
    }

    public function test_vendor_name(): void
    {
        $this->assertSame('qsv', $this->toneMapper->getVendor());
    }

    public function test_supports_hardware_tone_mapping(): void
    {
        $this->assertTrue($this->toneMapper->supportsHardwareToneMapping());
    }

    public function test_vpp_tone_mapping_args(): void
    {
        $hdr = new HdrMetadata(
            color_space: 'bt2020nc',
            color_transfer: 'smpte2084',
            color_primaries: 'bt2020',
            max_luminance: 1000.0,
            avg_luminance: 200.0
        );

        $chain = $this->toneMapper->getFilterChain($hdr);

        $this->assertStringContainsString('vpp_tonemap', $chain->output_filtergraph);
        $this->assertStringContainsString('mode=1', $chain->output_filtergraph);
    }

    public function test_scale_qsv_in_output(): void
    {
        $hdr = new HdrMetadata(
            color_space: 'bt2020nc',
            color_transfer: 'smpte2084',
            color_primaries: 'bt2020',
            max_luminance: 1000.0,
            avg_luminance: 200.0
        );

        $chain = $this->toneMapper->getFilterChain($hdr);

        $this->assertStringContainsString('scale_qsv', $chain->output_filtergraph);
        $this->assertStringContainsString('format=nv12', $chain->output_filtergraph);
    }

    public function test_qsv_device_in_args(): void
    {
        $hdr = new HdrMetadata(
            color_space: 'bt2020nc',
            color_transfer: 'smpte2084',
            color_primaries: 'bt2020',
            max_luminance: 1000.0,
            avg_luminance: 200.0
        );

        $chain = $this->toneMapper->getFilterChain($hdr);

        $this->assertContains('-hwaccel', $chain->ffmpeg_args);
        $this->assertContains('qsv', $chain->ffmpeg_args);
        $this->assertContains('-qsv_device', $chain->ffmpeg_args);
        $this->assertContains('/dev/dri/renderD128', $chain->ffmpeg_args);
        $deviceIndex = array_search('-qsv_device', $chain->ffmpeg_args, true);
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

        $chain = (new QsvToneMapper('/dev/dri/renderD130'))->getFilterChain($hdr);

        $deviceIndex = array_search('-qsv_device', $chain->ffmpeg_args, true);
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

        putenv(QsvToneMapper::RENDER_DEVICE_ENV . '=/dev/dri/renderD131');

        $chain = (new QsvToneMapper())->getFilterChain($hdr);

        $deviceIndex = array_search('-qsv_device', $chain->ffmpeg_args, true);
        $this->assertIsInt($deviceIndex);
        $this->assertSame('/dev/dri/renderD131', $chain->ffmpeg_args[$deviceIndex + 1]);
        $this->assertNotContains('/dev/dri/renderD128', $chain->ffmpeg_args);
    }

    public function test_zscale_fallback_in_metadata(): void
    {
        $hdr = new HdrMetadata(
            color_space: 'bt2020nc',
            color_transfer: 'smpte2084',
            color_primaries: 'bt2020',
            max_luminance: 1000.0,
            avg_luminance: 200.0
        );

        $chain = $this->toneMapper->getFilterChain($hdr);

        $this->assertStringContainsString('zscale', $chain->metadata_filter);
        $this->assertStringContainsString('transfer=bt709', $chain->metadata_filter);
    }
}
