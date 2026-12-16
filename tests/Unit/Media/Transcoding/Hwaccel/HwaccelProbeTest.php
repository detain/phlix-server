<?php

namespace Phlix\Tests\Unit\Media\Transcoding\Hwaccel;

use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Phlix\Media\Transcoding\Hwaccel\HwaccelCapability;
use Phlix\Media\Transcoding\Hwaccel\HwaccelProbe;
use Phlix\Media\Transcoding\Hwaccel\VendorProbeInterface;
use Phlix\Media\Transcoding\Hwaccel\VendorProbe\NvencProbe;
use Phlix\Media\Transcoding\Hwaccel\VendorProbe\VaapiProbe;
use Phlix\Media\Transcoding\Hwaccel\VendorProbe\SoftwareProbe;
use Phlix\Media\Transcoding\Hwaccel\VendorProbe\QsvProbe;
use Phlix\Media\Transcoding\Hwaccel\VendorProbe\VideoToolboxProbe;
use Phlix\Media\Transcoding\Hwaccel\VendorProbe\AmfProbe;
use Phlix\Media\Transcoding\Hwaccel\VendorProbe\V4L2Probe;

class HwaccelProbeTest extends TestCase
{
    public function test_probe_returns_map(): void
    {
        $probe = new HwaccelProbe('/usr/bin/ffmpeg');

        $capabilities = $probe->probe();

        foreach ($capabilities as $vendor => $capability) {
            $this->assertIsString($vendor);
            $this->assertInstanceOf(HwaccelCapability::class, $capability);
            $this->assertEquals($vendor, $capability->vendor);
        }
    }

    public function test_is_vendor_available(): void
    {
        $probe = new HwaccelProbe('/usr/bin/ffmpeg');

        $software_available = $probe->isVendorAvailable('software');
        $nvenc_available = $probe->isVendorAvailable('nvenc');
        $invalid_available = $probe->isVendorAvailable('invalid_vendor');

        $this->assertTrue($software_available);
        // nvenc availability is environment-dependent, but the boolean must be
        // consistent with what getAvailableVendors() reports.
        $this->assertSame(
            in_array('nvenc', $probe->getAvailableVendors(), true),
            $nvenc_available
        );
        $this->assertFalse($invalid_available);
    }

    public function test_probe_vendor_fallback(): void
    {
        $probe = new HwaccelProbe('/usr/bin/ffmpeg');

        $software_capability = $probe->probeVendor('software');

        $this->assertInstanceOf(HwaccelCapability::class, $software_capability);
        $this->assertEquals('software', $software_capability->vendor);
    }

    public function test_probe_vendor_returns_null_for_unknown_vendor(): void
    {
        $probe = new HwaccelProbe('/usr/bin/ffmpeg');

        $result = $probe->probeVendor('nonexistent_vendor');

        $this->assertNull($result);
    }

    public function test_get_available_vendors(): void
    {
        $probe = new HwaccelProbe('/usr/bin/ffmpeg');

        $vendors = $probe->getAvailableVendors();

        $this->assertContains('software', $vendors);
    }

    public function test_get_vendor_probe(): void
    {
        $probe = new HwaccelProbe('/usr/bin/ffmpeg');

        $software_probe = $probe->getVendorProbe('software');
        $nvenc_probe = $probe->getVendorProbe('nvenc');
        $invalid_probe = $probe->getVendorProbe('invalid');

        $this->assertInstanceOf(SoftwareProbe::class, $software_probe);
        $this->assertInstanceOf(NvencProbe::class, $nvenc_probe);
        $this->assertNull($invalid_probe);
    }

    public function test_clear_cache(): void
    {
        $probe = new HwaccelProbe('/usr/bin/ffmpeg');

        $probe->probe();
        $probe->clearCache();

        $capabilities1 = $probe->probe();
        $capabilities2 = $probe->probe();

        $this->assertEquals($capabilities1, $capabilities2);
    }

    public function test_all_vendor_probes_registered(): void
    {
        $probe = new HwaccelProbe('/usr/bin/ffmpeg');

        $this->assertInstanceOf(NvencProbe::class, $probe->getVendorProbe('nvenc'));
        $this->assertInstanceOf(VaapiProbe::class, $probe->getVendorProbe('vaapi'));
        $this->assertInstanceOf(QsvProbe::class, $probe->getVendorProbe('qsv'));
        $this->assertInstanceOf(VideoToolboxProbe::class, $probe->getVendorProbe('videotoolbox'));
        $this->assertInstanceOf(AmfProbe::class, $probe->getVendorProbe('amf'));
        $this->assertInstanceOf(V4L2Probe::class, $probe->getVendorProbe('v4l2'));
        $this->assertInstanceOf(SoftwareProbe::class, $probe->getVendorProbe('software'));
    }

    public function test_probe_returns_cached_results(): void
    {
        $probe = new HwaccelProbe('/usr/bin/ffmpeg');

        $result1 = $probe->probe();
        $result2 = $probe->probe();

        $this->assertSame($result1, $result2);
    }

