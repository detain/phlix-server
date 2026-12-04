<?php

/**
 * Phlix media server component: Controllers.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Server\Http\Controllers;

use Phlix\Auth\SignedUrl;
use Phlix\Common\Http\PageLimit;
use Phlix\Media\Music\MusicLibraryService;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\Response;
use Phlix\Session\SessionManager;

/**
 * MusicController handles music library API endpoints.
 *
 * Provides REST endpoints for browsing and playing music including
 * artists, albums, tracks, and now-playing information.
 *
 * **Data source (S99).** Every read goes through {@see MusicLibraryService}, i.e.
 * the normalized `music_artists` / `music_albums` / `music_tracks` tables the
 * scanner actually populates. Until S99 this controller read
 * `media_items.metadata_json.$.artist` / `.album` / `.year` (via
 * `MusicLibraryManager`), which the music scanner never writes — it stamps only
 * `{"name","sub_type"}` — so on a real library (29,245 tracks) every one of those
 * fields fell through to its `'Unknown Artist'` / `'Unknown Album'` / `null`
 * default and `GET /api/v1/music/artists` answered with a single bogus
 * `{"name":"Unknown Artist","album_count":1,"track_count":100}`. Do not
 * reintroduce a `metadata_json` read here.
 *
 * **Identity is name-keyed.** Artists and albums have AUTO_INCREMENT PKs that no
 * client ever sees: `/artists/{mbid}` receives the artist NAME and
 * `/albums/{mbid}` the album TITLE (`phlix-ui` routes `/app/music/artist/:name`
 * and `/app/music/album/:name`). Tracks are keyed by their `media_items` UUID,
 * which is also what `/media/{id}/stream` and `sessions.current_media_id` use.
 *
 * @author Phlix Development Team
 * @version 1.0.0
 * @description HTTP API controller for music library browsing and playback
 * @see MusicLibraryService For the music_* read path
 * @see SessionManager For current session/playback state
 */
class MusicController
{
    /** @var MusicLibraryService Reads the normalized music_artists/albums/tracks tables */
    private MusicLibraryService $musicLibrary;

    /** @var SessionManager Manages user sessions and playback state */
    private SessionManager $sessionManager;

    /**
     * Constructor for MusicController.
     *
     * @param MusicLibraryService $musicLibrary Music hierarchy read path (music_* tables)
     * @param SessionManager $sessionManager Manages user sessions and playback
     */
    public function __construct(
        MusicLibraryService $musicLibrary,
        SessionManager $sessionManager
    ) {
        $this->musicLibrary = $musicLibrary;
        $this->sessionManager = $sessionManager;
    }

    /**
     * Lists all artists in the music libraries.
     *
     * GET /music/artists
     *
     * Returns a JSON array of artists with album and track counts. `music_*` rows
     * carry no `library_id`, so the listing spans every music library — which is
     * exactly what the aggregate-across-all-libraries clients already expect
     * (there is no `library_id` parameter on any `/music/*` route).
     *
     * Each artist embeds its album TITLES, fetched for the whole page in ONE
     * batched, ROW-CAPPED query — see
     * {@see MusicLibraryService::MAX_EMBEDDED_ROWS}. As on `/albums`, when the cap
     * bites `album_count` stays the true total and `albums_truncated` is `true`, so
     * a short `albums` list is never silent. It DOES bite on the live library: three
     * artists hold more than {@see MusicLibraryService::MAX_EMBEDDED_ROWS_PER_PARENT}
     * albums (142 / 109 / 104).
     *
     * @param Request $request The HTTP request with optional query params:
     *   - limit: Maximum artists to return (default and hard cap: {@see PageLimit::MAX})
     *   - offset: Pagination offset (default: 0)
     * @param array<string, string> $params Route parameters (unused)
     * @return Response JSON response with artists array
     *
     * @example Response structure:
     * ```json
     * {
     *   "artists": [
     *     {
     *       "name": "Artist Name",
     *       "image_url": null,
     *       "album_count": 5,
     *       "track_count": 42,
     *       "albums_truncated": false,
     *       "albums": ["Album 1", "Album 2"]
     *     }
     *   ],
     *   "total": 2197,
     *   "limit": 100,
     *   "offset": 0
     * }
     * ```
     */
    public function listArtists(Request $request, array $params): Response
    {
        unset($params);

        $limit = $request->queryPageSize('limit', PageLimit::MAX);
        $offset = $request->queryOffset();

        $artists = $this->musicLibrary->getAllArtists($limit, $offset);

        // ONE batched query for the whole page's album titles (never per artist).
        $artistIds = [];
        foreach ($artists as $artistData) {
            $artistIds[] = $artistData->artist->id;
        }
        $albumTitles = $this->musicLibrary->getAlbumTitlesByArtistIds($artistIds);

        $shaped = [];
        foreach ($artists as $artistData) {
            $shaped[] = $this->formatArtist(
                $artistData->artist->name,
                $artistData->artist->imageUrl,
                $artistData->albumCount,
                $artistData->trackCount,
                $albumTitles[$artistData->artist->id] ?? [],
            );
        }

        return (new Response())->json([
            'artists' => $shaped,
            'total' => $this->musicLibrary->getArtistsCount(),
            'limit' => $limit,
            'offset' => $offset,
        ]);
    }

