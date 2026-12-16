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
 * Database-backed webhook delivery record.
 *
 * Tracks individual delivery attempts for each webhook subscription,
 * including retry scheduling with exponential backoff.
 *
 * @property-read int $id Delivery record ID
 * @property-read int $eventId Associated event ID
 * @property-read string $webhookUrl Target webhook URL
 * @property-read int $attempt Current attempt number (1-3)
 * @property-read string $status Delivery status (pending|delivered|failed)
 * @property-read int|null $responseCode HTTP response code
 * @property-read string|null $responseBody HTTP response body
 * @property-read DateTimeImmutable|null $nextRetryAt Next retry timestamp
 * @property-read DateTimeImmutable $createdAt Record creation timestamp
 * @property-read DateTimeImmutable|null $deliveredAt Successful delivery timestamp
 */
final class WebhookDeliveryRecord implements JsonSerializable
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_DELIVERED = 'delivered';
    public const STATUS_FAILED = 'failed';

    /**
     * Maximum number of delivery attempts.
     */
    public const MAX_ATTEMPTS = 3;

    /**
     * Exponential backoff delays in seconds: 30s, 300s (5min), 1800s (30min).
     *
     * Keyed by the attempt NUMBER whose failure the delay answers — the row's
     * stored $attempt is the execution that just ran (rows are inserted at 1),
     * so RETRY_DELAYS[N] is the wait the ladder prescribes for retry #N, the
     * one scheduled after execution N failed. With MAX_ATTEMPTS = 3 executions
     * the waits actually SCHEDULED are the first two rungs (30s, then 300s);
     * the third rung is the ladder's terminal value — computed for a row
     * resting at attempt 3, but the executor's canRetry()/claim guard stops
     * at three POSTs, so it is never armed (finding -029: it used to be the
     * FIRST rung that was unreachable, because the delay lookup shifted the
     * whole ladder by one and attempt 1 waited 300s).
     *
     * @var array<int, int>
     */
    public const RETRY_DELAYS = [
        1 => 30,      // First retry (after execution 1 fails): 30 seconds
        2 => 300,     // Second retry (after execution 2 fails): 5 minutes
        3 => 1800,    // Third retry (terminal rung): 30 minutes
    ];

    /**
     * Jitter fraction applied to the fixed {@see RETRY_DELAYS} schedule
     * (SV-4.4 / S-F10): many deliveries can fail around the same moment (a
     * shared endpoint outage, a worker restart re-queuing a backlog), and a
     * fixed schedule would retry all of them at the exact same instant. A
     * uniformly-random +/-20% adjustment spreads that out without meaningfully
     * changing the intended 30s/5min/30min cadence.
     */
    private const RETRY_JITTER_FRACTION = 0.2;

    /**
     * @param int $id Delivery record ID
     * @param int $eventId Associated event ID
     * @param string $webhookUrl Target webhook URL
     * @param int $attempt Current attempt number (1-3)
     * @param string $status Delivery status
     * @param int|null $responseCode HTTP response code
     * @param string|null $responseBody HTTP response body
     * @param DateTimeImmutable|null $nextRetryAt Next retry timestamp
     * @param DateTimeImmutable $createdAt Record creation timestamp
     * @param DateTimeImmutable|null $deliveredAt Successful delivery timestamp
     */
    public function __construct(
        public readonly int $id,
        public readonly int $eventId,
        public readonly string $webhookUrl,
        public readonly int $attempt,
        public readonly string $status,
        public readonly ?int $responseCode,
        public readonly ?string $responseBody,
        public readonly ?DateTimeImmutable $nextRetryAt,
        public readonly DateTimeImmutable $createdAt,
        public readonly ?DateTimeImmutable $deliveredAt,
    ) {
    }

    /**
     * Create from database row.
     *
     * @param array<string, mixed> $row Database row
     */
    public static function fromRow(array $row): self
    {
        $createdAt = $row['created_at'] ?? null;
        if (is_string($createdAt)) {
            $createdAt = new DateTimeImmutable($createdAt);
        } elseif (!$createdAt instanceof DateTimeImmutable) {
            $createdAt = new DateTimeImmutable();
        }

        $deliveredAt = $row['delivered_at'] ?? null;
        if (is_string($deliveredAt)) {
            $deliveredAt = new DateTimeImmutable($deliveredAt);
        } elseif (!is_null($deliveredAt) && !$deliveredAt instanceof DateTimeImmutable) {
            $deliveredAt = null;
        }

        $nextRetryAt = $row['next_retry_at'] ?? null;
        if (is_string($nextRetryAt)) {
            $nextRetryAt = new DateTimeImmutable($nextRetryAt);
        } elseif (!is_null($nextRetryAt) && !$nextRetryAt instanceof DateTimeImmutable) {
            $nextRetryAt = null;
        }

        // E-09: strict-int ids (numeric strings collapse to the explicit
        // defaults, attempt defaulting to 1 — transcribed, not
        // harmonized), strict strings for url/status, and the
        // isset()-guard on response_code expressed as the nullable-strict
        // accessor (missing key, SQL NULL, and non-int all hydrate null —
        // identical set). Temporal branches stay hand-rolled verbatim
        // (out of the scalar pilot); byte-identity pin:
        // tests/Unit/Webhooks/WebhookRecordsFromRowByteIdentityTest.php.
        return new self(
            id: RowMap::int($row, 'id', 0),
            eventId: RowMap::int($row, 'event_id', 0),
            webhookUrl: RowMap::str($row, 'webhook_url', ''),
            attempt: RowMap::int($row, 'attempt', 1),
            status: RowMap::str($row, 'status', self::STATUS_PENDING),
            responseCode: RowMap::nullableInt($row, 'response_code'),
            responseBody: RowMap::nullableStr($row, 'response_body'),
            nextRetryAt: $nextRetryAt,
            createdAt: $createdAt,
            deliveredAt: $deliveredAt,
        );
    }

    /**
     * Check if this delivery can be retried.
     */
    public function canRetry(): bool
    {
        return $this->status === self::STATUS_PENDING
            && $this->attempt < self::MAX_ATTEMPTS;
    }

    /**
     * Check if delivery is considered successful.
     */
    public function isDelivered(): bool
    {
        return $this->status === self::STATUS_DELIVERED;
    }

    /**
     * Check if delivery has permanently failed.
     */
    public function isFailed(): bool
    {
        return $this->status === self::STATUS_FAILED;
    }

    /**
     * Compute the jittered delay, in seconds, before the next retry attempt —
     * or null once the attempt number lies past the schedule's last rung.
     *
     * The rung is keyed directly by {@see $attempt} (the execution that just
     * failed): attempt 1 ⇒ RETRY_DELAYS[1] = 30s — the documented first
     * retry. The three-POST cap is enforced by {@see self::canRetry()} and
     * the claim/sweeper guards, not here; at attempt = MAX_ATTEMPTS this
     * still answers the ladder's terminal rung for any caller consulting it
     * directly, and returns null only beyond the schedule.
     *
     * Base delay comes from the fixed {@see RETRY_DELAYS} schedule; a
     * uniformly-random +/-{@see RETRY_JITTER_FRACTION} adjustment is applied
     * (SV-4.4 / S-F10) so many simultaneously-failing deliveries don't all
     * retry at the exact same instant (thundering herd).
     *
     * Callers that need both the persisted `next_retry_at` timestamp AND a
     * matching retry Timer delay (see {@see WebhookService::handleFailedDelivery()})
     * must call this ONCE and thread the same value through both, rather than
     * calling this (or {@see calculateNextRetryAt()}) twice — each call draws
     * a fresh random jitter, so two independent calls would drift apart.
     */
    public function calculateNextRetryDelaySeconds(): ?int
    {
        // The schedule itself defines the rungs: null only once the attempt
        // number is past the map's last rung (attempt > MAX_ATTEMPTS has no
        // wait prescribed at all). Whether another attempt is SCHEDULED is
        // not this function's policy — canRetry() and the claim/sweeper
        // guards own the three-POST cap (finding phlix-server-plugins-029:
        // the lookup used to read RETRY_DELAYS[$attempt + 1], shifting the
        // whole ladder so attempt 1 waited 300s and the documented 30s
        // first-retry rung was unreachable; a >= MAX_ATTEMPTS null-guard
        // here would additionally strand the third rung).
        if ($this->attempt > self::MAX_ATTEMPTS) {
            return null;
        }

        // Clamp a degenerate row (attempt <= 0, only reachable via an
        // external reset — rows are inserted at 1) into the schedule's first
        // rung instead of relying on `??` to absorb an out-of-range offset.
        $delayIndex = max($this->attempt, 1);
        $baseDelay = self::RETRY_DELAYS[$delayIndex];
        $jitterWindow = (int) round($baseDelay * self::RETRY_JITTER_FRACTION);
        $jitter = $jitterWindow > 0 ? mt_rand(-$jitterWindow, $jitterWindow) : 0;

        return max(1, $baseDelay + $jitter);
    }

    /**
     * Calculate the next retry timestamp based on current attempt.
     *
     * @param DateTimeImmutable|null $fromTime Base time for calculation (defaults to now)
     * @param int|null $delaySecondsOverride A precomputed delay (seconds) to use
     *        instead of drawing a fresh jittered one — pass this when the same
     *        delay must also be used to schedule a retry Timer so the DB
     *        timestamp and the actual retry never drift apart.
     */
    public function calculateNextRetryAt(
        ?DateTimeImmutable $fromTime = null,
        ?int $delaySecondsOverride = null,
    ): ?DateTimeImmutable {
        $delaySeconds = $delaySecondsOverride ?? $this->calculateNextRetryDelaySeconds();
        if ($delaySeconds === null) {
            return null;
        }

        $baseTime = $fromTime ?? new DateTimeImmutable();

        return $baseTime->modify("+{$delaySeconds} seconds");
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
            'event_id' => $this->eventId,
            'webhook_url' => $this->webhookUrl,
            'attempt' => $this->attempt,
            'status' => $this->status,
            'response_code' => $this->responseCode,
            'response_body' => $this->responseBody,
            'next_retry_at' => $this->nextRetryAt?->format(DateTimeImmutable::ATOM),
            'created_at' => $this->createdAt->format(DateTimeImmutable::ATOM),
            'delivered_at' => $this->deliveredAt?->format(DateTimeImmutable::ATOM),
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
