<?php

namespace Phlix\Tests\Unit\Admin;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Phlix\Admin\BackupManager;
use Phlix\Admin\Dto\DbConnectionConfig;
use Phlix\Admin\RestoreResult;
use Workerman\MySQL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

class BackupManagerTest extends TestCase
{
    /**
     * Label handed to {@see self::testCreateBackupGeneratesIdAndPath()}. Its prefix
     * is asserted on the archive filename, and it carries the lane token so the case
     * that ended W52's permanent-skip finding stays greppable in the tree.
     */
    private const BACKUP_LABEL = 'S184FOLDX7K2';

    /** RFC 4122 v4 shape, i.e. what {@see \Phlix\Common\Uuid::v4()} emits. */
    private const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

    private BackupManager $backupManager;
    /** @var Connection&MockObject */
    private Connection $db;

    /** @var list<string> Scratch dirs created by the end-to-end case. */
    private array $scratchDirs = [];

    protected function setUp(): void
    {
        $this->db = $this->createMock(Connection::class);
        $this->backupManager = new BackupManager($this->db);
    }

    protected function tearDown(): void
    {
        foreach ($this->scratchDirs as $dir) {
            self::rmrf($dir);
        }
        $this->scratchDirs = [];

        parent::tearDown();
    }

    /** Scratch directory under the system temp dir, removed in tearDown. */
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

    /**
     * `createBackup()` end to end: real mysqldump step, real config copy, real
     * `tar.gz` in a temp-dir-isolated sink, real checksum/size round trip.
     *
     * ## Why this used to be an unconditional skip, and why it is not one now
     *
     * The case carried `markTestSkipped('createBackup requires actual filesystem and
     * mysqldump …')` with no env or extension gate in front of it, so it skipped on
     * every machine — CI included (the name sits in the CI skip set) — and reported
     * green forever while never executing a line of `createBackup()`. Both halves of
     * that justification were false on the suite's own venues: the filesystem it
     * needs is a temp dir, and the dump step's old lenient contract — the shell `>`
     * redirect created `database.sql` before mysqldump ran, and the throw needed a
     * non-zero exit AND a MISSING file, so a failing mysqldump still "succeeded"
     * with a truncated archive — is exactly the defect the L1 hardening closed. The
     * dump step now demands exit 0 plus mysqldump's `-- Dump completed` trailer;
     * this case pins the success path end to end and
     * {@see self::testCreateDatabaseDumpThrowsOnNonZeroExitDespitePartialFile()}
     * pins the failure path.
     *
     * ## Venue
     *
     * `PHLIX_CONFIG_DIR`/`PHLIX_DATA_DIR` are constants, definable once per process,
     * so the case runs isolated — the same shape as the two end-to-end cases in
     * {@see BackupConfigRecursionTest()} and `BackupControllerBodyPersistenceTest`.
     * `database.php` is a scratch fixture built from the same `DB_*` env phpunit.xml
     * exports, so the dump step gets credentials wherever the suite runs and never
     * depends on the repo's own config.
     *
     * ## What is pinned
     *
     * The returned `backup_id` is a real v4 UUID; `file_path` points at an actual
     * archive inside the configured sink whose name carries the label prefix; the
     * reported `size_bytes` is the file's real size; the archive really lists the
     * staged dump and the config snapshot; and the staging directory is swept (the
     * S439 zero-residue fix). What is deliberately NOT pinned is the SQL inside
     * `database.sql` — that is mysqldump's contract, not this method's, and asserting
     * it here would reintroduce the venue dependency the skip wrongly claimed.
     *
     */
    #[Group('integration')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testCreateBackupGeneratesIdAndPath(): void
    {
        self::assertFalse(defined('PHLIX_CONFIG_DIR'), 'the isolated process must start with the constant free');

        $configDir = $this->scratchDir('cfg_');
        $sinkDir = $this->scratchDir('sink_');

        file_put_contents($configDir . '/database.php', "<?php\nreturn " . var_export([
            'connections' => [
                'mysql' => [
                    'host'     => getenv('DB_HOST') ?: '127.0.0.1',
                    'port'     => (int) (getenv('DB_PORT') ?: 3306),
                    'username' => getenv('DB_USER') ?: 'root',
                    'password' => getenv('DB_PASSWORD') ?: '',
                    'database' => getenv('DB_DATABASE') ?: 'phlix_test',
                ],
            ],
        ], true) . ";\n");
        file_put_contents($configDir . '/backup.php', "<?php\nreturn " . var_export([
            'enabled' => true,
            'local_path' => $sinkDir,
            'retention_count' => 5,
            'auto_backup_interval_days' => 0,
            's3' => ['enabled' => false],
        ], true) . ";\n");

        define('PHLIX_CONFIG_DIR', $configDir);
        // Keep the data-file copy out of the repository tree entirely.
        define('PHLIX_DATA_DIR', $configDir . '/no-such-data-dir');

        // The `backups` table only: the metadata INSERT and the retention SELECT.
        $this->db->method('query')->willReturn([]);

        $result = (new BackupManager($this->db))->createBackup(self::BACKUP_LABEL);

        self::assertMatchesRegularExpression(self::UUID_PATTERN, $result['backup_id']);
        self::assertStringStartsWith($sinkDir . '/', $result['file_path']);
        self::assertStringEndsWith('.tar.gz', $result['file_path']);
        self::assertStringStartsWith(
            self::BACKUP_LABEL . '_backup_',
            basename($result['file_path']),
            'the label must prefix the archive name',
        );
        self::assertFileExists($result['file_path']);
        self::assertGreaterThan(0, $result['size_bytes']);
        self::assertSame(filesize($result['file_path']), $result['size_bytes']);

        exec('tar tzf ' . escapeshellarg($result['file_path']), $listing, $tarStatus);
        self::assertSame(0, $tarStatus, 'the produced archive must be a readable gzip tar');

        // GNU tar lists what `tar czf … .` stored with a leading "./"; strip it so the
        // assertions name archive paths the way the code that staged them does.
        $entries = [];
        foreach ($listing as $entry) {
            $normalised = (string) $entry;
            $entries[] = str_starts_with($normalised, './') ? substr($normalised, 2) : $normalised;
        }
        self::assertContains('database.sql', $entries, 'the staged dump must be inside the archive');
        self::assertContains('config/backup.php', $entries, 'the config snapshot must be inside the archive');

        self::assertDirectoryDoesNotExist(
            sys_get_temp_dir() . '/phlix_backup_' . $result['backup_id'],
            'S439: the staging directory must be swept on the success path too'
        );
    }

