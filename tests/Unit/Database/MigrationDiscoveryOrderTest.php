<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Database;

use Phlix\Common\Database\MigrationRunner;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * S-server-platform-18 — the migration-discovery guard.
 *
 * Findings phlix-server-platform-032 / -033 asked for an executable pin of
 * what until now was prose: the runner's `glob('*.sql') + sort()` IS the
 * whole chain-membership and ordering law. Pinned here, against today's
 * shipped set (135 `.sql` files, max ordinal 133):
 *
 *  - Determinism: discovery equals a second, independent run and equals a
 *    manual `sort()` — application order is a pure function of filenames,
 *    never of readdir luck or stat times.
 *  - Width law: every ordinal is exactly three zero-padded digits with one
 *    documented letter suffix (`012a`). 1000 is a hard ceiling, not a
 *    warning: a fourth digit would silently sort `1000_…` BEFORE `999_…`;
 *    lexicographic equals numeric only at fixed width (docs/data-model.md).
 *  - Intra-pair order: shared prefixes resolve by description text. Today's
 *    three same-prefix pairs (`003`, `004`, `062`) are pinned by member
 *    sequence AND by a per-member content anchor — the pair-disjoint token
 *    that lets a swapped pair be seen even though the name set survives —
 *    and the `012_`/`012a` adjacency is pinned on the ASCII
 *    `_`(0x5F)-before-`a`(0x61) fact.
 *  - Chain membership: nothing non-`.sql` is ever discovered, even wearing a
 *    migration-style ordinal. The three `.php` operator scripts
 *    (`080_backfill_missing_profiles.php`, `cleanup_072.php`,
 *    `cleanup_090.php`) are the enumerated, intentional residents — they
 *    STAY in `migrations/` per the S-platform-18 adjudication (moving them
 *    to `scripts/` would drag hand-run diagnostics into the phpstan/psalm
 *    `[src, scripts]` corpus and hollow out S-platform-25's lint-corpus
 *    design), named verbatim by that step's workflow comment, which the
 *    residency pin below cross-checks.
 *  - Single implementation: `bin/phlix` and `scripts/run-migrations.php`
 *    route through `MigrationRunner` and neither re-implements the glob.
 *  - Checksum neutrality: `checksum()` drops full-line `--`/`#` comments and
 *    right-trims surviving lines, so a prose-only header edit in a shipped
 *    migration cannot trigger the ledger divergence re-apply — while an
 *    inline comment trailing a SQL line can. Proven on the REAL 085 file
 *    (whose pre-reword text this test reconstructs by substitution, pinning
 *    that S-platform-18's reword left every migrated database's ledger
 *    match intact) and in both directions on a synthetic file.
 *
 * Acceptance mutation proof, in-test and CI-resident:
 * `testThePairPinBitesOnSwappedIntraPairBasenames` builds a fixture copy of
 * the real set, swaps the two `003` basenames between their contents, and
 * shows the anchored predicate reddens on exactly those two files — then
 * re-spells one member and shows the name-sequence pin moves too. Same
 * negative-fuzz style as tests/Unit/Support/StaticAnalysisScopeTest.php's
 * `testTheLintStepPinsBiteOnNarrowingMutants`.
 *
 * Rotation duties (the S-platform-25 floor law): shipping a new migration
 * rotates MAX_ORDINAL_FLOOR in the same commit — ordinary; a NEW shared
 * prefix, letter suffix, non-`.sql` resident, or second discovery
 * implementation is an architecture change that must update this file and
 * docs/data-model.md together, never silently.
 */
