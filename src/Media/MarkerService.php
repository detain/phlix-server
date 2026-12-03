<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Media;

use Phlix\Shared\Database\UpsertSyntax;

final class MarkerService
{
    /**
     * @param \Workerman\MySQL\Connection $db Database connection
     */
    public function __construct(
        private \Workerman\MySQL\Connection $db,
    ) {
    }

    /**
     * Find all markers for a media item.
     *
     * @param string $mediaItemId The media item ID
     * @return Marker[] Array of markers ordered by start time
     */
    public function findByMediaItem(string $mediaItemId): array
    {
        /** @var array<array<string, mixed>> $result */
        $result = $this->db->query(
            'SELECT * FROM media_markers WHERE media_item_id = ? ORDER BY start_time_ms ASC',
            [$mediaItemId]
        );
        return array_map(
            fn(array $row): Marker => Marker::fromDbRow($row),
            $result
        );
    }

    /**
     * Insert or update a marker.
     *
     * The ODKU clause only fires once migration 137 gave media_markers a real
     * unique key (media_item_id, marker_type, start_time_ms, user_id) — before it
     * the AUTO_INCREMENT primary never collided and every re-save appended a twin.
     *
     * The read-back selects by that identity tuple, not by lastInsertId(): MySQL
     * discards the pre-generated auto-increment value when an ODKU updates rather
     * than inserts, so the connection has no reliable id to offer on the update
     * path (the pre-137 lastInsertId() read-back was part of the same dead-syntax
     * assumption). The key legs in the update arm are self-assignments, so the row
     * the statement just created or refreshed always matches the identity tuple it
     * was bound with; ORDER BY id DESC keeps that lookup deterministic for the
     * NULL-user scanner leg, where MySQL's unique index exempts NULLs and re-saves
     * append by design (see the 137 header).
     *
     * @param string $mediaItemId The media item ID
     * @param MarkerType $type The marker type
     * @param int $startMs Start time in milliseconds
     * @param int $endMs End time in milliseconds
     * @param string $label Label/title for the marker
     * @param string|null $userId Owning user ID (null for legacy system markers)
     * @param string|null $thumbnailPath Optional thumbnail file path
     * @return Marker The created/updated marker
     */
    public function upsert(
        string $mediaItemId,
        MarkerType $type,
        int $startMs,
        int $endMs,
        string $label,
        ?string $userId = null,
        ?string $thumbnailPath = null
    ): Marker {
        $this->db->query(
            UpsertSyntax::adapt(
                'INSERT INTO media_markers
             (media_item_id, marker_type, start_time_ms, end_time_ms, label, user_id, thumbnail_path)
             VALUES (?, ?, ?, ?, ?, ?, ?)
              AS new_row
             ON DUPLICATE KEY UPDATE
               marker_type = new_row.marker_type,
               start_time_ms = new_row.start_time_ms,
               end_time_ms = new_row.end_time_ms,
               label = new_row.label,
               user_id = new_row.user_id,
               thumbnail_path = new_row.thumbnail_path'
            ),
            [$mediaItemId, $type->value, $startMs, $endMs, $label, $userId, $thumbnailPath]
        );
        /** @var array<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT * FROM media_markers
              WHERE media_item_id = ? AND marker_type = ? AND start_time_ms = ? AND user_id <=> ?
              ORDER BY id DESC LIMIT 1',
            [$mediaItemId, $type->value, $startMs, $userId]
        );
        if (!is_array($rows) || count($rows) === 0) {
            throw new \RuntimeException('Failed to retrieve inserted marker');
        }
        return Marker::fromDbRow($rows[0]);
    }

    /**
     * Delete a marker by ID.
     *
     * @param int $id The marker ID to delete
     */
    public function delete(int $id): void
    {
        $this->db->query('DELETE FROM media_markers WHERE id = ?', [$id]);
    }
}
