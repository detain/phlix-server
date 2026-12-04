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
use InvalidArgumentException;
use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Common\Net\SsrfGuard;
use Phlix\Common\Time\StampClock;
use Phlix\Common\Util\RowMap;
use Phlix\Shared\Database\WriteResult;
use Throwable;
use Workerman\MySQL\Connection;
use Workerman\Timer;

/**
 * Webhook event service with dispatch queue and retry support.
 *
 * Provides:
 * - Event emission and persistence
 * - Subscription matching for events
 * - Async delivery with exponential backoff retry (30s, 300s, 1800s)
 * - Durable delivery: atomic claim-before-post, a 'processing' lease, and a
 *   periodic sweeper ({@see WebhookRetrySweeperWorker}) that recovers every
 *   row no in-process timer will ever fire again.
 *
 * ## Delivery durability (S-server-plugins-10, findings -007/-008/-042)
 *
 * Every delivery — drain sweep, in-process retry, or the synchronous legacy
 * dispatch surface — runs through {@see self::processDelivery()}, whose
 * FIRST statement is the atomic claim UPDATE {@see self::claimDelivery()}:
 * the row only moves to
 * 'processing' if it is due and unclaimed, and the caller POSTs only when
 * the write landed (the rowcount predicate — see {@see
 * self::claimDelivery()}'s note on why wroteNothing() is NOT it).
 * Two concurrent executors therefore produce one HTTP POST per attempt, not
 * two — the old read-check-act window let a retry timer and a restart both
 * deliver the same row. A claimed row carries a lease
 * ({@see self::DELIVERY_LEASE_SECONDS}) stamped into next_retry_at; an
 * executor that dies mid-attempt leaves the row to be lawfully re-claimed
 * once the lease expires (at-least-once for crashes, exactly-once for
 * races). The in-process one-shot timers remain as a LATENCY optimization —
 * they are no longer the only path to a retry, so a crash before the first
 * tick or a restart mid-backoff no longer orphans the backlog (the sweeper
 * predicate treats NULL and due next_retry_at alike, and migration 133
 * defaults every fresh row to due-at-birth).
 *
 * Emitting N subscriptions costs ONE multi-VALUES INSERT, ZERO per-delivery
 * re-SELECTs (finding -042) and — since finding -019 — ZERO timers: see the
 * delivery-seat law below.
 *
 * ## The delivery seat (S-server-plugins-16, finding -019)
 *
 * {@see self::emit()} is persistence-only. It used to arm one zero-delay
 * Timer per delivery, and Timer callbacks are never coroutines — so every
 * domain event paid its webhook POSTs inline on the SERVING worker's next
 * tick, up to connect 5 s + read 10 s per subscription, per event
 * (docs/dev/BLOCKING_IO_EXCEPTIONS.md, Exception 2). Now every POST executes
 * on the dedicated count=1 {@see WebhookRetrySweeperWorker} seat: rows are
 * due-at-birth, the poll (30 s default, plus the worker's 10 s boot catch-up)
 * is the first-attempt executor, and the in-process retry timer arms only on
 * the seat that just ran the POST. The cost of a slow receiver is webhook
 * freshness on one drain worker — never a serving stall. Inside that seat
 * the transport fork in {@see WebhookHttpClient::postWithHeaders()} is the
 * law: on the main-stack timer tick https takes the verified blocking cURL
 * arm exactly as Exception 2 registers it, while deliveries driven from a
 * coroutine (tests, harnesses, any future coroutine-native executor) take
 * the async arm wherever it is legal. This method never starts a nested
 * event loop (the S-server-metadata-08 serialized-honestly doctrine).
 *
 * ## Deliveries on this path are V2-SIGNED (135, findings -033/-035)
 *
 * This is the CANONICAL webhook subsystem (table `webhook_subscriptions`,
 * admin surface `/api/v1/admin/webhooks/subscriptions`) — the one every
 * production domain event flows through. {@see WebhookEventSubscriber}
 * bridges playback.*, library.updated and user.* events to
 * {@see self::emit()}. Since migration 135 every subscription carries a
 * `secret` (minted at create, {@see self::createSubscription()}) and every
 * delivery is stamped `X-Phlix-Signature-V2` over the EXACT raw body bytes
 * the service POSTs (the same wire format as the signed sibling
 * {@see WebhookDispatcher}, computed by
 * {@see WebhookEvent::signTimestampedBody()}). The envelope body itself
 * carries `event_id` and `delivery_id`, so signature verification binds
 * those identities — a tampered event id fails the receiver's check. A
 * delivery whose subscription has no secret on record (NULL after a direct
 * DB write, restore, or migration-fresh row that was never backfilled) is
 * REFUSED before any HTTP: unsigned deliveries never leave this server.
 * Receivers must verify the V2 header with a freshness window —
 * {@see WebhookEvent::verify()} is the reference implementation, and the
 * legacy replay-immortal header is no longer trusted by default.
 *
 * ## Deliveries re-validate the stored URL at dispatch (review SRV-M20)
 *
 * Both the first attempt and every retry ({@see self::processDelivery()})
 * run the stored delivery URL through {@see SsrfGuard::assertPublicUrl()}
 * immediately before posting — the same moment-of-use doctrine the signed
 * sibling {@see WebhookDispatcher} enforces — so a row poisoned after
 * creation (direct DB write, restore) cannot reach loopback/link-local/
 * private targets, and every retry re-resolves DNS so each attempt's target
 * is vetted at check time (a connect-time rebind inside the guard→socket
 * window is the disclosed bounded residual, per the U3 ratification).
 * {@see self::createSubscription()} additionally guards at write time
 * inside the service, independent of controller-side validation.
 *
 * @autowire
 */
