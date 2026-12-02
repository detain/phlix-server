<?php

namespace Phlix\Tests\Unit\Admin;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Phlix\Admin\BackupManager;
use Workerman\MySQL\Connection;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/**
 * Public-API coverage for {@see BackupManager::restore()} — the whole lifecycle
 * that until now had exactly one smoke test (row-not-found) and no pins
 * (finding phlix-server-platform-009).
 *
 * What is pinned: (a) a checksum mismatch aborts before any extraction is
 * started, (b) a present database.sql always reaches the mysql import — never
 * a silent skip while restore reports success (platform-028/031), (c) an S3
 * row without credentials is refused before any download is attempted, (d) a
 * failed download names the object key and stages no temp archive, (e) an
 * extraction failure surfaces through the public result as 'Restore failed'
 * carrying the tar exit code.
 *
 * Every leg is LINEAGE-INVARIANT: it holds against the pre-platform-02 code as
 * it stands on the local master line and against the post-platform-02 code it
 * replays onto (all-exit temp sweeps, the dump-required inversion). Three
 * deliberate omissions follow from that rule:
 *
 *  - no "archive without database.sql restores successfully" leg. That success
 *    is the OLD defect; platform-02's own suite pins the new refusal.
 *  - no "the staging directory is gone after a failed restore" leg. Pre-replay
 *    HEAD leaks it and post-replay sweeps it; pinning either state here would
 *    be wrong on one side of the lineage. The all-exit sweep stays owned by
 *    platform-02's suite. In the meantime the S439 zero-residue census keeps
 *    this file honest the other way: each leg registers the product's
 *    /tmp/phlix_restore_* paths and tears them down itself, so the suite
 *    leaves no residue on either lineage.
 *  - no "missing archive file" leg. Reaching the checksum-computation failure
 *    arm makes hash_file() emit an E_WARNING inside the product, and the suite
 *    runs with failOnWarning="true"; the pin would need an @ in src/Admin/
 *    BackupManager.php:1064, which is product-side currency this test-only
 *    step must not touch.
 */
class BackupManagerRestoreTest extends TestCase
{
    /** @var Connection&MockObject */
    private Connection $db;

    /** @var list<string> Scratch dirs created by the cases below. */
    private array $scratchDirs = [];

