<?php

/**
 * Phlix media server component: Hwaccel.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Media\Transcoding\Hwaccel;

use Phlix\Common\Env\EnvConfig;
use Phlix\Media\Transcoding\Hwaccel\VendorProbe\AmfProbe;
use Phlix\Media\Transcoding\Hwaccel\VendorProbe\NvencProbe;
use Phlix\Media\Transcoding\Hwaccel\VendorProbe\QsvProbe;
use Phlix\Media\Transcoding\Hwaccel\VendorProbe\SoftwareProbe;
use Phlix\Media\Transcoding\Hwaccel\VendorProbe\V4L2Probe;
use Phlix\Media\Transcoding\Hwaccel\VendorProbe\VaapiProbe;
use Phlix\Media\Transcoding\Hwaccel\VendorProbe\VideoToolboxProbe;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Hardware acceleration probe that detects available GPU encoders.
 *
 * Runs a suite of vendor-specific probes to detect available hardware
 * acceleration support at startup. Results are cached and used by
 * HwaccelRegistry for codec decision making.
 *
 * @since 0.11.0
 */
class HwaccelProbe
{
    /**
     * Opt-in knob that exercises every advertised capability with a real
     * acceptance encode (see {@see acceptanceClip()}).
     */
    public const ACCEPTANCE_ENV = 'PHLIX_HWACCEL_ACCEPTANCE';

    /**
     * Test clip used by the opt-in acceptance runs; defaults to the path
     * config/hwaccel_base.php documents as `test_clip_path`.
     */
    public const ACCEPTANCE_CLIP_ENV = 'PHLIX_HWACCEL_TEST_CLIP';

    /** Default acceptance clip (kept in lockstep with config/hwaccel_base.php). */
    private const DEFAULT_TEST_CLIP = '/tmp/hwaccel_probe_test.mp4';

    /** @var array<string, VendorProbeInterface> */
    private array $vendor_probes;

    private string $ffmpeg_path;

    private LoggerInterface $logger;

    /** @var array<string, HwaccelCapability>|null */
    private ?array $cached_capabilities = null;

    /**
     * Creates a new HwaccelProbe instance.
     *
     * @param string $ffmpeg_path Path to the FFmpeg binary
     * @param LoggerInterface|null $logger Optional PSR logger for debug output
     * @param array<string, VendorProbeInterface>|null $vendor_probes
     *        Optional replacement for the seven built-in vendor probes (test
     *        seam: fakes prove the acceptance downgrade without a GPU). Every
     *        production caller leaves it null and gets the real suite.
     */
    public function __construct(
        string $ffmpeg_path,
        ?LoggerInterface $logger = null,
        ?array $vendor_probes = null
    ) {
        $this->ffmpeg_path = $ffmpeg_path;
        $this->logger = $logger ?? new NullLogger();

        $this->vendor_probes = $vendor_probes ?? [
            'nvenc' => new NvencProbe(),
            'vaapi' => new VaapiProbe(),
            'qsv' => new QsvProbe(),
            'videotoolbox' => new VideoToolboxProbe(),
            'amf' => new AmfProbe(),
            'v4l2' => new V4L2Probe(),
            'software' => new SoftwareProbe(),
        ];
    }