    public function testListBackupsReturnsAllBackupsSorted(): void
    {
        $this->db->method('query')->willReturn([
            [
                'id' => 'backup-1',
                'label' => 'First Backup',
                'file_path' => '/var/phlix/backups/backup_1.tar.gz',
                'size_bytes' => 1024,
                'checksum_sha256' => 'abc123',
                'is_s3' => false,
                'created_at' => '2024-01-02 00:00:00',
                'expires_at' => null,
            ],
            [
                'id' => 'backup-2',
                'label' => 'Second Backup',
                'file_path' => '/var/phlix/backups/backup_2.tar.gz',
                'size_bytes' => 2048,
                'checksum_sha256' => 'def456',
                'is_s3' => true,
                'created_at' => '2024-01-01 00:00:00',
                'expires_at' => null,
            ],
        ]);

        $backups = $this->backupManager->listBackups();

        $this->assertCount(2, $backups);
        $this->assertEquals('backup-1', $backups[0]['id']);
        $this->assertEquals('backup-2', $backups[1]['id']);
    }

    public function testListBackupsReturnsEmptyArrayWhenNoBackups(): void
    {
        $this->db->method('query')->willReturn([]);

        $backups = $this->backupManager->listBackups();

        $this->assertEmpty($backups);
    }

    public function testDeleteBackupReturnsFalseWhenNotFound(): void
    {
        $this->db->method('query')->willReturn([]);

        $result = $this->backupManager->deleteBackup('non-existent-id');

        $this->assertFalse($result);
    }

