<?php

/**
 * Phlix media server component: Lastfm.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Server\Integrations\Lastfm;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * HTTP client for the Last.fm Web Service v2 (`https://ws.audioscrobbler.com/2.0/`).
 *
 * This client implements the three call types needed for scrobbling from
 * an authenticated user's session: `auth.getSession` (token exchange),
 * `track.updateNowPlaying` (real-time status) and `track.scrobble`
 * (history submission).
 *
 * ## Signature
 *
 * Last.fm signs every authenticated call. The signature input is the
 * alphabetically-sorted concatenation of all request parameters
 * (excluding `format` and `callback`), with their values appended, and
 * the shared secret tacked on at the end. The MD5 of that UTF-8 byte
 * string becomes the `api_sig` parameter. See the worked example in
 * {@see self::buildApiSig()}'s tests.
 *
 * The class is intentionally framework-agnostic — it talks HTTPS via
 * `file_get_contents` so test doubles can swap in a custom HTTP runner
 * without dragging cURL in.
 *
 * ## Error posture
 *
 * Last.fm reports application-level failures as a 2xx response whose
 * JSON body carries `error` (a numeric code) and `message`. The bool
 * predicates above deliberately collapse every such body into `false`,
 * but `call()` classifies the code at that same choke point so the
 * difference stays observable: codes 6 and 8 are the throttle family
 * (back off and retry — {@see self::isThrottled()} latches); codes 17
 * and 29 mean the stored session key is dead (the user must run the
 * connect flow again — {@see self::isSessionDisconnected()} latches
 * until a clean success, in practice a fresh `getSession()` exchange,
 * clears it); code 10 reads as an offline posture; anything else
 * counts as `other`. {@see self::getErrorCountsByClass()} keeps a
 * per-class tally so operators can tell "not playing" from "revoked"
 * without log scraping. Transport-level non-2xx responses are not
 * classified — they keep the existing status-only warning.
 *
 * @package Phlix\Server\Integrations\Lastfm
 * @since 0.15.0
 */
class LastfmApi
{
    /** Default Last.fm Web Service endpoint. */
    public const API_ROOT = 'https://ws.audioscrobbler.com/2.0/';

    /** In-body error family: codes 6/8 — rate limited, back off and retry. */
    public const ERROR_CLASS_THROTTLE = 'throttle';

    /** In-body error family: codes 17/29 — session key dead, re-auth required. */
    public const ERROR_CLASS_SESSION_REVOKED = 'session_revoked';

    /** In-body error family: code 10 — read as an offline posture. */
    public const ERROR_CLASS_OFFLINE = 'offline';

    /** In-body error family: every other code, including non-numeric bodies. */
    public const ERROR_CLASS_OTHER = 'other';

    /** @var list<int> Last.fm codes in the throttle/backoff family. */
    private const THROTTLE_ERROR_CODES = [6, 8];

    /** @var list<int> Last.fm codes meaning the stored session key is dead. */
    private const SESSION_REVOKED_ERROR_CODES = [17, 29];

    /** Last.fm code read as an offline posture. */
    private const OFFLINE_ERROR_CODE = 10;

    /**
     * Hard ceiling on the bytes this client will accept from one response.
     *
     * Group-wide response-size law (finding metadata-011): every metadata HTTP
     * transport bounds the body it accepts from a single provider call. The
     * value mirrors the estate precedent in phlix-shared's TrashGuidesProvider
     * (MAX_RESPONSE_BYTES = 33_554_432). Oversized bodies are refused as a
     * transport-classified failure (null), never decoded.
     */
    private const MAX_RESPONSE_BYTES = 33_554_432;

    private LoggerInterface $logger;

    /**
     * Pluggable HTTP runner for tests. Defaults to {@see self::defaultHttp()}.
     *
     * @var callable(string $url, string $body, array<string, string> $headers): array{status: int, body: string}
     */
    private $http;

    /**
     * Per-class tally of classified in-body errors seen since construction.
     *
     * @var array<string, int> Keys are self::ERROR_CLASS_* values.
     */
    private array $errorCountsByClass = [];

    /**
     * Latched by a throttle-family (6/8) in-body error; a clean 2xx
     * success clears it.
     */
    private bool $throttled = false;