    /**
     * Runs the full probe suite and returns capabilities keyed by vendor name.
     *
     * @return array<string, HwaccelCapability> Map of vendor name to capability
     *
     * @since 0.11.0
     */
    public function probe(): array
    {
        if ($this->cached_capabilities !== null) {
            return $this->cached_capabilities;
        }

        $capabilities = [];
        $acceptance_clip = $this->acceptanceClip();

        foreach ($this->vendor_probes as $vendor => $probe) {
            $this->logger->debug('Probing vendor', ['vendor' => $vendor]);

            try {
                $capability = $probe->probe($this->ffmpeg_path, $this->logger);

                if ($capability !== null) {
                    if (
                        $acceptance_clip !== null
                        && !$probe->runAcceptanceTest($this->ffmpeg_path, $acceptance_clip, $this->logger)
                    ) {
                        // Advertised but not proven: the vendor is recorded
                        // NOT available, so selection falls to software via
                        // the registry's fallback rules (opt-in acceptance,
                        // finding phlix-server-stream-009).
                        $this->logger->warning('Vendor acceptance test failed; capability downgraded', [
                            'vendor' => $vendor,
                        ]);
                        continue;
                    }

                    $capabilities[$vendor] = $capability;
                    $this->logger->info('Vendor available', [
                        'vendor' => $vendor,
                        'encoder' => $capability->encoder,
                        'codecs' => $capability->supported_codecs,
                    ]);
                }
            } catch (\Throwable $e) {
                $this->logger->warning('Vendor probe failed', [
                    'vendor' => $vendor,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $this->cached_capabilities = $capabilities;

        return $capabilities;
    }

    /**
     * Quick check: is a specific vendor available?
     *
     * @param string $vendor Vendor name to check (e.g., 'nvenc', 'vaapi', 'qsv')
     *
     * @return bool True if the vendor is available
     *
     * @since 0.11.0
     */
    public function isVendorAvailable(string $vendor): bool
    {
        $capabilities = $this->probe();

        return isset($capabilities[$vendor]);
    }

    /**
     * Run vendor-specific acceptance test (encode a 1-second test clip).
     *
     * @param string $vendor Vendor name to probe
     * @param string $test_clip_path Path to a test clip for encoding
     *
     * @return HwaccelCapability|null Capability if the vendor is available and passes the test, null otherwise
     *
     * @since 0.11.0
     */
    public function probeVendor(string $vendor, string $test_clip_path = ''): ?HwaccelCapability
    {
        if (!isset($this->vendor_probes[$vendor])) {
            $this->logger->warning('Unknown vendor', ['vendor' => $vendor]);
            return null;
        }

        $probe = $this->vendor_probes[$vendor];

        if (!$probe->isAvailable()) {
            $this->logger->debug('Vendor not available', ['vendor' => $vendor]);
            return null;
        }

        if ($test_clip_path !== '' && file_exists($test_clip_path)) {
            if (!$probe->runAcceptanceTest($this->ffmpeg_path, $test_clip_path, $this->logger)) {
                $this->logger->warning('Vendor acceptance test failed', ['vendor' => $vendor]);
                return null;
            }
        }

        return $probe->probe($this->ffmpeg_path, $this->logger);
    }

    /**
     * Gets all available vendor names.
     *
     * @return array<string>
     *
     * @since 0.11.0
     */
    public function getAvailableVendors(): array
    {
        $capabilities = $this->probe();

        return array_keys($capabilities);
    }

    /**
     * Gets a specific vendor probe by name.
     *
     * @param string $vendor Vendor name
     *
     * @return VendorProbeInterface|null
     *
     * @since 0.11.0
     */
    public function getVendorProbe(string $vendor): ?VendorProbeInterface
    {
        return $this->vendor_probes[$vendor] ?? null;
    }

    /**
     * Resolve the opt-in acceptance clip from the environment.
     *
     * Default OFF: CI hosts without a GPU (or with a flaky one) must never
     * stall or fail on a real encode, so the plain advertise-only probe path
     * stays the production default. An operator turns it on per host with
     * `PHLIX_HWACCEL_ACCEPTANCE=1`, optionally pointing
     * `PHLIX_HWACCEL_TEST_CLIP` at a clip (default: the path the bundled
     * hwaccel config already documents). A configured-but-missing clip
     * disables the gate rather than failing the whole probe.
     *
     * @return string|null Usable clip path, or null when acceptance is off.
     */
    private function acceptanceClip(): ?string
    {
        if (!EnvConfig::bool(self::ACCEPTANCE_ENV, false)) {
            return null;
        }

        $clip = EnvConfig::text(self::ACCEPTANCE_CLIP_ENV, self::DEFAULT_TEST_CLIP);

        if ($clip === '' || !file_exists($clip)) {
            $this->logger->warning('Hwaccel acceptance enabled but test clip missing', [
                'clip' => $clip,
            ]);

            return null;
        }

        return $clip;
    }

    /**
     * Clears the cached probe results to force a re-probe.
     *
     * @since 0.11.0
     */
    public function clearCache(): void
    {
        $this->cached_capabilities = null;
    }
}
