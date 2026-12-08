<?php

/**
 * Phlix media server component: HTTP controllers.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Server\Http\Controllers;

use Phlix\Auth\SignedUrl;
use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\LiveTv\ChannelManager;
use Phlix\LiveTv\GuideManager;
use Phlix\LiveTv\Recorder;
use Phlix\LiveTv\Recording\SeriesRuleManager;
use Phlix\Media\Library\RatingGate;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\RequestContext;
use Phlix\Server\Http\Response;
use Psr\Container\ContainerInterface;
use Throwable;

/**
 * Member JSON API for Live TV guide browse and recording play (phlix-server-once-001).
 *
 * The whole DVR surface used to live under `/api/v1/admin/livetv` behind
 * {@see \Phlix\Server\Http\Middleware\AdminMiddleware}; an authenticated member
 * could reach nothing but the raw byte legs (`/livetv/recording/{id}/stream`,
 * the timeshift pair). This controller opens the READ and PLAY half of the
 * surface to members behind route-level `AuthMiddleware`:
 *
 *  - `GET /api/v1/livetv/channels`            → visible channels
 *  - `GET /api/v1/livetv/channels/{id}`       → one visible channel
 *  - `GET /api/v1/livetv/guide`               → programs (rating-capped)
 *  - `GET /api/v1/livetv/guide/programs/{id}` → one program (rating-capped)
 *  - `GET /api/v1/livetv/recordings`          → own + system recordings (capped)
 *  - `GET /api/v1/livetv/recordings/{id}`     → one visible recording
 *  - `GET /api/v1/livetv/recordings/{id}/play`→ minted signed playback URL
 *  - `GET /api/v1/livetv/series-rules`        → capture rules the cap allows
 *  - `GET /api/v1/livetv/series-rules/{id}`   → one allowed rule
 *
 * Everything that MUTES the DVR (tuners, channel edits, guide refresh, create/
 * delete recordings, series-rule mutation) stays admin-only — that split IS the
 * fix. Series-rule READ for members landed with the policy half of the program
 * (S-server-once-37b): rules are global capture templates, so visibility is
 * decided by policy,
 * not ownership — each rule is judged by its series' next upcoming episode
 * rating, and a series with nothing upcoming falls to the genuinely-unrated arm
 * the guide rails already use.
 *
 * Rating-gate law (S23 alignment): every rail resolves the SESSION's active-
 * profile cap via {@see RatingGate::resolveFilterForUser()} exactly as
 * {@see MediaItemController::show()} does, and a refusal answers with the
 * BYTE-IDENTICAL not-found envelope so a 4xx cannot confirm existence. The
 * minted playback URL inherits the serve-time re-check that
 * {@see LiveTvStreamController} / the media fast path already run, so the cap
 * is enforced at the byte door as well, not only at mint time.
 *
 * Resident-memory rules: no `exit`/`die`, no blocking `sleep()`, no request
 * data parked in `static`/`global`. Dependencies are resolved from the PSR-11
 * container per request, mirroring {@see Admin\AdminLiveTvController}.
 *
 * @package Phlix\Server\Http\Controllers
 * @since   3.0 (phlix-server-once-001)
 */
final class LiveTvController
{
    /** @var ContainerInterface PSR-11 container for resolving manager instances */
    private ContainerInterface $container;

    /**
     * Creates a new LiveTvController instance.
     *
     * @param ContainerInterface $container PSR-11 container used to resolve
     *        LiveTV manager instances on each request.
     */
    public function __construct(ContainerInterface $container)
    {
        $this->container = $container;
    }

    // -------------------------------------------------------------------------
    // Channels
    // -------------------------------------------------------------------------

    /**
     * List all VISIBLE channels.
     *
     * GET /api/v1/livetv/channels
     *
     * {@see ChannelManager::getAllChannels()} already filters to
     * visibility='visible' (hidden and soft-deleted rows never surface).
     *
     * @param Request               $request Unused.
     * @param array<string, string> $params  Path parameters (unused).
     *
     * @return Response JSON { success: true, channels: Channel[] }
     */
    public function listChannels(Request $request, array $params): Response
    {
        try {
            /** @var ChannelManager $manager */
            $manager = $this->container->get(ChannelManager::class);
            $channels = $manager->getAllChannels();

            return (new Response())->json([
                'success' => true,
                'channels' => $channels,
            ]);
        } catch (Throwable $e) {
            return $this->error(500, 'Failed to list channels', $e->getMessage());
        }
    }

