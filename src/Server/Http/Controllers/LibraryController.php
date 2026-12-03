<?php

/**
 * Phlix media server component: Controllers.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Server\Http\Controllers;

use Phlix\Server\Http\Middleware\AdminMiddleware;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\Response;
use Phlix\Media\Library\ItemRepository;
use Phlix\Media\Library\LibraryManager;
use Phlix\Media\Library\ScanJobRepository;
use Phlix\Media\Metadata\ImageType;

class LibraryController
{
    private LibraryManager $libraryManager;

    private ScanJobRepository $scanJobs;

    /**
     * Counts items per library so the listing can be enriched with
     * `item_count`. Optional/nullable for back-compat with callers (and unit
     * tests) constructed before this dependency existed; when null the
     * `index()` listing omits `item_count` rather than faking a value.
     */
    private ?ItemRepository $itemRepository;

    /**
     * Admin gate for the fourteen admin-only handlers on this controller.
     *
     * ## S282 — REQUIRED, non-nullable, and constructor-injected on purpose
     *
     * This used to be `private ?AdminMiddleware $adminMiddleware = null;` filled
     * by an optional `setAdminMiddleware()` setter, and {@see self::requireAdmin()}
     * wrapped its check in `if ($this->adminMiddleware !== null)`. That combination
     * **failed OPEN**: any construction path that forgot the setter silently
     * downgraded every destructive library action to auth-only, so any logged-in
     * user could have reached `delete-all`. The live wiring did call the setter, so
     * the hole was latent rather than exploited — but "latent" is a property of
     * today's wiring, not of the class.
     *
     * Making the dependency a REQUIRED constructor parameter removes the null
     * state entirely: `requireAdmin()` has no null branch left to take, and a
     * construction that omits the middleware is an `ArgumentCountError` at the
     * `new`, not a security downgrade at request time. It also removes the PHP-DI
     * hazard where `autowire()` SKIPS optional parameters and leaves a dependency
     * silently null.
     *
     * Do NOT re-introduce a nullable type, a default value, or a setter.
     * `tests/Unit/Server/Http/Controllers/LibraryControllerAdminGateIsStructuralTest.php`
     * fails on any of the three.
     */
    private AdminMiddleware $adminMiddleware;

    public function __construct(
        LibraryManager $libraryManager,
        ScanJobRepository $scanJobs,
        AdminMiddleware $adminMiddleware,
        ?ItemRepository $itemRepository = null
    ) {
        $this->libraryManager = $libraryManager;
        $this->scanJobs = $scanJobs;
        $this->adminMiddleware = $adminMiddleware;
        $this->itemRepository = $itemRepository;
    }

    /**
     * Coerce a loosely-typed request value to a strict boolean.
     *
     * Accepts real bools, ints (1/0), and the strings "1"/"true"/"yes"/"on"
     * (case-insensitive) as true; everything else is false.
     */
    private function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value === 1;
        }
        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
        }
        return false;
    }

    /**
     * Validate and apply a per-library `metadata_priority` override onto the
     * options blob being persisted.
     *
     * A null value or an explicit empty map CLEARS the override — the
     * `metadata_priority` key is removed from `$options` so the library falls
     * back to the global `metadata.provider_priority` default. A well-formed map
     * (media-type string => ordered list of non-empty source-name strings) is
     * sanitised (types/sources trimmed, empty lists dropped) and stored under
     * `metadata_priority`; if every type sanitised away, the key is removed
     * (equivalent to clearing). Source names are NOT restricted — the source
     * list is dynamic (plugins register their own), so only the SHAPE is checked.
     *
     * Returns a `400` {@see Response} when the value is present but malformed
     * (not a map, or a value that is not a list of source-name strings); returns
     * null when applied successfully (including the clear case).
     *
     * @param array<string, mixed> $options Options blob to mutate in place.
     * @param mixed                $raw     Raw `metadata_priority` value from the body.
     */
    private function applyMetadataPriority(array &$options, mixed $raw): ?Response
    {
        // Null / explicit empty map → clear the override (fall back to global).
        if ($raw === null || $raw === []) {
            unset($options['metadata_priority']);
            return null;
        }

        if (!is_array($raw)) {
            return $this->metadataPriorityError();
        }

        $clean = [];
        foreach ($raw as $type => $order) {
            if (!is_string($type) || trim($type) === '') {
                return $this->metadataPriorityError();
            }
            if (!is_array($order)) {
                return $this->metadataPriorityError();
            }
            $list = [];
            foreach ($order as $source) {
                if (!is_string($source)) {
                    return $this->metadataPriorityError();
                }
                $trimmed = trim($source);
                if ($trimmed === '') {
                    return $this->metadataPriorityError();
                }
                $list[] = $trimmed;
            }
            // A type whose list sanitised to empty is dropped (falls back to
            // the global list for that type) rather than stored as empty.
            if ($list !== []) {
                $clean[trim($type)] = $list;
            }
        }

        if ($clean === []) {
            // Everything sanitised away → clear the override entirely.
            unset($options['metadata_priority']);
            return null;
        }

        $options['metadata_priority'] = $clean;
        return null;
    }

    /**
     * The canonical 400 response for a malformed `metadata_priority` value.
     */
    private function metadataPriorityError(): Response
    {
        return (new Response())->status(400)->json([
            'error' => 'Metadata priority (metadata_priority) must be a map of media type '
                . 'to an ordered list of source names',
        ]);
    }

    /**
     * Validate and apply a per-library `image_types` selection (M5) onto the
     * options blob being persisted.
     *
     * Accepts EITHER a `{type: bool}` map or a `list<string>` of enabled type
     * names; unknown types are dropped by {@see ImageType::normalize()}. The
     * result is stored under `options.image_types` as the canonical
     * `{type: bool}` storage map (every known type present with an explicit
     * on/off state — see {@see ImageType} docs). A `null` value CLEARS the
     * selection (the key is removed → the library falls back to
     * {@see ImageType::defaults()}); an empty list/map is a VALID selection that
     * disables every type (stored, not cleared).
     *
     * Returns a `400` {@see Response} when the value is present but malformed
     * (not an array); returns null when applied successfully (including clear).
     *
     * @param array<string, mixed> $options Options blob to mutate in place.
     * @param mixed                $raw     Raw `image_types` value from the body.
     */
    private function applyImageTypes(array &$options, mixed $raw): ?Response
    {
        // Null → clear the override (fall back to the default image-type set).
        if ($raw === null) {
            unset($options['image_types']);
            return null;
        }

        if (!is_array($raw)) {
            return (new Response())->status(400)->json([
                'error' => 'Image types (image_types) must be a map of type to boolean, '
                    . 'or a list of enabled type names',
            ]);
        }

        // Store the canonical {type: bool} map (every known type present).
        $options['image_types'] = ImageType::toStorageMap($raw);
        return null;
    }

    /**
     * Validate and apply the per-library `autoCollections` toggle (S33) onto the
     * options blob being persisted.
     *
     * Accepts EITHER a bare boolean-ish flag (`true`/`false`, `1`/`0`,
     * `"true"`/`"on"`/…) OR a `{enabled: <flag>}` map, and always stores the
     * canonical `{"enabled": bool}` shape under `options.autoCollections`. A
     * `null` value CLEARS the key (the library falls back to the default —
     * generation ON; see
     * {@see \Phlix\Media\Library\Dto\LibraryRow::autoCollectionsEnabled()}).
     *
     * Returns a `400` {@see Response} when the value is present but malformed (a
     * `{...}` map without an `enabled` key, a `{...}` map whose `enabled` value
     * is not a bool-ish scalar, or a non-scalar/non-map top-level value); returns
     * null when applied successfully (including the clear case).
     *
     * @param array<string, mixed> $options Options blob to mutate in place.
     * @param mixed                $raw     Raw `autoCollections` value from the body.
     */
    private function applyAutoCollections(array &$options, mixed $raw): ?Response
    {
        // Null → clear the override (fall back to the default: generation ON).
        if ($raw === null) {
            unset($options['autoCollections']);
            return null;
        }

        if (is_array($raw)) {
            if (!array_key_exists('enabled', $raw)) {
                return $this->autoCollectionsError();
            }
            // The nested `enabled` value must itself be a bool-ish SCALAR —
            // mirroring the bare-flag branch below. A non-scalar (map/list) or a
            // nonsensical non-bool scalar (e.g. a float) is malformed → 400,
            // rather than being silently coerced to false by toBool().
            $flag = $raw['enabled'];
            if (!is_bool($flag) && !is_int($flag) && !is_string($flag)) {
                return $this->autoCollectionsError();
            }
            $enabled = $this->toBool($flag);
        } elseif (is_bool($raw) || is_int($raw) || is_string($raw)) {
            $enabled = $this->toBool($raw);
        } else {
            return $this->autoCollectionsError();
        }

        $options['autoCollections'] = ['enabled' => $enabled];
        return null;
    }

    /**
     * The canonical 400 response for a malformed `autoCollections` value.
     */
    private function autoCollectionsError(): Response
    {
        return (new Response())->status(400)->json([
            'error' => 'Set autoCollections to true/false, or {"enabled": true/false}',
        ]);
    }

    /**
     * M-SERVER-41 (review server__webux major 2) + r2 (review server__dba):
     * THE shared filesystem gate for a request body's `paths` field. Both
     * HTTP entry points into the `libraries.paths` column call it —
     * {@see create()} before `createLibrary()`, and {@see update()} before
     * forwarding to `updateLibrary()` — two validated entry points, one
     * helper; grep-verified there is no other production caller of either
     * manager method.
     *
     * Before the cure, a bogus path was persisted verbatim: the row saved, a
     * scan was enqueued blind, and the request answered 200/201 claiming
     * success — the failure surfaced only later as a `Scan path does not
     * exist` log warning plus a green-badge, zero-item completed scan. Each
     * entry must now be a non-empty string that exists, is a directory, and
     * is readable; the WHOLE request is rejected listing every offending
     * entry (machine `invalid_paths` mirrors the `valid_types` echo idiom).
     * `invalid_request` is the already-registered @phlix/contracts wire code
     * already REST-emitted by QuickConnectController — no new code, no
     * registry move. The pre-fix loop silently DROPPED non-string entries,
     * so `{"paths":[123]}` created a zero-path library; non-strings are now
     * reported, not discarded. The `not_readable` arm is defense-in-depth
     * for non-root deployments: under root every directory reads, so it
     * cannot be pinned venue-independently. The r2 update-leg arms join the
     * same payload-reason vocabulary (reasons are data, not wire codes):
     * `not_a_list` (the value is not an array at all) and `empty_list`
     * (`[]` — the same zero-path library the create cure refuses).
     *
     * @param mixed $rawPaths the raw `paths` value from the request body
     * @return array{valid: list<string>, rejection: Response|null} `rejection`
     *         is the canonical whole-request 400 when any check fails; on a
     *         clean list `valid` carries every entry verbatim.
     */
    private function validateLibraryPaths(mixed $rawPaths): array
    {
        if (!is_array($rawPaths)) {
            return [
                'valid' => [],
                'rejection' => $this->invalidLibraryPathsResponse([
                    ['path' => null, 'reason' => 'not_a_list'],
                ]),
            ];
        }

        if ($rawPaths === []) {
            return [
                'valid' => [],
                'rejection' => $this->invalidLibraryPathsResponse([
                    ['path' => null, 'reason' => 'empty_list'],
                ]),
            ];
        }

        /** @var list<string> $valid */
        $valid = [];
        /** @var list<array{path: string|null, reason: string}> $invalid */
        $invalid = [];
        foreach ($rawPaths as $path) {
            if (!is_string($path)) {
                $invalid[] = ['path' => null, 'reason' => 'not_a_string'];
            } elseif ($path === '') {
                $invalid[] = ['path' => '', 'reason' => 'empty'];
            } elseif (!file_exists($path)) {
                $invalid[] = ['path' => $path, 'reason' => 'does_not_exist'];
            } elseif (!is_dir($path)) {
                $invalid[] = ['path' => $path, 'reason' => 'not_a_directory'];
            } elseif (!is_readable($path)) {
                $invalid[] = ['path' => $path, 'reason' => 'not_readable'];
            } else {
                $valid[] = $path;
            }
        }

        if ($invalid !== []) {
            return [
                'valid' => [],
                'rejection' => $this->invalidLibraryPathsResponse($invalid),
            ];
        }

        return ['valid' => $valid, 'rejection' => null];
    }

    /**
     * The canonical whole-request 400 for offending `paths` entries
     * ({@see self::validateLibraryPaths()}): the repo's `Response::error`
     * envelope `{error, code, invalid_paths}` plus a human sentence naming
     * every offender. Built in exactly one place so both entry points emit
     * byte-identical rejections.
     *
     * @param list<array{path: string|null, reason: string}> $invalidPaths
     */
    private function invalidLibraryPathsResponse(array $invalidPaths): Response
    {
        $described = array_map(
            static fn (array $entry): string => is_string($entry['path']) && $entry['path'] !== ''
                ? $entry['path'] . ' (' . $entry['reason'] . ')'
                : $entry['reason'],
            $invalidPaths
        );

        $pathsMessage = 'Invalid library paths: ' . implode('; ', $described)
            . '. Paths must exist and be readable directories.';

        return (new Response())->error(
            400,
            'invalid_request',
            $pathsMessage,
            ['invalid_paths' => $invalidPaths]
        );
    }

    /**
     * Require authentication for the request.
     */
    private function requireAuth(Request $request): ?Response
    {
        $userId = $request->userId;
        if ($userId === null || $userId === '') {
            return (new Response())->status(401)->json([
                'error' => ControllerCopy::UNAUTHENTICATED_LABEL,
                'code' => 'auth.required',
            ]);
        }
        return null;
    }

    /**
     * Require admin access for the request.
     *
     * S282: there is deliberately NO `if ($this->adminMiddleware !== null)` guard
     * here. The middleware is a required constructor dependency
     * ({@see self::$adminMiddleware}), so the check is unconditional and the method
     * can only return `null` — "proceed" — after an admin decision was actually
     * taken. Re-adding a null guard would restore the S282 fail-open.
     */
    private function requireAdmin(Request $request): ?Response
    {
        // First require auth
        $authResponse = $this->requireAuth($request);
        if ($authResponse !== null) {
            return $authResponse;
        }

        // Then check admin status — unconditional; see the docblock above.
        $status = $this->adminMiddleware->checkAccess($request);
        if ($status !== null) {
            return (new Response())->status($status)->json([
                'error' => $status === 401 ? ControllerCopy::UNAUTHENTICATED_LABEL : 'Forbidden',
                'code' => $status === 401 ? 'auth.required' : 'auth.not_admin',
            ]);
        }

        return null;
    }

    /**
     * List all libraries, each enriched with a per-library `item_count`.
     *
     * Mirrors {@see \Phlix\Server\WebPortal\WebPortalRouter::getLibraries()} so
     * both dispatch surfaces return the SAME shape: the daemon's Application
     * router registers `GET /api/v1/libraries` here, while the portal surface's
     * WebPortalRouter registers the same path for its fall-through chain.
     * `item_count` is the number of media items in the
     * library, counted via the item repository when it is wired; when no
     * {@see ItemRepository} was injected (legacy construction) the field is
     * omitted rather than faked.
     *
     * @param array<string, string> $params Route params (unused).
     *
     * @return Response `200` `{ libraries: [ { id, name, type, item_count, ... } ] }`
     *                  · `401` auth-required.
     */
    public function index(Request $request, array $params): Response
    {
        $authResponse = $this->requireAuth($request);
        if ($authResponse !== null) {
            return $authResponse;
        }

        $libraries = $this->libraryManager->getAllLibraries();

        // Enrich each library with item_count, mirroring
        // WebPortalRouter::getLibraries() exactly (same is_string guards) so the
        // daemon and CGI dispatch paths return an identical shape. The counts
        // arrive from ONE batched GROUP BY (http-023); a library whose id is
        // missing/non-string still renders item_count 0 through the map
        // default, exactly as the old per-row countByType('') query returned.
        if ($this->itemRepository !== null) {
            $countIds = [];
            foreach ($libraries as $lib) {
                $libId = is_string($lib['id'] ?? null) ? $lib['id'] : '';
                if ($libId !== '') {
                    $countIds[] = $libId;
                }
            }
            $counts = $this->itemRepository->countByLibraryAndType($countIds);
            foreach ($libraries as &$lib) {
                $libId = is_string($lib['id'] ?? null) ? $lib['id'] : '';
                $libType = is_string($lib['type'] ?? null) ? $lib['type'] : '';
                $lib['item_count'] = $counts[$libId][$libType] ?? 0;
            }
            unset($lib);
        }

        // L-4 (security scan): `paths` are the library's absolute filesystem
        // roots — server topology, not browse data. Mirror the media surface,
        // which has always admin-gated its raw-file `files` block
        // (WebPortalRouter::getMediaItem → MediaItemShaper::shapeDetail(...,
        // $isAdmin)). Estate consumer sweep: `paths` is read ONLY by admin
        // surfaces (phlix-ui admin LibrariesPage + api/admin/libraries.ts,
        // console Admin{Libraries,Duplicates}Screen, mobile admin screen,
        // LibraryScanPage — an admin-scoped page whose v-if degrades cleanly);
        // nothing a normal member sees needs them, so the key stops shipping
        // instead of being replaced by a presence flag nobody asked for.
        // Redaction runs on the local array copy (PHP value semantics), so the
        // LibraryManager's process-static cache keeps `paths` for the next
        // admin request. Soft gate (isAdmin), NOT checkAccess: browsing must
        // not audit as permission-denied for every non-admin (see helper).
        if (!$this->adminMiddleware->isAdmin($request)) {
            foreach ($libraries as &$lib) {
                unset($lib['paths']);
            }
            unset($lib);
        }

        return (new Response())->json(['libraries' => $libraries]);
    }

    /**
     * @param array<string, string> $params
     */
    public function show(Request $request, array $params): Response
    {
        $authResponse = $this->requireAuth($request);
        if ($authResponse !== null) {
            return $authResponse;
        }

        $library = $this->libraryManager->getLibrary($params['id']);
        if (!$library) {
            return (new Response())->status(404)->json(['error' => 'Library not found']);
        }
        // L-4: same absolute-fs-path redaction as index() — see there.
        if (!$this->adminMiddleware->isAdmin($request)) {
            unset($library['paths']);
        }
        return (new Response())->json(['library' => $library]);
    }

    /**
     * @param array<string, string> $params
     */
    public function create(Request $request, array $params): Response
    {
        $authResponse = $this->requireAdmin($request);
        if ($authResponse !== null) {
            return $authResponse;
        }

        $data = $request->body;

        $name = $data['name'] ?? null;
        // minors M-SERVER-86 (W-min107): names are TRIMMED before the gate and
        // persistence — the CollectionController blank-name law ('   ' is not a
        // name, it is a ghost row rendering blank in every picker) applied
        // uniformly with the username guard in AuthManager::register. The
        // non-string arm collapses to null so the existing conjunction below
        // still owns the single canonical 400 sentence (no new wire copy).
        $name = is_string($name) ? trim($name) : null;
        $type = $data['type'] ?? null;
        $paths = $data['paths'] ?? null;

        $isValidRequest = is_string($name) && $name !== ''
            && is_string($type) && $type !== ''
            && is_array($paths) && $paths !== [];
        if (!$isValidRequest) {
            return (new Response())->status(400)->json([
                'error' => 'Name, type and paths are required',
            ]);
        }

        $validTypes = ['movie', 'series', 'music', 'audiobook', 'photo', 'book', 'video'];
        if (!in_array($type, $validTypes, true)) {
            return (new Response())->status(400)->json([
                'error' => 'Invalid library type',
                'valid_types' => $validTypes,
            ]);
        }

        // M-SERVER-41 (review server__webux major 2): paths are stat-checked
        // SYNCHRONOUSLY here, before anything reaches the DB or the job
        // queue. The rationale, the per-entry checks, and the canonical
        // reject envelope live in the shared gate
        // {@see self::validateLibraryPaths()} — which {@see update()} also
        // calls: create() and update() are the TWO validated entry points
        // into the `libraries.paths` column, one helper behind both (r1's
        // "this choke / update() never writes paths" claim was false —
        // corrected by r2, review server__dba major 1).
        $pathsGate = $this->validateLibraryPaths($paths);
        if ($pathsGate['rejection'] !== null) {
            return $pathsGate['rejection'];
        }
        $stringPaths = $pathsGate['valid'];

        $optionsRaw = $data['options'] ?? [];
        $options = [];
        if (is_array($optionsRaw)) {
            foreach ($optionsRaw as $optKey => $optVal) {
                if (is_string($optKey)) {
                    $options[$optKey] = $optVal;
                }
            }
        }

        // `series_per_directory` (boolean, series libraries only): when true the
        // scanner/matcher treat each top-level subdirectory as one series and use
        // the directory name as the authoritative title/year. Accept it at the
        // top level of the body as well as inside `options`, coerce to a real
        // bool, and persist it into the options blob. Ignored for non-series.
        if (array_key_exists('series_per_directory', $data)) {
            $options['series_per_directory'] = $this->toBool($data['series_per_directory']);
        } elseif (array_key_exists('series_per_directory', $options)) {
            $options['series_per_directory'] = $this->toBool($options['series_per_directory']);
        }
        if ($type !== 'series') {
            unset($options['series_per_directory']);
        }

        // `metadata_priority` (per-library provider-priority override): a map of
        // media-type => ordered source-name list, layered OVER the global
        // `metadata.provider_priority` default at match time. Accept it at the
        // body top level OR nested inside `options`, validate the SHAPE (source
        // names are dynamic incl. plugins, so we do NOT restrict which names are
        // allowed), and persist it into the options blob. An explicit null or
        // empty map CLEARS the override (the key is removed → falls back to the
        // global default). The top-level value (when present) wins over a nested
        // one, mirroring series_per_directory.
        if (array_key_exists('metadata_priority', $data)) {
            $priorityError = $this->applyMetadataPriority($options, $data['metadata_priority']);
            if ($priorityError !== null) {
                return $priorityError;
            }
        } elseif (array_key_exists('metadata_priority', $options)) {
            $priorityError = $this->applyMetadataPriority($options, $options['metadata_priority']);
            if ($priorityError !== null) {
                return $priorityError;
            }
        }

        // `image_types` (M5, per-library artwork selection): accept it at the body
        // top level OR nested inside `options`, normalise against the canonical
        // catalogue, and persist the `{type: bool}` storage map into the options
        // blob. Absent → the library falls back to ImageType::defaults() at scan
        // time (no key stored). The top-level value wins over a nested one,
        // mirroring series_per_directory / metadata_priority.
        if (array_key_exists('image_types', $data)) {
            $imageTypesError = $this->applyImageTypes($options, $data['image_types']);
            if ($imageTypesError !== null) {
                return $imageTypesError;
            }
        } elseif (array_key_exists('image_types', $options)) {
            $imageTypesError = $this->applyImageTypes($options, $options['image_types']);
            if ($imageTypesError !== null) {
                return $imageTypesError;
            }
        }

        // `autoCollections` (S33, per-library TMDB box-set toggle): accept it at
        // the body top level OR nested inside `options`, normalise to the
        // canonical `{enabled: bool}` map, and persist it into the options blob.
        // Absent → the library defaults to generation ON at scan time (no key
        // stored). The top-level value wins over a nested one, mirroring
        // series_per_directory / metadata_priority / image_types.
        if (array_key_exists('autoCollections', $data)) {
            $autoCollectionsError = $this->applyAutoCollections($options, $data['autoCollections']);
            if ($autoCollectionsError !== null) {
                return $autoCollectionsError;
            }
        } elseif (array_key_exists('autoCollections', $options)) {
            $autoCollectionsError = $this->applyAutoCollections($options, $options['autoCollections']);
            if ($autoCollectionsError !== null) {
                return $autoCollectionsError;
            }
        }

        $libraryId = $this->libraryManager->createLibrary(
            $name,
            $type,
            $stringPaths,
            $options
        );

        // Run the initial scan in the BACKGROUND (the phlix-library-scan worker
        // picks up queued jobs) so create returns immediately instead of
        // blocking the admin form for the whole scan. The UI polls scan-status
        // to show progress.
        $jobId = $this->scanJobs->enqueue($libraryId, 'scan');

        return (new Response())->status(201)->json([
            'library_id' => $libraryId,
            'job_id' => $jobId,
            'status' => 'scanning',
            'message' => 'Library created; initial scan started in the background.',
        ]);
    }

    /**
     * @param array<string, string> $params
     */
    public function update(Request $request, array $params): Response
    {
        $authResponse = $this->requireAdmin($request);
        if ($authResponse !== null) {
            return $authResponse;
        }

        $data = $request->body;
        $library = $this->libraryManager->getLibrary($params['id']);

        if (!$library) {
            return (new Response())->status(404)->json(['error' => 'Library not found']);
        }

        // M-SERVER-41r2 (review server__dba major, riding server__webux
        // major 2): a PUT body may carry `paths`, and LibraryManager::
        // updateLibrary() JSON-persists that key whenever it is present —
        // r1's "update() never writes `paths`" claim was FALSE (the raw
        // `$data` pass-through carries it), and bogus-path PUTs persisted
        // verbatim behind a 200. The SAME shared gate as create() now runs
        // here, BEFORE anything is forwarded: the isset() mirrors the
        // manager's own persist condition, so an absent or null `paths`
        // keeps the column untouched exactly as before, while a present
        // list must pass every fs check or the WHOLE request is rejected
        // with the canonical envelope and updateLibrary() is never reached.
        // This is the second — and grep-verified last — HTTP entry point
        // into the column; both entry points share the one helper
        // (validateLibraryPaths()).
        if (isset($data['paths'])) {
            $pathsGate = $this->validateLibraryPaths($data['paths']);
            if ($pathsGate['rejection'] !== null) {
                return $pathsGate['rejection'];
            }
            $data['paths'] = $pathsGate['valid'];
        }

        // Surface `series_per_directory` on update too, SYMMETRICALLY with
        // create(): accept it at the body top level OR nested inside `options`,
        // coerce to a real bool, and merge it into the existing options blob so
        // the rest of the options are preserved. Only meaningful for series
        // libraries. The raw top-level body value (when present) takes
        // precedence over a nested one, mirroring create().
        $bodyOptions = isset($data['options']) && is_array($data['options']) ? $data['options'] : [];
        $hasTopLevelFlag = array_key_exists('series_per_directory', $data);
        $hasNestedFlag = array_key_exists('series_per_directory', $bodyOptions);

        if ($hasTopLevelFlag || $hasNestedFlag) {
            $libraryType = is_string($library['type'] ?? null) ? $library['type'] : '';
            if ($libraryType === 'series') {
                $existingOptions = is_array($library['options'] ?? null) ? $library['options'] : [];
                $mergedOptions = [];
                foreach ($existingOptions as $optKey => $optVal) {
                    if (is_string($optKey)) {
                        $mergedOptions[$optKey] = $optVal;
                    }
                }
                // An explicit `options` in the body still wins as the base.
                foreach ($bodyOptions as $optKey => $optVal) {
                    if (is_string($optKey)) {
                        $mergedOptions[$optKey] = $optVal;
                    }
                }
                $rawFlag = $hasTopLevelFlag
                    ? $data['series_per_directory']
                    : $bodyOptions['series_per_directory'];
                $mergedOptions['series_per_directory'] = $this->toBool($rawFlag);
                $data['options'] = $mergedOptions;
            } else {
                // Non-series: strip a nested flag too so a stray value is never
                // stored un-coerced for a library type that ignores it.
                if (isset($data['options']) && is_array($data['options'])) {
                    unset($data['options']['series_per_directory']);
                }
            }
            unset($data['series_per_directory']);
        }

        // Unified options-merge pass for `metadata_priority` (SYMMETRICALLY with
        // create()) and `image_types` (M5). Each may arrive at the body top level
        // OR nested inside `options`. We rebuild the options blob ONCE (existing
        // row overlaid with any explicit body `options`) and then apply BOTH
        // edits to that single blob — so clearing one (null/empty) while editing
        // the other can't resurrect the cleared key from the original row. Each
        // edit: an explicit null / empty map CLEARS its key (falls back to the
        // global default / type defaults). Applies to every library type.
        $bodyOptions = isset($data['options']) && is_array($data['options']) ? $data['options'] : [];
        $hasTopLevelPriority = array_key_exists('metadata_priority', $data);
        $hasNestedPriority = array_key_exists('metadata_priority', $bodyOptions);
        $hasTopLevelImages = array_key_exists('image_types', $data);
        $hasNestedImages = array_key_exists('image_types', $bodyOptions);
        $hasTopLevelAutoCollections = array_key_exists('autoCollections', $data);
        $hasNestedAutoCollections = array_key_exists('autoCollections', $bodyOptions);

        if (
            $hasTopLevelPriority || $hasNestedPriority
            || $hasTopLevelImages || $hasNestedImages
            || $hasTopLevelAutoCollections || $hasNestedAutoCollections
        ) {
            $existingOptions = is_array($library['options'] ?? null) ? $library['options'] : [];
            $mergedOptions = [];
            foreach ($existingOptions as $optKey => $optVal) {
                if (is_string($optKey)) {
                    $mergedOptions[$optKey] = $optVal;
                }
            }
            // An explicit `options` in the body still wins as the base.
            foreach ($bodyOptions as $optKey => $optVal) {
                if (is_string($optKey)) {
                    $mergedOptions[$optKey] = $optVal;
                }
            }

            if ($hasTopLevelPriority || $hasNestedPriority) {
                $rawPriority = $hasTopLevelPriority
                    ? $data['metadata_priority']
                    : $bodyOptions['metadata_priority'];
                $priorityError = $this->applyMetadataPriority($mergedOptions, $rawPriority);
                if ($priorityError !== null) {
                    return $priorityError;
                }
                unset($data['metadata_priority']);
            }

            if ($hasTopLevelImages || $hasNestedImages) {
                $rawImages = $hasTopLevelImages
                    ? $data['image_types']
                    : $bodyOptions['image_types'];
                $imageTypesError = $this->applyImageTypes($mergedOptions, $rawImages);
                if ($imageTypesError !== null) {
                    return $imageTypesError;
                }
                unset($data['image_types']);
            }

            // S33: per-library auto-collections toggle. Merging into the existing
            // options blob (rather than the raw generic `options` full-replace)
            // means editing this flag PRESERVES metadata_priority / image_types /
            // series_per_directory, and editing those preserves this flag.
            if ($hasTopLevelAutoCollections || $hasNestedAutoCollections) {
                $rawAutoCollections = $hasTopLevelAutoCollections
                    ? $data['autoCollections']
                    : $bodyOptions['autoCollections'];
                $autoCollectionsError = $this->applyAutoCollections($mergedOptions, $rawAutoCollections);
                if ($autoCollectionsError !== null) {
                    return $autoCollectionsError;
                }
                unset($data['autoCollections']);
            }

            $data['options'] = $mergedOptions;
        }

        $this->libraryManager->updateLibrary($params['id'], $data);

        return (new Response())->json(['message' => 'Library updated successfully.']);
    }

    /**
     * @param array<string, string> $params
     */
    public function delete(Request $request, array $params): Response
    {
        $authResponse = $this->requireAdmin($request);
        if ($authResponse !== null) {
            return $authResponse;
        }

        $library = $this->libraryManager->getLibrary($params['id']);
        if (!$library) {
            return (new Response())->status(404)->json(['error' => 'Library not found']);
        }

        $this->libraryManager->deleteLibrary($params['id']);

        return (new Response())->json(['message' => 'Library deleted successfully.']);
    }

    /**
     * Enqueue an incremental scan for a library (async; Step 1.1b).
     *
     * The scan no longer runs inline on the request — it is queued in
     * `library_scan_jobs` and drained off the HTTP path by
     * {@see \Phlix\Media\Library\LibraryScanWorker}. Returns `202 Accepted`
     * with the job id so the caller can poll {@see self::scanStatus()}.
     *
     * @param array<string, string> $params Route params; `id` is the library UUID.
     *
     * @return Response `202` `{ job_id, status:"queued", message }` · `404`
     *                  library-missing · `401`/`403` auth.
     */
    public function scan(Request $request, array $params): Response
    {
        $authResponse = $this->requireAdmin($request);
        if ($authResponse !== null) {
            return $authResponse;
        }

        $library = $this->libraryManager->getLibrary($params['id']);
        if (!$library) {
            return (new Response())->status(404)->json(['error' => 'Library not found']);
        }

        $jobId = $this->scanJobs->enqueue($params['id'], 'scan');

        return (new Response())->status(202)->json([
            'job_id' => $jobId,
            'status' => 'queued',
            'message' => 'Library scan queued.',
        ]);
    }

    /**
     * Enqueue a full rescan for a library (async; Step 1.1b).
     *
     * Like {@see self::scan()} but enqueues a `rescan` job. The work is performed off
     * the HTTP path by the scan worker; returns `202`.
     *
     * **S145 — `rescan` reads EVERY file; `scan` does not.** That is the difference
     * between the two actions, and for a music library it is the difference between
     * minutes and hours — the last completed music rescan of the production library took
     * **9 h 55 m** for 61,111 tracks (an earlier "~3.5 h" here was an estimate presented
     * as a measurement; S151 removes the dominant per-file cost but the post-S151 wall
     * clock is UNMEASURED). It is also the only way to repair a
     * track filed under the wrong album or artist after its tags were edited: the
     * incremental scan skips an unchanged file before it is ever opened, so the row
     * never reaches the code that would move it. Today's fast `rescan` is the defect,
     * not this cost. A rescan remains NON-DESTRUCTIVE — no user data, watch history or
     * fetched metadata is deleted.
     *
     * @param array<string, string> $params Route params; `id` is the library UUID.
     *
     * @return Response `202` `{ job_id, status:"queued", message }` · `404`
     *                  library-missing · `401`/`403` auth.
     */
    public function rescan(Request $request, array $params): Response
    {
        $authResponse = $this->requireAdmin($request);
        if ($authResponse !== null) {
            return $authResponse;
        }

        $library = $this->libraryManager->getLibrary($params['id']);
        if (!$library) {
            return (new Response())->status(404)->json(['error' => 'Library not found']);
        }

        $jobId = $this->scanJobs->enqueue($params['id'], 'rescan');

        return (new Response())->status(202)->json([
            'job_id' => $jobId,
            'status' => 'queued',
            // The operator-facing help for this action (S145). The admin console renders
            // this string, and "queued" alone did not say that a rescan re-reads every
            // file — which for a music library is hours, not minutes.
            'message' => 'Library rescan queued: every file will be re-read. This repairs tracks filed under '
                . 'the wrong album or artist and can take hours on a large music library. '
                . 'Use Scan for an incremental refresh.',
        ]);
    }

    /**
     * Enqueue a background metadata match for a library.
     *
     * Mirrors {@see self::scan()} but enqueues a `metadata` job, which the async
     * {@see \Phlix\Media\Library\LibraryScanWorker} drains off the HTTP path by
     * running {@see \Phlix\Media\Metadata\LibraryMetadataMatcher::matchLibrary()}.
     * The job is recorded in the same `library_scan_jobs` queue, so the existing
     * scan-status badge/polling shows progress unchanged.
     *
     * @param array<string, string> $params Route params; `id` is the library UUID.
     *
     * @return Response `202` `{ job_id, status:"queued", message }` · `404`
     *                  library-missing · `401`/`403` auth.
     */
    public function matchMetadata(Request $request, array $params): Response
    {
        $authResponse = $this->requireAdmin($request);
        if ($authResponse !== null) {
            return $authResponse;
        }

        $library = $this->libraryManager->getLibrary($params['id']);
        if (!$library) {
            return (new Response())->status(404)->json(['error' => 'Library not found']);
        }

        $jobId = $this->scanJobs->enqueue($params['id'], 'metadata');

        return (new Response())->status(202)->json([
            'job_id' => $jobId,
            'status' => 'queued',
            'message' => 'Metadata match queued.',
        ]);
    }

    /**
     * Enqueue a FORCED background metadata re-match for a library.
     *
     * Mirrors {@see self::matchMetadata()} but enqueues a `metadata_refresh` job,
     * which the async {@see \Phlix\Media\Library\LibraryScanWorker} runs with
     * force-refresh enabled — re-fetching metadata for items that were ALREADY
     * matched (e.g. to backfill newly added fields like per-episode stills). A
     * plain `metadata` job skips already-matched items; this endpoint is the
     * additional force option, not a replacement.
     *
     * @param array<string, string> $params Route params; `id` is the library UUID.
     *
     * @return Response `202` `{ job_id, status:"queued", message }` · `404`
     *                  library-missing · `401`/`403` auth.
     */
    public function refreshMetadata(Request $request, array $params): Response
    {
        $authResponse = $this->requireAdmin($request);
        if ($authResponse !== null) {
            return $authResponse;
        }

        $library = $this->libraryManager->getLibrary($params['id']);
        if (!$library) {
            return (new Response())->status(404)->json(['error' => 'Library not found']);
        }

        $jobId = $this->scanJobs->enqueue($params['id'], 'metadata_refresh');

        return (new Response())->status(202)->json([
            'job_id' => $jobId,
            'status' => 'queued',
            'message' => 'Metadata refresh queued.',
        ]);
    }

    /**
     * Enqueue a non-destructive prune for a library (`prune` job).
     *
     * Runs ONLY {@see \Phlix\Media\Library\LibraryManager::pruneRemovedItems()}
     * (via {@see \Phlix\Media\Library\LibraryManager::pruneLibrary()}) off the
     * HTTP path — dropping items whose source file is gone, with every per-root
     * presence safety guard intact — WITHOUT a full rescan. Mirrors
     * {@see self::scan()}; returns `202`.
     *
     * @param array<string, string> $params Route params; `id` is the library UUID.
     *
     * @return Response `202` `{ job_id, status:"queued", message }` · `404`
     *                  library-missing · `401`/`403` auth.
     */
    public function prune(Request $request, array $params): Response
    {
        $authResponse = $this->requireAdmin($request);
        if ($authResponse !== null) {
            return $authResponse;
        }

        $library = $this->libraryManager->getLibrary($params['id']);
        if (!$library) {
            return (new Response())->status(404)->json(['error' => 'Library not found']);
        }

        $jobId = $this->scanJobs->enqueue($params['id'], 'prune');

        return (new Response())->status(202)->json([
            'job_id' => $jobId,
            'status' => 'queued',
            'message' => 'Library prune queued.',
        ]);
    }

    /**
     * Enqueue a metadata reset for a library (`clear_metadata` job).
     *
     * Resets every item to its filesystem-derived basics (NULLs
     * `metadata_refreshed_at`, strips provider-fetched `metadata_json` fields and
     * clears the materialized `content_rating`) while PRESERVING item rows, their
     * path/filename-derived title/type/hierarchy, and all user data / watch
     * history — so a later `metadata` / `metadata_refresh` job re-fetches cleanly.
     * Mirrors {@see self::scan()}; returns `202`.
     *
     * @param array<string, string> $params Route params; `id` is the library UUID.
     *
     * @return Response `202` `{ job_id, status:"queued", message }` · `404`
     *                  library-missing · `401`/`403` auth.
     */
    public function clearMetadata(Request $request, array $params): Response
    {
        $authResponse = $this->requireAdmin($request);
        if ($authResponse !== null) {
            return $authResponse;
        }

        $library = $this->libraryManager->getLibrary($params['id']);
        if (!$library) {
            return (new Response())->status(404)->json(['error' => 'Library not found']);
        }

        $jobId = $this->scanJobs->enqueue($params['id'], 'clear_metadata');

        return (new Response())->status(202)->json([
            'job_id' => $jobId,
            'status' => 'queued',
            'message' => 'Metadata clear queued.',
        ]);
    }

    /**
     * Enqueue an artwork-cache purge for a library (`clear_artwork` job).
     *
     * Deletes the locally cached artwork for the library's items (freeing disk;
     * the next match re-downloads), leaving user data AND metadata text
     * untouched. Mirrors {@see self::scan()}; returns `202`.
     *
     * @param array<string, string> $params Route params; `id` is the library UUID.
     *
     * @return Response `202` `{ job_id, status:"queued", message }` · `404`
     *                  library-missing · `401`/`403` auth.
     */
    public function clearArtwork(Request $request, array $params): Response
    {
        $authResponse = $this->requireAdmin($request);
        if ($authResponse !== null) {
            return $authResponse;
        }

        $library = $this->libraryManager->getLibrary($params['id']);
        if (!$library) {
            return (new Response())->status(404)->json(['error' => 'Library not found']);
        }

        $jobId = $this->scanJobs->enqueue($params['id'], 'clear_artwork');

        return (new Response())->status(202)->json([
            'job_id' => $jobId,
            'status' => 'queued',
            'message' => 'Artwork clear queued.',
        ]);
    }

    /**
     * Enqueue a DESTRUCTIVE full item wipe for a library (`delete_all` job).
     *
     * Removes EVERY item in the library (`DELETE FROM media_items WHERE
     * library_id = ?`), which cascades through the `ON DELETE CASCADE` foreign
     * keys into `user_item_data` (watch progress, favorites, ratings) and the
     * watch-history tables — that cascade is the intended, explicit meaning of
     * this op. Because it is irreversible, this endpoint REQUIRES an explicit
     * `confirm` flag (body or query, truthy) and returns `400` without it; the
     * library row itself is kept (only its items are removed).
     *
     * @param array<string, string> $params Route params; `id` is the library UUID.
     *
     * @return Response `202` `{ job_id, status:"queued", message }` · `400`
     *                  confirmation-missing · `404` library-missing · `401`/`403` auth.
     */
    public function deleteAll(Request $request, array $params): Response
    {
        $authResponse = $this->requireAdmin($request);
        if ($authResponse !== null) {
            return $authResponse;
        }

        $library = $this->libraryManager->getLibrary($params['id']);
        if (!$library) {
            return (new Response())->status(404)->json(['error' => 'Library not found']);
        }

        // Destructive: require an explicit confirmation (body OR query) so a
        // stray/mis-fired request can never wipe a library. Accept the same
        // truthy tokens as every other boolean flag on this controller.
        $confirm = $this->toBool($request->input('confirm', $request->queryString('confirm')));
        if (!$confirm) {
            return (new Response())->status(400)->json([
                'error' => 'Destructive operation requires explicit confirmation',
                'code' => 'library.delete_all.confirm_required',
                'hint' => 'Resend with confirm=true to delete every item in this library.',
            ]);
        }

        $jobId = $this->scanJobs->enqueue($params['id'], 'delete_all');

        return (new Response())->status(202)->json([
            'job_id' => $jobId,
            'status' => 'queued',
            'message' => 'Delete-all items queued (destructive).',
        ]);
    }

    /**
     * Enqueue a media-asset re-generation pass for a library (`media_assets` job).
     *
     * Powers `POST /api/v1/libraries/{id}/regenerate-assets`.
     *
     * ## Why this endpoint exists (S284)
     *
     * The media-asset queue — chapter thumbnails, the trickplay sprite sheet and
     * the Roku BIF — is a FILE queue whose only producer is the SCANNER. S275
     * established that the sprite producer had failed 100 % of the time on every
     * install, so no library anywhere holds a `sprite.jpg`, a `timeline.json` or a
     * `thumbs.bif`; fixing the producer only helps items processed afterwards.
     * This is the targeted way to re-prime that queue for rows that already exist.
     *
     * ⚠ **It is deliberately not "rescan".** A full rescan is expensive and S153
     * recorded that a healing rescan creates MORE orphan container rows than it
     * clears. The `media_assets` job opens no media file and writes no
     * `media_items`; the ffmpeg work is then done by the existing
     * `MediaAssetWorker` at its own bounded concurrency.
     *
     * ## Idempotency
     *
     * Two POSTs must not leave two jobs in the queue, so this uses
     * {@see \Phlix\Media\Library\ScanJobRepository::enqueueIfNoneActiveOfType()}
     * rather than the plain `enqueue()` every sibling action uses: a second
     * request while a `media_assets` job for the same library is `queued`/`running`
     * inserts NOTHING and reports the id of the job already doing the work. The
     * refusal is scoped to this job type, so it never swallows a request because
     * an unrelated `scan` happens to be running. Downstream, the backfill skips
     * items whose artefacts are already on disk and the job store is itself keyed
     * by item id — three independent layers, because "does not duplicate work" has
     * to hold at the row, the file and the ffmpeg level.
     *
     * ⚠ **There is deliberately NO `force` flag.** Re-generating artefacts that
     * are already on disk would need the flag to survive the round trip through
     * the `library_scan_jobs` row, and that table has no per-job parameter column
     * — so a `force` accepted here would be read by nothing and the endpoint would
     * advertise a behaviour it does not have. It is filed as a follow-up rather
     * than half-shipped. It costs nothing today: per S275 no install holds any
     * trickplay artefact at all, so the skip never fires on a first backfill.
     *
     * ## Gate
     *
     * Admin-only, enforced by {@see self::requireAdmin()} INSIDE this handler —
     * the same pattern as the six destructive library actions (S272), not a
     * route-level middleware. Since S282 the {@see AdminMiddleware} is a REQUIRED
     * constructor dependency, so there is no construction path — served or
     * otherwise — on which the gate can be absent.
     *
     * @param array<string, string> $params Route params; `id` is the library UUID.
     *
     * @return Response `202` `{ job_id, status:"queued"|"already_queued",
     *                  message }` · `404` library-missing · `401`/`403` auth.
     */
    public function regenerateAssets(Request $request, array $params): Response
    {
        $authResponse = $this->requireAdmin($request);
        if ($authResponse !== null) {
            return $authResponse;
        }

        $library = $this->libraryManager->getLibrary($params['id']);
        if (!$library) {
            return (new Response())->status(404)->json(['error' => 'Library not found']);
        }

        $outcome = $this->scanJobs->enqueueIfNoneActiveOfType($params['id'], 'media_assets');

        if (!$outcome['created']) {
            return (new Response())->status(202)->json([
                'job_id' => $outcome['job_id'],
                'status' => 'already_queued',
                'message' => 'A media-asset regeneration job is already queued for this library.',
            ]);
        }

        return (new Response())->status(202)->json([
            'job_id' => $outcome['job_id'],
            'status' => 'queued',
            'message' => 'Media-asset regeneration queued (chapter thumbnails, trickplay sprite, BIF).',
        ]);
    }

    /**
     * Return the latest scan job for a library (Step 1.1b).
     *
     * Powers `GET /api/v1/libraries/{id}/scan-status`. Admin-gated
     * (least-privilege — the job row's `current_path` is a server filesystem
     * path, and the 1.1c progress page is admin-only). A library that has never
     * been scanned yields a valid `200` with `scan_status: null` (NOT a 404 —
     * the library exists, it simply has no jobs yet).
     *
     * @param array<string, string> $params Route params; `id` is the library UUID.
     *
     * @return Response `200` `{ scan_status: <job row|null> }` · `404`
     *                  library-missing · `401`/`403` auth.
     */
    public function scanStatus(Request $request, array $params): Response
    {
        $authResponse = $this->requireAdmin($request);
        if ($authResponse !== null) {
            return $authResponse;
        }

        $library = $this->libraryManager->getLibrary($params['id']);
        if (!$library) {
            return (new Response())->status(404)->json(['error' => 'Library not found']);
        }

        $job = $this->scanJobs->getLatestForLibrary($params['id']);

        return (new Response())->json(['scan_status' => $job]);
    }

    /**
     * Return the recent scan-job history for a library (Step 1.1b).
     *
     * Powers `GET /api/v1/libraries/{id}/scan-history?limit=N`. Admin-gated for
     * the same reasons as {@see self::scanStatus()}. `limit` defaults to 20 and
     * is clamped to `[1, 100]` by {@see ScanJobRepository::getHistoryForLibrary()}.
     *
     * @param array<string, string> $params Route params; `id` is the library UUID.
     *
     * @return Response `200` `{ history: [<job row>, ...] }` (newest first) ·
     *                  `404` library-missing · `401`/`403` auth.
     */
    public function scanHistory(Request $request, array $params): Response
    {
        $authResponse = $this->requireAdmin($request);
        if ($authResponse !== null) {
            return $authResponse;
        }

        $library = $this->libraryManager->getLibrary($params['id']);
        if (!$library) {
            return (new Response())->status(404)->json(['error' => 'Library not found']);
        }

        // SECURITY: clamped to PageLimit::MAX server-side before it reaches `LIMIT ?`.
        $limit = $request->queryPageSize('limit', 20);
        $history = $this->scanJobs->getHistoryForLibrary($params['id'], $limit);

        return (new Response())->json(['history' => $history]);
    }
}
