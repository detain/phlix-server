<?php

/**
 * Phlix media server component: Database.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Common\Database;

use Phlix\Shared\Database\MysqlError;
use Phlix\Shared\Database\UpsertSyntax;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;
use Workerman\MySQL\Connection;

/**
 * Applies the project's `migrations/*.sql` files against a MySQL connection.
 *
 * This is a faithful extraction of the apply-all loop that previously lived
 * inline in `scripts/run-migrations.php`. The behaviour is deliberately
 * byte-faithful so that `scripts/run-migrations.php` (still called by
 * `docker/docker-entrypoint.sh` and `scripts/install.sh`) and the new
 * `bin/phlix migrate` command produce identical results:
 *
 *   - All `*.sql` files in the migrations directory are discovered with
 *     `glob()` and `sort()`ed (lexicographic order, same as the script).
 *   - An applied-migrations ledger (`schema_migrations`, SV-4.9) is consulted
 *     and recorded: a file whose name is recorded AND whose checksum still
 *     matches is SKIPPED (not re-executed); an un-recorded file is applied and
 *     then recorded. A recorded file whose checksum has DIVERGED (the `.sql`
 *     was edited since it was applied) is re-applied — matching the project's
 *     "re-run safe" contract — with a WARNING, and its recorded checksum is
 *     refreshed. The historical apply-every-file behaviour therefore only
 *     survives as the ledger's transition/fallback path (see {@see run()}).
 *   - Each file is split into individual statements (comments stripped) and
 *     every statement is run via {@see Connection::query()}.
 *   - Statement-level exceptions carrying one of the known "already applied"
 *     MySQL error numbers (duplicate column / duplicate index name / table
 *     already exists / can't-drop — see {@see IDEMPOTENT_ERROR_CODES}) are
 *     downgraded to notes rather than treated as failures (MySQL 8 has no
 *     `IF NOT EXISTS` on `ADD COLUMN` / `ADD INDEX`, so replays legitimately
 *     raise these).
 *   - Any other statement-level exception is recorded as an error; like the
 *     script, recording an error does not abort the run — remaining
 *     statements/files still execute. See "Failure semantics" below: that is a
 *     DECISION, and the visibility of such an error is carried by
 *     {@see exitCodeFor()}, not by aborting the run.
 *
 * No I/O happens at construction: the connection is obtained lazily, only when
 * {@see run()} is invoked, via the supplied connection provider. This lets
 * `bin/phlix list` (and command construction in general) work in an
 * environment with no database.
 *
 * ## Failure semantics (S159 — DECIDED, not incidental)
 *
 * Three outcomes exist and must never be collapsed into one another:
 *
 *   (a) **"Already applied" replay** — one of the MySQL error numbers in
 *       {@see IDEMPOTENT_ERROR_CODES} (duplicate column, duplicate index name,
 *       table exists, can't-drop), raised by re-running a migration that was
 *       already applied. MySQL 8 has no `IF NOT EXISTS` on `ADD COLUMN` /
 *       `ADD INDEX`, so a legitimate replay raises these on nearly every file.
 *       Recorded as a NOTE, counted in `skipped_count`, **is not a failure**,
 *       and the file is still recorded in the ledger. Treating this class as a
 *       failure would redden every replay and the change would be reverted.
 *       ⚠ The set is a CLOSED LIST, not "everything a replay can raise": a
 *       seed `INSERT` replay (1062), `ADD PRIMARY KEY` (1068) and a duplicate
 *       FOREIGN KEY / CHECK constraint NAME (1826 / 3822) are class (b)
 *       ON PURPOSE — see the constant for why — so a migration author must
 *       write `INSERT IGNORE` / guard the `ADD PRIMARY KEY` / guard the
 *       `ADD CONSTRAINT` rather than rely on the squelch.
 *   (b) **Genuine statement error** — anything else, decided on the driver's
 *       error number and NOT on a substring of the exception message (which
 *       contains the migration's own SQL — see {@see isAlreadyAppliedNote()}).
 *       Recorded in `errors`, and {@see exitCodeFor()} maps a non-empty
 *       `errors` to exit code 1 so the failure is visible to a shell, to
 *       `set -e`, and to CI.
 *   (c) **A file that failed is left UNRECORDED** in the ledger, so it is
 *       re-attempted on the next run. This is the project's "re-run safe"
 *       contract and is the reason (d) below is safe.
 *
 * **The run is CONTINUE-AND-REPORT, not stop-on-first-error.** This was
 * re-affirmed rather than changed, because:
 *
 *   - migration files are independent units; a failure in `085` does not make
 *     `086` unsafe to apply, and stopping would leave every later file both
 *     un-applied AND un-recorded — turning one bad file into a permanently
 *     stalled schema on every subsequent boot;
 *   - the (c) contract already guarantees a failed file is retried, so
 *     continuing costs nothing in correctness;
 *   - the defect S159 fixes is *visibility*, not execution order. Making the
 *     exit code honest is the minimal change that makes the failure impossible
 *     to miss on every path that has a caller able to check it.
 *
 * Consumers of the exit code:
 *
 *   - `bin/phlix migrate` ({@see \Phlix\Console\Commands\MigrateCommand}) — 0/1.
 *   - `scripts/run-migrations.php` — 0/1 (S159; it previously always exited 0).
 *   - `scripts/install.sh` — runs under `set -euo pipefail` with no `|| true`,
 *     so a failed migration now ABORTS the install/update. Deliberate: that is
 *     an attended, operator-driven path.
 *   - `docker/docker-entrypoint.sh` — deliberately still boots the container on
 *     a migration failure (a crash-looping media server is a worse outcome than
 *     a degraded one), but prints a loud `PHLIX-MIGRATION-FAILURE` banner and
 *     honours `PHLIX_MIGRATIONS_STRICT=1` to abort instead. See that file.
 *
 * ## The `@phlix-require-mysql` dialect gate (M-SERVER-06)
 *
 * README advertises "MySQL: 8.0.13 or higher … or MariaDB 10.6+", and the
 * chain contains a
 * handful of MySQL-only index statements — functional key parts
 * (`CREATE INDEX ... ((CAST(...)))`, MySQL 8.0.13+) and one multi-valued
 * `CAST(... AS ARRAY)` index (MySQL 8.0.17+). MariaDB rejects them with a 1064
 * PARSE error (measured on 10.6.28), which is NOT one of the squelchable
 * idempotent codes above: a fresh MariaDB install left those files
 * permanently un-recorded and the runner exited 1 on every boot — the support
 * claim was simply false. Measured live before this gate existed: 4 errors
 * (three in `011_music_library.sql`, one in `050_media_items_sort_indexes.sql`).
 * The directive census is pinned by measurement — the real-chain scan in
 * `tests/Unit/Common/Database/MigrationRunnerTest.php` asserts exactly 011 (×3)
 * + 050 (×1); migrations 121/123 once carried two more, attached to a SET
 * fragment rather than a complete statement, and those were removed (M28).
 *
 * The fix must not edit the shipped statements: rewriting them in place flips
 * the file's ledger checksum, which re-applies the whole file on every already
 * installed MySQL machine — and 050 re-applying would RE-CREATE the
 * multi-valued index that 051 deliberately purged (the InnoDB-purge defect
 * 051 exists to squash). So the gate is metadata the statements themselves
 * never see: a full-line comment
 *
 *     `-- @phlix-require-mysql <minimum.version> [human reason]`
 *
 * placed immediately above the statement it guards. Full-line comments are
 * invisible to {@see checksum()} (they are dropped before hashing), so the
 * directives land checksum-neutral: installed machines skip the files exactly
 * as before and re-apply nothing. At run time the scanner attaches each
 * directive to the next flushed statement; before executing a guarded
 * statement the runner probes `SELECT VERSION()` ONCE per run and skips the
 * statement — with an explicit operator-visible note naming what was lost —
 * when the server is MariaDB-branded (no functional-index syntax at all; the
 * indexes are performance-only and correctness does not depend on them) or is
 * genuine MySQL below the stated minimum. A version string that cannot be
 * classified, or a failed probe, RUNS the statement with a warning: the gate
 * must never silently skip work on a server it cannot identify. A
 * directive may only guard a COMPLETE statement: the scanner rejects
 * (RuntimeException, every server) a directive attached to a dynamic-DDL
 * fragment — SET/PREPARE/EXECUTE/DEALLOCATE — because a half-skipped guard
 * idiom leaves `PREPARE … FROM @preparedStatement` reading NULL (M28).
 */
