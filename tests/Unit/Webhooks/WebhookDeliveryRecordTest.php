<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Webhooks;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Phlix\Webhooks\WebhookDeliveryRecord;

/**
 * Unit tests for WebhookDeliveryRecord's jittered retry-delay schedule
 * (SV-4.4 / S-F10, ladder truth per finding phlix-server-plugins-029): the
 * rung is keyed by the attempt that just failed — attempt 1 waits 30s,
 * attempt 2 waits 300s, attempt 3 carries the schedule's terminal rung at
 * 1800s (whether a further attempt is scheduled at all is canRetry()/claim
 * policy, pinned in WebhookServiceTest) — and the delay grows across the
 * ladder regardless of the jitter draw.
 */
class WebhookDeliveryRecordTest extends TestCase
{
    private function delivery(int $attempt): WebhookDeliveryRecord
    {
        return new WebhookDeliveryRecord(
            id: 1,
            eventId: 1,
            webhookUrl: 'https://example.com/webhook',
            attempt: $attempt,
            status: WebhookDeliveryRecord::STATUS_PENDING,
            responseCode: 500,
            responseBody: null,
            nextRetryAt: null,
            createdAt: new DateTimeImmutable(),
            deliveredAt: null,
        );
    }

    /**
     * The ladder map itself: RETRY_DELAYS is keyed by the failed attempt
     * number, and the consumer-visible documentation (the const's own
     * comment, the 066/133 migration column comments "30s, 300s, 1800s")
     * agrees with it rung for rung.
     */
    public function testRetryDelaysAreKeyedByAttemptNumber(): void
    {
        $this->assertSame(
            [1 => 30, 2 => 300, 3 => 1800],
            WebhookDeliveryRecord::RETRY_DELAYS,
            'the documented 30s/300s/1800s ladder must stay keyed by attempt (finding -029)',
        );
        $this->assertArrayHasKey(
            WebhookDeliveryRecord::MAX_ATTEMPTS,
            WebhookDeliveryRecord::RETRY_DELAYS,
            'the schedule must carry a rung for every attempt number up to the cap',
        );
    }

    /**
     * Per-transition assertions (finding -029's cure): attempt 1 ⇒ 30s base,
     * attempt 2 ⇒ 300s base, attempt 3 ⇒ 1800s base. Jitter is a uniform
     * +/-20% adjustment, so the possible ranges are [24,36] / [240,360] /
     * [1440,2160] and — critically — never overlap across attempts, so
     * "grows across the ladder" holds regardless of the random draw.
     *
     * Before the cure the lookup was RETRY_DELAYS[attempt + 1]: attempt 1
     * landed in the 300s band and the documented 30s first retry was
     * unreachable. These bands are the regression pin against that shift.
     */
    public function testEachAttemptResolvesItsOwnLadderRung(): void
    {
        for ($i = 0; $i < 50; $i++) {
            $attempt1 = $this->delivery(1)->calculateNextRetryDelaySeconds();
            $attempt2 = $this->delivery(2)->calculateNextRetryDelaySeconds();
            $attempt3 = $this->delivery(3)->calculateNextRetryDelaySeconds();

            $this->assertNotNull($attempt1);
            $this->assertNotNull($attempt2);
            $this->assertNotNull($attempt3);

            // attempt 1 ⇒ the documented FIRST retry: 30s +/-20%.
            $this->assertGreaterThanOrEqual(24, $attempt1);
            $this->assertLessThanOrEqual(36, $attempt1);

            // attempt 2 ⇒ second retry: 300s +/-20%.
            $this->assertGreaterThanOrEqual(240, $attempt2);
            $this->assertLessThanOrEqual(360, $attempt2);

            // attempt 3 ⇒ the schedule's terminal rung: 1800s +/-20%.
            // (Scheduling a fourth POST is canRetry()'s cap, not this
            // function's — pinned in WebhookServiceTest.)
            $this->assertGreaterThanOrEqual(1440, $attempt3);
            $this->assertLessThanOrEqual(2160, $attempt3);

            // The delay grows across the ladder even accounting for jitter:
            // the ranges above never overlap.
            $this->assertLessThan($attempt2, $attempt1);
            $this->assertLessThan($attempt3, $attempt2);
        }
    }

    /**
     * A degenerate row (attempt <= 0, only reachable via an external reset —
     * rows are inserted at attempt 1) clamps into the first rung instead of
     * crashing on a missing key or skipping the ladder's start.
     */
    public function testDegenerateAttemptsClampToTheFirstRung(): void
    {
        for ($i = 0; $i < 20; $i++) {
            foreach ([0, -3] as $attempt) {
                $delay = $this->delivery($attempt)->calculateNextRetryDelaySeconds();
                $this->assertNotNull($delay);
                $this->assertGreaterThanOrEqual(24, $delay);
                $this->assertLessThanOrEqual(36, $delay);
            }
        }
    }

    /**
     * Jitter must vary the delay across calls (not collapse to a single
     * constant value) — otherwise it provides no thundering-herd protection.
     */
    public function testJitterVariesAcrossCalls(): void
    {
        $values = [];
        for ($i = 0; $i < 30; $i++) {
            $values[] = $this->delivery(1)->calculateNextRetryDelaySeconds();
        }

        $this->assertGreaterThan(
            1,
            count(array_unique($values)),
            'jitter must vary the delay, not always return the same value',
        );
    }

    /**
     * Past the schedule's last rung there is no wait to prescribe: the delay
     * is null only for attempt numbers beyond MAX_ATTEMPTS. The three-POST
     * cap itself lives in canRetry() and the claim/sweeper guards — see
     * WebhookServiceTest's terminal-failure pin at attempt = MAX_ATTEMPTS.
     */
    public function testDelayIsNullBeyondTheSchedule(): void
    {
        $this->assertNull(
            $this->delivery(WebhookDeliveryRecord::MAX_ATTEMPTS + 1)->calculateNextRetryDelaySeconds(),
        );
        $this->assertNull(
            $this->delivery(WebhookDeliveryRecord::MAX_ATTEMPTS + 2)->calculateNextRetryDelaySeconds(),
        );
    }

    /**
     * calculateNextRetryAt() must use the SAME delay value the caller
     * precomputed via calculateNextRetryDelaySeconds() when passed as an
     * override — this is what lets WebhookService keep the persisted
     * `next_retry_at` and the scheduled retry Timer consistent (each fresh
     * call to calculateNextRetryDelaySeconds() draws a new random jitter, so
     * calling it twice independently would drift).
     */
    public function testCalculateNextRetryAtUsesTheProvidedDelayOverrideExactly(): void
    {
        $delivery = $this->delivery(1);
        $from = new DateTimeImmutable('2026-01-01 00:00:00');

        $nextRetryAt = $delivery->calculateNextRetryAt($from, 123);

        $this->assertSame('2026-01-01 00:02:03', $nextRetryAt?->format('Y-m-d H:i:s'));
    }

    public function testCalculateNextRetryAtReturnsNullWhenTheLadderIsExhausted(): void
    {
        // Simulates the past-the-schedule case with no override value
        // available: attempt beyond the last rung ⇒ no timestamp.
        $delivery = $this->delivery(WebhookDeliveryRecord::MAX_ATTEMPTS + 1);

        $this->assertNull($delivery->calculateNextRetryAt(null, null));
    }
}
