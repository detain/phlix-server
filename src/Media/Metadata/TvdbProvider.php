<?php

/**
 * Phlix media server component: Metadata.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Media\Metadata;

use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Media\Metadata\Dto\MetadataValue;
use Phlix\Shared\Security\Base64Url;

/**
 * TVDB API provider for TV series metadata.
 *
 * This provider implements the MetadataProviderInterface to fetch TV series metadata
 * from TheTVDB.com API v4 (served by The Movie Database's Plex-backed gateway at
 * api.plex.tv). It supports searching for series, retrieving detailed information
 * including actors and episodes, and fetching images (posters, banners, season posters).
 *
 * ## API Documentation
 * @see https://developer.thetvdb.com/docs (v4 reference; login at POST /v4/login)
 *
 * ## Supported Media Types
 * - TV Series (complete metadata with seasons and episodes)
 * - TV Episodes (individual episode details)
 *
 * ## Response Format
 * All methods return arrays. Search results include id, title, overview, poster_path.
 * Details include name, year, overview, genres, actors, episodes, episode_count, season_count.
 * Images are organized by type: posters, banners, season_posters, season_thumbs.
 * The output keys are the legacy v3-era contract shared with {@see FieldMappers}
 * and the theme-music lookup; only the wire side moved to v4 (S-14 migration leg).
 *
 * ## Caching
 * Response caching is owned by the shared {@see MetadataHttpClient}, not by
 * this class (finding phlix-server-metadata-038). Every data lookup goes
 * through {@see MetadataHttpClient::getResult()} on the client this provider
 * talks through — the injected one, or the bearer-capable client the
 * constructor builds — which keeps a process-local LRU keyed on endpoint +
 * params + headers, stores 2xx bodies only, bounds the store on entry count
 * and serialized bytes, and ages each key out on a monotonic one-hour TTL. A
 * repeat lookup inside that window is served from that store; nothing here is
 * cached "for the duration of the instance lifecycle", and the client is
 * in-process — it is not a persistent cross-restart cache. The only state
 * this provider holds on itself is the v4 bearer token (see Authentication
 * below), which is never part of the client's response cache.
 *
 * ## Authentication — v4 token ceremony (S-14 migration)
 * The v3 `api_key` query-param posture is retired. v4 requires an exchanged JWT:
 *   1. `POST /v4/login` with `{"apiKey": <v4 server API key>}` → `data.token` (JWT).
 *   2. Every data call carries `Authorization: Bearer <jwt>` (adopted through
 *      MetadataHttpClient's AUTH_BEARER_IF_TOKEN mode via {@see setApiKey()}) plus
 *      the `X-Api-Key` header identifying the server key.
 * The token is cached on the instance and refreshed before expiry (margin below);
 * a bearer rejection (401/403) invalidates the cache so the next lookup
 * re-authenticates, and surfaces a warning-grade line alongside the client's
 * standard failure logging and ProviderHealthTracker counting.
 * If login itself fails, lookups fail soft: every method returns its empty shape
 * and the failure is counted against provider health — never thrown into callers.
 *
 * ## Language codes
 * v3 spoke ISO 639-2 (`eng`); v4 wants BCP-47 primary subtags (`en`).
 * {@see v4Language()} translates the historic defaults; unknown codes pass through.
 *
 * @author Phlix Development Team
 * @version 1.0.0
 * @description TVDB API v4 provider for TV series metadata with episode support
 * @see MetadataProviderInterface For provider contract
 * @see MetadataHttpClient For the HTTP client owning the response LRU/TTL cache
 */
class TvdbProvider implements MetadataProviderInterface
{
    /** @var string TVDB v4 gateway base URL (token ceremony + data endpoints). */
    public const BASE_URL = 'https://api.plex.tv/v4';

    /** @var string v4 login endpoint (POST; the JWT token ceremony entry point). */
    private const LOGIN_ENDPOINT = '/login';

    /** @var int Login request timeout in seconds (mirrors the client default). */
    private const LOGIN_TIMEOUT_SECONDS = 10;

    /**
     * @var int Re-login margin: a token expiring within this window is refreshed
     * BEFORE use, never mid-flight (acceptance: refresh before expiry).
     */
    private const TOKEN_REFRESH_MARGIN_SECONDS = 120;