final class MigrationRunner
{
    /**
     * Name of the applied-migrations ledger table (SV-4.9). Kept in sync with
     * `migrations/076_schema_migrations.sql`. The runner bootstrap-creates it
     * (idempotently) before the first read so the ledger is available even on a
     * fresh database where `076` has not yet been reached in sort order.
     */
    private const LEDGER_TABLE = 'schema_migrations';

    /**
     * Process exit code for a run in which every statement applied, or failed
     * only with an idempotent "already applied" error (class (a) in the class
     * docblock). Matches `Symfony\Component\Console\Command\Command::SUCCESS`.
     */
    public const EXIT_SUCCESS = 0;

    /**
     * Process exit code for a run that recorded at least one genuine,
     * non-idempotent statement error (class (b)). Matches
     * `Symfony\Component\Console\Command\Command::FAILURE`.
     */
    public const EXIT_FAILURE = 1;

    /**
     * S-platform-15 (finding phlix-server-platform-024) — MySQL advisory lock
     * serialising concurrent migration runs.
     *
     * Both operator paths (`scripts/run-migrations.php`, invoked by
     * install.sh / docker-entrypoint / CI steps, and `bin/phlix migrate`)
     * funnel through this runner, so the lock lives HERE and every caller
     * inherits it. Without it, two overlapping runs — e.g. an operator typing
     * `bin/phlix migrate` while a container's entrypoint is mid-apply — read
     * the ledger before the other has recorded anything, then both replay the
     * same DDL: the second replay of a non-idempotent statement raises genuine
     * class-(b) errors, and racing `ALTER`s on one schema can fail half-way in
     * ways neither run alone would.
     *
     * Posture mirrors `scripts/backfill-trickplay.php`'s tryLock (fail-fast,
     * never wait) and the hub's S-hub-once-26 GET_LOCK discipline
     * (phlix-hub 398df7b2); the timeout of {@see LOCK_TIMEOUT_SECONDS} means a
     * second concurrent run REFUSES immediately instead of queueing.
     *
     * Session-scoping law: `GET_LOCK()` is per MySQL SESSION. Every real
     * applier path here is a non-coroutine context (CLI script / console
     * command), and in that context `PooledMySQLConnection` reuses ONE
     * dedicated backend session for the whole process — so acquire, apply and
     * release all run on the session that holds the lock.
     *
     * Database-scoping law (2026-12-09 CI-greening): the advisory name is
     * qualified with DATABASE() — CONCAT('phlix_migrations:', DATABASE()) — so
     * the lock serialises every runner on ONE database against each other and
     * nothing else, exactly as the paragraph above has always promised. The
     * bare-name era over-serialised ACROSS databases: under the paraunit-8
     * Integration lattice each worker migrates its own salted scratch schema,
     * yet every worker's GET_LOCK('phlix_migrations') named the SAME
     * instance-wide key, so concurrent scratch runs refused each other
     * (25 refusal entries at a984fdcb/4ccbd986). Production is single-database
     * and behaves identically; the refusal message text is unchanged.
     */
    public const LOCK_NAME = 'phlix_migrations';

    /**
     * `GET_LOCK()` timeout in seconds. 0 = do not wait at all: a held lock is
     * a refusal, not a queue (the tryLock posture this finding prescribes; the
     * hub's twin waits — see the {@see LOCK_NAME} docblock for the precedent
     * and the deliberate divergence).
     */
    public const LOCK_TIMEOUT_SECONDS = 0;

    /**
     * The named refusal. Exact text is an operator contract: it surfaces as a
     * `Warning:` line on both caller paths and is what a confused operator
     * greps for. Contains the lowercase phrase `another migration is running`
     * verbatim.
     */
    public const LOCK_REFUSAL_MESSAGE = 'Migration run refused: another migration is running '
        . '(advisory lock phlix_migrations held by another session); no statements were applied.';

    /**
     * MySQL error numbers that a LEGITIMATE REPLAY of an already-applied
     * migration raises — class (a) in the class docblock. Matched on the
     * driver's errno, never on the rendered message (see
     * {@see isAlreadyAppliedNote()} for why the message cannot be trusted).
     *
     *   - `1050` ER_TABLE_EXISTS_ERROR      — `CREATE TABLE` without `IF NOT EXISTS`
     *   - `1060` ER_DUP_FIELDNAME           — `ALTER TABLE … ADD COLUMN`
     *   - `1061` ER_DUP_KEYNAME             — `ALTER TABLE … ADD KEY` / `CREATE INDEX`
     *   - `1091` ER_CANT_DROP_FIELD_OR_KEY  — `DROP COLUMN` / `DROP INDEX` already gone
     *
     * MySQL 8 accepts `IF NOT EXISTS` on none of those clauses (only MariaDB
     * does), which is why a replay legitimately raises them.
     *
     * Every member is scoped so the collision can only be with the object the
     * failing statement was trying to create: `1050` names a table in THIS
     * schema and is raised by the `CREATE TABLE` for that very table; `1060`
     * and `1061` name a column / an index, and column and index names are
     * TABLE-local, so the object that already exists belongs to the table the
     * `ALTER` addresses. That scoping is what makes "the statement added
     * nothing, because it had already been added" a safe reading.
     *
     * ## Deliberately NOT idempotent — a migration author must handle these
     *
     *   - `1062` ER_DUP_ENTRY ("Duplicate entry 'x' for key '…'"). This is what
     *     `ALTER TABLE … ADD UNIQUE` raises when the EXISTING DATA violates the
     *     new constraint — the single most valuable failure a migration can
     *     report. Squelching it to make un-guarded seed `INSERT`s replayable
     *     would hide real data corruption. Write `INSERT IGNORE` /
     *     `INSERT … ON DUPLICATE KEY UPDATE` instead.
     *   - `1068` ER_MULTIPLE_PRI_KEY ("Multiple primary key defined"). MySQL
     *     names no object here, so "the same PK is already there" (a replay)
     *     and "a DIFFERENT primary key already exists" (a genuine conflict
     *     whose intended PK was never created) are indistinguishable. Guard
     *     the `ADD PRIMARY KEY` in the migration instead.
     *   - `1826` ER_FK_DUP_NAME and `3822` ER_CHECK_CONSTRAINT_DUP_NAME.
     *     ⚠ **CONSIDERED AND REJECTED — do not re-add them.** Round 1 of the
     *     S159 review asked for them on the grounds that they are named-object
     *     collisions "of the same shape as 1050/1061". They are not. In MySQL 8
     *     a FOREIGN KEY name and a CHECK-constraint name are unique **per
     *     SCHEMA**, not per table (`information_schema.TABLE_CONSTRAINTS` /
     *     `CHECK_CONSTRAINTS` are keyed on `CONSTRAINT_SCHEMA` +
     *     `CONSTRAINT_NAME`), so the colliding object can belong to a COMPLETELY
     *     DIFFERENT table — and the statement that raised the error can be a
     *     `CREATE TABLE` that therefore created NOTHING AT ALL. Measured against
     *     MySQL 8.0.46: four migration files, two of which are
     *     `CREATE TABLE IF NOT EXISTS … CONSTRAINT <name-used-by-another-table>`,
     *     ran to `exit 0` with their tables absent and their filenames RECORDED
     *     in `schema_migrations`, so they were never retried — classes (b) and
     *     (c) defeated at once, and strictly worse than the pre-S159 behaviour
     *     (master has no such substring and `CREATE TABLE IF NOT EXISTS` does
     *     not contain "already exists", so master fails loudly here).
     *     The narrower alternative — squelch them only on
     *     `ALTER TABLE … ADD CONSTRAINT` — was also rejected: an `ALTER` whose
     *     constraint name collides with one on a DIFFERENT table raises 1826
     *     too, adds nothing, and would still be swallowed. Classifying this
     *     correctly needs a lookup proving the constraint exists on THIS table
     *     with the expected definition, which this runner deliberately does not
     *     do. The cost of leaving them out is known and accepted: a genuinely
     *     replayed `ALTER TABLE … ADD CONSTRAINT` exits 1. No file in
     *     `migrations/` does that today — re-confirmed 2026-12-01 on the full
     *     130-file set (ledger-wiped replay against a migrated schema: exit 0,
     *     zero warnings; the earlier 100-file-era measurement likewise exited
     *     0), and the set has since grown to 144 files (re-counted 2026-12-11
     *     via `ls migrations/*.sql | wc -l`; the only numbered-above-130 file
     *     that emits `ADD CONSTRAINT` at all — 134 — carries it behind an
     *     INFORMATION_SCHEMA guard, so the census carries forward from the
     *     130-file measurement) — and a
     *     migration author must guard the `ADD CONSTRAINT` — check
     *     `information_schema`, or `DROP … IF EXISTS` first.
     *
     * Other replay shapes outside this set — `1051` unknown table on a bare
     * `DROP TABLE`, `1304`/`1359` duplicate routine/trigger — are likewise
     * class (b). No file in `migrations/` uses them today; a future one should
     * use the `IF EXISTS` / `IF NOT EXISTS` form those statements DO accept.
     *
     * @var list<int>
     */
    private const IDEMPOTENT_ERROR_CODES = [1050, 1060, 1061, 1091];