    /**
     * Get one VISIBLE channel by ID.
     *
     * GET /api/v1/livetv/channels/{id}
     *
     * The admin rail returns HIDDEN channels; the member rail must not —
     * hiding is an operator curation act. A hidden or missing channel answers
     * the same 404 envelope (absence oracle: the refusal cannot reveal that a
     * row exists but is hidden).
     *
     * @param Request               $request Unused.
     * @param array<string, string> $params  Must contain 'id'.
     *
     * @return Response JSON { success: true, channel: Channel } or 404.
     */
    public function getChannel(Request $request, array $params): Response
    {
        try {
            $id = $params['id'] ?? '';
            if ($id === '') {
                return $this->error(400, 'Missing channel ID');
            }

            /** @var ChannelManager $manager */
            $manager = $this->container->get(ChannelManager::class);
            $channel = $manager->getChannel($id);

            if (!is_array($channel) || ($channel['visibility'] ?? null) !== ChannelManager::VISIBILITY_VISIBLE) {
                return $this->error(404, 'Channel not found');
            }

            return (new Response())->json([
                'success' => true,
                'channel' => $channel,
            ]);
        } catch (Throwable $e) {
            return $this->error(500, 'Failed to get channel', $e->getMessage());
        }
    }

    // -------------------------------------------------------------------------
    // EPG / Guide
    // -------------------------------------------------------------------------

    /**
     * List guide programs with optional channel_id and time-range filters,
     * filtered through the requester's parental rating cap.
     *
     * GET /api/v1/livetv/guide
     * Query params: channel_id, from (Unix timestamp), to (Unix timestamp)
     *
     * Windowing mirrors the admin rail (channel-scoped reads ride the
     * GuideManager worker-lifetime cache; the cross-channel default is the
     * next-7-days slice of the search rail). The difference is the cap: every
     * row is decided against the session's active-profile filter before it
     * reaches the wire. Program rows carry their rating in the `rating`
     * column; {@see RatingGate::isAllowed()} reads `content_rating`, so rows
     * are alias-mapped for the decision (a genuinely unrated program is judged
     * by `allowUnrated`, matching the S23 unrated posture everywhere else).
     *
     * @param Request               $request Contains query string params.
     * @param array<string, string> $params  Path parameters (unused).
     *
     * @return Response JSON { success: true, programs: Program[] }
     */
    public function listGuide(Request $request, array $params): Response
    {
        try {
            /** @var GuideManager $manager */
            $manager = $this->container->get(GuideManager::class);

            $channelId = is_string($request->query['channel_id'] ?? null)
                ? (string) $request->query['channel_id']
                : null;
            $from = is_string($request->query['from'] ?? null) && is_numeric($request->query['from'])
                ? (int) $request->query['from']
                : time();
            $to = is_string($request->query['to'] ?? null) && is_numeric($request->query['to'])
                ? (int) $request->query['to']
                : time() + 86400 * 7; // default 7 days ahead

            if ($channelId !== null && $channelId !== '') {
                $programs = $manager->getProgramsForChannel($channelId, $from, $to);
            } else {
                // No channel filter: upcoming programs across all channels,
                // re-filtered to the exact requested window (admin parity).
                $programs = $manager->searchPrograms('', 500);
                $programs = array_values(array_filter(
                    $programs,
                    static fn(array $p): bool => ($p['start_time'] ?? 0) >= $from && ($p['start_time'] ?? 0) <= $to
                ));
            }

            $filter = $this->resolveRatingFilter($request);
            if ($filter !== null) {
                $programs = array_values(array_filter(
                    $programs,
                    fn(array $p): bool => $this->programAllowed($p, $filter)
                ));
            }

            return (new Response())->json([
                'success' => true,
                'programs' => $programs,
            ]);
        } catch (Throwable $e) {
            return $this->error(500, 'Failed to list guide', $e->getMessage());
        }
    }

