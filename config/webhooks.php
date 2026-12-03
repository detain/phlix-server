<?php

return [
    'enabled' => true,
    'timeout' => 5,

    /**
     * TCP connect timeout in seconds for outbound webhook deliveries (SV-4.4).
     *
     * Bounded separately from 'timeout': a target that never completes a TCP
     * handshake would otherwise hang for the full request timeout on every
     * delivery/retry attempt.
     *
     * @default 5
     */
    'connect_timeout' => 5,

    'max_retries' => 2,
    // S-plugins-12 (phlix-server-plugins-018): a former delivery-batching
    // key here was dead config — never read on any path. The dispatcher
    // delivers serially by design, and its retry waits are capped at the
    // request-path ceiling below; longer waits belong to the async
    // delivery subsystem (WebhookService pending rows + timer).

    /**
     * Path to the CA bundle used to verify webhook target certificates.
     *
     * Consumed by BOTH outbound delivery arms (S-plugins-12): the blocking
     * cURL leg sets CURLOPT_CAINFO from it, and the async workerman client
     * dials with ssl.cafile — both via WebhookHttpClient, and in both cases
     * only when the path names an existing file. Set to a private CA bundle
     * path if your webhook endpoints use an internal certificate authority.
     * When empty or pointing at no file, the system trust store is used;
     * this knob can never relax verification.
     *
     * @default '/etc/ssl/certs/ca-certificates.crt'
     */
    'ca_bundle' => '/etc/ssl/certs/ca-certificates.crt',

    /**
     * Retention window in days for the bounded webhook-history sweeper
     * (S-server-plugins-14, finding phlix-server-plugins-009), run by the
     * hourly tick on the webhook-retry-sweep seat
     * ({@see \Phlix\Webhooks\WebhookRetrySweeperWorker} →
     * {@see \Phlix\Webhooks\WebhookRetentionSweep::sweepExpired()}).
     *
     * Applies to `webhook_events` (children `webhook_deliveries` drain behind
     * it via the 066 FK cascade) and `webhook_logs`, which had NO lifecycle
     * before this — they grew one row per event/dispatch forever, with PII
     * (user id / email / IP / UA) embedded in the stored payloads.
     * `webhook_subscriptions` is deliberately NOT swept (operator config,
     * not history); see sweepExpired()'s docblock for the reasoning.
     *
     * File-only knob (no admin setting key, no env): read live per sweep via
     * EffectiveConfig::file('webhooks'), fail-safe coerced by
     * {@see \Phlix\Webhooks\WebhookRetentionSweep::retentionDays()} — a
     * missing, non-numeric or sub-1 value falls back to
     * DEFAULT_RETENTION_DAYS (90), so a typo can never turn into
     * mass-deletion.
     *
     * @default 90
     */
    'retention_days' => 90,
];
