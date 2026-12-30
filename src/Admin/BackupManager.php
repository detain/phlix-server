<?php

/**
 * Phlix media server component: Admin.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Admin;

use Phlix\Admin\Dto\BackupConfig;
use Phlix\Admin\Dto\DbConnectionConfig;
use Phlix\Common\Logger\AuditLogger;
use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Common\Process\Bounded;
use Phlix\Common\Util\RowMap;
use Phlix\Common\Uuid;
use Throwable;
use Workerman\MySQL\Connection;

/**
 * Manages server backup creation, restoration, S3 upload, and retention.
 *
 * Backup archives contain:
 * - MySQL database dump (all tables via mysqldump)
 * - Config files (every `*.php` under config/, recursively)
 * - User data files (data/)
 * - SSL certificates (if present)
 *
 * @package Phlix\Admin
 */
class BackupManager
{
    /**
     * Characters a backup label may keep after containment (platform-003): everything
     * else — slashes, NULs, control bytes — is stripped so the label can never steer
     * the archive filename outside the sink directory.
     */
    public const LABEL_ALLOWED_CHARS = '/[^A-Za-z0-9 ._-]/';

    /**
     * A label that survives sanitization must still carry at least one letter or
     * digit, otherwise dots-only inputs like '..' could re-form traversal segments
     * inside the "<label>_backup_<ts>.tar.gz" filename.
     */
    public const LABEL_MEANINGFUL = '/[A-Za-z0-9]/';

    /** Hard ceiling on copyDirectory() recursion (platform-012): nests beyond it are skipped. */
    private const MAX_COPY_DEPTH = 32;

    /**
     * platform-016: sane ceiling on the 'retention_days' config key (10 years) —
     * a typo'd TTL collapses to this bound instead of silently bloating the sink.
     */
    private const MAX_RETENTION_DAYS = 3650;

    /**
     * platform-037: the schema objects a dump must carry beyond table data.
     *
     * mysqldump's default is TABLES ONLY — stored procedures, functions and EVENT
     * scheduler definitions are absent from the archive unless each is asked for by
     * name. A restore of such a dump exits 0, carries the completion marker and
     * rebuilds a database that cannot run what the operator had written into it:
     * a silently short backup, the same class of loss as a truncated dump, and
     * discovered at restore time rather than at backup time.
     *
     *  - `--routines` — stored procedure and function bodies ride the dump.
     *  - `--events`   — EVENT scheduler definitions ride the dump.
     *
     * This is the ONE capability list. {@see self::mysqldumpCommand()} merges it
     * verbatim, and tests/Unit/Admin/BackupManagerTest.php pins both its CONTENT and
     * its presence in the argv, so dropping an entry reddens a test instead of a
     * restore.
     *
     * Cost, disclosed rather than assumed: each flag needs a privilege the dump
     * user may not hold on every host (`--routines` needs SHOW_ROUTINE or global
     * SELECT, `--events` needs the EVENT privilege on the schema). Where one is
     * missing, mysqldump errors and exits non-zero, and createDatabaseDump() turns
     * that into a thrown failure — which is the honest outcome. A short dump must
     * never be able to pass as a full one.
     *
     * @var list<string>
     */
    private const DUMP_CAPABILITY_FLAGS = ['--routines', '--events'];

    /**
     * The one literal rejection sentence for unusable labels. The inline executor
     * throws it and the queued door (BackupController, platform-003) answers with
     * it, so HTTP and manager arms cannot drift into two different refusals of the
     * same input.
     */
    public const LABEL_REJECTION_MESSAGE =
        'Backup label carries no usable characters — only letters, digits, spaces, '
        . 'dots, dashes and underscores are allowed, with at least one letter or digit.';

    /**
     * The one literal refusal message for an absent or wrong restore confirm
     * token (platform-05). The gate is the manager's, but the HTTP door names
     * this constant to choose the 400 mapping, so wire and CLI cannot drift
     * into two different refusals of the same input (LABEL_REJECTION_MESSAGE
     * doctrine applied to the destructive sibling).
     */
    public const RESTORE_CONFIRMATION_REQUIRED = 'Confirmation required';

    private Connection $db;

    private ?StructuredLogger $logger;

    private ?AuditLogger $auditLogger;

    private BackupConfig $config;

    /** platform-015 test seam: when set, createS3Client() returns it outright. */
    private ?S3Client $s3Client;

    /** platform-016: days from 'retention_days'; 0 (or absent) = never expires. */
    private int $retentionDays = 0;

    /**
     * @param Connection $db Database connection
     * @param StructuredLogger|null $logger Optional logger for operations
     * @param AuditLogger|null $auditLogger Optional audit logger for security events
     */
    public function __construct(
        Connection $db,
        ?StructuredLogger $logger = null,
        ?AuditLogger $auditLogger = null,
        ?S3Client $s3Client = null
    ) {
        $this->db = $db;
        $this->logger = $logger;
        $this->auditLogger = $auditLogger;
        $this->s3Client = $s3Client;
        $this->config = $this->loadConfig();
    }

    /**
     * Load backup configuration into a strongly-typed value object.
     */
    private function loadConfig(): BackupConfig
    {
        $configPath = defined('PHLIX_CONFIG_DIR') ? PHLIX_CONFIG_DIR : 'config';
        $path = $configPath . '/backup.php';

        if (!file_exists($path)) {
            return BackupConfig::defaults();
        }

        /** @var mixed $raw */
        $raw = include $path;
        if (!is_array($raw)) {
            return BackupConfig::defaults();
        }
        /** @var array<string, mixed> $raw */
        // platform-016: read the TTL from the raw array BEFORE the typed DTO —
        // BackupConfig strips unknown keys by design, and the write leg needs it.
        $this->retentionDays = $this->parseRetentionDays($raw);

        return BackupConfig::fromArray($raw);
    }

    /**
     * platform-016: read the TTL from the raw config array. Only a positive
     * integer (or digit-string) counts; everything else — absent, zero, negative,
     * float, junk — collapses to 0 = never expire, so a typo can never silently
     * schedule deletion.
     *
     * @param array<string, mixed> $raw
     */
    private function parseRetentionDays(array $raw): int
    {
        $value = $raw['retention_days'] ?? null;

        if (is_int($value) && $value > 0) {
            return min($value, self::MAX_RETENTION_DAYS);
        }

        if (is_string($value) && ctype_digit($value) && (int) $value > 0) {
            return min((int) $value, self::MAX_RETENTION_DAYS);
        }

        return 0;
    }

    /**
     * Contain a user-supplied backup label (platform-003).
     *
     * Returns the label the filename may safely embed, or null when nothing usable
     * survives. Steps: basename() kills every path segment, the allow-list strips
     * control/NUL/separator bytes left over, trim() drops space edges, and the
     * "needs a letter or digit" rule makes pure dot/underscore inputs (a bare '..')
     * unusable instead of re-forming a traversal segment inside "<label>_backup_…".
     *
     * Exposed publicly so the HTTP and console admission points can pre-check the
     * exact same grammar the manager enforces (one SSOT, two doors).
     */
    public static function sanitizeLabel(?string $label): ?string
    {
        if ($label === null || $label === '') {
            return null;
        }

        $contained = basename($label);
        $contained = trim((string) preg_replace(self::LABEL_ALLOWED_CHARS, '', $contained));

        if ($contained === '' || preg_match(self::LABEL_MEANINGFUL, $contained) !== 1) {
            return null;
        }

        return $contained;
    }