    /**
     * Gets details for a specific artist.
     *
     * GET /music/artists/{mbid}
     *
     * @param Request $request The HTTP request
     * @param array<string, string> $params Route parameters including 'mbid' (the artist NAME —
     *   artists have no client-visible PK, so the display name is the identity)
     * @return Response JSON response with artist details and albums, or 404 if not found
     *
     * @example Response structure:
     * ```json
     * {
     *   "artist": {
     *     "name": "Artist Name",
     *     "image_url": null,
     *     "album_count": 5,
     *     "track_count": 42,
     *     "albums_truncated": false,
     *     "albums": ["Album 1", "Album 2"]
     *   }
     * }
     * ```
     */
    public function getArtist(Request $request, array $params): Response
    {
        unset($request);

        $artistName = $params['mbid'] ?? '';

        if ($artistName === '') {
            return (new Response())->status(400)->json(['error' => 'Artist name is required']);
        }

        return $this->respondArtistByName($artistName);
    }

    /**
     * Gets one artist whose name rides the `name` QUERY PARAMETER (S240).
     *
     * GET /api/v1/music/artist?name=<artist-name>
     *
     * Identical lookup and response shape to {@see self::getArtist()}; the only
     * difference is where the name rides. The query string crosses the relay
     * bridge byte-for-byte and every Request entry point percent-decodes it
     * ($_GET-shape, Workerman `parse_str`, relay envelope `parse_str`), so a name
     * containing `/` (e.g. "AC/DC") resolves here even though the hub's
     * path-traversal guard refuses `%2F` inside a path segment. The name is used
     * verbatim — no re-decoding here (Router::decodePathParams() covers path
     * params; query params arrive decoded exactly once).
     *
     * @param Request $request The HTTP request; required query param `name`
     *   (exact artist display name, percent-encoded on the wire)
     * @param array<string, string> $params Route parameters (unused — static route)
     * @return Response JSON artist detail, 400 when `name` is missing/empty, 404 when unknown
     *
     * @see \Phlix\Server\Core\Application::MUSIC_QUERY_PARAM_ROUTE_TOKEN For the shape decision
     */
    public function getArtistByNameQuery(Request $request, array $params): Response
    {
        unset($params);

        $artistName = $request->queryString('name') ?? '';

        if ($artistName === '') {
            return (new Response())->status(400)->json(['error' => 'Artist name is required']);
        }

        return $this->respondArtistByName($artistName);
    }

