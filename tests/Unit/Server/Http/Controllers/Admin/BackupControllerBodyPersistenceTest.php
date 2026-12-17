<?php

/**
 * S271 — the backup `label` and schedule options are LIVE.
 *
 * BackupController::create() and ::updateSchedule() used to read
 * `$request->jsonBody`, a property that does not exist on
 * Phlix\Server\Http\Request (the decoded body is `Request::$body`), and the
 * `?? []` swallowed the undefined-property null — so every caller's `label`,
 * `auto_backup_interval_days` and `retention_count` were silently discarded.
 * PHPStan L9 does not flag reads of undefined properties here, so no gate
 * caught it; these tests are what keeps it caught from now on.
 *
 * The assertions land on PERSISTENCE, never on the request object: a label
 * driven through the real BackupManager write path is read back through the
 * real `listBackups()` reader from the simulated `backups` store (and checked
 * against the archive actually on disk), and schedule values are read back
 * from the config file the handler rewrites. Reverting either property name
 * reddens tests, but NOT symmetrically (mutation arms re-run at the S427 tip;
 * the S271 shape `$request->jsonBody ?? []` stays non-throwing there because
 * `??` consults Request::__isset(), which answers false without reaching the
 * S427 __get guard): the create() arm reddens exactly the one named label
 * test (a string-diff assertion, `-'nightly-pre-fix' +''`, not a status
 * class), while the updateSchedule() arm reddens TWO — the named schedule
 * test (`7 is identical to 9`) plus a collateral non-numeric-validation test
 * (`200 is identical to 400`), because the dead read also disarms that
 * handler's 400 guards.
 *
 * End-to-end style follows the suite's own conventions: the stateful
 * query-callback store mirrors `ServerSettingsRoundTripTest`, and the
 * per-test separate process with a scratch `PHLIX_CONFIG_DIR` mirrors
 * `BackupConfigRecursionTest` (a constant can be defined only once, so each
 * case that needs its own config dir runs in its own process).
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Http\Controllers\Admin;

use Phlix\Tests\Support\AssertionEscape\AssertedContract;
use PHPUnit\Framework\TestCase;
use Phlix\Admin\BackupManager;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Server\Http\Controllers\Admin\BackupController;
use Phlix\Server\Http\Request;
use Phlix\Tests\Support\Database\RequiresRealDatabase;
use Workerman\MySQL\Connection;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

final class BackupControllerBodyPersistenceTest extends TestCase
{
    use RequiresRealDatabase;

    /**
     * The simulated store's NOW() (see statefulBackupsConnection()). Fresh
     * created_at stamps ('2026-01-01 00:00:SS') always precede it and fresh
     * DATE_ADD-derived expires_at values (>= next day) always follow it, so a
     * createBackup drive can never already be expired at its own NOW().
     */
    private const FAKE_NOW = '2026-01-01 12:00:00';

    /** @var list<string> Directories to remove in tearDown. */
    private array $temp = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        // Captured-logger idiom (BackupManagerRestoreTest precedent): the
        // handlers drive REAL BackupManager instances whose eager config load
        // touches the 'application' channel. Without an initialized handler,
        // once-014's zero-handler fallback emits the one-time php://stderr
        // notice that PHPUnit records as an error.
        LoggerFactory::reset();
        // 2026-12-16 (PHPUnit 12, CI-serial Server corpus): a bare reset here left
        // the factory uninitialized; the next LoggerFactory::get() in this one-process
        // run belted its once-014 announcement into that test's captured output.
        // Restore the shipped config at the boundary: deterministic file-start, no fallback.
        LoggerFactory::init(dirname(__DIR__, 6) . '/config/logger.php');
        $loggerDir = sys_get_temp_dir() . '/phlix_s452_logger_' . uniqid('', true);
        mkdir($loggerDir, 0775, true);
        $this->temp[] = $loggerDir;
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
    }

    #[\Override]
    protected function tearDown(): void
    {
        LoggerFactory::reset();
        // 2026-12-16 (PHPUnit 12, CI-serial Server corpus): a bare reset here left
        // the factory uninitialized; the next LoggerFactory::get() in this one-process
        // run belted its once-014 announcement into that test's captured output.
        // Restore the shipped config at the boundary: deterministic file-start, no fallback.
        LoggerFactory::init(dirname(__DIR__, 6) . '/config/logger.php');

        foreach ($this->temp as $dir) {
            self::rmrf($dir);
        }
        $this->temp = [];
    }

    private function tmpdir(string $prefix): string
    {
        $dir = sys_get_temp_dir() . '/' . $prefix . bin2hex(random_bytes(6));
        mkdir($dir, 0755, true);
        $this->temp[] = $dir;

        return $dir;
    }

    private static function rmrf(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        foreach ($items === false ? [] : $items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            is_dir($path) ? self::rmrf($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    /**
     * Scratch config dir: `database.php` from the exported DB_* env (same
     * resolution as the CI workflow) so BackupManager's mysqldump step has
     * real credentials, and a caller-supplied `backup.php`.
     *
     * @param array<string, mixed> $backupConfig
     */
    private function scratchConfigDir(string $backupDir, array $backupConfig): string
    {
        $configDir = $this->tmpdir('phlix_s271_cfg_');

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

        file_put_contents($configDir . '/backup.php', "<?php\nreturn " . var_export($backupConfig, true) . ";\n");

        // Keep the archive out of the repo and the data-scan step out of the tree.
        define('PHLIX_CONFIG_DIR', $configDir);
        define('PHLIX_DATA_DIR', $configDir . '/no-data-dir');

        return $configDir;
    }

    /**
     * A `backups`-table stand-in driven through the REAL Workerman Connection
     * query() contract: query($sql, $params = null, $fetchmode) with params
     * null on the parameterless SELECT.
     *
     * Substring routing mirrors every query shape the manager can issue at
     * this store: the INSERT write leg, the expiry pass of
     * cleanupOldBackups(), the retention-overflow pass, both deleteBackup()
     * legs (the id-scoped SELECT and the DELETE that actually removes the
     * row), and the generic listBackups() read.
     *
     * r1 law (S-server-platform-02): the expiry SELECT —
     * `SELECT id, file_path, is_s3 FROM backups WHERE expires_at IS NOT NULL
     * AND expires_at < NOW() ORDER BY created_at ASC LIMIT 1000` — contains
     * `FROM backups` WITHOUT `LIMIT 1000 OFFSET`, so the generic branch used
     * to capture it and hand back every stored row. The createBackup drive
     * then "expired" its own brand-new row: deleteBackup() unlinked the
     * archive the test asserts exists (CI run 46961930518, failure #32).
     * The branch below must stay ahead of the generic `FROM backups` match.
     *
     * @param list<array<string, mixed>> $seedRows rows pre-placed in the store (expiry pin).
     * @return array{0: Connection, 1: array<int, array<string, mixed>>} mock + by-ref store
     */
    private function statefulBackupsConnection(array $seedRows = []): array
    {
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $seedRows;
        $clock = 0;

        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /** @return list<array<string, mixed>> */
            function (string $sql, ?array $params = null, $fetchmode = \PDO::FETCH_ASSOC) use (&$rows, &$clock): array {
                $params ??= [];

                if (str_contains($sql, 'INSERT INTO backups')) {
                    // [id, label, file_path, size_bytes, checksum_sha256, retention_days, retention_days]
                    // — is_s3 FALSE, created_at NOW()
                    $clock++;
                    $created = sprintf('2026-01-01 00:00:%02d', $clock);
                    $days = (int) ($params[5] ?? 0);
                    // Mirrors the production `IF(? > 0, DATE_ADD(NOW(), INTERVAL ? DAY), NULL)`
                    // bind: retention_days 0/absent = NULL = never expires (the
                    // drives in this file send 0, exactly as before the column
                    // was filled); a positive TTL stamps a FUTURE expiry, which
                    // the fake clock can never treat as already due.
                    $expires = $days > 0
                        ? date('Y-m-d H:i:s', strtotime($created) + $days * 86400)
                        : null;
                    $rows[] = [
                        'id'               => $params[0],
                        'label'            => $params[1],
                        'file_path'        => $params[2],
                        'size_bytes'       => $params[3],
                        'checksum_sha256'  => $params[4],
                        'is_s3'            => false,
                        'created_at'       => $created,
                        'expires_at'       => $expires,
                    ];

                    return [];
                }

                usort($rows, static fn(array $a, array $b): int => strcmp($b['created_at'], $a['created_at']));

                if (str_contains($sql, 'expires_at IS NOT NULL')) {
                    // cleanupOldBackups(): expiry pass — ONLY rows whose stamp is
                    // non-null AND in the past under the fake clock, oldest first,
                    // bounded by the same 1000 budget the real LIMIT carries.
                    $due = array_values(array_filter(
                        $rows,
                        static fn(array $r): bool => is_string($r['expires_at']) && $r['expires_at'] < self::FAKE_NOW
                    ));
                    usort($due, static fn(array $a, array $b): int => strcmp($a['created_at'], $b['created_at']));

                    return array_slice($due, 0, 1000);
                }

                if (str_contains($sql, 'LIMIT 1000 OFFSET')) {
                    // cleanupOldBackups(): everything beyond the retention offset.
                    return array_slice($rows, (int) $params[0]);
                }

                if (str_contains($sql, 'DELETE FROM backups')) {
                    // deleteBackup(): the row leaves the ledger only after the
                    // file/S3 leg succeeded (platform-015), and then it REALLY
                    // leaves — the generic branch silently "kept" it before.
                    $rows = array_values(array_filter(
                        $rows,
                        static fn(array $r): bool => $r['id'] !== $params[0]
                    ));

                    return [];
                }

                if (str_contains($sql, 'FROM backups WHERE id = ?')) {
                    // deleteBackup(): the id-scoped row lookup, not the whole ledger.
                    return array_values(array_filter(
                        $rows,
                        static fn(array $r): bool => $r['id'] === $params[0]
                    ));
                }

                if (str_contains($sql, 'FROM backups')) {
                    // listBackups(): the full row set, newest first.
                    return $rows;
                }

                // throw, not self::fail(): an assertion that can never execute is
                // exactly the shape the S180 escape prober hunts. The store
                // signals the anomaly and the test dies with a clear message
                // either way.
                throw new \RuntimeException('Unexpected SQL reached the simulated backups store: ' . $sql);
            }
        );

        return [$db, &$rows];
    }

    /**
     * THE acceptance test. A `label` supplied in the request body must reach
     * the PERSISTED backup — asserted by reading the row back through the
     * real `listBackups()` reader, and independently against the archive file
     * name the manager derived from the same label on disk.
     *
     * Env-gated on a reachable MySQL: since the exit-code strictness fix
     * (ce295f9d), the REAL `BackupManager::createBackup()` this drive rides
     * refuses a failing `mysqldump` instead of shrugging it off, so the
     * scratch `database.php` must point at a server the client can actually
     * connect to. The `test-server` CI job runs `tests/Unit/Server/` with no
     * MySQL service at all — the shared guard skips there (the house idiom,
     * see {@see RequiresRealDatabase}) and the full drive runs in the main
     * `test` job and the S180 probe job, both of which ship a live MySQL.
     * The other two tests in this file mock the DB with `never()` arms and
     * need no gate.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_supplied_label_reaches_the_persisted_backup_row(): void
    {
        // Guard FIRST: the skip must happen before any define/scratch work,
        // and a reachable-but-unusable DB must redden, never be caught here.
        $this->requireHealthyDatabase(
            'skipping the real mysqldump write path — createBackup() now fails loudly on an '
            . 'unreachable DB (ce295f9d). Runs in CI.'
        );

        $backupDir = $this->tmpdir('phlix_s271_backups_');
        // Retention far above anything this test creates: cleanup must never
        // delete a row mid-assertion.
        $this->scratchConfigDir($backupDir, [
            'enabled' => true,
            'local_path' => $backupDir,
            'retention_count' => 100000,
            'auto_backup_interval_days' => 0,
        ]);

        [$db, $rows] = $this->statefulBackupsConnection();
        $manager = new BackupManager($db);
        $controller = new BackupController($manager);

        $request = new Request();
        $request->method = 'POST';
        $request->body = ['label' => 'nightly-pre-fix'];

        $response = $controller->create($request, []);

        self::assertSame(200, $response->statusCode, 'the create drive itself must succeed — a red here means the handler threw, not that the label was dropped');
        /** @var array<string, mixed> $envelope */
        $envelope = json_decode($response->body, true);
        self::assertTrue($envelope['success'], 'create() answered with an error: ' . ($envelope['message'] ?? '?'));

        // --- persisted-backup assertion (NOT the request object) ---
        $persisted = $manager->listBackups();
        self::assertCount(1, $persisted, 'exactly the one backup this drive created');
        self::assertSame(
            'nightly-pre-fix',
            $persisted[0]['label'],
            'the supplied label must be the persisted row label — this is the value the old `$request->jsonBody` read could never carry (it persisted \'\')',
        );

        // --- non-vacuity controls beside the assertion ---
        // (1) Independent channel: the archive name on disk is derived from the
        //     same label. A constant-echo assertion would not prove this.
        $archiveName = basename($persisted[0]['file_path']);
        self::assertSame(
            0,
            strpos($archiveName, 'nightly-pre-fix_backup_'),
            'the label prefixes the persisted archive name',
        );
        self::assertStringEndsWith('.tar.gz', $archiveName);
        self::assertFileExists($persisted[0]['file_path']);
        // (2) The envelope's backup id IS the persisted row — the response is
        //     bound to the write, not an unrelated success.
        $data = is_array($envelope['data'] ?? null) ? $envelope['data'] : [];
        self::assertSame($persisted[0]['id'], $data['backup_id'] ?? null);
        // (3) The row carries real manager-written data, not store defaults.
        self::assertSame(64, strlen($persisted[0]['checksum_sha256']), 'checksum is a sha256 hex from the real archive');
        self::assertGreaterThan(0, $persisted[0]['size_bytes']);

        // --- control drive: no label in the body ⇒ persisted label is '' ---
        // This is what stops the assertion above from being a tautology: the
        // store demonstrably tracks the input, it does not echo a constant.
        $control = new Request();
        $control->method = 'POST';
        $controller->create($control, []);
        $afterControl = $manager->listBackups();
        self::assertCount(2, $afterControl);
        self::assertSame('', $afterControl[0]['label'], 'an omitted label persists as empty — distinct from the supplied one');
        self::assertNotSame($afterControl[0]['label'], $persisted[0]['label'], 'the two drives differ ⇒ the asserted label came from the request body');

        // (4) A non-string label is refused 400 and creates NO backup — this
        // branch is only reachable when the body is actually read (the old
        // dead property read saw nothing but null).
        $garbage = new Request();
        $garbage->method = 'POST';
        $garbage->body = ['label' => ['not', 'a', 'string']];
        $refusal = $controller->create($garbage, []);
        self::assertSame(400, $refusal->statusCode, 'the type guard fired ⇒ the body demonstrably reached the handler');
        self::assertCount(2, $manager->listBackups(), 'the refused request must not have persisted a backup');
    }

    /**
     * The sibling dead read: `updateSchedule()` used the same non-existent
     * property, so neither schedule parameter ever reached the config file it
     * rewrites. Persistence here is the REWRITTEN FILE on disk — read back
     * with a fresh `include`, so the assertion is on durable state.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[AssertedContract(count: 8)]
    public function test_schedule_request_body_reaches_the_persisted_config_file(): void
    {
        $backupDir = $this->tmpdir('phlix_s271_backups_');
        $configDir = $this->scratchConfigDir($backupDir, [
            'enabled' => true,
            'local_path' => $backupDir,
            'retention_count' => 5,
            'auto_backup_interval_days' => 7,
        ]);
        $configPath = $configDir . '/backup.php';

        // The handler persists to the FILE; it must not touch the DB at all.
        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method('query');
        $controller = new BackupController(new BackupManager($db));

        $request = new Request();
        $request->method = 'PUT';
        $request->body = ['auto_backup_interval_days' => 9, 'retention_count' => 4];

        $response = $controller->updateSchedule($request, []);
        self::assertSame(200, $response->statusCode);

        /** @var array<string, mixed> $written */
        $written = include $configPath;

        // --- persisted assertions: values the seeded file did NOT carry ---
        // (The old jsonBody read left the seeded 7/5 untouched, so the
        // expected 9/4 cannot be a tautology.)
        self::assertSame(9, $written['auto_backup_interval_days'], 'the body value must land in the persisted config file');
        self::assertSame(4, $written['retention_count'], 'the body value must land in the persisted config file');

        // --- non-vacuity control: the write was a merge, not a clobber ---
        self::assertTrue($written['enabled'], 'keys the body did not send survive the rewrite');
        self::assertSame($backupDir, $written['local_path'], 'keys the body did not send survive the rewrite');

        // --- control through the SAME handler: an out-of-range body value is
        // refused (400). Only a handler that actually read the body can take
        // this branch — the old dead read returned 200 and wrote nothing. ---
        $invalid = new Request();
        $invalid->method = 'PUT';
        $invalid->body = ['auto_backup_interval_days' => -1];
        $refusal = $controller->updateSchedule($invalid, []);
        self::assertSame(400, $refusal->statusCode, 'validation fired ⇒ the body demonstrably reached the handler');
        /** @var array<string, mixed> $stillWritten */
        $stillWritten = include $configPath;
        self::assertSame(9, $stillWritten['auto_backup_interval_days'], 'the refused request must not alter the persisted file');
    }

    /**
     * The numeric-parse guards added when the body values became real: a
     * non-numeric interval or retention is refused 400 and the persisted
     * config file keeps the seeded values untouched. The OLD dead property
     * read could not take these branches at all — it only ever saw null —
     * so each refusal doubles as a live-read control.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_non_numeric_schedule_values_are_refused_and_nothing_is_persisted(): void
    {
        $backupDir = $this->tmpdir('phlix_s271_backups_');
        $configDir = $this->scratchConfigDir($backupDir, [
            'enabled' => true,
            'local_path' => $backupDir,
            'retention_count' => 5,
            'auto_backup_interval_days' => 7,
        ]);
        $configPath = $configDir . '/backup.php';

        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method('query');
        $controller = new BackupController(new BackupManager($db));

        // Non-numeric interval → 400, file untouched.
        $badInterval = new Request();
        $badInterval->method = 'PUT';
        $badInterval->body = ['auto_backup_interval_days' => 'seven'];
        $refusal = $controller->updateSchedule($badInterval, []);
        self::assertSame(400, $refusal->statusCode, 'a non-numeric interval must be refused, not cast');

        // Non-numeric retention → 400, file still untouched.
        $badRetention = new Request();
        $badRetention->method = 'PUT';
        $badRetention->body = ['retention_count' => true];
        $refusal2 = $controller->updateSchedule($badRetention, []);
        self::assertSame(400, $refusal2->statusCode, 'a boolean retention must be refused, not cast');

        /** @var array<string, mixed> $written */
        $written = include $configPath;
        self::assertSame(7, $written['auto_backup_interval_days'], 'a refused request must not alter the persisted file');
        self::assertSame(5, $written['retention_count'], 'a refused request must not alter the persisted file');

        // Succeeding control on the SAME handler: a well-formed numeric body
        // persists — so the two 400s above are the guard refusing, not the
        // handler being broken overall.
        $good = new Request();
        $good->method = 'PUT';
        $good->body = ['auto_backup_interval_days' => '12', 'retention_count' => '6'];
        self::assertSame(200, $controller->updateSchedule($good, [])->statusCode, 'numeric STRINGS are accepted (JSON clients legitimately send them)');
        /** @var array<string, mixed> $afterGood */
        $afterGood = include $configPath;
        self::assertSame(12, $afterGood['auto_backup_interval_days'], 'the accepted numeric-string landed in the persisted file');
        self::assertSame(6, $afterGood['retention_count'], 'the accepted numeric-string landed in the persisted file');
    }

    /**
     * r1-pin (S-server-platform-01): the containment-mismatch arm of create().
     * A label the manager WOULD have to rewrite (e.g. 'a/b/c' — basename
     * containment turns it into 'c') is refused at the wire with the 400
     * `Invalid label` envelope, never silently renamed behind the caller's
     * back, and never via the catch-all 500. Deleting the pre-check arm would
     * let these drives reach `createBackup()` — the never-query mock then
     * reddens the test, and the observable answer would differ (500 with the
     * generic message, or a success with a rewritten label), so the pin has
     * teeth without touching src.
     */
    public function test_containment_differing_labels_are_refused_with_the_400_envelope(): void
    {
        // No query may ever be attempted: refusal happens before the manager runs.
        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method('query');
        $controller = new BackupController(new BackupManager($db));

        foreach (['a/b/c', '..', 'evil/*.tar.gz'] as $label) {
            $request = new Request();
            $request->method = 'POST';
            $request->body = ['label' => $label];

            $response = $controller->create($request, []);

            self::assertSame(
                400,
                $response->statusCode,
                "label '{$label}' must be refused at the wire, not contained silently"
            );
            /** @var array<string, mixed> $envelope */
            $envelope = json_decode($response->body, true);
            self::assertFalse($envelope['success']);
            self::assertSame(
                'Invalid label',
                $envelope['error'],
                'same envelope grammar as the type arm — no new wire codes'
            );
            self::assertSame(
                'Backup label may only contain letters, digits, spaces, dots, dashes and underscores, '
                    . 'and must carry at least one letter or number.',
                $envelope['message'],
                'the containment-mismatch wording is the observable contract; the catch-all 500 message would differ',
            );
        }
    }

    /**
     * r1 pin (S-server-platform-02): the expiry pass reaps FILE and ROW of an
     * expired row together, and ONLY rows whose stamped expiry has passed.
     *
     * The r1 CI red (run 46961930518 failure #32) was the simulated store
     * lying about `WHERE expires_at IS NOT NULL AND expires_at < NOW()`: the
     * generic `FROM backups` branch captured the SELECT and returned every
     * row, so the fresh createBackup row was "expired" and its archive got
     * unlinked mid-test. The fixed fake is asserted honest on all three arms
     * at once, through the REAL cleanupOldBackups()/deleteBackup() code —
     * the null-expiry and future-expiry survivors are the control that stops
     * the assertion being "everything vanished":
     *  - a past-stamped row: archive gone AND row out of the ledger;
     *  - a NULL-stamped row (retention_days unset — production default): kept;
     *  - a future-stamped row: kept.
     * The canned sibling pin in BackupManagerTest::testCleanupOldBackupsPrunesExpiredRows
     * covers the prune ORDER; this stateful drive covers the ledger TRUTH.
     * No real mysqldump runs here, so no DB gate is needed (unlike the label
     * drive above).
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_expiry_pass_reaps_the_expired_rows_file_and_row_and_only_that_one(): void
    {
        $backupDir = $this->tmpdir('phlix_s271_backups_');
        // retention_count far above the seed size: the retention leg must stay
        // inert — any deletion here can only come from the expiry pass.
        $this->scratchConfigDir($backupDir, [
            'enabled' => true,
            'local_path' => $backupDir,
            'retention_count' => 100000,
            'auto_backup_interval_days' => 0,
        ]);

        $expiredFile = $backupDir . '/expired_backup.tar.gz';
        $nullFile = $backupDir . '/never_expiring_backup.tar.gz';
        $futureFile = $backupDir . '/not_yet_expired_backup.tar.gz';
        foreach ([$expiredFile, $nullFile, $futureFile] as $archive) {
            file_put_contents($archive, 'x');
        }

        [$db] = $this->statefulBackupsConnection([
            $this->seedBackupRow('exp-1', $expiredFile, '2025-12-20 00:00:01', '2025-12-31 00:00:00'),
            $this->seedBackupRow('nul-1', $nullFile, '2025-12-20 00:00:02', null),
            $this->seedBackupRow('fut-1', $futureFile, '2025-12-20 00:00:03', '2026-06-01 00:00:00'),
        ]);
        $manager = new BackupManager($db);

        $manager->cleanupOldBackups();

        self::assertFileDoesNotExist($expiredFile, 'the expiry pass must reap the archive, not just the row');
        self::assertFileExists($nullFile, 'a NULL expires_at row never expires (retention_days unset semantics)');
        self::assertFileExists($futureFile, 'a not-yet-due stamp must not be reaped early');

        $survivors = array_column($manager->listBackups(), 'id');
        self::assertSame(
            ['fut-1', 'nul-1'],
            $survivors,
            'the expired row must be OUT of the ledger too — and the only one; listBackups orders newest first',
        );
    }

    /**
     * A complete `backups` row for the simulated store (every column the
     * real readers touch, per migrations/021_backups.sql).
     *
     * @return array<string, mixed>
     */
    private function seedBackupRow(string $id, string $filePath, string $createdAt, ?string $expiresAt): array
    {
        return [
            'id' => $id,
            'label' => 'seed-' . $id,
            'file_path' => $filePath,
            'size_bytes' => 1,
            'checksum_sha256' => str_repeat('0', 64),
            'is_s3' => false,
            'created_at' => $createdAt,
            'expires_at' => $expiresAt,
        ];
    }
}
