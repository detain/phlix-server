<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media;

use Phlix\Media\Marker;
use Phlix\Media\MarkerService;
use Phlix\Media\MarkerType;
use Phlix\Shared\Database\UpsertSyntax;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Workerman\MySQL\Connection;

/**
 * Statement-shape guard for Phlix\Media\MarkerService::upsert() (finding
 * phlix-server-library-028, step S-server-library-14).
 *
 * The service's ON DUPLICATE KEY UPDATE clause was dead syntax until migration
 * 137 gave media_markers a real unique key (the AUTO_INCREMENT primary never
 * collides, so every re-save APPENDED a twin). This file pins the two halves
 * the DB-enforced contract now depends on:
 *
 *  1. the INSERT statement stays byte-shape in the adopted row-alias grammar
 *     (it is a member of the UpsertSyntaxAdoptionTest corpus — the fix lives
 *     in the schema and the read-back, not in the grammar);
 *  2. the read-back selects the survivor by the 137 identity tuple
 *     (media_item_id, marker_type, start_time_ms, user_id <=> ?) with ORDER BY
 *     id DESC LIMIT 1 — never via lastInsertId(), which MySQL does not define
 *     on the ODKU update path (the pre-generated auto-increment is discarded),
 *     so the old `WHERE id = ?` read-back threw on the second save.
 *
 * The end-to-end twin proofs (upsert twice -> exactly one row) need real
 * MySQL and live in tests/Integration/Media/
 * MediaMarkersUniqueMigration137RealDbTest.php.
 */
final class MarkerServiceSqlTest extends TestCase
{
    /** @var list<array{sql: string, params: array<int, mixed>}> */
    private array $queries = [];

    private Connection&MockObject $db;

    /**
     * One hydrated read-back row exactly as the service's key SELECT must be
     * able to hand it back for upsert() to complete on both the insert and the
     * update path.
     *
     * @return array<string, mixed>
     */
    private static function survivorRow(int $id = 7): array
    {
        return [
            'id' => $id,
            'media_item_id' => 'item-1',
            'marker_type' => 'intro',
            'start_time_ms' => 1000,
            'end_time_ms' => 2000,
            'label' => 'Label',
            'user_id' => 'user-1',
            'thumbnail_path' => null,
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ];
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->queries = [];
        // Deterministic dialect independent of any other test's detect() call.
        UpsertSyntax::reset();

        $this->db = $this->recordingConnection(
            static fn(string $sql): array => str_contains($sql, 'ORDER BY id DESC') ? [self::survivorRow()] : [],
            forbidLastInsertId: true,
        );
    }

    #[\Override]
    protected function tearDown(): void
    {
        UpsertSyntax::reset();
        parent::tearDown();
    }