    /**
     * Looks one artist up by exact name and answers with its detail payload.
     *
     * Shared by the `{mbid}` path spelling and the S240 `?name=` spelling so both
     * routes resolve through the identical service call and response shape.
     *
     * @param string $artistName Decoded literal artist display name
     * @return Response JSON artist detail or 404 when unknown
     */
    private function respondArtistByName(string $artistName): Response
    {
        $artist = $this->musicLibrary->findArtistByName($artistName);
        if ($artist === null) {
            return (new Response())->status(404)->json(['error' => 'Artist not found']);
        }

        // One artist, so the per-artist window is raised to the absolute batch
        // ceiling — exactly as getAlbum() does for tracks: the detail view is the
        // endpoint that must not truncate a long discography (the list view is the
        // one under fan-out pressure). Without this the live library's three
        // >100-album artists returned 100 of 142 / 109 / 104 albums HERE too.
        $albumTitles = $this->musicLibrary->getAlbumTitlesByArtistIds(
            [$artist['id']],
            MusicLibraryService::MAX_EMBEDDED_ROWS,
        );

        return (new Response())->json([
            'artist' => $this->formatArtist(
                $artist['name'],
                $artist['image_url'],
                $artist['album_count'],
                $artist['track_count'],
                $albumTitles[$artist['id']] ?? [],
            ),
        ]);
    }

    /**
     * Lists all albums in the music libraries.
     *
     * GET /music/albums
     *
     * Returns a JSON array of albums with track counts and artist info. Each album
     * embeds its track list (the browse fast-path every client relies on), fetched
     * for the whole page in ONE batched, ROW-CAPPED query — see
     * {@see MusicLibraryService::MAX_EMBEDDED_ROWS}. When the cap bites, the album's
     * `track_count` stays the true total and `tracks_truncated` is `true`, so a
     * short `tracks` list is never silent.
     *
     * `?artist=` filters server-side. Without it a client can only fetch page 1 and
     * filter locally, and page 1 of the live library spans just 23 of its 2,197
     * artists — so the great majority of artists drilled down to an empty list.
     *
     * @param Request $request The HTTP request with optional query params:
     *   - limit: Maximum albums to return (default and hard cap: {@see PageLimit::MAX})
     *   - offset: Pagination offset (default: 0)
     *   - artist: Exact artist name (case-insensitive) to restrict the page to
     * @param array<string, string> $params Route parameters (unused)
     * @return Response JSON response with albums array
     *
     * @example Response structure:
     * ```json
     * {
     *   "albums": [
     *     {
     *       "name": "Album Name",
     *       "artist": "Artist Name",
     *       "year": 2020,
     *       "album_art_url": null,
     *       "track_count": 12,
     *       "tracks_truncated": false,
     *       "tracks": [...]
     *     }
     *   ],
     *   "total": 5091,
     *   "limit": 100,
     *   "offset": 0,
     *   "artist": null
     * }
     * ```
     */
    public function listAlbums(Request $request, array $params): Response
    {
        unset($params);

        $limit = $request->queryPageSize('limit', PageLimit::MAX);
        $offset = $request->queryOffset();
        $artist = $this->filterValue($request->queryString('artist'));

        $albumRows = $this->musicLibrary->getAllAlbums($limit, $offset, $artist);

        $albumIds = [];
        foreach ($albumRows as $row) {
            $albumIds[] = $this->toInt($row['id'] ?? 0);
        }
        $tracksByAlbum = $this->musicLibrary->getTracksByAlbumIds($albumIds);
        $trackCounts = $this->musicLibrary->getTrackCountsByAlbumIds($albumIds);

        $shaped = [];
        foreach ($albumRows as $row) {
            $albumId = $this->toInt($row['id'] ?? 0);
            $shaped[] = $this->formatAlbum(
                $row,
                $tracksByAlbum[$albumId] ?? [],
                $trackCounts[$albumId] ?? 0,
            );
        }

        return (new Response())->json([
            'albums' => $shaped,
            'total' => $this->musicLibrary->getAlbumsCount($artist),
            'limit' => $limit,
            'offset' => $offset,
            // Echo the applied filter so a client can tell a server-side filter
            // from a server that ignored the parameter.
            'artist' => $artist,
        ]);
    }