    /**
     * True when $path lands inside $rootDir after symbolic links are resolved.
     *
     * An existing leaf is realpath()ed whole — a link inside the sink that points
     * outside fails the test. A not-yet-written path falls back to its parent
     * directory, which must itself resolve inside the sink. str_starts_with() runs
     * on the resolved forms only, never lexical strings, so '..' smuggling cannot
     * survive the resolution.
     */
    private static function pathResolvesWithin(string $path, string $rootDir): bool
    {
        $realRoot = realpath($rootDir);
        if ($realRoot === false) {
            return false;
        }

        $resolved = realpath($path);
        if ($resolved === false) {
            $resolved = realpath(dirname($path));
        }
        if ($resolved === false) {
            return false;
        }

        return str_starts_with($resolved . '/', $realRoot . '/');
    }

    /**
     * Create a new backup archive.
     *
     * The raw executor: it always runs the full mysqldump + tar inline, in the
     * caller's context. Platform-003 moved the HTTP door upstream — BackupController
     * enqueues a `backup-create` row (drained off-loop by BackupMaintenanceTask)
     * whenever its queue seam is wired, so worker-capturing archive work never
     * starts here from a request. Console callers are expected to block.
     *
     * @param string|null $label Optional human-readable label
     * @return array{backup_id: string, file_path: string, size_bytes: int}
     * @throws Throwable On backup failure
     */
    public function createBackup(?string $label = null): array
    {
        // platform-003: refuse unusable labels BEFORE any side effect (dump, staging,
        // DB writes). A label that survives sanitization is always used sanitized below.
        $safeLabel = self::sanitizeLabel($label);
        if ($label !== null && $label !== '' && $safeLabel === null) {
            throw new \InvalidArgumentException(self::LABEL_REJECTION_MESSAGE);
        }

        $logger = $this->getLogger();

        $backupId = $this->generateUuid();
        $timestamp = gmdate('Y-m-d_H-i-s');
        $labelPrefix = $safeLabel !== null && $safeLabel !== '' ? "{$safeLabel}_" : '';
        $filename = "{$labelPrefix}backup_{$timestamp}.tar.gz";
        $localPath = $this->config->localPath;

        if (!is_dir($localPath)) {
            mkdir($localPath, 0755, true);
        }

        // Anchor the archive on the sink's REAL path: a configured sink that is itself
        // a symlink, or a relative one resolved against a moved cwd, can otherwise make
        // the stored file_path point somewhere the delete/restore containment checks miss.
        $sinkReal = realpath($localPath);
        if ($sinkReal === false) {
            throw new \RuntimeException('Backup sink directory is not resolvable: ' . $localPath);
        }
        $archivePath = $sinkReal . '/' . $filename;
        if (!self::pathResolvesWithin($archivePath, $sinkReal)) {
            throw new \RuntimeException('Backup archive path escapes the configured backup directory');
        }

        $tempDir = sys_get_temp_dir() . '/phlix_backup_' . $backupId;
        mkdir($tempDir, 0755, true);

        try {
            // 1. Dump database
            $dumpPath = $tempDir . '/database.sql';
            $this->createDatabaseDump($dumpPath);

            // 2. Copy config files
            $this->backupConfigs($tempDir);

            // 3. Copy data files if they exist
            $this->backupDataFiles($tempDir);

            // 4. Copy SSL certificates if they exist
            $this->backupSslCerts($tempDir);

            // 5. Create tar.gz archive
            $this->createTarArchive($tempDir, $archivePath);

            // 6. Compute checksum
            $checksum = $this->computeChecksum($archivePath);
            if ($checksum === false) {
                throw new \RuntimeException('Failed to compute checksum for archive');
            }

            $sizeBytes = filesize($archivePath);
            if ($sizeBytes === false) {
                throw new \RuntimeException('Failed to get size of archive');
            }

            // 7. Store metadata in database
            $this->storeBackupMetadata($backupId, $safeLabel ?? '', $archivePath, $sizeBytes, $checksum);

            // 8. Cleanup old backups
            $this->cleanupOldBackups();

            $logger?->info('Backup created successfully', [
                'backup_id' => $backupId,
                'file_path' => $archivePath,
                'size_bytes' => $sizeBytes,
                'checksum_sha256' => $checksum,
            ]);

            $this->auditLogger?->logDataExport('system', 'backup_create', $sizeBytes);

            return [
                'backup_id' => $backupId,
                'file_path' => $archivePath,
                'size_bytes' => $sizeBytes,
            ];
        } finally {
            // S439: the staging dir only needs to outlive the tarball, so sweep it on
            // EVERY path — the old catch-only cleanup left each successful backup
            // leaking /tmp/phlix_backup_<uuid>.
            $this->cleanupTempDir($tempDir);
        }
    }

