<?php

/**
 * Phlix media server component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Catalog;

use Phlix\Plugins\Catalog\PluginInstallJobRepository;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

/**
 * {@see PluginInstallJobRepository} — the `plugin_install_jobs` queue that
 * keeps blocking install/update legs off HTTP workers (plugins-017,
 * S-server-plugins-06). Same double shape as the maintenance-queue tests:
 * a Connection mock answering on SQL prefixes while every statement is
 * captured for inspection.
 */
final class PluginInstallJobRepositoryTest extends TestCase
{
    /** @var list<array{sql: string, params: array<int, mixed>}> */
    private array $queries = [];

    /**
     * @param callable(string, array<int, mixed>): mixed $answer
     *
     * @return \PHPUnit\Framework\MockObject\MockObject&Connection
     */
    private function connection(callable $answer): Connection
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (mixed $sql = null, mixed $params = null) use ($answer): mixed {
                $text = is_string($sql) ? $sql : '';
                $bound = is_array($params) ? $params : [];
                $this->queries[] = ['sql' => $text, 'params' => $bound];

                return $answer($text, $bound);
            }
        );

        return $db;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $id, string $state = 'queued'): array
    {
        return [
            'id'           => $id,
            'kind'         => PluginInstallJobRepository::KIND_INSTALL,
            'state'        => $state,
            'payload_json' => '{"url":"https://example.invalid/p.tar.gz"}',
            'result_json'  => null,
            'error'        => null,
            'requested_by' => 'admin-1',
            'queued_at'    => '2026-12-01 10:00:00',
            'started_at'   => null,
            'completed_at' => null,
        ];
    }

    /**
     * @param callable(string, array<int, mixed>): mixed $answer
     */
    private function repo(callable $answer): PluginInstallJobRepository
    {
        return new PluginInstallJobRepository($this->connection($answer));
    }

    // -----------------------------------------------------------------
    // enqueue
    // -----------------------------------------------------------------

    public function test_enqueue_inserts_and_returns_the_created_job_id(): void
    {
        $out = $this->repo(function (string $sql): mixed {
            if (str_contains($sql, "state IN ('queued', 'running')")) {
                return []; // nothing pending
            }
            if (str_starts_with($sql, 'INSERT INTO plugin_install_jobs')) {
                return 1;
            }
            if (str_contains($sql, 'WHERE id = ?')) {
                return [$this->row('job-1')]; // read-back
            }

            return [];
        })->enqueue(PluginInstallJobRepository::KIND_INSTALL, ['url' => 'https://example.invalid/p.tar.gz']);

        self::assertSame('job-1', $out);

        $insert = null;
        foreach ($this->queries as $q) {
            if (str_starts_with($q['sql'], 'INSERT INTO plugin_install_jobs')) {
                $insert = $q;
            }
        }
        self::assertNotNull($insert, 'the miss path must INSERT a queued row');
        self::assertSame('install', $insert['params'][1]);
        self::assertSame('queued', $insert['params'][2]);
        self::assertJsonStringEqualsJsonString(
            '{"url":"https://example.invalid/p.tar.gz"}',
            (string) $insert['params'][3],
        );
        self::assertNull($insert['params'][4], 'no actor means no requested_by');
    }

    /**
     * A second identical request while the first is pending returns the
     * EXISTING job id and issues NO INSERT — double-click safety at the
     * 202 edge (the same law the maintenance queue pins).
     */
    public function test_enqueue_is_idempotent_while_the_same_job_is_pending(): void
    {
        $out = $this->repo(function (string $sql): mixed {
            if (str_contains($sql, "state IN ('queued', 'running')")) {
                return [['id' => 'existing-1']];
            }

            return [];
        })->enqueue(PluginInstallJobRepository::KIND_UPDATE, ['name' => 'phlix-plugin-anidb']);

        self::assertSame('existing-1', $out);
        foreach ($this->queries as $q) {
            self::assertStringNotContainsString('INSERT INTO plugin_install_jobs', $q['sql']);
        }
    }

    public function test_enqueue_rejects_an_unknown_kind(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->repo(static fn (): mixed => [])->enqueue('launch-missiles', []);
    }

    // -----------------------------------------------------------------
    // claimNext
    // -----------------------------------------------------------------

    public function test_claim_next_returns_null_on_an_empty_queue(): void
    {
        $out = $this->repo(static fn (): mixed => [])->claimNext();

        self::assertNull($out);
        self::assertCount(1, $this->queries);
        self::assertStringContainsString("WHERE state = 'queued'", $this->queries[0]['sql']);
        self::assertStringContainsString('ORDER BY queued_at ASC, id ASC LIMIT 1', $this->queries[0]['sql']);
    }

    public function test_claim_next_wins_the_cas_and_returns_the_running_row(): void
    {
        $out = $this->repo(function (string $sql): mixed {
            if (str_contains($sql, "WHERE state = 'queued'") && str_starts_with($sql, 'SELECT')) {
                return [['id' => 'job-1']];
            }
            if (str_starts_with($sql, 'UPDATE')) {
                return 1; // CAS won
            }
            if (str_contains($sql, 'WHERE id = ?')) {
                return [$this->row('job-1', 'running')];
            }

            return [];
        })->claimNext();

        self::assertIsArray($out);
        self::assertSame('job-1', $out['id']);
        self::assertSame('running', $out['state']);

        $cas = null;
        foreach ($this->queries as $q) {
            if (str_starts_with($q['sql'], 'UPDATE')) {
                $cas = $q;
            }
        }
        self::assertNotNull($cas);
        self::assertStringContainsString("SET state = 'running', started_at = NOW()", $cas['sql']);
        self::assertStringContainsString("WHERE id = ? AND state = 'queued'", $cas['sql']);
    }

    /**
     * A racing claim that turns the CAS loses (0 rows) and must return null
     * WITHOUT reading a row — two workers never run the same job.
     */
    public function test_claim_next_yields_to_a_race(): void
    {
        $out = $this->repo(function (string $sql): mixed {
            if (str_starts_with($sql, 'SELECT') && str_contains($sql, "WHERE state = 'queued'")) {
                return [['id' => 'job-1']];
            }
            if (str_starts_with($sql, 'UPDATE')) {
                return 0; // lost the race
            }

            return [];
        })->claimNext();

        self::assertNull($out);
        // Exactly the lost CAS happened — no follow-up read of the row.
        self::assertCount(2, $this->queries);
        self::assertStringStartsWith('SELECT id FROM', $this->queries[0]['sql']);
        self::assertStringStartsWith('UPDATE', $this->queries[1]['sql']);
    }

    // -----------------------------------------------------------------
    // terminal transitions
    // -----------------------------------------------------------------

    public function test_mark_done_persists_the_result_under_the_running_guard(): void
    {
        $this->repo(static fn (): mixed => 1)->markDone('job-1', ['plugin' => ['name' => 'x', 'version' => '1']]);

        $update = $this->queries[0];
        self::assertStringContainsString("SET state = 'done'", $update['sql']);
        self::assertStringContainsString('completed_at = NOW()', $update['sql']);
        self::assertStringContainsString("WHERE id = ? AND state = 'running'", $update['sql']);
        self::assertJsonStringEqualsJsonString(
            '{"plugin":{"name":"x","version":"1"}}',
            (string) $update['params'][0],
        );
        self::assertSame('job-1', $update['params'][1]);
    }

    public function test_mark_done_with_no_result_stores_a_null_json(): void
    {
        $this->repo(static fn (): mixed => 1)->markDone('job-1', []);

        self::assertNull($this->queries[0]['params'][0]);
    }

    public function test_mark_failed_bounds_the_stored_error(): void
    {
        $this->repo(static fn (): mixed => 1)->markFailed('job-1', str_repeat('x', 5000));

        $update = $this->queries[0];
        self::assertStringContainsString("SET state = 'failed'", $update['sql']);
        self::assertLessThanOrEqual(2000, mb_strlen((string) $update['params'][0]));
    }

    public function test_reap_running_fails_orphaned_rows_and_returns_the_count(): void
    {
        $out = $this->repo(function (string $sql): mixed {
            if (str_starts_with($sql, 'UPDATE')) {
                return 3;
            }

            return [];
        })->reapRunning('Interrupted by a server restart');

        self::assertSame(3, $out);
        self::assertStringContainsString("WHERE state = 'running'", $this->queries[0]['sql']);
    }

    // -----------------------------------------------------------------
    // findById decoding
    // -----------------------------------------------------------------

    public function test_find_by_id_returns_null_when_absent(): void
    {
        self::assertNull($this->repo(static fn (): mixed => [])->findById('nope'));
    }

    public function test_find_by_id_decodes_json_columns_and_degrades_malformed_ones(): void
    {
        $row = $this->row('job-1', 'done');
        $row['result_json'] = '{"updated":[],"failed":[]}';

        $repo = $this->repo(static fn (): mixed => [$row]);
        $out = $repo->findById('job-1');

        self::assertIsArray($out);
        self::assertSame('done', $out['state']);
        self::assertSame(['url' => 'https://example.invalid/p.tar.gz'], $out['payload']);
        self::assertSame(['updated' => [], 'failed' => []], $out['result']);

        // Malformed payload_json must degrade to [] rather than fatal the drain.
        $broken = $this->row('job-2', 'queued');
        $broken['payload_json'] = 'not-json{';
        $out2 = $this->repo(static fn (): mixed => [$broken])->findById('job-2');
        self::assertIsArray($out2);
        self::assertSame([], $out2['payload']);
        self::assertNull($out2['result']);
    }
}