    /** @var callable(): Connection */
    private $connectionProvider;

    private string $migrationsDir;

    private ?LoggerInterface $logger;

    /**
     * Dialect gate probe cache (M-SERVER-06): `SELECT VERSION()` is issued at
     * most once per {@see run()}, and only when a file actually carries a
     * guarded statement. Reset at the top of every run.
     */
    private bool $dialectProbeAttempted = false;

    private ?string $dialectServerVersion = null;

    /**
     * @param callable(): Connection $connectionProvider Lazily resolves the
     *        MySQL connection. NOT invoked at construction — only inside
     *        {@see run()} — so no socket is opened until a migration runs.
     * @param string $migrationsDir Absolute path to the directory containing
     *        the `*.sql` migration files.
     * @param LoggerInterface|null $logger Optional logger; applied migrations
     *        and notes are logged at info level, errors at error level.
     */
    public function __construct(
        callable $connectionProvider,
        string $migrationsDir,
        ?LoggerInterface $logger = null
    ) {
        $this->connectionProvider = $connectionProvider;
        $this->migrationsDir = $migrationsDir;
        $this->logger = $logger;
    }

    /**
     * Apply every migration file once, in sorted order.
     *
     * Resolves the connection lazily via the provider, then applies each
     * statement of each `*.sql` file. The return value lets a caller render a
     * human summary and decide on an exit code:
     *
     *   - `applied`: basenames of every migration file whose statements were
     *     EXECUTED this run (one entry per file, in execution order). A file
     *     skipped because the ledger already records it with a matching
     *     checksum is NOT listed here — see `skipped_count`/`notes`.
     *   - `notes`:   idempotent errors that were downgraded (e.g. "duplicate
     *     column" on a replay), each as `['message' => …, 'statement' => …]`:
     *     the human-readable message PLUS the statement that produced it, so a
     *     display caller can classify the note with the exact-prefix strip
     *     instead of the forgeable last-`SQLSTATE[` guess (S-platform-018,
     *     finding phlix-server-platform-028). Render with
     *     {@see noteMessage()}, decide collapse with
     *     {@see shouldCollapseNote()}. A file that the ledger already records
     *     with a matching checksum is skipped SILENTLY (no per-file note —
     *     only `skipped_count` is bumped) so the steady-state deploy log stays
     *     quiet; see `skipped_count`.
     *   - `errors`:  human-readable messages for genuine, non-idempotent
     *     statement failures. A non-empty list signals a failure to the
     *     caller, but — exactly like the original script — does NOT abort the
     *     run: every remaining statement and file is still attempted.
     *   - `skipped_count`: how many statements/files were skipped as "already
     *     applied" — both the idempotent-error class (duplicate column /
     *     duplicate key / table-or-index already exists — see
     *     {@see isAlreadyAppliedNote()}) AND files skipped up front because the
     *     ledger already records them with a matching checksum. Callers can
     *     render a single "N skipped (already applied)" summary line instead of
     *     echoing each on every deploy, while still printing any note that
     *     falls outside that class in full.
     *
     * A failure to obtain the connection (provider throwing) or to read the
     * filesystem propagates as an uncaught exception, mirroring the script's
     * fatal-error path.
     *
     * S-platform-15: once work is found, the run serialises against any other
     * runner on the same database under the MySQL advisory lock
     * {@see LOCK_NAME}. A concurrent holder means an immediate refusal
     * (timeout {@see LOCK_TIMEOUT_SECONDS}): the result reports the single
     * {@see LOCK_REFUSAL_MESSAGE} error, ZERO statements run, the ledger is
     * untouched, and exitCodeFor() maps the run to EXIT_FAILURE on both
     * operator paths. The empty-directory no-work case never opens the lock.
     *
     * @return array{
     *     applied: list<string>,
     *     notes: list<array{message: string, statement: string|null}>,
     *     errors: list<string>,
     *     skipped_count: int
     * }
     */
    public function run(): array
    {
        $applied = [];
        $notes = [];
        $errors = [];
        $skippedCount = 0;

        $files = $this->discoverMigrationFiles();

        $connection = ($this->connectionProvider)();

        // Fresh dialect-gate probe state for this run (see properties).
        $this->dialectProbeAttempted = false;
        $this->dialectServerVersion = null;

        // No files → no ledger work and no queries at all (mirrors the empty /
        // absent migrations directory yielding no work). The connection is
        // still resolved above, exactly as the original script obtained `$db`
        // up front.
        if ($files === []) {
            return [
                'applied' => $applied,
                'notes' => $notes,
                'errors' => $errors,
                'skipped_count' => $skippedCount,
            ];
        }

        // S-platform-15 — serialize against any other runner on this database.
        // The filesystem discovery above needs no serialization; everything
        // DB-visible (ledger bootstrap, ledger read, apply, record) runs under
        // the advisory lock. A held (or unparseable, or erroring) lock means a
        // fail-fast refusal: zero statements run, the ledger is untouched, and
        // the named message surfaces through the normal errors[] channel so
        // both callers print it and exit non-zero via exitCodeFor(). Like the
        // hub precedent (S-hub-once-26), the empty-directory no-work case
        // above never opens the lock at all.
        $refusal = $this->acquireMigrationLock($connection);
        if ($refusal !== null) {
            $this->logger?->warning('Migration run refused (advisory lock)', ['reason' => $refusal]);

            return [
                'applied' => [],
                'notes' => [],
                'errors' => [$refusal],
                'skipped_count' => 0,
            ];
        }

        try {
            return $this->applyMigrations($connection, $files);
        } finally {
            $this->releaseMigrationLock($connection);
        }
    }

