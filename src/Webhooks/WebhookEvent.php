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
use Phlix\Shared\Security\Hmac;

/**
 * An immutable webhook event plus its delivery signing helpers.
 *
 * ## Which deliveries sign (unified: BOTH subsystems sign, since 135)
 *
 * The server runs two webhook delivery subsystems and EVERY delivery of
 * BOTH now stamps the timestamped V2 header below over its exact raw body
 * bytes. This class is the single wire-format authority for both paths
 * (findings phlix-server-plugins-033/-035, step S-server-plugins-15):
 *
 *  - {@see WebhookDispatcher} (the `webhooks` table, per-row `secret`,
 *    managed via `/api/v1/admin/webhooks`) is the LEGACY signed-registry
 *    path: it stamps BOTH the legacy header and the V2 header. As of the
 *    current code its only live production delivery is the admin
 *    `POST /api/v1/admin/webhooks/{id}/test` button —
 *    {@see WebhookDispatcher::dispatch()} has no domain-event producer;
 *    wiring one (or merging the subsystems) is an open owner decision.
 *  - {@see WebhookService} (the `webhook_subscriptions` table — the
 *    CANONICAL subsystem, managed via `/api/v1/admin/webhooks/subscriptions`
 *    and fed by EVERY domain event through {@see WebhookEventSubscriber})
 *    stamps the V2 header with the subscription's own `secret` (column
 *    from migration 135, minted at create). A delivery whose subscription
 *    carries no secret is REFUSED before any HTTP: unsigned deliveries
 *    never leave this server. The service's envelope body itself carries
 *    `event_id` and `delivery_id`, so a receiver that verifies the
 *    signature provably binds those identities — tampering with a captured
 *    envelope's event id invalidates its header (finding -035's id-binding
 *    leg, pinned by the WebhookService tests).
 *
 * ## Signature wire format
 *
 * Signatures cover the EXACT raw request-body bytes, so "what was signed"
 * and "what was sent" are the same value by construction. Dispatcher-path
 * bytes are the JSON encoding of {@see self::toArray()} produced by
 * {@see self::serializedPayload()}; service-path bytes are the envelope
 * JSON the service encodes itself — which is why the V2 signer is
 * body-argument static ({@see self::signTimestampedBody()}).
 *
 *  - `X-Phlix-Signature: sha256=<hex>` — LEGACY (dispatcher path only).
 *    The HMAC covers the payload ONLY, so a captured delivery is
 *    replay-immortal: it carries no notion of when it was signed. It is
 *    therefore NO LONGER TRUSTED BY DEFAULT — {@see self::verify()}
 *    rejects it unless the caller explicitly opts in ($allowLegacy).
 *    Still EMITTED byte-identical on the dispatcher path so
 *    already-deployed receivers keep validating until they rotate.
 *
 *  - `X-Phlix-Signature-V2: t=<unix>,v1=<hex>` — Stripe-style, now sent
 *    on EVERY delivery of BOTH paths. `v1` is the HMAC-SHA256 over the
 *    string `"<t>.<body>"`, binding the signature to the delivery
 *    timestamp. Receivers MUST additionally enforce timestamp freshness
 *    (a tolerance window) or the timestamp buys nothing —
 *    {@see self::verify()} implements exactly that check and is the
 *    reference for receiver implementations.
 *
 * Retry re-dispatches sign with a FRESH timestamp (both subsystems stamp
 * `time()` per attempt), so a replayed capture carries a stale `t=` and
 * fails the tolerance window.
 */
class WebhookEvent
{
    /**
     * Legacy header: `sha256=<hmac over the raw body>`, no timestamp.
     */
    public const SIGNATURE_HEADER = 'X-Phlix-Signature';

    /**
     * Timestamped header: `t=<unix-seconds>,v1=<hmac over "t.body">`.
     */
    public const TIMESTAMPED_SIGNATURE_HEADER = 'X-Phlix-Signature-V2';