    /**
     * Get a single program by ID, subject to the rating cap.
     *
     * GET /api/v1/livetv/guide/programs/{id}
     *
     * An over-cap program answers the SAME envelope as a missing one: the
     * refusal cannot confirm existence (S23 404-never-403 shape).
     *
     * @param Request               $request Unused.
     * @param array<string, string> $params  Must contain 'id'.
     *
     * @return Response JSON { success: true, program: Program } or 404.
     */
    public function getProgram(Request $request, array $params): Response
    {
        try {
            $id = $params['id'] ?? '';
            if ($id === '') {
                return $this->error(400, 'Missing program ID');
            }

            /** @var GuideManager $manager */
            $manager = $this->container->get(GuideManager::class);
            $program = $manager->getProgram($id);

            if (!is_array($program)) {
                return $this->error(404, 'Program not found');
            }

            $filter = $this->resolveRatingFilter($request);
            if ($filter !== null && !$this->programAllowed($program, $filter)) {
                return $this->error(404, 'Program not found');
            }

            return (new Response())->json([
                'success' => true,
                'program' => $program,
            ]);
        } catch (Throwable $e) {
            return $this->error(500, 'Failed to get program', $e->getMessage());
        }
    }

    // -------------------------------------------------------------------------
    // Recordings
    // -------------------------------------------------------------------------

    /**
     * List recordings visible to the requester, rating-capped.
     *
     * GET /api/v1/livetv/recordings
     * Query params: status (filter by status, one of Recorder::STATUS_*)
     *
     * Visibility law: a recording row belongs to the member who created it
     * (`user_id` === requester); rows with a NULL `user_id` were created by
     * the scheduler/system (series rules are global, they carry no owner) and
     * are household-visible. A recording with ANOTHER member's user_id is
     * private to that member. On top of that, when a cap is active each row
     * is decided through its linked program (program_id → program rating; no
     * linked program is the genuinely-unrated arm judged by `allowUnrated`).
     *
     * @param Request               $request Optional query: status.
     * @param array<string, string> $params  Path parameters (unused).
     *
     * @return Response JSON { success: true, recordings: Recording[] }
     */
    public function listRecordings(Request $request, array $params): Response
    {
        try {
            /** @var Recorder $recorder */
            $recorder = $this->container->get(Recorder::class);

            $status = is_string($request->query['status'] ?? null) && $request->query['status'] !== ''
                ? (string) $request->query['status']
                : null;

            $recordings = $recorder->getAllRecordings($status);

            $userId = $request->userId ?? '';
            $recordings = array_values(array_filter(
                $recordings,
                static fn(array $rec): bool => ($rec['user_id'] ?? null) === null
                    || (is_string($rec['user_id']) && $rec['user_id'] === $userId)
            ));

            $filter = $this->resolveRatingFilter($request);
            if ($filter !== null) {
                $programCache = [];
                $recordings = array_values(array_filter(
                    $recordings,
                    function (array $rec) use ($filter, &$programCache): bool {
                        return $this->recordingAllowed($rec, $filter, $programCache);
                    }
                ));
            }

            return (new Response())->json([
                'success' => true,
                'recordings' => $recordings,
            ]);
        } catch (Throwable $e) {
            return $this->error(500, 'Failed to list recordings', $e->getMessage());
        }
    }

    /**
     * Get one visible recording by ID.
     *
     * GET /api/v1/livetv/recordings/{id}
     *
     * A recording belonging to another member, or a missing one, answers the
     * same 404 envelope. The rating cap is applied as in
     * {@see self::listRecordings()}.
     *
     * @param Request               $request Unused.
     * @param array<string, string> $params  Must contain 'id'.
     *
     * @return Response JSON { success: true, recording: Recording } or 404.
     */
    public function getRecording(Request $request, array $params): Response
    {
        try {
            $id = $params['id'] ?? '';
            if ($id === '') {
                return $this->error(400, 'Missing recording ID');
            }

            /** @var Recorder $recorder */
            $recorder = $this->container->get(Recorder::class);
            $recording = $recorder->getRecording($id);

            if (!is_array($recording) || !$this->recordingVisibleTo($recording, $request->userId ?? '')) {
                return $this->error(404, 'Recording not found');
            }

            $filter = $this->resolveRatingFilter($request);
            $programCache = [];
            if ($filter !== null && !$this->recordingAllowed($recording, $filter, $programCache)) {
                return $this->error(404, 'Recording not found');
            }

            return (new Response())->json([
                'success' => true,
                'recording' => $recording,
            ]);
        } catch (Throwable $e) {
            return $this->error(500, 'Failed to get recording', $e->getMessage());
        }
    }