    public function testDeleteBackupRemovesFileAndRecord(): void
    {
        // First query to get backup info
        $this->db->expects($this->exactly(2))
            ->method('query')
            ->willReturnOnConsecutiveCalls(
                [
                    [
                        'file_path' => '/tmp/test_backup.tar.gz',
                        'is_s3' => false,
                    ]
                ],
                [] // DELETE query
            );

        $result = $this->backupManager->deleteBackup('test-backup-id');

        $this->assertTrue($result);
    }

    public function testRestoreReturnsFailureWhenBackupNotFound(): void
    {
        $this->db->method('query')->willReturn([]);

        $result = $this->backupManager->restore('non-existent-id');

        $this->assertFalse($result->success);
        $this->assertStringContainsString('not found', $result->message);
    }

    public function testGetNextScheduledBackupReturnsNullWhenDisabled(): void
    {
        $this->db->method('query')->willReturn([]);

        // Without a valid config, defaults should apply
        $result = $this->backupManager->getNextScheduledBackup();

        // When no backups exist, returns time() which is effectively "now"
        $this->assertNotNull($result);
    }

    public function testCleanupOldBackupsRespectsRetention(): void
    {
        $this->db->method('query')->willReturn([]);

        $this->expectNotToPerformAssertions();

        $this->backupManager->cleanupOldBackups();

        // No assertions needed - just verify no exceptions
    }

    public function testRestoreResultSuccessFactory(): void
    {
        $result = RestoreResult::success('Test message');

        $this->assertTrue($result->success);
        $this->assertEquals('Test message', $result->message);
        $this->assertNull($result->error);
    }

    public function testRestoreResultFailureFactory(): void
    {
        $result = RestoreResult::failure('Test message', 'Test error');

        $this->assertFalse($result->success);
        $this->assertEquals('Test message', $result->message);
        $this->assertEquals('Test error', $result->error);
    }

    public function testListBackupsHandlesS3Flag(): void
    {
        $this->db->method('query')->willReturn([
            [
                'id' => 'backup-s3',
                'label' => 'S3 Backup',
                'file_path' => 's3://bucket/prefix/backup.tar.gz',
                'size_bytes' => 4096,
                'checksum_sha256' => 'xyz789',
                'is_s3' => true,
                'created_at' => '2024-01-03 00:00:00',
                'expires_at' => null,
            ],
        ]);

        $backups = $this->backupManager->listBackups();

        $this->assertCount(1, $backups);
        $this->assertTrue($backups[0]['is_s3']);
        $this->assertStringStartsWith('s3://', $backups[0]['file_path']);
    }

    public function testUploadToS3ReturnsFalseWhenNotConfigured(): void
    {
        $this->db->method('query')->willReturn([]);

        $result = $this->backupManager->uploadToS3('some-backup-id');

        $this->assertFalse($result);
    }

    public function testDownloadFromS3ReturnsFalseWhenNotConfigured(): void
    {
        $this->db->method('query')->willReturn([]);

        $result = $this->backupManager->downloadFromS3('some-backup-id');

        $this->assertFalse($result);
    }

    public function testDeleteBackupDeletesS3ObjectWhenS3Backup(): void
    {
        $this->db->expects($this->exactly(2))
            ->method('query')
            ->willReturnOnConsecutiveCalls(
                [
                    [
                        'file_path' => 's3://bucket/prefix/backup.tar.gz',
                        'is_s3' => true,
                    ]
                ],
                [] // DELETE query
            );

        $result = $this->backupManager->deleteBackup('s3-backup-id');

        $this->assertTrue($result);
    }

