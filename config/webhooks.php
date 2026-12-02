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
];