    /**
     * Gets details for a specific album.
     *
     * GET /music/albums/{mbid}
     *
     * ⚠ **A title is not an identity.** 2,622 of the live library's 5,091 albums
     * share a title with another album (`Featuring Freshness` ×35), so `?artist=`
     * is what makes this lookup exact; without it the server returns a
     * DETERMINISTIC first match (see
     * {@see MusicLibraryService::findAlbumByTitle()}), which is reproducible but
     * not necessarily the album the user clicked.
     *
     * @param Request $request The HTTP request, optional query param:
     *   - artist: Exact artist name (case-insensitive) disambiguating a shared title
     * @param array<string, string> $params Route parameters including 'mbid' (the album TITLE —
     *   albums have no client-visible PK, so the title is the identity)
     * @return Response JSON response with album details and track listing, or 404 if not found
     *
     * @example Response structure:
     * ```json
     * {
     *   "album": {
     *     "name": "Album Name",
     *     "artist": "Artist Name",
     *     "year": 2020,
     *     "album_art_url": null,
     *     "track_count": 12,
     *     "tracks_truncated": false,
     *     "tracks": [
     *       {"id": "...", "name": "Track 1", "track_number": 1, ...}
     *     ]
     *   }
     * }
     * ```
     */
    public function getAlbum(Request $request, array $params): Response
    {
        $albumName = $params['mbid'] ?? '';

        if ($albumName === '') {
            return (new Response())->status(400)->json(['error' => 'Album name is required']);
        }

        return $this->respondAlbumByTitle($request, $albumName);
    }

    /**
     * Gets one album whose title rides the `name` QUERY PARAMETER (S240).
     *
     * GET /api/v1/music/album?name=<album-title>[&artist=<artist-name>]
     *
     * Identical lookup and response shape to {@see self::getAlbum()}, including
     * the optional `artist` disambiguator for shared titles. The query spelling
     * is the only shape that reaches a title containing `/` through the relay,
     * whose path-traversal guard refuses `%2F` inside a path segment; query
     * strings cross byte-for-byte and arrive percent-decoded exactly once.
     *
     * @param Request $request The HTTP request; required query param `name`
     *   (exact album title, percent-encoded on the wire), optional query param
     *   `artist` (exact artist name disambiguating a shared title)
     * @param array<string, string> $params Route parameters (unused — static route)
     * @return Response JSON album detail, 400 when `name` is missing/empty, 404 when unknown
     *
     * @see \Phlix\Server\Core\Application::MUSIC_QUERY_PARAM_ROUTE_TOKEN For the shape decision
     */
    public function getAlbumByTitleQuery(Request $request, array $params): Response
    {
        unset($params);

        $albumTitle = $request->queryString('name') ?? '';

        if ($albumTitle === '') {
            return (new Response())->status(400)->json(['error' => 'Album name is required']);
        }

        return $this->respondAlbumByTitle($request, $albumTitle);
    }

    /**
     * Looks one album up by exact title and answers with its detail payload.
     *
     * Shared by the `{mbid}` path spelling and the S240 `?name=` spelling so both
     * routes resolve through the identical service call (incl. the optional
     * `?artist=` disambiguator) and response shape.
     *
     * @param Request $request Source of the optional `artist` disambiguator
     * @param string $albumTitle Decoded literal album title
     * @return Response JSON album detail or 404 when unknown
     */
    private function respondAlbumByTitle(Request $request, string $albumTitle): Response
    {
        $album = $this->musicLibrary->findAlbumByTitle(
            $albumTitle,
            $this->filterValue($request->queryString('artist')),
        );
        if ($album === null) {
            return (new Response())->status(404)->json(['error' => 'Album not found']);
        }

        $albumId = $this->toInt($album['id'] ?? 0);
        // One album, so the per-album window is raised to the absolute batch
        // ceiling: the detail view is the endpoint that must not truncate a long
        // compilation (the list view is the one under fan-out pressure).
        $tracksByAlbum = $this->musicLibrary->getTracksByAlbumIds(
            [$albumId],
            MusicLibraryService::MAX_EMBEDDED_ROWS,
        );
        $trackCounts = $this->musicLibrary->getTrackCountsByAlbumIds([$albumId]);

        return (new Response())->json([
            'album' => $this->formatAlbum(
                $album,
                $tracksByAlbum[$albumId] ?? [],
                $trackCounts[$albumId] ?? 0,
            ),
        ]);
    }