class WebhookService
{
    /**
     * Claim marker between 'pending' and the terminal states — the row is
     * held by an executor for {@see self::DELIVERY_LEASE_SECONDS}. Mirrors
     * the ENUM widened by migration 133; the sweeper SELECT and the claim
     * UPDATE below both interpolate the status constants so SQL and code
     * cannot drift apart.
     */
    private const STATUS_PROCESSING = 'processing';

    /**
     * Lease window (seconds) stamped into next_retry_at at claim time.
     *
     * Must comfortably exceed the worst-case single attempt: the HTTP
     * client's 10 s timeout plus DB slack. A crashed executor's row is
     * re-claimable after the lease; a live executor always finishes well
     * inside it, so lease expiry implies the holder is gone.
     */
    private const DELIVERY_LEASE_SECONDS = 120;

    /**
     * Rows recovered per sweeper tick; the next poll continues a backlog.
     */
    public const SWEEP_BATCH_SIZE = 50;

    /** @var StructuredLogger Logger instance */
    private StructuredLogger $logger;

    /**
     * @param Connection $db Database connection
     * @param WebhookHttpClient $httpClient HTTP client for deliveries
     */
    public function __construct(
        private readonly Connection $db,
        private readonly WebhookHttpClient $httpClient,
        ?StructuredLogger $logger = null,
    ) {
        $this->logger = $logger ?? LoggerFactory::get(LogChannels::APPLICATION);
    }

    /**
     * Emit a webhook event.
     *
     * Persists the event and creates one delivery row per matching
     * subscription (due-at-birth). Since S-server-plugins-16 emission itself
     * performs NO HTTP: every POST — first attempt and retry recovery alike —
     * executes on the dedicated drain seat
     * ({@see WebhookRetrySweeperWorker} → {@see self::sweepDueDeliveries()}),
     * never on a serving worker's tick (finding -019).
     *
     * @param string $eventType Event type — a {@see WebhookEventCatalog}
     *        canonical name (e.g., playback.started, user.login); legacy
     *        names normalize on the subscription-matching path
     * @param array<string, mixed> $payload Event payload data
     */
    public function emit(string $eventType, array $payload): void
    {
        $eventId = $this->insertEvent($eventType, $payload);
        $this->queueDeliveries($eventId, $eventType);

        $this->logger->debug('Webhook event emitted', [
            'event_id' => $eventId,
            'event_type' => $eventType,
        ]);
    }

    /**
     * Get active subscriptions that handle a specific event type.
     *
     * @param string $eventType Event type to match
     *
     * @return list<WebhookSubscriptionRecord> Matching subscriptions
     */
    public function getSubscriptionsForEvent(string $eventType): array
    {
        /** @var array<array<string, mixed>> $rows */
        $rows = $this->db->query(
            "SELECT id, url, events, is_active, created_at, updated_at " .
            "FROM webhook_subscriptions WHERE is_active = TRUE"
        );

        $subscriptions = [];
        foreach ($rows as $row) {
            /** @var array<string, mixed> $row */
            $subscription = WebhookSubscriptionRecord::fromRow($row);
            if ($subscription->handlesEvent($eventType)) {
                $subscriptions[] = $subscription;
            }
        }

        return $subscriptions;
    }

    /**
     * Dispatch an event to all matching subscriptions.
     *
     * This method performs the actual HTTP delivery and handles the response.
     * It updates the delivery record with the result and schedules retries if needed.
     *
     * @param WebhookEventRecord $event The event to dispatch
     */
    public function dispatchEvent(WebhookEventRecord $event): void
    {
        $subscriptions = $this->getSubscriptionsForEvent($event->eventType);

        foreach ($subscriptions as $subscription) {
            $this->dispatchToSubscription($event, $subscription);
        }
    }

    /**
     * Insert a new webhook event into the database.
     *
     * @param string $eventType Event type
     * @param array<string, mixed> $payload Event payload
     *
     * @return int Inserted event ID
     */
    private function insertEvent(string $eventType, array $payload): int
    {
        $payloadJson = json_encode($payload, JSON_THROW_ON_ERROR);

        $this->db->query(
            "INSERT INTO webhook_events (event_type, payload, created_at) VALUES (?, ?, NOW(6))",
            [$eventType, $payloadJson]
        );

        return (int) $this->db->lastInsertId();
    }

    /**
     * Persist deliveries for all matching subscriptions — nothing more.
     *
     * ONE multi-VALUES INSERT creates every delivery row (finding -042: the
     * pre-fix path paid one INSERT plus one re-SELECT per subscription on
     * the hot emit path). Since S-server-plugins-16 the emit call pays no
     * delivery work at all beyond that: the zero-delay per-delivery Timer
     * this method used to arm executed its POST on the SERVING worker's
     * next tick, which is the stall the finding names. Migration 133 makes
     * every row due-at-birth, so the dedicated count=1 drain seat
     * ({@see WebhookRetrySweeperWorker} → {@see self::sweepDueDeliveries()})
     * is the first-attempt executor, and the first-attempt latency is one
     * poll interval by design (finding -019).
     *
     * @param int $eventId Event ID
     * @param string $eventType Event type
     */
    private function queueDeliveries(int $eventId, string $eventType): void
    {
        $subscriptions = $this->getSubscriptionsForEvent($eventType);
        if ($subscriptions === []) {
            return;
        }

        $urls = array_map(static fn (WebhookSubscriptionRecord $s): string => $s->url, $subscriptions);
        $this->insertDeliveryBatch($eventId, $urls);
    }