    /**
     * Latched by a session-family (17/29) in-body error; a clean 2xx
     * success — in practice the re-auth `getSession()` exchange — clears
     * it.
     */
    private bool $sessionDisconnected = false;

    /**
     * @param string                              $apiKey       Last.fm API key.
     * @param string                              $sharedSecret Shared secret used to sign requests.
     * @param LoggerInterface|null                $logger       Optional PSR-3 logger.
     * @param (callable(string, string, array<string, string>): array{status: int, body: string})|null $http
     *        Optional HTTP runner override (test hook).
     */
    public function __construct(
        private readonly string $apiKey,
        private readonly string $sharedSecret,
        ?LoggerInterface $logger = null,
        ?callable $http = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
        $this->http = $http ?? self::defaultHttp();
    }

    /**
     * Exchange a request token for a long-lived session.
     *
     * Mirrors Last.fm `auth.getSession`. The returned session key never
     * expires unless the user revokes it from their Last.fm settings.
     * For this client, a successful exchange is also the re-auth that
     * clears the disconnect latch ({@see self::isSessionDisconnected()}).
     *
     * @param string $token Request token obtained by redirecting the user
     *                      through `https://www.last.fm/api/auth/?api_key=...&token=...`.
     *
     * @return array{session_key: string, username: string}|null
     *         Hydrated session payload, or null when Last.fm rejected the
     *         token.
     */
    public function getSession(string $token): ?array
    {
        $params = [
            'method'  => 'auth.getSession',
            'api_key' => $this->apiKey,
            'token'   => $token,
        ];
        $params['api_sig'] = $this->buildApiSig($params);
        $params['format']  = 'json';

        $response = $this->call($params);
        if ($response === null) {
            return null;
        }

        $session = $response['session'] ?? null;
        if (!is_array($session)) {
            return null;
        }
        $key = $session['key'] ?? null;
        $name = $session['name'] ?? null;
        if (!is_string($key) || $key === '' || !is_string($name) || $name === '') {
            return null;
        }
        return ['session_key' => $key, 'username' => $name];
    }

    /**
     * Notify Last.fm that the user has just begun listening to a track.
     *
     * Calls `track.updateNowPlaying`. Returns true on a 200 response with
     * no `error` field — false on any other outcome. Which error family
     * arrived is observable on the posture surface below, not in the
     * return value.
     *
     * @param string $sessionKey Authenticated session key from {@see getSession()}.
     * @param string $track      Track title.
     * @param string $artist     Artist name.
     * @param string|null $album Optional album name.
     */
    public function updateNowPlaying(
        string $sessionKey,
        string $track,
        string $artist,
        ?string $album = null,
    ): bool {
        $params = [
            'method'  => 'track.updateNowPlaying',
            'api_key' => $this->apiKey,
            'sk'      => $sessionKey,
            'track'   => $track,
            'artist'  => $artist,
        ];
        if ($album !== null && $album !== '') {
            $params['album'] = $album;
        }
        $params['api_sig'] = $this->buildApiSig($params);
        $params['format']  = 'json';

        $response = $this->call($params);
        return $response !== null && !isset($response['error']);
    }

    /**
     * Submit a single scrobble to Last.fm.
     *
     * Calls `track.scrobble`. Last.fm's scrobble rules
     * (>30s duration AND >50% played) are NOT enforced here — the caller
     * (see {@see LastfmScrobbler::onPlaybackStopped()}) is responsible
     * for that gating. A revoked session keeps scrobble calls false
     * forever (finding metadata-024); watch
     * {@see self::isSessionDisconnected()} instead of retrying blind.
     *
     * @param string      $sessionKey Authenticated session key.
     * @param string      $track      Track title.
     * @param string      $artist     Artist name.
     * @param string|null $album      Optional album name.
     * @param int|null    $timestamp  Unix timestamp when the user started
     *                                listening. Defaults to `time()`.
     */
    public function scrobble(
        string $sessionKey,
        string $track,
        string $artist,
        ?string $album = null,
        ?int $timestamp = null,
    ): bool {
        $params = [
            'method'    => 'track.scrobble',
            'api_key'   => $this->apiKey,
            'sk'        => $sessionKey,
            'track'     => $track,
            'artist'    => $artist,
            'timestamp' => (string) ($timestamp ?? time()),
        ];
        if ($album !== null && $album !== '') {
            $params['album'] = $album;
        }
        $params['api_sig'] = $this->buildApiSig($params);
        $params['format']  = 'json';

        $response = $this->call($params);
        return $response !== null && !isset($response['error']);
    }