    /**
     * A mock Connection that records every query; $resolver receives the SQL and
     * returns the rows the call should yield.
     *
     * @param callable(string): list<array<string, mixed>> $resolver
     * @param string|int|null $insertId value for lastInsertId()
     * @param bool $forbidLastInsertId regression arm: upsert() must not read it
     */
    private function recordingConnection(callable $resolver, string|int|null $insertId = null, bool $forbidLastInsertId = false): Connection&MockObject
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql, array $params = []) use ($resolver): array {
            $this->queries[] = ['sql' => $sql, 'params' => $params];

            return $resolver($sql);
        });
        if ($forbidLastInsertId) {
            $db->expects(self::never())->method('lastInsertId');
        } elseif ($insertId !== null) {
            $db->method('lastInsertId')->willReturn((string) $insertId);
        }

        return $db;
    }

    /** @return array{sql: string, params: array<int, mixed>} */
    private function insertCall(): array
    {
        foreach ($this->queries as $call) {
            if (stripos($call['sql'], 'INSERT INTO media_markers') !== false) {
                return $call;
            }
        }
        self::fail('upsert() never issued the media_markers INSERT');
    }

    /** @return array{sql: string, params: array<int, mixed>} */
    private function readBackCall(): array
    {
        foreach ($this->queries as $call) {
            if (str_contains($call['sql'], 'SELECT * FROM media_markers')) {
                return $call;
            }
        }
        self::fail('upsert() never issued the survivor read-back SELECT');
    }

    public function test_upsert_targets_the_marker_identity_with_the_duplicate_key_update(): void
    {
        (new MarkerService($this->db))->upsert('item-1', MarkerType::Intro, 1000, 2000, 'Label', 'user-1', '/t.jpg');

        $sql = $this->insertCall()['sql'];

        self::assertStringContainsString('ON DUPLICATE KEY UPDATE', $sql, 'the clause the 137 unique key now makes live');
        self::assertStringContainsString('AS new_row', $sql);
        self::assertStringContainsString('(media_item_id, marker_type, start_time_ms, end_time_ms, label, user_id, thumbnail_path)', $sql);
        self::assertStringContainsString('label = new_row.label', $sql);
        self::assertStringContainsString('user_id = new_row.user_id', $sql);
        self::assertStringContainsString('thumbnail_path = new_row.thumbnail_path', $sql);
    }

    public function test_read_back_selects_the_survivor_by_the_unique_key_not_last_insert_id(): void
    {
        (new MarkerService($this->db))->upsert('item-1', MarkerType::Intro, 1000, 2000, 'Label', 'user-1');

        $call = $this->readBackCall();

        self::assertMatchesRegularExpression(
            '/WHERE media_item_id = \? AND marker_type = \? AND start_time_ms = \? AND user_id <=> \?/',
            $call['sql'],
            'every key leg must be bound, and user_id compared NULL-safely so the exempt '
                . 'scanner rows still round-trip their own newest row'
        );
        self::assertMatchesRegularExpression('/ORDER BY id DESC LIMIT 1/', $call['sql']);
        self::assertSame(['item-1', 'intro', 1000, 'user-1'], $call['params']);
        // Regression arm: MySQL discards the auto-increment on the ODKU update
        // path, so any read-back keyed on lastInsertId() is the old bug.
    }

    public function test_params_are_bound_in_column_order(): void
    {
        (new MarkerService($this->db))->upsert('item-1', MarkerType::Intro, 1000, 2000, 'Label', 'user-1', '/t.jpg');

        self::assertSame(
            ['item-1', 'intro', 1000, 2000, 'Label', 'user-1', '/t.jpg'],
            $this->insertCall()['params']
        );
    }

    public function test_the_mariadb_values_dialect_rewriting_keeps_the_grammar_pair(): void
    {
        (new MarkerService($this->db))->upsert('item-1', MarkerType::Intro, 1000, 2000, 'Label', 'user-1');

        $rewritten = UpsertSyntax::rewrite($this->insertCall()['sql'], false);

        self::assertStringNotContainsString('new_row', $rewritten);
        self::assertStringNotContainsString(' AS ', $rewritten);
        self::assertStringContainsString('ON DUPLICATE KEY UPDATE', $rewritten);
        self::assertStringContainsString('label = VALUES(label)', $rewritten);
        self::assertStringContainsString('user_id = VALUES(user_id)', $rewritten);
    }

    public function test_upsert_hydrates_and_returns_the_read_back_row(): void
    {
        $marker = (new MarkerService($this->db))->upsert('item-1', MarkerType::Intro, 1000, 2000, 'Label', 'user-1');

        self::assertInstanceOf(Marker::class, $marker);
        self::assertSame(7, $marker->id);
        self::assertSame('item-1', $marker->mediaItemId);
        self::assertSame(MarkerType::Intro, $marker->type);
        self::assertSame(1000, $marker->startTimeMs);
        self::assertSame(2000, $marker->endTimeMs);
        self::assertSame('Label', $marker->label);
        self::assertSame('user-1', $marker->userId);
        self::assertNull($marker->thumbnailPath);
    }

    public function test_upsert_throws_when_the_read_back_finds_no_row(): void
    {
        $db = $this->recordingConnection(static fn(): array => []);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Failed to retrieve inserted marker');

        (new MarkerService($db))->upsert('item-1', MarkerType::Intro, 1000, 2000, 'Label');
    }
}