    /**
     * Insert delivery records for a batch of URLs in ONE statement.
     *
     * The ids come from lastInsertId() plus positional offset: a single
     * multi-row VALUES INSERT allocates its AUTO_INCREMENT values
     * consecutively — InnoDB's documented bulk-allocation behavior for a
     * known-count statement (the estate never sets innodb_autoinc_lock_mode,
     * so MySQL 8.0's default interleaved mode applies, under which ids are
     * still consecutive within one multi-row INSERT). The claim is pinned
     * against a real MySQL by
     * {@see \Phlix\Tests\Integration\Webhooks\WebhookDeliveryBatchIdSequenceRealDbTest};
     * the unit path in {@see \Phlix\Tests\Unit\Webhooks\WebhookServiceTest}
     * asserts the statement shape (one INSERT, N value groups, flattened
     * params).
     * next_retry_at is intentionally unlisted: the column default
     * CURRENT_TIMESTAMP(6) (migration 133) stamps due-at-birth.
     *
     * @param int $eventId Event ID
     * @param list<string> $webhookUrls Target URLs, insertion order
     *
     * @return list<WebhookDeliveryRecord> Hydrated records, same order
     */
    private function insertDeliveryBatch(int $eventId, array $webhookUrls): array
    {
        $placeholders = [];
        $params = [];
        foreach ($webhookUrls as $url) {
            $placeholders[] = "(?, ?, 1, '" . WebhookDeliveryRecord::STATUS_PENDING . "', NOW(6))";
            $params[] = $eventId;
            $params[] = $url;
        }

        $this->db->query(
            "INSERT INTO webhook_deliveries (event_id, webhook_url, attempt, status, created_at) VALUES "
            . implode(', ', $placeholders),
            $params
        );

        $baseId = (int) $this->db->lastInsertId();
        // S-server-plugins-25: materialization of rows whose created_at the
        // DB just stamped NOW(6) (UTC) — mint on the same axis, not the host
        // clock, so the in-memory DTO and the stored column can't disagree.
        $now = StampClock::now();

        $deliveries = [];
        foreach ($webhookUrls as $offset => $url) {
            $deliveries[] = new WebhookDeliveryRecord(
                id: $baseId + $offset,
                eventId: $eventId,
                webhookUrl: $url,
                attempt: 1,
                status: WebhookDeliveryRecord::STATUS_PENDING,
                responseCode: null,
                responseBody: null,
                nextRetryAt: null,
                createdAt: $now,
                deliveredAt: null,
            );
        }

        return $deliveries;
    }

    /**
     * Dispatch delivery to a specific subscription (synchronous path).
     *
     * @param WebhookEventRecord $event Event to deliver
     * @param WebhookSubscriptionRecord $subscription Target subscription
     */
    private function dispatchToSubscription(WebhookEventRecord $event, WebhookSubscriptionRecord $subscription): void
    {
        $deliveries = $this->insertDeliveryBatch($event->id, [$subscription->url]);
        $this->processDelivery($event->id, $event->eventType, $event->payload, $deliveries[0]);
    }

    /**
     * Atomically claim one due delivery row for execution.
     *
     * The WHERE mirrors the sweeper SELECT (both arms below), keyed by id:
     * a due pending/failed row (or an executor whose lease expired) flips
     * to 'processing' with a fresh lease stamp. The write rowcount IS the
     * verdict — the single-winner law is {@see WriteResult::affectedRows()}
     * >= 1 (wroteNothing() deliberately does not answer the zero-rowcount
     * question; see the shared class's measured contract). Exactly one
     * concurrent claimer can observe it.
     *
     * The guard is attempt <= MAX_ATTEMPTS (the stored attempt is the
     * number of the NEXT execution: rows are inserted at 1, and the retry
     * arm of {@see self::handleFailedDelivery()} bumps before re-scheduling,
     * so a pending row at 3 owes its third POST).
     */
    private function claimDelivery(int $deliveryId): bool
    {
        $result = $this->db->query(
            "UPDATE webhook_deliveries SET status = '" . self::STATUS_PROCESSING . "', " .
            "next_retry_at = DATE_ADD(NOW(6), INTERVAL ? SECOND) " .
            "WHERE id = ? AND attempt <= ? AND (" .
            "(status IN ('" . WebhookDeliveryRecord::STATUS_PENDING . "', '" . self::STATUS_PROCESSING . "') " .
            "AND (next_retry_at IS NULL OR next_retry_at <= NOW(6))) " .
            "OR (status = '" . WebhookDeliveryRecord::STATUS_FAILED . "' AND attempt < ?))",
            [
                self::DELIVERY_LEASE_SECONDS,
                $deliveryId,
                WebhookDeliveryRecord::MAX_ATTEMPTS,
                WebhookDeliveryRecord::MAX_ATTEMPTS,
            ]
        );

        // Single-winner law: an UPDATE's measured answer is the rowCount int,
        // and 0 rows means another executor already holds (or landed) it.
        // wroteNothing() is NOT that predicate — see the shared class.
        return WriteResult::affectedRows($result) >= 1;
    }