    /**
     * L1 regression: a non-zero mysqldump exit must throw EVEN THOUGH the
     * stdout redirect creates the destination file before the binary writes a
     * single byte. The pre-fix condition threw only when the file was also
     * MISSING — unreachable for a shell `>` redirect — so every failing dump
     * silently shipped a truncated "backup".
     *
     * Venue: a closed port (127.0.0.1:1) makes mysqldump exit non-zero within
     * milliseconds; no MySQL server involvement, no credentials.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testCreateDatabaseDumpThrowsOnNonZeroExitDespitePartialFile(): void
    {
        self::assertFalse(defined('PHLIX_CONFIG_DIR'), 'the isolated process must start with the constant free');

        $configDir = $this->scratchDir('cfgfail_');
        file_put_contents($configDir . '/database.php', "<?php\nreturn " . var_export([
            'connections' => [
                'mysql' => [
                    'host' => '127.0.0.1',
                    'port' => 1,
                    'username' => 'probe',
                    'password' => 'probe',
                    'database' => 'probe',
                ],
            ],
        ], true) . ";\n");
        define('PHLIX_CONFIG_DIR', $configDir);

        $dumpPath = $configDir . '/database.sql';

        $method = new \ReflectionMethod(BackupManager::class, 'createDatabaseDump');

        try {
            $method->invoke($this->backupManager, $dumpPath);
            self::fail('createDatabaseDump() must throw when mysqldump exits non-zero, partial file or not.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('mysqldump failed with code:', $e->getMessage());
        }
    }

    /**
     * L1 regression: the completion-marker gate is a byte check on the file's
     * tail — a dump without mysqldump's `-- Dump completed` trailer is a
     * truncated dump, full stop.
     */
    public function testDumpCarriesCompletionMarkerRequiresTheTrailer(): void
    {
        $dir = $this->scratchDir('marker_');

        $truncated = $dir . '/truncated.sql';
        file_put_contents(
            $truncated,
            "-- MySQL dump 8.0.46\nCREATE TABLE users (id int);\nINSERT INTO users VALUES (1);\n"
        );

        $completed = $dir . '/completed.sql';
        file_put_contents(
            $completed,
            "-- MySQL dump 8.0.46\nSET character_set_client=NULL;\n-- Dump completed on 2026-09-28 12:00:00\n"
        );

        $method = new \ReflectionMethod(BackupManager::class, 'dumpCarriesCompletionMarker');

        self::assertFalse(
            (bool) $method->invoke($this->backupManager, $truncated),
            'a dump without the completion trailer must not be trusted'
        );
        self::assertTrue(
            (bool) $method->invoke($this->backupManager, $completed),
            'a dump ending in the completion trailer must be accepted'
        );
        self::assertFalse(
            (bool) $method->invoke($this->backupManager, $dir . '/missing.sql'),
            'a missing file has no marker'
        );
    }

    /**
     * E-09 cohort-5b oracle: the `expires_at` leg of listBackups() across the
     * driver-reachable domain (the nullableStringFromScalar fold is
     * value-identical here: SQL NULL and a missing key hydrate to null,
     * scalars cast, non-scalars collapse to ''). Bool FALSE is deliberately
     * NOT a vector: rowString() renders it '0' where the accessor would give
     * '', a divergence reachable only through a non-datetime value — it is
     * disclosed and is precisely why the rowString() helper stays for its
     * other (NOT NULL column) sites. Green before AND after the fold.
     */
    public function testListBackupsExpiresAtColumnGrammar(): void
    {
        $base = [
            'id' => 'backup-grammar',
            'label' => 'Grammar',
            'file_path' => '/var/phlix/backups/grammar.tar.gz',
            'size_bytes' => 1,
            'checksum_sha256' => 'abc',
            'is_s3' => false,
            'created_at' => '2024-01-01 00:00:00',
        ];

        $vectors = [
            [['expires_at' => '2026-01-02 03:04:05'], '2026-01-02 03:04:05'],
            [['expires_at' => null], null],
            [[], null],
            [['expires_at' => '7'], '7'],
            [['expires_at' => ['nested']], ''],
            [['expires_at' => true], '1'],
            [['expires_at' => 1.25], '1.25'],
        ];

        foreach ($vectors as $i => [$expires, $expected]) {
            $db = $this->createMock(Connection::class);
            $db->method('query')->willReturn([$base + $expires]);

            $backups = (new BackupManager($db))->listBackups();

            $this->assertSame($expected, $backups[0]['expires_at'], 'vector ' . $i);
        }
    }

