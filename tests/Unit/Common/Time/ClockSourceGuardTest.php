<?php

/**
 * This file is part of the phlix-media server.
 * Guard: one clock idiom (written path) per timestamp column family.
 *
 * (c) 2026 Joe Huss <diveos@hotmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Common\Time;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * S-server-plugins-25 (finding phlix-server-plugins-045) — every DATETIME
 * timestamp column of the plugin/theme/webhook persistence families is written
 * from exactly ONE side of the client/DB clock divide, per table family:
 *
 *  - **php-minted families** — `plugins.installed_at`,
 *    `plugin_settings.updated_at`, `theme_media.scanned_at`: written as bound
 *    parameters minted exclusively through
 *    {@see \Phlix\Common\Time\StampClock::stamp()} (explicit UTC axis), never
 *    with a server-side `NOW()` in the same statement, and the format grammar
 *    lives only in the helper.
 *  - **mysql-clocked families** — `webhooks`, `webhook_logs`,
 *    `webhook_subscriptions`, `webhook_events`, `webhook_deliveries`
 *    (`created_at` / `updated_at` / `triggered_at` / `last_triggered_at` /
 *    `delivered_at` / `next_retry_at`): written exclusively by the server
 *    clock (`NOW()`, `NOW(6)`, `DATE_ADD(NOW(6), INTERVAL ? SECOND)`, column
 *    `DEFAULT`), never with a PHP-minted `'? '` timestamp binding. The retry
 *    arm of `handleFailedDelivery()` was THE violator (finding -045's live
 *    split: `webhook_deliveries` stamped its sibling columns with `NOW(6)`
 *    while `next_retry_at` arrived as a host-clock PHP string) — since this
 *    step it binds the delay integer into `DATE_ADD(NOW(6), …)` instead.
 *
 * ## Why a static guard at all
 *
 * The suites test behavior at individual sites; none of them reddens when a
 * NEW write lands on the wrong side of the divide. This file enumerates the
 * write statements (modelled on
 * {@see \Phlix\Tests\Unit\Support\WriteResultAdoptionGuardTest}) and enforces
 * the family law plus a writer register, so recurrence is caught structurally.
 *
 * ## The threat model, stated so the rules can be judged
 *
 * This guard exists to stop **accidental** recurrence — someone hand-mints a
 * `date()` stamp into a php-minted upsert, or rebinds a PHP timestamp into a
 * webhook UPDATE. It is **not** an adversarial sandbox; a static rule over
 * source text can never be one. **A false positive costs more than an escape**
 * (S120's lesson, adopted here): every rule is deliberately narrow and every
 * narrowing is written down in "Known limits" below.
 *
 * ## What is scanned
 *
 * Every `->query(` / `?->query(` call in `src/`, with the statement resolved
 * from its first argument: string-literal fragments (single- or double-quoted,
 * interpolated or concatenated) are glued; constant names appearing inside a
 * concatenation (`self::STATUS_PROCESSING`) collapse to a `§` marker — a value
 * the rules never need to see through, because no managed timestamp expression
 * hides inside a class constant. One hop of indirection is transparent:
 * `$sql = <literal>` assignments and `UpsertSyntax::adapt(<literal>)`.
 *
 * Known limits (accepted, not papered over):
 *  - SQL assembled from variables through more than the one `$sql =` hop, or
 *    through helper functions other than `UpsertSyntax::adapt`, is invisible —
 *    a statement built by a string-returning query-shaper escapes.
 *  - The batch `INSERT INTO webhook_deliveries … VALUES <implode>` tuple is
 *    dynamic by construction; its per-row `(?, ?, 1, '<status>', NOW(6))`
 *    fragment is pinned instead (see
 *    {@see self::testTheDynamicDeliveryBatchKeepsItsServerStampedFragment()}).
 *  - Only INSERT/UPDATE/REPLACE verbs are write statements; DELETE removes
 *    rows and stamps nothing.
 *
 * @see \Phlix\Common\Time\StampClock
 */