    /**
     * Process one delivery attempt, claim first (finding -008).
     *
     * The row arrives hydrated from its caller (the sweeper SELECT, or the
     * synchronous legacy dispatch surface) — no read-back. Losing the claim
     * means another executor owns the row and this callback is a no-op; that
     * is the double-POST cure. Since S-server-plugins-16 every production
     * caller of this method runs on the drain seat
     * ({@see self::sweepDueDeliveries()}), never on a serving worker's tick.
     *
     * @param int $eventId Event ID
     * @param string $eventType Event type
     * @param array<string, mixed> $payload Event payload
     * @param WebhookDeliveryRecord $delivery Hydrated delivery record
     *
     * @return bool True when this call won the claim and attempted a POST.
     */
    private function processDelivery(
        int $eventId,
        string $eventType,
        array $payload,
        WebhookDeliveryRecord $delivery,
    ): bool {
        if (!$this->claimDelivery($delivery->id)) {
            // Another executor holds (or already landed) this row —
            // standing down IS the correctness behaviour, not a loss.
            return false;
        }

        // Claim won: normalize the ladder posture. A sweeper may have
        // recovered a 'failed' row (externally reset attempt) or a lease-
        // expired 'processing' row; holding the lease makes this executor
        // the pending-path owner from here (the persisted row is already
        // 'processing' after the claim UPDATE).
        if ($delivery->status !== WebhookDeliveryRecord::STATUS_PENDING) {
            $delivery = new WebhookDeliveryRecord(
                id: $delivery->id,
                eventId: $delivery->eventId,
                webhookUrl: $delivery->webhookUrl,
                attempt: $delivery->attempt,
                status: WebhookDeliveryRecord::STATUS_PENDING,
                responseCode: $delivery->responseCode,
                responseBody: $delivery->responseBody,
                nextRetryAt: $delivery->nextRetryAt,
                createdAt: $delivery->createdAt,
                deliveredAt: $delivery->deliveredAt,
            );
        }

        // Moment-of-use SSRF re-validation (SRV-M20): mirror the sibling
        // WebhookDispatcher doctrine — a stored row poisoned after creation
        // (or via a direct DB write/restore) must never reach internal space,
        // and every retry re-evaluates it at check time (connect-time rebind
        // inside the guard→socket window is the disclosed bounded residual).
        $refusal = $this->ssrfRefusal($delivery);
        if ($refusal !== null) {
            $this->handleFailedDelivery($delivery, $refusal, $eventId, $eventType, $payload);
            return true;
        }

        // V2 signing gate (findings -033/-035): deliveries are never sent
        // unsigned. The service-path rows store only event_id + webhook_url
        // (no subscription FK), so the secret is re-derived from the live
        // subscription row at moment-of-use — the same window the SSRF guard
        // just re-checked. A NULL/empty secret (direct DB write, restore,
        // legacy row never backfilled) refuses the attempt and records the
        // failure; it must NOT fall through to an unsigned POST.
        $secret = $this->subscriptionSecretForUrl($delivery->webhookUrl);
        if ($secret === null || $secret === '') {
            $message = 'Webhook delivery refused: no signing secret on record for this subscription'
                . ' (deliveries are never sent unsigned)';
            $this->logger->warning('Webhook delivery refused without a signing secret', [
                'delivery_id' => $delivery->id,
                'event_id' => $eventId,
            ]);
            $this->handleFailedDelivery($delivery, [
                'success' => false,
                'response_code' => null,
                'response_body' => $message,
                'error' => $message,
            ], $eventId, $eventType, $payload);
            return true;
        }

        // Sign EXACTLY the bytes the transport will send: encode the envelope
        // once, feed the same string to the signature and the POST. The
        // envelope carries event_id + delivery_id INSIDE the signed material,
        // so a receiver verifying the header verifies those identities —
        // tampering with a captured event id invalidates the header (-035).
        $body = json_encode([
            'event_type' => $eventType,
            'payload' => $payload,
            'event_id' => $eventId,
            'delivery_id' => $delivery->id,
            'timestamp' => (new DateTimeImmutable())->format(DateTimeImmutable::ATOM),
        ], JSON_THROW_ON_ERROR);

        $httpResponse = $this->httpClient->postWithHeaders(
            $delivery->webhookUrl,
            [
                'Content-Type' => 'application/json',
                'X-Phlix-Event' => $eventType,
                'X-Phlix-Delivery' => (string) $delivery->id,
                WebhookEvent::TIMESTAMPED_SIGNATURE_HEADER => WebhookEvent::signTimestampedBody(
                    $secret,
                    $body,
                    $this->deliveryClockSeconds()
                ),
            ],
            $body
        );

        if ($httpResponse['success']) {
            $this->markDelivered($delivery->id, $httpResponse['response_code'], $httpResponse['response_body']);
        } else {
            $this->handleFailedDelivery($delivery, $httpResponse, $eventId, $eventType, $payload);
        }

        return true;
    }

