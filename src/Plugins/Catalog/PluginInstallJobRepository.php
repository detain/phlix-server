<?php

/**
 * Phlix media server component: Catalog.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Plugins\Catalog;

use Phlix\Common\Util\RowMap;
use Phlix\Common\Uuid;
use Workerman\MySQL\Connection;

/**
 * Persistent store for the `plugin_install_jobs` queue (S-server-plugins-06).
 *
 * Deliberately shaped like {@see \Phlix\Admin\Maintenance\MaintenanceJobRepository}:
 * the same `queued → running → done|failed` vocabulary and the same atomic
 * conditional-UPDATE claim, because the table doubles as the queue transport
 * (there is no Redis or queue library in this stack).
 *
 * Who enqueues: the admin HTTP surface — an install/update request stores its
 * intent here and answers 202 with the job id, doing none of the blocking
 * work itself. Who drains: the count=1 `plugin-auto-update` managed worker
 * ({@see PluginAutoUpdateWorker::drainQueue()}), the ONLY seat that may run
 * these legs ({@see \Phlix\Plugins\Installer\InstallExecutionSeat}).
 *
 * Database access is exclusively through the async {@see Connection} client
 * with parameterised queries — never PDO/mysqli, never interpolated SQL — per
 * the resident-memory runtime rules. The only instance state is the injected
 * connection, so nothing accumulates across ticks in a long-lived worker.
 *
 * @package Phlix\Plugins\Catalog
 * @since 1.10
 */
class PluginInstallJobRepository
{
    /** Install a plugin from a pinned source URL — payload `{url, sha, ref}`. */
    public const KIND_INSTALL = 'install';

    /** Update one plugin to its catalog version — payload `{name}`. */
    public const KIND_UPDATE = 'update';

    /** Update every plugin the catalog reports newer for — empty payload. */
    public const KIND_UPDATE_ALL = 'update_all';

    /** @var list<string> The kind vocabulary, validated in PHP, not in the schema. */
    public const ALL_KINDS = [self::KIND_INSTALL, self::KIND_UPDATE, self::KIND_UPDATE_ALL];

    /**
     * @param Connection $db Async MySQL connection used for every query here.
     */
    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * Enqueue a job, reusing the pending identical job if one exists.
     *
     * A double click on Install/Update is the expected input on the admin
     * page, not an edge case; both legs are expensive and a second identical
     * queued job would re-run the same (idempotent-but-wasteful) install. The
     * duplicate check compares the encoded payload BYTE-FORE-BYTE: callers
     * build payloads with a fixed key order, so an identical intent encodes
     * identically. The check is a SELECT followed by an INSERT, not an atomic
     * upsert — the same stated residual race as
     * {@see \Phlix\Admin\Maintenance\MaintenanceJobRepository::enqueue()}:
     * two interleaving requests can both insert, and the cost of losing is
     * one redundant run on the single-fork drainer, which never executes the
     * two concurrently.
     *
     * @param string               $kind        A member of {@see self::ALL_KINDS}.
     * @param array<string, mixed> $payload     Job parameters, stored as JSON.
     * @param string|null          $requestedBy `users.id` of the admin, if known.
     *
     * @return string The id of the pending job (existing, or freshly queued).
     *
     * @throws \InvalidArgumentException On an unknown kind — the vocabulary
     *         gate lives HERE, at the enqueue boundary, so a bad kind can
     *         never reach the table (and a drainer never has to guess).
     */
    public function enqueue(string $kind, array $payload = [], ?string $requestedBy = null): string
    {
        if (!in_array($kind, self::ALL_KINDS, true)) {
            throw new \InvalidArgumentException(sprintf('Unknown plugin job kind "%s".', $kind));
        }

        $payloadJson = json_encode($payload);
        $payloadJson = is_string($payloadJson) ? $payloadJson : '{}';

        $pending = $this->findPendingDuplicate($kind, $payloadJson);
        if ($pending !== null) {
            return $pending;
        }

        $id = Uuid::v4();

        $this->db->query(
            'INSERT INTO plugin_install_jobs (id, kind, state, payload_json, requested_by)'
            . ' VALUES (?, ?, ?, ?, ?)',
            [$id, $kind, 'queued', $payloadJson, $requestedBy],
        );

        $row = $this->findById($id);
        $stored = $row['id'] ?? null;

        return is_string($stored) ? $stored : $id;
    }

    /**
     * Atomically claim the oldest queued job.
     *
     * The conditional UPDATE is what makes a second drainer safe: the Workerman
     * MySQL client returns the affected-row count for an UPDATE, so a result
     * below 1 means another claimer won the race and this call claimed nothing
     * (mirrors {@see \Phlix\Admin\Maintenance\MaintenanceJobRepository::claimNext()}
     * minus the reserved-prefix walk — this queue has exactly one drainer).
     *
     * @return array<string, mixed>|null The claimed job, now `running`.
     */
    public function claimNext(): ?array
    {
        /** @var mixed $rows */
        $rows = $this->db->query(
            "SELECT id FROM plugin_install_jobs WHERE state = 'queued'"
            . ' ORDER BY queued_at ASC, id ASC LIMIT 1',
        );

        if (!is_array($rows) || $rows === []) {
            return null;
        }

        $candidate = $rows[0];
        if (!is_array($candidate) || !is_string($candidate['id'] ?? null)) {
            return null;
        }
        $jobId = $candidate['id'];

        /** @var mixed $affected */
        $affected = $this->db->query(
            "UPDATE plugin_install_jobs SET state = 'running', started_at = NOW()"
            . " WHERE id = ? AND state = 'queued'",
            [$jobId],
        );

        if (!is_int($affected) || $affected < 1) {
            return null;
        }

        return $this->findById($jobId);
    }