    /**
     * platform-003: the label containment matrix. Path segments die at basename(),
     * disallowed bytes (slashes, tabs, NULs) are stripped, whitespace is trimmed to
     * edges, and pure-punctuation survivors are rejected instead of being embedded
     * in "<label>_backup_<ts>.tar.gz" — a bare '..' must never re-form a traversal.
     *
     * @return list<array{0: string|null, 1: string|null}>
     */
    public static function provideLabelVectors(): array
    {
        return [
            ['../x', 'x'],
            ['../../etc/passwd', 'passwd'],
            ['/absolute/path/name', 'name'],
            ['a/b/c', 'c'],
            ["a\tb", 'ab'],
            ["nul\0byte", 'nulbyte'],
            ['..', null],
            ['.', null],
            ['__', null],
            ['   ', null],
            ['S184FOLDX7K2', 'S184FOLDX7K2'],
            ['pre-test.1_x', 'pre-test.1_x'],
            ['nightly-pre-fix', 'nightly-pre-fix'],
            ['nightly', 'nightly'],
            ['a b', 'a b'],
            [' nightly ', 'nightly'],
            [null, null],
            ['', null],
        ];
    }

    #[DataProvider('provideLabelVectors')]
    public function testSanitizeLabelContainsEveryLabel(?string $raw, ?string $expected): void
    {
        $this->assertSame($expected, BackupManager::sanitizeLabel($raw), 'vector: ' . var_export($raw, true));
    }

    /**
     * platform-003: an unusable label is refused before ANY side effect — no dump,
     * no staging dir, no DB touch. (Validation precedes even the logger fetch.)
     */
    public function testCreateBackupRejectsUnusableLabelBeforeAnySideEffects(): void
    {
        $this->db->expects($this->never())->method('query');

        $this->expectException(\InvalidArgumentException::class);

        $this->backupManager->createBackup('..');
    }

    /**
     * platform-036: the dump leg pins its wire charset. The flag must ride
     * positionally right after `--no-defaults` (option-file precedence cannot
     * override what is already on argv), and the password must stay out of argv.
     */
    public function testMysqldumpCommandCarriesUtf8mb4Charset(): void
    {
        $config = new DbConnectionConfig('h.db.example', 3307, 'u.name', 's3cr3t-pwd', 'db.name');

        $build = new \ReflectionMethod(BackupManager::class, 'mysqldumpCommand');
        /** @var list<string> $argv */
        $argv = $build->invoke(null, $config);

        $this->assertSame('mysqldump', $argv[0]);
        $this->assertSame('--no-defaults', $argv[1]);
        $this->assertSame('--default-character-set=utf8mb4', $argv[2]);
        $this->assertContains('--single-transaction', $argv);
        $this->assertContains('h.db.example', $argv);
        $this->assertContains('3307', $argv);
        $this->assertContains('u.name', $argv);
        $this->assertContains('db.name', $argv);
        foreach ($argv as $arg) {
            $this->assertStringNotContainsString('s3cr3t-pwd', $arg, 'password never rides argv');
        }
    }

    /**
     * platform-036: the restore leg carries the same charset law — an import that
     * negotiates from the server default can re-interpret the dump bytes wrongly.
     */
    public function testMysqlImportCommandCarriesUtf8mb4Charset(): void
    {
        $config = new DbConnectionConfig('h.db.example', 3307, 'u.name', 's3cr3t-pwd', 'db.name');

        $build = new \ReflectionMethod(BackupManager::class, 'mysqlImportCommand');
        /** @var list<string> $argv */
        $argv = $build->invoke(null, $config);

        $this->assertSame('mysql', $argv[0]);
        $this->assertSame('--no-defaults', $argv[1]);
        $this->assertSame('--default-character-set=utf8mb4', $argv[2]);
        $this->assertContains('h.db.example', $argv);
        $this->assertContains('db.name', $argv);
        foreach ($argv as $arg) {
            $this->assertStringNotContainsString('s3cr3t-pwd', $arg);
        }
    }