    /**
     * SSRF refusal probe for one stored delivery row (SRV-M20).
     *
     * Returns the synthesized failed-httpResponse when the guard refuses the
     * URL — feed it to {@see self::handleFailedDelivery()} so the attempt is
     * recorded, the admin-visible response_body names the block, and the
     * standard backoff re-checks at the next moment of use. Null means the
     * URL passed the guard.
     *
     * @return array<string, mixed>|null
     */
    private function ssrfRefusal(WebhookDeliveryRecord $delivery): ?array
    {
        try {
            SsrfGuard::assertPublicUrl($delivery->webhookUrl);
        } catch (InvalidArgumentException $e) {
            // SRV-m44: the guard's refusal message quotes the full URL it
            // examined; this one is logged AND persisted into the admin-visible
            // webhook_deliveries.response_body. Redact the destination with the
            // estate idiom (shared with the WebhookDispatcher delivery leg) —
            // the verdict's host/IP prose, which is the informative part,
            // survives.
            $message = 'SSRF guard blocked URL: '
                . str_replace($delivery->webhookUrl, '<destination-redacted>', $e->getMessage());
            $this->logger->warning('Webhook delivery refused by SSRF guard', [
                'delivery_id' => $delivery->id,
                'error' => $message,
            ]);
            return [
                'success' => false,
                'response_code' => null,
                'response_body' => $message,
                'error' => $message,
            ];
        }

        return null;
    }

    /**
     * Signing secret for the subscription registered at $url, or null.
     *
     * Delivery rows carry the URL, not the subscription id, so the secret
     * is re-derived by URL match at moment-of-use. Duplicate registrations
     * of one URL resolve deterministically to the lowest id (ORDER BY id
     * LIMIT 1) so a receiver that stored the minted secret for the first
     * row keeps validating. is_active = TRUE mirrors the delivery fan-out
     * (a deactivated subscription receives nothing anyway). A row without
     * a secret — the migration-135 NULL or an empty value written by a
     * direct DB edit — returns null and refuses the delivery upstream.
     */
    private function subscriptionSecretForUrl(string $url): ?string
    {
        /** @var array<array<string, mixed>> $rows */
        $rows = $this->db->query(
            "SELECT secret FROM webhook_subscriptions WHERE url = ? AND is_active = TRUE ORDER BY id LIMIT 1",
            [$url]
        );

        $secret = $rows[0]['secret'] ?? null;

        return is_string($secret) ? $secret : null;
    }

    /**
     * Clock seam for the V2 stamp: one wall-clock second per delivery
     * attempt, mirroring {@see WebhookDispatcher::nowSeconds()} — retry
     * re-dispatches sign with a FRESH timestamp so a replayed capture ages
     * out of the receiver's tolerance window. Protected for test override
     * (the same seam idiom); production never injects it.
     */
    protected function deliveryClockSeconds(): int
    {
        return time();
    }

    /**
     * Mark a delivery as successfully delivered.
     *
     * Scoped to the claimed state: each attempt's write lands only while that
     * attempt still holds the lease. A late zombie write from an executor
     * whose lease expired can still land if the sweeper lawfully re-claimed
     * the row (it is 'processing' again under the new holder) — outcomes
     * nevertheless converge: per-attempt single-winner plus at-least-once
     * delivery, and terminal transitions never race a live claim.
     *
     * @param int $deliveryId Delivery ID
     * @param int|null $responseCode HTTP response code
     * @param string|null $responseBody HTTP response body (trimmed to the
     *        webhook display bound before it is stored — S-server-plugins-14)
     */
    private function markDelivered(int $deliveryId, ?int $responseCode, ?string $responseBody): void
    {
        // S-server-plugins-14 (finding phlix-server-plugins-009): the stored
        // body never exceeds the subsystem display bound at rest.
        $boundedBody = $responseBody === null
            ? null
            : WebhookHttpClient::truncateResponseBody($responseBody);

        $this->db->query(
            "UPDATE webhook_deliveries SET status = 'delivered', response_code = ?, " .
            "response_body = ?, delivered_at = NOW(6) WHERE id = ? AND status = '" . self::STATUS_PROCESSING . "'",
            [$responseCode, $boundedBody, $deliveryId]
        );

        $this->logger->debug('Webhook delivered', [
            'delivery_id' => $deliveryId,
            'response_code' => $responseCode,
        ]);
    }