    /**
     * Lists all tracks in the music libraries.
     *
     * GET /music/tracks
     *
     * Returns a JSON array of tracks with pagination support.
     *
     * @param Request $request The HTTP request with optional query params:
     *   - limit: Maximum tracks to return (default and hard cap: {@see PageLimit::MAX})
     *   - offset: Pagination offset (default: 0)
     * @param array<string, string> $params Route parameters (unused)
     * @return Response JSON response with tracks array and pagination info
     *
     * @example Response structure:
     * ```json
     * {
     *   "tracks": [
     *     {
     *       "id": "...",
     *       "name": "Track Name",
     *       "artist": "Artist Name",
     *       "album": "Album Name",
     *       "duration_secs": 245,
     *       "track_number": 1
     *     }
     *   ],
     *   "limit": 100,
     *   "offset": 0,
     *   "total": 29245
     * }
     * ```
     */
    public function listTracks(Request $request, array $params): Response
    {
        unset($params);

        $limit = $request->queryPageSize('limit', PageLimit::MAX);
        $offset = $request->queryOffset();

        // The rows come back already paged by SQL — the pre-S99 handler then
        // array_slice()d them by $offset a SECOND time, so `?offset=100` always
        // returned an empty page.
        $tracks = [];
        foreach ($this->musicLibrary->getAllTracks($limit, $offset) as $row) {
            $tracks[] = $this->formatTrack($row);
        }

        return (new Response())->json([
            'tracks' => $tracks,
            'limit' => $limit,
            'offset' => $offset,
            // Counted from music_tracks. The pre-S99 handler summed a
            // `libraries.item_count` column that does not exist in the schema, so
            // `?? 0` fired unconditionally and `total` was hardcoded 0 forever.
            'total' => $this->musicLibrary->getTracksCount(),
        ]);
    }

    /**
     * Gets details for a specific track.
     *
     * GET /music/tracks/{id}
     *
     * @param Request $request The HTTP request
     * @param array<string, string> $params Route parameters including 'id' (the track's
     *   `media_items` UUID)
     * @return Response JSON response with track details, or 404 if not found
     */
    public function getTrack(Request $request, array $params): Response
    {
        unset($request);

        $trackId = $params['id'] ?? '';

        if ($trackId === '') {
            return (new Response())->status(400)->json(['error' => 'Track ID is required']);
        }

        $track = $this->musicLibrary->findTrackByMediaItemId($trackId);

        if ($track === null) {
            return (new Response())->status(404)->json(['error' => 'Track not found']);
        }

        return (new Response())->json(['track' => $this->formatTrack($track)]);
    }

    /**
     * Returns the embedded lyric text for one track.
     *
     * GET /music/{id}/lyrics — `{id}` is the same `media_items` UUID that
     * `GET /music/tracks/{id}` accepts (the public track id). S035b.
     *
     * The lyric body lives on this dedicated surface rather than inlined in the
     * track DTO (size ruling documented in {@see self::formatTrack()}). 200 with
     * `lyrics: null` is a legitimate answer for a track whose stored text is or
     * has become empty — clients must treat null as "nothing to render", never
     * an error. The 400/404 envelopes are byte-ident to `getTrack()` on purpose:
     * zero new wire codes, no existence oracle.
     *
     * @param Request $request The HTTP request
     * @param array<string, string> $params Route parameters including 'id' (the
     *   track's `media_items` UUID)
     * @return Response JSON {'track_id': string, 'lyrics': string|null}, or 400/404
     */
    public function getTrackLyrics(Request $request, array $params): Response
    {
        unset($request);

        $trackId = $params['id'] ?? '';

        if ($trackId === '') {
            return (new Response())->status(400)->json(['error' => 'Track ID is required']);
        }

        $track = $this->musicLibrary->findTrackByMediaItemId($trackId);

        if ($track === null) {
            return (new Response())->status(404)->json(['error' => 'Track not found']);
        }

        $lyrics = $track['lyrics'] ?? null;

        return (new Response())->json([
            'track_id' => $trackId,
            'lyrics' => is_string($lyrics) && $lyrics !== '' ? $lyrics : null,
        ]);
    }

