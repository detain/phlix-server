<?php

/**
 * Phlix media server component: Fingerprinting.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Media\Markers\Fingerprinting;

use Phlix\Media\Library\ItemRepository;

/**
 * Repository for storing and retrieving audio fingerprints.
 *
 * Persists fingerprints in the media_items metadata_json column,
 * avoiding schema changes at this stage.
 *
 * DORMANT PRODUCER (phlix-server-library-003): storeFingerprint() has
 * zero production callers — nothing writes fingerprint rows into
 * metadata_json today, so the marker-detection read path always finds an
 * empty catalogue until a scan-path or admin producer is wired. The read
 * side below is correct and ready for that day.
 *
 * @since 0.12.0
 */
class FingerprintRepository
{
    /** @var ItemRepository The item repository for database access */
    private ItemRepository $itemRepo;

    /** Metadata key for storing the fingerprint */
    public const FINGERPRINT_KEY = 'fingerprint';

    /** @var int Ids per batched IN-list query (matches the 500-row page idiom) */
    private const FINGERPRINT_FETCH_CHUNK = 500;

    /**
     * Creates a new FingerprintRepository.
     *
     * @param ItemRepository $itemRepo The item repository
     *
     * @since 0.12.0
     */
    public function __construct(ItemRepository $itemRepo)
    {
        $this->itemRepo = $itemRepo;
    }

    /**
     * Store a raw fingerprint string on a media item's metadata_json.
     *
     * No production producer calls this today — see the class note
     * (phlix-server-library-003).
     *
     * @param string $mediaItemId The media item ID
     * @param string $fingerprint The fingerprint data to store
     *
     * @return void
     *
     * @throws \InvalidArgumentException If media item not found
     *
     * @since 0.12.0
     */
    public function storeFingerprint(string $mediaItemId, string $fingerprint): void
    {
        $item = $this->itemRepo->findById($mediaItemId);

        if ($item === null) {
            throw new \InvalidArgumentException(
                sprintf('Media item not found: %s', $mediaItemId)
            );
        }

        /** @var array<string, mixed> $metadata */
        $metadata = $item['metadata'] ?? [];
        $metadata[self::FINGERPRINT_KEY] = $fingerprint;

        $this->itemRepo->update($mediaItemId, [
            'metadata_json' => $metadata,
        ]);
    }

    /**
     * Retrieve stored fingerprint for a media item.
     *
     * @param string $mediaItemId The media item ID
     *
     * @return string The fingerprint or empty string if none stored
     *
     * @since 0.12.0
     */
    public function getFingerprint(string $mediaItemId): string
    {
        $item = $this->itemRepo->findById($mediaItemId);

        if ($item === null) {
            return '';
        }

        /** @var array<string, mixed> $metadata */
        $metadata = $item['metadata'] ?? [];
        /** @var string */
        $fingerprint = $metadata[self::FINGERPRINT_KEY] ?? '';
        return $fingerprint;
    }

    /**
     * Batch-retrieve stored fingerprints for many media items at once.
     *
     * One chunked SELECT ... WHERE id IN (...) pass per batch instead of
     * one full-row findById per item (phlix-server-library-033): a season
     * walk hydrates each episode row once for the whole batch instead of
     * N times just to pluck one metadata key.
     *
     * @param array<string> $mediaItemIds Item ids to fetch; duplicates are
     *                                    collapsed, an empty list costs no
     *                                    query at all
     *
     * @return array<string, string> Map of found item id => fingerprint
     *                               (empty string when the item exists but
     *                               stores none); ids absent from the
     *                               catalogue are simply not in the map
     *
     * @since 0.12.0
     */
    public function getFingerprintsForIds(array $mediaItemIds): array
    {
        $ids = array_values(array_unique($mediaItemIds));
        if ($ids === []) {
            return [];
        }

        $map = [];
        foreach (array_chunk($ids, self::FINGERPRINT_FETCH_CHUNK) as $chunk) {
            foreach ($this->itemRepo->findByIds($chunk) as $item) {
                /** @var array<string, mixed> $item */
                $id = $item['id'] ?? null;
                if (!is_string($id)) {
                    continue;
                }
                /** @var array<string, mixed> $metadata */
                $metadata = is_array($item['metadata'] ?? null) ? $item['metadata'] : [];
                $fingerprint = $metadata[self::FINGERPRINT_KEY] ?? '';
                $map[$id] = is_string($fingerprint) ? $fingerprint : '';
            }
        }

        return $map;
    }

    /**
     * Return all media_item_ids for a given show that already have fingerprints.
     *
     * @param string $showId The show/series ID to query
     *
     * @return array<string> Array of media item IDs with fingerprints
     *
     * @since 0.12.0
     */
    public function getFingerprintedIdsForShow(string $showId): array
    {
        $children = $this->itemRepo->findByParent($showId);

        /** @var array<string> $fingerprintedIds */
        $fingerprintedIds = [];
        foreach ($children as $child) {
            /** @var array<string, mixed> $childMetadata */
            $childMetadata = $child['metadata'] ?? [];
            $fingerprint = $childMetadata[self::FINGERPRINT_KEY] ?? '';
            if ($fingerprint !== '') {
                /** @var string $childId */
                $childId = $child['id'];
                $fingerprintedIds[] = $childId;
            }
        }

        return $fingerprintedIds;
    }
}