    /**
     * Handle a failed delivery attempt.
     *
     * If retries remain, releases the claim (status back to 'pending' with
     * the bumped attempt and jittered next_retry_at) and arms the in-process
     * one-shot retry timer with the REBUILT record — the closure path that
     * replaced retryDelivery()'s re-SELECT (finding -042). Otherwise the row
     * moves to the terminal 'failed' state. Both writes are scoped to
     * status='processing': this executor holds the lease it is releasing;
     * an executor whose lease already expired (a hung POST outliving
     * DELIVERY_LEASE_SECONDS) writes nothing and arms nothing, because the
     * sweeper may already own the row.
     *
     * @param WebhookDeliveryRecord $delivery Delivery record
     * @param array<string, mixed> $httpResponse HTTP response data
     * @param int $eventId Event ID (for the retry closure's POST envelope)
     * @param string $eventType Event type (for the retry closure's POST envelope)
     * @param array<string, mixed> $payload Event payload (for the retry closure's POST envelope)
     */
    private function handleFailedDelivery(
        WebhookDeliveryRecord $delivery,
        array $httpResponse,
        int $eventId,
        string $eventType,
        array $payload,
    ): void {
        $nextAttempt = $delivery->attempt + 1;

        if ($delivery->canRetry()) {
            // SV-4.4 / S-F10: compute the jittered delay ONCE and thread it
            // through both the persisted `next_retry_at` timestamp and the
            // retry Timer below, so they can never drift apart (each call to
            // calculateNextRetryDelaySeconds()/calculateNextRetryAt() draws a
            // fresh random jitter).
            //
            // S-server-plugins-25 (finding phlix-server-plugins-045) moves the
            // persisted half onto the same MySQL clock that already owns this
            // row's created_at/delivered_at: the ONE $delaySeconds integer is
            // bound into DATE_ADD(NOW(6), INTERVAL ? SECOND) instead of a
            // PHP-minted timestamp string. Single-source becomes structural —
            // column and Timer consume literally the same integer — and a NULL
            // delay propagates to a NULL column exactly as the old `= ?`
            // binding did (DATE_ADD(NULL interval) IS NULL, measured on
            // MySQL 8.0.46). The in-memory $nextRetryAt stays on the
            // StampClock (UTC) axis so it matches the stored value it mirrors.
            $delaySeconds = $delivery->calculateNextRetryDelaySeconds();
            $nextRetryAt = $delaySeconds !== null
                ? $delivery->calculateNextRetryAt(StampClock::now(), $delaySeconds)
                : null;

            // S-server-plugins-14 (finding phlix-server-plugins-009): the
            // stored body never exceeds the subsystem display bound at rest.
            $storedBody = RowMap::nullableStr($httpResponse, 'response_body');
            $storedBody = $storedBody === null
                ? null
                : WebhookHttpClient::truncateResponseBody($storedBody);

            $this->db->query(
                "UPDATE webhook_deliveries SET attempt = ?, response_code = ?, response_body = ?, " .
                "next_retry_at = DATE_ADD(NOW(6), INTERVAL ? SECOND), " .
                "status = '" . WebhookDeliveryRecord::STATUS_PENDING . "' " .
                "WHERE id = ? AND status = '" . self::STATUS_PROCESSING . "'",
                [
                    $nextAttempt,
                    $httpResponse['response_code'],
                    $storedBody,
                    $delaySeconds,
                    $delivery->id,
                ]
            );

            // Schedule retry via a ONE-SHOT timer (the literal `false` 4th arg
            // is what makes it one-shot — Workerman timers repeat by default).
            // The record passed forward carries the bumped attempt; the row
            // itself was just released back to 'pending' above.
            //
            // Post S-server-plugins-16 this is the ONLY in-process arm left in
            // the service (emit is persistence-only), and it can only fire on
            // the seat that just ran the POST — the drain worker, or a caller
            // of the synchronous legacy dispatch surface. It stays exactly
            // what S-server-plugins-10 made it: a latency optimization whose
            // loss the sweeper already survives.
            if ($delaySeconds !== null) {
                $retryRecord = new WebhookDeliveryRecord(
                    id: $delivery->id,
                    eventId: $delivery->eventId,
                    webhookUrl: $delivery->webhookUrl,
                    attempt: $nextAttempt,
                    status: WebhookDeliveryRecord::STATUS_PENDING,
                    responseCode: RowMap::nullableIntFromNumeric($httpResponse, 'response_code'),
                    responseBody: RowMap::nullableStr($httpResponse, 'response_body'),
                    nextRetryAt: $nextRetryAt,
                    createdAt: $delivery->createdAt,
                    deliveredAt: null,
                );

                Timer::add((float) $delaySeconds, function () use ($eventId, $eventType, $payload, $retryRecord): void {
                    $this->failSafe('retry delivery ' . $retryRecord->id, function () use (
                        $eventId,
                        $eventType,
                        $payload,
                        $retryRecord
                    ): void {
                        $this->processDelivery($eventId, $eventType, $payload, $retryRecord);
                    });
                }, [], false);
            }

            $this->logger->debug('Webhook delivery failed, scheduled retry', [
                'delivery_id' => $delivery->id,
                'attempt' => $delivery->attempt,
                'next_retry_at' => $nextRetryAt?->format(DateTimeImmutable::ATOM),
            ]);
        } else {
            // S-server-plugins-14: same display bound on the terminal write
            // as the retry arm above.
            $storedBody = RowMap::nullableStr($httpResponse, 'response_body');
            $storedBody = $storedBody === null
                ? null
                : WebhookHttpClient::truncateResponseBody($storedBody);

            $this->db->query(
                "UPDATE webhook_deliveries SET status = 'failed', response_code = ?, " .
                "response_body = ? WHERE id = ? AND status = '" . self::STATUS_PROCESSING . "'",
                [
                    $httpResponse['response_code'],
                    $storedBody,
                    $delivery->id,
                ]
            );

            $this->logger->warning('Webhook delivery permanently failed', [
                'delivery_id' => $delivery->id,
                'response_code' => $httpResponse['response_code'],
                'error' => $httpResponse['error'],
            ]);
        }
    }

