<?php

/**
 * Phlix media server component: Trakt.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Integrations\Trakt;

use LogicException;
use Phlix\Server\Integrations\Trakt\HttpClientInterface;
use Phlix\Server\Integrations\Trakt\TraktApi;
use PHPUnit\Framework\TestCase;

/**
 * Pins the OAuth authorization-URL shape of TraktApi::getAuthUrl (finding
 * phlix-server-metadata-043, step phlix-server__metadata::S-metadata-035).
 *
 * Before this file the URL builder had zero test references: the parameter
 * set, their order, the percent-encoding of the redirect URI, the client_id
 * carriage and the S256 challenge derivation were all unguarded. The whole
 * method is pure string building — it must never touch the transport — so
 * every leg runs on a double that throws on any call, which simultaneously
 * proves the no-socket contract (no live Trakt endpoint is dialed) and fails
 * loudly if the builder ever grows an HTTP dependency.
 *
 * The exact-string pin below is the mutation guard: dropping, renaming or
 * reordering any of the six parameters, or swapping the challenge for the
 * raw verifier (the `plain` downgrade), reddens it.
 *
 * Division of labour: the neighbours pin the transport surface
 * (TraktApiHttpTest), the single-flight refresh protocol
 * (TraktApiRefreshSingleFlightTest) and the status mapping
 * (HttpClientStatusTest). This file pins only the authorize-URL builder.
 */
final class TraktApiTest extends TestCase
{
    private const BASE = 'https://api.trakt.tv';

    /** A syntactically valid PKCE verifier (RFC 7636 §4.1 character set). */
    private const VERIFIER = 'test-verifier_0123456789-abc~def.ghi';

    private const REDIRECT = 'https://phlix.test/api/v1/oauth/trakt/callback';

    /** The six parameters, in the order http_build_query must emit them. */
    private const PARAM_ORDER = [
        'client_id',
        'redirect_uri',
        'response_type',
        'state',
        'code_challenge',
        'code_challenge_method',
    ];

    private function api(string $clientId = 'cid'): TraktApi
    {
        return new TraktApi(new NeverCalledTraktHttpClient(), $clientId, 'csecret');
    }

    /**
     * RFC 7636 §4.2 S256 derivation computed independently of the shared
     * Pkce kernel the class under test delegates to — pinning the wire
     * contract, not re-asserting the same code path.
     */
    private function expectedChallenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    /**
     * The whole URL byte-for-byte: base, path, parameter set, parameter
     * order, encoding, client_id carriage, response_type, state, S256
     * challenge and method. This is the load-bearing shape pin — any
     * parameter drop is a visible red here.
     */
    public function testAuthUrlIsTheExactWireShapeForAnExplicitRedirectUri(): void
    {
        $url = $this->api()->getAuthUrl('st-42', self::VERIFIER, self::REDIRECT);

        $this->assertSame(
            self::BASE . '/oauth/authorize'
            . '?client_id=cid'
            . '&redirect_uri=' . rawurlencode(self::REDIRECT)
            . '&response_type=code'
            . '&state=st-42'
            . '&code_challenge=' . $this->expectedChallenge(self::VERIFIER)
            . '&code_challenge_method=S256',
            $url
        );
    }

    /**
     * The finding names "params order" explicitly: the query must carry
     * exactly the six keys in declaration order. Asserted off the raw query
     * segment (parse_str would erase the order the pin is about).
     */
    public function testAuthUrlCarriesTheSixParametersInFixedOrder(): void
    {
        $url = $this->api()->getAuthUrl('st-42', self::VERIFIER, self::REDIRECT);

        $query = explode('?', $url, 2)[1];
        $keys = array_map(
            static fn (string $pair): string => explode('=', $pair, 2)[0],
            explode('&', $query)
        );

        $this->assertSame(self::PARAM_ORDER, $keys);
    }

    /**
     * Client-id carriage: the configured Trakt application id must arrive
     * verbatim on the other side of the encoding, even when it contains
     * characters that percent-encode (%2F, %2B, %3D).
     */
    public function testAuthUrlCarriesTheConfiguredClientIdVerbatimThroughEncoding(): void
    {
        $clientId = 'cid/with+specials=x';
        $url = $this->api($clientId)->getAuthUrl('st-42', self::VERIFIER, self::REDIRECT);

        $this->assertStringContainsString('client_id=cid%2Fwith%2Bspecials%3Dx', $url);

        $query = [];
        parse_str(explode('?', $url, 2)[1], $query);
        $this->assertSame($clientId, $query['client_id']);
    }