    /**
     * Mint the signed playback URL for a recording.
     *
     * GET /api/v1/livetv/recordings/{id}/play
     *
     * "Play a guide target through the existing signed HLS path" (finding
     * phlix-server-once-001 acceptance): a completed recording registered in
     * the library (RecordingMediaRegistrar writes `media_item_id`, migration
     * 077) plays through `/media/{id}/stream` — the same PreRouterFastPath the
     * whole estate plays through, including its serve-time rating re-check and
     * the signed-URL profile binding ({@see SignedUrl::mint()} carries the
     * session's profile claim exactly as {@see MediaItemController::show()}
     * does). A completed-but-unregistered recording (row on disk, no library
     * link yet) falls back to the legacy signed DVR byte route
     * `/livetv/recording/{id}/stream`.
     *
     * Refusals: non-visible/over-cap answers the byte-identical 404 not-found
     * envelope; a visible recording that is not completable (scheduled,
     * recording, failed with no bytes) answers 409 — it is not the caller's
     * secret to hide (visibility already passed), and 409 names the honest
     * state so a client can retry later instead of caching a false absence.
     *
     * @param Request               $request Unused beyond auth identity.
     * @param array<string, string> $params  Must contain 'id'.
     *
     * @return Response JSON { success: true, stream_url: string, media_item_id: string|null } or 404/409.
     */
    public function playRecording(Request $request, array $params): Response
    {
        try {
            $id = $params['id'] ?? '';
            if ($id === '') {
                return $this->error(400, 'Missing recording ID');
            }

            /** @var Recorder $recorder */
            $recorder = $this->container->get(Recorder::class);
            $recording = $recorder->getRecording($id);

            if (!is_array($recording) || !$this->recordingVisibleTo($recording, $request->userId ?? '')) {
                return $this->error(404, 'Recording not found');
            }

            $filter = $this->resolveRatingFilter($request);
            $programCache = [];
            if ($filter !== null && !$this->recordingAllowed($recording, $filter, $programCache)) {
                return $this->error(404, 'Recording not found');
            }

            $status = $recording['status'] ?? '';
            $mediaItemId = $recording['media_item_id'] ?? null;
            $storagePath = $recording['storage_path'] ?? null;

            if ($status !== Recorder::STATUS_COMPLETED) {
                return $this->error(409, 'Recording is not ready yet');
            }

            $signer = SignedUrl::fromEnv();
            $profileId = RequestContext::getProfileId();

            if (is_string($mediaItemId) && $mediaItemId !== '') {
                $streamUrl = $signer->mint('/media/' . $mediaItemId . '/stream', null, null, $profileId);
            } elseif (is_string($storagePath) && $storagePath !== '') {
                $streamUrl = $signer->mint('/livetv/recording/' . $id . '/stream', null, null, $profileId);
            } else {
                return $this->error(409, 'Recording is not ready yet');
            }

            return (new Response())->json([
                'success' => true,
                'stream_url' => $streamUrl,
                'media_item_id' => is_string($mediaItemId) ? $mediaItemId : null,
            ]);
        } catch (Throwable $e) {
            return $this->error(500, 'Failed to start recording playback', $e->getMessage());
        }
    }

    // -------------------------------------------------------------------------
    // Series rules (member read — the policy half of the once-001 deferred arm)
    // -------------------------------------------------------------------------