    /** @var int Fallback lifetime when a JWT carries no parseable `exp` claim. */
    private const TOKEN_FALLBACK_TTL_SECONDS = 1800;

    /** @var int Minimum gap between login attempts after a failed one (hrtime ns); keeps a dead key from hammering /login on every lookup. */
    private const LOGIN_RETRY_BACKOFF_NS = 60_000_000_000;

    /** @var int Cap on the login response body bytes. */
    private const LOGIN_MAX_RESPONSE_BYTES = 65_536;

    /** @var MetadataHttpClient HTTP client for TVDB v4 API requests */
    private MetadataHttpClient $http;

    /** @var string Default language code for API requests (ISO 639-2 historic form) */
    private string $language;

    /** @var StructuredLogger Structured logger instance */
    private StructuredLogger $logger;

    /** @var string TVDB v4 server API key (rides X-Api-Key + the login body) */
    private string $apiKey;

    /**
     * @var callable(string $jsonPayload, int $timeoutSeconds): array<string, mixed>
     *      Login transport seam — returns `['status' => ?int, 'body' => mixed]`
     *      (and optionally `errno`/`error` on transport failure). Tests inject a
     *      fake so the ceremony is hermetic; production uses {@see postLogin()}.
     */
    private $loginTransport;

    /** @var string|null Cached v4 bearer token (JWT), null when unauthenticated/invalidated */
    private ?string $bearerToken = null;

    /** @var int Unix epoch at which the cached token expires (0 = none) */
    private int $tokenExpiresAt = 0;

    /** @var int hrtime(ns) of the most recent failed login attempt (0 = none since success) */
    private int $lastLoginFailureNs = 0;

    /**
     * Constructor for TvdbProvider.
     *
     * @param string                  $apiKey         TVDB API v4 server key
     *                                                  (developer.thetvdb.com account token page)
     * @param string                  $language       Default language code. Historic ISO 639-2
     *                                                  ('eng', 'ger', ...) is translated to the v4
     *                                                  BCP-47 form; unknown values pass through.
     * @param StructuredLogger|null   $logger         Optional logger; defaults to MEDIA channel.
     * @param MetadataHttpClient|null $http           Optional HTTP client (injected in
     *                                                tests); defaults to a real bearer-capable v4 client.
     * @param callable|null           $loginTransport Optional POST seam for the /login ceremony
     *                                                (tests); defaults to {@see postLogin()}.
     */
    public function __construct(
        string $apiKey,
        string $language = 'eng',
        ?StructuredLogger $logger = null,
        ?MetadataHttpClient $http = null,
        ?callable $loginTransport = null
    ) {
        $this->apiKey = $apiKey;
        // Bearer-capable self-build (S-14, mirroring S-metadata-05's TMDB posture):
        // the client starts with an empty key — data calls only ever run after a
        // successful login adopts the JWT, so the query-param fallback never fires.
        $this->http = $http ?? new MetadataHttpClient(
            self::BASE_URL,
            '',
            10,
            null,
            MetadataHttpClient::AUTH_BEARER_IF_TOKEN
        );
        $this->language = $language;
        $this->logger = $logger ?? LoggerFactory::get(LogChannels::MEDIA);
        $this->loginTransport = $loginTransport ?? [$this, 'postLogin'];
    }