    /**
     * PKCE arm: code_challenge is the S256 digest of the verifier, never the
     * verifier itself (a `plain` downgrade), and the method parameter says
     * S256. The explicit-override legs already pin the exact pair; this leg
     * re-pins it off a second verifier so the derivation is proven
     * input-dependent rather than a constant that happens to match.
     */
    public function testAuthUrlDerivesTheS256ChallengeFromTheVerifier(): void
    {
        $verifier = 'second-verifier-9876543210';
        $url = $this->api()->getAuthUrl('st-42', $verifier, self::REDIRECT);

        $query = [];
        parse_str(explode('?', $url, 2)[1], $query);

        $this->assertSame($this->expectedChallenge($verifier), $query['code_challenge']);
        $this->assertNotSame($verifier, $query['code_challenge']);
        $this->assertSame('S256', $query['code_challenge_method']);
    }

    /**
     * The null-override arm falls back to the locally resolved redirect URI.
     * Pinned to the callback PATH rather than a full URL on purpose: the
     * host of the fallback is exactly what the S-metadata-032 SSOT change
     * will legitimately alter — this test guards that change (the callback
     * path and the rest of the shape must survive it), it does not freeze
     * today's hardcoded default.
     */
    public function testAuthUrlFallsBackToTheTraktCallbackPathWhenRedirectUriIsNull(): void
    {
        $url = $this->api()->getAuthUrl('st-42', self::VERIFIER);

        $query = [];
        parse_str(explode('?', $url, 2)[1], $query);

        $this->assertIsString($query['redirect_uri'] ?? null);
        $this->assertStringEndsWith('/api/v1/oauth/trakt/callback', $query['redirect_uri']);
        $this->assertSame('cid', $query['client_id']);
        $this->assertSame('code', $query['response_type']);
        $this->assertSame('st-42', $query['state']);
        $this->assertSame($this->expectedChallenge(self::VERIFIER), $query['code_challenge']);
        $this->assertSame('S256', $query['code_challenge_method']);
    }

    /**
     * An empty redirect override is a caller error the builder does not
     * police, but the URL must stay well-formed: the parameter is still
     * emitted (as an empty value) and the six-key shape is preserved. This
     * pins today's behaviour against a silent "skip the key" refactor.
     */
    public function testAuthUrlEmitsAnEmptyRedirectUriOverrideVerbatim(): void
    {
        $url = $this->api()->getAuthUrl('st-42', self::VERIFIER, '');

        $this->assertStringContainsString('&redirect_uri=&', $url);
        $this->assertSame(
            self::BASE . '/oauth/authorize?client_id=cid&redirect_uri=&response_type=code'
            . '&state=st-42&code_challenge=' . $this->expectedChallenge(self::VERIFIER)
            . '&code_challenge_method=S256',
            $url
        );
    }
}

/**
 * Transport double whose ONLY job is to fail loudly if getAuthUrl ever
 * reaches for it: the authorization-URL builder is pure string work and
 * must open no socket (no live Trakt call in tests, by owner law).
 */
final class NeverCalledTraktHttpClient implements HttpClientInterface
{
    /**
     * @param array<mixed> $params
     * @param array<mixed> $headers
     * @return array<mixed>
     */
    #[\Override]
    public function get(string $url, array $params = [], array $headers = []): array
    {
        throw new LogicException('getAuthUrl must not perform HTTP: get() called with ' . $url);
    }

    /**
     * @param array<mixed> $params
     * @param array<mixed> $headers
     * @return array<mixed>
     */
    #[\Override]
    public function getWithHeaders(string $url, array $params = [], array $headers = []): array
    {
        throw new LogicException('getAuthUrl must not perform HTTP: getWithHeaders() called with ' . $url);
    }

    /**
     * @param array<mixed> $data
     * @param array<mixed> $headers
     * @return array<mixed>
     */
    #[\Override]
    public function post(string $url, array $data = [], array $headers = []): array
    {
        throw new LogicException('getAuthUrl must not perform HTTP: post() called with ' . $url);
    }
}
