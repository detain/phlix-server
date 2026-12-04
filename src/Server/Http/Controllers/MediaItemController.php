<?php

/**
 * Phlix media server component: Controllers.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Server\Http\Controllers;

use Phlix\Common\Time\HttpDate;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\Response;
use Phlix\Media\Library\ItemRepository;
use Phlix\Media\Library\MediaItemShaper;
use Phlix\Media\Library\RatingGate;
use Phlix\Media\Library\StreamTrackShaper;
use Phlix\Media\MediaAsset\StreamProbeScheduler;
use Phlix\Media\Markers\MarkerService;
use Phlix\Media\Markers\SkipButtonSpec;
use Phlix\Media\Playback\GaplessPlaybackManager;
use Phlix\Media\Streaming\AbrLadder;
use Phlix\Media\Streaming\QualitySelector;
use Phlix\Media\Streaming\Rendition;
use Phlix\Media\Streaming\SourceProfile;
use Phlix\Media\Streaming\Trickplay\TrickplayController;
use Phlix\Media\MarkerService as ChapterMarkerService;
use Phlix\Media\MarkerType;
use Phlix\Media\Music\MusicLibraryService;

class MediaItemController
{
    /**
     * `media_items.type` members that exist purely to group other rows and are
     * never themselves playable.
     *
     * Used by {@see shufflePlay()} to decide what a childless item means. It is
     * deliberately an exclusion list rather than an allow-list of playable
     * leaves: the leaf set is open (`movie`, `episode`, `video`, `track`,
     * `audio`, `book`, `photo`, `audiobook`, …) and grows as new library types
     * land, whereas the container set is small and stable. An allow-list is how
     * this check previously came to 404 on a childless `track`/`book`/`photo`/
     * `audiobook` — it named only `movie` and `audio`.
     *
     * ⚠ **CORRECTED (S97): `album` and `artist` ARE scanner-created.** This comment
     * used to claim the music scanner writes only `track`. It does not —
     * {@see \Phlix\Media\Music\MusicLibraryScanner} mints an `artist` row and an
     * `album` row for every artist/album it indexes, and production carries
     * **4,656 `artist` + 10,966 `album` + 61,105 `track`** rows in `media_items`,
     * matching `music_*` exactly (measured read-only 2026-07-27). Only `music`
     * itself has no rows. They are still listed here because they are containers:
     * a `media_items` album/artist id is NOT streamable, so returning one from
     * shuffle hands the client an id it cannot play.
     *
     * Their children do NOT live in `media_items.parent_id` — S97 settled that the
     * `music_*` tables are the one authoritative music hierarchy and this column is
     * never written for music — so {@see shufflePlay()} resolves them through
     * {@see \Phlix\Media\Music\MusicLibraryService} instead of `findByParent()`.
     *
     * @var list<string>
     */
    private const CONTAINER_TYPES = ['series', 'season', 'music', 'album', 'artist'];

    /**
     * The `media_items.type` members whose hierarchy lives in the `music_*` tables
     * rather than in `media_items.parent_id` (S97).
     *
     * @var list<string>
     */
    private const MUSIC_CONTAINER_TYPES = ['album', 'artist'];

    private ItemRepository $itemRepository;
    private MarkerService $markerService;
    private GaplessPlaybackManager $gaplessManager;
    private TrickplayController $trickplayController;
    private ChapterMarkerService $chapterMarkerService;

    /**
     * Shared parental-control access gate. Null in legacy/no-container contexts,
     * in which case every gate check is a strict no-op (owner-safe).
     */
    private ?RatingGate $ratingGate;

    /**
     * The `music_*` read path (S97), used by {@see shufflePlay()} to turn an album
     * or artist id into playable TRACK ids.
     *
     * Optional, and a null instance degrades music shuffle to the pre-S97 404
     * rather than to a wrong answer: without it there is no way to reach a music
     * container's children at all, because `media_items.parent_id` is never written
     * for music.
     */
    private ?MusicLibraryService $musicLibrary;

    /**
     * Enqueues the background stream probe for a legacy item on playback info (see
     * {@see \Phlix\Media\Library\StreamProbeBackfill::needsFullStreamProbe()}). Enqueue only, never a
     * probe. Built on first use when not injected (the optional ctor arg is a test seam).
     */
    private ?StreamProbeScheduler $streamProbeScheduler;

    public function __construct(
        ItemRepository $itemRepository,
        MarkerService $markerService,
        GaplessPlaybackManager $gaplessManager,
        TrickplayController $trickplayController,
        ChapterMarkerService $chapterMarkerService,
        ?RatingGate $ratingGate = null,
        ?MusicLibraryService $musicLibrary = null,
        ?StreamProbeScheduler $streamProbeScheduler = null
    ) {
        $this->streamProbeScheduler = $streamProbeScheduler;
        $this->itemRepository = $itemRepository;
        $this->markerService = $markerService;
        $this->gaplessManager = $gaplessManager;
        $this->trickplayController = $trickplayController;
        $this->chapterMarkerService = $chapterMarkerService;
        $this->ratingGate = $ratingGate;
        $this->musicLibrary = $musicLibrary;
    }

    /**
     * Resolve the active profile's parental cap for the current request, or null
     * (the permissive no-op) when the gate is unwired or the profile/account is
     * not capped (owner-safe).
     *
     * 🚨 S235 — an UNIDENTIFIED request is NOT permissive here. It resolves
     * {@see RatingGate::denyAll()}, so every guard below fails closed. That is
     * load-bearing on THIS controller specifically: `getDownload()` was the one
     * gate-carrying handler registered on a PUBLIC route
     * (`Application::loadMediaRoutes()`) until S423 moved that route behind
     * AuthMiddleware, and while the filter was null for an anonymous caller the
     * cap was skipped and a signed `/media/{id}/stream` URL was minted for any
     * item id — a parental bypass reachable by simply dropping the Bearer
     * token. The handler-side deny-all stays as defence-in-depth: it refuses
     * any caller that reaches the handler without a user, whatever the route
     * table says.
     *
     * @return array{allowedRatings: list<string>, allowUnrated: bool}|null
     */
    private function resolveRatingFilter(Request $request): ?array
    {
        if ($this->ratingGate === null) {
            return null;
        }

        return $this->ratingGate->resolveFilterForUser($request->userId ?? '');
    }

    /**
     * Over-cap predicate for the two ASSET rails (`/api/v1/media/{id}/trickplay`,
     * `…/chapters/{index}/thumbnail`).
     *
     * M-2 (security scan @9e765895): those rails carry the media file's own
     * S235 rating invariant — for IDENTIFIED requests. S-http-03 moved both
     * behind the route-level AuthMiddleware group, so an anonymous caller is
     * refused with a 401 before reaching either handler; the public posture
     * this predicate was originally shaped around is gone. The empty-user-id
     * arm stays: handler-level callers that bypass the route table (relay
     * dispatch, direct calls) keep byte-identical behavior, and
     * `resolveRatingFilter()` deliberately answers `denyAll()` for an
     * unidentified caller (the S235 handler-side posture that protects the
     * authed rails), so reusing it verbatim here would refuse exactly the
     * callers this predicate still serves. Any request that does carry a user
     * gets the exact same effective-rating gate {@see self::show()} applies,
     * including the 404-never-403 shape so a refusal cannot confirm existence.
     *
     * @param array<string, mixed> $item The already-loaded media row.
     */
    private function identifiedRequestIsOverCap(Request $request, array $item): bool
    {
        $userId = $request->userId ?? '';
        if ($userId === '' || $this->ratingGate === null) {
            return false;
        }

        $filter = $this->resolveRatingFilter($request);

        return $filter !== null && !$this->ratingGate->isAllowed($item, $filter);
    }

    /**
     * @param array<string, string> $params
     */
    public function index(Request $request, array $params): Response
    {
        $libraryId = $params['library_id'] ?? null;
        $type = $request->queryString('type');
        // SECURITY: page size is clamped to PageLimit::MAX server-side. An
        // unclamped `?limit=` here reaches `LIMIT ?` and can OOM the resident
        // Workerman worker that is serving every other user.
        $limit = $request->queryPageSize('limit', 100);
        $offset = $request->queryOffset();

        $filter = $this->resolveRatingFilter($request);

        if ($libraryId) {
            if ($type !== null) {
                $items = $this->itemRepository->getByType(
                    $libraryId,
                    $type,
                    $limit,
                    $offset,
                    $filter['allowedRatings'] ?? null,
                    $filter['allowUnrated'] ?? true
                );
            } else {
                $items = $this->itemRepository->getByLibrary($libraryId, $limit, $offset);
            }
        } else {
            $items = $this->itemRepository->searchFuzzy($request->queryString('q', '') ?? '', $limit);
        }

        // Parental cap: drop over-cap items (by effective rating) for a capped
        // active profile. No-op for the owner / un-capped profile. getByType
        // already caps in SQL; this also covers getByLibrary + fuzzy search.
        if ($filter !== null && $this->ratingGate !== null) {
            $items = $this->ratingGate->filterItems($items, $filter, 'id');
        }

        return (new Response())->json(['items' => $items]);
    }

    /**
     * @param array<string, string> $params
     */
    public function show(Request $request, array $params): Response
    {
        $item = $this->itemRepository->findById($params['id']);

        if (!$item) {
            return (new Response())->errorPlain(404, 'Item not found');
        }

        // Parental cap: a capped profile requesting an over-cap item (by
        // effective rating) gets a 404 so no detail — and no signed stream_url —
        // is disclosed. No-op for the owner / un-capped profile.
        $filter = $this->resolveRatingFilter($request);
        if ($filter !== null && $this->ratingGate !== null && !$this->ratingGate->isAllowed($item, $filter)) {
            return (new Response())->errorPlain(404, 'Item not found');
        }

        // Enrich into the public media-item shape (poster URLs, genres, overview,
        // season/episode numbers, …) + streams so the detail/player pages don't
        // render a blank hero. Mirrors WebPortalRouter::getMediaItem().
        $itemId = is_string($item['id'] ?? null) ? $item['id'] : '';
        $shaped = MediaItemShaper::shapeDetail($item, $this->itemRepository->getItemStreams($itemId));

        // Mint a signed direct-play URL (the <video src> can't attach a Bearer
        // header and /media/{id}/stream is gated). Mirrors WebPortalRouter.
        if ($itemId !== '') {
            // Bound to the session's profile, so the direct-play path applies that
            // profile's schedule and stream cap to this URL (see SignedUrl::mint()).
            $shaped['stream_url'] = \Phlix\Auth\SignedUrl::fromEnv()->mint(
                '/media/' . $itemId . '/stream',
                null,
                null,
                \Phlix\Server\Http\RequestContext::getProfileId(),
            );
        }

        // S-once-36 (finding phlix-server-once-034): alternate-version sources
        // view for grouped items. ADD-ONLY — ungrouped items (and the first
        // copy of a title whose sibling has not arrived) respond byte-
        // identically, no `sources` key. Version PICK is the client
        // requesting the chosen sibling's own id — that item's detail /
        // playback-info / stream_url is its play entry; no new routes.
        $versionGroup = is_string($item['version_group'] ?? null) ? $item['version_group'] : null;
        if ($versionGroup !== null && $versionGroup !== '') {
            $members = $this->itemRepository->findByVersionGroup($versionGroup);
            $memberIds = [];
            foreach ($members as $member) {
                $memberId = is_string($member['id'] ?? null) ? $member['id'] : null;
                if ($memberId !== null && $memberId !== '') {
                    $memberIds[] = $memberId;
                }
            }

            if ($memberIds !== []) {
                $shaped['sources'] = $this->buildVersionSources(
                    $members,
                    $this->itemRepository->streamsForItems($memberIds),
                    $itemId,
                    $this->playbackConstraintsFromQuery($request)
                );
            }
        }

        return (new Response())->json(['item' => $shaped]);
    }

    /**
     * @param array<string, string> $params
     */
    public function search(Request $request, array $params): Response
    {
        $query = $request->queryString('q', '') ?? '';

        if ($query === '') {
            return (new Response())->errorPlain(400, 'Query parameter "q" is required');
        }

        $items = $this->itemRepository->searchFuzzy($query);
        return (new Response())->json(['items' => $items]);
    }

    /**
     * @param array<string, string> $params
     */
    public function recentlyAdded(Request $request, array $params): Response
    {
        $libraryId = $params['library_id'] ?? null;
        // SECURITY: clamped server-side (see index()).
        $limit = $request->queryPageSize('limit', 20);

        if (!$libraryId) {
            return (new Response())->errorPlain(400, 'Library ID is required');
        }

        $items = $this->itemRepository->getRecentlyAdded($libraryId, $limit);
        return (new Response())->json(['items' => $items]);
    }

    /**
     * @param array<string, string> $params
     */
    public function delete(Request $request, array $params): Response
    {
        $item = $this->itemRepository->findById($params['id']);

        if (!$item) {
            return (new Response())->errorPlain(404, 'Item not found');
        }

        $this->itemRepository->delete($params['id']);

        return (new Response())->json(['message' => 'Item deleted successfully.']);
    }

    /**
     * Get playback info including markers and skip-spec for a media item.
     *
     * @param array<string, string> $params
     */
    public function getPlaybackInfo(Request $request, array $params): Response
    {
        $item = $this->itemRepository->findById($params['id']);

        if (!$item) {
            return (new Response())->errorPlain(404, 'Item not found');
        }

        // Parental cap: an over-cap item (by effective rating) is 404 here too, so
        // a capped profile never gets markers/tracks/signed subtitle URLs. No-op
        // for the owner / un-capped profile.
        $filter = $this->resolveRatingFilter($request);
        if ($filter !== null && $this->ratingGate !== null && !$this->ratingGate->isAllowed($item, $filter)) {
            return (new Response())->errorPlain(404, 'Item not found');
        }

        $itemId = is_string($item['id'] ?? null) ? $item['id'] : '';
        $markers = $this->markerService->getMarkers($itemId);
        $skipSpec = SkipButtonSpec::fromMarkerSet($markers);

        $introMarker = $markers->intro !== null
            ? ['start_seconds' => $markers->intro->start_seconds, 'end_seconds' => $markers->intro->end_seconds]
            : null;

        $outroMarker = $markers->outro !== null
            ? ['start_seconds' => $markers->outro->start_seconds, 'end_seconds' => $markers->outro->end_seconds]
            : null;

        $chapters = [];
        foreach ($markers->chapters as $chapter) {
            $chapters[] = [
                'start_seconds' => $chapter->start_seconds,
                'end_seconds' => $chapter->end_seconds,
                'title' => $chapter->title,
            ];
        }

        // P3B: audio + subtitle track metadata from media_streams for the
        // player's selection menus. Shaped by the shared StreamTrackShaper so
        // this API path and WebPortalRouter::getPlaybackInfo() (the other
        // dispatch path) emit byte-identical shapes.
        //
        // Playback info serves the STORED rows and never forks ffprobe in the request.
        // A legacy item (unprobed, no subtitle row, fewer than two audio rows) is
        // repaired in the background: the scheduler enqueues a full-track-set probe
        // that the MediaAssetWorker runs off the request path, so the NEXT playback
        // has the full track set. The enqueue is a cheap file write. The same
        // scheduler and predicate serve WebPortalRouter::getPlaybackInfo().
        $streams = $this->itemRepository->getItemStreams($itemId);
        $this->streamProbeScheduler()->scheduleIfLegacy($item, $streams);
        $audioTracks = StreamTrackShaper::audioTracks($streams);
        $subtitleTracks = StreamTrackShaper::subtitleTracks($streams, $itemId);

        // P7: Include crossfade/gapless preferences for sequential playback
        $userId = $request->userId ?? '';
        $playbackPrefs = $this->gaplessManager->getPreferences($userId);

        // S-once-31 (S508 wired): parse the request-side constraints FIRST so the
        // quality-ladder preview below is filtered through them (not just echoed
        // alongside them) — finding phlix-server-once-009.
        $constraints = $this->playbackConstraintsFromQuery($request);

        // Build the quality ladder preview (url => null for each rung).
        $qualityLadder = $this->buildQualityLadder($item, $request, $constraints);

        $payload = [
            'item_id' => $itemId,
            'intro_marker' => $introMarker,
            'outro_marker' => $outroMarker,
            'chapters' => $chapters,
            'skip_button_spec' => $skipSpec->toArray(),
            'quality_ladder' => $qualityLadder,
            'audio_tracks' => $audioTracks,
            'subtitle_tracks' => $subtitleTracks,
            'crossfade' => [
                'enabled' => $playbackPrefs->isCrossfadeEnabled(),
                'duration' => $playbackPrefs->crossfadeDuration,
                'fade_out' => $playbackPrefs->crossfadeFadeOut,
                'fade_in' => $playbackPrefs->crossfadeFadeIn,
            ],
        ];

        // S508 (AD-8) echo, S-once-31 application: the parsed constraints above now
        // DRIVE the `quality_ladder` preview via QualitySelector::constrainLadder(), so
        // this ADD-ONLY block describes what the server actually applies rather than
        // merely acknowledging the request. `?forceTranscode` / `?excludeHevc` mirror
        // the option names QualitySelector::selectQuality honors at stream-creation
        // time. When NEITHER query key is present the block is omitted entirely, so the
        // response stays byte-identical for every pre-S508 client (same add-only
        // discipline as `trickplay_bif_url` / `user_data`).
        if ($constraints !== null) {
            $payload['playback_constraints'] = $constraints;
        }

        return (new Response())->json($payload);
    }

    /**
     * S508 (AD-8): read the request-side playback constraints from the query string.
     *
     * `?forceTranscode` / `?excludeHevc` mirror the `force_transcode` / `exclude_hevc`
     * options of {@see \Phlix\Media\Streaming\QualitySelector::selectQuality()}, where
     * the stream-creation honoring happens (this pre-flight endpoint never probes or
     * creates a job). Since S-once-31 the parsed map is not only echoed: it also drives
     * the `quality_ladder` preview through {@see \Phlix\Media\Streaming\QualitySelector::constrainLadder()},
     * so the echo and the advertised ladder agree. Returns the parsed map carrying ONLY
     * the keys whose query param was actually supplied, or `null` when neither is
     * present so the caller omits the block byte-identically.
     *
     * @return array<string, bool>|null
     */
    private function playbackConstraintsFromQuery(Request $request): ?array
    {
        $constraints = [];
        foreach (['forceTranscode' => 'force_transcode', 'excludeHevc' => 'exclude_hevc'] as $param => $key) {
            if (array_key_exists($param, $request->query)) {
                $constraints[$key] = self::queryTruthy($request->query[$param]);
            }
        }

        return $constraints === [] ? null : $constraints;
    }

    /**
     * S-once-36 (finding phlix-server-once-034): shape a version group's
     * members into the detail response's `sources[]` view.
     *
     * Per-member facts, all sourced from PERSISTED rows (no probing):
     *  - `quality` reads the stored media_streams rows — the video row is the
     *    TALLEST one (the same pick the transcode ladder's cap uses), the
     *    audio row the lowest-indexed; every field stays null when no row
     *    carries it. `duration_seconds` comes from the item's metadata blob
     *    (top level or the A1 `source` sub-blob), null when unscanned.
     *  - `constraints.hevc`/`.av1` state the member's video codec family.
     *  - `meets_playback_constraints` is add-only per the S-once-31 echo
     *    discipline: present ONLY when the request carried playback
     *    constraints, and it reports the one constraint that excludes direct
     *    play outright (exclude_hevc on an HEVC source). force_transcode
     *    never excludes a source — transcoded play is still playable — so it
     *    is intentionally NOT folded in here.
     *
     * @param list<array<string, mixed>>                    $members        Hydrated group rows (listing order).
     * @param array<string, list<array<string, mixed>>>     $streamsByItem  Bulk stream rows keyed by item id.
     * @param string                                        $currentItemId  The id this detail response is for.
     * @param array<string, bool>|null                      $constraints    Parsed request constraints, or null.
     *
     * @return list<array<string, mixed>>
     */
    private function buildVersionSources(
        array $members,
        array $streamsByItem,
        string $currentItemId,
        ?array $constraints
    ): array {
        $sources = [];
        foreach ($members as $member) {
            $memberId = is_string($member['id'] ?? null) ? $member['id'] : '';
            if ($memberId === '') {
                continue;
            }

            $video = null;
            $audio = null;
            foreach ($streamsByItem[$memberId] ?? [] as $stream) {
                $streamType = $stream['stream_type'] ?? null;
                if ($streamType === 'video') {
                    $streamHeight = is_numeric($stream['height'] ?? null) ? (int) $stream['height'] : 0;
                    $videoHeight = $video !== null && is_numeric($video['height'] ?? null) ? (int) $video['height'] : 0;
                    if ($video === null || $streamHeight > $videoHeight) {
                        $video = $stream;
                    }
                } elseif ($streamType === 'audio' && $audio === null) {
                    $audio = $stream;
                }
            }

            $videoCodec = is_string($video['codec'] ?? null) ? strtolower($video['codec']) : '';
            $hevc = in_array($videoCodec, ['hevc', 'h265', 'hvc1', 'hev1'], true);
            $av1 = $videoCodec === 'av1';

            $durationSeconds = null;
            $metadata = is_array($member['metadata'] ?? null) ? $member['metadata'] : [];
            $sourceBlob = is_array($metadata['source'] ?? null) ? $metadata['source'] : [];
            foreach (
                [
                    $metadata['duration_seconds'] ?? null,
                    $metadata['duration'] ?? null,
                    $sourceBlob['duration_seconds'] ?? null,
                    $sourceBlob['duration'] ?? null,
                ] as $candidate
            ) {
                if (is_numeric($candidate)) {
                    $durationSeconds = (int) $candidate;
                    break;
                }
            }

            $constraintView = ['hevc' => $hevc, 'av1' => $av1];
            if ($constraints !== null) {
                $constraintView['meets_playback_constraints'] =
                    !($constraints['exclude_hevc'] ?? false) || !$hevc;
            }

            $sources[] = [
                'media_item_id' => $memberId,
                'name' => $member['name'] ?? null,
                'current' => $memberId === $currentItemId,
                'quality' => [
                    'width' => $video['width'] ?? null,
                    'height' => $video['height'] ?? null,
                    'video_codec' => $video['codec'] ?? null,
                    'audio_codec' => $audio['codec'] ?? null,
                    'bitrate' => $video['bitrate'] ?? null,
                    'duration_seconds' => $durationSeconds,
                ],
                'constraints' => $constraintView,
            ];
        }

        return $sources;
    }

    /**
     * S508 (AD-8): the canonical truthy parse for a playback-constraint query param.
     *
     * Mirrors the repo's boundary parser ({@see LibraryController::toBool()}) but uses
     * the S508-truthy set `1`/`true`/`yes` (case-insensitive, trimmed). A present-but-
     * unrecognised value (`0`, `false`, empty) parses to false yet still counts as
     * "supplied"; anything non-scalar is false.
     */
    private static function queryTruthy(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value === 1;
        }
        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['1', 'true', 'yes'], true);
        }

        return false;
    }


    /**
     * Returns the stream-probe scheduler, building it on first use when none was injected
     * (mirrors WebPortalRouter::streamProbeScheduler() so both dispatch paths enqueue identically).
     */
    private function streamProbeScheduler(): StreamProbeScheduler
    {
        return $this->streamProbeScheduler ??= new StreamProbeScheduler();
    }

    /**
     * Builds the pre-flight ABR ladder PREVIEW for a media item (D6).
     *
     * Advertisement-only: NO transcode job is created and the source is NOT
     * probed — this is purely the ladder a play would produce, so a pre-flight UI
     * can show "here's the quality you'll get" before the user presses play. It is
     * a DIFFERENT key from a real job's `variants[]` (per-item, not per-job, and
     * nothing is playable yet), so every entry's `url` is `null`.
     *
     * The ladder is built from A1's persisted `metadata_json['source']` blob
     * (already-decoded by {@see ItemRepository::hydrateItem()} — NOT re-decoded
     * here). When that blob is absent or is missing width/height (an item not yet
     * scanned with A1's source-metadata capture, or pre-A1), this returns `null`
     * — graceful degradation, no error. The device profile is resolved exactly as
     * {@see \Phlix\Server\Http\Controllers\TranscodeController::start()} does: an
     * explicit `?profile=` wins, else it is derived from the `X-Phlix-Device-Type`
     * header ({@see self::mapDeviceTypeToProfile()}, a byte-identical mapping to
     * TranscodeController's).
     *
     * @param array<string, mixed>     $item       The hydrated media item (with decoded `metadata`).
     * @param Request                  $request    The current request (for `?profile=` / device header).
     * @param array<string, bool>|null $constraints S-once-31: parsed playback constraints
     *                                              from the query, or null when neither
     *                                              was supplied (ladder unfiltered,
     *                                              byte-identical preview).
     *
     * @return list<array<string, mixed>>|null The flat Rendition-shape ladder
     *                                          (each `url` null), or null when the
     *                                          item has no usable source metadata.
     */
    private function buildQualityLadder(array $item, Request $request, ?array $constraints): ?array
    {
        $metadata = $item['metadata'] ?? null;
        $source = is_array($metadata) ? ($metadata['source'] ?? null) : null;
        if (!is_array($source)) {
            return null; // pre-A1 / unscanned item — no source metadata to build from
        }

        /** @var array<string, mixed> $source */
        $sourceProfile = SourceProfile::fromSourceMetadata($source);
        // Incomplete source (missing width or height) → graceful null, not an error.
        if ($sourceProfile->width === null || $sourceProfile->height === null) {
            return null;
        }

        $explicit = $request->queryString('profile');
        if (is_string($explicit) && $explicit !== '') {
            $profileName = $explicit;
        } else {
            $profileName = $this->mapDeviceTypeToProfile($request->getHeader('X-Phlix-Device-Type') ?? '');
        }

        $ladder = (new AbrLadder())->build($sourceProfile, $profileName);

        // Preview only: no job exists, so nothing is playable — every url stays null
        // (Rendition::toArray() already yields url => null).
        $rows = array_map(
            static fn (Rendition $rendition): array => $rendition->toArray(),
            $ladder->streamVariants(),
        );

        // S-once-31 (S508 wired): honor `?excludeHevc` / `?forceTranscode` on the
        // preview itself — the same two options selectQuality applies at stream-creation
        // time, expressed at the ladder level. Null constraints ⇒ untouched rows.
        return $constraints === null
            ? $rows
            : QualitySelector::constrainLadder($rows, $constraints);
    }

    /**
     * Maps an `X-Phlix-Device-Type` header value to a transcode quality profile.
     *
     * Thin `@phlix/ui` clients advertise their platform via the header but don't
     * pass an explicit `?profile=`; this picks a sensible default profile per
     * platform. The lookup is case-insensitive. Anything unknown or empty falls
     * back to `web` (the historical default). Every arm resolves to a profile
     * defined by {@see \Phlix\Media\Streaming\QualitySelector} (generic,
     * mobile-low, mobile-high, web, tv-4k); any arm added later must keep that
     * invariant — the controller test asserts each mapped profile is known.
     *
     * IMPORTANT: this mapping table MUST stay byte-identical to
     * {@see \Phlix\Server\Http\Controllers\TranscodeController::mapDeviceTypeToProfile()}
     * so the pre-flight `quality_ladder` preview and the real transcode job agree
     * on the device profile. A controller test asserts the two tables are identical.
     *
     * Mapping:
     *   samsung-tizen, tizen      → samsung-tizen  (AD-8 / S507 — its own profile)
     *   roku                      → tv-4k
     *   android, ios               → mobile-high
     *   windows                    → generic
     *   (anything else / missing)  → web
     *
     * @param string $deviceType The raw header value (may be empty).
     *
     * @return string A profile name QualitySelector understands.
     */
    private function mapDeviceTypeToProfile(string $deviceType): string
    {
        return match (strtolower(trim($deviceType))) {
            'samsung-tizen', 'tizen' => 'samsung-tizen',
            'roku' => 'tv-4k',
            'android', 'ios' => 'mobile-high',
            'windows' => 'generic',
            default => 'web',
        };
    }

    /**
     * GET /api/v1/media/{id}/trickplay
     *
     * Returns the trickplay artefact URLs for a media item. These point at the
     * `/trickplay/{itemId}/` routes.
     *
     * `trickplay_bif_url` — the Roku trick-mode archive — is emitted **only when
     * the `.bif` is actually on disk**, and the key is absent otherwise rather
     * than present-and-null. The sprite/timeline pair is reported from the DB
     * columns and is independent of it: an item can have one without the other
     * (the BIF write is best-effort and runs after the sprite), so the two are
     * resolved separately rather than sharing a branch.
     *
     * @param Request $request HTTP request
     * @param array<string, string> $params Route params with 'id' key
     *
     * @return Response 200 with {sprite_url, timeline_url, trickplay_bif_url?} —
     *                  since S-http-03 each advertised URL is a minted SignedUrl
     *                  token bound to the active profile (S-http-03);
     *                  404 if the item does not exist — or if an IDENTIFIED
     *                  request is over the item's effective parental cap (M-2)
     */
    public function getTrickplay(Request $request, array $params): Response
    {
        $itemId = $params['id'] ?? '';

        if ($itemId === '') {
            return (new Response())->errorPlain(400, 'Media item ID is required');
        }

        $item = $this->itemRepository->findById($itemId);
        if ($item === null) {
            return (new Response())->errorPlain(404, 'Item not found');
        }

        // M-2: the trickplay sprite/timeline/BIF set is a frame-accurate copy of
        // the media itself, so an identified caller over the item's effective
        // rating gets the exact show() refusal (404, never 403). Since S-http-03
        // the rail is AuthMiddleware-gated route-side — an anonymous request
        // 401s before reaching this handler — so the empty-userId arm of
        // identifiedRequestIsOverCap() now only answers callers that arrived
        // through a path bypassing the route table; its posture is unchanged.
        if ($this->identifiedRequestIsOverCap($request, $item)) {
            return (new Response())->errorPlain(404, 'Item not found');
        }

        // Check if trickplay data exists for this item
        $spritePath = is_string($item['trickplay_sprite_path'] ?? null) ? $item['trickplay_sprite_path'] : null;
        $timelinePath = is_string($item['trickplay_timeline_path'] ?? null) ? $item['trickplay_timeline_path'] : null;

        // S-http-03 (phlix-server-http-003): the /trickplay/{jobId}/… byte routes
        // are gated by SignedUrlMiddleware and these URLs are consumed by
        // <img>/raw fetches that cannot attach a Bearer header, so every
        // advertised URL carries its own minted token. The token is bound to the
        // profile the access gate tested ($request->gatedProfileId, published by
        // Application::scheduleGateFor(), falling back to RequestContext) — the
        // same carry-the-decision posture as TranscodeController::sign(): a later
        // token-only byte request has that profile's access window re-applied
        // against the `pid` folded into the signature. Unbound when no profile is
        // named. canonicalResource() does not collapse /trickplay/, so each
        // artefact is minted individually and a sprite token cannot unlock the
        // timeline or the BIF.
        $signer = \Phlix\Auth\SignedUrl::fromEnv();
        $profileId = $request->gatedProfileId ?? \Phlix\Server\Http\RequestContext::getProfileId();
        $sign = static fn (string $url): string => $signer->mint($url, null, null, $profileId);

        // A missing sprite is an empty success (not a 404) so the UI handles
        // "not generated yet" without logging errors.
        $payload = [
            'sprite_url' => null,
            'timeline_url' => null,
        ];

        if ($spritePath !== null && $timelinePath !== null) {
            $payload['sprite_url'] = $sign($this->trickplayController->getSpriteUrl($itemId));
            $payload['timeline_url'] = $sign($this->trickplayController->getTimelineUrl($itemId));
        }

        // Advertise the BIF only against the file system. Publishing a URL the
        // server will answer with a 404 is the defect S261 and the MCP
        // `available_scopes` list both shipped.
        if ($this->trickplayController->hasBif($itemId)) {
            $payload['trickplay_bif_url'] = $sign($this->trickplayController->getBifUrl($itemId));
        }

        return (new Response())->json($payload);
    }

    /**
     * GET /api/v1/media/{id}/chapters/{index}/thumbnail
     *
     * Returns the thumbnail image for a specific chapter of a media item.
     *
     * @param Request $request HTTP request
     * @param array<string, string> $params Route params with 'id' and 'index' keys
     *
     * @return Response 200 with image content; 404 if not found — or if an
     *                  IDENTIFIED request is over the item's effective parental
     *                  cap (M-2, security scan @9e765895). S-http-03: the route
     *                  is AuthMiddleware-gated, so an anonymous request gets a
     *                  401 before this handler runs.
     */
    public function getChapterThumbnail(Request $request, array $params): Response
    {
        $itemId = $params['id'] ?? '';
        $indexStr = $params['index'] ?? '';

        if ($itemId === '' || $indexStr === '') {
            return (new Response())->errorPlain(400, 'Media item ID and chapter index are required');
        }

        $index = (int) $indexStr;
        if ($index < 0) {
            return (new Response())->errorPlain(400, 'Chapter index must be non-negative');
        }

        // First verify the media item exists
        $item = $this->itemRepository->findById($itemId);
        if ($item === null) {
            return (new Response())->errorPlain(404, 'Item not found');
        }

        // M-2: same invariant as getTrickplay() — a chapter thumbnail is a frame
        // of the media. Identified over-cap callers get the show() 404 shape
        // BEFORE any chapter parsing or file I/O. Since S-http-03 the rail is
        // AuthMiddleware-gated route-side (an anonymous request 401s before the
        // handler); the empty-userId arm below remains byte-identical defence-
        // in-depth for relay/direct callers that bypass the route table.
        if ($this->identifiedRequestIsOverCap($request, $item)) {
            return (new Response())->errorPlain(404, 'Item not found');
        }

        // Get chapters from the item's chapters_json
        $chaptersJson = $item['chapters_json'] ?? null;
        $chapters = [];
        if (is_string($chaptersJson)) {
            $decoded = json_decode($chaptersJson, true);
            if (is_array($decoded)) {
                $chapters = $decoded;
            }
        } elseif (is_array($chaptersJson)) {
            $chapters = $chaptersJson;
        }

        // Validate chapter index
        if (!isset($chapters[$index])) {
            return (new Response())->errorPlain(404, 'Chapter not found', [
                'message' => 'That chapter does not exist.',
            ]);
        }

        // Get chapter start time to find the corresponding media_markers entry
        // chapters_json stores start in seconds, but media_markers.start_time_ms is in milliseconds
        /** @var array<string, mixed> $chapter */
        $chapter = $chapters[$index];
        $startSeconds = is_int($chapter['start'] ?? null) ? $chapter['start']
            : (is_numeric($chapter['start'] ?? null) ? (int) ($chapter['start']) : null);

        if ($startSeconds === null) {
            return (new Response())->errorPlain(404, 'Chapter not found', [
                'message' => 'Chapter start time is invalid.',
            ]);
        }
        $startMs = $startSeconds * 1000;

        // Look up the chapter marker via chapterMarkerService to get the thumbnail_path
        $markers = $this->chapterMarkerService->findByMediaItem($itemId);
        $chapterMarker = null;
        foreach ($markers as $marker) {
            if ($marker->type === MarkerType::Chapter && $marker->startTimeMs === $startMs) {
                $chapterMarker = $marker;
                break;
            }
        }

        if ($chapterMarker === null || $chapterMarker->thumbnailPath === null || $chapterMarker->thumbnailPath === '') {
            return (new Response())->errorPlain(404, 'Chapter not found', [
                'message' => 'Chapter thumbnail not found.',
            ]);
        }

        $thumbnailPath = $chapterMarker->thumbnailPath;

        // Check if file exists
        if (!file_exists($thumbnailPath)) {
            return (new Response())->errorPlain(404, 'Chapter not found', [
                'message' => 'Chapter thumbnail not found.',
            ]);
        }

        // ETag + Last-Modified for browser caching (SV-2.5).
        $fileSize = (int) @filesize($thumbnailPath);
        $mtime = (int) @filemtime($thumbnailPath);
        $etag = '"' . md5((string) $mtime . (string) $fileSize) . '"';
        $lastModified = HttpDate::gmt($mtime);

        // Honor conditional GET: If-None-Match (ETag) or If-Modified-Since.
        $ifNoneMatch = $request->getHeader('If-None-Match');
        $ifModifiedSince = $request->getHeader('If-Modified-Since');

        $etagMatch = $ifNoneMatch !== null && $ifNoneMatch === $etag;
        $notModified = $ifNoneMatch === null && $ifModifiedSince !== null
            && $mtime > 0 && $ifModifiedSince !== ''
            && strtotime($ifModifiedSince) >= $mtime;

        if ($etagMatch || $notModified) {
            return (new Response())
                ->status(304)
                ->header('ETag', $etag)
                ->header('Last-Modified', $lastModified)
                ->header('Cache-Control', 'private, max-age=86400');
        }

        // Determine content type
        $extension = strtolower(pathinfo($thumbnailPath, PATHINFO_EXTENSION));
        $contentType = match ($extension) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            default => 'application/octet-stream',
        };

        // withFile() streams the file via the Workerman event loop without
        // buffering the whole file in memory. ETag and Last-Modified are set
        // explicitly to ensure identical values on both the event-loop and
        // CGI fallback paths.
        //
        // The whole file is passed WITHOUT a window (#13b). A non-zero length is a
        // byte window to Workerman, which would then answer this full-file 200 with
        // a 206 and a Content-Range covering the whole file.
        return (new Response())
            ->status(200)
            ->header('Content-Type', $contentType)
            ->header('Accept-Ranges', 'bytes')
            ->header('ETag', $etag)
            ->header('Last-Modified', $lastModified)
            ->header('Cache-Control', 'public, max-age=86400')
            ->withFile($thumbnailPath);
    }

    /**
     * Get download URL or info for a media item.
     *
     * @param Request $request Current request
     * @param array<string, string> $params Path parameters with 'id'
     * @return Response JSON response with download URL/info
     */
    public function getDownload(Request $request, array $params): Response
    {
        $item = $this->itemRepository->findById($params['id']);

        if (!$item) {
            return (new Response())->errorPlain(404, 'Item not found');
        }

        // Parental cap: never mint a signed download/stream URL for an over-cap
        // item (by effective rating) when a capped profile is active — 404 so no
        // URL is disclosed. No-op for the owner / un-capped profile.
        //
        // 🚨 S235: an unidentified caller that reaches THIS handler resolves a
        // deny-all cap rather than a null one, which 404s it here. Since S423
        // the route itself sits behind AuthMiddleware (401 before the handler —
        // asserted by ApplicationPlaybackAuthGateTest), so in production this
        // branch is defence-in-depth for any caller that arrives without a
        // user by another path. Its shape is deliberate and unchanged: an
        // anonymous caller gets no signed URL for ANY item, because the server
        // cannot know which profile is asking and therefore cannot prove the
        // item is under that profile's cap.
        $filter = $this->resolveRatingFilter($request);
        if ($filter !== null && $this->ratingGate !== null && !$this->ratingGate->isAllowed($item, $filter)) {
            return (new Response())->errorPlain(404, 'Item not found');
        }

        $path = $item['path'] ?? null;
        if (!is_string($path) || $path === '' || !file_exists($path)) {
            return (new Response())->errorPlain(404, 'File not found on disk');
        }

        $fileSize = (int) filesize($path);
        $filename = basename($path);

        return (new Response())->json([
            'url' => \Phlix\Auth\SignedUrl::fromEnv()->mint(
                '/media/' . $params['id'] . '/stream',
                null,
                null,
                \Phlix\Server\Http\RequestContext::getProfileId(),
            ),
            'filename' => $filename,
            'size' => $fileSize,
            'content_type' => 'application/octet-stream',
        ]);
    }

    /**
     * Get missing episodes for a series (episodes that don't exist locally).
     *
     * @param Request $request Current request
     * @param array<string, string> $params Path parameters with 'id'
     * @return Response JSON response with list of missing episode numbers/info
     */
    public function getMissingEpisodes(Request $request, array $params): Response
    {
        $item = $this->itemRepository->findById($params['id']);

        if (!$item) {
            return (new Response())->errorPlain(404, 'Item not found');
        }

        $type = $item['type'] ?? '';
        if ($type !== 'series' && $type !== 'show') {
            return (new Response())->errorPlain(400, 'Item is not a series');
        }

        $metadataJson = $item['metadata_json'] ?? null;
        if (!is_array($metadataJson)) {
            return (new Response())->json(['missing_episodes' => []]);
        }

        $expectedEpisodes = $metadataJson['episode_count'] ?? null;
        if (!is_int($expectedEpisodes) || $expectedEpisodes <= 0) {
            return (new Response())->json(['missing_episodes' => []]);
        }

        $children = $this->itemRepository->findByParent($params['id']);
        $existingEpisodeNumbers = [];
        foreach ($children as $child) {
            $episodeNumber = $child['episode_number'] ?? null;
            if (is_int($episodeNumber) || is_numeric($episodeNumber)) {
                $existingEpisodeNumbers[(int) $episodeNumber] = true;
            }
        }

        $missingEpisodes = [];
        for ($i = 1; $i <= $expectedEpisodes; $i++) {
            if (!isset($existingEpisodeNumbers[$i])) {
                $missingEpisodes[] = ['episode_number' => $i];
            }
        }

        return (new Response())->json([
            'total_expected' => $expectedEpisodes,
            'total_existing' => count($existingEpisodeNumbers),
            'missing_episodes' => $missingEpisodes,
        ]);
    }

    /**
     * Initiate shuffle-play for a media item.
     *
     * ⚠ **Music does not go through `findByParent()` (S97).** An `album` / `artist`
     * `media_items` row has no children there — S97 settled that
     * `media_items.parent_id` is never written for music and the `music_*` tables
     * are the one authoritative hierarchy — so `findByParent()` returned `[]`, the
     * container check fired, and shuffling an album 404'd. Music containers are
     * resolved through {@see MusicLibraryService} into TRACK `media_items` ids,
     * which are the ids `/media/{id}/stream` can actually play. Returning the
     * album/artist ids themselves (which is what a `parent_id`-based hierarchy
     * would have produced) would hand the client ids it cannot stream.
     *
     * @param Request $request Current request with JSON body containing 'media_id'
     * @param array<string, string> $params Path parameters
     * @return Response JSON response with shuffled episode list
     */
    public function shufflePlay(Request $request, array $params): Response
    {
        $body = $request->body;
        $mediaId = is_string($body['media_id'] ?? null) ? $body['media_id'] : null;

        if ($mediaId === null) {
            return (new Response())->errorPlain(400, 'Media ID is required');
        }

        $item = $this->itemRepository->findById($mediaId);

        if (!$item) {
            return (new Response())->errorPlain(404, 'Item not found');
        }

        $itemType = is_string($item['type'] ?? null) ? $item['type'] : '';

        if (in_array($itemType, self::MUSIC_CONTAINER_TYPES, true)) {
            return $this->shuffleMusicContainer($request, $mediaId, $itemType);
        }

        $children = $this->itemRepository->findByParent($mediaId);

        if (empty($children)) {
            // A childless item is playable on its own unless it is a pure
            // grouping type, in which case there is genuinely nothing to play.
            if ($itemType !== '' && !in_array($itemType, self::CONTAINER_TYPES, true)) {
                return (new Response())->json([
                    'shuffled_ids' => [$mediaId],
                    'mode' => 'single',
                ]);
            }
            return (new Response())->errorPlain(404, 'No playable items found');
        }

        $ids = array_column($children, 'id');
        shuffle($ids);

        return (new Response())->json([
            'shuffled_ids' => $ids,
            'mode' => 'shuffle',
        ]);
    }

    /**
     * Shuffle-play an `album` / `artist` by resolving it to TRACK ids via `music_*`.
     *
     * The parental cap is applied to the resolved tracks with the SAME gate the
     * `findByParent()` branch uses, so a capped profile cannot reach a track by
     * shuffling its album — the music path must not be a hole in the cap just
     * because it reads a different table.
     *
     * @param string $mediaId The album/artist `media_items` UUID.
     * @param 'album'|'artist'|string $type Its `media_items.type`.
     */
    private function shuffleMusicContainer(Request $request, string $mediaId, string $type): Response
    {
        if ($this->musicLibrary === null) {
            return (new Response())->errorPlain(404, 'No playable items found');
        }

        $trackIds = $type === 'album'
            ? $this->musicLibrary->getTrackMediaItemIdsForAlbum($mediaId)
            : $this->musicLibrary->getTrackMediaItemIdsForArtist($mediaId);

        if ($trackIds === []) {
            return (new Response())->errorPlain(404, 'No playable items found');
        }

        $filter = $this->resolveRatingFilter($request);
        if ($filter !== null && $this->ratingGate !== null) {
            $tracks = $this->ratingGate->filterItems(
                $this->itemRepository->findByIds($trackIds),
                $filter,
                'id'
            );
            $trackIds = [];
            foreach ($tracks as $track) {
                $trackId = $track['id'] ?? null;
                if (is_string($trackId) && $trackId !== '') {
                    $trackIds[] = $trackId;
                }
            }

            if ($trackIds === []) {
                return (new Response())->errorPlain(404, 'No playable items found');
            }
        }

        shuffle($trackIds);

        return (new Response())->json([
            'shuffled_ids' => $trackIds,
            'mode' => 'shuffle',
        ]);
    }

    private const SHAPE_STRING = 'string';
    private const SHAPE_INT = 'int';
    private const SHAPE_STRING_LIST = 'string-list';

    /**
     * Serialized-size cap for a submitted `metadata_json` patch. The column is
     * MySQL `JSON` (migrations/001_initial_schema.sql), whose practical bound is
     * max_allowed_packet; this endpoint-level bound is far tighter and documented
     * so a PATCH can never carry a multi-megabyte blob into the merged row.
     */
    private const METADATA_PATCH_MAX_BYTES = 65536;

    /** Upper sanity bound for the allowlisted integer keys (not a semantic range). */
    private const METADATA_INT_MAX = 1_000_000;

    /** Genre/tag lists are fan-out inputs (join table rows), so both bounds are pinned. */
    private const METADATA_LIST_MAX_ITEMS = 64;
    private const METADATA_LIST_ITEM_MAX_BYTES = 255;

    /**
     * Closed top-level allowlist for the user-supplied `metadata_json` PATCH,
     * mapping each accepted key to its parsed value shape. Every entry is a
     * descriptive field with a proven consumer (reader file:line proof per key in
     * the introducing commit); the full exclusion rationale for rejected families
     * is in {@see parseMetadataPatch()}. New keys land only together with the
     * reader that consumes them.
     *
     * @var array<string, string>
     */
    private const METADATA_PATCH_KEYS = [
        'summary' => self::SHAPE_STRING,
        'overview' => self::SHAPE_STRING,
        'tagline' => self::SHAPE_STRING,
        'episode_title' => self::SHAPE_STRING,
        'artist' => self::SHAPE_STRING,
        'album' => self::SHAPE_STRING,
        'year' => self::SHAPE_INT,
        'runtime' => self::SHAPE_INT,
        'season' => self::SHAPE_INT,
        'episode' => self::SHAPE_INT,
        'genres' => self::SHAPE_STRING_LIST,
        'tags' => self::SHAPE_STRING_LIST,
    ];

    /**
     * Update media item metadata (title, summary, etc.).
     *
     * The `metadata_json` patch is parsed here, at the HTTP boundary, against a
     * closed top-level allowlist ({@see parseMetadataPatch()}) BEFORE it is
     * merged into the stored provider blob — unknown keys, wrong value shapes and
     * oversized payloads are refused with 400. The allowlist guards this endpoint
     * ONLY: internal writers (MediaScanner, LibraryMetadataMatcher,
     * MediaPosterController, TranscodeManager) keep writing the full provider
     * vocabulary through ItemRepository::update(), which admits exactly the
     * table's real writable columns (its UPDATABLE_COLUMNS allowlist) and
     * ignores anything else. The wire's `title` field maps to the `name`
     * column here, at the boundary — media_items has no `title` column.
     *
     * @param Request $request Current request with JSON body
     * @param array<string, string> $params Path parameters with 'id'
     * @return Response JSON response with updated item
     */
    public function updateMetadata(Request $request, array $params): Response
    {
        $item = $this->itemRepository->findById($params['id']);

        if (!$item) {
            return (new Response())->errorPlain(404, 'Item not found');
        }

        $body = $request->body;
        if (!is_array($body)) {
            return (new Response())->errorPlain(400, 'Request body must be a JSON object');
        }

        $updateData = [];

        if (isset($body['title']) && is_string($body['title'])) {
            $updateData['name'] = trim($body['title']);
        }

        if (isset($body['summary']) && is_string($body['summary'])) {
            $metadataJson = $this->metadataMergeBase($item);
            $metadataJson['summary'] = trim($body['summary']);
            $updateData['metadata_json'] = $metadataJson;
        }

        if (isset($body['overview']) && is_string($body['overview'])) {
            $metadataJson = $updateData['metadata_json'] ?? $this->metadataMergeBase($item);
            $metadataJson['overview'] = trim($body['overview']);
            $updateData['metadata_json'] = $metadataJson;
        }

        if (array_key_exists('metadata_json', $body)) {
            $patch = $this->parseMetadataPatch($body['metadata_json'], $errorResponse);
            if ($errorResponse !== null) {
                return $errorResponse;
            }
            /** @var array<string, mixed> $patch */
            $updateData['metadata_json'] = array_merge(
                $updateData['metadata_json'] ?? $this->metadataMergeBase($item),
                $patch
            );
        }

        if (empty($updateData)) {
            return (new Response())->errorPlain(400, 'No valid fields to update');
        }

        $this->itemRepository->update($params['id'], $updateData);

        $updatedItem = $this->itemRepository->findById($params['id']);

        return (new Response())->json(['item' => $updatedItem]);
    }

    /**
     * The blob a PATCH merges onto. ItemRepository::hydrateItem() keeps the raw
     * JSON string in `metadata_json` and the decoded array in `metadata`, so the
     * decoded slot is the real base — reading the string slot (the pre-F-08 bug)
     * made every PATCH replace the stored provider metadata instead of merging
     * into it.
     *
     * @param array<string, mixed> $item Hydrated media row
     * @return array<string, mixed>
     */
    private function metadataMergeBase(array $item): array
    {
        $decoded = $item['metadata'] ?? $item['metadata_json'] ?? [];

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Parse-don't-validate boundary for the user-supplied `metadata_json` patch.
     *
     * Accepts only the closed set of descriptive keys in METADATA_PATCH_KEYS, each
     * parsed into its declared shape. Everything else is refused loudly: unknown
     * top-level keys (400 naming them), non-object payloads, patches over
     * METADATA_PATCH_MAX_BYTES, and value/shape mismatches (nested objects,
     * array-of-array bombs, wrong scalars). Refusing rather than silently dropping
     * is safe because no legitimate HTTP sender of metadata_json exists in the
     * estate today (web-ui, phlix-ui callers, and the native clients never PATCH
     * this field) — a future legit key arrives in the same change that reads it.
     *
     * Excluded families and why: rating/official_rating/content_rating/certification
     * materialize the content_rating column the parental gate reads (a PATCH
     * `{"rating":null}` was a kids-profile bypass); canonical_key is the dedup
     * identity column; source/streams/duration_seconds feed the ABR ladder and
     * probe pipeline; the poster, backdrop, logo, trailer and theme_audio_url keys
     * belong to the artwork subsystem (MediaPosterController is the sanctioned
     * writer, and theme_audio_url ships to clients un-sanitized at emit);
     * external_ids and the tmdb_id/imdb_id/tvdb_id/mal_id keys are matcher
     * identity; cast/crew/actors/directors/networks/studio/
     * production_companies are provider-rich array-of-object blocks; chapters and
     * intro/outro candidates belong to the marker pipelines.
     *
     * @param mixed $submitted Raw body value for metadata_json
     * @param Response|null $errorResponse 400 response when parsing fails
     * @return array<string, mixed>|null Parsed patch, null together with $errorResponse
     */
    private function parseMetadataPatch(mixed $submitted, ?Response &$errorResponse): ?array
    {
        $errorResponse = null;

        if (!is_array($submitted)) {
            $errorResponse = (new Response())->errorPlain(400, 'Metadata JSON (metadata_json) must be a JSON object');
            return null;
        }

        if (strlen((string) json_encode($submitted)) > self::METADATA_PATCH_MAX_BYTES) {
            $errorResponse = (new Response())->errorPlain(400, 'Metadata JSON (metadata_json) exceeds the '
                . self::METADATA_PATCH_MAX_BYTES . '-byte limit');
            return null;
        }

        $unknownKeys = array_keys(array_diff_key($submitted, self::METADATA_PATCH_KEYS));
        if ($unknownKeys !== []) {
            $names = array_map(static fn (int|string $key): string => (string) $key, $unknownKeys);
            $errorResponse = (new Response())->errorPlain(
                400,
                'Metadata JSON (metadata_json) contains unsupported keys: ' . implode(', ', $names)
            );
            return null;
        }

        $parsed = [];
        foreach ($submitted as $key => $value) {
            $shape = self::METADATA_PATCH_KEYS[$key];
            $parsed[$key] = match ($shape) {
                self::SHAPE_INT => $this->parseMetadataInt((string) $key, $value, $errorResponse),
                self::SHAPE_STRING_LIST => $this->parseMetadataStringList((string) $key, $value, $errorResponse),
                default => $this->parseMetadataString((string) $key, $value, $errorResponse),
            };
            if ($errorResponse !== null) {
                return null;
            }
        }

        return $parsed;
    }

    private function parseMetadataString(string $key, mixed $value, ?Response &$errorResponse): string
    {
        if (!is_string($value)) {
            $errorResponse = $this->metadataShapeViolation($key, 'a string');
            return '';
        }

        return trim($value);
    }

    private function parseMetadataInt(string $key, mixed $value, ?Response &$errorResponse): int
    {
        // Strict: JSON numbers decode to int; digit-strings, floats and bools are
        // shape violations, not things to coerce.
        if (!is_int($value) || $value < 0 || $value > self::METADATA_INT_MAX) {
            $errorResponse = $this->metadataShapeViolation($key, 'a non-negative integer');
            return 0;
        }

        return $value;
    }

    /** @return list<string> */
    private function parseMetadataStringList(string $key, mixed $value, ?Response &$errorResponse): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > self::METADATA_LIST_MAX_ITEMS) {
            $errorResponse = $this->metadataShapeViolation(
                $key,
                'a list of at most ' . self::METADATA_LIST_MAX_ITEMS . ' strings'
            );
            return [];
        }

        $list = [];
        foreach ($value as $entry) {
            if (!is_string($entry)) {
                $errorResponse = $this->metadataShapeViolation($key, 'a list of strings');
                return [];
            }
            $entry = trim($entry);
            if ($entry === '' || strlen($entry) > self::METADATA_LIST_ITEM_MAX_BYTES) {
                $errorResponse = $this->metadataShapeViolation(
                    $key,
                    'a list of non-empty strings up to ' . self::METADATA_LIST_ITEM_MAX_BYTES . ' bytes'
                );
                return [];
            }
            $list[] = $entry;
        }

        return $list;
    }

    private function metadataShapeViolation(string $key, string $expectedShape): Response
    {
        return (new Response())->errorPlain(400, "metadata_json.{$key} must be {$expectedShape}");
    }
}