    /**
     * Search for TV series by name.
     *
     * @param string $query Search query (series name, show title)
     * @param array<string, mixed> $options Search options:
     *                                    - language (string): Override default language
     *                                    - year (int): Filter by release year
     *                                    - include_adult (bool): Include adult content
     * @return array<int, array{
     *                id: string,
     *                title: string,
     *                original_title: string,
     *                overview: string,
     *                poster_path: string|null,
     *                banner_path: string|null,
     *                first_aired: string,
     *                network: string|null,
     *                status: string|null,
     *                rating: float|null
     *            }> Search results sorted by relevance
     */
    #[\Override]
    public function search(string $query, array $options = []): array
    {
        $language = MetadataValue::asString($options['language'] ?? null, $this->language);

        $response = $this->request('/search/query', [
            'query' => $query,
            'type' => 'series',
            'language' => self::v4Language($language),
        ], 'search', ['query' => $query]);

        if ($response === null || !isset($response['data'])) {
            return [];
        }

        $results = MetadataValue::asAssocList($response['data']);

        $output = [];
        foreach ($results as $result) {
            $output[] = [
                'id' => MetadataValue::asString(self::pick($result, 'id')),
                'title' => MetadataValue::asString(
                    self::pick($result, 'name', 'seriesName', 'alias')
                ),
                'original_title' => MetadataValue::asString(
                    self::pick($result, 'name', 'seriesName')
                ),
                'overview' => MetadataValue::asString(self::pick($result, 'overview')),
                'poster_path' => MetadataValue::asNullableString(self::pick($result, 'image', 'poster')),
                'banner_path' => MetadataValue::asNullableString(self::pick($result, 'banner')),
                'first_aired' => MetadataValue::asString(self::pick($result, 'firstAired')),
                'network' => MetadataValue::asNullableString(self::pick($result, 'network')),
                'status' => MetadataValue::asNullableString(self::pick($result, 'status')),
                'rating' => MetadataValue::asNullableFloat(self::pick($result, 'siteRating')),
            ];
        }

        $this->logger->debug('TvdbProvider: search', [
            'query' => $query,
            'result_count' => count($output),
            'endpoint' => '/search/query',
        ]);

        return $output;
    }

    /**
     * Get detailed metadata for a TV series.
     *
     * @param string $externalId TVDB series ID (e.g., '81179' for Breaking Bad)
     * @param array<string, mixed> $options Options:
     *                                    - language (string): Override default language
     * @return array<string, mixed> Series details including:
     *                           - name, original_name, overview, year
     *                           - first_aired, network, genre, rating, runtime, status
     *                           - imdb_id, tvdb_id
     *                           - actors (array), episodes (array), episode_count, season_count
     */
    #[\Override]
    public function getDetails(string $externalId, array $options = []): array
    {
        $language = MetadataValue::asString($options['language'] ?? null, $this->language);

        $params = [
            'language' => self::v4Language($language),
        ];

        // Fetch series details
        $seriesResponse = $this->request("/series/{$externalId}", $params, 'getDetails', [
            'tvdb_id' => $externalId,
        ]);

        if ($seriesResponse === null || !isset($seriesResponse['data'])) {
            return [];
        }

        $series = MetadataValue::asAssoc($seriesResponse['data']);

        // Fetch actors (v4 renamed the v3 /actors collection to /people)
        $actorsResponse = $this->request("/series/{$externalId}/people", $params, 'getDetails.actors', [
            'tvdb_id' => $externalId,
        ]);
        $actors = $this->formatActors(
            MetadataValue::asAssocList($actorsResponse['data'] ?? null)
        );

        // Fetch episodes (v4 replaces the plain /episodes list with /episodes/all)
        $episodesResponse = $this->request("/series/{$externalId}/episodes/all", $params, 'getDetails.episodes', [
            'tvdb_id' => $externalId,
        ]);
        $episodes = $this->formatEpisodes(
            MetadataValue::asAssocList($episodesResponse['data'] ?? null)
        );

        $firstAired = MetadataValue::asString(self::pick($series, 'firstAired'));
        $year = null;
        if ($firstAired !== '') {
            $timestamp = strtotime($firstAired);
            if ($timestamp !== false) {
                $year = date('Y', $timestamp);
            }
        }

        $details = [
            'name' => MetadataValue::asString(self::pick($series, 'name', 'seriesName')),
            'original_name' => MetadataValue::asString(self::pick($series, 'name', 'seriesName')),
            'overview' => MetadataValue::asString(self::pick($series, 'overview')),
            'year' => $year,
            'first_aired' => MetadataValue::asNullableString(self::pick($series, 'firstAired')),
            'network' => MetadataValue::asNullableString(self::pick($series, 'network')),
            'genre' => $this->parseGenres($series),
            'rating' => MetadataValue::asNullableFloat(self::pick($series, 'siteRating')),
            'runtime' => MetadataValue::asNullableInt(self::pick($series, 'runtime')),
            'status' => MetadataValue::asNullableString(self::pick($series, 'status')),
            'imdb_id' => MetadataValue::asNullableString(self::pick($series, 'imdbId')),
            'tvdb_id' => MetadataValue::asNullableString(self::pick($series, 'id')),
            'actors' => $actors,
            'episodes' => $episodes,
            'episode_count' => count($episodes),
            'season_count' => $this->countSeasons($episodes),
        ];

        $this->logger->debug('TvdbProvider: getDetails', [
            'tvdb_id' => $externalId,
            'name' => $details['name'],
            'episode_count' => $details['episode_count'],
            'endpoint' => "/series/{$externalId}",
        ]);

        return $details;
    }