    /**
     * Default receiver-side freshness window, in seconds. A V2 header
     * whose `t=` is further than this from the verifier's now (in the
     * past OR the future) is rejected.
     */
    public const DEFAULT_TOLERANCE_SECONDS = 300;

    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        public readonly string $eventType,
        public readonly array $payload,
        public readonly DateTimeImmutable $occurredAt,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'event_type' => $this->eventType,
            'payload' => $this->payload,
            'occurred_at' => $this->occurredAt->format(DateTimeImmutable::ATOM),
        ];
    }

    /**
     * The dispatcher path's canonical delivery bytes: the dispatcher's
     * signatures are computed over exactly this string and it sends
     * exactly this string as the raw HTTP body, so "what was signed" and
     * "what was sent" are the same value by construction. (The service
     * path signs its own envelope JSON via the body-argument static
     * {@see self::signTimestampedBody()} — same law, different bytes.)
     */
    public function serializedPayload(): string
    {
        return json_encode($this->toArray(), JSON_THROW_ON_ERROR);
    }

    /**
     * LEGACY signature header value: `sha256=<hex>` over the payload
     * only. Kept byte-identical for already-deployed receivers.
     */
    public function getSignature(string $secret): string
    {
        return Hmac::compute($this->serializedPayload(), $secret, Hmac::SEPARATOR_EQUALS);
    }

    /**
     * Timestamped (V2) header value over EXACT raw request-body bytes:
     * `t=<unix>,v1=<hex>` where `v1` is the HMAC-SHA256 over the string
     * `"<t>.<body>"` — the Stripe-style construction that makes a
     * captured delivery expire. Body-argument static so BOTH webhook
     * subsystems can sign their own outgoing bytes (dispatcher payload
     * via {@see self::getTimestampedSignature()}, service envelope via
     * direct call from {@see WebhookService::processDelivery()}).
     *
     * Kit deviation (recorded at S-server-plugins-15): this leg stays a
     * raw `hash_hmac` because the {@see Hmac} kit emits an ENVELOPED form
     * (`sha256=<hex>` / colon-separated) which the frozen `t=%d,v1=<bare
     * hex>` wire format cannot carry without moving bytes on every
     * receiver. The legacy V1 leg IS kit-adopted ({@see self::getSignature()}
     * and {@see self::verify()}'s legacy arm both go through Hmac).
     */
    public static function signTimestampedBody(string $secret, string $body, int $timestamp): string
    {
        $v1 = hash_hmac('sha256', $timestamp . '.' . $body, $secret);
        return sprintf('t=%d,v1=%s', $timestamp, $v1);
    }

    /**
     * Timestamped (V2) signature header value for THIS event's canonical
     * bytes: `t=<unix>,v1=<hex>` where `v1` is the HMAC-SHA256 over
     * `"<t>.<payload>"`. Delegates to {@see self::signTimestampedBody()}
     * so the dispatcher-path and service-path signatures are computed by
     * one construction; bytes are unchanged from the pre-135 inline form
     * (pinned by the WebhookTestDeliveryTest header-recomputation tests).
     */
    public function getTimestampedSignature(string $secret, int $timestamp): string
    {
        return self::signTimestampedBody($secret, $this->serializedPayload(), $timestamp);
    }

    /**
     * Reference receiver-side verification against the raw body bytes.
     *
     * V2-only BY DEFAULT (finding phlix-server-plugins-035): accepts when
     * the V2 header parses into a numeric `t` within ±$toleranceSeconds of
     * $now AND at least one `v1` candidate matches the recomputed HMAC over
     * `"<t>.<body>"` in constant time. A captured legacy
     * `X-Phlix-Signature` header is replay-immortal, so it is trusted ONLY
     * when the caller explicitly opts in with $allowLegacy = true AND no V2
     * header was supplied (the receiver's deliberate compatibility hatch —
     * deprecated, rotate the receiver instead).
     *
     * @param string      $secret           Shared webhook secret.
     * @param string      $body             Exact raw request-body bytes.
     * @param string|null $timestampedHeader Value of {@see self::TIMESTAMPED_SIGNATURE_HEADER}, if present.
     * @param string|null $legacyHeader      Value of {@see self::SIGNATURE_HEADER}, if present.
     * @param int         $toleranceSeconds Max |now - t| accepted for the V2 header.
     * @param int|null    $now              Verification clock (injectable for tests).
     * @param bool        $allowLegacy      Opt-in hatch to accept a legacy-only delivery (default: reject).
     */
    public static function verify(
        string $secret,
        string $body,
        ?string $timestampedHeader,
        ?string $legacyHeader = null,
        int $toleranceSeconds = self::DEFAULT_TOLERANCE_SECONDS,
        ?int $now = null,
        bool $allowLegacy = false,
    ): bool {
        if ($timestampedHeader !== null && $timestampedHeader !== '') {
            return self::verifyTimestamped($secret, $body, $timestampedHeader, $toleranceSeconds, $now);
        }

        if ($allowLegacy && $legacyHeader !== null && $legacyHeader !== '') {
            return Hmac::verify($body, $legacyHeader, $secret, Hmac::SEPARATOR_EQUALS);
        }

        return false;
    }

    /**
     * Parse + verify a `t=<unix>[,v1=<hex>]+` header value.
     */
    private static function verifyTimestamped(
        string $secret,
        string $body,
        string $header,
        int $toleranceSeconds,
        ?int $now,
    ): bool {
        $timestamp = null;
        $candidates = [];
        foreach (explode(',', $header) as $part) {
            $part = trim($part);
            if (str_starts_with($part, 't=')) {
                $raw = substr($part, 2);
                if (preg_match('/^\d+$/', $raw) !== 1) {
                    return false; // malformed timestamp — fail closed
                }
                $timestamp = (int) $raw;
            } elseif (str_starts_with($part, 'v1=')) {
                $candidates[] = substr($part, 3);
            }
        }

        if ($timestamp === null || $candidates === []) {
            return false;
        }

        $now = $now ?? time();
        if (abs($now - $timestamp) > $toleranceSeconds) {
            return false; // stale (or clock-skewed future) capture — replay window closed
        }

        $expected = hash_hmac('sha256', $timestamp . '.' . $body, $secret);
        foreach ($candidates as $candidate) {
            if (hash_equals($expected, $candidate)) {
                return true;
            }
        }

        return false;
    }
}