    /**
     * Create a new webhook subscription — with its signing secret.
     *
     * Service-layer SSRF law (SRV-M20): the admin controller already
     * refuses non-public URLs, but this service must not trust its caller —
     * any future non-admin writer, and every direct code path around the
     * controller, are guarded here too. Throws the same
     * {@see InvalidArgumentException} the controller maps to its 400
     * validation envelope, so the wire shape is unchanged.
     *
     * Every subscription carries a `secret` from birth (migration 135): it
     * is the key for the `X-Phlix-Signature-V2` stamp on every delivery to
     * this URL, so an empty one is never accepted. Callers that do not pass
     * one get a freshly minted `bin2hex(random_bytes(32))` (64 hex chars);
     * the minted value is visible to the caller ONLY through the return of
     * this call chain — the admin surface reveals it exactly once, in the
     * create response, and never on any read/list wire (findings -033/-035;
     * the record's jsonSerialize/toArray omit it by law).
     *
     * @param string $url Webhook endpoint URL
     * @param array<string> $events Array of subscribed event types
     * @param string|null $secret Explicit signing secret (null: mint one)
     *
     * @return int New subscription ID
     *
     * @throws InvalidArgumentException When the URL is not a safe public http(s) target,
     *         or a provided secret is empty / not a string of at most 255 chars.
     */
    public function createSubscription(string $url, array $events, ?string $secret = null): int
    {
        SsrfGuard::assertPublicUrl($url);

        if ($secret === null) {
            $secret = bin2hex(random_bytes(32));
        } elseif ($secret === '' || strlen($secret) > 255) {
            throw new InvalidArgumentException(
                'Webhook subscription secret must be a non-empty string of at most 255 characters'
            );
        }

        $eventsJson = json_encode($events, JSON_THROW_ON_ERROR);

        $this->db->query(
            "INSERT INTO webhook_subscriptions (url, events, secret, is_active, created_at, updated_at) " .
            "VALUES (?, ?, ?, TRUE, NOW(), NOW())",
            [$url, $eventsJson, $secret]
        );

        $this->logger->info('Webhook subscription created', [
            'url' => $url,
            'events' => $events,
        ]);

        return (int) $this->db->lastInsertId();
    }

    /**
     * Delete a webhook subscription.
     *
     * Returns WRITE TRUTH (finding -032): the DELETE's affected-row count
     * decides the result, so a missing id answers false and the admin
     * controller can answer 404 instead of always-204 theater.
     *
     * @param int $subscriptionId Subscription ID
     *
     * @return bool True if deleted, false if no row matched
     */
    public function deleteSubscription(int $subscriptionId): bool
    {
        $result = $this->db->query(
            "DELETE FROM webhook_subscriptions WHERE id = ?",
            [$subscriptionId]
        );
        $deleted = WriteResult::affectedRows($result) >= 1;

        $this->logger->info('Webhook subscription deleted', [
            'subscription_id' => $subscriptionId,
            'deleted' => $deleted,
        ]);

        return $deleted;
    }

    /**
     * List all webhook subscriptions.
     *
     * @return list<WebhookSubscriptionRecord> All subscriptions
     */
    public function listSubscriptions(): array
    {
        /** @var array<array<string, mixed>> $rows */
        $rows = $this->db->query(
            "SELECT id, url, events, is_active, created_at, updated_at " .
            "FROM webhook_subscriptions ORDER BY created_at DESC"
        );

        $subscriptions = [];
        foreach ($rows as $row) {
            /** @var array<string, mixed> $row */
            $subscriptions[] = WebhookSubscriptionRecord::fromRow($row);
        }

        return $subscriptions;
    }

    /**
     * Get deliveries for a specific event.
     *
     * @param int $eventId Event ID
     *
     * @return list<WebhookDeliveryRecord> Delivery records
     */
    public function getDeliveriesForEvent(int $eventId): array
    {
        /** @var array<array<string, mixed>> $rows */
        $rows = $this->db->query(
            "SELECT id, event_id, webhook_url, attempt, status, response_code, " .
            "response_body, next_retry_at, created_at, delivered_at " .
            "FROM webhook_deliveries WHERE event_id = ? ORDER BY created_at",
            [$eventId]
        );

        $deliveries = [];
        foreach ($rows as $row) {
            /** @var array<string, mixed> $row */
            $deliveries[] = WebhookDeliveryRecord::fromRow($row);
        }

        return $deliveries;
    }

    /**
     * Get due, claimable deliveries (the recovery query — admin listing).
     *
     * Pre-fix this required `next_retry_at IS NOT NULL`, which made every
     * crash-before-first-tick row invisible here AND to any picker-upper —
     * the exact orphan class finding -007 names. NULL now means "due at
     * birth" (legacy rows) and due pending/failed rows are returned; the
     * 'processing' state is deliberately excluded from the listing's
     * pending/failed arms even though the sweeper may re-claim an expired
     * lease — admins see the backlog that owes action, not rows currently
     * in flight by lease design.
     *
     * @return list<WebhookDeliveryRecord> Deliveries due for retry
     */
    public function getPendingRetries(): array
    {
        /** @var array<array<string, mixed>> $rows */
        $rows = $this->db->query(
            "SELECT id, event_id, webhook_url, attempt, status, response_code, " .
            "response_body, next_retry_at, created_at, delivered_at " .
            "FROM webhook_deliveries " .
            "WHERE status IN ('" . WebhookDeliveryRecord::STATUS_PENDING . "', '"
            . WebhookDeliveryRecord::STATUS_FAILED . "') " .
            "AND attempt <= ? AND (next_retry_at IS NULL OR next_retry_at <= NOW(6))",
            [WebhookDeliveryRecord::MAX_ATTEMPTS]
        );

        $deliveries = [];
        foreach ($rows as $row) {
            /** @var array<string, mixed> $row */
            $deliveries[] = WebhookDeliveryRecord::fromRow($row);
        }

        return $deliveries;
    }