    /**
     * Mark a claimed job finished successfully, recording what it did.
     *
     * @param string               $jobId  Job UUID.
     * @param array<string, mixed> $result Summary written to `result_json`.
     */
    public function markDone(string $jobId, array $result = []): void
    {
        $json = $result === [] ? null : json_encode($result);

        $this->db->query(
            "UPDATE plugin_install_jobs SET state = 'done', result_json = ?, completed_at = NOW()"
            . " WHERE id = ? AND state = 'running'",
            [is_string($json) ? $json : null, $jobId],
        );
    }

    /**
     * Mark a job failed.
     *
     * The message is truncated CHARACTER-wise. A byte-wise cut can split a
     * multi-byte sequence, and MySQL rejects the resulting invalid UTF-8 with
     * error 1366 — the same landmine documented at
     * {@see \Phlix\Admin\Maintenance\MaintenanceJobRepository::markFailed()}.
     */
    public function markFailed(string $jobId, string $error): void
    {
        $this->db->query(
            "UPDATE plugin_install_jobs SET state = 'failed', error = ?, completed_at = NOW()"
            . ' WHERE id = ?',
            [mb_substr($error, 0, 2000), $jobId],
        );
    }

    /**
     * Fetch one job — the status endpoint's read.
     *
     * @return array<string, mixed>|null
     */
    public function findById(string $jobId): ?array
    {
        /** @var mixed $rows */
        $rows = $this->db->query('SELECT * FROM plugin_install_jobs WHERE id = ?', [$jobId]);

        if (!is_array($rows) || $rows === []) {
            return null;
        }

        $row = $rows[0];

        return is_array($row) ? $this->decodeRow($row) : null;
    }

    /**
     * Fail every `running` row — the boot catch-up.
     *
     * A `running` row whose worker died is never claimed again (only `queued`
     * rows are), so without this the job would sit `running` forever and the
     * admin's status poll would never terminate. Called once from
     * {@see PluginAutoUpdateWorker::start()}. The queue-fork discipline
     * (count=1, and start() runs before any drain tick) is what makes the
     * whole-table UPDATE safe: nothing in THIS process could be mid-job yet.
     *
     * @return int Rows reaped.
     */
    public function reapRunning(string $error): int
    {
        /** @var mixed $affected */
        $affected = $this->db->query(
            "UPDATE plugin_install_jobs SET state = 'failed', error = ?, completed_at = NOW()"
            . " WHERE state = 'running'",
            [mb_substr($error, 0, 2000)],
        );

        return is_int($affected) ? $affected : 0;
    }

    /**
     * The id of a pending (`queued` or `running`) job with the SAME kind and
     * byte-identical payload, if one exists.
     */
    private function findPendingDuplicate(string $kind, string $payloadJson): ?string
    {
        /** @var mixed $rows */
        $rows = $this->db->query(
            "SELECT id FROM plugin_install_jobs WHERE kind = ? AND payload_json = ?"
            . " AND state IN ('queued', 'running') ORDER BY queued_at ASC LIMIT 1",
            [$kind, $payloadJson],
        );

        if (!is_array($rows) || $rows === []) {
            return null;
        }

        $row = $rows[0];
        if (!is_array($row) || !is_string($row['id'] ?? null)) {
            return null;
        }

        return $row['id'];
    }

    /**
     * Decode a raw row into the shape every consumer (and the JSON API) uses.
     *
     * `payload_json`/`result_json` become arrays; a malformed value degrades to
     * `[]`/`null` rather than propagating a string where an object is expected.
     *
     * @param array<array-key, mixed> $row A raw result row from the client.
     *
     * @return array<string, mixed>
     */
    private function decodeRow(array $row): array
    {
        // Boundary narrowing per the WebAuthnCredentialRepository::normalizeRow
        // law: the client hands back array<array-key,mixed>; RowMap accessors
        // consume array<string,mixed>. Int keys are never read here, so the
        // discarding normalization is behavior-neutral.
        $row = RowMap::fromMixed($row);

        $payload = $this->decodeJsonObject($row['payload_json'] ?? null);
        $result = $this->decodeJsonObject($row['result_json'] ?? null);

        return [
            'id' => RowMap::str($row, 'id', ''),
            'kind' => RowMap::str($row, 'kind', ''),
            'state' => RowMap::str($row, 'state', ''),
            'payload' => $payload ?? [],
            'result' => $result,
            'error' => RowMap::nullableStr($row, 'error'),
            'requested_by' => RowMap::nullableStr($row, 'requested_by'),
            'queued_at' => RowMap::nullableStr($row, 'queued_at'),
            'started_at' => RowMap::nullableStr($row, 'started_at'),
            'completed_at' => RowMap::nullableStr($row, 'completed_at'),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeJsonObject(mixed $raw): ?array
    {
        if (!is_string($raw) || $raw === '') {
            return null;
        }

        /** @var mixed $decoded */
        $decoded = json_decode($raw, true);

        /** @var array<string, mixed>|null */
        return is_array($decoded) ? $decoded : null;
    }
}