    /**
     * The DB-visible half of a run, executed under the migration advisory
     * lock (S-platform-15): ledger bootstrap, ledger read, per-file apply,
     * ledger recording. Split out of run() so the try/finally around it is
     * trivially auditable — everything that can touch the schema lives
     * between the lock acquire and its release.
     *
     * @param  list<string>  $files  discovered migration file paths (non-empty)
     *
     * @return array{
     *     applied: list<string>,
     *     notes: list<array{message: string, statement: string|null}>,
     *     errors: list<string>,
     *     skipped_count: int
     * }
     */
    private function applyMigrations(Connection $connection, array $files): array
    {
        $applied = [];
        $notes = [];
        $errors = [];
        $skippedCount = 0;

        // SV-4.9 — bootstrap the ledger table before the first read. This is
        // idempotent (`CREATE TABLE IF NOT EXISTS`) and mirrors
        // `migrations/076_schema_migrations.sql`; doing it here guarantees the
        // ledger exists even on a fresh DB where `076` has not yet been reached
        // in sort order.
        $this->ensureLedgerTable($connection);

        // Read the applied-migrations ledger (name => checksum).
        //
        // TRANSITION SAFETY: on a box that already has every migration applied
        // but an EMPTY ledger — the current live state, where `076` created the
        // table yet nothing ever populated it — this SELECT returns no rows, so
        // every file is treated as un-recorded and re-applied. That is safe
        // because each migration's own `IF NOT EXISTS` / the duplicate-error
        // squelch below tolerates the replay, and each file is then RECORDED.
        // On subsequent runs the ledger is populated and unchanged files are
        // skipped without executing. A failure to read the ledger degrades to
        // the same "empty ledger" path (apply-all), never a hard failure.
        $ledger = $this->loadLedger($connection);

        foreach ($files as $file) {
            $name = basename($file);
            $sql = (string) file_get_contents($file);
            $checksum = self::checksum($sql);

            if (isset($ledger[$name])) {
                if ($ledger[$name] === $checksum) {
                    // Recorded and unchanged — skip WITHOUT executing. Only the
                    // `skipped_count` summary is bumped; deliberately NO per-file
                    // note is pushed into `notes[]`. In steady state (every
                    // deploy after the first) the ledger records all ~79 files,
                    // so a per-file "already applied" note would be echoed IN
                    // FULL by both callers (they print any note that is not an
                    // `isAlreadyAppliedNote()` idempotent-class message) — the
                    // exact per-deploy noise the `skipped_count` collapse exists
                    // to prevent. The single "N skipped (already applied)"
                    // summary line the callers render from `skipped_count` is
                    // enough (SV-4.9 review finding 1).
                    $skippedCount++;
                    $this->logger?->info('Migration skipped (ledger)', ['file' => $name]);
                    continue;
                }

                // Recorded but the file content changed since it was applied
                // (a hotfix / rewrite-class edit). Matching the "re-run safe"
                // contract we do NOT hard-fail: log a warning and re-apply, then
                // refresh the recorded checksum after a clean apply below.
                $this->logger?->warning('Migration checksum diverged; re-applying', [
                    'file' => $name,
                    'recorded_checksum' => $ledger[$name],
                    'current_checksum' => $checksum,
                ]);
            }

            $applied[] = $name;
            $this->logger?->info('Running migration', ['file' => $name]);

            $fileHadGenuineError = false;

            $fileRequirements = [];

            $statements = self::splitStatements($sql, $fileRequirements);
            self::rejectDirectiveOnDynamicDdlFragment($name, $statements, $fileRequirements);

            foreach ($statements as $index => $statement) {
                $requirement = $fileRequirements[$index] ?? null;

                if ($requirement !== null && !$this->serverSatisfiesMysqlRequirement($connection, $requirement)) {
                    // MariaDB (or old MySQL) cannot PARSE the statement — the
                    // driver would raise a class-(b) 1064 and leave the file
                    // un-recorded forever. Skip it with a visible note instead
                    // (M-SERVER-06; see the class docblock).
                    $notes[] = [
                        'message' => self::dialectSkipNote(
                            $name,
                            $statement,
                            $requirement,
                            (string) $this->dialectServerVersion
                        ),
                        // S-platform-018: the note carries its statement so
                        // display-side classification never falls to the
                        // forgeable statement-less guess.
                        'statement' => $statement,
                    ];
                    $this->logger?->info('Migration statement skipped (dialect gate)', [
                        'file' => $name,
                        'min_version' => $requirement['min_version'],
                        'server_version' => $this->dialectServerVersion,
                    ]);

                    continue;
                }

                try {
                    $connection->query($statement);
                } catch (Throwable $e) {
                    // The STATEMENT is passed alongside the message so the
                    // classifier can strip the driver's `"SQL:<statement> "`
                    // prefix exactly instead of guessing at the last
                    // `SQLSTATE[` — a guess a migration's own text can forge
                    // (see errorSegment()).
                    if (self::isExpectedIdempotentError($e, $statement)) {
                        // S-platform-018 (finding phlix-server-platform-028):
                        // the STORED note keeps the statement alongside the
                        // message. The internal verdict below is already
                        // statement-aware; before this, the two DISPLAY
                        // callers re-classified the bare message with no
                        // statement — living on the forgeable last-`SQLSTATE[`
                        // fallback arm errorSegment() documents, so the same
                        // note could classify differently at print time than
                        // it did at counter time. The stored shape is
                        // ['message' => …, 'statement' => …].
                        $notes[] = ['message' => $e->getMessage(), 'statement' => $statement];
                        if (self::isAlreadyAppliedNote($e->getMessage(), $statement)) {
                            $skippedCount++;
                        }
                        $this->logger?->info('Migration note', [
                            'file' => $name,
                            'message' => $e->getMessage(),
                        ]);
                    } else {
                        $fileHadGenuineError = true;
                        $errors[] = $e->getMessage();
                        $this->logger?->error('Migration error', [
                            'file' => $name,
                            'message' => $e->getMessage(),
                        ]);
                    }
                }
            }

            // Record (or refresh) the ledger row only after a clean apply.
            // A file that raised a genuine (non-idempotent) error is left
            // UNRECORDED so it is re-attempted next run — honouring the
            // project's "a failed migration is not recorded / re-run safe"
            // contract. Idempotent "already applied" notes are NOT failures, so
            // a legitimately-replayed file is still recorded.
            if (!$fileHadGenuineError) {
                $this->recordMigration($connection, $name, $checksum);
            }
        }

        return [
            'applied' => $applied,
            'notes' => $notes,
            'errors' => $errors,
            'skipped_count' => $skippedCount,
        ];
    }

    /**
     * Acquire the migration advisory lock (S-platform-15).
     *
     * Fail-closed on every non-acquired shape, per the hub precedent
     * (S-hub-once-26): a held lock (verdict 0 / '0'), a NULL verdict (server
     * error), an unusable return shape, and a throwing check all refuse the
     * run with a descriptive message; only an acquired verdict of 1 (int or
     * string — the result depends on emulated prepares) admits it. The
     * timeout is {@see LOCK_TIMEOUT_SECONDS} (0 — never wait).
     *
     * @return ?string null when the lock is held by THIS session; otherwise
     *                 the refusal message to report through the run()
     *                 errors[] channel. (S-platform-18: the previous
     *                 prose-first tag — a bare `null` as the first token
     *                 followed by sentences — was parsed by Psalm as a
     *                 literal `null` return type overriding the native
     *                 `?string` signature: five InvalidReturn* errors on
     *                 master, blame 87dc2045 S-platform-15. Type-first form
     *                 keeps the same law readable and the gate green.)
     */
    private function acquireMigrationLock(Connection $connection): ?string
    {
        $sql = sprintf(
            "SELECT GET_LOCK(CONCAT('%s:', DATABASE()), %d) AS acquired",
            self::LOCK_NAME,
            self::LOCK_TIMEOUT_SECONDS
        );

        try {
            $result = $connection->query($sql);
        } catch (Throwable $e) {
            return self::LOCK_REFUSAL_MESSAGE . ' — the lock check itself failed: ' . $e->getMessage();
        }

        $row = is_array($result) ? reset($result) : false;
        if (!is_array($row) || !array_key_exists('acquired', $row)) {
            return self::LOCK_REFUSAL_MESSAGE . ' — the lock check returned an unusable verdict.';
        }

        $verdict = $row['acquired'];
        if ($verdict === 1 || $verdict === '1') {
            return null;
        }

        if ($verdict === null) {
            return self::LOCK_REFUSAL_MESSAGE . ' — the lock check raised a server error (NULL verdict).';
        }

        return self::LOCK_REFUSAL_MESSAGE;
    }

    /**
     * Best-effort release of the migration advisory lock (S-platform-15).
     *
     * A failed RELEASE_LOCK never masks the run's outcome: MySQL drops
     * session-scoped advisory locks at session teardown anyway (the hub
     * precedent's backstop), and this runs in run()'s finally — throwing
     * here would replace a genuine migration verdict with lock noise.
     */
    private function releaseMigrationLock(Connection $connection): void
    {
        try {
            $connection->query(sprintf("SELECT RELEASE_LOCK(CONCAT('%s:', DATABASE()))", self::LOCK_NAME));
        } catch (Throwable) {
            // Swallowed by design: session teardown is the backstop.
        }
    }