    /**
     * Build the `api_sig` parameter per the Last.fm authentication spec.
     *
     * Algorithm:
     *  1. Drop `format` and `callback` from the parameter set.
     *  2. Sort the remaining keys alphabetically.
     *  3. Concatenate `key . value` for each kept parameter, in order.
     *  4. Append the shared secret.
     *  5. UTF-8 encode then MD5 the resulting string.
     *
     * Exposed (package-private style — public but not part of the public
     * contract) so {@see LastfmApiTest} can exercise the worked example
     * from the Last.fm documentation directly.
     *
     * @param array<string, string> $params Parameter set destined for the API.
     *
     * @return string Lower-case hex-encoded MD5 of the signature input.
     */
    public function buildApiSig(array $params): string
    {
        $filtered = $params;
        unset($filtered['format'], $filtered['callback'], $filtered['api_sig']);
        ksort($filtered);

        $input = '';
        foreach ($filtered as $key => $value) {
            $input .= $key . $value;
        }
        $input .= $this->sharedSecret;

        return md5($input);
    }

    /**
     * Tally the in-body outcome of a decoded 2xx response and update the
     * posture latches. See "Error posture" in the class docblock.
     *
     * Deliberately NOT reached for non-2xx statuses: those keep the
     * existing status-only warning and are a transport concern, not an
     * API-error-family signal.
     *
     * @param array<string, mixed> $body   Decoded 2xx response body.
     * @param string|null          $method API method name, log context only.
     */
    private function noteBodyOutcome(array $body, ?string $method): void
    {
        if (!isset($body['error'])) {
            $this->throttled = false;
            $this->sessionDisconnected = false;

            return;
        }

        $code = is_numeric($body['error']) ? (int) $body['error'] : null;
        $class = match (true) {
            $code !== null && in_array($code, self::THROTTLE_ERROR_CODES, true)
                => self::ERROR_CLASS_THROTTLE,
            $code !== null && in_array($code, self::SESSION_REVOKED_ERROR_CODES, true)
                => self::ERROR_CLASS_SESSION_REVOKED,
            $code === self::OFFLINE_ERROR_CODE => self::ERROR_CLASS_OFFLINE,
            default => self::ERROR_CLASS_OTHER,
        };

        $this->errorCountsByClass[$class] = ($this->errorCountsByClass[$class] ?? 0) + 1;

        if ($class === self::ERROR_CLASS_THROTTLE) {
            $this->throttled = true;
        } elseif ($class === self::ERROR_CLASS_SESSION_REVOKED) {
            $this->sessionDisconnected = true;
        }

        $message = $body['message'] ?? null;
        $this->logger->warning('Last.fm API returned in-body error', [
            'class'   => $class,
            'error'   => $code,
            'message' => is_string($message) ? $message : null,
            'method'  => $method,
        ]);
    }

    /**
     * Per-class tally of in-body API errors seen since construction.
     *
     * @return array<string, int> Keys are self::ERROR_CLASS_* values; only
     *                            classes actually observed appear.
     */
    public function getErrorCountsByClass(): array
    {
        return $this->errorCountsByClass;
    }

    /**
     * True while the latest classified outcome was a throttle-family
     * (6/8) in-body error; a clean 2xx success clears the latch. Pacing
     * callers (the external scrobbler plugin) should back off while this
     * reads true.
     */
    public function isThrottled(): bool
    {
        return $this->throttled;
    }

    /**
     * True from the first session-family (17/29) in-body error until a
     * clean 2xx success clears it — in practice the next successful
     * `getSession()` exchange, which is the re-auth the user must run.
     * A caller seeing this true must not keep silently retrying against
     * the dead key (finding metadata-024's forever-no-op).
     */
    public function isSessionDisconnected(): bool
    {
        return $this->sessionDisconnected;
    }

    /**
     * Response-body byte cap in force for this client (metadata-011).
     *
     * Protected seam: a test subclass lowers it so oversized-body fixtures
     * stay kilobytes instead of 32 MiB.
     */
    protected function maxResponseBytes(): int
    {
        return self::MAX_RESPONSE_BYTES;
    }