final class MigrationDiscoveryOrderTest extends TestCase
{
    /** @var list<string> scratch fixture dirs, torn down even on failure */
    private array $fixtureDirs = [];

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->fixtureDirs as $dir) {
            self::removeFixtureContents($dir);
        }
        $this->fixtureDirs = [];
        parent::tearDown();
    }

    /** Shipped migrations directory, resolved from the repository root. */
    private const MIGRATIONS_DIR = __DIR__ . '/../../../migrations';

    /** The coding-standards workflow naming the operator scripts. */
    private const WORKFLOW_FILE = __DIR__ . '/../../../.github/workflows/coding-standards.yml';

    /** `bin/phlix` console entrypoint. */
    private const BIN_PHLIX = __DIR__ . '/../../../bin/phlix';

    /** The runner-facing shell script. */
    private const RUN_SCRIPT = __DIR__ . '/../../../scripts/run-migrations.php';

    /**
     * Operator-run `.php` scripts that intentionally live inside the
     * migrations directory, invisible to the `*.sql` glob (findings
     * M-SERVER-17 / phlix-server-platform-054; named by the S-platform-25
     * `php -l` CI step).
     */
    private const OPERATOR_PHP_SCRIPTS = [
        '080_backfill_missing_profiles.php',
        'cleanup_072.php',
        'cleanup_090.php',
    ];

    /**
     * Today's prefixes shared by more than one `.sql` file. Each member is
     * `[basename, content-anchor]` in application (full-name lexicographic)
     * order. Anchors are pair-disjoint (no anchor appears in the sibling
     * member's content — verified at authoring), so exchanging two
     * members' names keeps the name set identical yet trips the anchors:
     * that is what makes a silent intra-pair swap visible.
     */
    private const SAME_PREFIX_PAIRS = [
        '003' => [
            ['003_marker_columns.sql', 'intro_start_seconds'],
            ['003_plugins.sql', 'CREATE TABLE IF NOT EXISTS plugins'],
        ],
        '004' => [
            ['004_admin_user_flag.sql', 'is_admin'],
            ['004_smart_playlists.sql', 'CREATE TABLE IF NOT EXISTS smart_playlists'],
        ],
        '062' => [
            ['062_profile_tags.sql', 'profile_tags'],
            ['062_user_recommendations.sql', 'user_recommendations'],
        ],
    ];

    /** The only letter-suffixed ordinal, with its two lexicographic neighbours. */
    private const LETTER_SUFFIX = ['012_audiobook_progress.sql', '012a_livetv_recordings.sql', '013_livetv_dvr.sql'];

    /**
     * Maximum numeric ordinal the width law admits. At 1000 the
     * lexicographic/numeric equivalence breaks for the whole tree, so this
     * is a stop-the-line ceiling, not a to-do.
     */
    private const WIDTH_CEILING = 1000;

    /**
     * Highest ordinal shipped today. Rotating this UP in the commit that
     * adds a migration is the ordinary duty (same law as the
     * static-analysis floors); rotating it DOWN means files left the chain.
     */
    private const MAX_ORDINAL_FLOOR = 133;

    /** @return list<string> absolute paths, in discovery order */
    private static function discoverIn(string $dir): array
    {
        $runner = new MigrationRunner(
            static fn (): never => throw new \LogicException('discovery must never touch the database'),
            $dir
        );
        $method = new ReflectionMethod($runner, 'discoverMigrationFiles');

        /** @var list<string> $files */
        $files = $method->invoke($runner);

        return $files;
    }

    /** @param list<string> $paths @return list<string> */
    private static function basenames(array $paths): array
    {
        return array_map('basename', $paths);
    }

    /** @return list<string> discovered basenames of the shipped chain */
    private static function chain(): array
    {
        return self::basenames(self::discoverIn(self::MIGRATIONS_DIR));
    }

    public function testTheRealChainIsDiscoveredDeterministically(): void
    {
        $first = self::chain();
        $second = self::chain();

        self::assertSame(
            $first,
            $second,
            'two discoveries of the same directory must yield the same order — '
            . 'application order cannot depend on readdir luck'
        );
        self::assertNotEmpty($first, 'the shipped chain must never discover empty');

        $manual = $first;
        sort($manual);
        self::assertSame(
            $manual,
            $first,
            'discovery order must be plain sort() over the set; this guard '
            . 'computes expected order the same way, so a runner change to '
            . 'any other order reddens both sides at once'
        );
    }

    public function testEveryOrdinalIsZeroPaddedThreeDigitsWithTheDocumentedSuffixOnly(): void
    {
        $suffixes = [];
        $maxOrdinal = 0;
        foreach (self::chain() as $name) {
            self::assertMatchesRegularExpression(
                '/^\d{3}[a-z]?_[a-z0-9_]+\.sql$/',
                $name,
                "migration '{$name}' breaks the NNN[_a]_snake_case width law: "
                . 'a fourth digit or an unpadded prefix sorts lexicographically '
                . 'against the 2xx-9xx files (1000_ lands ahead of 999_), and '
                . 'anything outside lowercase after the separator re-orders '
                . 'the chain (see docs/data-model.md)'
            );
            $suffixes[] = $name[3] === '_' ? '' : $name[3];
            $maxOrdinal = max($maxOrdinal, (int) substr($name, 0, 3));
        }

        self::assertSame(
            ['a'],
            array_values(array_unique(array_filter($suffixes, static fn (string $c): bool => $c !== ''))),
            "the shipped tree's only letter suffix is the documented 012a; a "
            . 'new suffixed prefix must be added to this pin and the '
            . 'convention prose in docs/data-model.md in the same commit'
        );
        self::assertGreaterThanOrEqual(
            self::MAX_ORDINAL_FLOOR,
            $maxOrdinal,
            'the top ordinal moved below the recorded floor — files left the '
            . 'chain, which breaks replay on fresh databases; re-derive from '
            . 'git history before rotating this pin'
        );
        self::assertLessThan(
            self::WIDTH_CEILING,
            $maxOrdinal,
            'a four-digit ordinal entered the chain: lexicographic order is '
            . 'no longer numeric order and every application-order pin in '
            . 'this tree becomes a lie — stop, do not re-pad'
        );
    }

    public function testIntraPairSequenceAndContentAnchorsHold(): void
    {
        $discovered = self::chain();
        foreach (self::SAME_PREFIX_PAIRS as $prefix => $members) {
            $seen = array_values(array_filter(
                $discovered,
                static fn (string $n): bool => str_starts_with($n, $prefix)
            ));

            self::assertSame(
                array_map(static fn (array $m): string => $m[0], $members),
                $seen,
                "the '{$prefix}' prefix applies in exactly this member order "
                . '(full-filename lexicographic); re-spelling a member into a '
                . 'different order, or adding a third member to a pinned '
                . 'prefix, must update this pin AND the docs/data-model.md '
                . 'prose in the same commit'
            );

            self::assertSame(
                [],
                self::anchoredOrderViolations($prefix, self::MIGRATIONS_DIR),
                "a member of the '{$prefix}' pair no longer carries the "
                . 'anchor its name implies — either content moved under the '
                . 'wrong name (a swapped pair) or the schema drifted; '
                . 're-derive anchors from the DDL, never just re-point them'
            );
        }
    }

    public function testTheLetterSuffixLandsBetweenItsNeighbours(): void
    {
        $discovered = self::chain();
        [$plain, $letter, $next] = self::LETTER_SUFFIX;
        $at = array_search($plain, $discovered, true);
        self::assertIsInt($at, "{$plain} left the chain; re-derive this adjacency pin from history");
        self::assertSame(
            [$plain, $letter, $next],
            array_slice($discovered, $at, 3),
            '012_ must apply before 012a, before 013_: underscore (0x5F) sorts '
            . 'before lowercase letters (a = 0x61), so the legacy letter '
            . 'suffix lands between its neighbours — the exact lexicographic '
            . 'detail docs/data-model.md promises operators'
        );
    }

    public function testOnlySqlJoinsTheChainAndTheOperatorScriptsAreTheEnumeratedResidents(): void
    {
        $discovered = self::chain();
        foreach ($discovered as $name) {
            self::assertStringEndsWith('.sql', $name, 'only .sql basenames can join the chain');
        }

        $all = scandir(self::MIGRATIONS_DIR);
        self::assertIsArray($all);
        $nonSql = array_values(array_filter(
            $all,
            static fn (string $n): bool => !str_starts_with($n, '.') && !str_ends_with($n, '.sql')
        ));
        sort($nonSql);
        $expected = self::OPERATOR_PHP_SCRIPTS;
        sort($expected);
        self::assertSame(
            $expected,
            $nonSql,
            'the non-.sql residents of migrations/ are exactly the three '
            . 'operator-run .php diagnostics (M-SERVER-17 / platform-054), '
            . 'invisible to migrate by design and linted by the '
            . 'S-platform-25 CI step; a new resident must be enumerated AND '
            . 'named in the workflow comment in the same commit — a stray '
            . '.php wearing a migration ordinal would never actually apply'
        );

        self::arrayNotContainsAny($expected, $discovered, 'an operator .php script became chain-visible: the '
            . '*.sql-only glob law broke — this is the runner, not the pin');

        // Residency AND runner-invisibility are both part of today's truth:
        // S-platform-18 adjudicated the three scripts STAY in migrations/
        // (a move to scripts/ would drop them from the `find migrations
        // -name '*.php'` lint corpus and falsify the workflow comment that
        // names them). If any of the three ever moves, this cross-check is
        // the honest place that decision gets recorded — all three sides in
        // one commit or none.
        $workflow = file_get_contents(self::WORKFLOW_FILE);
        self::assertIsString($workflow, 'the coding-standards workflow must be readable for the residency pin');
        foreach (self::OPERATOR_PHP_SCRIPTS as $script) {
            self::assertStringContainsString(
                $script,
                $workflow,
                "'{$script}' is no longer named by the CI lint step — "
                . 'relocating it must update the workflow, this pin, and the '
                . 'docs/data-model.md adjudication together, never just the '
                . 'filesystem'
            );
        }
    }

    public function testBothOperatorPathsDelegateAndNeverReGlob(): void
    {
        foreach ([self::BIN_PHLIX, self::RUN_SCRIPT] as $path) {
            $body = file_get_contents($path);
            self::assertIsString($body, "the migration entrypoint {$path} must be readable");
            self::assertStringContainsString(
                'MigrationRunner',
                $body,
                basename($path) . ' no longer routes through MigrationRunner — '
                . 'one discovery implementation is the whole point'
            );
            self::assertStringNotContainsString(
                'glob(',
                $body,
                basename($path) . ' calls glob() itself: a second discovery '
                . 'implementation has been born next to the runner and will '
                . 'drift from it — delegate instead'
            );
        }
    }

    public function testWholeLineCommentsAreChecksumNeutralButInlineOnesAreNot(): void
    {
        $checksum = new ReflectionMethod(MigrationRunner::class, 'checksum');
        $current = file_get_contents(self::MIGRATIONS_DIR . '/085_rate_limit_buckets.sql');
        self::assertIsString($current);

        // S-platform-18 reworded 085's false '(no tracking table)' header to
        // ledger truth. Whole-line `--` comments never enter the hash, so a
        // database whose schema_migrations row was recorded against the OLD
        // file still matches the NEW file: the reword must not schedule a
        // divergence WARNING + re-apply of 085 anywhere. Reconstructing the
        // pre-reword text here also pins the exact shipped wording.
        $newBlock = implode("\n", [
            '-- Uses CREATE TABLE IF NOT EXISTS so a replay stays harmless: the ledger in',
            '-- schema_migrations (SV-4.9, migration 076) normally SKIPS this file outright',
            '-- — a recorded file whose checksum matches is not re-applied at all — and it',
            '-- re-applies the file only when never recorded or checksum-diverged, where',
            "-- the IF NOT EXISTS form plus the runner's downgrade of duplicate-table/",
            '-- column/key errors to idempotent notes is what keeps that replay safe.',
            '-- (The "(no tracking table)" claim this header once carried was false — the',
            '-- ledger predates it; see the numbering law in docs/data-model.md.)',
        ]);
        $oldBlock = implode("\n", [
            '-- Uses CREATE TABLE IF NOT EXISTS so it is safe to re-run: the MigrationRunner',
            '-- applies all migrations every time (no tracking table) and downgrades',
            '-- duplicate-table/column/key errors to idempotent notes.',
        ]);
        self::assertStringContainsString(
            $newBlock,
            $current,
            'the shipped 085 header no longer carries the block this checksum-'
            . 'neutrality pin was authored against — re-derive BOTH sides from '
            . 'git history (git show HEAD~1 or the S-platform-18 commit); do '
            . 'not just re-point the expected string'
        );
        $preword = str_replace($newBlock, $oldBlock, $current);
        self::assertNotSame($current, $preword, 'the pre-reword reconstruction must actually bite');
        self::assertStringNotContainsString(
            'no tracking table) and downgrades',
            $current,
            'the false claim must be GONE from the shipped 085 header (the '
            . 'phrase above is its old wording; docs/data-model.md carries '
            . 'the truth-side statement the acceptance grep looks for)'
        );

        self::assertSame(
            $checksum->invoke(null, $preword),
            $checksum->invoke(null, $current),
            'the 085 header reword must be CHECKSUM-NEUTRAL: whole-line '
            . 'comments are dropped by checksum(), so prose cannot trigger '
            . 'the ledger divergence path. Red here means the reword moved '
            . 'SQL lines (or the drop rule moved) and every already-migrated '
            . 'database would silently re-apply 085 on the next run'
        );

        $synthetic = "-- Migration: 000_test.sql\nCREATE TABLE t (id INT);\n";
        self::assertSame(
            $checksum->invoke(null, $synthetic),
            $checksum->invoke(null, $synthetic . "-- a comment added after shipping\n"),
            'appending a full-line comment to a shipped migration must not '
            . 'move its checksum (the rule every prose fix in migrations/ relies on)'
        );
        $inlined = str_replace("CREATE TABLE t (id INT);\n", "CREATE TABLE t (id INT); -- marker\n", $synthetic);
        self::assertNotSame(
            $checksum->invoke(null, $synthetic),
            $checksum->invoke(null, $inlined),
            'an inline comment trailing a SQL line DOES hash — shipping text '
            . 'onto code lines is a SQL-side edit and must be treated as one'
        );
    }

    /**
     * Psalm parses the first token of an `@return` tag as the type, so the
     * prose form '@return null when the lock is held ...' (blame 87dc2045)
     * overrode acquireMigrationLock's native ?string with literal `null` —
     * five InvalidReturn* errors shipped onto master past that lane's own
     * gate. S-platform-18 repaired the docblock; this pin keeps the repair
     * — and the shape that broke — permanently visible to the suite.
     */
    public function testTheAdvisoryLockReturnDocblockStaysPsalmParsable(): void
    {
        $source = (string) file_get_contents(
            dirname(__DIR__, 3) . '/src/Common/Database/MigrationRunner.php'
        );

        self::assertStringNotContainsString(
            '@return null when',
            $source,
            'the literal-null prose @return is back: Psalm reads `null` as '
            . 'the declared return type and every refusal-string return in '
            . 'acquireMigrationLock becomes an InvalidReturnStatement error '
            . 'in CI — write `@return ?string ...` (type first, prose after)'
        );
        self::assertMatchesRegularExpression(
            '/@return \?string null when the lock is held/',
            $source,
            'acquireMigrationLock must document its contract with a type-'
            . 'first @return ?string — rotate this pin only together with '
            . 'an intentional contract change'
        );
    }

    /**
     * The predicate the acceptance mutation targets, shared by the real-tree
     * test above and the swap fuzz below — no parallel logic to drift.
     *
     * @return list<string> member names whose content no longer carries the
     *                      anchor their name implies
     */
    private static function anchoredOrderViolations(string $prefix, string $dir): array
    {
        $violations = [];
        foreach (self::SAME_PREFIX_PAIRS[$prefix] as [$name, $anchor]) {
            $body = @file_get_contents($dir . '/' . $name);
            if ($body === false || !str_contains($body, $anchor)) {
                $violations[] = $name;
            }
        }

        return $violations;
    }

    /**
     * Copy the real chain (names AND contents) into a scratch fixture, then
     * apply `$overrides` (name => content).
     *
     * @param array<string,string> $overrides
     */
    private function fixtureCopy(array $overrides, string $tag): string
    {
        $dir = sys_get_temp_dir() . '/phlix_migrp_' . $tag . '_' . bin2hex(random_bytes(5));
        self::assertNotFalse(mkdir($dir, 0o700, true));
        $this->fixtureDirs[] = $dir;
        foreach (self::chain() as $name) {
            file_put_contents($dir . '/' . $name, file_get_contents(self::MIGRATIONS_DIR . '/' . $name));
        }
        foreach ($overrides as $name => $content) {
            file_put_contents($dir . '/' . $name, $content);
        }

        return $dir;
    }

    private static function removeFixtureContents(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $f) {
            if ($f !== '.' && $f !== '..') {
                self::assertNotFalse(unlink($dir . '/' . $f));
            }
        }
        self::assertNotFalse(rmdir($dir));
    }

    public function testThePairPinBitesOnSwappedIntraPairBasenames(): void
    {
        // The acceptance mutation: swap the two `003` basenames — each file
        // now sits under the OTHER member's name, exactly what a bad manual
        // replay or a careless `git mv` pair produces. The name set (and
        // sort order) survives, so only the anchor-aware predicate sees it;
        // that disjointness is the design, and this is its proof.
        $marker = file_get_contents(self::MIGRATIONS_DIR . '/003_marker_columns.sql');
        $plugins = file_get_contents(self::MIGRATIONS_DIR . '/003_plugins.sql');
        self::assertIsString($marker);
        self::assertIsString($plugins);

        $swapped = self::fixtureCopy([
            '003_marker_columns.sql' => $plugins,
            '003_plugins.sql' => $marker,
        ], 'swap003');
        self::assertSame(
            ['003_marker_columns.sql', '003_plugins.sql'],
            self::anchoredOrderViolations('003', $swapped),
            'swapping two intra-pair basenames must redden exactly those two '
            . 'files under the anchored predicate — a pin that stays green '
            . 'here cannot see a swapped pair at all'
        );
        self::assertSame(
            [],
            self::anchoredOrderViolations('003', self::MIGRATIONS_DIR),
            'the real tree must be clean under the same predicate (guards '
            . 'against a fuzz that bites everything and thus nothing)'
        );
        unset($this->fixtureDirs[array_search($swapped, $this->fixtureDirs, true)]);
        self::removeFixtureContents($swapped);

        // Belt: when the swap is done by RENAMING (a member re-spelled into
        // the other's slot), the anchor-blind name-sequence pin must move —
        // the two guards cover the two ways a pair can be shuffled.
        $renamed = self::fixtureCopy(['003_plugins_columns.sql' => $marker], 'spell003');
        self::assertNotFalse(unlink($renamed . '/003_marker_columns.sql'));
        $seen = array_values(array_filter(
            self::basenames(self::discoverIn($renamed)),
            static fn (string $n): bool => str_starts_with($n, '003_')
        ));
        self::assertNotSame(
            ['003_marker_columns.sql', '003_plugins.sql'],
            $seen,
            're-spelling one member of a pinned pair must visibly change the '
            . 'applied sequence — the order pin depends on it'
        );
        unset($this->fixtureDirs[array_search($renamed, $this->fixtureDirs, true)]);
        self::removeFixtureContents($renamed);
    }

    public function testANonSqlResidentNeverJoinsTheChain(): void
    {
        // Membership half of the same law: even wearing a migration-style
        // ordinal, a `.php` in the directory cannot displace or join the
        // `.sql` chain — the fixture carries `099_ghost.php` and `131`'s
        // slot stays the last ordinal, the last file a .sql.
        $dir = self::fixtureCopy(['099_ghost.php' => "<?php\n"], 'ghost099');
        $basenames = self::basenames(self::discoverIn($dir));
        self::assertNotContains('099_ghost.php', $basenames);
        self::assertSame(
            self::chain(),
            $basenames,
            'adding a .php resident changed what migrate discovers: the '
            . '*.sql-only glob is the only membership rule and must stay so'
        );
        unset($this->fixtureDirs[array_search($dir, $this->fixtureDirs, true)]);
        self::removeFixtureContents($dir);
    }

    /**
     * @param list<string> $haystack
     * @param list<string> $needles
     */
    private static function arrayNotContainsAny(array $needles, array $haystack, string $message): void
    {
        self::assertSame([], array_values(array_intersect($needles, $haystack)), $message);
    }
}