final class ClockSourceGuardTest extends TestCase
{
    /**
     * php-minted families: table => [writer file (src-relative), timestamp columns].
     */
    private const PHP_MINTED_FAMILIES = [
        'plugins' => [
            'file' => 'Plugins/Repository/PluginRepository.php',
            'columns' => ['installed_at'],
        ],
        'plugin_settings' => [
            'file' => 'Plugins/Repository/PluginSettingsRepository.php',
            'columns' => ['updated_at'],
        ],
        'theme_media' => [
            'file' => 'Theming/ThemeMediaRepository.php',
            'columns' => ['scanned_at'],
        ],
    ];

    /**
     * mysql-clocked families: table => [writer files (src-relative), timestamp columns].
     */
    private const MYSQL_CLOCKED_FAMILIES = [
        'webhooks' => [
            'files' => ['Webhooks/WebhookDispatcher.php'],
            'columns' => ['created_at', 'last_triggered_at'],
        ],
        'webhook_logs' => [
            'files' => ['Webhooks/WebhookDispatcher.php'],
            'columns' => ['triggered_at'],
        ],
        'webhook_subscriptions' => [
            'files' => ['Webhooks/WebhookService.php'],
            'columns' => ['created_at', 'updated_at'],
        ],
        'webhook_events' => [
            'files' => ['Webhooks/WebhookService.php'],
            'columns' => ['created_at'],
        ],
        'webhook_deliveries' => [
            'files' => ['Webhooks/WebhookService.php'],
            'columns' => ['created_at', 'next_retry_at', 'delivered_at'],
        ],
    ];

    /**
     * Denominator pinned from the green-state scan: total INSERT/UPDATE/REPLACE
     * ->query() statements the scanner resolves against MANAGED tables in the
     * five family files. A new write site must be a reviewed register entry —
     * any statement that joins the census without changing the law shifts this
     * number, forcing the author to look at this file.
     */
    private const EXPECTED_MANAGED_WRITE_STATEMENTS = 19;

    public function testTheManagedTableWriterRegisterIsExactlyTheFiveFamilyFiles(): void
    {
        $writersByTable = [];
        foreach ($this->allQueries() as $query) {
            $table = $this->targetTable($query['sql']);
            if (
                $table === null
                || (!isset(self::PHP_MINTED_FAMILIES[$table])
                    && !isset(self::MYSQL_CLOCKED_FAMILIES[$table]))
            ) {
                continue;
            }
            $writersByTable[$table][$query['file']] = true;
        }

        $expected = [];
        foreach (self::PHP_MINTED_FAMILIES as $table => $spec) {
            $expected[$table] = ['src/' . $spec['file']];
        }
        foreach (self::MYSQL_CLOCKED_FAMILIES as $table => $spec) {
            $expected[$table] = array_map(static fn (string $f): string => 'src/' . $f, $spec['files']);
        }
        $actual = [];
        foreach ($writersByTable as $table => $files) {
            $list = array_keys($files);
            sort($list);
            $actual[$table] = $list;
        }
        foreach ($expected as $table => $list) {
            sort($list);
            $expected[$table] = $list;
            $actual[$table] ??= [];
        }
        ksort($actual);
        ksort($expected);

        $this->assertSame(
            $expected,
            $actual,
            'every managed table must be written by exactly its registered file(s) — '
            . 'a second writer is the mixed-source shape finding -045 is about',
        );
    }

    public function testTheManagedWriteStatementDenominatorIsPinned(): void
    {
        $count = 0;
        foreach ($this->allQueries() as $query) {
            $table = $this->targetTable($query['sql']);
            if (
                $table !== null
                && (isset(self::PHP_MINTED_FAMILIES[$table])
                    || isset(self::MYSQL_CLOCKED_FAMILIES[$table]))
            ) {
                $count++;
            }
        }

        $this->assertSame(
            self::EXPECTED_MANAGED_WRITE_STATEMENTS,
            $count,
            'the managed write-statement census moved — review the new site against the '
            . 'family law and re-pin from the measured value',
        );
    }