    /**
     * Sweep and deliver due/backlogged rows (the sweeper worker's job body —
     * and since S-server-plugins-16, the production executor of EVERY
     * delivery, first attempt included: emit is persistence-only).
     *
     * Called from the count=1 webhook-retry-sweep worker's main-stack timer
     * tick, the client's fork in {@see
     * WebhookHttpClient::postWithHeaders()} routes https to the verified
     * blocking cURL arm (docs/dev/BLOCKING_IO_EXCEPTIONS.md Exception 2) and
     * rows drain serially — worst case {@see self::SWEEP_BATCH_SIZE} rows ×
     * ≤15 s each per poll, a cost paid entirely on this one seat, never on a
     * serving worker. When a caller drives this method from inside a
     * coroutine (the acceptance harness, or any future coroutine-native
     * executor) the async arm becomes the live path wherever it is legal —
     * http:// on any loop shape, https only off the Swoole loop. This method
     * never starts a nested event loop itself: while the loop shape forces
     * blocking, the drain is serialized honestly (the S-server-metadata-08
     * doctrine), not faked with phantom concurrency.
     *
     * SELECT + JOIN loads each row AND its event envelope in ONE query per
     * batch (pre-fix recovery needed per-row delivery and event re-reads);
     * each row is then run through {@see self::processDelivery()}, whose
     * claim UPDATE is the concurrency gate — a row a live in-process retry
     * timer grabs first simply loses the claim and is skipped, not corrupted.
     * The predicate is the sweeper's due-ness law (mirrors the claim
     * WHERE, finding -007):
     *   - due pending rows (next_retry_at NULL or <= NOW(6)) — restart
     *     backlogs, fresh emit rows, and crash-before-first-tick rows;
     *   - lease-expired processing rows — crashed executors;
     *   - failed rows whose attempt was reset below MAX externally.
     *
     * @return int Rows this call won the claim for and attempted.
     */
    public function sweepDueDeliveries(int $limit = self::SWEEP_BATCH_SIZE): int
    {
        /** @var array<array<string, mixed>> $rows */
        $rows = $this->db->query(
            "SELECT d.id, d.event_id, d.webhook_url, d.attempt, d.status, d.response_code, " .
            "d.response_body, d.next_retry_at, d.created_at, d.delivered_at, " .
            "e.event_type AS sweep_event_type, e.payload AS sweep_event_payload " .
            "FROM webhook_deliveries d " .
            "INNER JOIN webhook_events e ON e.id = d.event_id " .
            "WHERE d.attempt <= ? AND (" .
            "(d.status IN ('" . WebhookDeliveryRecord::STATUS_PENDING . "', '" . self::STATUS_PROCESSING . "') " .
            "AND (d.next_retry_at IS NULL OR d.next_retry_at <= NOW(6))) " .
            "OR (d.status = '" . WebhookDeliveryRecord::STATUS_FAILED . "' AND d.attempt < ?)) " .
            "ORDER BY d.id ASC LIMIT ?",
            [
                WebhookDeliveryRecord::MAX_ATTEMPTS,
                WebhookDeliveryRecord::MAX_ATTEMPTS,
                $limit,
            ]
        );

        $attempted = 0;
        foreach ($rows as $row) {
            /** @var array<string, mixed> $row */
            $eventType = $row['sweep_event_type'] ?? null;
            if (!is_string($eventType) || $eventType === '') {
                continue;
            }

            // One poisoned row (unparseable payload JSON) must not abort the
            // batch — every later row still gets its claim chance.
            try {
                $rawPayload = $row['sweep_event_payload'] ?? '{}';
                $decoded = is_string($rawPayload)
                    ? json_decode($rawPayload, true, 512, JSON_THROW_ON_ERROR)
                    : $rawPayload;
                $payload = is_array($decoded) ? $decoded : [];

                $delivery = WebhookDeliveryRecord::fromRow($row);
                if ($this->processDelivery($delivery->eventId, $eventType, $payload, $delivery)) {
                    $attempted++;
                }
            } catch (Throwable $e) {
                // census: S-server-once-26 allow-list — belt-before-logger containment
                // (finding plugins-020): stderr first so a logger failure still leaves a trace.
                error_log(
                    'WebhookService: sweeper row '
                    . (string) RowMap::intFromNumeric($row, 'id', 0)
                    . ' skipped: ' . $e->getMessage(),
                );
                $this->failSafe('sweeper row logging', function () use ($row, $e): void {
                    $this->logger->error('WebhookService: sweeper row skipped', [
                        'delivery_id' => $row['id'] ?? null,
                        'error' => $e->getMessage(),
                    ]);
                });
            }
        }

        return $attempted;
    }

    /**
     * Run one timer-callback body never letting a throw escape (finding -020).
     *
     * An uncaught Throwable inside a Workerman Timer callback is not
     * contained: it propagates out of the event loop and takes the whole
     * worker with it, killing every other delivery (and every unrelated
     * timer) this process serves. Each callback body therefore funnels
     * through here — the death is LOGGED (error_log first, because a
     * logger-internal failure must still leave a trace, then the structured
     * channel) and swallowed; the worker keeps ticking.
     *
     * @param callable(): void $work
     */
    private function failSafe(string $context, callable $work): void
    {
        try {
            $work();
        } catch (Throwable $e) {
            // census: S-server-once-26 allow-list — belt-before-logger containment
            // (finding plugins-020): stderr first so a logger failure still leaves a trace.
            error_log('WebhookService: contained timer failure in ' . $context . ': ' . $e->getMessage());
            try {
                $this->logger->error('WebhookService: contained timer failure', [
                    'context' => $context,
                    'error' => $e->getMessage(),
                ]);
            } catch (Throwable) {
                // The logger itself threw — error_log above already recorded.
            }
        }
    }
}
