<?php

/**
 * Phlix media server component: Webhooks.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Webhooks;

use DateTimeImmutable;
use JsonSerializable;
use Phlix\Common\Util\RowMap;

/**
 * Database-backed webhook subscription record.
 *
 * Represents a webhook endpoint subscription with its subscribed events.
 *
 * @property-read int $id Subscription ID
 * @property-read string $url Webhook endpoint URL
 * @property-read array<string> $events Array of subscribed event types
 * @property-read bool $isActive Whether subscription is active
 * @property-read DateTimeImmutable $createdAt Subscription creation timestamp
 * @property-read DateTimeImmutable $updatedAt Last update timestamp
 */
final class WebhookSubscriptionRecord implements JsonSerializable
{
    /**
     * @param int $id Subscription ID
     * @param string $url Webhook endpoint URL
     * @param array<string> $events Array of subscribed event types
     * @param bool $isActive Whether subscription is active
     * @param DateTimeImmutable $createdAt Subscription creation timestamp
     * @param DateTimeImmutable $updatedAt Last update timestamp
     */
    public function __construct(
        public readonly int $id,
        public readonly string $url,
        public readonly array $events,
        public readonly bool $isActive,
        public readonly DateTimeImmutable $createdAt,
        public readonly DateTimeImmutable $updatedAt,
    ) {
    }

    /**
     * Create from database row.
     *
     * @param array<string, mixed> $row Database row
     */
    public static function fromRow(array $row): self
    {
        $events = $row['events'] ?? [];
        if (is_string($events)) {
            $decoded = json_decode($events, true);
            $events = is_array($decoded) ? $decoded : [];
        }

        $createdAt = $row['created_at'] ?? null;
        if (is_string($createdAt)) {
            $createdAt = new DateTimeImmutable($createdAt);
        } elseif (!$createdAt instanceof DateTimeImmutable) {
            $createdAt = new DateTimeImmutable();
        }

        $updatedAt = $row['updated_at'] ?? null;
        if (is_string($updatedAt)) {
            $updatedAt = new DateTimeImmutable($updatedAt);
        } elseif (!$updatedAt instanceof DateTimeImmutable) {
            $updatedAt = new DateTimeImmutable();
        }

        // E-09: scalar columns now flow through the RowMap convention
        // table with EXPLICIT per-column defaults, reproducing this
        // record's legacy strictness (a numeric-string id yields 0 — the
        // drift-vs-Collection law, preserved; see
        // tests/Unit/Webhooks/WebhookRecordsFromRowByteIdentityTest.php).
        // The events JSON decode and the temporal fallbacks are outside
        // the scalar-accessor pilot and stay hand-rolled verbatim.
        return new self(
            id: RowMap::int($row, 'id', 0),
            url: RowMap::str($row, 'url', ''),
            events: is_array($events) ? array_filter($events, 'is_string') : [],
            isActive: RowMap::boolFromCast($row, 'is_active', true),
            createdAt: $createdAt,
            updatedAt: $updatedAt,
        );
    }

    /**
     * Check if this subscription is interested in the given event type.
     *
     * Comparison is catalogue-canonical on both sides (R5-03): rows written
     * before the media-to-playback/library rename keep matching their
     * canonical successors via {@see WebhookEventCatalog::normalize()},
     * migration-free.
     */
    public function handlesEvent(string $eventType): bool
    {
        if (!$this->isActive) {
            return false;
        }

        $canonical = WebhookEventCatalog::normalize($eventType);
        foreach ($this->events as $subscribed) {
            if (WebhookEventCatalog::normalize($subscribed) === $canonical) {
                return true;
            }
        }

        return false;
    }

    /**
     * Convert to JSON-serializable array.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'url' => $this->url,
            'events' => $this->events,
            'is_active' => $this->isActive,
            'created_at' => $this->createdAt->format(DateTimeImmutable::ATOM),
            'updated_at' => $this->updatedAt->format(DateTimeImmutable::ATOM),
        ];
    }

    /**
     * Convert to array representation.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->jsonSerialize();
    }
}