    /**
     * List the series rules the requester's cap allows.
     *
     * GET /api/v1/livetv/series-rules
     *
     * Rules are global capture templates — nothing to OWN — so visibility is
     * decided by policy, not ownership: each rule is judged by its series' next
     * upcoming episode rating (the rating {@see \Phlix\LiveTv\Recording\SeriesRuleManager::matchAndSchedule()}
     * records on the row it creates); a series with nothing upcoming falls to
     * the genuinely-unrated arm the guide rails already use. Mutating the rule
     * set stays admin-only.
     *
     * @param Request               $request Unused beyond the rating cap.
     * @param array<string, string> $params  Unused.
     *
     * @return Response JSON { success: true, rules: list<array> }.
     */
    public function listSeriesRules(Request $request, array $params): Response
    {
        try {
            /** @var SeriesRuleManager $manager */
            $manager = $this->container->get(SeriesRuleManager::class);
            $rules = $manager->getRules();

            $filter = $this->resolveRatingFilter($request);
            if ($filter !== null) {
                $rules = array_values(array_filter(
                    $rules,
                    fn (array $rule): bool => $this->ruleAllowed($rule, $filter)
                ));
            }

            return (new Response())->json([
                'success' => true,
                'rules' => $rules,
            ]);
        } catch (Throwable $e) {
            return $this->error(500, 'Failed to list series rules', $e->getMessage());
        }
    }

    /**
     * Get one allowed series rule by ID.
     *
     * GET /api/v1/livetv/series-rules/{id}
     *
     * A missing rule and a rule the cap hides answer the BYTE-IDENTICAL 404
     * envelope, mirroring {@see self::getRecording()} — a 4xx never confirms
     * existence. The admin getRule surface also answers inactive rows; member
     * parity keeps that posture (the cap filters content, not lifecycle).
     *
     * @param Request               $request Unused beyond the rating cap.
     * @param array<string, string> $params  Must contain 'id'.
     *
     * @return Response JSON { success: true, rule: array } or 404.
     */
    public function getSeriesRule(Request $request, array $params): Response
    {
        try {
            $id = $params['id'] ?? '';
            if ($id === '') {
                return $this->error(400, 'Missing rule ID');
            }

            /** @var SeriesRuleManager $manager */
            $manager = $this->container->get(SeriesRuleManager::class);
            $rule = $manager->getRule($id);

            if (!is_array($rule)) {
                return $this->error(404, 'Series rule not found');
            }

            $filter = $this->resolveRatingFilter($request);
            if ($filter !== null && !$this->ruleAllowed($rule, $filter)) {
                return $this->error(404, 'Series rule not found');
            }

            return (new Response())->json([
                'success' => true,
                'rule' => $rule,
            ]);
        } catch (Throwable $e) {
            return $this->error(500, 'Failed to get series rule', $e->getMessage());
        }
    }

    // -------------------------------------------------------------------------
    // Internals
    // -------------------------------------------------------------------------

