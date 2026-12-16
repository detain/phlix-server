<?php

/**
 * Phlix media server component: Fingerprinting.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Media\Markers\Fingerprinting;

use Phlix\Common\Process\Bounded;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Shelled fpcalc-based ChromaPrint implementation.
 *
 * Wraps the fpcalc binary through the E-12 {@see Bounded::run()} SSOT: every
 * spawn — including the availability probe that runs inside the factory
 * build — carries a wall-clock deadline, a SIGTERM→grace→SIGKILL ladder and
 * the 1 MiB output cap, so a wedged fpcalc can never park a resident worker.
 * (The legacy path used Bounded::capture(), whose timeout parameter was a
 * vacuous stream_set_timeout relic, plus an unbounded bare CLI exec at boot.)
 * Used as a fallback when FFI is unavailable or disabled.
 *
 * @since 0.12.0
 */
class ChromaPrintShelled implements ChromaPrintInterface
{
    /** @var string Path to the fpcalc binary */
    private string $fpcalcPath;

    /** @var LoggerInterface Logger instance */
    private LoggerInterface $logger;

    /** @var int Timeout for fpcalc execution in seconds */
    private const TIMEOUT_SECONDS = 60;

    /** @var int SIGTERM-to-SIGKILL grace seconds for the Bounded kill ladder */
    private const KILL_GRACE_SECONDS = 5;

    /** @var int Deadline seconds for the availability probe spawn */
    private const AVAILABILITY_TIMEOUT_SECONDS = 5;

    /** @var int Effective fpcalc deadline seconds (TIMEOUT_SECONDS unless overridden) */
    private int $timeoutSeconds;

    /**
     * Creates a new ChromaPrintShelled instance.
     *
     * @param string $fpcalcPath Path to the fpcalc binary
     * @param LoggerInterface|null $logger Optional PSR logger
     * @param int|null $timeoutSeconds Optional fpcalc deadline (test seam,
     *                                 ComskipRunner precedent); null or
     *                                 non-positive = TIMEOUT_SECONDS.
     *
     * @since 0.12.0
     */
    public function __construct(
        string $fpcalcPath,
        ?LoggerInterface $logger = null,
        ?int $timeoutSeconds = null
    ) {
        $this->fpcalcPath = $fpcalcPath;
        $this->logger = $logger ?? new NullLogger();
        $this->timeoutSeconds = ($timeoutSeconds !== null && $timeoutSeconds > 0)
            ? $timeoutSeconds
            : self::TIMEOUT_SECONDS;
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function fingerprint(string $path): string
    {
        if (!file_exists($path)) {
            throw new ChromaPrintFingerprintFailedException(
                sprintf('File not found: %s', $path)
            );
        }

        $cmd = sprintf(
            '%s %s 2>/dev/null',
            escapeshellarg($this->fpcalcPath),
            escapeshellarg($path)
        );

        $this->logger->debug('Running fpcalc', ['command' => $cmd]);

        // E-12: the deadline-enforcing entry of the Bounded SSOT replaces the
        // legacy capture() mode — capture()'s timeout parameter was a vacuous
        // stream_set_timeout relic that never interrupted the blocking read.
        // The child's own `2>/dev/null` redirect keeps the captured stderr
        // empty, so the 'Unknown error' fallback shape below is unchanged.
        $result = Bounded::run($cmd, null, $this->timeoutSeconds, self::KILL_GRACE_SECONDS);

        if ($result === null) {
            throw new ChromaPrintFingerprintFailedException(
                sprintf('Failed to start fpcalc process for %s', $path)
            );
        }

        if ($result->timedOut) {
            $this->logger->error('fpcalc timed out', [
                'path' => $path,
                'timeout' => $this->timeoutSeconds,
            ]);
            throw new ChromaPrintFingerprintFailedException(
                sprintf('fpcalc timed out after %d s for %s', $this->timeoutSeconds, $path)
            );
        }

        if ($result->exitCode !== 0) {
            $this->logger->error('fpcalc failed', [
                'path' => $path,
                'exit_code' => $result->exitCode,
                'stderr' => $result->stderr,
            ]);
            throw new ChromaPrintFingerprintFailedException(
                sprintf(
                    'fpcalc exited with code %d for %s: %s',
                    $result->exitCode,
                    $path,
                    trim($result->stderr ?: 'Unknown error')
                )
            );
        }

        $fingerprint = $this->parseFingerprintOutput($result->stdout);

        if ($fingerprint === '') {
            throw new ChromaPrintFingerprintFailedException(
                sprintf('No FINGERPRINT= line found in fpcalc output for %s', $path)
            );
        }

        return $fingerprint;
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function isAvailable(): bool
    {
        if (!file_exists($this->fpcalcPath)) {
            $this->logger->debug('fpcalc binary not found', ['path' => $this->fpcalcPath]);
            return false;
        }

        if (!is_executable($this->fpcalcPath)) {
            $this->logger->debug('fpcalc binary not executable', ['path' => $this->fpcalcPath]);
            return false;
        }

        $cmd = sprintf('%s -help 2>/dev/null', escapeshellarg($this->fpcalcPath));
        $result = Bounded::run(
            $cmd,
            null,
            self::AVAILABILITY_TIMEOUT_SECONDS,
            self::KILL_GRACE_SECONDS
        );

        if ($result !== null && !$result->timedOut && str_contains($result->stdout, 'Usage')) {
            $this->logger->debug('fpcalc is available', ['path' => $this->fpcalcPath]);
            return true;
        }

        $this->logger->debug('fpcalc binary not functional', ['path' => $this->fpcalcPath]);
        return false;
    }

    /**
     * Parse the FINGERPRINT= line from fpcalc stdout.
     *
     * @param string $output The stdout output from fpcalc
     *
     * @return string The fingerprint value or empty string if not found
     *
     * @since 0.12.0
     */
    private function parseFingerprintOutput(string $output): string
    {
        $lines = explode("\n", trim($output));

        foreach ($lines as $line) {
            if (str_starts_with($line, 'FINGERPRINT=')) {
                return substr($line, 12);
            }
        }

        return '';
    }
}