    /**
     * List all backups sorted by creation date descending.
     *
     * @return array<array{id:string, label:string, file_path:string, size_bytes:int, checksum_sha256:string,
     * is_s3:bool, created_at:string, expires_at:?string}>
     */
    public function listBackups(): array
    {
        /** @var array<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT id, label, file_path, size_bytes, checksum_sha256, is_s3, created_at, expires_at
             FROM backups
             ORDER BY created_at DESC'
        );

        return array_map(function (array $row): array {
            return [
                'id' => $this->rowString($row, 'id'),
                'label' => $this->rowString($row, 'label'),
                'file_path' => $this->rowString($row, 'file_path'),
                'size_bytes' => $this->rowInt($row, 'size_bytes'),
                'checksum_sha256' => $this->rowString($row, 'checksum_sha256'),
                'is_s3' => $this->rowBool($row, 'is_s3'),
                'created_at' => $this->rowString($row, 'created_at'),
                'expires_at' => RowMap::nullableStringFromScalar($row, 'expires_at'),
            ];
        }, $rows);
    }

    /**
     * Delete a backup by ID.
     *
     * @param string $backupId Backup UUID
     * @return bool True on success
     */
    public function deleteBackup(string $backupId): bool
    {
        $logger = $this->getLogger();

        // Get backup info first
        /** @var array<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT file_path, is_s3 FROM backups WHERE id = ?',
            [$backupId]
        );

        if (empty($rows)) {
            return false;
        }

        $backup = $rows[0];

        // If S3 backup, the remote delete MUST be confirmed before the row goes
        // (platform-015). The old code skipped silently when no client could be
        // built and discarded deleteObject()'s return either way, then dropped the
        // row regardless — every such delete billed an orphan object that no row
        // would ever list or reap again. Now: client unavailability or a failed
        // remote delete keeps the row (the listing stays truthful, the next cleanup
        // tick or admin retries knowingly).
        if ($this->rowBool($backup, 'is_s3')) {
            $s3Client = $this->createS3Client();
            if ($s3Client === null) {
                $logger?->warning('Cannot delete S3 backup: no S3 client available — row kept', [
                    'backup_id' => $backupId,
                ]);
                return false;
            }

            $s3Key = $this->getS3KeyFromPath($this->rowString($backup, 'file_path'));
            if (!$s3Client->deleteObject($this->config->s3->bucket, $s3Key)) {
                $logger?->warning('S3 object deletion failed — row kept for a later retry', [
                    'backup_id' => $backupId,
                ]);
                return false;
            }
        } else {
            // Delete local file — but only inside the configured sink. The file_path column
            // is DB data (platform-003): a row pointing at /etc, another user's home or a
            // sibling deployment's data must never be unlinked by an admin delete. The row
            // itself is still removed so the listing stays truthful.
            // platform-015 (local half): a FAILED unlink used to delete the row anyway,
            // turning the file into an unlisted sink orphan; an in-sink file that cannot
            // be removed keeps its row so the truth survives.
            $filePath = $this->rowString($backup, 'file_path');
            if ($filePath !== '' && file_exists($filePath)) {
                if (self::pathResolvesWithin($filePath, $this->config->localPath)) {
                    if (!@unlink($filePath)) {
                        $logger?->warning('Local backup file deletion failed — row kept', [
                            'backup_id' => $backupId,
                        ]);
                        return false;
                    }
                } else {
                    $logger?->warning('Skipped deleting backup file outside the configured backup directory', [
                        'backup_id' => $backupId,
                    ]);
                }
            }
        }

        // Delete database record
        $this->db->query('DELETE FROM backups WHERE id = ?', [$backupId]);

        $logger?->info('Backup deleted', ['backup_id' => $backupId]);

        return true;
    }

    /**
     * Restore from a backup archive.
     *
     * The raw executor (platform-003): BackupController enqueues a `backup-restore`
     * row instead of running this inline whenever its queue seam is wired; the
     * BackupMaintenanceTask drainer then calls this from its allowed context.
     *
     * platform-05 (destructive-safety): the restore was unconfirmed, destructive,
     * and unrecoverable — one call overwrote the live database and the live config
     * files with no deliberate act of the operator in the loop. Three changes, all
     * inside this door (the manager stays the single place the law is enforced, so
     * HTTP, queue, and CLI inherit it identically):
     *
     *  1. CONFIRM TOKEN. The caller must echo the backup ID as $confirmToken.
     *     The gate runs BEFORE the first filesystem, S3, or database touch — a
     *     refusal has zero side effects. There is deliberately no mint endpoint:
     *     "type the thing you are about to overwrite" needs no state, adds no
     *     wire surface, and mirrors the house dangerous-action idiom (the CLI
     *     flag and the HTTP body field both just carry the ID back).
     *  2. PRE-RESTORE SNAPSHOT. Immediately before the import, the CURRENT
     *     database is mysqldumped into the configured backup sink as
     *     `pre_restore_snapshot_<Ymd_His>_<backupId>.sql` (0600) through the
     *     exact same createDatabaseDump() machinery (and its completion-marker
     *     check) that createBackup uses. Snapshot failure aborts the restore
     *     before any import runs — fail-closed: no safety net, no overwrite.
     *     The snapshot is an unregistered safety file (no backups row; it must
     *     never be mistaken for a restorable backup archive or be reaped by
     *     retention) — its path is named in the log and in the success message.
     *  3. CONFIGS STAGE AS `.new`. restoreConfigs() no longer overwrites live
     *     `*.php` config files while workers run; restored configs land beside
     *     them as `<name>.php.new` (0600) and take effect at the next restart,
     *     when a consumer leg adopts them. That leg (and the honest staging-
     *     schema import + rename for the database itself) is a documented
     *     follow-up row in the step register, not silently half-built here.
     *
     * @param string      $backupId      Backup UUID to restore
     * @param string|null $confirmToken  Must echo $backupId exactly; anything
     *        else (including null) refuses the restore before it starts.
     * @return RestoreResult Result of the restore operation
     */
    public function restore(string $backupId, ?string $confirmToken = null): RestoreResult
    {
        // platform-05 gate 1: refuse FIRST, touch NOTHING. A missing or wrong
        // token must not even read the backups table.
        if ($confirmToken !== $backupId) {
            return RestoreResult::failure(
                self::RESTORE_CONFIRMATION_REQUIRED,
                "restore() is destructive: it must be called with the confirmation token "
                . "'{$backupId}' (echo the backup ID — HTTP body field 'confirm', "
                . "CLI flag --confirm=). Refusing to touch anything without it."
            );
        }

        $logger = $this->getLogger();

        // Get backup info
        /** @var array<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT file_path, checksum_sha256, is_s3 FROM backups WHERE id = ?',
            [$backupId]
        );

        if (empty($rows)) {
            return RestoreResult::failure('Backup not found', "No backup found with ID: {$backupId}");
        }

        $backup = $rows[0];
        $originalPath = $this->rowString($backup, 'file_path');
        $localPath = $originalPath;

        // platform-005: the temp paths are hoisted BEFORE the try, and the finally
        // below sweeps them on EVERY exit — success, early failure return, or thrown
        // — because the old shape cleaned up only on the happy path, so each failed
        // restore leaked its 0755 /tmp/phlix_restore_<id>/ extraction dir (staged
        // configs readable to every local user for the host's lifetime) plus the
        // temp archive. $downloadedToTemp gates the archive sweep so a row whose
        // file_path merely coincides with the temp name can never lose its bytes.
        $extractDir = sys_get_temp_dir() . '/phlix_restore_' . $backupId;
        $tempArchive = $extractDir . '.tar.gz';
        $downloadedToTemp = false;

        try {
            // If S3 backup, download first
            if ($this->rowBool($backup, 'is_s3')) {
                $s3Client = $this->createS3Client();
                if ($s3Client === null) {
                    return RestoreResult::failure('S3 not configured', 'Cannot download S3 backup - S3 not configured');
                }

                $s3Key = $this->getS3KeyFromPath($localPath);

                if (!$s3Client->download($this->config->s3->bucket, $s3Key, $tempArchive)) {
                    @unlink($tempArchive); // a failed transfer may still have left partial bytes
                    return RestoreResult::failure('S3 download failed', "Failed to download backup from S3: {$s3Key}");
                }

                $localPath = $tempArchive;
                $downloadedToTemp = true;
                @chmod($tempArchive, 0600); // platform-005: the archive carries the full DB dump
            }

            // Verify checksum
            $actualChecksum = $this->computeChecksum($localPath);
            if ($actualChecksum === false) {
                return RestoreResult::failure('Checksum computation failed', 'Could not compute checksum');
            }
            $expectedChecksum = $this->rowString($backup, 'checksum_sha256');
            if (strtolower($actualChecksum) !== strtolower($expectedChecksum)) {
                return RestoreResult::failure(
                    'Checksum mismatch',
                    "Expected {$expectedChecksum}, got {$actualChecksum}"
                );
            }

            // Extract archive
            $this->extractTarArchive($localPath, $extractDir);

            // platform-028: an archive legitimately WITHOUT the dump used to skip the
            // import silently and return SUCCESS — the admin pressing "restore"
            // believed the database had been rolled back when nothing had run. A
            // backup whose archive carries no database.sql is a failed backup, and
            // the restore must say so. (A distinct config-only archive TYPE would
            // need a manifest/row marker to be typed honestly — follow-up row in the
            // step register; until then the absence is unconditional failure.)
            $dbDumpPath = $extractDir . '/database.sql';
            if (!is_file($dbDumpPath)) {
                return RestoreResult::failure(
                    'Backup archive contains no database dump',
                    "database.sql is absent from {$originalPath} — refusing a restore that would import nothing"
                );
            }

            // platform-05 gate 2: snapshot the CURRENT database before anything
            // destructive can run. A throw here (closed port, failed dump,
            // missing completion marker) aborts the restore with the import never
            // attempted — the live database stays exactly as it was.
            $snapshotPath = $this->snapshotDatabaseBeforeRestore($backupId);

            // Run database import
            $this->importDatabaseDump($dbDumpPath);

            // Restore config files
            $this->restoreConfigs($extractDir);

            $logger?->info('Backup restored successfully', [
                'backup_id' => $backupId,
                'pre_restore_snapshot' => $snapshotPath,
            ]);

            $this->auditLogger?->logDataExport('system', 'backup_restore', 1);

            return RestoreResult::success(
                "Backup '{$backupId}' restored successfully "
                . "(pre-restore snapshot: {$snapshotPath}; configs staged as .php.new — effective on restart)"
            );
        } catch (Throwable $e) {
            $logger?->error('Backup restore failed', [
                'backup_id' => $backupId,
                'error' => $e->getMessage(),
            ]);

            return RestoreResult::failure('Restore failed', $e->getMessage());
        } finally {
            $this->cleanupTempDir($extractDir);
            if ($downloadedToTemp) {
                @unlink($tempArchive);
            }
        }
    }

    /**
     * platform-05: dump the CURRENT database into the backup sink before a
     * restore may overwrite it, so a botched or regretted restore is recoverable
     * with the operator's own hands instead of only with luck.
     *
     * Deliberately unregistered (no backups row): this file is a point-in-time
     * safety copy, not a restorable backup archive — a row would let it be
     * restored-over, listed as a backup, and reaped by retention while an
     * operator is mid-restore. It is 0600 (it contains the live schema and data)
     * and its path is named in the restore log line and the success message so
     * the operator always knows where the safety copy lives. The mysqldump runs
     * through createDatabaseDump(), inheriting its credential hygiene (MYSQL_PWD
     * via proc_open, --no-defaults) and its completion-marker truncation check;
     * any failure throws and the caller aborts the restore BEFORE the import.
     */
    private function snapshotDatabaseBeforeRestore(string $backupId): string
    {
        $sinkDir = $this->config->localPath;
        if (!is_dir($sinkDir) && !mkdir($sinkDir, 0755, true) && !is_dir($sinkDir)) {
            throw new \RuntimeException(
                'Cannot create backup sink directory for the pre-restore snapshot: ' . $sinkDir
            );
        }

        $snapshotPath = $sinkDir . '/pre_restore_snapshot_' . date('Ymd_His') . '_' . $backupId . '.sql';

        try {
            $this->createDatabaseDump($snapshotPath);
        } catch (\Throwable $e) {
            // proc_open's 'w' descriptor creates the file even when mysqldump
            // never writes a byte — a zero-byte snapshot is a trap for whoever
            // reaches for it during a panic recovery, so the abort sweeps it
            // (platform-025 all-exit-sweep doctrine).
            @unlink($snapshotPath);

            throw $e;
        }

        @chmod($snapshotPath, 0600);

        return $snapshotPath;
    }

    /**
     * Upload a backup to S3.
     *
     * @param string $backupId Backup UUID
     * @return bool True on success
     */
    public function uploadToS3(string $backupId): bool
    {
        $logger = $this->getLogger();
        $s3Client = $this->createS3Client();

        if ($s3Client === null) {
            return false;
        }

        // Get backup info
        /** @var array<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT file_path, checksum_sha256 FROM backups WHERE id = ?',
            [$backupId]
        );

        if (empty($rows)) {
            return false;
        }

        $backup = $rows[0];
        $localPath = $this->rowString($backup, 'file_path');
        $checksum = $this->rowString($backup, 'checksum_sha256');

        // Verify local file exists
        if (!file_exists($localPath)) {
            return false;
        }

        $bucket = $this->config->s3->bucket;
        $filename = basename($localPath);
        $s3Key = $this->config->s3->prefix . $filename;

        if (!$s3Client->upload($bucket, $s3Key, $localPath, $checksum)) {
            return false;
        }

        // Update backup record to mark as S3
        $s3Path = "s3://{$bucket}/{$s3Key}";
        $this->db->query(
            'UPDATE backups SET is_s3 = TRUE, file_path = ? WHERE id = ?',
            [$s3Path, $backupId]
        );

        // platform-014: a verified upload made the object remote truth, but the local
        // copy stayed behind as a permanent orphan — double-counted by listings that
        // read file paths off disk, and never deleted by anything (deleteBackup
        // follows the flipped row to S3). S3Client::upload() IS the verification: it
        // recomputes the local digest before shipping and requires a 2xx response to
        // the payload-digest-checked request, so `true` here means remote-confirmed.
        // The flip lands first, deliberately: a crash between the two leaves at worst
        // a reclaimable duplicate, never a row pointing at a local file already gone.
        // Removal honors the same sink containment deleteBackup enforces. The
        // earlier existence gate already proved the file was present; a raced-away
        // copy needs no warning, so warn only when the unlink failed AND bytes are
        // still there.
        if (self::pathResolvesWithin($localPath, $this->config->localPath)) {
            if (!@unlink($localPath) && file_exists($localPath)) {
                $logger?->warning('Backup uploaded to S3 but the local copy could not be removed', [
                    'backup_id' => $backupId,
                ]);
            }
        } else {
            $logger?->warning('Backup uploaded to S3; local copy left in place outside the configured sink', [
                'backup_id' => $backupId,
            ]);
        }

        $logger?->info('Backup uploaded to S3', [
            'backup_id' => $backupId,
            's3_path' => $s3Path,
        ]);

        $this->auditLogger?->logDataExport('system', 'backup_upload_s3', 1);

        return true;
    }

    /**
     * Download a backup from S3 to local storage.
     *
     * @param string $backupId Backup UUID
     * @return bool True on success
     */
    public function downloadFromS3(string $backupId): bool
    {
        $logger = $this->getLogger();
        $s3Client = $this->createS3Client();

        if ($s3Client === null) {
            return false;
        }

        // Get backup info
        /** @var array<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT file_path, checksum_sha256, is_s3 FROM backups WHERE id = ?',
            [$backupId]
        );

        if (empty($rows)) {
            return false;
        }

        $backup = $rows[0];

        if (!$this->rowBool($backup, 'is_s3')) {
            return true; // Already local
        }

        $bucket = $this->config->s3->bucket;
        $s3Key = $this->getS3KeyFromPath($this->rowString($backup, 'file_path'));
        $localPath = $this->config->localPath . '/' . basename($s3Key);

        if (!$s3Client->download($bucket, $s3Key, $localPath)) {
            return false;
        }

        // platform-040: the flip used to follow the write immediately, so one
        // truncated or wrong-object download permanently rewrote the row to a local
        // path whose bytes fail the very checksum restore() enforces — the backup
        // looked local and healthy but could never be restored. Verify against the
        // stored digest BEFORE the row moves; an unverified download is removed and
        // the row stays S3-side for a retry. An empty stored checksum is likewise
        // unverifiable (restore() would reject those bytes too, so accepting them
        // here only relocates the failure into a silently poisoned row).
        $actualChecksum = $this->computeChecksum($localPath);
        $expectedChecksum = $this->rowString($backup, 'checksum_sha256');
        if (
            $actualChecksum === false
            || $expectedChecksum === ''
            || strtolower($actualChecksum) !== strtolower($expectedChecksum)
        ) {
            @unlink($localPath);
            $logger?->warning('Downloaded backup failed checksum verification; row kept S3-side', [
                'backup_id' => $backupId,
                'expected' => $expectedChecksum,
                'actual' => $actualChecksum === false ? 'uncomputable' : $actualChecksum,
            ]);
            return false;
        }

        // Update backup record with local path
        $this->db->query(
            'UPDATE backups SET is_s3 = FALSE, file_path = ? WHERE id = ?',
            [$localPath, $backupId]
        );

        $logger?->info('Backup downloaded from S3', [
            'backup_id' => $backupId,
            'local_path' => $localPath,
        ]);

        return true;
    }

    /**
     * Get the next scheduled backup timestamp.
     *
     * @return int|null Unix timestamp of next backup, or null if scheduling disabled
     */
    public function getNextScheduledBackup(): ?int
    {
        $intervalDays = $this->config->autoBackupIntervalDays;

        if ($intervalDays <= 0) {
            return null;
        }

        // Get the most recent backup timestamp
        /** @var array<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT created_at FROM backups ORDER BY created_at DESC LIMIT 1'
        );

        if (empty($rows)) {
            // No backups yet - schedule for now
            return time();
        }

        $createdAt = $this->rowString($rows[0], 'created_at');
        $lastBackup = strtotime($createdAt);
        if ($lastBackup === false) {
            return time();
        }
        $intervalSeconds = $intervalDays * 86400;

        return $lastBackup + $intervalSeconds;
    }

    /**
     * Cleanup expired and over-retention backups.
     *
     * Single bounded pass: the `LIMIT 1000 OFFSET ?` is a hard internal batch
     * ceiling (an unbounded load is the resident-worker OOM hazard
     * {@see \Phlix\Common\Http\PageLimit} exists for — but this is not a
     * caller-facing page: 1000 rows per tick is the delete budget, and any
     * backlog past retention+1000 is collected by the next cleanup run, not
     * silently dropped). Not routed through PageLimit: its MAX (100) is an
     * HTTP page-size contract, and this number is a worker-side I/O budget.
     *
     * platform-016 (prune leg): rows whose stamped expires_at has passed come
     * out FIRST, on their own bounded query. The retention-count leg below only
     * reaps newest-ordered overflow, so an old row kept under the count by newer
     * backups used to live forever despite a long-past TTL — the entire expiry
     * contract. Failed deleteBackup() legs keep their row (platform-015) and are
     * simply retried by the next tick.
     */
    public function cleanupOldBackups(): void
    {
        $logger = $this->getLogger();

        /** @var array<array<string, mixed>> $expired */
        $expired = $this->db->query(
            'SELECT id, file_path, is_s3 FROM backups'
            . ' WHERE expires_at IS NOT NULL AND expires_at < NOW()'
            . ' ORDER BY created_at ASC LIMIT 1000'
        );

        foreach ($expired as $row) {
            $expiredId = $this->rowString($row, 'id');
            if ($expiredId !== '') {
                $this->deleteBackup($expiredId);
            }
        }

        $retentionCount = $this->config->retentionCount;

        // Get backups beyond retention count
        /** @var array<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT id, file_path, is_s3 FROM backups ORDER BY created_at DESC LIMIT 1000 OFFSET ?',
            [$retentionCount]
        );

        foreach ($rows as $row) {
            $backupId = $this->rowString($row, 'id');
            if ($backupId !== '') {
                $this->deleteBackup($backupId);
            }
        }

        if (count($rows) > 0) {
            $logger?->info('Old backups cleaned up', ['count' => count($rows)]);
        }
    }

    /**
     * Create database dump via mysqldump.
     *
     * Success requires BOTH a zero exit code AND the trailing
     * `-- Dump completed` marker mysqldump writes as its last line. The shell
     * redirect used to create the file the instant the command started, so the
     * old "file exists" fallback treated a truncated, mid-dump failure as a
     * valid backup — a silent, unrecoverable data-loss class.
     *
     * The password never touches the argument vector: a command line is
     * world-readable via `/proc/<pid>/cmdline` for the process lifetime, so
     * `--password=` leaked the DB credential to every local user. It is passed
     * to the child through `MYSQL_PWD` in a shell-less `proc_open()` env, and
     * `--no-defaults` (first) makes the run immune to ambient option files
     * (`~/.my.cnf`) that could otherwise silently swap the credential.
     */
    private function createDatabaseDump(string $outputPath): void
    {
        $dbConfig = $this->getDbConfig();

        $dump = $this->runMysqlClientCommand(
            self::mysqldumpCommand($dbConfig),
            $dbConfig->password,
            null,
            $outputPath,
        );

        if ($dump['exit_code'] !== 0) {
            throw new \RuntimeException(
                'mysqldump failed with code: ' . $dump['exit_code']
                . ($dump['stderr'] !== '' ? ' — ' . $dump['stderr'] : '')
            );
        }

        if (!$this->dumpCarriesCompletionMarker($outputPath)) {
            throw new \RuntimeException(
                'mysqldump exited with code 0 but the dump at ' . $outputPath
                . ' is missing its "-- Dump completed" trailer — treating it as truncated.'
            );
        }
    }

    /**
     * Import database dump via mysql command.
     *
     * Same credential-hygiene contract as {@see self::createDatabaseDump()}:
     * password via `MYSQL_PWD` in a shell-less `proc_open()`, `--no-defaults`
     * first, exit code is authoritative.
     */
    private function importDatabaseDump(string $dumpPath): void
    {
        $dbConfig = $this->getDbConfig();

        $import = $this->runMysqlClientCommand(
            self::mysqlImportCommand($dbConfig),
            $dbConfig->password,
            $dumpPath,
            null,
        );

        if ($import['exit_code'] !== 0) {
            throw new \RuntimeException('mysql import failed with code: ' . $import['exit_code']
                . ($import['stderr'] !== '' ? ' — ' . $import['stderr'] : ''));
        }
    }

    /**
     * Argument vector for the dump leg.
     *
     * platform-036: the charset flag pins the wire encoding to utf8mb4 instead of
     * letting mysqldump negotiate from the server default — an ambient latin1
     * collation would silently re-encode (and corrupt) non-ASCII metadata mid-dump.
     * It rides directly after `--no-defaults` so option-file precedence cannot
     * override it. The password is deliberately absent (MYSQL_PWD env only).
     *
     * platform-037: {@see self::DUMP_CAPABILITY_FLAGS} is spread in after the
     * transaction/locking block and before the connection coordinates, so the
     * charset-flag positions the platform-036 pin asserts are untouched.
     *
     * @return list<string>
     */
    private static function mysqldumpCommand(DbConnectionConfig $dbConfig): array
    {
        return [
            'mysqldump',
            '--no-defaults',
            '--default-character-set=utf8mb4',
            '--single-transaction',
            '--quick',
            '--lock-tables=false',
            ...self::DUMP_CAPABILITY_FLAGS,
            '-h', $dbConfig->host,
            '-P', (string) $dbConfig->port,
            '-u', $dbConfig->username,
            $dbConfig->database,
        ];
    }

    /**
     * Argument vector for the restore leg — same charset law as the dump: the import
     * must declare utf8mb4 or the client re-interprets the dump bytes under the
     * server's ambient default charset.
     *
     * @return list<string>
     */
    private static function mysqlImportCommand(DbConnectionConfig $dbConfig): array
    {
        return [
            'mysql',
            '--no-defaults',
            '--default-character-set=utf8mb4',
            '-h', $dbConfig->host,
            '-P', (string) $dbConfig->port,
            '-u', $dbConfig->username,
            $dbConfig->database,
        ];
    }

    /**
     * Run a mysql-family CLI binary without a shell.
     *
     * The child env carries only `MYSQL_PWD` plus the minimal `PATH`; the
     * password never enters any argv. stderr is captured so a failure can name
     * itself instead of being shovelled into `/dev/null`.
     *
     * @param list<string>  $argv       Binary first, then each argument as its
     *                                  own element — no shell interpolation.
     * @param string        $password   Supplied to the child via MYSQL_PWD.
     * @param string|null   $stdinFile  File streamed into the client's stdin
     *                                  (mysql import); null detaches stdin.
     * @param string|null   $stdoutFile File receiving the client's stdout
     *                                  (mysqldump target); null discards it.
     *
     * @return array{exit_code: int, stderr: string} Exit code plus whatever
     *                                               the child wrote to stderr.
     *                                               The key is `exit_code`,
     *                                               never `code`: the W2
     *                                               error-code scanner treats
     *                                               every `'code' =>` array
     *                                               key in src/ as a REST
     *                                               Error.code channel.
     */
    private function runMysqlClientCommand(
        array $argv,
        string $password,
        ?string $stdinFile = null,
        ?string $stdoutFile = null
    ): array {
        // E-12: Bounded capture grammar. The password rides the child ENV only
        // (MYSQL_PWD) — never argv, never a captured stream; BoundedResult
        // carries no command/env fields, so it cannot leak the secret.
        $result = Bounded::capture(
            $argv,
            ['MYSQL_PWD' => $password, 'PATH' => '/usr/bin:/bin'],
            $stdinFile ?? '/dev/null',
            $stdoutFile ?? '/dev/null',
            Bounded::PIPE
        );

        if ($result === null) {
            throw new \RuntimeException('Unable to start ' . $argv[0] . ' — proc_open failed.');
        }

        return [
            'exit_code' => $result->exitCode,
            'stderr' => trim($result->stderr),
        ];
    }

    /**
     * True when the file's tail carries mysqldump's completion comment.
     */
    private function dumpCarriesCompletionMarker(string $outputPath): bool
    {
        if (!is_file($outputPath)) {
            return false;
        }

        $handle = @fopen($outputPath, 'rb');
        if ($handle === false) {
            return false;
        }

        try {
            $size = filesize($outputPath);
            if ($size === false || $size === 0) {
                return false;
            }
            $window = 128;
            if ($size > $window) {
                fseek($handle, -$window, SEEK_END);
            }
            $tail = fread($handle, $window);
        } finally {
            fclose($handle);
        }

        return is_string($tail) && str_contains($tail, '-- Dump completed');
    }

    /**
     * Backup config files to temp directory.
     */
    private function backupConfigs(string $tempDir): void
    {
        $configDir = defined('PHLIX_CONFIG_DIR') ? PHLIX_CONFIG_DIR : 'config';

        if (!is_dir($configDir)) {
            return;
        }

        $backupDir = $tempDir . '/config';
        mkdir($backupDir, 0755, true);

        foreach (self::configFilesUnder($configDir) as $relative => $file) {
            $target = $backupDir . '/' . $relative;
            $parent = dirname($target);
            if (!is_dir($parent)) {
                mkdir($parent, 0755, true);
            }
            copy($file, $target);
        }
    }

    /**
     * Every `*.php` under a config directory, keyed by path RELATIVE to it.
     *
     * Recursive on purpose. This used to be a flat `glob($dir . '/*.php')`, which
     * silently excluded `config/scrobblers/trakt.php` — the only nested config
     * file in the tree, and the one holding Trakt's OAuth tokens. It has
     * therefore never been present in any backup this install ever produced.
     * That is not hypothetical: when a plugin update wiped those tokens, the
     * recovery came from the database dump, and the config half of the same
     * archive would not have helped.
     *
     * Keys are relative paths rather than basenames so the directory structure
     * survives the round trip. Flattening with basename() would also collide a
     * hypothetical `config/trakt.php` with `config/scrobblers/trakt.php`.
     *
     * @param string $dir Directory to walk.
     *
     * @return array<string, string> Map of relative path → absolute path.
     */
    private static function configFilesUnder(string $dir): array
    {
        if (!is_dir($dir)) {
            return [];
        }

        $out = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
        );

        /** @var \SplFileInfo $info */
        foreach ($iterator as $info) {
            if (!$info->isFile() || strtolower($info->getExtension()) !== 'php') {
                continue;
            }
            $path = $info->getPathname();
            $relative = ltrim(substr($path, strlen($dir)), '/');
            if ($relative !== '') {
                $out[$relative] = $path;
            }
        }

        ksort($out);

        return $out;
    }

    /**
     * Restore config files from backup — STAGED, never live (platform-05).
     *
     * The old shape overwrote live `*.php` configs while the workers were running:
     * half-reloaded processes, configs diverging from the code that expected them,
     * and no way to back out. Restored configs now land beside their live twins as
     * `<name>.php.new` (0600) and take effect at the next restart, once a consumer
     * leg adopts them. The adoption leg is a documented follow-up row, so the door
     * that WAS the defect is now provably inert instead of half-alive.
     *
     * platform-026 adds the link posture: an archive member that is a symlink is
     * skipped, never dereferenced, so a crafted member cannot smuggle its target's
     * contents into the live config dir.
     */
    private function restoreConfigs(string $extractDir): void
    {
        $configDir = defined('PHLIX_CONFIG_DIR') ? PHLIX_CONFIG_DIR : 'config';
        $backupConfigDir = $extractDir . '/config';

        if (!is_dir($backupConfigDir)) {
            return;
        }

        if (!is_dir($configDir)) {
            mkdir($configDir, 0755, true);
        }

        // Recursive, mirroring backupConfigs(). Older archives are FLAT (nested
        // files were never captured), so their entries simply have no directory
        // component and restore exactly as before — this stays backward
        // compatible with every backup already on disk.
        $realConfigDir = realpath($configDir);
        if ($realConfigDir === false) {
            return;
        }

        foreach (self::configFilesUnder($backupConfigDir) as $relative => $file) {
            // platform-026 (the link-walk half): never read THROUGH a member. tar
            // lands a symlink member as the link itself — inert inside the 0700
            // extraction dir — but configFilesUnder() reports a link-to-file as a
            // file because stat() follows it, so without this guard the copy()
            // below would follow a crafted `link.php -> /etc/shadow` member and
            // stage the TARGET's contents as .php.new in the live config dir.
            // Real members restore unchanged; this mirrors onto the restore leg
            // the posture copyDirectory() has held since platform-012.
            if (is_link($file)) {
                $this->getLogger()?->warning('Skipped symlink config member during restore', [
                    'entry' => $relative,
                ]);
                continue;
            }

            $target = $configDir . '/' . $relative . '.new';

            // Containment check. A restore writes files out of an archive, so a
            // crafted or corrupt entry must not be able to escape config/ via a
            // relative path. Resolve the PARENT, since the target may not exist.
            $parent = dirname($target);
            if (!is_dir($parent) && !mkdir($parent, 0755, true) && !is_dir($parent)) {
                continue;
            }
            $realParent = realpath($parent);
            if ($realParent === false || !str_starts_with($realParent . '/', $realConfigDir . '/')) {
                $this->logger?->warning('Skipped config file outside the config directory during restore', [
                    'entry' => $relative,
                ]);
                continue;
            }

            copy($file, $target);

            // platform-005 (0600 half): these staged copies ARE the credential set —
            // database.php, the S3 block, scrobbler OAuth tokens under secrets/.
            // copy() inherits process umask for new files and preserves source mode
            // over existing ones; pin owner-only either way so a restore can never
            // leave a world-readable secret behind.
            @chmod($target, 0600);
        }
    }

    /**
     * Backup data files if they exist.
     */
    private function backupDataFiles(string $tempDir): void
    {
        $dataDir = defined('PHLIX_DATA_DIR') ? PHLIX_DATA_DIR : 'data';

        if (!is_dir($dataDir)) {
            return;
        }

        $backupDir = $tempDir . '/data';
        mkdir($backupDir, 0755, true);

        $this->copyDirectory($dataDir, $backupDir);
    }

    /**
     * Backup SSL certificates if they exist.
     */
    private function backupSslCerts(string $tempDir): void
    {
        $sslDirs = ['/etc/ssl/certs/phlix', '/etc/phlix/ssl', '/var/lib/phlix/ssl'];

        $backupDir = $tempDir . '/ssl';
        mkdir($backupDir, 0755, true);

        foreach ($sslDirs as $sslDir) {
            if (is_dir($sslDir)) {
                $this->copyDirectory($sslDir, $backupDir . '/' . basename($sslDir));
            }
        }
    }

    /**
     * Argument vector for the create leg — platform-004: `-C $sourceDir .` anchors the
     * archive on the staging directory through tar's own option instead of moving the
     * worker process into it — the old process-wide directory switch archived the
     * WRONG tree whenever the first move failed, and it mutated process-global state
     * inside a resident worker. Strict positional argv under Bounded::capture means
     * no shell, no quoting surface, and nothing voids tar's diagnostics any more.
     *
     * @return list<string>
     */
    private static function tarCreateCommand(string $sourceDir, string $archivePath): array
    {
        return ['tar', '-C', $sourceDir, '-czf', $archivePath, '.'];
    }

    /**
     * Argument vector for the extract leg (same shell-less law as the create leg).
     *
     * platform-026: the two hardening flags pin what tar does with the OWNER and
     * the MODE of every member it lands. Run as root, tar's own defaults are
     * `--same-owner` and mode-preserving, so a crafted archive could land members
     * owned by any uid on the host, or carrying any mode, setuid bits included,
     * inside the 0700 extraction dir. The input is strong-trusted (the S3 object
     * is bound to the row's sha256 before this leg runs), so exploitation needs a
     * compounding row + bucket-write breach — which is exactly why the cheap flag
     * belongs on argv anyway: it makes the leg behave identically whoever runs it.
     * Verified against the tar this box ships (GNU tar 1.35 accepts both
     * spellings and exits 0 on a symlink-member extract). The sibling guard in
     * restoreConfigs() closes the other half of the finding: the restore walk must
     * never read THROUGH a symlink member either.
     *
     * @return list<string>
     */
    private static function tarExtractCommand(string $archivePath, string $extractDir): array
    {
        return [
            'tar',
            '-xzf',
            $archivePath,
            '-C',
            $extractDir,
            '--no-same-owner',
            '--no-same-permissions',
        ];
    }

    /**
     * Create tar.gz archive from directory.
     */
    private function createTarArchive(string $sourceDir, string $archivePath): void
    {
        // Minimal env: tar needs only a PATH, never the ambient DB/config secrets.
        $result = Bounded::capture(
            self::tarCreateCommand($sourceDir, $archivePath),
            ['PATH' => '/usr/bin:/bin'],
            '/dev/null',
            '/dev/null',
            Bounded::PIPE,
        );

        if ($result === null) {
            throw new \RuntimeException('Unable to start tar — proc_open failed.');
        }

        // platform-004: exit code is authoritative. The old `code !== 0 &&
        // !file_exists` compound let a TRUNCATED archive pass whenever tar had already
        // opened the file — exactly how a disk-full or mid-write death shipped a
        // silent, un-restorable "successful" backup.
        if ($result->exitCode !== 0) {
            throw new \RuntimeException(
                'tar archive creation failed with code: ' . $result->exitCode
                . ($result->stderr !== '' ? ' — ' . trim($result->stderr) : '')
            );
        }
    }

    /**
     * Extract tar.gz archive to directory.
     */
    private function extractTarArchive(string $archivePath, string $extractDir): void
    {
        if (!is_dir($extractDir)) {
            // platform-005: this dir briefly holds the extracted DB dump and the
            // staged config set; 0700 keeps every other local user out of it.
            mkdir($extractDir, 0700, true);
        }

        $result = Bounded::capture(
            self::tarExtractCommand($archivePath, $extractDir),
            ['PATH' => '/usr/bin:/bin'],
            '/dev/null',
            '/dev/null',
            Bounded::PIPE,
        );

        if ($result === null) {
            throw new \RuntimeException('Unable to start tar — proc_open failed.');
        }

        if ($result->exitCode !== 0) {
            // platform-031: the old post-check tested is_dir() on database.sql — a
            // FILE — so it was permanently false and the compound reduced to "always
            // throw on non-zero" (silently voided stderr made every failure a bare
            // code). Now: a non-zero exit that still landed the staged dump stays a
            // warning (config-only archives legitimately extract with warnings on
            // some tars), but a failed exit without the dump is fatal — with the
            // captured stderr in the message instead of /dev/null.
            if (!is_file($extractDir . '/database.sql')) {
                throw new \RuntimeException(
                    'tar archive extraction failed with code: ' . $result->exitCode
                    . ($result->stderr !== '' ? ' — ' . trim($result->stderr) : '')
                );
            }

            $this->getLogger()?->warning('tar extraction exited non-zero but the staged dump is present', [
                'archive' => $archivePath,
                'exit_code' => $result->exitCode,
            ]);
        }
    }

    /**
     * Compute SHA-256 checksum of a file.
     *
     * @return string|false
     */
    private function computeChecksum(string $filePath): string|false
    {
        return hash_file('sha256', $filePath);
    }

    /**
     * Store backup metadata in database.
     *
     * platform-016 (write leg): the backups table shipped expires_at +
     * idx_backups_expires in 021_backups.sql, but no writer ever filled the
     * column and no reader pruned on it — a dead affordance pretending TTL
     * retention existed. Creation now stamps the TTL from the config key
     * 'retention_days' (0/absent = NULL = never expires, preserving the exact
     * pre-fix behavior for every existing deployment). The expiry instant is
     * computed DB-side — DATE_ADD on NOW(), the same clock the prune leg's
     * `expires_at < NOW()` compares against — so host/DB timezone drift cannot
     * skew it. No migration: the column and index already exist.
     */
    private function storeBackupMetadata(
        string $id,
        string $label,
        string $filePath,
        int $sizeBytes,
        string $checksum
    ): void {
        $this->db->query(
            'INSERT INTO backups (id, label, file_path, size_bytes, checksum_sha256, is_s3, created_at, expires_at)
             VALUES (?, ?, ?, ?, ?, FALSE, NOW(), IF(? > 0, DATE_ADD(NOW(), INTERVAL ? DAY), NULL))',
            [$id, $label, $filePath, $sizeBytes, $checksum, $this->retentionDays, $this->retentionDays]
        );
    }

    /**
     * Cleanup a temporary directory.
     */
    private function cleanupTempDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $cmd = sprintf('rm -rf %s', escapeshellarg($dir));
        exec($cmd);
    }

    /**
     * Copy directory recursively.
     */
    /**
     * Recursively copy a directory for staging.
     *
     * platform-012: the staged trees include user-influenced content (data/), so
     * symlinks are NEVER followed — the old `is_dir()` check resolved links and the
     * copy() leg slurped link targets, letting a planted link exfiltrate /etc/passwd
     * into a backup that ships to S3 (or spin a hard-loop through /proc). Depth is
     * capped as well against self-referential nesting reached by other means.
     */
    private function copyDirectory(string $source, string $dest, int $depth = 0): void
    {
        if (!is_dir($source)) {
            return;
        }

        mkdir($dest, 0755, true);

        $items = scandir($source);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $srcPath = $source . '/' . $item;
            $dstPath = $dest . '/' . $item;

            if (is_link($srcPath)) {
                $this->getLogger()?->warning('Skipped symlink during backup copy', [
                    'path' => $srcPath,
                ]);
                continue;
            }

            if (is_dir($srcPath)) {
                if ($depth >= self::MAX_COPY_DEPTH) {
                    $this->getLogger()?->warning('Skipped over-deep directory during backup copy', [
                        'path' => $srcPath,
                    ]);
                    continue;
                }
                $this->copyDirectory($srcPath, $dstPath, $depth + 1);
            } else {
                copy($srcPath, $dstPath);
            }
        }
    }

    /**
     * Get database configuration.
     */
    private function getDbConfig(): DbConnectionConfig
    {
        $dbConfigPath = defined('PHLIX_CONFIG_DIR') ? PHLIX_CONFIG_DIR . '/database.php' : 'config/database.php';

        if (!file_exists($dbConfigPath)) {
            throw new \RuntimeException('Database config not found: ' . $dbConfigPath);
        }

        /** @var mixed $rawConfig */
        $rawConfig = include $dbConfigPath;
        if (!is_array($rawConfig)) {
            throw new \RuntimeException('Database config must return an array: ' . $dbConfigPath);
        }
        /** @var array<string, mixed> $rawConfig */

        $connections = $rawConfig['connections'] ?? null;
        $conn = is_array($connections) && isset($connections['mysql']) && is_array($connections['mysql'])
            ? $connections['mysql']
            : ($rawConfig['default'] ?? []);
        if (!is_array($conn)) {
            $conn = [];
        }
        /** @var array<string, mixed> $conn */

        return DbConnectionConfig::fromArray($conn);
    }

    /**
     * Create S3 client if configured.
     */
    private function createS3Client(): ?S3Client
    {
        // platform-015 seam: an injected client wins outright over the
        // credentials gate — unit tests drive the S3 legs without a bucket.
        if ($this->s3Client !== null) {
            return $this->s3Client;
        }

        $s3 = $this->config->s3;

        if (!$s3->hasCredentials()) {
            return null;
        }

        return new S3Client(
            $s3->region,
            $s3->accessKey,
            $s3->secretKey,
            $s3->endpoint,
        );
    }

    /**
     * Extract S3 key from file path.
     */
    private function getS3KeyFromPath(string $path): string
    {
        // Format: s3://bucket/key
        if (str_starts_with($path, 's3://')) {
            $parts = explode('/', substr($path, 5), 2);
            return $parts[1] ?? '';
        }

        // Assume it's the key itself
        return $path;
    }

    /**
     * Get the logger instance.
     */
    private function getLogger(): ?StructuredLogger
    {
        if ($this->logger !== null) {
            return $this->logger;
        }

        try {
            return LoggerFactory::get(LogChannels::APPLICATION);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Extract a string column from a hydrated DB row.
     *
     * @param array<string, mixed> $row
     */
    private function rowString(array $row, string $key): string
    {
        $value = $row[$key] ?? '';
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        return '';
    }

    /**
     * Extract an int column from a hydrated DB row.
     *
     * @param array<string, mixed> $row
     */
    private function rowInt(array $row, string $key): int
    {
        $value = $row[$key] ?? 0;
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }
        if (is_float($value)) {
            return (int) $value;
        }
        return 0;
    }

    /**
     * Extract a bool column from a hydrated DB row.
     *
     * @param array<string, mixed> $row
     */
    private function rowBool(array $row, string $key): bool
    {
        $value = $row[$key] ?? false;
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value !== 0;
        }
        if (is_string($value)) {
            return $value !== '' && $value !== '0' && strtolower($value) !== 'false';
        }
        return false;
    }

    /**
     * Generate a UUID v4 string.
     */
    private function generateUuid(): string
    {
        return Uuid::v4();
    }
}