    /**
     * The single source of truth for "did this migration run FAIL?", expressed
     * as a process exit code (S159).
     *
     * Every caller that owns a process exit status — `bin/phlix migrate` and
     * `scripts/run-migrations.php` — routes through this method so the two
     * operator paths can never disagree about what counts as a failure.
     *
     * Only `errors` decides. Specifically:
     *
     *   - `notes` do NOT fail the run, even when there are dozens of them: an
     *     "already applied" duplicate-column/key error is what a legitimate
     *     replay looks like (class (a) in the class docblock), and failing on
     *     it would redden every re-deploy.
     *   - `skipped_count` does NOT fail the run: it counts work that was
     *     correctly not repeated.
     *   - `applied` being empty does NOT fail the run: on a fully-migrated box
     *     the ledger skips every file, which is the healthy steady state.
     *
     * @param array{
     *     applied: list<string>,
     *     notes: list<array{message: string, statement: string|null}>,
     *     errors: list<string>,
     *     skipped_count: int
     * } $result
     *        A {@see run()} result.
     *
     * @return int {@see EXIT_SUCCESS} or {@see EXIT_FAILURE}.
     */
    public static function exitCodeFor(array $result): int
    {
        return $result['errors'] === [] ? self::EXIT_SUCCESS : self::EXIT_FAILURE;
    }

    /**
     * The human-readable verdict for a FAILED run, shared by both operator
     * paths (S159 review findings 3 and 7).
     *
     * Finding 3: `scripts/run-migrations.php` suppressed `"Migrations
     * complete."` on failure while `bin/phlix migrate` still printed
     * `"Migrations complete. (1 file(s), 0 note(s), 1 error(s))"` next to its
     * own exit code 1. The exit contract agreed; the sentence a human reads
     * did not. Both now render THIS string instead, so they cannot drift.
     *
     * Finding 7: the previous wording asserted, unconditionally, that "the
     * schema is HALF-MIGRATED". Nothing checked that, and with an unreachable
     * database it is simply false — so the message misdirected the operator at
     * the exact moment they were debugging.
     *
     * ⚠ The obvious guard — "say it only when `applied` is empty" — does NOT
     * work, and measuring beats assuming: `applied` lists files whose
     * statements were ATTEMPTED, and the connection is resolved lazily per
     * statement, so `DB_PORT=33999` against the migration set produces error
     * counts, not zero — `442 error(s) in 130 file(s) attempted` on the
     * 130-file set (re-measured 2026-12-01), `229 error(s) in 100 file(s)
     * attempted` on the earlier 100-file-era set; the set stands at 144 files
     * as of 2026-12-11 (`ls migrations/*.sql | wc -l`) — the law this note
     * pins (error counts, not zero) is a property of the shape, not of the
     * count, and stays true as the set grows). The empty case is
     * still special-cased (it is unambiguous), but for everything else this
     * method states only what it can verify and then tells the operator how to
     * tell the two situations apart, rather than picking one for them.
     *
     * @param array{
     *     applied: list<string>,
     *     notes: list<array{message: string, statement: string|null}>,
     *     errors: list<string>,
     *     skipped_count: int
     * } $result
     *        A {@see run()} result for which {@see exitCodeFor()} returned
     *        {@see EXIT_FAILURE}.
     */
    public static function failureSummary(array $result): string
    {
        $errorCount = count($result['errors']);
        $fileCount = count($result['applied']);

        $summary = 'Migrations FAILED: ' . $errorCount . ' error(s) in '
            . $fileCount . ' file(s) attempted.';

        if ($fileCount === 0) {
            return $summary . ' No migration file was executed at all, so the'
                . ' schema is unchanged — the failure happened before any'
                . ' statement ran (check that the database is reachable and the'
                . ' credentials are correct).';
        }

        return $summary . ' The failing file(s) were NOT recorded in'
            . ' schema_migrations and will be retried on the next run. Whether'
            . ' the schema is now PARTIALLY MIGRATED depends on the errors'
            . ' above: a bad statement leaves the statements before it applied,'
            . ' while an unreachable or misconfigured database changes nothing'
            . ' at all.';
    }

