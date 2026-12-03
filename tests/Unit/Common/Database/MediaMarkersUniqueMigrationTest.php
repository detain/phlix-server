<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Common\Database;

use PHPUnit\Framework\TestCase;

/**
 * Static guard for migrations/137_media_markers_unique.sql (finding
 * phlix-server-library-028, step S-server-library-14).
 *
 * Pins the load-bearing properties of the migration text itself, without a
 * database: the unique key exists with the exact identity column list, the
 * twin-collapse pre-pass runs BEFORE the key is added (the key cannot land
 * while any group holds 2+ rows), the redundant plain index is retired only
 * AFTER the key exists, both schema steps are INFORMATION_SCHEMA-guarded and
 * PREPARE-wrapped (replay-safe), and no later migration drops the key. The
 * real-MySQL proofs (fresh apply, replay, twin rejection, upsert-twice) live in
 * tests/Integration/Media/MediaMarkersUniqueMigration137RealDbTest.php.
 *
 * The helper mirrors StreamsItemIndexUniqueMigrationTest (136 family) exactly:
 * comment lines are stripped before matching so the header prose — which quotes
 * the old dead ODKU SQL — can never false-match as an executable statement.
 */
final class MediaMarkersUniqueMigrationTest extends TestCase
{
    private const ADDER = '137_media_markers_unique.sql';
    private const INDEX_NAME = 'uk_media_markers_item_type_start_user';
    private const RETIRED_INDEX = 'idx_media_item_id';

    private function migrationsDir(): string
    {
        return dirname(__DIR__, 4) . '/migrations';
    }

    /** @return list<string> sorted migration basenames */
    private function migrationFiles(): array
    {
        $files = glob($this->migrationsDir() . '/*.sql');
        $names = array_map('basename', is_array($files) ? $files : []);
        sort($names);

        return $names;
    }

    /** The migration text with whole-line comments stripped (executable surface). */
    private function executable(string $basename): string
    {
        $sql = (string) file_get_contents($this->migrationsDir() . '/' . $basename);

        return (string) preg_replace('/^\s*(--|#).*$/m', '', $sql);
    }

    public function test_the_adder_exists_and_sorts_as_number_137(): void
    {
        $files = $this->migrationFiles();
        self::assertContains(self::ADDER, $files);

        $ordinal = (int) explode('_', self::ADDER)[0];
        self::assertSame(137, $ordinal);
        // It ships after the library-12 key it pairs with in the marker story.
        self::assertGreaterThan(136, $ordinal);
    }

    public function test_it_adds_the_unique_key_over_the_full_marker_identity(): void
    {
        $sql = $this->executable(self::ADDER);

        self::assertMatchesRegularExpression(
            '/ALTER TABLE media_markers ADD UNIQUE KEY ' . preg_quote(self::INDEX_NAME, '/')
                . ' \(media_item_id, marker_type, start_time_ms, user_id\)/',
            $sql,
            'user_id must be IN the key: the update arm assigns user_id = new_row.user_id,'
                . ' so a key without it lets a second user clobber the first user\'s marker.'
        );
    }

    public function test_it_collapses_legacy_twins_before_adding_the_key(): void
    {
        $sql = $this->executable(self::ADDER);

        self::assertMatchesRegularExpression(
            '/DELETE dup\s+FROM media_markers dup\s+JOIN media_markers keeper\b.*keeper\.id > dup\.id/s',
            $sql,
            'JOIN-form self-delete (1093-safe) keeping the LARGEST id per group —'
                . ' the most recent save wins, matching upsert\'s last-write-wins contract.'
        );

        $dedupAt = strpos($sql, 'DELETE dup');
        $addAt = strpos($sql, 'ADD UNIQUE KEY');
        self::assertNotFalse($dedupAt);
        self::assertNotFalse($addAt);
        self::assertLessThan($addAt, $dedupAt, 'the key cannot land while any group still holds twins');
    }

    public function test_the_null_user_group_joins_null_safely(): void
    {
        $sql = $this->executable(self::ADDER);

        self::assertMatchesRegularExpression(
            '/keeper\.user_id <=> dup\.user_id/',
            $sql,
            'the scanner writes NULL-user rows; `<=>` collapses their accumulated twins where `=` would not'
        );
    }

    public function test_it_retires_the_plain_index_only_after_the_key_exists(): void
    {
        $sql = $this->executable(self::ADDER);

        $addAt = strpos($sql, 'ADD UNIQUE KEY');
        $dropAt = strpos($sql, 'DROP INDEX ' . self::RETIRED_INDEX);
        self::assertNotFalse($addAt);
        self::assertNotFalse($dropAt, 'the strict left-prefix index must be retired once the key carries it');
        self::assertGreaterThan($addAt, $dropAt);
    }

    public function test_every_schema_step_is_guarded_and_prepare_wrapped(): void
    {
        $sql = $this->executable(self::ADDER);

        $guards = preg_match_all('/INFORMATION_SCHEMA\.STATISTICS/i', $sql);
        self::assertIsInt($guards);
        self::assertGreaterThanOrEqual(2, $guards, 'both the add and the drop must be presence-guarded');

        $prepares = preg_match_all('/PREPARE (\w+) FROM /', $sql, $pm);
        $executes = 0;
        $deallocates = 0;
        foreach (is_array($pm[1]) ? $pm[1] : [] as $name) {
            $executes += preg_match_all('/EXECUTE ' . preg_quote($name, '/') . '\b/', $sql);
            $deallocates += preg_match_all('/DEALLOCATE PREPARE ' . preg_quote($name, '/') . '\b/', $sql);
        }
        self::assertIsInt($prepares);
        self::assertSame($prepares, $executes, 'every prepared statement is executed');
        self::assertSame($prepares, $deallocates, 'every prepared statement is deallocated');
    }

    public function test_no_later_migration_drops_the_key_or_revives_the_retired_index(): void
    {
        $files = $this->migrationFiles();
        $position = array_search(self::ADDER, $files, true);
        self::assertIsInt($position);

        foreach (array_slice($files, $position + 1) as $later) {
            $sql = $this->executable($later);
            self::assertDoesNotMatchRegularExpression(
                '/DROP\s+(UNIQUE\s+)?INDEX\s+' . preg_quote(self::INDEX_NAME, '/') . '/i',
                $sql,
                self::ADDER . ' must not be silently undone by ' . $later
            );
        }
    }
}