    public function testPhpMintedFamiliesNeverUseServerClockTokensAndBindHelperStamps(): void
    {
        foreach (self::PHP_MINTED_FAMILIES as $table => $spec) {
            $path = srcPath() . '/' . $spec['file'];
            $source = (string) file_get_contents($path);

            $this->assertStringNotContainsString(
                'NOW(',
                $source,
                $spec['file'] . ': the php-minted family must not mix in the server clock',
            );
            $this->assertStringNotContainsString(
                'CURRENT_TIMESTAMP',
                $source,
                $spec['file'] . ': the php-minted family must not mix in the server clock',
            );
            $this->assertMatchesRegularExpression(
                '/\bStampClock::stamp\(/',
                $source,
                $spec['file'] . ': the managed stamps must flow through the ONE helper mint',
            );
            $this->assertDoesNotMatchRegularExpression(
                '/([\'"])Y-m-d H:i:s\1/',
                $source,
                $spec['file'] . ': the stamp grammar belongs to StampClock alone — '
                . 'a local format literal is a raw mint re-introducing the -045 bug',
            );

            foreach ($this->allQueries() as $query) {
                if ($query['file'] !== 'src/' . $spec['file']) {
                    continue;
                }
                $sql = $query['sql'];
                foreach ($spec['columns'] as $column) {
                    foreach ($this->assignmentExpressions($sql, $column) as $expr) {
                        $this->assertContains(
                            $this->classify($expr),
                            ['bound', 'new_row'],
                            "{$spec['file']}: `$column = $expr` — php-minted columns are written "
                            . 'as helper-minted bounds (or new_row pass-through), never server expressions',
                        );
                    }
                    foreach ($this->insertTupleSlots($sql, $table, $column) as $expr) {
                        $this->assertContains(
                            $this->classify($expr),
                            ['bound', 'default'],
                            "{$spec['file']}: the INSERT slot for `$column` must be a bound parameter",
                        );
                    }
                }
            }
        }
    }

    public function testMysqlClockedFamiliesNeverBindPhpMintedTimestamps(): void
    {
        foreach (self::MYSQL_CLOCKED_FAMILIES as $table => $spec) {
            foreach ($spec['files'] as $relative) {
                $path = srcPath() . '/' . $relative;
                $source = (string) file_get_contents($path);

                $this->assertDoesNotMatchRegularExpression(
                    '/\bStampClock::stamp\(/',
                    $source,
                    $relative . ': mysql-clocked files must never mint a php-side stamp binding '
                    . '(StampClock::now() for in-memory DTO materialization is legal; ::stamp() is not)',
                );
                $this->assertDoesNotMatchRegularExpression(
                    '/([\'"])Y-m-d H:i:s/',
                    $source,
                    $relative . ': a php stamp grammar literal here means a raw mint is back',
                );

                foreach ($this->allQueries() as $query) {
                    if ($query['file'] !== 'src/' . $relative) {
                        continue;
                    }
                    $sql = $query['sql'];
                    foreach ($spec['columns'] as $column) {
                        foreach ($this->assignmentExpressions($sql, $column) as $expr) {
                            $this->assertContains(
                                $this->classify($expr),
                                ['server', 'new_row', 'null', 'default'],
                                "{$relative}: `$column = $expr` — mysql-clocked columns are written "
                                . 'by the server clock only; a `? ` binding is the -045 split',
                            );
                        }
                        foreach ($this->insertTupleSlots($sql, $table, $column) as $expr) {
                            $this->assertContains(
                                $this->classify($expr),
                                ['server', 'default', 'null'],
                                "{$relative}: the INSERT slot for `$column` must be server-stamped",
                            );
                        }
                    }
                }
            }
        }
    }