    /**
     * Bootstrap the ledger table (idempotent). Never aborts a run: if the
     * table cannot be created/verified we fall back to the historical
     * apply-every-file behaviour, which the duplicate-error squelch keeps safe.
     */
    private function ensureLedgerTable(Connection $connection): void
    {
        try {
            $connection->query(
                'CREATE TABLE IF NOT EXISTS ' . self::LEDGER_TABLE . ' ('
                . 'name VARCHAR(255) NOT NULL, '
                . 'applied_at INT UNSIGNED NOT NULL, '
                . 'checksum CHAR(32) NOT NULL, '
                . 'PRIMARY KEY (name)'
                . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
            );
        } catch (Throwable $e) {
            $this->logger?->warning('Could not ensure migration ledger table', [
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Read the applied-migrations ledger as a `name => checksum` map. Any read
     * failure degrades to an empty map (treat every file as un-recorded), never
     * a hard failure — see the transition-safety note in {@see run()}.
     *
     * @return array<string, string>
     */
    private function loadLedger(Connection $connection): array
    {
        try {
            $rows = $connection->query('SELECT name, checksum FROM ' . self::LEDGER_TABLE);
        } catch (Throwable $e) {
            $this->logger?->warning('Could not read migration ledger; treating as empty', [
                'message' => $e->getMessage(),
            ]);

            return [];
        }

        $ledger = [];
        if (is_array($rows)) {
            foreach ($rows as $row) {
                if (is_array($row) && isset($row['name'], $row['checksum'])) {
                    $ledger[(string) $row['name']] = (string) $row['checksum'];
                }
            }
        }

        return $ledger;
    }

    /**
     * Record (INSERT ... ON DUPLICATE KEY UPDATE) a cleanly-applied migration
     * in the ledger. Parameterised via `?` placeholders (the safe
     * {@see Connection::query()} idiom — no raw PDO/mysqli). A write failure is
     * logged and swallowed: the migration itself already applied; a missing
     * ledger row only means it is re-applied (safely) next run.
     */
    private function recordMigration(Connection $connection, string $name, string $checksum): void
    {
        try {
            $connection->query(
                UpsertSyntax::adapt('INSERT INTO ' . self::LEDGER_TABLE . ' (name, applied_at, checksum) '
                . 'VALUES (?, ?, ?) AS new_row '
                . 'ON DUPLICATE KEY UPDATE applied_at = new_row.applied_at, checksum = new_row.checksum'),
                [$name, time(), $checksum]
            );
        } catch (Throwable $e) {
            $this->logger?->warning('Could not record migration in ledger', [
                'file' => $name,
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Whether a note message belongs to the "already applied" class — the
     * idempotent duplicate/exists errors a replayed migration legitimately
     * raises. Callers use this to collapse such notes into a single
     * "N statements skipped (already applied)" summary line while still
     * printing any other note in full; {@see isExpectedIdempotentError()} uses
     * it to decide class (a) vs class (b).
     *
     * ## The decision is made on the DRIVER ERROR CODE, never on the raw message
     *
     * `Workerman\MySQL\Connection::execute()` (and this project's
     * {@see PhlixMySQLConnection}) rethrow as
     * `"SQL:" . $theWholeStatement . " " . $pdoMessage`, so the message a
     * caller sees CONTAINS THE MIGRATION'S OWN SQL. A plain
     * `str_contains($message, 'already exists')` therefore greps the
     * migration text, and a genuine hard failure was silently reclassified as
     * an idempotent replay. Reproduced against MySQL 8.0.46 with a single
     * statement:
     *
     *     ALTER TABLE zz_no_such_table
     *       ADD COLUMN foo INT COMMENT 'reuse the row if it already exists';
     *
     * → `SQL:ALTER TABLE … 'reuse the row if it already exists'
     *    SQLSTATE[42S02]: Base table or view not found: 1146 Table … doesn't exist`
     *
     * — errno 1146, a hard failure, matched `'already exists'` from the
     * COMMENT, was counted as a skip, exited 0 AND (because class (b) never
     * fired) the file was RECORDED in `schema_migrations`, so it was never
     * retried. That defeated classes (b) and (c) at once and was strictly
     * worse than the pre-S159 behaviour. Any of the old phrases surviving in a
     * `COMMENT`, an `ENUM`/`DEFAULT` value, a string literal or a C-style
     * block comment was enough.
     *
     * So: the `SQL:…` prefix is stripped first ({@see errorSegment()}), the
     * MySQL errno is parsed out of what remains ({@see driverErrorCode()}),
     * and only {@see IDEMPOTENT_ERROR_CODES} counts as class (a).
     *
     * ## Pass `$statement` whenever you have it — the delimiter is FORGEABLE
     *
     * Without it, `errorSegment()` can only guess where the prefix ends, by
     * taking the LAST `SQLSTATE[` in the message. That guess is defeatable: for
     * errno **1064** MySQL echoes ~80 characters of the offending statement
     * back inside its OWN message (`… near '<tail>' at line 1`), so a migration
     * that contains a well-formed `SQLSTATE[..]: ..: <errno>` decoy inside that
     * echo window makes the last `SQLSTATE[` the migration's, not the driver's.
     * Measured verbatim against MySQL 8.0.46 through this project's own
     * connection classes:
     *
     *     CREATE TABLE fix2_decoy (id INT) 'SQLSTATE[42S01]: e: 1050 z';
     *
     * → `SQL:CREATE TABLE … 'SQLSTATE[42S01]: e: 1050 z' SQLSTATE[42000]:
     *    Syntax error or access violation: 1064 … near ''SQLSTATE[42S01]:
     *    e: 1050 z'' at line 1`
     *
     * — a 1064 syntax error read as errno **1050**: note, exit 0, ledger row
     * written, table never created. Passing the statement removes the whole
     * class rather than patching one door: the prefix is
     * `'SQL:' . $statement . ' '` EXACTLY, so what follows is unambiguously the
     * driver's own text and there is no delimiter left to forge.
     *
     * The message-phrase test below survives ONLY as the fallback for a
     * throwable that carries no PDO error segment at all (a mocked connection
     * in a unit test, or one of the two `PDOException`s this project raises
     * for a missing connection/statement). A message that DOES carry the
     * `SQL:` prefix but no parseable error segment is deliberately treated as
     * a genuine error rather than guessed at.
     *
     * @param string $message An exception message, as stored in the `notes` /
     *        `errors` lists returned by {@see run()} (a note's message half —
     *        read it with {@see noteMessage()}).
     * @param string|null $statement The statement that produced `$message`, if
     *        known. {@see run()} always knows it, and since S-platform-018 it
     *        stores it with the note, so the two display-only callers
     *        (`scripts/run-migrations.php` and
     *        {@see \Phlix\Console\Commands\MigrateCommand}) classify through
     *        {@see shouldCollapseNote()} WITH it. Call this directly only for
     *        genuinely statement-less messages — the null arm is the guess
     *        documented above as forgeable.
     */
    public static function isAlreadyAppliedNote(string $message, ?string $statement = null): bool
    {
        $segment = self::errorSegment($message, $statement);
        if ($segment === null) {
            return false;
        }

        $code = self::driverErrorCode($segment);
        if ($code !== null) {
            return in_array($code, self::IDEMPOTENT_ERROR_CODES, true);
        }

        return str_contains($segment, 'Duplicate column name')
            || str_contains($segment, 'Duplicate key name')
            || str_contains($segment, 'check that column/key exists')
            || str_contains($segment, 'already exists');
    }

    /**
     * The message half of a stored note — what a display caller prints.
     *
     * Accepts the structured `['message' => …, 'statement' => …]` shape
     * {@see run()} stores since S-platform-018, and a bare legacy string (its
     * own message), so a caller written against either shape keeps working.
     *
     * @param array{message: string, statement: string|null}|string $note
     */
    public static function noteMessage(array|string $note): string
    {
        return is_array($note) ? $note['message'] : $note;
    }

    /**
     * The statement half of a stored note, when it has one — the argument
     * that keeps classification off the forgeable statement-less guess.
     *
     * @param array{message: string, statement: string|null}|string $note
     */
    public static function noteStatement(array|string $note): ?string
    {
        return is_array($note) ? $note['statement'] : null;
    }

    /**
     * Whether a stored note collapses into the "N statements skipped
     * (already applied)" summary instead of being echoed in full — THE shared
     * display decision, so both operator paths (`scripts/run-migrations.php`
     * and {@see \Phlix\Console\Commands\MigrateCommand}) make it identically
     * and make it with the note's statement threaded (S-platform-018,
     * finding phlix-server-platform-028).
     *
     * This is the one place a display caller is allowed to reach
     * {@see isAlreadyAppliedNote()}: it always passes
     * {@see noteStatement()}, so the statement-less fallback arm is entered
     * only for a genuinely statement-less note (a bare legacy string, or a
     * structured note whose statement is null) — never for a note the runner
     * knows the statement of, where the arm's last-`SQLSTATE[` guess is
     * forgeable by the migration's own echoed text.
     *
     * @param array{message: string, statement: string|null}|string $note
     */
    public static function shouldCollapseNote(array|string $note): bool
    {
        return self::isAlreadyAppliedNote(self::noteMessage($note), self::noteStatement($note));
    }

    /**
     * Strip the `"SQL:" . $statement . " "` prefix that
     * `Workerman\MySQL\Connection::execute()` and
     * {@see PhlixMySQLConnection::query()} prepend, leaving only the driver's
     * own error text.
     *
     * Two routes, in order of trust:
     *
     *  1. **Exact prefix strip (preferred).** When the caller supplies the
     *     statement, `'SQL:' . $statement . ' '` is the literal prefix both
     *     rethrow sites build. Migrations bind no parameters, so
     *     `Connection::lastSQL()` is the statement as passed — verified rather
     *     than assumed: `Connection::query()` does `$query = trim($query)` and
     *     assigns that to `$lastSql`, and {@see splitStatements()} already
     *     `trim()`s every statement it yields, so the two are byte-identical.
     *     Confirmed by execution over the real migration set: the 100-file-era
     *     measurement saw all 99 idempotent notes take this route with the
     *     fallback firing 0 times; on 2026-12-01 the full 130-file replay
     *     classified all 114 idempotent notes correctly (exit 0, zero
     *     warnings — a misclassification would have surfaced as an error and
     *     exit 1). The set stands at 144 files as of 2026-12-11
     *     (`ls migrations/*.sql | wc -l`); the classification figures above
     *     are the attributed measurements of the sets they name.
     *     Everything after the prefix is the driver's own text — no delimiter
     *     is left for a payload to forge.
     *  2. **Fallback: last `SQLSTATE[`.** Used when no statement was supplied,
     *     or when the message does NOT begin with the expected prefix. ⚠ This
     *     route is a GUESS and is forgeable (see {@see isAlreadyAppliedNote()}
     *     for the measured 1064 decoy); it is kept rather than removed because
     *     it is the ONLY route available for the shapes that legitimately carry
     *     no `SQL:` prefix, which do occur in practice: a mocked connection in
     *     a unit test, the two bare `PDOException`s
     *     {@see PhlixMySQLConnection::prepareAndBind()} raises, a connect
     *     failure (`SQLSTATE[HY000] [2002] Connection refused`), and the
     *     `workerman/mysql` gone-away retry path, which rethrows the raw
     *     `PDOException` with no prefix at all. What must NOT happen is a
     *     PREFIXED message reaching this route: that would mean `lastSQL()` and
     *     the executed statement had diverged.
     *
     * @param string $message   The exception message.
     * @param string|null $statement The statement that produced it, if known.
     *
     * @return string|null The driver error segment, or `null` when the message
     *         is SQL-prefixed but carries no recognisable error segment — in
     *         which case the caller must NOT squelch it (a message we cannot
     *         separate from its SQL is never classified as idempotent).
     */
    private static function errorSegment(string $message, ?string $statement = null): ?string
    {
        if ($statement !== null) {
            $prefix = 'SQL:' . $statement . ' ';
            if (str_starts_with($message, $prefix)) {
                $rest = substr($message, strlen($prefix));

                // The driver's own text always opens with `SQLSTATE[`. Anything
                // else means we did not actually reach the PDO message, so we
                // return null (never squelched) instead of guessing — the same
                // safe direction the fallback below takes.
                return str_starts_with($rest, 'SQLSTATE[') ? $rest : null;
            }
        }

        $pos = strrpos($message, 'SQLSTATE[');
        if ($pos !== false) {
            return substr($message, $pos);
        }

        if (str_starts_with($message, 'SQL:')) {
            return null;
        }

        return $message;
    }

    /**
     * Parse the MySQL error number out of a driver error segment.
     *
     * PDO renders `SQLSTATE[<state>]: <condition>: <errno> <text>`; measured
     * shapes (MySQL 8.0.46, through the project's own connection classes):
     *
     *     SQLSTATE[42S01]: Base table or view already exists: 1050 Table 'x' already exists
     *     SQLSTATE[42S21]: Column already exists: 1060 Duplicate column name 'v'
     *     SQLSTATE[42000]: Syntax error or access violation: 1061 Duplicate key name 'k'
     *     SQLSTATE[HY000]: General error: 1826 Duplicate foreign key constraint name 'fk'
     *
     * (The last one is included because `HY000: General error:` is a distinct
     * rendering shape this regex has to handle — 1826 itself is class (b); see
     * {@see IDEMPOTENT_ERROR_CODES}.)
     *
     * ⚠ The errno cannot be taken from the exception object: both rethrow
     * sites build a fresh `PDOException` with `(int) $e->getCode()` — the
     * SQLSTATE cast to int, e.g. `42` for `42S02` — and never copy
     * `errorInfo`, which is `NULL` on the rethrown instance (verified by
     * execution). The rendered segment is the only place the errno survives.
     *
     * @return int|null `null` when the segment carries no errno (e.g.
     *         `SQLSTATE[HY000] [2002] Connection refused`).
     */
    private static function driverErrorCode(string $segment): ?int
    {
        return MysqlError::driverCode($segment);
    }

    /**
     * Compute the ledger checksum of a migration file's contents.
     *
     * The hash is taken over a NORMALISED form of the file: full-line `--` /
     * `#` comments and trailing whitespace on each line are stripped before
     * hashing. This means a documentation-only edit to a `.sql` — e.g. keeping
     * the rewrite-class header the `076` protocol asks operators to maintain —
     * does NOT flip the checksum and trigger a spurious one-time re-apply on
     * the next boot (SV-4.9 review finding 3).
     *
     * The normalisation is deliberately narrow and CANNOT mask a real SQL
     * change: it only drops lines that are ENTIRELY a comment (after leading
     * whitespace) and per-line trailing whitespace. Any change to an actual SQL
     * token — including an inline `-- ...` comment appended to a real statement
     * line — is preserved in the hash, so a genuine edit still diverges the
     * checksum and re-applies (safely, migrations are re-run-safe).
     */
    private static function checksum(string $sql): string
    {
        $lines = preg_split('/\r\n|\r|\n/', $sql);
        if ($lines === false) {
            return md5($sql);
        }

        $kept = [];
        foreach ($lines as $line) {
            // Drop full-line `--` / `#` comments (after any leading whitespace).
            if (preg_match('/^\s*(--|#)/', $line) === 1) {
                continue;
            }
            $kept[] = rtrim($line);
        }

        return md5(implode("\n", $kept));
    }

    /**
     * Discover all `*.sql` migration files, sorted lexicographically.
     *
     * Mirrors the script's `glob() + sort()`. `glob()` can return `false`
     * (e.g. an unreadable directory); that is normalised to an empty list so
     * an empty/absent migrations directory yields no work rather than a fatal.
     *
     * S-platform-18 — this glob pattern IS the chain-membership law: only
     * `.sql` basenames can ever be applied by `migrate`. The `.php` operator
     * scripts that sit beside the chain (`080_backfill_missing_profiles.php`,
     * `cleanup_072.php`, `cleanup_090.php`; findings M-SERVER-17 /
     * phlix-server-platform-054) are hand-run diagnostics, invisible here by
     * design and parsed by their own CI `php -l` gate instead. Application
     * order is lexicographic over FULL filenames, which equals numeric order
     * only while every ordinal stays a zero-padded three digits — the
     * convention recorded in docs/data-model.md and enforced by
     * tests/Unit/Database/MigrationDiscoveryOrderTest.php.
     *
     * @return list<string>
     */
    private function discoverMigrationFiles(): array
    {
        $files = glob($this->migrationsDir . '/*.sql');
        if ($files === false) {
            return [];
        }
        sort($files);

        return $files;
    }

    /**
     * Split a file into individual executable statements, ignoring any `;`
     * that lives inside a string literal, a backtick-quoted identifier, a
     * line `--`/`#` comment, or a C-style block comment. Comment text and
     * blank fragments are dropped; quoted contents survive verbatim.
     *
     * The optional `$requirements` OUT param carries the M-SERVER-06 dialect
     * gate view: a list keyed IDENTICALLY to the returned statements, holding
     * each flushed statement's `@phlix-require-mysql` requirement (a full-line
     * directive comment guards the NEXT flushed statement; the LAST directive
     * before a flush wins), or null where there is none. Directive text inside
     * a string literal or block comment is not a directive, and a directive is
     * only recognised when nothing but whitespace precedes it on its own line.
     * Callers that only need executable SQL (and the reflection-based
     * migration tests) omit it.
     *
     * Single-pass, quote/comment-aware scanner. Splitting on `;` with a
     * plain regex (even after stripping `--`/block comments) still shreds a
     * statement whose string literal contains a semicolon — e.g. a column
     * `COMMENT 'Hard expiry; the token is invalid once this passes'`, which
     * leaves the DDL truncated mid-string and failing with a 1064 syntax
     * error. This scanner only splits on a `;` outside any string literal
     * (single/double quoted), backtick-quoted identifier, line comment
     * (`-- ...` or `# ...`) or C-style block comment. Comment text is
     * dropped; quoted contents (including embedded `;`) survive verbatim.
     *
     * @param list<array{min_version: string, reason: string}|null> $requirements
     *
     * @return list<string>
     */
    private static function splitStatements(string $sql, array &$requirements = []): array
    {
        // Single-pass, quote/comment-aware scanner. Splitting on `;` with a
        // plain regex (even after stripping `--`/block comments) still shreds a
        // statement whose string literal contains a semicolon — e.g. a column
        // `COMMENT 'Hard expiry; the token is invalid once this passes'`, which
        // leaves the DDL truncated mid-string and failing with a 1064 syntax
        // error. This scanner only splits on a `;` outside any string literal
        // (single/double quoted), backtick-quoted identifier, line comment
        // (`-- ...` or `# ...`) or C-style block comment. Comment text is
        // dropped; quoted contents (including embedded `;`) survive verbatim.
        $statements = [];
        $requirementsOut = [];
        $buffer = '';
        $pendingRequirement = null;
        $len = strlen($sql);
        // Lexical context: '' (top level), "'"/'"'/'`' (quote), '--' (line
        // comment) or '/*' (block comment).
        $context = '';

        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];
            $next = $i + 1 < $len ? $sql[$i + 1] : '';

            switch ($context) {
                case "'":
                case '"':
                case '`':
                    $buffer .= $ch;
                    if ($ch === $context && $next === $context) {
                        // Doubled quote ('' / "" / ``) — an escaped quote.
                        $buffer .= $next;
                        $i++;
                    } elseif ($ch === '\\' && $context !== '`' && $next !== '') {
                        // Backslash escape inside a string literal.
                        $buffer .= $next;
                        $i++;
                    } elseif ($ch === $context) {
                        $context = '';
                    }
                    break;

                case '--':
                    if ($ch === "\n") {
                        $buffer .= $ch;
                        $context = '';
                    }
                    break;

                case '/*':
                    if ($ch === '*' && $next === '/') {
                        $i++;
                        $context = '';
                    }
                    break;

                default:
                    if ($ch === '-' && $next === '-') {
                        $pendingRequirement = self::attachLineDirective($sql, $i, $pendingRequirement);
                        $context = '--';
                        $i++;
                    } elseif ($ch === '#') {
                        // MySQL '#' line comment.
                        $pendingRequirement = self::attachLineDirective($sql, $i, $pendingRequirement);
                        $context = '--';
                    } elseif ($ch === '/' && $next === '*') {
                        $context = '/*';
                        $i++;
                    } elseif ($ch === "'" || $ch === '"' || $ch === '`') {
                        $context = $ch;
                        $buffer .= $ch;
                    } elseif ($ch === ';') {
                        $part = trim($buffer);
                        if ($part !== '') {
                            $statements[] = $part;
                            $requirementsOut[] = $pendingRequirement;
                            $pendingRequirement = null;
                        }
                        $buffer = '';
                    } else {
                        $buffer .= $ch;
                    }
                    break;
            }
        }

        $part = trim($buffer);
        if ($part !== '') {
            $statements[] = $part;
            $requirementsOut[] = $pendingRequirement;
        }

        $requirements = $requirementsOut;

        return $statements;
    }

    /**
     * Structural law of the dialect gate (review M28): a directive may only
     * ever guard a COMPLETE standalone statement. Binding one to the first
     * half of the dynamic-DDL idiom (`SET @preparedStatement = ...;` followed
     * by PREPARE/EXECUTE/DEALLOCATE) is unconditionally broken: the skip is
     * per-statement, so the gate drops the SET and the PREPARE then reads a
     * NULL user variable — ERROR 1064 on MariaDB (measured 2026-11-03,
     * 10.6.28), not a squelchable idempotent code, leaving the file
     * permanently un-recorded and every migration run red. Rejected at scan
     * time on EVERY server (satisfied or not): a mis-gated file is a
     * configuration bug, not a dialect fact, and must never execute half a
     * guarded block anywhere. Gate the whole idiom (directive above each of
     * the four statements) only if the block is genuinely dialect-specific —
     * the correct answer for a dialect-neutral block is no directive at all.
     *
     * @param list<string>                                       $statements
     * @param array<int, array{min_version: string, reason: string}|null> $requirements
     */
    private static function rejectDirectiveOnDynamicDdlFragment(
        string $name,
        array $statements,
        array $requirements
    ): void {
        foreach ($statements as $index => $statement) {
            if (($requirements[$index] ?? null) === null) {
                continue;
            }
            if (preg_match('/^(?:SET|PREPARE|EXECUTE|DEALLOCATE)\b/i', ltrim($statement)) === 1) {
                throw new RuntimeException(sprintf(
                    'Migration %s: a @phlix-require-mysql directive guards a dynamic-DDL fragment '
                    . '("%s"); the per-statement skip would leave PREPARE reading a NULL @preparedStatement '
                    . '(ERROR 1064 on MariaDB) and the file permanently un-recordable. Guard the complete '
                    . 'statement, or drop the directive if the block is dialect-neutral.',
                    $name,
                    preg_replace('/\s+/', ' ', substr(ltrim($statement), 0, 60)) ?? ''
                ));
            }
        }
    }

    /**
     * If a line comment that STARTS the given byte offset is a full-line
     * `@phlix-require-mysql` directive (M-SERVER-06 dialect gate — see the
     * class docblock), return its parsed requirement; otherwise return the
     * currently pending requirement unchanged. A directive is only recognised
     * when nothing but whitespace precedes it on its own line (a trailing
     * comment after code, or any occurrence inside a string literal — the
     * scanner only calls this at top level — cannot carry one). When several
     * directives precede one statement, the LAST wins.
     *
     * @param array{min_version: string, reason: string}|null $pending
     * @return array{min_version: string, reason: string}|null
     */
    private static function attachLineDirective(string $sql, int $start, ?array $pending): ?array
    {
        // Only whitespace may precede the comment on its line.
        for ($j = $start - 1; $j >= 0 && ($sql[$j] === ' ' || $sql[$j] === "\t"); $j--) {
        }
        if ($j >= 0 && $sql[$j] !== "\n") {
            return $pending;
        }

        $end = strpos($sql, "\n", $start);
        $line = $end === false ? substr($sql, $start) : substr($sql, $start, $end - $start);

        if (
            preg_match(
                '/^(?:--|#)\s*\@phlix-require-mysql\s+(\d+(?:\.\d+){1,2})(?![.\d])(?:[ \t]+(.*))?$/',
                rtrim($line),
                $m
            ) !== 1
        ) {
            return $pending;
        }

        return [
            'min_version' => $m[1],
            'reason' => trim($m[2] ?? ''),
        ];
    }

    /**
     * Decide whether the current server satisfies a dialect requirement,
     * probing `SELECT VERSION()` lazily on first use and caching the answer
     * for the rest of the run (guarded statements are rare; files without any
     * never trigger a probe, so steady-state and existing mocked tests see
     * byte-identical query streams).
     *
     * Classification order:
     *  - MariaDB-branded (`10.6.28-MariaDB-...`, or the historical
     *    `5.5.5-10.6.x-MariaDB` spoof prefix) => NEVER supports functional /
     *    multi-valued index syntax (measured on 10.6.28; the marker wins over
     *    arithmetic), so the statement is skipped.
     *  - genuine MySQL with a parseable `major.minor[.patch]` prefix => run
     *    iff `version_compare($actual, $min, '>=')`.
     *  - probe failed / empty result / unparseable version => RUN the
     *    statement and log a warning. An unidentifiable server keeps
     *    historical behaviour; the gate must never silently skip work.
     *
     * @param array{min_version: string, reason: string} $requirement
     */
    private function serverSatisfiesMysqlRequirement(Connection $connection, array $requirement): bool
    {
        if (!$this->dialectProbeAttempted) {
            $this->dialectProbeAttempted = true;
            try {
                $result = $connection->query('SELECT VERSION()');
                if (is_array($result)) {
                    $firstRow = reset($result);
                    if (is_array($firstRow)) {
                        $firstCell = reset($firstRow);
                        if (is_string($firstCell) && $firstCell !== '') {
                            $this->dialectServerVersion = $firstCell;
                        }
                    }
                }
            } catch (Throwable) {
                // Handled by the null-version branch below.
            }
        }

        if ($this->dialectServerVersion === null) {
            $this->logger?->warning(
                'Dialect gate could not classify the server via SELECT VERSION(); '
                . 'running the MySQL-only statement unguarded.',
                ['min_version' => $requirement['min_version']]
            );

            return true;
        }

        if (stripos($this->dialectServerVersion, 'mariadb') !== false) {
            return false;
        }

        if (preg_match('/^(\d+)\.(\d+)(?:\.(\d+))?/', $this->dialectServerVersion, $m) !== 1) {
            $this->logger?->warning(
                'Dialect gate could not parse the server version; running the MySQL-only statement unguarded.',
                ['server_version' => $this->dialectServerVersion, 'min_version' => $requirement['min_version']]
            );

            return true;
        }

        $actual = $m[1] . '.' . $m[2] . '.' . ($m[3] ?? '0');
        $parts = explode('.', $requirement['min_version']);
        $required = $parts[0] . '.' . $parts[1] . '.' . ($parts[2] ?? '0');

        return version_compare($actual, $required, '>=');
    }

    /**
     * The operator-visible note for a statement the dialect gate skipped. It
     * is NOT an `isAlreadyAppliedNote()` idempotent-class message, so both
     * callers print it IN FULL on the run that skipped — the record of what
     * that server did not get.
     *
     * @param array{min_version: string, reason: string} $requirement
     */
    private static function dialectSkipNote(
        string $file,
        string $statement,
        array $requirement,
        string $serverVersion
    ): string {
        $compact = preg_replace('/\s+/', ' ', $statement) ?? $statement;
        if (strlen($compact) > 160) {
            $compact = substr($compact, 0, 157) . '...';
        }

        $reason = $requirement['reason'] !== '' ? $requirement['reason'] : 'no reason recorded';

        return sprintf(
            'Skipped (dialect gate) %s: statement needs @phlix-require-mysql %s but the server reports %s — %s. '
            . 'Skipped statement: %s',
            $file,
            $requirement['min_version'],
            $serverVersion,
            $reason,
            $compact
        );
    }

    /**
     * Some `ALTER TABLE ... ADD COLUMN` / `ADD INDEX` statements legitimately
     * fail on re-runs because the column / index already exists. MySQL 8
     * doesn't accept `IF NOT EXISTS` on those clauses (only MariaDB does), so
     * we recognise the matching MySQL error number and downgrade those to notes
     * rather than treating them as failures.
     *
     * The errno has to come out of the rendered message: both connection
     * classes rethrow a fresh `PDOException` whose `errorInfo` is `NULL` and
     * whose `getCode()` is the SQLSTATE cast to int. See
     * {@see isAlreadyAppliedNote()} / {@see driverErrorCode()}.
     *
     * `$statement` is the SQL that produced `$e`; it is REQUIRED here (unlike
     * on the public classifier) because the classification decision — the one
     * that picks class (a) over class (b) — must never fall back to guessing
     * where the driver's text starts. See {@see errorSegment()}.
     */
    private static function isExpectedIdempotentError(Throwable $e, string $statement): bool
    {
        return self::isAlreadyAppliedNote($e->getMessage(), $statement);
    }
}
