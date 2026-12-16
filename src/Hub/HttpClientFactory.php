<?php

/**
 * Phlix media server component: Hub.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub;

/**
 * Factory for creating HTTP clients used by HubJwtValidator to fetch JWKS.
 *
 * This abstraction allows HubJwtValidator to be tested without depending
 * on the actual HubClient or cURL infrastructure.
 *
 * @package Phlix\Hub
 * @since 0.11.0
 */
final class HttpClientFactory implements HttpClientFactoryInterface
{
    /**
     * Creates an HTTP client for the given base URL.
     *
     * @param string $baseUrl The base URL for the HTTP client (e.g. the hub's JWKS endpoint base).
     *
     * @return HttpClientInterface A configured HTTP client instance.
     */
    #[\Override]
    public function create(string $baseUrl): HttpClientInterface
    {
        return new HttpClient($baseUrl, null, 30);
    }
}
