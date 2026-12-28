<?php

namespace Phlix\Tests\Unit\Admin;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Phlix\Admin\BackupManager;
use Phlix\Common\Logger\LoggerFactory;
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
 * started, (b) a present database.sql always reaches the database toolchain —
 * since platform-05 that means the pre-restore snapshot runs first and a dead
 * DB fails closed, never a silent skip while restore reports success
 * (platform-028/031), (c) an S3 row without credentials is refused before any
 * download is attempted, (d) a failed download names the object key and stages
 * no temp archive, (e) an extraction failure surfaces through the public result
 * as 'Restore failed' carrying the tar exit code, (f) platform-05 gate 1: a
 * restore without the echo-the-ID confirm token refuses before the backups
 * table is even read, and (g) platform-05 happy path against the venue mysqld:
 * the snapshot lands (0600, completion marker) before the import and configs
 * stage as `.php.new` — the live config is never clobbered under running
 * workers.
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

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        // Captured-logger idiom (AdminSettingsControllerErrorEnvelopeTest
        // precedent): the restore legs drive REAL BackupManager instances whose
        // eager config load touches the 'application' channel. Without an
        // initialized handler, once-014's zero-handler fallback emits the
        // one-time php://stderr notice that PHPUnit records as an error.
        LoggerFactory::reset();
        $loggerDir = sys_get_temp_dir() . '/phlix_s452_logger_' . uniqid('', true);
        mkdir($loggerDir, 0775, true);
        $this->scratchDirs[] = $loggerDir;
        file_put_contents(
            $loggerDir . '/logger.php',
            "<?php\nreturn [\n"
            . "    'default' => 'file',\n"
            . "    'handlers' => [\n"
            . "        'file' => [\n"
            . "            'type' => 'stream',\n"
            . "            'path' => " . var_export($loggerDir . '/app.log', true) . ",\n"
            . "            'level' => 'debug',\n"
            . "        ],\n"
            . "    ],\n"
            . "];\n",
        );
        LoggerFactory::init($loggerDir . '/logger.php');

        $this->db = $this->createMock(Connection::class);
    }

    #[\Override]
    protected function tearDown(): void
    {
        LoggerFactory::reset();
        // Boundary law (tests/bootstrap.php): a file that resets the factory
        // restores the configured state — never leave it bare for the next file.
        LoggerFactory::init(__DIR__ . '/../../../config/logger.php');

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

        $result = (new BackupManager($this->db))->restore($id, $id);

        self::assertFalse($result->success);
        self::assertSame('Checksum mismatch', $result->message);
        self::assertSame("Expected {$expectedChecksum}, got {$actualChecksum}", $result->error);
        self::assertDirectoryDoesNotExist(sys_get_temp_dir() . '/phlix_restore_' . $id);
        self::assertFileExists($archive);
    }

    /**
     * With the integrity gate passed and a staged database.sql inside the
     * archive, the restore always reaches the database toolchain: platform-05
     * put a pre-restore snapshot (mysqldump of the CURRENT database) in front
     * of the import, so against a closed port the snapshot leg fails first and
     * surfaces through the public result as 'Restore failed' naming mysqldump.
     * The standing law this leg pins is unchanged: a present dump must never be
     * silently skipped while restore reports success (platform-028/031) — a
     * dead database now aborts the restore BEFORE any destructive import,
     * which is precisely what the snapshot gate is for.
     */
    #[Group('integration')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testDumpPresentDrivesDatabaseToolchainAndFailsClosedAtTheSnapshot(): void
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

        $result = (new BackupManager($this->db))->restore($id, $id);

        self::assertFalse($result->success);
        self::assertSame('Restore failed', $result->message);
        self::assertMatchesRegularExpression(
            '/mysqldump failed with code:|Unable to start mysqldump/',
            (string) $result->error,
            'a staged database.sql must drive the pre-restore snapshot (platform-05); the import is covered by the happy-path leg'
        );
        self::assertSame(
            [],
            glob($sinkDir . '/pre_restore_snapshot_*.sql') ?: [],
            'an aborted snapshot must not leave a partial safety file masquerading as restorable state'
        );
    }

    /**
     * platform-05 gate 1: restore() without the confirm token refuses with
     * 'Confirmation required' naming the echo-the-ID contract — and touches
     * NOTHING: the backups table is never queried, no staging directory is
     * minted, no archive is downloaded. The refusal detail must carry the ID
     * back (it IS the token) and the CLI hint.
     */
    public function testRefusesWithoutConfirmTokenTouchingNothing(): void
    {
        $id = $this->registerRestoreTemp('restore-noconf-');

        $this->db->expects($this->never())->method('query');

        $result = (new BackupManager($this->db))->restore($id);

        self::assertFalse($result->success);
        self::assertSame(BackupManager::RESTORE_CONFIRMATION_REQUIRED, $result->message);
        self::assertStringContainsString("'{$id}'", (string) $result->error, 'the refusal must echo the ID — it is the token');
        self::assertStringContainsString('--confirm=', (string) $result->error, 'the refusal must name the CLI flag that satisfies it');
        self::assertDirectoryDoesNotExist(sys_get_temp_dir() . '/phlix_restore_' . $id);
        self::assertFileDoesNotExist(sys_get_temp_dir() . '/phlix_restore_' . $id . '.tar.gz');
    }

    /**
     * platform-05 gate 1, wrong-token arm: a token that does not echo the
     * backup ID is the same refusal — the gate is an equality check, never a
     * "some token is present" check.
     */
    public function testRefusesConfirmTokenThatDoesNotEchoTheBackupId(): void
    {
        $id = $this->registerRestoreTemp('restore-badtok-');

        $this->db->expects($this->never())->method('query');

        $result = (new BackupManager($this->db))->restore($id, 'some-other-id');

        self::assertFalse($result->success);
        self::assertSame(BackupManager::RESTORE_CONFIRMATION_REQUIRED, $result->message);
        self::assertDirectoryDoesNotExist(sys_get_temp_dir() . '/phlix_restore_' . $id);
    }

    /**
     * platform-05, accepted-token arm: the echo token lets the request through
     * to the normal lookup — a missing row still fails the ordinary 'Backup not
     * found' way, proving the gate gates, it does not disable.
     */
    public function testEchoTokenPassesTheGateAndReachesTheOrdinaryLookup(): void
    {
        $id = 'restore-gatepass-' . bin2hex(random_bytes(4));

        $this->db->method('query')->willReturn([]);

        $result = (new BackupManager($this->db))->restore($id, $id);

        self::assertFalse($result->success);
        self::assertSame('Backup not found', $result->message);
        self::assertSame("No backup found with ID: {$id}", $result->error);
    }

    /**
     * platform-05 happy path against the venue mysqld: a valid token drives the
     * full destructive sequence — the CURRENT database is snapshotted into the
     * sink (0600, mysqldump completion marker) BEFORE the archive dump is
     * imported, and the archive's config lands as `staged.php.new` beside (not
     * over) the live file, with the success message naming both. When the host
     * database is unreachable with the scratch credentials this test creates
     * its own venue and skips honestly; every other leg of this file stays
     * hermetic.
     */
    #[Group('integration')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testRealDatabaseRestoreSnapshotsThenImportsAndStagesConfigsNew(): void
    {
        self::assertFalse(defined('PHLIX_CONFIG_DIR'), 'the isolated process must start with the constant free');

        $dsn = ['host' => '127.0.0.1', 'port' => 3306, 'username' => 'root', 'password' => 'root', 'database' => 'phlix_sp05_happy'];

        if ($this->mysqlCliExit(['mysql', '-e', 'SELECT 1']) !== 0) {
            $this->markTestSkipped('venue mysqld at 127.0.0.1:3306 is not reachable with the scratch credentials (platform-05 happy path needs a live database)');
        }

        $dropped = false;
        try {
            self::assertSame(0, $this->mysqlCliExit(['mysql', '-e', 'CREATE DATABASE `' . $dsn['database'] . '`']), 'scratch database must be creatable');

            $configDir = $this->scratchDir('hcfg_');
            $sinkDir = $this->scratchDir('hsink_');
            $archive = $this->makeDumpAndConfigArchive($this->scratchDir('hdump_'), $dsn);
            $id = $this->registerRestoreTemp('restore-happy-');

            file_put_contents($configDir . '/database.php', "<?php\nreturn " . var_export([
                'connections' => ['mysql' => $dsn],
            ], true) . ";\n");
            file_put_contents($configDir . '/backup.php', "<?php\nreturn " . var_export([
                'enabled' => true,
                'local_path' => $sinkDir,
                'retention_count' => 5,
                'auto_backup_interval_days' => 0,
                's3' => ['enabled' => false],
            ], true) . ";\n");
            define('PHLIX_CONFIG_DIR', $configDir);

            $this->db->method('query')->willReturn([[
                'file_path' => $archive,
                'checksum_sha256' => hash_file('sha256', $archive),
                'is_s3' => 0,
            ]]);

            $result = (new BackupManager($this->db))->restore($id, $id);

            self::assertTrue($result->success, 'the happy path must restore: ' . (string) $result->error);
            self::assertStringContainsString("Backup '{$id}' restored successfully", $result->message);
            self::assertStringContainsString('pre_restore_snapshot', $result->message, 'the success message must name the safety snapshot');
            self::assertStringContainsString('.php.new — effective on restart', $result->message);

            $snapshots = glob($sinkDir . '/pre_restore_snapshot_*_' . $id . '.sql') ?: [];
            self::assertCount(1, $snapshots, 'exactly one pre-restore snapshot must land in the sink');
            $snapshot = $snapshots[0];
            self::assertSame(0600, fileperms($snapshot) & 0777, 'the snapshot carries staged credentials: owner-only');
            $snapshotBody = (string) file_get_contents($snapshot);
            self::assertStringContainsString('Dump completed', $snapshotBody, 'the snapshot must be a mysqldump run with the product completion marker, not a shell echo');

            self::assertFileExists($configDir . '/staged.php.new');
            self::assertSame("<?php return ['staged' => true];\n", file_get_contents($configDir . '/staged.php.new'));
            self::assertFileDoesNotExist($configDir . '/staged.php', 'platform-05: restore never clobbers a live config while workers run');
        } finally {
            $dropped = $this->mysqlCliExit(['mysql', '-e', 'DROP DATABASE IF EXISTS `' . $dsn['database'] . '`']) === 0;
        }

        self::assertTrue($dropped, 'the scratch database must be dropped by this test (venue hygiene law)');
    }

    /**
     * Build a real tar.gz carrying a database.sql dump AND a config/staged.php,
     * as a shipped createBackup() archive looks — the happy-path fixture needs
     * both legs (import + .new staging) present in one restore.
     *
     * @param array<string, mixed> $dsn
     */
    private function makeDumpAndConfigArchive(string $dir, array $dsn): string
    {
        $staging = $dir . '/stage';
        mkdir($staging . '/config', 0755, true);

        // A dump created BY the product shape: mysqldump the empty scratch DB so
        // the import leg exercises the real client with real bytes.
        $dump = $staging . '/database.sql';
        $argv = [
            'mysqldump', '--no-defaults', '--single-transaction', '--quick', '--lock-tables=false',
            '-h', (string) $dsn['host'], '-P', (string) $dsn['port'],
            '-u', (string) $dsn['username'],
            $dsn['database'],
        ];
        $env = getenv();
        $env['MYSQL_PWD'] = (string) $dsn['password'];
        $proc = proc_open($argv, [
            ['file', '/dev/null', 'r'],
            ['file', $dump, 'w'],
            ['file', '/dev/null', 'w'],
        ], $pipes, null, $env);
        self::assertNotFalse($proc);
        $status = proc_get_status($proc);
        while ($status['running'] === true) {
            usleep(10_000);
            $status = proc_get_status($proc);
            if (!is_resource($proc)) {
                break;
            }
        }
        if (is_resource($proc)) {
            proc_close($proc);
        }
        self::assertSame(0, $status['exitcode'], 'fixture mysqldump must succeed');

        file_put_contents($staging . '/config/staged.php', "<?php return ['staged' => true];\n");

        $archive = $dir . '/full.tar.gz';
        $output = [];
        exec('tar -czf ' . escapeshellarg($archive) . ' -C ' . escapeshellarg($staging) . ' database.sql config', $output, $exitCode);
        self::assertSame(0, $exitCode, 'fixture tar must succeed: ' . implode("\n", $output));

        return $archive;
    }

    /**
     * Run one mysql/mysqldump client argv against the venue with MYSQL_PWD,
     * returning the exit code. Stdin from /dev/null per house law.
     *
     * @param list<string> $argv
     */
    private function mysqlCliExit(array $argv): int
    {
        $full = array_merge(
            ['/usr/bin/' . $argv[0], '--no-defaults', '-h', '127.0.0.1', '-P', '3306', '-u', 'root'],
            array_slice($argv, 1),
        );
        $env = getenv();
        $env['MYSQL_PWD'] = 'root';
        $descriptors = [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']];
        $proc = proc_open($full, $descriptors, $pipes, null, $env);
        if ($proc === false) {
            return -1;
        }
        $status = proc_get_status($proc);
        while ($status['running']) {
            usleep(10_000);
            $status = proc_get_status($proc);
            if (!is_resource($proc)) {
                break;
            }
        }
        $code = $status['exitcode'];
        if (is_resource($proc)) {
            proc_close($proc);
        }

        return $code;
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

        $result = (new BackupManager($this->db))->restore($id, $id);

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

        $result = (new BackupManager($this->db))->restore($id, $id);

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

        $result = (new BackupManager($this->db))->restore($id, $id);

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