    /**
     * The one dynamic-tuple write in the census: the batch delivery INSERT
     * enumerates created_at with a per-row fragment stamping NOW(6) and
     * deliberately omits next_retry_at (migration 133's
     * DEFAULT CURRENT_TIMESTAMP(6) stamps its birth). Pinned as source
     * fragments because the tuple is implode()-assembled.
     */
    public function testTheDynamicDeliveryBatchKeepsItsServerStampedFragment(): void
    {
        $source = (string) file_get_contents(srcPath() . '/Webhooks/WebhookService.php');

        $this->assertStringContainsString(
            'INSERT INTO webhook_deliveries (event_id, webhook_url, attempt, status, created_at) VALUES ',
            $source,
            'the delivery batch must keep created_at enumerated without a PHP-minted slot',
        );
        $this->assertStringContainsString("(?, ?, 1, '", $source);
        $this->assertStringContainsString("', NOW(6))", $source);
        $this->assertDoesNotMatchRegularExpression(
            '/next_retry_at\s*=\s*\?/',
            $source,
            'a `next_retry_at = ?` binding is the exact -045 defect (host-clock string '
            . 'into a server-clocked table) — the retry arm must bind the delay integer '
            . 'into DATE_ADD(NOW(6), INTERVAL ? SECOND)',
        );
    }

    public function testTheStampGrammarLivesOnlyInTheHelper(): void
    {
        $helper = (string) file_get_contents(srcPath() . '/Common/Time/StampClock.php');
        $this->assertSame(
            1,
            preg_match_all("/'Y-m-d H:i:s'/", $helper),
            'the DATETIME grammar appears exactly once in the helper (the FORMAT const)',
        );
    }

    // ------------------------------------------------------------------
    // Scanner (deliberately narrow; see "Known limits" in the class doc)
    // ------------------------------------------------------------------

