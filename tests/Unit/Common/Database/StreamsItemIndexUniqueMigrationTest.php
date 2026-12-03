<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Common\Database;

use PHPUnit\Framework\TestCase;

/**
 * Static guard over migration 136's ownership of
 * `UNIQUE KEY uk_media_streams_item_index (media_item_id, stream_index)`.
 *
 * THE DEFECT THIS LOCKS SHUT (finding phlix-server-library-025). media_streams
 * shipped in migration 001 with only a plain `idx_media_item` index, so
 * `ItemRepository::addExternalSubtitleStream()`'s SELECT MAX(stream_index)+1
 * probe immediately before its INSERT had no database-enforced contract: two
 * concurrent adds read the same next index and both inserted, leaving twin
 * subtitle rows at one position with no way for the reader to prefer either.
 * The repository now retries around a real 1062 — but only once THIS key
 * exists. These assertions keep the key in the chain, in the right order, and
 * never dropped again.
 *
 * Deliberately static (no DB) so every CI job runs it; the real-schema
 * counterpart is {@see \Phlix\Tests\Integration\Media\StreamsItemIndexUniquePresentTest}.
 *
 * Every "what the migration DOES" assertion goes through executable() — the
 * header prose quotes the same statements a raw-text match would find (same
 * S156 lesson PathHashUniqueIndexMigrationTest records).
 */
final class StreamsItemIndexUniqueMigrationTest extends TestCase
{
    private const INDEX_NAME = 'uk_media_streams_item_index';

    /** The migration that adds the unique key. */
    private const ADDER = '136_media_streams_item_index_unique.sql';

    /** The plain left-prefix index the adder retires — AFTER adding the key. */
    private const RETIRED_INDEX = 'idx_media_item';

    private static function migrationsDir(): string
    {
        return dirname(__DIR__, 4) . '/migrations';
    }

    /**
     * Every `*.sql` migration basename in the runner's own order.
     *
     * @return list<string>
     */
    private static function migrationFiles(): array
    {
        $files = glob(self::migrationsDir() . '/*.sql');
        self::assertIsArray($files, 'migrations/*.sql must be readable');
        sort($files);

        return array_values(array_map('basename', $files));
    }

    private static function read(string $basename): string
    {
        $sql = file_get_contents(self::migrationsDir() . '/' . $basename);
        self::assertIsString($sql, $basename . ' must be readable');

        return $sql;
    }

    /**
     * Strip full-line `--`/`#` comments, leaving only executable SQL.
     */
    private static function executable(string $sql): string
    {
        return preg_replace('/^\s*(--|#).*$/m', '', $sql) ?? $sql;
    }

    public function test_the_migration_exists_and_sorts_into_the_chain(): void
    {
        $files = self::migrationFiles();
        $this->assertContains(self::ADDER, $files);
        $this->assertSame(136, (int) explode('_', self::ADDER)[0]);
    }

    public function test_it_adds_the_unique_key_over_item_and_stream_index(): void
    {
        $sql = self::executable(self::read(self::ADDER));

        $this->assertMatchesRegularExpression(
            '/ALTER TABLE media_streams ADD UNIQUE KEY ' . self::INDEX_NAME . ' \(media_item_id, stream_index\)/',
            $sql,
            'the executed body must carry the unique key over exactly (media_item_id, stream_index)'
        );
    }

    public function test_it_collapses_legacy_twins_before_adding_the_key(): void
    {
        $sql = self::executable(self::read(self::ADDER));

        // The survivor rule must be the deterministic minimum-id one; any other
        // tiebreak makes replays non-idempotent.
        $this->assertMatchesRegularExpression(
            '/DELETE\s+dup\s+FROM\s+media_streams\s+dup\s+JOIN\s+media_streams\s+keeper.*keeper\.id\s*<\s*dup\.id/s',
            $sql,
            'dedup pre-pass keeps the smallest id per (media_item_id, stream_index) group'
        );

        $dedup = strpos($sql, 'DELETE dup');
        $add = strpos($sql, 'ADD UNIQUE KEY');
        $this->assertIsInt($dedup);
        $this->assertIsInt($add);
        $this->assertLessThan($add, $dedup, 'twins must be gone before the key can be built');
    }

    public function test_it_retires_the_plain_index_only_after_the_unique_key_lands(): void
    {
        $sql = self::executable(self::read(self::ADDER));

        $add = strpos($sql, 'ADD UNIQUE KEY');
        $drop = strpos($sql, 'DROP INDEX ' . self::RETIRED_INDEX);
        $this->assertIsInt($add);
        $this->assertIsInt($drop, 'the strict left prefix must be retired, not kept as dead weight');
        $this->assertGreaterThan(
            $add,
            $drop,
            'media_item_id is FK-backed: MySQL 1553 refuses dropping the only supporting index, '
            . 'so the DROP must follow the ADD whose leftmost prefix takes over'
        );
    }

    public function test_every_schema_step_is_behind_an_information_schema_guard(): void
    {
        $sql = self::executable(self::read(self::ADDER));

        $guards = preg_match_all('/INFORMATION_SCHEMA\.STATISTICS/', $sql);
        $this->assertGreaterThanOrEqual(2, (int) $guards, 'ADD and DROP each get their own replay guard');

        $prepares = preg_match_all('/PREPARE \w+ FROM/', (string) $sql);
        $executes = preg_match_all('/EXECUTE \w+/', (string) $sql);
        $frees = preg_match_all('/DEALLOCATE PREPARE \w+/', (string) $sql);
        $this->assertSame((int) $prepares, (int) $executes);
        $this->assertSame((int) $executes, (int) $frees);
    }

    public function test_no_later_migration_drops_the_unique_key_again(): void
    {
        $files = self::migrationFiles();
        $position = array_search(self::ADDER, $files, true);
        $this->assertIsInt($position);

        foreach (array_slice($files, $position + 1) as $later) {
            $this->assertDoesNotMatchRegularExpression(
                '/DROP\s+(UNIQUE\s+)?INDEX\s+' . self::INDEX_NAME . '/i',
                self::executable(self::read($later)),
                $later . ' drops ' . self::INDEX_NAME . ' after ' . self::ADDER
            );
        }
    }
}