    /** @var list<string> Product-minted /tmp/phlix_restore_* paths owned by teardown (S439). */
    private array $restoreTempPaths = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->db = $this->createMock(Connection::class);
    }

    protected function tearDown(): void
    {
        foreach ($this->restoreTempPaths as $path) {
            if (is_dir($path)) {
                self::rmrf($path);
            } else {
                @unlink($path);
            }
        }

        foreach ($this->scratchDirs as $dir) {
            self::rmrf($dir);
        }

        parent::tearDown();
    }

    /**
     * The integrity gate runs before anything touches the filesystem: a stored
     * checksum that does not match the archive must abort with the mismatch
     * named — and the staging directory must never even be created.
     */
    public function testChecksumMismatchAbortsBeforeExtraction(): void
    {
        $dir = $this->scratchDir('mism_');
        $archive = $dir . '/backup.tar.gz';
        file_put_contents($archive, 'payload bytes — the mismatch aborts before tar ever runs');

        $actualChecksum = hash_file('sha256', $archive);
        $expectedChecksum = str_repeat('0', 64);
        $id = $this->registerRestoreTemp('restore-mismatch-');

        $this->db->method('query')->willReturn([[
            'file_path' => $archive,
            'checksum_sha256' => $expectedChecksum,
            'is_s3' => 0,
        ]]);

        $result = (new BackupManager($this->db))->restore($id);

        self::assertFalse($result->success);
        self::assertSame('Checksum mismatch', $result->message);
        self::assertSame("Expected {$expectedChecksum}, got {$actualChecksum}", $result->error);
        self::assertDirectoryDoesNotExist(sys_get_temp_dir() . '/phlix_restore_' . $id);
        self::assertFileExists($archive);
    }

    /**
     * With the integrity gate passed and a staged database.sql inside the
     * archive, the import is always invoked: the mysql client runs against a
     * closed port and its failure surfaces as 'Restore failed' naming the
     * import. A present dump must never be silently skipped while restore
     * reports success (platform-028/031).
     */
    #[Group('integration')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testDumpPresentDrivesDatabaseImport(): void
    {
        self::assertFalse(defined('PHLIX_CONFIG_DIR'), 'the isolated process must start with the constant free');

        $configDir = $this->scratchDir('cfg_');
        $sinkDir = $this->scratchDir('sink_');
        $this->writeConfigFixtures($configDir, $sinkDir, ['enabled' => false]);

        $archive = $this->makeDumpArchive($this->scratchDir('dump_'));
        $id = $this->registerRestoreTemp('restore-import-');

        $this->db->method('query')->willReturn([[
            'file_path' => $archive,
            'checksum_sha256' => hash_file('sha256', $archive),
            'is_s3' => 0,
        ]]);

        $result = (new BackupManager($this->db))->restore($id);

        self::assertFalse($result->success);
        self::assertSame('Restore failed', $result->message);
        self::assertMatchesRegularExpression(
            '/mysql import failed with code:|Unable to start mysql/',
            (string) $result->error,
            'a staged database.sql must reach the mysql import'
        );
    }

    /**
     * An is_s3 row on a host with no S3 credentials is refused up front — the
     * download is never attempted and no temp archive is staged.
     */
    #[Group('integration')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testS3RowWithoutCredentialsIsRefusedBeforeDownload(): void
    {
        self::assertFalse(defined('PHLIX_CONFIG_DIR'), 'the isolated process must start with the constant free');

        $configDir = $this->scratchDir('cfg_');
        $sinkDir = $this->scratchDir('sink_');
        $this->writeConfigFixtures($configDir, $sinkDir, ['enabled' => false]);

        $id = $this->registerRestoreTemp('restore-nocreds-');

        $this->db->method('query')->willReturn([[
            'file_path' => 's3://phlix-test/some/key.tar.gz',
            'checksum_sha256' => str_repeat('a', 64),
            'is_s3' => 1,
        ]]);

        $result = (new BackupManager($this->db))->restore($id);

        self::assertFalse($result->success);
        self::assertSame('S3 not configured', $result->message);
        self::assertSame('Cannot download S3 backup - S3 not configured', $result->error);
        self::assertFileDoesNotExist(sys_get_temp_dir() . '/phlix_restore_' . $id . '.tar.gz');
        self::assertDirectoryDoesNotExist(sys_get_temp_dir() . '/phlix_restore_' . $id);
    }

    /**
     * A download that fails (endpoint on a dead port, connection refused) is
     * reported with the object key named, and download() stages nothing — no
     * half-written archive is left in the temp directory.
     */
    #[Group('integration')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testS3DownloadFailureNamesKeyAndLeavesNoTempArchive(): void
    {
        self::assertFalse(defined('PHLIX_CONFIG_DIR'), 'the isolated process must start with the constant free');

        $configDir = $this->scratchDir('cfg_');
        $sinkDir = $this->scratchDir('sink_');
        $this->writeConfigFixtures($configDir, $sinkDir, [
            'enabled' => true,
            'bucket' => 'phlix-test',
            'region' => 'us-east-1',
            'access_key' => 'TESTKEY',
            'secret_key' => 'TESTSECRET',
            // Direct https to a closed port: connection refused, curl fails fast,
            // and the explicit scheme skips normalizeEndpoint's http upgrade arm.
            'endpoint' => 'https://127.0.0.1:1',
            'prefix' => '',
        ]);

        $id = $this->registerRestoreTemp('restore-dl-');

        $this->db->method('query')->willReturn([[
            'file_path' => 's3://phlix-test/backup/key.tar.gz',
            'checksum_sha256' => str_repeat('b', 64),
            'is_s3' => 1,
        ]]);

        $result = (new BackupManager($this->db))->restore($id);

        self::assertFalse($result->success);
        self::assertSame('S3 download failed', $result->message);
        self::assertSame('Failed to download backup from S3: backup/key.tar.gz', $result->error);
        self::assertFileDoesNotExist(sys_get_temp_dir() . '/phlix_restore_' . $id . '.tar.gz');
        self::assertDirectoryDoesNotExist(sys_get_temp_dir() . '/phlix_restore_' . $id);
    }

    /**
     * A row whose checksum matches bytes that are not a gzip archive fails at
     * extraction: the tar exit code surfaces through the public result as
     * 'Restore failed' rather than a partial or silent success.
     */
    public function testExtractionFailureSurfacesAsRestoreFailedWithExitCode(): void
    {
        $dir = $this->scratchDir('corrupt_');
        $archive = $dir . '/not-a-gzip.tar.gz';
        file_put_contents($archive, 'this file is not a gzip archive at all');

        $id = $this->registerRestoreTemp('restore-corrupt-');

        $this->db->method('query')->willReturn([[
            'file_path' => $archive,
            'checksum_sha256' => hash_file('sha256', $archive),
            'is_s3' => 0,
        ]]);

        $result = (new BackupManager($this->db))->restore($id);

        self::assertFalse($result->success);
        self::assertSame('Restore failed', $result->message);
        self::assertStringStartsWith('tar archive extraction failed with code: ', (string) $result->error);
    }

    /**
     * Mint a collision-free restore id and register both product temp paths it
     * implies (staging dir + downloaded archive) for this case's teardown —
     * the S439 census law: whoever mints a phlix_* path sweeps it.
     */
    private function registerRestoreTemp(string $prefix): string
    {
        $id = $prefix . bin2hex(random_bytes(4));
        $base = sys_get_temp_dir() . '/phlix_restore_' . $id;

        $this->restoreTempPaths[] = $base;
        $this->restoreTempPaths[] = $base . '.tar.gz';

        return $id;
    }

    /**
     * Build a real tar.gz carrying a database.sql dump, as restore() expects
     * from createBackup(). tar is the same binary the product invokes.
     */
    private function makeDumpArchive(string $dir): string
    {
        $staging = $dir . '/stage';
        mkdir($staging, 0755, true);
        file_put_contents($staging . '/database.sql', "-- restore import probe dump\nSELECT 1;\n");

        $archive = $dir . '/with-dump.tar.gz';
        $output = [];
        exec(
            'tar -czf ' . escapeshellarg($archive) . ' -C ' . escapeshellarg($staging) . ' database.sql',
            $output,
            $exitCode
        );
        self::assertSame(0, $exitCode, 'fixture tar must succeed: ' . implode("\n", $output));

        return $archive;
    }

    /**
     * Drop backup.php + database.php into a scratch config dir and take the
     * process over with PHLIX_CONFIG_DIR. The database fixture points the
     * import at a closed port so any real mysql client fails fast and
     * hermetically — the same venue idiom as the dump-side tests.
     *
     * @param array<string, mixed> $s3
     */
    private function writeConfigFixtures(string $configDir, string $sinkDir, array $s3): void
    {
        file_put_contents($configDir . '/database.php', "<?php\nreturn " . var_export([
            'connections' => [
                'mysql' => [
                    'host' => '127.0.0.1',
                    'port' => 1,
                    'username' => 'root',
                    'password' => '',
                    'database' => 'phlix_test',
                ],
            ],
        ], true) . ";\n");

        file_put_contents($configDir . '/backup.php', "<?php\nreturn " . var_export([
            'enabled' => true,
            'local_path' => $sinkDir,
            'retention_count' => 5,
            'auto_backup_interval_days' => 0,
            's3' => $s3,
        ], true) . ";\n");

        define('PHLIX_CONFIG_DIR', $configDir);
    }

    private function scratchDir(string $prefix): string
    {
        $dir = sys_get_temp_dir() . '/phlix_s452_' . $prefix . bin2hex(random_bytes(6));
        mkdir($dir, 0755, true);
        $this->scratchDirs[] = $dir;

        return $dir;
    }

    private static function rmrf(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $path = $dir . '/' . $item;
            if (is_link($path)) {
                // is_dir() follows symlinks — unlinking the link first keeps
                // recursive fixtures (and their targets) from surviving cleanup.
                @unlink($path);
                continue;
            }

            is_dir($path) ? self::rmrf($path) : @unlink($path);
        }

        @rmdir($dir);
    }
}