    /**
     * Gets the currently playing track for the session.
     *
     * GET /music/now-playing
     *
     * Returns information about the current playback state including
     * the playing track, position, and playback state.
     *
     * @param Request $request The HTTP request
     * @param array<string, string> $params Route parameters (unused)
     * @return Response JSON response with current playback state
     *
     * @example Response structure:
     * ```json
     * {
     *   "now_playing": {
     *     "track": {...},
     *     "position": 45000,
     *     "state": "playing",
     *     "session_id": "..."
     *   }
     * }
     * ```
     */
    public function nowPlaying(Request $request, array $params): Response
    {
        unset($params);

        $userId = $request->userId ?? '';

        if ($userId === '') {
            // Return empty if no user context
            return (new Response())->json([
                'now_playing' => null,
            ]);
        }

        // Get sessions for user and pick the most recent one
        $sessions = $this->sessionManager->getUserSessions($userId);
        $session = is_array($sessions[0] ?? null) ? $sessions[0] : null;
        if ($session === null) {
            return (new Response())->json([
                'now_playing' => null,
            ]);
        }

        // Get currently playing item from session
        $currentItemId = is_string($session['current_media_id'] ?? null) ? $session['current_media_id'] : null;
        if ($currentItemId === null || $currentItemId === '') {
            return (new Response())->json([
                'now_playing' => null,
            ]);
        }

        // `sessions.current_media_id` IS a media_items UUID, which is the key
        // music_tracks.media_item_id is UNIQUE on.
        $track = $this->musicLibrary->findTrackByMediaItemId($currentItemId);
        if ($track === null) {
            return (new Response())->json([
                'now_playing' => null,
            ]);
        }

        return (new Response())->json([
            'now_playing' => [
                'track' => $this->formatTrack($track),
                'position' => is_int($session['position_ticks'] ?? null) ? $session['position_ticks'] : 0,
                'state' => is_string($session['playback_state'] ?? null) ? $session['playback_state'] : 'stopped',
                'session_id' => is_string($session['id'] ?? null) ? $session['id'] : null,
            ],
        ]);
    }