    /** @var list<string> Temp clips created by acceptance tests, removed in tearDown. */
    private array $clips = [];

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->clips as $clip) {
            if (is_string($clip) && file_exists($clip)) {
                unlink($clip);
            }
        }
        $this->clips = [];

        putenv(HwaccelProbe::ACCEPTANCE_ENV);
        putenv(HwaccelProbe::ACCEPTANCE_CLIP_ENV);
    }

    /**
     * A real (empty) file on disk so the gate's `file_exists` check passes;
     * the fake probe never reads it.
     */
    private function make_clip(): string
    {
        $clip = tempnam(sys_get_temp_dir(), 'hwaccel_test_clip_');
        $this->assertIsString($clip);
        $this->clips[] = $clip;

        return $clip;
    }

    /**
     * A controllable fake vendor probe: advertises a capability and reports
     * whatever the acceptance outcome under test demands, counting invocations
     * so the gate's wiring (never called when off, once when on) is pinned.
     *
     * S128/S306 law: a named class, not an anonymous double surfaced through
     * an `object{...}` PHPStan intersection — psalm rejects shapes in return
     * position, and the concrete native type carries ->acceptance_calls for
     * both analyzers.
     */
    private function fake_probe(bool $acceptance_passes): HwaccelFakeVendorProbe
    {
        return new HwaccelFakeVendorProbe($acceptance_passes);
    }

    public function test_acceptance_is_off_by_default_never_encoding(): void
    {
        putenv(HwaccelProbe::ACCEPTANCE_ENV);
        $fake = $this->fake_probe(false);

        $capabilities = (new HwaccelProbe('/usr/bin/ffmpeg', null, ['fake' => $fake]))->probe();

        // The CI-safety law: with no opt-in env an advertised capability is
        // recorded WITHOUT any acceptance encode (a GPU-less box must not
        // shell out to ffmpeg on every probe path).
        $this->assertArrayHasKey('fake', $capabilities);
        $this->assertSame(0, $fake->acceptance_calls);
    }

    public function test_acceptance_failure_downgrades_advertised_capability(): void
    {
        $clip = $this->make_clip();
        putenv(HwaccelProbe::ACCEPTANCE_ENV . '=1');
        putenv(HwaccelProbe::ACCEPTANCE_CLIP_ENV . '=' . $clip);

        $fake = $this->fake_probe(false);

        $capabilities = (new HwaccelProbe('/usr/bin/ffmpeg', null, ['fake' => $fake]))->probe();

        // The core fix: a vendor that advertises but fails the real encode is
        // NOT recorded, so selection falls through to software.
        $this->assertSame([], $capabilities);
        $this->assertSame(1, $fake->acceptance_calls);
    }

    public function test_acceptance_success_records_capability(): void
    {
        $clip = $this->make_clip();
        putenv(HwaccelProbe::ACCEPTANCE_ENV . '=1');
        putenv(HwaccelProbe::ACCEPTANCE_CLIP_ENV . '=' . $clip);

        $fake = $this->fake_probe(true);

        $capabilities = (new HwaccelProbe('/usr/bin/ffmpeg', null, ['fake' => $fake]))->probe();

        $this->assertArrayHasKey('fake', $capabilities);
        $this->assertSame(1, $fake->acceptance_calls);
    }

    public function test_acceptance_disabled_when_configured_clip_missing(): void
    {
        putenv(HwaccelProbe::ACCEPTANCE_ENV . '=1');
        putenv(HwaccelProbe::ACCEPTANCE_CLIP_ENV . '=' . sys_get_temp_dir() . '/no_such_hwaccel_clip.mp4');

        $fake = $this->fake_probe(false);

        $capabilities = (new HwaccelProbe('/usr/bin/ffmpeg', null, ['fake' => $fake]))->probe();

        // A missing clip disables the gate (advertise-only fallback) rather
        // than downgrading every vendor for the operator's typo.
        $this->assertArrayHasKey('fake', $capabilities);
        $this->assertSame(0, $fake->acceptance_calls);
    }
}

/**
 * Recording {@see VendorProbeInterface} double for the acceptance-gate tests:
 * always advertises a 'fake' capability, reports the fixed acceptance outcome
 * it was built with, and counts runAcceptanceTest() calls
 * (built by {@see HwaccelProbeTest::fake_probe()}).
 */
final class HwaccelFakeVendorProbe implements VendorProbeInterface
{
    public int $acceptance_calls = 0;

    public function __construct(private bool $acceptance_passes)
    {
    }

    #[\Override]
    public function getVendorName(): string
    {
        return 'fake';
    }

    #[\Override]
    public function isAvailable(): bool
    {
        return true;
    }

    #[\Override]
    public function probe(string $ffmpeg_path, ?LoggerInterface $logger = null): HwaccelCapability
    {
        return new HwaccelCapability(
            vendor: 'fake',
            encoder: 'fake_encoder',
            decoder: 'fake_decoder',
            supports_hdr_tone_mapping: false,
            supported_codecs: ['h264'],
            supported_profiles: ['main'],
            max_resolution_w: 1920,
            max_resolution_h: 1080,
            max_bitrate: 10000000,
        );
    }

    #[\Override]
    public function runAcceptanceTest(
        string $ffmpeg_path,
        string $test_clip_path,
        ?LoggerInterface $logger = null
    ): bool {
        $this->acceptance_calls++;

        return $this->acceptance_passes;
    }
}