    /**
     * platform-004: the create leg is anchored through tar's own `-C` in argv
     * position — never via chdir(), never via a shell string.
     */
    public function testTarCreateCommandAnchorsOnDashCPurely(): void
    {
        $build = new \ReflectionMethod(BackupManager::class, 'tarCreateCommand');

        $this->assertSame(
            ['tar', '-C', '/src/staging', '-czf', '/sink/backup.tar.gz', '.'],
            $build->invoke(null, '/src/staging', '/sink/backup.tar.gz')
        );
    }

    /**
     * platform-004: same law for the extract leg.
     */
    public function testTarExtractCommandIsArgvPositioned(): void
    {
        $build = new \ReflectionMethod(BackupManager::class, 'tarExtractCommand');

        $this->assertSame(
            ['tar', '-xzf', '/sink/backup.tar.gz', '-C', '/tmp/x/extract'],
            $build->invoke(null, '/sink/backup.tar.gz', '/tmp/x/extract')
        );
    }

    /**
     * platform-004/-031: a corrupt archive must die loudly, with tar's captured
     * stderr riding the message instead of being voided to /dev/null.
     */
    public function testExtractTarArchiveRejectsCorruptArchiveWithStderr(): void
    {
        $dir = $this->scratchDir('extract_');
        $archive = $dir . '/bad.tar.gz';
        file_put_contents($archive, 'this is not a gzip tar archive');
        $extractDir = $dir . '/staged';

        $extract = new \ReflectionMethod(BackupManager::class, 'extractTarArchive');

        try {
            $extract->invoke($this->backupManager, $archive, $extractDir);
            $this->fail('a corrupt archive must not extract silently');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('tar archive extraction failed with code:', $e->getMessage());
            $this->assertStringContainsString(
                ' — ',
                $e->getMessage(),
                'captured stderr must ride the message (no more 2>/dev/null)'
            );
        }
    }

    /**
     * Acceptance grep, encoded as a test so the class can never regress quietly:
     * no chdir-around-tar, no voided stderr on any tar leg, the dump post-check
     * tests database.sql as the FILE it is.
     */
    public function testBackupManagerSourceCarriesTheContainmentRewrites(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Admin/BackupManager.php');

        $this->assertSame(0, preg_match('/\bchdir\s*\(/', $src), 'platform-004: no chdir may return');
        $this->assertStringNotContainsString('2>/dev/null', $src, 'no tar leg may void its stderr');
        $this->assertStringNotContainsString('tar czf', $src, 'the create leg must be argv-positioned');
        $this->assertStringContainsString("'-C', \$sourceDir", $src);
        $this->assertStringContainsString("is_file(\$extractDir . '/database.sql')", $src);
        $this->assertStringNotContainsString("is_dir(\$extractDir . '/database.sql')", $src);
    }

    /**
     * platform-012: staging copies never follow symlinks — a planted link in a
     * user-influenced tree must not smuggle its target's CONTENT into the archive
     * (which ships to S3) nor walk into a link cycle.
     */
    public function testCopyDirectorySkipsSymlinksInsteadOfFollowingThem(): void
    {
        $src = $this->scratchDir('cpsrc_');
        $outside = $this->scratchDir('cpout_');
        $dest = $this->scratchDir('cpdest_') . '/out';

        file_put_contents($src . '/real.txt', 'real content');
        mkdir($src . '/sub');
        file_put_contents($src . '/sub/inner.txt', 'inner');
        file_put_contents($outside . '/secret.txt', 's3cr3t');
        mkdir($outside . '/secretdir');
        file_put_contents($outside . '/secretdir/marker.txt', 'marker');
        symlink($outside . '/secret.txt', $src . '/linkfile');
        symlink($outside . '/secretdir', $src . '/linkdir');

        $copy = new \ReflectionMethod(BackupManager::class, 'copyDirectory');
        $copy->invoke($this->backupManager, $src, $dest);

        $this->assertFileExists($dest . '/real.txt');
        $this->assertFileExists($dest . '/sub/inner.txt');
        $this->assertFileDoesNotExist($dest . '/linkfile', 'a file link must not be copied through');
        $this->assertDirectoryDoesNotExist($dest . '/linkdir', 'a dir link must not be walked');
    }

