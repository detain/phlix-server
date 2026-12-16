<?php

/**
 * Phlix media server component: Fingerprinting.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Media\Markers\Fingerprinting;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * FFI-based ChromaPrint implementation — DORMANT, by honest design.
 *
 * The libchromaprint C ABI is context-based: chromaprint_new()/start()/
 * feed()/finish() consume DECODED PCM samples, and
 * chromaprint_get_raw_fingerprint(ctx, &fp) reads the result back
 * (chromaprint_free() releases the context). No export turns a file path
 * into a fingerprint — decoding first needs ffmpeg — so this class can
 * never serve the path-based ChromaPrintInterface contract. isAvailable()
 * therefore always answers false and {@see ChromaPrintFactory} selects the
 * fpcalc subprocess path ({@see ChromaPrintShelled}), which is the
 * implementation that actually ships.
 *
 * History (phlix-server-library-003): this class once declared and called
 * a fictional path-based symbol that exists in no libchromaprint release,
 * and rebuilt its cdef per call (library-041). The cdef now pins the two
 * real exports above; the handle is memoized for a future PCM producer.
 *
 * @since 0.12.0
 */
class ChromaPrintFfi implements ChromaPrintInterface
{
    /** @var LoggerInterface Logger instance */
    private LoggerInterface $logger;

    /** @var bool Whether FFI is available */
    private ?bool $available = null;

    /** @var \FFI|null Memoized handle (library-041: one cdef per instance) */
    private ?\FFI $ffiHandle = null;

    /**
     * Creates a new ChromaPrintFfi instance.
     *
     * @param LoggerInterface|null $logger Optional PSR logger
     *
     * @since 0.12.0
     */
    public function __construct(?LoggerInterface $logger = null)
    {
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * {@inheritdoc}
     *
     * Fails loudly: the C ABI cannot fingerprint a path; the shipped path
     * is {@see ChromaPrintShelled}.
     */
    #[\Override]
    public function fingerprint(string $path): string
    {
        throw new ChromaPrintNotAvailableException(
            'libchromaprint fingerprints decoded PCM through a context, not '
            . 'file paths; the fpcalc subprocess implementation is the '
            . 'shipped path (phlix-server-library-003).'
        );
    }

    /**
     * {@inheritdoc}
     *
     * Always false: the path contract cannot be served even when the
     * library loads. The verdict is memoized.
     */
    #[\Override]
    public function isAvailable(): bool
    {
        if ($this->available !== null) {
            return $this->available;
        }

        $this->available = false;

        if (!extension_loaded('FFI')) {
            $this->logger->debug('FFI extension not loaded');
            return false;
        }

        if (!ini_get('ffi.enable')) {
            $this->logger->debug('FFI is disabled via ini setting');
            return false;
        }

        if ($this->ffi() === null) {
            $this->logger->debug('libchromaprint shared library not found');
            return false;
        }

        $this->logger->info(
            'ChromaPrintFfi: libchromaprint loaded, but the C ABI cannot '
            . 'fingerprint a path; ChromaPrintShelled (fpcalc) serves the '
            . 'contract'
        );
        return false;
    }

    /**
     * Build the FFI handle once (library-041: no per-call cdef, no
     * per-call library hunt) or null if the library is missing or the
     * real-ABI cdef fails to load.
     */
    private function ffi(): ?\FFI
    {
        if ($this->ffiHandle !== null) {
            return $this->ffiHandle;
        }

        $libPath = $this->findLibrary();
        if ($libPath === null) {
            return null;
        }

        try {
            $this->ffiHandle = \FFI::cdef($this->getFFIDecls(), $libPath);
        } catch (\FFI\Exception $e) {
            $this->logger->debug('ChromaPrint FFI cdef failed', ['error' => $e->getMessage()]);
            return null;
        }

        return $this->ffiHandle;
    }

    /**
     * Find the libchromaprint shared library.
     *
     * @return string|null Path to library or null if not found
     */
    private function findLibrary(): ?string
    {
        $possiblePaths = [
            '/usr/lib/libchromaprint.so',
            '/usr/lib64/libchromaprint.so',
            '/usr/local/lib/libchromaprint.so',
            '/usr/local/lib64/libchromaprint.so',
            'libchromaprint.so',
        ];

        foreach ($possiblePaths as $path) {
            if (file_exists($path)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * Get FFI C declarations for libchromaprint.
     *
     * The REAL exported ABI (phlix-server-library-003): the raw-fingerprint
     * reader over a finished context and the context releaser that must
     * pair with it. Nothing here fabricates a path-based export; a wired
     * PCM producer must complete the lifecycle by releasing whatever
     * outputs it obtains before chromaprint_free() on the context.
     *
     * @return string C function declarations
     */
    private function getFFIDecls(): string
    {
        return '
        void chromaprint_get_raw_fingerprint(const void* ctx, char** fingerprint);
        void chromaprint_free(void* ctx);
        ';
    }
}