    /**
     * Get images (posters, banners, season posters) for a TV series.
     *
     * v4 serves the same /images/query keyType table; if the upstream deprecates a
     * legacy keyType (seasonwide), that bucket fails soft to empty through the
     * standard failure path while the other buckets still return.
     *
     * @param string $externalId TVDB series ID
     * @return array<string, array<int, array{
     *                url: string,
     *                type: string,
     *                width: int,
     *                rating: float|null,
     *                language: string|null
     *            }>> Images grouped by type:
     *            - posters: Series poster images
     *            - banners: Wide banner images
     *            - season_posters: Per-season poster images
     *            - season_thumbs: Wide season thumbnails
     */
    #[\Override]
    public function getImages(string $externalId): array
    {
        $bucketTypes = [
            'posters' => ['keyType' => 'poster', 'label' => 'poster'],
            'banners' => ['keyType' => 'series', 'label' => 'banner'],
            'season_posters' => ['keyType' => 'season', 'label' => 'season_poster'],
            'season_thumbs' => ['keyType' => 'seasonwide', 'label' => 'season_thumb'],
        ];

        $groups = [];
        foreach ($bucketTypes as $group => $spec) {
            $response = $this->request(
                "/series/{$externalId}/images/query",
                ['keyType' => $spec['keyType']],
                'getImages.' . $group,
                ['tvdb_id' => $externalId]
            );
            $groups[$group] = $this->formatImages(
                MetadataValue::asAssocList($response['data'] ?? null),
                $spec['label']
            );
        }

        return [
            'posters' => $groups['posters'],
            'banners' => $groups['banners'],
            'season_posters' => $groups['season_posters'],
            'season_thumbs' => $groups['season_thumbs'],
        ];
    }