    /**
     * Execute one Last.fm API call via POST and decode the JSON body.
     *
     * Returns null on any non-2xx status, a transport failure, or an
     * unparseable body — callers translate that to a `false` outcome.
     * A decoded 2xx body is run through {@see self::noteBodyOutcome()}
     * before it is handed back.
     *
     * @param array<string, string> $params Final parameter set including `api_sig` + `format=json`.
     *
     * @return array<string, mixed>|null Decoded body, or null on failure.
     */
    private function call(array $params): ?array
    {
        $body = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        $headers = [
            'Content-Type'   => 'application/x-www-form-urlencoded',
            'Content-Length' => (string) strlen($body),
            'User-Agent'     => 'phlix/last.fm (+https://github.com/detain/phlix-server)',
        ];

        $result = ($this->http)(self::API_ROOT, $body, $headers);
        $status = $result['status'] ?? 0;
        $payload = $result['body'] ?? '';

        // metadata-011: group-wide response-size cap. Both the injected test
        // runner and the default stream transport hand the body over before
        // it reaches here, so this is the last gate before the JSON decoder
        // (the default transport additionally bounds the read itself). An
        // oversized body is a transport-classified failure: null, with the
        // existing non-2xx/transport warning posture — never decoded, and it
        // deliberately does not reach noteBodyOutcome() (an upstream that
        // talks too loud is not an API error family).
        if (strlen($payload) > $this->maxResponseBytes()) {
            $this->logger->warning('Last.fm API response exceeded byte cap', [
                'bytes' => strlen($payload),
                'cap' => $this->maxResponseBytes(),
                'method' => $params['method'] ?? null,
            ]);
            return null;
        }

        if ($status < 200 || $status >= 300) {
            $this->logger->warning('Last.fm API returned non-2xx', [
                'status' => $status,
                'method' => $params['method'] ?? null,
            ]);
            return null;
        }

        /** @var mixed $decoded */
        $decoded = json_decode($payload, true);
        if (!is_array($decoded)) {
            return null;
        }
        /** @var array<string, mixed> $decodedArr */
        $decodedArr = $decoded;
        $method = isset($params['method']) && is_string($params['method']) ? $params['method'] : null;
        $this->noteBodyOutcome($decodedArr, $method);
        return $decodedArr;
    }

    /**
     * Default HTTP runner using PHP streams. Tests can override via the
     * constructor's `$http` parameter.
     *
     * @return callable(string $url, string $body, array<string, string> $headers): array{status: int, body: string}
     */
    private static function defaultHttp(): callable
    {
        return static function (string $url, string $body, array $headers): array {
            $headerLines = '';
            foreach ($headers as $name => $value) {
                $headerLines .= $name . ': ' . $value . "\r\n";
            }
            $context = stream_context_create([
                'http' => [
                    'method'  => 'POST',
                    'header'  => $headerLines,
                    'content' => $body,
                    'timeout' => 10,
                    'ignore_errors' => true,
                ],
            ]);
            // PHP 8.5 deprecates the implicitly created predefined local
            // $http_response_header (its successor http_get_last_response_headers()
            // does not exist on the 8.3 floor); the pre-declared-empty form is
            // the HttpInstaller/PluginCatalogService-proven idiom — the wrapper
            // replaces it in THIS scope, transport failure leaves it [].
            // [PHP 8.5 wave]
            /** @var list<string>|null $http_response_header */
            $http_response_header = [];
            // metadata-011: read at most cap+1 bytes so a runaway response
            // cannot buffer unboundedly in the first place; the extra byte
            // trips the cap check in call() and the request fails as a
            // transport error instead of an out-of-memory worker.
            $response = @file_get_contents($url, false, $context, 0, self::MAX_RESPONSE_BYTES + 1);
            $statusLine = isset($http_response_header[0]) && is_string($http_response_header[0])
                ? $http_response_header[0]
                : '';
            $status = 0;
            if ($statusLine !== '' && preg_match('#HTTP/\S+\s+(\d{3})#', $statusLine, $m) === 1) {
                $status = (int) $m[1];
            }
            return ['status' => $status, 'body' => is_string($response) ? $response : ''];
        };
    }
}