    /**
     * @return list<array{file:string, sql:string, line:int}>
     */
    private function allQueries(): array
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }

        $cache = [];
        $root = srcPath();
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS),
        );
        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $relative = substr($file->getPathname(), strlen($root) + 1);
            $tokens = token_get_all((string) file_get_contents($file->getPathname()));
            foreach ($this->queryCalls($tokens) as [$sql, $line]) {
                $cache[] = ['file' => 'src/' . $relative, 'sql' => $sql, 'line' => $line];
            }
        }
        return $cache;
    }

    /**
     * @param list<array{0:int,1:string,2:int}|string> $tokens
     * @return list<array{0:string,1:int}>
     */
    private function queryCalls(array $tokens): array
    {
        $out = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $t = $tokens[$i];
            if (!is_array($t) || $t[0] !== T_STRING || $t[1] !== 'query') {
                continue;
            }
            $prev = $this->previousSignificant($tokens, $i);
            if (
                $prev === null || !is_array($prev)
                || ($prev[0] !== T_OBJECT_OPERATOR && $prev[0] !== T_NULLSAFE_OBJECT_OPERATOR)
            ) {
                continue;
            }
            $open = $this->nextMeaningfulIndex($tokens, $i);
            if ($open === null || $tokens[$open] !== '(') {
                continue;
            }
            [$sql, $end] = $this->firstArgumentSql($tokens, $open);
            if ($sql !== null) {
                $out[] = [$sql, $tokens[$i][2]];
            }
        }
        return $out;
    }

    /**
     * Glue the first argument's literal fragments; collapse non-literal
     * expressions (constants, calls) to §. Transparent through
     * UpsertSyntax::adapt(). Returns [sql|null, index].
     *
     * @param list<array{0:int,1:string,2:int}|string> $tokens
     */
    private function firstArgumentSql(array $tokens, int $openParen): array
    {
        $depth = 0;
        $buffer = '';
        $sawLiteral = false;
        $count = count($tokens);
        for ($i = $openParen; $i < $count; $i++) {
            $t = $tokens[$i];
            if ($t === '(') {
                $depth++;
                continue;
            }
            if ($t === ')') {
                $depth--;
                if ($depth === 0) {
                    return [$sawLiteral ? $buffer : null, $i];
                }
                continue;
            }
            if ($t === ',' && $depth === 1) {
                return [$sawLiteral ? $buffer : null, $i];
            }
            if (!is_array($t)) {
                continue; // '.', '=' etc. inside argument syntax
            }
            if (in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            if ($t[0] === T_CONSTANT_ENCAPSED_STRING) {
                $buffer .= $this->stringLiteralValue($t[1]);
                $sawLiteral = true;
                continue;
            }
            if ($t[0] === T_ENCAPSED_AND_WHITESPACE) {
                $buffer .= $t[1];
                $sawLiteral = true;
                continue;
            }
            // Interpolated variables inside double-quoted SQL strings.
            // (in_array, not a === chain: PHP 8.5 shifted the T_* enum values,
            // and phpstan's phpVersion-pinned stubs mix 8.3 and 8.5 numbers for
            // different constants in one run — a === chain then "eliminates"
            // 393 via the runtime T_DOC_COMMENT and calls the 8.3-stubbed
            // T_START_HEREDOC === 393 provably false. Set membership carries
            // no numeric-narrowing trail, so the same guard reads clean on
            // both legs. PHP 8.5 wave, 2026-12-27.)
            if (
                in_array(
                    $t[0],
                    [T_VARIABLE, T_STRING, T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_LNUMBER, T_DNUMBER],
                    true
                )
            ) {
                if (str_ends_with($buffer, '§')) {
                    continue;
                }
                $buffer .= '§';
                $sawLiteral = true; // a fragment-only statement still counts
                continue;
            }
            // Heredoc bodies: T_START_HEREDOC/T_END_HEREDOC bookends.
            if (in_array($t[0], [T_START_HEREDOC, T_END_HEREDOC], true)) {
                continue;
            }
            $buffer .= '§';
            $sawLiteral = true;
        }
        return [null, $count - 1];
    }

    /** @param list<array{0:int,1:string,2:int}|string> $tokens */
    private function previousSignificant(array $tokens, int $index): mixed
    {
        for ($i = $index - 1; $i >= 0; $i--) {
            $t = $tokens[$i];
            if (is_array($t) && ($t[0] === T_WHITESPACE || $t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT)) {
                continue;
            }
            return $t;
        }
        return null;
    }

    /** @param list<array{0:int,1:string,2:int}|string> $tokens */
    private function nextMeaningfulIndex(array $tokens, int $index): ?int
    {
        $count = count($tokens);
        for ($i = $index + 1; $i < $count; $i++) {
            $t = $tokens[$i];
            if (is_array($t) && ($t[0] === T_WHITESPACE || $t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT)) {
                continue;
            }
            return $i;
        }
        return null;
    }

    private function stringLiteralValue(string $literal): string
    {
        $quote = $literal[0];
        $inner = substr($literal, 1, -1);
        if ($quote === "'") {
            return str_replace(["\\'", '\\\\'], ["'", '\\'], $inner);
        }
        return stripcslashes($inner);
    }

    /**
     * The statement's INSERT/UPDATE/REPLACE target table (DELETE stamps
     * nothing and is out of scope by the family law).
     */
    private function targetTable(string $sql): ?string
    {
        $plain = $sql;
        if (preg_match('/\bINSERT(?:\s+IGNORE)?\s+INTO\s+([a-z_][a-z0-9_]*)\b/i', $plain, $m) === 1) {
            return strtolower($m[1]);
        }
        if (preg_match('/\b(?:REPLACE\s+INTO|UPDATE)\s+([a-z_][a-z0-9_]*)\b/i', $plain, $m) === 1) {
            return strtolower($m[1]);
        }
        return null;
    }

    /**
     * Right-hand expressions assigned to $column in SET / ON DUPLICATE KEY
     * UPDATE slices only (WHERE comparisons are reads, not writes).
     *
     * @return list<string>
     */
    private function assignmentExpressions(string $sql, string $column): array
    {
        $plain = $sql;
        $out = [];
        // UPDATE … SET <slice> [WHERE …]
        if (preg_match('/\bSET\b(.*?)(\bWHERE\b|$)/is', $plain, $m) === 1) {
            $out = array_merge($out, $this->assignmentsIn($m[1], $column));
        }
        // INSERT … ON DUPLICATE KEY UPDATE <slice>
        if (preg_match('/ON DUPLICATE KEY UPDATE(.*)$/is', $plain, $m) === 1) {
            $out = array_merge($out, $this->assignmentsIn($m[1], $column));
        }
        return $out;
    }

    /** @return list<string> */
    private function assignmentsIn(string $slice, string $column): array
    {
        $out = [];
        $pattern = '/\b' . preg_quote($column, '/') . '\s*=\s*([^,]*)/i';
        if (preg_match_all($pattern, $slice, $m) >= 1) {
            foreach ($m[1] as $expr) {
                $out[] = trim($expr);
            }
        }
        return $out;
    }

    /**
     * The VALUES-tuple expression paired with $column, when the statement is a
     * fully-literal INSERT into $table whose column list and tuple are both
     * parseable (the dynamic batch tuple is handled by its own golden test).
     *
     * @return list<string>
     */
    private function insertTupleSlots(string $sql, string $table, string $column): array
    {
        $plain = $sql;
        $columnRegex = '/\bINSERT(?:\s+IGNORE)?\s+' . preg_quote($table, '/') . '\s*\(([^)]*)\)/i';
        if (preg_match($columnRegex, $plain, $cm) !== 1) {
            return [];
        }
        $valuesPos = stripos($plain, 'VALUES', $cm ? strlen($cm[0]) + 1 : 0);
        if ($valuesPos === false) {
            return [];
        }
        $open = strpos($plain, '(', $valuesPos);
        if ($open === false) {
            return [];
        }
        $depth = 0;
        $tuple = '';
        $len = strlen($plain);
        for ($i = $open; $i < $len; $i++) {
            $ch = $plain[$i];
            if ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth--;
                if ($depth === 0) {
                    break;
                }
            }
            $tuple .= $ch;
        }
        $slots = $this->splitTopLevel($tuple);
        $columns = array_map('trim', explode(',', $cm[1]));
        $index = array_search($column, array_map('strtolower', $columns), true);
        if ($index === false || !isset($slots[$index])) {
            return [];
        }
        return [trim($slots[$index])];
    }

    /** @return list<string> */
    private function splitTopLevel(string $tuple): array
    {
        $parts = [];
        $depth = 0;
        $current = '';
        $len = strlen($tuple);
        for ($i = 0; $i < $len; $i++) {
            $ch = $tuple[$i];
            if ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth--;
            }
            if ($ch === ',' && $depth === 1) {
                $parts[] = $current;
                $current = '';
                continue;
            }
            $current .= $ch;
        }
        $parts[] = substr($current, 1);
        return $parts;
    }

    /**
     * Which clock side an expression belongs to. § markers stand for glued
     * class-constant seams (`…', '" . STATUS . "', NOW(6))…`); they never
     * begin a managed timestamp expression, so the leading-token tests below
     * read true grammar at the slice head.
     */
    private function classify(string $expr): string
    {
        $e = trim($expr);
        $t = ltrim($e, '§ ');
        if ($t === '?') {
            return 'bound';
        }
        if (strcasecmp($t, 'NULL') === 0) {
            return 'null';
        }
        if (strcasecmp($t, 'DEFAULT') === 0) {
            return 'default';
        }
        if (stripos($t, 'new_row.') === 0) {
            return 'new_row';
        }
        if (
            preg_match('/^(NOW\s*\(|DATE_ADD\s*\(\s*NOW\s*\()/i', $t) === 1
            || stripos($e, 'CURRENT_TIMESTAMP') !== false
        ) {
            return 'server';
        }
        return 'other:' . $e;
    }
}

/**
 * src/ of the repository under test, resolved from this file's location.
 */
function srcPath(): string
{
    return dirname(__DIR__, 4) . '/src';
}