    /**
     * Get provider name aliases.
     *
     * @return array<int, string> Provider names: ['tvdb', 'thetvdb']
     */
    #[\Override]
    public function getProviders(): array
    {
        return ['tvdb', 'thetvdb'];
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function getSourceName(): string
    {
        return 'tvdb';
    }

    /**
     * Get episode details by series ID and season/episode number.
     *
     * @param string $seriesId TVDB series ID
     * @param int $season Season number (1-indexed)
     * @param int $episode Episode number (1-indexed)
     * @param array<string, mixed> $options Options:
     *                                    - language (string): Override default language
     * @return array<string, mixed> Episode details including:
     *                           - id, series_id, name, overview
     *                           - season_number, episode_number
     *                           - first_aired, runtime, rating, thumbnail
     */
    public function getEpisode(string $seriesId, int $season, int $episode, array $options = []): array
    {
        $language = MetadataValue::asString($options['language'] ?? null, $this->language);

        // v4 dropped the v3 /episodes/query season+episode param names; the
        // all-list plus an exact client-side match keeps the lookup shape honest.
        $response = $this->request("/series/{$seriesId}/episodes/all", [
            'language' => self::v4Language($language),
        ], 'getEpisode', [
            'tvdb_id' => $seriesId,
            'season' => $season,
            'episode' => $episode,
        ]);

        if ($response === null || !isset($response['data'])) {
            return [];
        }

        $rows = MetadataValue::asAssocList($response['data']);

        foreach ($rows as $row) {
            $seasonNumber = MetadataValue::asInt(self::pick($row, 'seasonNumber', 'airedSeason'), 0);
            $episodeNumber = MetadataValue::asInt(self::pick($row, 'number', 'airedEpisodeNumber'), -1);
            if ($seasonNumber === $season && $episodeNumber === $episode) {
                $formatted = $this->formatEpisodes([$row]);

                return [
                    'id' => $formatted[0]['id'],
                    'series_id' => $seriesId,
                    'name' => $formatted[0]['name'],
                    'overview' => $formatted[0]['overview'],
                    'season_number' => $season,
                    'episode_number' => $episode,
                    'first_aired' => $formatted[0]['first_aired'],
                    'runtime' => $formatted[0]['runtime'],
                    'rating' => $formatted[0]['rating'],
                    'thumbnail' => $formatted[0]['thumbnail'],
                ];
            }
        }

        return [];
    }

    /**
     * Get all episodes for a specific season.
     *
     * @param string $seriesId TVDB series ID
     * @param int $season Season number (1-indexed)
     * @param array<string, mixed> $options Options:
     *                                    - language (string): Override default language
     * @return array<int, array{
     *                id: string,
     *                name: string,
     *                overview: string,
     *                season_number: int,
     *                episode_number: int,
     *                first_aired: string|null,
     *                runtime: int|null,
     *                rating: float|null,
     *                thumbnail: string|null
     *            }> Array of episode details for the season
     */
    public function getSeasonEpisodes(string $seriesId, int $season, array $options = []): array
    {
        $language = MetadataValue::asString($options['language'] ?? null, $this->language);

        $response = $this->request("/series/{$seriesId}/episodes/all", [
            'language' => self::v4Language($language),
        ], 'getSeasonEpisodes', [
            'tvdb_id' => $seriesId,
            'season' => $season,
        ]);

        if ($response === null || !isset($response['data'])) {
            return [];
        }

        $formatted = $this->formatEpisodes(MetadataValue::asAssocList($response['data']));

        $output = [];
        foreach ($formatted as $row) {
            if ($row['season_number'] === $season) {
                $output[] = $row;
            }
        }

        return $output;
    }

    /**
     * Perform one authenticated v4 data call.
     *
     * Guides the whole read path: a cached-or-fresh bearer token first, then the
     * client GET with the X-Api-Key header, then outcome logging. Any failure
     * returns null so every public method collapses to its empty shape (fail
     * soft); an auth rejection additionally invalidates the cached token so the
     * next lookup re-runs the login ceremony.
     *
     * @param string $endpoint v4 path relative to {@see BASE_URL}
     * @param array<string, mixed> $params query params (credentials never among them)
     * @param string $operation label used in outcome logs
     * @param array<string, mixed> $context extra log context
     * @return array<string, mixed>|null decoded envelope, null on any failure
     */
    private function request(string $endpoint, array $params, string $operation, array $context = []): ?array
    {
        if ($this->ensureBearerToken() === null) {
            return null;
        }

        $result = $this->http->getResult($endpoint, $params, ['x-api-key' => $this->apiKey]);

        if (!$result->isSuccess()) {
            ProviderOutcomeLog::record($this->logger, 'TvdbProvider', $operation, $result, $context);

            if ($result->isAuthFailure()) {
                $this->invalidateBearerToken();
            }

            return null;
        }

        $body = $result->body();

        if (!is_array($body)) {
            return null;
        }

        if (!isset($body['data'])) {
            // 2xx envelope without a payload: keep the historic DEBUG miss line.
            ProviderOutcomeLog::record($this->logger, 'TvdbProvider', $operation, $result, $context);
        }

        return $body;
    }

    /**
     * Return a usable bearer token, running or refreshing the login ceremony as needed.
     *
     * @return string|null the JWT, or null when the ceremony is unavailable (bad key,
     *                     transport failure, or throttled after a recent failure)
     */
    private function ensureBearerToken(): ?string
    {
        if (
            $this->bearerToken !== null
            && time() < $this->tokenExpiresAt - self::TOKEN_REFRESH_MARGIN_SECONDS
        ) {
            return $this->bearerToken;
        }

        $this->bearerToken = null;

        $nowNs = hrtime(true);
        if (
            $this->lastLoginFailureNs !== 0
            && $nowNs - $this->lastLoginFailureNs < self::LOGIN_RETRY_BACKOFF_NS
        ) {
            return null;
        }

        $token = $this->login();

        if ($token === null) {
            $this->lastLoginFailureNs = $nowNs;

            return null;
        }

        $this->lastLoginFailureNs = 0;

        return $token;
    }

    /**
     * Execute the v4 POST /login ceremony and adopt the returned JWT.
     *
     * Failures are logged through the shared outcome vocabulary and counted
     * against {@see ProviderHealthTracker} — the tracker seat the acceptance
     * criteria name for the fail-soft path — then return null for the caller's
     * empty-shape fallback.
     */
    private function login(): ?string
    {
        $payload = json_encode(['apiKey' => $this->apiKey], JSON_UNESCAPED_SLASHES);
        $transport = $this->loginTransport;
        /** @var array<string, mixed> $response */
        $response = $transport(is_string($payload) ? $payload : '', self::LOGIN_TIMEOUT_SECONDS);

        $status = $response['status'] ?? null;
        $body = $response['body'] ?? null;

        $result = $status === null
            ? MetadataHttpResult::fromTransportError(
                MetadataValue::asInt($response['errno'] ?? null),
                MetadataValue::asString($response['error'] ?? 'login transport failure')
            )
            : MetadataHttpResult::classify(MetadataValue::asInt($status), is_array($body) ? $body : []);

        if (!$result->isSuccess()) {
            ProviderOutcomeLog::record($this->logger, 'TvdbProvider', 'login', $result, [
                'endpoint' => self::LOGIN_ENDPOINT,
            ]);
            $this->http->health()->recordFailure(
                'tvdb',
                $result->kind,
                ['endpoint' => self::LOGIN_ENDPOINT]
            );

            return null;
        }

        $data = MetadataValue::asAssoc(is_array($body) ? ($body['data'] ?? null) : null);
        $token = MetadataValue::asString($data['token'] ?? (is_array($body) ? ($body['token'] ?? null) : null));

        if ($token === '') {
            $invalid = MetadataHttpResult::failure(MetadataFailureKind::InvalidBody, MetadataValue::asInt($status));
            ProviderOutcomeLog::record($this->logger, 'TvdbProvider', 'login', $invalid, [
                'endpoint' => self::LOGIN_ENDPOINT,
            ]);
            $this->http->health()->recordFailure(
                'tvdb',
                MetadataFailureKind::InvalidBody,
                ['endpoint' => self::LOGIN_ENDPOINT]
            );

            return null;
        }

        $this->bearerToken = $token;
        $this->tokenExpiresAt = self::tokenExpiryEpoch($token)
            ?? (time() + self::TOKEN_FALLBACK_TTL_SECONDS);
        $this->http->setApiKey($token);

        $this->logger->info('TvdbProvider: v4 bearer token acquired', [
            'endpoint' => self::LOGIN_ENDPOINT,
            'expires_at' => $this->tokenExpiresAt,
        ]);

        return $token;
    }

    /**
     * Drop the cached token after the gateway rejected it; the next lookup re-authenticates.
     */
    private function invalidateBearerToken(): void
    {
        $this->bearerToken = null;
        $this->tokenExpiresAt = 0;
        $this->http->setApiKey('');

        // Warning-grade signal distinct from the client's own failure line:
        // this one names the ceremony reaction, not just the HTTP outcome.
        $this->logger->warning('TvdbProvider: bearer token rejected; the next lookup will re-authenticate', []);
    }

    /**
     * Production login transport: strict-TLS cURL POST to the v4 gateway.
     *
     * Deliberately separate from MetadataHttpClient (GET-only by design); mirrors
     * the client's synchronous cURL hardening: no redirect following, verified
     * peer + name, HTTPS-only protocol, bounded response body.
     *
     * @return array{status: int|null, body: mixed, errno?: int, error?: string}
     */
    public function postLogin(string $jsonPayload, int $timeoutSeconds): array
    {
        $handle = curl_init(self::BASE_URL . self::LOGIN_ENDPOINT);

        if ($handle === false) {
            return ['status' => null, 'body' => null, 'errno' => 0, 'error' => 'curl_init failed'];
        }

        $buffer = '';

        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $jsonPayload,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Accept: application/json',
                'User-Agent: ' . MetadataHttpClient::DEFAULT_USER_AGENT,
            ],
            CURLOPT_HEADER => false,
            CURLOPT_TIMEOUT => $timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT => $timeoutSeconds,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_WRITEFUNCTION => static function (\CurlHandle $handle, string $chunk) use (&$buffer): int {
                return MetadataHttpClient::writeBoundedChunk($chunk, $buffer, self::LOGIN_MAX_RESPONSE_BYTES);
            },
        ]);

        $completed = curl_exec($handle);
        $errno = curl_errno($handle);
        $error = curl_error($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        // PHP 8.5 wave: CurlHandle objects release on destruct since 8.0;
        // curl_close() is deprecated since 8.5. unset() = same release point.
        unset($handle);

        if ($completed === false || $errno !== 0) {
            return ['status' => null, 'body' => null, 'errno' => $errno, 'error' => $error];
        }

        return ['status' => $status, 'body' => json_decode($buffer, true)];
    }

    /**
     * Parse the JWT `exp` claim (epoch seconds); null when absent or malformed.
     */
    private static function tokenExpiryEpoch(string $jwt): ?int
    {
        $segments = explode('.', $jwt);

        if (count($segments) !== 3) {
            return null;
        }

        // E-17 delegation (CI-sweep 2026-12-08, measured-from-red): the raw
        // strtr+base64_decode copy went through the shared kernel — the same
        // strict arm HubJwtValidator:325 already uses. The kernel's
        // never-false law reports failure as '', which this method folds to
        // null exactly where the false-guard stood; json_decode of a
        // pathologically-empty payload decoded null before too. Zero
        // observable change on any input.
        $payload = Base64Url::decode($segments[1], true);

        if ($payload === '') {
            return null;
        }

        $claims = json_decode($payload, true);

        if (!is_array($claims)) {
            return null;
        }

        $exp = $claims['exp'] ?? null;

        return is_int($exp) && $exp > 0 ? $exp : null;
    }

    /**
     * First present-and-non-null value among candidate keys (v3/v4 name widening
     * parsed once at the boundary; output contract stays the legacy key set).
     *
     * @param array<array-key, mixed> $row
     */
    private static function pick(array $row, string ...$keys): mixed
    {
        foreach ($keys as $key) {
            $value = $row[$key] ?? null;

            if ($value === null) {
                continue;
            }

            if (is_array($value)) {
                $inner = self::pick($value, 'name', 'status');

                if ($inner !== null) {
                    return $inner;
                }

                return null;
            }

            return $value;
        }

        return null;
    }

    /**
     * Format actor list from TVDB API response.
     *
     * @param list<array<string, mixed>> $actors Raw actor data from TVDB
     * @return array<int, array{
     *                name: string,
     *                role: string,
     *                image_url: string|null,
     *                sort_order: int
     *            }> Formatted actor list
     */
    private function formatActors(array $actors): array
    {
        $output = [];
        foreach ($actors as $actor) {
            $role = self::pick($actor, 'role');

            if ($role === null && is_array($actor['roles'] ?? null)) {
                foreach ($actor['roles'] as $entry) {
                    $candidate = is_array($entry)
                        ? ($entry['character'] ?? ($entry['role'] ?? ($entry['name'] ?? null)))
                        : (is_string($entry) ? $entry : null);

                    if (is_string($candidate) && $candidate !== '') {
                        $role = $candidate;
                        break;
                    }
                }
            }

            $output[] = [
                'name' => MetadataValue::asString(
                    self::pick($actor, 'name', 'personName', 'actorName')
                ),
                'role' => MetadataValue::asString($role),
                'image_url' => MetadataValue::asNullableString(self::pick($actor, 'image')),
                'sort_order' => MetadataValue::asInt(self::pick($actor, 'sortOrder')),
            ];
        }
        return $output;
    }

    /**
     * Format episode list from TVDB API response.
     *
     * @param list<array<string, mixed>> $episodes Raw episode data from TVDB
     * @return array<int, array{
     *                id: string,
     *                name: string,
     *                overview: string,
     *                season_number: int,
     *                episode_number: int,
     *                first_aired: string|null,
     *                runtime: int|null,
     *                rating: float|null,
     *                thumbnail: string|null
     *            }> Formatted episode list
     */
    private function formatEpisodes(array $episodes): array
    {
        $output = [];
        foreach ($episodes as $episode) {
            $output[] = [
                'id' => MetadataValue::asString(self::pick($episode, 'id')),
                'name' => MetadataValue::asString(self::pick($episode, 'name', 'episodeName')),
                'overview' => MetadataValue::asString(self::pick($episode, 'synopsis', 'overview')),
                'season_number' => MetadataValue::asInt(self::pick($episode, 'seasonNumber', 'airedSeason'), 1),
                'episode_number' => MetadataValue::asInt(self::pick($episode, 'number', 'airedEpisodeNumber')),
                'first_aired' => MetadataValue::asNullableString(self::pick($episode, 'airDate', 'firstAired')),
                'runtime' => MetadataValue::asNullableInt(self::pick($episode, 'runtime')),
                'rating' => MetadataValue::asNullableFloat(self::pick($episode, 'siteRating')),
                'thumbnail' => MetadataValue::asNullableString(self::pick($episode, 'image', 'filename', 'fileName')),
            ];
        }
        return $output;
    }

    /**
     * Format image list from TVDB API response.
     *
     * @param list<array<string, mixed>> $images Raw image data from TVDB
     * @param string $type Image type classification (poster, banner, season_poster, season_thumb)
     * @return array<int, array{
     *                url: string,
     *                type: string,
     *                width: int,
     *                rating: float|null,
     *                language: string|null
     *            }> Formatted image list
     */
    private function formatImages(array $images, string $type): array
    {
        $output = [];
        foreach ($images as $image) {
            $ratingsInfo = MetadataValue::asAssoc($image['ratingsInfo'] ?? null);
            $output[] = [
                'url' => MetadataValue::asString(self::pick($image, 'image', 'fileName', 'filename')),
                'type' => $type,
                'width' => MetadataValue::asInt(self::pick($image, 'resolution')),
                'rating' => MetadataValue::asNullableFloat($ratingsInfo['average'] ?? null),
                'language' => MetadataValue::asNullableString(self::pick($image, 'language')),
            ];
        }
        return $output;
    }

    /**
     * Parse the series genre payload into a clean list.
     *
     * v3 carried a pipe-separated string on `genre`; v4 carries a list under
     * `genres`. Both shapes enter here and parse to one trusted form.
     *
     * @param array<string, mixed> $series Series record (either dialect)
     * @return array<int, string> Array of unique, trimmed genre names
     */
    private function parseGenres(array $series): array
    {
        $genres = $series['genres'] ?? $series['genre'] ?? null;

        if (is_array($genres)) {
            $names = [];
            foreach ($genres as $genre) {
                $name = MetadataValue::asString(self::pick(is_array($genre) ? $genre : ['v' => $genre], 'name', 'v'));

                if ($name !== '') {
                    $names[] = $name;
                }
            }

            return array_values(array_unique($names));
        }

        $joined = MetadataValue::asString($genres);

        if ($joined === '') {
            return [];
        }

        return array_values(array_filter(array_map('trim', explode('|', $joined))));
    }

    /**
     * Count unique seasons from episode list.
     *
     * @param array<int, array<string, mixed>> $episodes Episode list with season_number keys
     * @return int Number of unique seasons
     */
    private function countSeasons(array $episodes): int
    {
        $seasons = [];
        foreach ($episodes as $episode) {
            $season = MetadataValue::asInt($episode['season_number'] ?? null, 1);
            $seasons[$season] = true;
        }
        return count($seasons);
    }

    /**
     * Translate the historic ISO 639-2 language codes to v4's BCP-47 primary subtags.
     *
     * Unknown codes (including already-BCP-47 values) pass through lower-cased;
     * callers built on the v3-era 'eng' default keep working.
     */
    private static function v4Language(string $language): string
    {
        return match (strtolower($language)) {
            'eng' => 'en',
            'spa' => 'es',
            'ger', 'deu' => 'de',
            'fre', 'fra' => 'fr',
            'ita' => 'it',
            'por' => 'pt',
            'nld', 'dut' => 'nl',
            'swe' => 'sv',
            'dan' => 'da',
            'fin' => 'fi',
            'nor' => 'no',
            'pol' => 'pl',
            'rus' => 'ru',
            'jpn' => 'ja',
            'kor' => 'ko',
            'chi', 'zho' => 'zh',
            'tur' => 'tr',
            'heb' => 'he',
            'hin' => 'hi',
            'ara' => 'ar',
            default => strtolower($language),
        };
    }
}
