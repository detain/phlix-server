<?php

/**
 * Phlix media server component: Metadata.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Media\Metadata\Writer;

use RuntimeException;

/**
 * Thrown by {@see SidecarWriter} when its pre-flight refuses a write (S88,
 * ruling R2): the sidecar target directory is missing, degenerate, or not
 * writable — or an image source exceeds the sidecar image cap
 * ({@see SidecarWriter::MAX_SIDECAR_IMAGE_BYTES}, S-server-metadata-30).
 *
 * The S87 interface contract requires `write()` to THROW on failure — the
 * {@see MetadataWriteWorker} catches Throwable per writer and logs a warning,
 * so this exception IS the operator-visible status: its message carries the
 * item id, the exact path, and the reason (missing vs. not writable, with the
 * systemd ReadWritePaths hint for the known prior failure mode — the
 * `/var/artwork` sandbox incident precedent; vs. oversize image). The path
 * slot (and the `targetDir` property) carries the REFUSED path: the target
 * directory for directory refusals, the source image for a copy refusal —
 * mirroring how {@see EmbeddedWriteFailedException} carries the refused media
 * path for its symlink refusal.
 *
 * @since S88
 */
final class SidecarNotWritableException extends RuntimeException
{
    private function __construct(
        public readonly string $itemId,
        public readonly string $targetDir,
        public readonly string $reason,
    ) {
        parent::__construct(sprintf(
            'Sidecar write refused for item %s: %s [%s]',
            $itemId,
            $reason,
            $targetDir,
        ));
    }

    public static function missingDirectory(string $itemId, string $targetDir): self
    {
        return new self(
            $itemId,
            $targetDir,
            'target directory does not exist (was the media file moved or deleted?)',
        );
    }

    public static function degenerateDirectory(string $itemId, string $targetDir): self
    {
        return new self(
            $itemId,
            $targetDir,
            'item row carries no usable media directory (empty path) - refusing to write '
                . 'sidecars into the process working directory',
        );
    }

    public static function notWritable(string $itemId, string $targetDir): self
    {
        return new self(
            $itemId,
            $targetDir,
            'target directory is not writable by the phlix worker user - check the filesystem '
                . 'permissions and, for a systemd deployment, add it to the unit ReadWritePaths',
        );
    }

    /**
     * Refusal of an image copy whose source exceeds the documented sidecar
     * image cap (S-server-metadata-30): the pathological multi-MB source is
     * named in the status, the previous sidecar bytes stay untouched.
     *
     * @param string $sourcePath the refused image source (carried in the path slot)
     */
    public static function oversizeImageRefused(
        string $itemId,
        string $sourcePath,
        int $actualBytes,
        int $maxBytes,
    ): self {
        return new self(
            $itemId,
            $sourcePath,
            sprintf(
                'image source is %d bytes, exceeding the %d-byte sidecar image cap '
                    . '(MAX_SIDECAR_IMAGE_BYTES) - the copy is refused and the previous '
                    . 'sidecar bytes stay intact',
                $actualBytes,
                $maxBytes,
            ),
        );
    }
}