    /**
     * Resolve the requester's parental rating cap (session surface: the
     * {@see MediaItemController::show()} idiom — resolveFilterForUser, NOT
     * the signed-request variant; these JSON routes run behind
     * AuthMiddleware, so userId is already verified).
     *
     * A container without a resolvable gate behaves as the unbuilt-gate
     * posture everywhere in this estate: no cap (unwired ≠ unsafe-by-silence;
     * the gate's own absence is logged by whoever should have built it).
     *
     * @return array{allowedRatings: list<string>, allowUnrated: bool}|null
     */
    private function resolveRatingFilter(Request $request): ?array
    {
        try {
            /** @var RatingGate $gate */
            $gate = $this->container->get(RatingGate::class);

            return $gate->resolveFilterForUser($request->userId ?? '');
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Cap decision for a program row. Program rows carry their rating in the
     * `rating` column; the gate reads `content_rating`, so the row is
     * alias-mapped. `parent_id` is never present, so a rating-less row falls
     * to the unrated arm (`allowUnrated`) — the gate's documented shape.
     *
     * @param array<string, mixed>                                              $row
     * @param array{allowedRatings: list<string>, allowUnrated: bool}          $filter
     */
    private function programAllowed(array $row, array $filter): bool
    {
        try {
            /** @var RatingGate $gate */
            $gate = $this->container->get(RatingGate::class);

            $rating = $row['rating'] ?? null;

            return $gate->isAllowed(['content_rating' => is_string($rating) ? $rating : ''], $filter);
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * Cap decision for a series-rule row (see {@see self::listSeriesRules()}).
     *
     * The rule's content rating is the rating of its series' next upcoming
     * episode; an empty/missing series_id, or a series with nothing upcoming,
     * is the genuinely-unrated arm decided by `allowUnrated`.
     *
     * @param array<string, mixed>                                              $rule
     * @param array{allowedRatings: list<string>, allowUnrated: bool}          $filter
     */
    private function ruleAllowed(array $rule, array $filter): bool
    {
        $seriesId = $rule['series_id'] ?? null;
        if (is_string($seriesId) && $seriesId !== '') {
            try {
                /** @var GuideManager $guide */
                $guide = $this->container->get(GuideManager::class);
                $upcoming = $guide->getUpcomingBySeries($seriesId, 1);
                if ($upcoming !== []) {
                    return $this->programAllowed($upcoming[0], $filter);
                }
            } catch (Throwable) {
                return true;
            }
        }

        return $this->programAllowed([], $filter);
    }

    /**
     * Whether the recording row is visible to the requester: own
     * (`user_id` === requester) or system (`user_id` NULL — scheduler /
     * global series rules). Another member's recording is invisible.
     *
     * @param array<string, mixed> $recording
     */
    private function recordingVisibleTo(array $recording, string $userId): bool
    {
        $owner = $recording['user_id'] ?? null;

        return $owner === null || (is_string($owner) && $owner === $userId);
    }

    /**
     * Cap decision for a recording row.
     *
     * Decision order mirrors the playback surface that will actually serve it:
     * a library-linked recording is judged by the LINKED ITEM's effective
     * rating (that is what the media fast path re-checks at serve time);
     * otherwise, when the capture has bytes the legacy DVR route can serve
     * (storage_path), the recording carries no library counterpart to key on
     * and the linked PROGRAM's rating decides (the same unrated-at-birth
     * posture LiveTvStreamController documents for unlinked rows); with no
     * program link either, the row is the genuinely-unrated arm decided by
     * `allowUnrated`.
     *
     * @param array<string, mixed>                                              $recording
     * @param array{allowedRatings: list<string>, allowUnrated: bool}          $filter
     * @param array<string, array<string, mixed>|null>                          $programCache
     */
    private function recordingAllowed(array $recording, array $filter, array &$programCache): bool
    {
        $mediaItemId = $recording['media_item_id'] ?? null;
        if (is_string($mediaItemId) && $mediaItemId !== '') {
            try {
                /** @var RatingGate $gate */
                $gate = $this->container->get(RatingGate::class);

                return $gate->isAllowed($mediaItemId, $filter);
            } catch (Throwable) {
                return true;
            }
        }

        $programId = $recording['program_id'] ?? null;
        if (is_string($programId) && $programId !== '') {
            try {
                /** @var GuideManager $guide */
                $guide = $this->container->get(GuideManager::class);

                if (!array_key_exists($programId, $programCache)) {
                    $programCache[$programId] = $guide->getProgram($programId);
                }
                $program = $programCache[$programId];
            } catch (Throwable) {
                return true;
            }

            return $this->programAllowed(is_array($program) ? $program : [], $filter);
        }

        return $this->programAllowed([], $filter);
    }

    /**
     * Build a JSON error response (mirrors the admin LiveTV rail's shape).
     *
     * At 500+ the detail never rides the wire; it is recorded server-side in
     * the HTTP channel instead. 4xx detail stays (it is authored by this
     * controller's validation arms).
     *
     * @param int    $statusCode HTTP status code (400, 404, 409, 500, etc.).
     * @param string $message    Human-readable error summary.
     * @param string $detail     Optional technical detail (exception message).
     *
     * @return Response JSON error payload.
     */
    private function error(int $statusCode, string $message, string $detail = ''): Response
    {
        if ($detail !== '' && $statusCode >= 500) {
            LoggerFactory::get(LogChannels::HTTP)->error(
                'LiveTV member action failed: ' . $message,
                ['detail' => $detail]
            );
            $detail = '';
        }

        $extra = [
            'success' => false,
            'message' => $message,
        ];

        if ($detail !== '') {
            $extra['detail'] = $detail;
        }

        return (new Response())->errorPlain($statusCode, $message, $extra);
    }
}