    /**
     * Narrows a mixed value to int, falling back to 0 for non-numeric input.
     *
     * @param mixed $value Untrusted scalar value (often from JSON / DB rows).
     */
    private function toInt(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_float($value)) {
            return (int) $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }
        return 0;
    }

    /**
     * Narrows a mixed value to int, or null when the value is absent/non-numeric.
     *
     * Distinguishes "no track number" from "track 0", which `toInt()` cannot.
     *
     * @param mixed $value Untrusted scalar value (often from DB rows).
     */
    private function toIntOrNull(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_float($value)) {
            return (int) $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }
        return null;
    }

    /**
     * Narrows a mixed value to float, or null when it is absent/non-numeric.
     *
     * S035b ReplayGain fields: the `music_tracks` DOUBLE columns (migration 139)
     * arrive from Workerman\MySQL emulated prepares as numeric strings; the test
     * seam may hand int/float/string directly. Values pass through UNCLAMPED —
     * round-trip fidelity is the stored-value law — and the scanner already
     * normalized exotic tag spellings (`'-8.42 dB'`, `'8,42 dB'`, unicode minus)
     * at extraction time, so anything still unparseable here is a schema
     * violation: reported as null ("no gain data"), never guessed.
     *
     * @param mixed $value Untrusted scalar value (often from DB rows).
     */
    private function toFloatOrNull(mixed $value): ?float
    {
        if (is_float($value)) {
            return $value;
        }
        if (is_int($value)) {
            return (float) $value;
        }
        if (is_string($value)) {
            $trimmed = trim($value);
            if (is_numeric($trimmed)) {
                return (float) $trimmed;
            }
        }
        return null;
    }

    /**
     * Narrows a mixed value to string, falling back to '' for non-stringable input.
     *
     * @param mixed $value Untrusted scalar value.
     */
    private function toString(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        return '';
    }

    /**
     * Narrows a mixed value to a non-empty string, or null.
     *
     * @param mixed $value Untrusted scalar value.
     */
    private function toStringOrNull(mixed $value): ?string
    {
        $string = $this->toString($value);

        return $string === '' ? null : $string;
    }

    /**
     * Narrows an optional query-string filter to a non-empty string, or null.
     *
     * `?artist=` absent and `?artist=` empty must both mean "no filter", never
     * "match the artist whose name is the empty string".
     */
    private function filterValue(?string $value): ?string
    {
        $trimmed = trim($value ?? '');

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * Formats one artist (plus its already-fetched album titles) for API response.
     *
     * ONE shape for both `/artists` and `/artists/{name}` — the two used to be
     * hand-rolled separately and drifted: the list applied the per-artist window
     * while the detail did too (where the album twin deliberately does not), and
     * NEITHER surfaced the truncation. Sharing the shape is what keeps
     * `albums_truncated` from being present on one endpoint and absent on the other.
     *
     * `album_count` is the artist's TRUE album count and `albums` is the
     * row-capped embedded list ({@see MusicLibraryService::MAX_EMBEDDED_ROWS}), so
     * `albums_truncated` tells a client the two disagree instead of leaving it to
     * read a 100-title list beside "142 albums" as complete. The two numbers count
     * the SAME population, which is what makes the flag trustworthy:
     * `album_count` is `COUNT(DISTINCT al.id)` over
     * `music_artists LEFT JOIN music_albums ON artist_id`, and
     * {@see MusicLibraryService::getAlbumTitlesByArtistIds()} selects
     * `FROM music_albums WHERE artist_id IN (…)` with NO join at all — so unlike
     * the album/track pair there is not even a filtering join that could drop a
     * counted row and fake a truncation, and `music_albums.artist_id` is
     * `NOT NULL` with an `ON DELETE CASCADE` FK (migration 065) so it cannot dangle.
     *
     * @param string $name Artist display name (its client-visible identity).
     * @param string|null $imageUrl Artist image, if any.
     * @param int $albumCount TRUE album count for the artist.
     * @param int $trackCount TRUE track count for the artist.
     * @param list<string> $albumTitles Row-capped embedded album titles.
     * @return array<string, mixed> Formatted artist for response
     */
    private function formatArtist(
        string $name,
        ?string $imageUrl,
        int $albumCount,
        int $trackCount,
        array $albumTitles,
    ): array {
        return [
            'name' => $name,
            'image_url' => $imageUrl,
            'album_count' => $albumCount,
            'track_count' => $trackCount,
            'albums_truncated' => count($albumTitles) < $albumCount,
            'albums' => $albumTitles,
        ];
    }

    /**
     * Formats an album row (plus its already-fetched tracks) for API response.
     *
     * Key names are contract: clients read `name` (NOT `title` — the album title
     * doubles as the drill-down key), `artist`, `year`, `track_count` and the
     * embedded `tracks` list.
     *
     * `track_count` is the album's TRUE indexed track count and `tracks` is the
     * row-capped embedded list ({@see MusicLibraryService::MAX_EMBEDDED_ROWS}), so
     * `tracks_truncated` tells a client the two disagree instead of leaving it to
     * infer a short list is a complete one.
     *
     * @param array<string, mixed> $album Album row from {@see MusicLibraryService::getAllAlbums()}
     * @param list<array<string, mixed>> $trackRows This album's joined track rows
     * @param int $trackCount True indexed track count from
     *        {@see MusicLibraryService::getTrackCountsByAlbumIds()}
     * @return array<string, mixed> Formatted album for response
     */
    private function formatAlbum(array $album, array $trackRows, int $trackCount): array
    {
        $tracks = [];
        foreach ($trackRows as $row) {
            $tracks[] = $this->formatTrack($row);
        }

        return [
            'name' => $this->toString($album['title'] ?? ''),
            'artist' => $this->toStringOrNull($album['artist_name'] ?? null),
            'year' => $this->toIntOrNull($album['year'] ?? null),
            'album_art_url' => $this->toStringOrNull($album['album_art_url'] ?? null),
            'track_count' => $trackCount,
            'tracks_truncated' => count($tracks) < $trackCount,
            'tracks' => $tracks,
        ];
    }

    /**
     * Formats a track row for API response.
     *
     * The public track id is the `media_items` UUID, NOT `music_tracks.id`: it is
     * what `GET /music/tracks/{id}` accepts, what `sessions.current_media_id`
     * stores, and what the signed `/media/{id}/stream` URL below addresses.
     *
     * `album_artist` mirrors `artist` because `music_tracks.artist_id` is the
     * scanner's denormalization of the ALBUM's artist. `genre` / `composer` have
     * no column in the music schema, so they stay null (they were also always null
     * before S99 — the scanner never wrote them into `metadata_json` either) and
     * are kept in the payload so the response shape does not change.
     *
     * There is deliberately NO `path` key. It used to expose the server's absolute
     * filesystem layout, and this payload is now reachable over the internet-facing
     * hub relay (S100 widened the allowlist to `/api/v1/music`); `MediaItemShaper`
     * has always emitted no `path`, so music was the outlier. `stream_url` is the
     * only locator a client needs. (Checked: no client renders it — `phlix-ui`,
     * console, roku and tizen/windows never read it, and the mobile normalizer
     * defaults it to `''`.)
     *
     * **S035b keys.** `replay_gain_track` / `replay_gain_album` carry the RAW
     * per-track / per-album ReplayGain dB values persisted by the scan (migration
     * 139 `music_tracks` DOUBLE columns), passed through UNCLAMPED — round-trip
     * fidelity is the stored-value law and the server never applies them itself
     * (posture note: `config/ffmpeg.php` loudness block). `has_lyrics` is a
     * presence flag ONLY: the full lyric text (up to 1 MiB per row —
     * {@see \Phlix\Media\Music\MusicLibraryScanner} `LYRICS_MAX_BYTES`) is
     * deliberately NOT inlined. A tracks page is up to {@see PageLimit::MAX}
     * rows and music JSON is buffered whole by the resident relay/HTTP workers
     * (music is not in the streamed-prefix family; the embedded-rows doctrine
     * caps payloads near ~1.4 MB), so inlining could drive one browse response
     * toward ~100 MiB. Clients fetch the text per track from
     * `GET /api/v1/music/{id}/lyrics` when this flag is true; stored `''` counts
     * as no lyrics so the flag and the route can never disagree.
     *
     * @param array<string, mixed> $track Joined track row from {@see MusicLibraryService}
     * @return array<string, mixed> Formatted track for response
     */
    private function formatTrack(array $track): array
    {
        // A music track row IS a media_items row, so its id is directly
        // servable by the generic Range-safe GET /media/{id}/stream endpoint
        // (PreRouterFastPaths::serveMediaStream). Mint a signed URL for direct-play,
        // mirroring the AudiobookController convention.
        $trackId = $this->toString($track['media_item_id'] ?? '');
        $streamUrl = null;
        if ($trackId !== '') {
            $streamUrl = SignedUrl::fromEnv()->mint(
                '/media/' . $trackId . '/stream',
                null,
                null,
                \Phlix\Server\Http\RequestContext::getProfileId(),
            );
        }

        $artist = $this->toStringOrNull($track['artist_name'] ?? null);
        $lyrics = $track['lyrics'] ?? null;

        return [
            'id' => $trackId !== '' ? $trackId : null,
            'name' => $this->toStringOrNull($track['title'] ?? null),
            'artist' => $artist,
            'album' => $this->toStringOrNull($track['album_name'] ?? null),
            'album_artist' => $artist,
            'year' => $this->toIntOrNull($track['album_year'] ?? null),
            'genre' => null,
            'track_number' => $this->toIntOrNull($track['track_number'] ?? null),
            'disc_number' => $this->toIntOrNull($track['disc_number'] ?? null),
            'duration_secs' => $this->toIntOrNull($track['duration_secs'] ?? null),
            'composer' => null,
            'stream_url' => $streamUrl,
            'replay_gain_track' => $this->toFloatOrNull($track['replay_gain_track'] ?? null),
            'replay_gain_album' => $this->toFloatOrNull($track['replay_gain_album'] ?? null),
            'has_lyrics' => is_string($lyrics) && $lyrics !== '',
        ];
    }
}