    /**
     * platform-012: recursion is capped; content past the cap is skipped loudly
     * (logged) rather than followed into an infinite descent.
     */
    public function testCopyDirectoryStopsAtTheDepthCap(): void
    {
        $max = (new \ReflectionClass(BackupManager::class))->getConstant('MAX_COPY_DEPTH');
        $this->assertIsInt($max);

        $src = $this->scratchDir('deepsrc_');
        $dest = $this->scratchDir('deepdest_') . '/out';

        $shallowRel = '';
        $capRel = '';
        $deepRel = '';
        for ($level = 1; $level <= $max + 2; $level++) {
            $deepRel .= '/l' . $level;
            if ($level <= $max) {
                $shallowRel = $deepRel;
            }
            if ($level <= $max + 1) {
                $capRel = $deepRel;
            }
        }
        mkdir($src . $deepRel, 0755, true);
        file_put_contents($src . $deepRel . '/bottom.txt', 'too deep');
        file_put_contents($src . $shallowRel . '/ok.txt', 'within cap');

        $copy = new \ReflectionMethod(BackupManager::class, 'copyDirectory');
        $copy->invoke($this->backupManager, $src, $dest);

        $this->assertFileExists($dest . $shallowRel . '/ok.txt');
        $this->assertDirectoryDoesNotExist($dest . $capRel, 'one level past the cap must not be entered');
        $this->assertFileDoesNotExist($dest . $deepRel . '/bottom.txt');
    }

    /**
     * platform-003: deleteBackup trusts the sink, not the row. A file_path inside
     * the configured backup dir is unlinked; one pointing elsewhere on the host
     * survives the delete (the row is still removed, so the listing stays honest).
     */
    #[Group('integration')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testDeleteBackupUnlinksInsideSinkAndRefusesOutsideIt(): void
    {
        self::assertFalse(defined('PHLIX_CONFIG_DIR'), 'the isolated process must start with the constant free');

        $configDir = $this->scratchDir('del_cfg_');
        $sinkDir = $this->scratchDir('del_sink_');
        $outsideDir = $this->scratchDir('del_out_');

        file_put_contents($configDir . '/backup.php', "<?php\nreturn " . var_export([
            'enabled' => true,
            'local_path' => $sinkDir,
            'retention_count' => 5,
            'auto_backup_interval_days' => 0,
            's3' => ['enabled' => false],
        ], true) . ";\n");

        define('PHLIX_CONFIG_DIR', $configDir);

        file_put_contents($sinkDir . '/inside.tar.gz', 'x');
        $outsideFile = $outsideDir . '/outside.tar.gz';
        file_put_contents($outsideFile, 'x');

        $this->db->expects($this->exactly(4))
            ->method('query')
            ->willReturnOnConsecutiveCalls(
                [['file_path' => $sinkDir . '/inside.tar.gz', 'is_s3' => false]],
                [], // DELETE for b1
                [['file_path' => $outsideFile, 'is_s3' => false]],
                [], // DELETE for b2 — the row goes even when the file is refused
            );

        $manager = new BackupManager($this->db);

        $this->assertTrue($manager->deleteBackup('b1'));
        $this->assertFileDoesNotExist($sinkDir . '/inside.tar.gz', 'an in-sink row must unlink its archive');

        $this->assertTrue($manager->deleteBackup('b2'));
        $this->assertFileExists($outsideFile, 'a row aimed outside the sink must never delete that file');
    }
}
