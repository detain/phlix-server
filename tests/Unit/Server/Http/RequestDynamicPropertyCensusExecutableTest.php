<?php

/**
 * S431 — the S427 census, EXECUTABLE: the five census numbers re-derived from
 * tokens at run time and pinned, instead of asserted as prose.
 *
 * ## Why this file exists
 *
 * S427 shipped `Request::__get`/`__isset` (posture (a): unguarded dynamic reads
 * of undeclared names throw, guarded shapes keep their defaults) and published
 * the tokenized census that licensed that posture as DECLARED PROSE inside
 * {@see RequestDynamicPropertyGuardTest}'s docblocks: 1,756 PHP files, 331
 * dynamic-free property reads on Request roots, 0 surviving dynamic reads,
 * 0 dynamic writes, 1,037 declared write sites. Prose drifts silently the
 * moment source moves — the numbers were measured once by a lane script that
 * never shipped, so nothing could re-check them. The W30 barrier recorded the
 * gap and spawned this step. Here the census becomes a test: every value is
 * re-tokenized from the working tree on every suite run, against the pins
 * below, exactly as {@see \Phlix\Tests\Unit\Support\WriteResultAdoptionGuardTest}
 * re-pins the S342 insert-consumer denominators (the ported pattern).
 *
 * ## The numbers, adjudicated at this tip (declared prose vs. runtime)
 *
 * | # | S427 prose | This test (measured, tip) | Verdict |
 * |---|------------|---------------------------|---------|
 * | 1 | 1,756 PHP files | 1,760 | DRIFT +4 — prose was measured at the lane's
 *   BASE commit `4b620f59`; the estate grew by S427's own guard test (+1), S228's
 *   two files (+2) and this file (+1); the prose did not even match the tree
 *   S427 merged into (1,757 at `aea41d37`). |
 * | 2 | 331 declared reads | 391 | DRIFT +60 — see reconciliation below;
 *   the load-bearing property — EVERY counted read names a declared member —
 *   holds (0 undeclared). |
 * | 3 | 0 dynamic reads | 0 | MATCH — the guard's throw can only fire on would-be-new code. |
 * | 4 | 0 dynamic writes | 0 | MATCH. |
 * | 5 | 1,037 declared writes | 940 | DRIFT −97 — exactly the 97
 *   offset-write sites (`$root->body['k'] = …`) this walk classifies as reads;
 *   see below. |
 *
 * ## The prose cannot be reproduced as written (the finding S431 exists to catch)
 *
 * The lane's scan script was never shipped, so its exact rules are unknown —
 * but its arithmetic cannot be reproduced from the published signals. Counting
 * every property site exactly once, this estate contains **1,331** named-name
 * sites on Request roots (this walk: 391 read-classified + 940
 * write-classified; under setter semantics the same population splits
 * 294 + 1,037). Strikingly, the prose WRITE number 1,037 is EXACTLY this
 * scan's 940 plain writes + the 97 offset-write sites — so the lane counted
 * `$root->body['k'] = …` as a write — yet its READ number 331 then cannot be
 * this population's 294: the lane's root set saw ~37 read sites this walk does
 * not (and sums to 1,368 vs 1,331 total), a difference no published signal
 * explains. The prose also carries an unshipped adjudication step ("332 reads,
 * 1 false positive ruled out by hand"), which no executable test could ever
 * re-derive. What survived the drift review: every qualitative
 * claim S427 made on top of the numbers is TRUE at this tip — zero undeclared
 * name reads, zero dynamic-name reads, zero dynamic writes — and those zero
 * pins, not the denominators, are what licenses the throwing `__get`.
 *
 * ## What is scanned, and what each number means
 *
 * Estate: every `*.php` below the repository root, excluding `vendor/` and
 * `node_modules/` path segments — the set `git ls-files '*.php'` matches
 * exactly on a clean checkout (measured, this commit). Site scanning carves
 * out ONLY the two census-fixture files listed in GUARD_FIXTURE_FILES: the
 * S427 guard test deliberately performs dynamic reads of undeclared names (it
 * is testing the runtime tripwire — counting its own probes would make the
 * zero-pins unfalsifiable from day one), and this file spells property names
 * in prose. Neither is production code; the 1,756-file estate count still
 * includes both.
 *
 * A **Request root** is a variable that carries a `Phlix\Server\Http\Request`
 * at run time, inferred per function scope from (union over enclosing scopes,
 * so `use ($request)` captures count):
 *  - typed parameters naming the class (`Request $x`, fully/relatively
 *    qualified, union/intersect members, aliases resolved through the file's
 *    `use` statements — `Workerman\Protocols\Http\Request` never matches);
 *  - `@param`/`@var Request $x` docblock hints on the function;
 *  - factory assignments: `$x = new Request()` / `new self()` / `new static()`
 *    (the latter two only inside Request.php), `$x = Request::fromGlobals(…)`,
 *    `…::fromWorkerman(…)`;
 *  - same-file factory CALLS: a function whose own body `return`s one of the
 *    above (or a visible root) is a Request factory, so `$x = $this->makeRequest(…)`
 *    inherits (this is what covers the test-suite helpers `authedRequest()`,
 *    `bearerRequest()`, `request()` …);
 *  - copy and clone propagation from a visible root (`$x = $root`,
 *    `$x = clone $root`, `$x = $root ?? <factory-expr>`);
 *  - `$this` inside `src/Server/Http/Request.php` itself.
 *
 * Per access `$root->name` (also `?->`):
 *  - **write**  — `name` directly followed by an assignment operator;
 *  - **read**   — every other non-call use, INCLUDING `$root->name['k'] = …`
 *    (only `__get` fires on that shape — there is no `__set`, and for a guard
 *    whose question is "can the throw ever fire in existing code", the getter
 *    classification is the behaviorally true one; 97 such offset sites exist
 *    at this tip and each hits the slot, never the guard, because the name is
 *    declared);
 *  - **dynamic** — `$root->$k` / `$root->{$expr}` — the PHPStan-blind shape
 *    S271's ghost property lived in;
 *  - **method call** — `name` followed by `(` — skipped (not a property site).
 *
 * The four zero-pinned sets (undeclared reads/writes, dynamic reads/writes)
 * name every offending `file:line name` in the failure text — plant a
 * `$request->jsonBody` anywhere and the suite points at it.
 *
 * ## Known limits — escapes accepted, not overlooked
 *
 *  - Root inference is name-scope textual, not a type system: cross-file
 *    helper indirection (`$x = (new Suite())->request()`), arrays/iterators of
 *    Requests (`foreach ($requests as $r)`), typed class properties
 *    (`$this->request->x` — none exist today), and `Request` sub-classes
 *    (none exist today) are NOT roots; a site only they reach escapes.
 *  - A factory recognised by name inside one file applies to same-named
 *    methods of sibling classes in that same file too (first definition wins);
 *    mis-marked roots can only ADD counted sites, and an undeclared property
 *    on such a lookalike would surface as a named undeclared-site failure —
 *    the loud direction, which is the right trade (WriteResultAdoptionGuardTest's
 *    "false positive costs more than an escape" discipline, with the opposite
 *    sign: here a false positive names itself and is reviewable).
 *  - Reads inside string interpolation (`"{$request->userId}"`) ARE counted —
 *    the engine really calls `__get` there, and `HttpHandler.php:143` is the
 *    live example.
 *
 * ## Re-pin procedure (the point of pinning)
 *
 * When a legitimate change moves the landscape, update the constant(s) in the
 * SAME commit and say why in the message — same law as S342's
 * EXPECTED_TOTAL_INSERT_CALLS. The four zeros are different: they are posture
 * claims, not bookkeeping; a non-zero value there is a regression to fix in
 * source, not a number to re-pin.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Http;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class RequestDynamicPropertyCensusExecutableTest extends TestCase
{
    /**
     * Code-resident lane token (never in any .md): proves at merge time that
     * this file — the executable census — is really tracked in the merged tree.
     */
    public const EXECUTABLE_CENSUS_TOKEN = 'S431-executable-census@e74cdc88';

    /** The class whose roots the census walks. */
    private const TARGET_CLASS = 'Phlix\\Server\\Http\\Request';

    /**
     * The 20 declared public members of Request (mirrors RequestDynamicPropertyGuardTest).
     * `relayUnmapped` joined with the S301 relay fix: the relay consumer marks an unmapped principal.
     * `gatedProfileId` joined with the perf/C gate fix: the schedule gate publishes the profile it tested.
     */
    private const DECLARED_MEMBERS = [
        'method', 'path', 'queryString', 'headers', 'query', 'body', 'rawBody',
        'files', 'remoteIp', 'remotePort', 'protocol', 'bearerToken', 'cookies',
        'userId', 'profileId', 'tokenSessionId', 'relayUnmapped', 'gatedProfileId', 'hubUser', 'pathParams',
    ];

    /**
     * Census number 1 — every `*.php` in the estate (excluding vendor/ and
     * node_modules/ segments), measured at this tip. S427 prose said 1,756 —
     * the count at its BASE `4b620f59`, never re-taken at its own merge tip.
     * Re-pinned 1760→1764 by S433: the delivery path adds four first-party
     * files (HookDelivery, HookDeliveryException, the probe test, the guard
     * test); the other four pins — both denominators and both posture zeros —
     * are untouched, as they must be for files that never name Request.
     * Re-pinned 1764→1768 by S434: the socket-guard path adds four first-party
     * files (CoroutineSocketGuard, CoroutineSocketFault, the refused exception,
     * the guard test); same reasoning — none of them names Request.
     * Re-pinned 1768→1769 by S436: adds the real-DB collection-members integration test.
     * Re-pinned 1769→1771 by S435: the boundary-decode path adds two first-party
     * files (RouterPathParamDecodingTest, MusicEncodedRouteParamE2eTest); the fix
     * itself lives in the existing Router.php, which never joined or left the tree.
     * Re-pinned 1771→1772 by S437: adds the health-route auth guard test. Unlike
     * the S433/S434/S435 additions, this one DOES name Request (its dispatch helper
     * assigns declared members), so it moves both this denominator and the
     * declared-write count — both re-pinned here in the same commit.
     * Re-pinned 1772→1773 by S438: adds the real-DB playback-finish integration
     * test; its request() helper assigns four declared Request members, so the
     * declared-write denominator moves with it in this same commit.
     * Re-pinned 1773→1775 by S439: the zero-residue census path adds two first-party
     * files (ZeroResidueCensusExtension, ZeroResidueCensusTest); neither names
     * Request, so every other pin here stays untouched — the S433/S434 pattern again.
     * Re-pinned 1775→1783 by S215: the collection-queue path adds eight first-party
     * files (CollectionJob, CollectionJobStore, CollectionWorker, config/collection_jobs.php,
     * run-collection-worker.php, the store test, the worker test, the worker fork test);
     * none names Request — the S433/S434 pattern again, only this denominator moves.
     * Re-pinned 1783→1785 by S252/S220: two test files (AuthProviderBadgeSignalsTest,
     * BlankRowHideRealDbIntegrationTest); neither names a Request property — the
     * S433/S434/S215 pattern again, only this denominator moves.
     * Re-pinned 1785→1787 by S289: the SyncPlay identity arc adds two first-party
     * test files (SyncPlayIdentityRestTest, SyncPlayIdentitySharedStoreIntegrationTest);
     * the first names Request in its dispatch helper (so the declared-write count
     * moves with it below), the second does not name Request at all.
     * Re-pinned 1787→1789 by S443: the UUID-entropy arc adds two test files
     * (UuidOrderSeedFuzzTest, UuidSeedReplayPkCollisionIntegrationTest); neither
     * names Request — the S433/S434/S215/S252/S289 pattern again, only this
     * denominator moves.
     * Re-pinned 1789→1790 by S161: the index-shape arc adds one test file
     * (UniqueIndexShapeGuardTest); it does not name Request — same pattern.
     * Re-pinned 1790→1786 by S227: the theming-island deletion removes five
     * .php files (ThemeRegistry, Theme, ThemePluginInterface, config/themes.php,
     * ThemeRegistryTest) and adds one guard test (ThemingIslandRemovedTest) —
     * a net −4; neither names Request — same pattern.
     * Re-pinned 1786→1787 by S155: the music-index-collapse arc adds one test
     * file (MusicMediaItemUniqueIndexGuardTest); it does not name Request —
     * same pattern.
      * Re-pinned 1787→1800 by S87: the metadata-write-back plumbing arc adds thirteen
      * first-party files (five Writer src classes, config/metadata_write_jobs.php,
      * six test files incl. the RecordingWriter double); none names Request —
      * same pattern.
       * Re-pinned 1800→1803 by S130: the size-bounded log policy adds three
       * first-party files (SizeRotatingFileHandler src + its unit test + the
       * LoggerConfigPolicyTest config guard); none names Request — same pattern.
       * Re-pinned 1803→1807 by S88: the sidecar writer arc adds four first-party
       * files (SidecarWriter + SidecarNotWritableException src, SidecarWriterTest +
       * SidecarWriterRegistrationTest); none names Request — same pattern.
        * Re-pinned 1807→1808 by S154: the migration-104 guard test
        * RescanEnumCommentGuardTest.php is one new file; it names no Request.
        * Re-pinned 1808→1823 by S61: the CLI user/admin arc adds fifteen
        * first-party files (Concerns/JsonOutput + seven User*Command src classes,
        * and one *CommandTest per command); none names Request — same pattern.
        * Re-pinned 1823→1832 by S89: the embedded-tag writer arc adds nine
        * first-party files (EmbeddedWritePolicy, EmbeddedMetadataWriter,
        * ExternalCommandRunnerInterface + ExecExternalCommandRunner,
        * EmbeddedWriteFailedException under src/; EmbeddedWritePolicyTest,
        * ExternalCommandRunnerTest, EmbeddedMetadataWriterTest,
        * EmbeddedMetadataWriterRealBinaryTest under tests/); none names
        * Request — same pattern, only this denominator moves.
        * Re-pinned 1832→1833 by S187: the unused-import reflow adds exactly one
        * first-party file (tests/Unit/Support/UnusedImportGuardTest.php, the
        * permanent detector); the reflow itself deletes zero files — 150 whole
        * `use` lines out of 100 existing ones. The guard names no Request.
        * Re-pinned 1833→1834 by S211: the absolute-config-dir fix adds exactly
        * one first-party file (tests/Unit/Server/Core/ApplicationConfigDirResolutionTest.php,
        * the CWD-independence regression + source guard); zero files deleted.
        * The guard names no Request.
        * Re-pinned 1834→1835 by S114: the stats_storage unique-key arc adds
        * exactly one first-party file
        * (tests/Integration/Stats/StatsStorageUniqueKeyUpsertGuardTest.php, the
        * real-MySQL proof for migration 105 — NULL-distinctness, the 1138
        * refusal, merge arithmetic and the accumulating upsert are observable
         * only against a live server); the write path is an edit, not a file.
         * The guard names no Request.
         * Re-pinned 1835→1838 by S266: the Timer-probe determinism fix adds three
         * first-party files (tests/Support/Workerman/WorkermanTimerFixture.php,
         * the shared fixture that makes the six LiveTv/Relay Timer cases always
         * run; tests/Unit/Support/WorkermanStaticStateLeakGuardTest.php and its
         * tests/Support/Workerman/StaticProbeBootstrap.php, the leak guard that
         * keeps Worker::$workers/Timer::$event from leaking again); the polluter
         * save/restore edits and the gate removals touch no file counts.
         * The guard names no Request.
         * Held at 1838 by S171: deleting the unserved front controller
         * public/index.php (−1) and adding its permanent removal guard
         * (tests/Unit/Docker/PublicFrontControllerRemovalGuardTest.php, +1)
         * cancel out — measured on the rebased tree, not predicted. The guard
         * names no Request.
         * Re-pinned 1840→1842 by S71: the generic image service extraction adds
         * two first-party files (src/Media/Storage/ImageResizer.php and
         * tests/Unit/Media/Storage/ImageResizerTest.php) — measured 1842 on this
         * tree, not predicted. The new service names no Request property.
         * Re-pinned 1842→1843 by S253 on the rebased tree: the web-ui bundle
         * gate adds exactly one first-party file
         * (tests/Unit/Support/WebUiBundleGateTest.php, the permanent guard
         * pinning the workflow's compare step, widened paths, exact node pin and
         * zero-corpus tripwire, with negative fuzz proving the pins bite); the
         * rest of the step is YAML plus a rebuilt bundle, so no other
         * denominator moves — measured 1843 on this tree, not predicted. The
          * guard names no Request.
          * Re-pinned 1843→1845 by S304: the executed PHP-extension contract gate
          * adds exactly two first-party files (scripts/assert-php-extensions.php,
          * the CI assertion itself, and tests/Unit/Support/PhpExtensionAssertGateTest.php,
          * its executed guard test) — measured 1845 by CI on this tree (Server
          * Component Tests red with "1845 is identical to 1843"), not predicted.
          * Neither file names a Request property.
          * Re-pinned 1845→1848 by S457: parallelizing the suite adds exactly three
          * first-party PHP files (scripts/parallel/merge-junit.php and
          * scripts/parallel/merge-coverage.php, the artifact reconstitution pair, and
          * tests/Unit/Support/ParallelTestWiringTest.php, their executed guard) —
          * measured 1848 by the paraunit p8 run on this tree, not predicted. The
          * scripts/parallel/php PATH shim and the shell scripts carry no .php suffix
          * and were already outside the scan's extension filter. None names a Request
          * property.
          * Re-pinned 1848→1849 by S153: the orphan-container reap adds exactly one
          * first-party file (tests/Integration/Media/Library/
          * OrphanMusicContainerReapIntegrationTest.php, the real-MySQL proof of the
          * CASCADE-safe reap and its four gates — the step changes src/ in place and
           * needs no migration) — measured 1849 on this tree, not predicted. Neither
           * file names a Request property.
           * Re-pinned 1849→1851 by S72: the person-keyed shared artwork cache adds
           * exactly two first-party files (tests/Unit/Media/Metadata/
           * LibraryMetadataMatcherPeopleCacheTest.php and tests/Unit/Media/Storage/
           * PersonCacheSharedDirectoryTest.php) — measured 1851 on this tree, not
           * predicted. The step ships no new src/ file (the cache rides the S71
           * ImageResizer and existing ArtworkStorage unchanged); neither file names
           * a Request property.
           * Re-pinned 1851→1857 by S73: the lazy-resize/SSRF step adds six
           * first-party files — src/Common/Net/ProviderUrlAllowlist.php and
           * src/Server/Http/FastPath/ArtworkByteResponder.php (the shared
           * conditional-GET responder extracted from serveArtwork), plus
           * tests/Unit/Common/Net/ProviderUrlAllowlistTest.php,
           * tests/Unit/Media/Storage/ArtworkFetchSsrfTest.php,
           * tests/Unit/Media/Storage/ArtworkLazyVariantTest.php and
           * tests/Unit/Server/WebPortal/WebPortalRouterPersonPhotoTest.php —
           * measured 1857 on this tree, not predicted. None names a Request
           * property (the responder reads only declared members).
           * Re-pinned 1857→1858 by S65: the machine-readable OpenAPI spec adds exactly
           * one first-party PHP file (tests/Unit/Server/Contracts/OpenapiSpecCurrencyTest.php,
           * the currency guard that recomposes both routers live and fails on any drift
           * between openapi.yaml and the served route registry) — measured on this
           * tree, not predicted. openapi.yaml and redocly.yaml are not PHP and so never
           * enter the estate count. The new test reads/writes no Request property (it
           * touches only the static RequestContext setters and the two Router objects),
           * so every other census denominator is unchanged.
           * Re-pinned 1858→1859 by S456: the resize-consolidation census adds exactly
           * one first-party PHP file (tests/Unit/Media/Storage/
           * ResizeImplementationCensusGuardTest.php — the guard pinning ImageResizer as
           * the estate's sole imagecopyresampled()/imagecopyresized() home, plus the two
            * golden-byte delegation pins); measured on this tree, not predicted. Its one
            * Request write (`$request->query = […]`, a declared member, the S427 license
            * intact) lifts EXPECTED_DECLARED_WRITES by one in this same commit.
            * Re-pinned 1859→1860 by S309: pinning the php-uv CI clones adds exactly one
            * first-party PHP file (tests/Unit/Support/ThirdPartyClonePinGuardTest.php — the
            * guard that parses the workflow YAML and pins the clone to an immutable SHA,
            * failing if any site drifts back to unpinned); measured on this tree, not
            * predicted (CI computed 1860). The new test reads/writes no Request property (it
             * touches only YAML + Dockerfile text), so every other census denominator is
             * unchanged.
             * Re-pinned 1860→1861 by S474: the docker immutable-tags wiring guard adds
             * exactly one first-party PHP file (tests/Unit/Support/
             * ServerRuntimeImmutableTagsWiringTest.php — the change-detector that parses
             * docker.yml and pins the sha-suffixed immutable tag list on the runtime
             * publish path, with mutation negative controls); measured on this tree, not
             * predicted (phpunit computed 1861). The new test reads/writes no Request
             * property (it touches only workflow YAML text), so every other census
             * denominator is unchanged.
             * Re-pinned 1861→1862 by S475: adds exactly one first-party PHP file
             * (tests/Unit/Support/ImagePinDriftGuardTest.php — the helm/example
             * `:latest` drift guard); measured on this tree, not predicted. It
             * reads/writes no Request property (it touches only YAML, compose and
             * doc text), so every other census denominator is unchanged.
             * Re-pinned 1862→1863 by S485: adds exactly one first-party PHP file
             * (tests/Unit/Support/ParaunitVerdictExactnessTest.php — the guard that
             * executes run-suite.sh's paraunit verdict against REAL paraunit 2.11.0
             * artifacts: warnings-only non-fatal, ERRORS/FAILURES/[UNKNOWN]/RISKY/
             * abnormal fatal, verbatim propagation, plus load-bearing mutation
             * controls); measured on this tree, not predicted. It reads/writes no
             * Request property (it touches only scratch files and subprocesses),
             * so every other census denominator is unchanged.
             * Re-pinned 1863→1864 by S417: the outbound frame-shape conformance adds
             * exactly one first-party PHP file (tests/Unit/Session/SyncPlay/
             * OutboundFrameShapeGuardTest.php — the per-site guard pinning every
             * outbound SyncPlay frame to the Messages factory envelope
             * {protocol_version, timestamp:ms}, with planted-bypass mutation proof and
             * source tripwires against the retired seconds-based sendFlat spellings);
             * measured on this tree, not predicted. It reads/writes no Request property
             * (it drives WebSocket connections only), so every other census denominator
             * is unchanged.
             * Re-pinned 1864→1872 by S445: the write-through publish bridge adds eight
             * first-party PHP files — src/Session/SyncPlay/{SyncPlayBridge,
             * SyncPlayBridgePublisher,SyncPlayBridgeListener}.php (the internal envelope
             * factory, the HTTP-side bounded publisher, the WS-side unix listener),
             * scripts/syncplay-bridge-smoke.php (the two-process fork smoke),
             * tests/Support/SyncPlay/InMemorySyncPlaySnapshotService.php (the DB-free
             * store the identity-rest unit venue now injects), and the three bridge tests
             * (Unit envelope/transport, Unit apply, Integration AC) — measured 1872 on
             * this tree, not predicted (phpunit computed it). None reads or writes a
             * Request property in src (the controller rails keep their existing reads;
             * the leave rail's group id rides the router's $params array), so the read
             * denominator is unchanged.
             * Re-pinned 1872→1873 by S240: one file joined the tree —
             * tests/Integration/Server/Http/MusicQueryParamRouteTest.php, the AC venue
             * for the additive music name-on-query-param routes. Measured 1873 from the
             * phpunit red, not predicted.
             * Re-pinned 1873→1874 by S446: the member-sync nudge policy adds exactly
             * one first-party PHP file (tests/Unit/Session/SyncPlay/
             * SyncPlayMemberSyncNudgeTest.php — the live end-to-end pair that retires
             * S291's isInSync dead-code guard: out-of-sync report yields exactly one
             * bounded nudge, in-sync yields none, plus cooldown, positionless-report
             * inertness, frame-envelope conformance and the bridge non-clobber rule);
             * measured on this tree by phpunit, not predicted. It reads/writes no
             * Request property (it drives WebSocket connections and in-memory managers
             * only), so every other census denominator is unchanged.
             * Re-pinned 1877→1889 by S518: the quick-connect + telemetry bundle adds
             * twelve first-party PHP files — src/Auth/{QuickConnectPair,
             * QuickConnectStateStoreInterface,QuickConnectStateStore}.php,
             * src/Stats/{ClientHeartbeatStoreInterface,ClientHeartbeatStore}.php,
             * src/Server/Http/Controllers/Auth/QuickConnectController.php, and six test
             * files (Unit store/controller/rate-limit/heartbeat, Integration real-DB
             * store lifecycle + migration-106 upsert guard); measured 1889 from the
             * phpunit red, not predicted. The controller adds four declared-member READS
             * and the two test request builders ten declared WRITES — pinned below in
             * this same commit, S427 license intact.
             * Re-pinned 1889→1892 by W2 (error-code emit lane): three first-party test
             * files joined the tree — tests/Support/Contracts/ErrorCodeScan.php and
             * tests/Unit/Contracts/{ErrorCodesContractTest,ErrorCodesOpenApiEnumContractTest}.php.
             * None reads or writes a Request property (they tokenize src/, resolve class
             * constants and parse the vendored registry), so every other census
             * denominator is unchanged — the four sibling pins passing in the same run
             * proves it. Measured 1892 from the phpunit red, not predicted.
              * Re-pinned 1892→1893 by the twin-flip lane: one first-party test file
              * joined the tree — tests/Unit/Session/SyncPlay/
              * SyncPlayTwinFlipErrorFrameTest.php. It drives the WS manager through its
              * own test doubles and touches no Request property, so every other census
              * denominator is unchanged — the four sibling pins passing in the same run
              * proves it. Measured 1893 from the phpunit red, not predicted.
              * Re-pinned 1893→1892 by the ce295f9d..9ec30913 rework: net −1
              * first-party PHP file across the four-push batch — the signature-wiring
              * commit added three (src/Plugins/Signature/TrustedSignaturesConfig.php,
              * tests/Unit/Common/Container/Providers/PluginsProviderSignatureWiringTest.php,
              * tests/Unit/Plugins/Signature/TrustedSignaturesConfigTest.php) and the
              * hygiene sweep deleted four vestigial src/Plugin/*.php files; the
              * relay-consumer lane modified only existing files. None of the added or
              * deleted files reads or writes a Request property, so every other census
              * denominator is unchanged — the four sibling pins passing in the same run
              * proves it. Measured 1892 from the phpunit red (and `git ls-files
              * '*.php' | wc -l` = 1892), not predicted. The next lane that moves a
              * first-party PHP file re-pins again the same way.
              * Re-pinned 1892→1898 by the auth-security lane (H-1/M-1..M-6, 2026-09-29):
              * the lane adds five first-party PHP files — src/Auth/WebAuthn/
              * WebAuthnChallengeStore.php plus four test files (Unit/Auth/WebAuthn/
              * WebAuthnCeremonyTest, Unit/Auth/{AuthManagerLogoutRevocationTest,
              * AuthManagerOpdsThrottleTest}, Unit/Access/AccessScheduleServiceWriteResultTest).
              * The HEAD it landed on (58bdd652) already measured 1893/990 against this
              * pin's 1892/983 — one file and seven site-verified write sites drifted
              * in WITHOUT a re-pin (the media/discovery lane's filter gates do not
              * name this test, and 13cdaf60 — which set the current pins — measured
              * green, so the drift is 58bdd652's alone); this commit absorbs the
              * whole measured gap so master goes green whole, not green-per-filter.
              * None of the five new files reads or writes a Request property; the
              * +2 reads / +1 write deltas are pinned with their provenance under
              * census numbers 2 and 5 below. Measured 1898/397/991 from the phpunit
              * red on the final tree, not predicted.
              * Re-pinned 1898→1897 by the SyncPlay security lane (2026-09-29):
              * deletes the dormant second-membership-truth file src/Server/
              * WebSocket/SyncPlay/SyncPlayRoom.php (LOW-4 — zero src instantiation;
              * grep-verified it names no Request property, so reads/writes are
              * untouched) and adds zero first-party PHP files — every new test
              * case was appended into an existing test file. Measured from
              * `git ls-files '*.php'` plus the phpunit red on the clean worktree
              * of the landed commit, not predicted.
              * Re-pinned 1897→1906 by the LiveTv/Mdns security lane (2026-09-29):
              * the lane ADDS seven first-party PHP files — src/LiveTv/
              * BoundedBodyReader.php, src/LiveTv/Tuners/Iptv/StreamUrlGuard.php
              * and M3UPlaylistOversizedException.php, plus four test files
              * (Unit/Discovery/Mdns/MdnsNameDecompressionTest, Unit/LiveTv/
              * Tuners/Iptv/StreamUrlGuardTest, Unit/LiveTv/Epg/SchedulesDirect/
              * SdEpgServiceFactoryTokenCacheTest, Unit/LiveTv/RecorderSpawnLogTest);
              * all other lane work appended into existing files. The pin ALSO
              * absorbs the auth lane's +2 (231d76f1 added the tests
              * FirstAdminElectionBackfill109RealDbTest and
              * AuthManagerSessionTeardownWiringGuardTest without re-pinning —
              * `git ls-tree -r 231d76f1 | grep -c '\.php$'` = 1899 vs pin 1897),
              * so master goes green whole, not green-per-filter. None of the
              * nine files names an undeclared Request property beyond what the
              * other five rails already pin, so every other census denominator
              * is untouched (proved by the sibling rails passing on the clean
              * worktree of the landed commit). Measured `git ls-files
              * '*.php' | wc -l` = 1906 on the staged tree, not predicted.
              * Re-pinned 1906→1910 by the device-integration audit lane: adds
              * four first-party PHP files (src/Common/Net/LanEndpointGuard.php,
              * tests/Unit/Common/Net/LanEndpointGuardTest.php,
              * tests/Unit/Dlna/DeviceRegistrySsrfTest.php and
              * tests/Unit/LiveTv/Tuners/HdHomeRun/HdHomeRunDiscoverySsrfTest.php);
              * none names a Request property — the S433/S434 pattern again, only
              * this denominator moves. Measured 1910 from the phpunit red, not
              * predicted.
              * Re-pinned 1910→1911 by the device-lane REWORK-LITE close (the
              * review of d052b488): adds one first-party PHP file
              * (tests/Unit/Dlna/RendererControlClientLanGateTest.php — the
              * executed constructor LAN-gate coverage the Exception 6 citation
              * demanded; the legacy @group network file guards nothing in the
              * default suite). Every other rework test appended into an existing
              * file. Names no Request property; only this denominator moves.
              * Measured 1911 from the phpunit red, not predicted.
              * (Bridge note — da70cfa8 M-1/M-2/M-3 lane moved 1911→1913 with
              * its two new test files, StreamLimitSyntheticSessionBucketTest and
              * MusicScanAdminGateTest, without prose; verified via
              * `git diff --name-status 9e765895..da70cfa8`.)
              * Re-pinned 1913→1916 by the M-4/M-6/L-1/L-2 security lane
              * (2026-09-30): adds three first-party test files — Unit/Server/
              * Integrations/Trakt/SodiumTokenCipherTest.php, Unit/Server/Core/
              * ServersAndJobsAuthGateTest.php and Unit/Server/Core/
              * TraktOAuthFactoryWiringGuardTest.php; all other lane work appended
              * into existing files. Measured 1916 from the phpunit red, not
              * predicted.
              */
    /**
     * Re-pinned 1916→1920 by the L-bundle security-hygiene lane (2026-09-30):
     * −2 first-party files (L-5 deleted the dead-wired HubJwtMiddleware class
     * and its test), +6 new test files (SystemInfoPayloadHygiene,
     * LibraryControllerPathsRedaction, SecurityHeadersCaseInsensitiveGuard,
     * PreRouterFastPathsSyntheticSessionBucket, ChromecastControllerErrorHygiene,
     * WebPortalRouterPathsRedaction). Re-pinned 1920→1921 by the F-08 metadata
     * allowlist lane (+1 test file, MediaItemControllerMetadataMerge). Measured
     * from the phpunit red on the final tree (the scan is filesystem-recursive,
     * so the count is commit-invariant).
     */
    /**
     * Re-pinned 1921→1926 by the NAT-PMP full-RFC-citizenship lane (2026-10-01):
     * +5 first-party files — src/Network/NatPmpMaintenance.php (pure decision
     * core) and src/Network/NatPmpMaintenanceWorker.php (resident listener/timer
     * worker) plus their three test files (NatPmpMaintenanceTest,
     * NatPmpMaintenanceWorkerTest, NatPmpAnnouncementWireTest). The lane touches
     * no Request property; the reads/writes denominators are re-verified from
     * the same run that reddened this pin (they stayed green). Measured 1926
     * from the phpunit red, not predicted.
     * Re-pinned 1926→1927 by the M-5 collections interim admin-gate lane
     * (2026-10-01): +1 file — tests/Unit/Server/Core/CollectionsAdminGateTest.php.
     * Measured from the phpunit red, not predicted.
     * Re-pinned 1938→1941 by the MED-2 room-visibility lane (2026-10-02):
     * +3 test files — Unit WS visibility, Unit REST visibility and the
     * Integration real-DB membership proof. Measured from the phpunit red,
     * not predicted.
     * Re-pinned 1941→1942 by the LiveTV parental-gate lane (2026-10-02):
     * +1 file — tests/Unit/Server/Http/Controllers/LiveTvRecordingParentalGateTest.php.
     * Measured from the phpunit red, not predicted.
      * Re-pinned 1942→1943 by the device-M1 ship-review micro-lane (2026-10-02):
      * +1 file — tests/Unit/Casting/CastingWiringGuardTest.php (the real-DB
      * cross-connection proof joined the EXISTING CastingSessionStoreRealDbTest,
      * so EXPECTED_ADOPTERS stays 65 — per-file census). Measured from the
      * phpunit red, not predicted.
      * Re-pinned 1944→1945 by the collections-ownership lane (2026-10-02):
      * net +1 — +2 new files (tests/Unit/Server/Core/CollectionsOwnerGateTest.php
      * replacing the deleted tests/Unit/Server/Core/CollectionsAdminGateTest.php
      * 1:1, plus the new
      * tests/Integration/Collections/CollectionsOwnershipMigration112RealDbTest.php).
      * Measured from the phpunit red, not predicted.
      * Re-pinned 1945→1951 by the W3 settings-program metadata lane (2026-10-03):
      * net +6 — 2 new src/ files (src/Media/Metadata/MatchConfidencePolicy.php,
      * src/Media/Metadata/MetadataCachePolicy.php) and 4 new tests/Unit/Media/
      * Metadata/ files (MatchConfidencePolicyTest, MetadataCachePolicyTest,
      * MovieMetadataResolverConfidenceTest, MetadataManagerCacheTtlTest). Zero
      * Request-root read/write sites added (metadata services touch no HTTP
      * Request), so EXPECTED_DECLARED_READS/WRITES stay untouched. Measured
      * from the phpunit red, not predicted.
      * Re-pinned 1951→1961 by the F7 auth-method-policy lane (2026-10-03):
      * net +10 — 3 new src/Auth/ files (AuthMethodPolicy.php,
      * AuthMethodLockoutException.php, AuthMethodDisabledException.php) and 7
      * new tests/Unit/ files (Auth/AuthMethodPolicyTest,
      * Auth/AuthManagerAuthMethodGateTest,
      * Auth/WebAuthn/WebAuthnControllerAuthMethodGateTest,
      * Auth/AuthProviderControllerDisableGuardTest,
      * Auth/AuthMethodPolicyWiringGuardTest,
      * Server/Http/Controllers/Admin/AdminSettingsControllerAuthGuardTest,
      * Admin/AuthMethodFlagsReachabilityTest). Measured from the phpunit red
      * (1961), not predicted.
      * Re-pinned 1961→1972 by the W2+W4 discovery/security settings lane
      * (2026-10-03): net +11 — 2 new src/ policy classes
      * (src/Discovery/DiscoveryPolicy.php,
      * src/Server/Http/Middleware/SecurityHeadersPolicy.php), 1 new config/
      * file (config/security.php — the W4 defaults, net-new-file precedent
      * stats.php/dlna.php), and 8 new tests (Unit/Discovery/: DiscoveryPolicy-
      * Test, DiscoveryServerGateTest, DiscoveryPolicyWiringGuardTest;
      * Unit/Server/Http/Middleware/: SecurityHeadersPolicyTest,
      * SecurityHeadersEmissionTest, SecurityHeadersPolicyWiringGuardTest;
      * Unit/Admin/PhaseW2W4SettingsReachabilityTest;
      * Unit/Server/Core/StatsBootstrapSingleSourceTest). Zero Request-root
     * read/write sites added — the emission tests construct Requests only
     * via declared constructor params (S427 shape), so the reads/writes
     * denominators stay untouched. Measured from the phpunit red (1972),
     * not predicted.
     * Re-pinned 1972→1973 by the F7-rework + W3-wiring-guard lane (2026-10-03):
     * net +1 — 1 new tests/Unit/Media/Metadata/ file
     * (MetadataPoliciesWiringGuardTest.php, the W3 settings-policies
     * binding-guard the P2 review demanded). The AuthMethodPolicy staleness
     * fix touched only existing files. Zero Request-root read/write sites
     * added, so EXPECTED_DECLARED_READS/WRITES stay untouched. Measured from
     * the phpunit red (1973), not predicted.
     * Re-pinned 1973→1974 by the v0.51.0 re-vendor lane (2026-10-05):
     * net +1 — the deferred F7 integration proof
     * tests/Integration/Admin/AdminSettingsRealSchemaPutTest.php (real-MySQL
     * PUT admission/bounds/guard/persistence through the newly vendored
     * 84-key schema). Measured from the phpunit red (1974), not predicted.
     * Re-pinned 1974→1976 by the B2 auth-lock lane (2026-10-07):
     * net +2 — the in-transaction re-validation proofs
     * tests/Unit/Server/Http/Controllers/Admin/AdminSettingsControllerAuthLock-
     * Test.php (statement-order/liveness/rollback/zero-lock pins on a
     * recording fake Connection) and
     * tests/Integration/Admin/AdminSettingsAuthLockB2Test.php (real-MySQL
     * sequential double-disable + two-connection FOR UPDATE blocking probe).
     * Measured from the phpunit red (1976), not predicted.
     * Re-pinned 1976→1980 by the B2 provider-parity lane (2026-10-07):
     * net +4 — the shared-protocol extraction
     * src/Auth/AuthMethodGuardUnwiredException.php +
     * src/Auth/AuthMethodGuardCheckFailedException.php (typed protocol
     * failures both guarded surfaces map to their byte-identical 500
     * envelopes), tests/Unit/Server/Http/Controllers/Admin/
     * AdminSettingsProviderLockParityTest.php (statement-order/lock-set/
     * rollback/enable-zero-txn pins on the same recording-fake lens as the
     * admin suite) and tests/Integration/Admin/
     * AdminSettingsProviderLockParityB2Test.php (real-MySQL cross-surface
     * blocking probes in both directions). Measured from the phpunit red
     * (1980), not predicted.
     * Re-pinned 1980→1983 by the SRV-DB remediation lane (2026-10-14):
     * net +3 — tests/Unit/Common/Database/DbRemediationMigrationsTest.php
     * (static guards + R19-09 CREATE-TABLE-collation policy gate over
     * migrations 113–120), tests/Unit/Stats/StatsRetentionSweepTest.php
     * (batched-retention-sweeper harness pins) and
     * tests/Integration/Database/DbRemediationRealDbTest.php (real-MySQL
     * proof of the index/collation migrations and the rewritten query
     * paths). Measured from the phpunit red (1983), not predicted.
     * Re-pinned 1983→1986→1987 by the SRV-HTTP remediation lane (2026-10-14):
     * net +3 — +4 (src/Server/WebSocket/SyncPlay/JoinPasswordThrottle.php,
     * tests/Unit/Server/WebSocket/WebSocketServerReapTeardownTest.php,
     * tests/Unit/Server/WebSocket/WsAccessTokenTypeTest.php,
     * tests/Unit/Server/WebSocket/SyncPlay/JoinPasswordThrottleTest.php) and
     * −1 (src/Server/WebSocket/Workers/SyncPlayWorker.php — the unbound,
     * handshake-auth-less standalone bootstrap retired by R17-05; zero live
     * refs: only a stale comment and an ErrorCodesContractTest whitelist row,
     * both removed in the same commit). Measured from the phpunit red (1986),
     * not predicted. Later SRV-HTTP commits rotate this again from their own
     * measured reds: +1 (tests/Unit/Server/Core/ApplicationIndexBucketsFailClosedTest.php
     * — the R18-01 fail-closed degrade harness), landing 1987.
     * Re-pinned 1987→1989 by the SRV-OPS remediation lane (2026-10-14):
     * net +2 — src/Server/Runtime/ListenEndpoints.php +
     * tests/Unit/Server/Runtime/ListenEndpointsTest.php (R14-06: the
     * listening workers now honor config/env instead of hardcoded binds).
     * Measured from the phpunit red (1989), not predicted.
     * Re-pinned 1989→1990 by the SRV-OPS remediation lane (2026-10-14):
     * net +1 — tests/Unit/Common/Logger/LogEnvironmentKnobsTest.php
     * (R14-09 stdout sink + R3-08 PHLIX_LOG_LEVEL pins).
     * Measured from the phpunit red (1990), not predicted.
     * Re-pinned 1990→1992 by the SRV-OPS remediation lane (2026-10-14):
     * net +2 — src/Config/JobQueuePaths.php +
     * tests/Unit/Config/JobQueuePathsTest.php (R14-14: the five file-backed
     * job queues resolve through one env-tunable resolver, default moved from
     * PrivateTmp-blinded /tmp to repo var/jobs/).
     * Measured from the phpunit red (1992), not predicted.
     * Re-pinned 1992→1979 by the SRV-HYGIENE remediation lane (2026-10-15):
     * net −13 — the R18-07 dead-class sweep deleted 15 verified-dead classes
     * (1994 at lane base, +2 foreign files had landed since the 1992 pin
     * without rotation; HEAD-measured in a clean worktree, not predicted);
     * 1994 − 15 = 1979. Measured from the phpunit red (1979), not predicted.
     * Re-pinned 1979→1978 by the same lane (R18-10): −1 — the
     * src/Server/WebSocket/Events.php compatibility shim, whose sole stated
     * keep-reason (a phpstan excludePaths entry) died with S343. Measured
     * from the phpunit red (1978), not predicted.
     * Re-pinned 1978→1979 by the same lane (R18-16): +1 —
     * tests/Unit/Media/Library/RatingGateIsAdminCompareTest.php, the new
     * loose-compare pin suite. Measured from the phpunit red (1979), not
     * predicted; disk vs git-ls-files reconciled at 1979 = 1979.
     * Re-pinned 1979→1980 by the review-fix lane (2026-10-15): +1 —
     * tests/Unit/Plugins/Installer/HttpInstallerRedirectE2eTest.php, the
     * loopback php -S e2e giving the installer's two-layer redirect defense
     * mutation teeth. Measured from the phpunit red (1980), not predicted.
     * Re-pinned 1980→1981 by the M-SERVER-06 dialect-gate lane (2026-10-29):
     * +1 — tests/Integration/Common/Database/MysqlOnlyIndexDialectGateTest.php,
     * the real-MySQL full-chain fresh-apply / steady-state proof behind the
     * `@phlix-require-mysql` runner gate (README's MariaDB 10.6+ claim vs the
     * MySQL-only 011/050 index statements). Measured from the phpunit red
     * (1981), not predicted.
     * Re-pinned 1981→1982 by the M-SERVER-07 forward-fix (2026-10-29): +1 —
     * tests/Integration/Collections/CollectionItemReAddRealDbTest.php, the
     * real-MySQL sealed-law proof behind the collection-item re-add ODKU
     * (7990e7cc). That file landed without a rotation, so origin CI measured this
     * arm red at its headSha; the denominator is re-read from the phpunit red on
     * this exact tree (1982), not predicted.
     * Re-pinned 1982→1984 by the M-SERVER-08 paging-laws lane (2026-10-29): +2 —
     * tests/Integration/Media/ItemRepositoryPagingLawsRealDbTest.php (real-MySQL
     * tie-walk + 10,001-row ceiling proofs for the getByLibrary siblings) and
     * tests/Unit/Media/Library/ItemRepositoryPagingLawsTest.php (the SQL/bind
     * contract for the two arms the shared venue cannot exercise behaviourally).
     * Measured from the phpunit red (1984), not predicted.
     * Re-pinned 1985→1986 by the M-SERVER-11 installer-env lane (2026-10-29):
     * +1 — tests/Unit/Deploy/SystemdInstallerEnvTest.php, the CON-53-style
     * heredoc/helper pins proving the minimal installer's /etc/phlix/env
     * generates a bootable service (generated JWT_SECRET + real DB_* keys +
     * uninstaller aliases). (The 1984→1985 step arrived with 84e55800 without
     * its own staircase line; left as-is, not reconstructed.) Measured from the
     * phpunit red (1986), not predicted.
     * Re-pinned 1986→1987 by the M-SERVER-15 reload-signal lane (2026-10-29):
     * +1 — tests/Unit/Deploy/SystemdReloadSignalTest.php, the deploy-artifact
     * ExecReload pins (SIGUSR2 = Workerman's graceful reload) + the bash-run
     * phlix_repair_exec_reload legacy-unit proof. Measured from the phpunit
     * red (1987), not predicted.
     * Re-pinned 1987→1988 by the M-SERVER-26 manual-install walkthrough lane
     * (2026-10-29): the +1 file itself landed at 82d9f029 (M-SERVER-21's
     * tests/Unit/Admin/BackupSubsystemReadmeTest.php) WITHOUT a rotation, so
     * origin CI measured this arm red at 82d9f029 AND 8b849b0b (runs
     * 40925852979/40927010576 — sole CI failure each, Tests: 2695/1F); the
     * denominator is re-read from the phpunit red on this exact tree (1988),
     * not predicted. Forward-fix of a foreign lane's missed step, same
     * 7990e7cc precedent rung above.
     * Re-pinned 1988→1989 by the M-SERVER-27 env-bootstrap-parity lane
     * (2026-10-29): +1 — tests/Integration/Common/Database/
     * CliEnvBootstrapParityTest.php, the two-child "(using password:
     * YES|NO)" handshake probe pinning that `bin/phlix migrate` and
     * `scripts/run-migrations.php` bootstrap `/etc/phlix/env` identically.
     * Measured from the phpunit red (1989), not predicted.
     * Re-pinned 1989→1990 by the M-SERVER-25 nginx-asset-location lane at
     * c9ce6184 WITHOUT its own staircase rung (same missed-step pattern as the
     * two rungs above — recorded, not reconstructed, per the 8b849b0b
     * precedent line).
     * Re-pinned 1990→1991 by the M-SERVER-30 auth-method lock-out docs lane
     * (2026-10-29): +1 — tests/Unit/Admin/AuthMethodLockoutReadmeTest.php, the
     * README-claim detector pinning the 422 guard's reason tokens, fallback
     * event and governed keys to the enforcing constants. Measured from the
     * phpunit red (1991), not predicted.
     * Re-pinned 1991→1993 by the M-SERVER-32b smart-playlist phantom-advertise
     * cure (2026-10-29): +2 — tests/Unit/Playlists/SmartPlaylistRegistrationGuardTest.php
     * (this lane: the source-scan pin that /api/v1/smart-playlists stays unrouted
     * and undocumented-as-served) and tests/Unit/Server/WebSocket/WsHandshakeLivenessParityTest.php
     * (the M35 ws-liveness rider, which rode 8b34959b without its own rung —
     * recorded, not reconstructed, per the 8b849b0b precedent). Measured from the
     * phpunit red (1993), not predicted.
     * Re-pinned 1993→1994 by the M-SERVER-33 reset-password recovery docs lane
     * (2026-10-29): +1 — tests/Unit/Admin/PasswordResetRecoveryReadmeTest.php, the
     * README-claim detector pinning the force-change-and-revoke endpoint row, the
     * CLI latch caveat and the two-step recovery story to the enforcing code
     * (exception class + latch column derived at runtime). Measured from the
     * phpunit red (1994), not predicted.
     * Re-pinned 1994→1995 by the M-SERVER-38 bounded-artifact-fetch lane
     * (2026-10-29): +1 — tests/Unit/Plugins/Installer/HttpInstallerBoundedDownloadTest.php,
     * the live `php -S` fixture suite pinning the installer's 64 MiB byte budget,
     * the declared-length pre-check and the named 30 s fetch timeout. Measured
     * from the phpunit red (1995), not predicted.
     * Re-pinned 1995→1996 by the M-SERVER-37 bounded-refresh-registry cure
     * (2026-10-29): +1 — tests/Unit/Server/Integrations/Trakt/TraktApiRefreshSingleFlightTest.php,
     * the eviction/cap/bounded-wait/takeover pins plus the two single-flight
     * invariant pins for TraktApi::refreshAfterAuthFailure()'s registry.
     * Measured from the phpunit red (1996), not predicted.
     * Re-pinned 1996→1997 by the M-SERVER-40 legacy-redirect query-carry lane
     * (2026-10-29): +1 — tests/Unit/Server/Workerman/HttpHandlerLegacyRedirectTest.php,
     * pinning the auth error/notice chain (and every sibling legacy page redirect)
     * to carry its incoming query into the /app target. Measured from the phpunit
     * red (1997), not predicted.
     * Re-pinned 1997→1998 by the M-SERVER-45 trusted-proxy restart-class lane
     * (2026-10-29): +1 — tests/Unit/Deploy/TrustedProxiesReadmeRestartClassTest.php,
     * the README-claim detector pinning the README restart-semantics camps for
     * TRUSTED_PROXIES (exactly one camp, the real freezing mechanism, the
     * REST-per-request vs WS-per-worker-boot disclosure) to the enforcing code.
     * Reads/writes no Request property (touches only README + source text), so
     * every other census denominator is unchanged. Measured from the phpunit
     * red (1997), not predicted.
     * Re-pinned 1998→1999 by the M-SERVER-41 library-path stat-check lane
     * (2026-10-29): +1 — tests/Unit/Server/Http/Controllers/
     * LibraryCreatePathValidationTest.php, pinning the create entry point's
     * reject-before-any-write envelope (bogus/non-string/mixed paths → 400
     * invalid_request, manager and job queue never()) and the valid-directory
     * 201. Measured from the phpunit red (1999), not predicted. (The line's
     * original "create choke" wording was cured to truth by the M-SERVER-41r2
     * lane — r1 review proved the sole-choke claim false; see below.)
     * Re-pinned 1999→2000 by the M-SERVER-39f folder-watcher single-
     * materialization lane (2026-10-29): +1 — tests/Unit/Media/Library/
     * FolderWatcherChecksumTest.php (the byte-preserved-digest pin, the
     * structural streams-instead-of-concatenating pin, and the watch-cap
     * fail-loud + boundary + shipped-default pins). Reads/writes no Request
     * property (tmp-dir filesystem fixtures + reflection on FolderWatcher
     * only), so every other census denominator is unchanged. Measured from
     * the phpunit red (2000), not predicted.
     * Re-pinned 2000→2001 by the M-SERVER-41r2 update-PUT path-validation
     * lane (2026-10-30): +1 — tests/Unit/Server/Http/Controllers/
     * LibraryUpdatePathValidationTest.php, pinning the update entry point's
     * same reject-before-any-write envelope (bogus/file/non-string/empty-
     * list/non-array paths → 400 invalid_request, updateLibrary never()) and
     * the valid-list 200 + paths-absent 200 behavior guards. The validation
     * itself moved into the shared LibraryController helper — a method
     * extraction inside one file, zero new src files. Measured from the
     * phpunit red (2001) on the rebased tree, not predicted.
     * Re-pinned 2001→2003 by the W-min97 / M-SERVER-34 env-parsing lane
     * (2026-10-30): +2 — src/Common/Env/EnvConfig.php (the shared typed env
     * reader curing the `getenv(X) ?:` "0"-swallow trap on the numeric/string
     * config knobs) and tests/Unit/Common/Env/EnvConfigTest.php (13 pins, the
     * "0"-survival cure first). Reads/writes no Request property (pure getenv
     * wrapper + unit test), so every other census denominator is unchanged.
     * Measured from the phpunit red (2003), not predicted.
     * Re-pinned 2003→2004 by the W-min98 / M-SERVER-52 router-405 lane
     * (2026-10-30): +1 — tests/Unit/Server/Http/RouterMethodNotAllowedTest.php
     * (the 405/Allow semantics for existing-path wrong-method misses, the
     * 404-boundary pins for never-registered paths, and the head-framing arm).
     * Measured from the phpunit red (2004), not predicted.
     * Re-pinned 2005→2006 by the W-min100 / M-SERVER-20 materialized-year
     * lane (2026-10-30): +1 — tests/Integration/Media/MediaItemsYearSort
     * Migration121RealDbTest.php (real-MySQL apply/derive/replay/hostile-write
     * pins for migration 121's year_sort column). Migration 121 itself is a
     * .sql file (outside the PHP census); the repository and unit-test edits
     * are in-place. Reads/writes no Request property, so every other census
     * denominator is unchanged. Measured from the phpunit red (2006), not
     * predicted.
     * Re-pinned 2006→2007 by the W-min100 / M-SERVER-80 marker-ownership
     * lane (2026-10-30): +1 — tests/Unit/Server/Http/Controllers/
     * MediaMarkerOwnershipTest.php (the four deleteMarker ownership arms:
     * owner deletes, foreign-owned 403, the closed NULL-owner-for-non-admin
     * arm at 403 with exact copy, and the active-admin curation arm; a real
     * MarkerService over the mocked Connection so the DELETE bind is the
     * assertion). Reads/writes no Request property, so every other census
     * denominator is unchanged. Measured from the phpunit red (2007), not
     * predicted.
     * Re-pinned 2007→2008 by the W-min100 / M-SERVER-84 PageLimit-consolida-
     * tion lane (2026-10-30): +1 — tests/Unit/Common/Http/PageLimitSitesTest
     * .php (the three book/audiobook listing endpoints' limit/offset coercion
     * riding PageLimit::clamp/clampOffset byte-identically + the coerce-is-
     * the-parse-half-of-clamp table). Request-side: it and the two new
     * QuickConnect pins seed $request->query → see EXPECTED_DECLARED_WRITES
     * (+3) in the same commit. Measured from the phpunit red (2008), not
     * predicted.
     * Re-pinned 2008→2009 by the W-min100 / M-SERVER-77 ffmpeg-argv-boundary
     * lane (2026-10-30): +1 — tests/Unit/Media/Transcoding/FfmpegRunnerArgv
     * BoundaryTest.php (per-slot rejection arms for the segment_params strings
     * spliced unescaped into the ffmpeg command — codec/preset/bitrate/
     * pix_fmt/profile/level/tone_map_filter — plus the acceptance arms proving
     * the legitimate producer domains pass verbatim). Reads/writes no Request
     * property, so every other census denominator is unchanged. Measured from
     * the phpunit red (2009), not predicted.
     * Re-pinned 2009→2010 by the W-min101 / M-SERVER-50 early-exit-decora-
     * tion lane (2026-10-30): +1 — tests/Unit/Server/Workerman/HttpHandler
     * FastPathDecorationTest.php (static-file, CSRF-403 and pre-router
     * fast-path replies all carrying the shared SecurityHeaders/CorsManager
     * value sets, with the no-allowlist and dispatched-control arms proving
     * the decoration adds nothing it should not). Drives raw Workerman
     * requests through __invoke(); writes no Request property directly, so
     * every other census denominator is unchanged. Measured from the
     * phpunit red (2010), not predicted.
     * Re-pinned 2010→2013 by the W-min101 / M-SERVER-54(a) embedded-VTT-
     * cache lane (2026-10-30): +3 — src/Media/Subtitles/EmbeddedSubtitleCache
     * .php (persisted extraction store, fingerprint-keyed layout mirroring
     * SubtitleStorage's per-item jail), tests/Unit/Media/Subtitles/
     * EmbeddedSubtitleCacheTest.php (layout/sanitisation/jail/best-effort
     * arms) and tests/Unit/Common/Container/Providers/EmbeddedSubtitleCache
     * WiringTest.php (container-root + singleton-identity pins). The
     * controller gains a required collaborator but reads/writes no Request
     * property, so every other census denominator is unchanged. Measured
     * from the phpunit red (2013), not predicted.
     * Re-pinned 2013→2014 by the W-min102 / M-SERVER-21 create()-atomicity
     * lane (2026-10-30): +1 — tests/Integration/Media/Library/
     * MediaItemCreateAtomicityRealDbTest.php (real-MySQL rollback-propagation,
     * duplicate-path race-reuse and non-duplicate-surfacing proofs). The
     * txn wrap and 1062 narrowing add no files to src and touch no Request
     * property, so every other census denominator is unchanged. Measured
     * from the phpunit red (2014), not predicted.
     * Re-pinned 2014→2015 by the W-min102 / M-SERVER-22 collections-FK lane
     * (2026-10-30): +1 — tests/Integration/Media/
     * CollectionsForeignKeysMigration122RealDbTest.php (prune-converge,
     * cascade-delivery, 1452-rejection and replay-no-op proofs over migration
     * 122; the .sql file itself is inert to the PHP census). Measured from
     * the phpunit red (2015), not predicted.
     * Re-pinned 2015→2017 by the W-min103 / M-SERVER-08 upload-wording SSOT
     * lane (2026-10-30): +2 — src/Common/Http/UploadErrorMessages.php (the
     * SSOT itself) and tests/Unit/Common/Http/UploadErrorMessagesTest.php
     * (arm table + UPLOAD_ERR_OK defensive pin). The two controllers only
     * swap private tables for the shared call; no new Request sites.
     * Measured from the phpunit red (2017), not predicted.
     * Re-pinned 2017→2019 by the W-min103 / M-SERVER-87 error-pages lane
     * (2026-10-30): +2 — src/Server/Http/ErrorPages.php (the full-document
     * 404/500/503 SSOT replacing bare fragments at 9 sites) and tests/Unit/
     * Server/Http/ErrorPagesTest.php (document chrome, visitor-first copy,
     * status codes and the no-fragment-regression site guard). The rewritten
     * arms read no Request property, so every other census denominator is
     * unchanged. Measured from the phpunit red (2019), not predicted.
     * Re-pinned 2019→2024 by the srv-majors true-miss lane (M-SERVER-01/-02/
     * -03/-04/-31, 2026-10-31): +5 — the five new truth guards tests/Unit/
     * Deploy/InstallerFirstRunProseTest.php, tests/Unit/Auth/
     * PasswordChangeRequiredCopyTest.php, tests/Unit/Admin/
     * NewsletterLinksTruthTest.php, tests/Unit/Server/Http/Middleware/
     * StreamLimitProfileNotFoundEnvelopeTest.php and tests/Unit/Session/
     * SyncPlay/PositionToleranceReadmeTruthTest.php. Zero src/ files added
     * (every cure edits an existing file), so no other denominator moves for
     * that reason. Measured from the phpunit red (2024), not predicted.
     * Re-pinned 2024→2025 by the W-min104 cluster (M-SERVER-23, 2026-10-31):
     * +1 — tests/Integration/Collections/CollectionItemsSortIndexMigration
     * 123RealDbTest.php (the real-MySQL filesort-before/index-only-after
     * proof for the collection read rail). The cure itself is a .sql file —
     * inert to this PHP census — and no src/ PHP file or Request-property
     * write changed. Measured from the phpunit red (2025), not predicted.
     * Re-pinned 2025→2026 by the W-min105 cluster (M-SERVER-72, 2026-10-31):
     * +1 — tests/Unit/Config/HubSubdomainAutoClaimTest.php (the env-parsing
     * guard for the stuck-on PHLIX_SUBDOMAIN_AUTO_CLAIM opt-out. The edited
     * config/hub.php was already inside the scan (whole tree minus vendor/
     * and node_modules) at 2025 — an edit, not a new file — so the
     * denominator moves by exactly the one test). Zero Request-property writes; the writes
     * denominator holds. Measured from the phpunit red (2026), not predicted.
     * Re-pinned 2026→2027 by the W-min105 cluster (M-SERVER-51, 2026-10-31):
     * +1 — tests/Unit/Server/Workerman/HttpHandlerStaticGzipTest.php (the
     * gzip-variant pins for serveStatic: negotiated GET body/Vary/immutable
     * survival, HEAD length-parity, and the five decline paths). The edited
     * src/Server/Workerman/HttpHandler.php was already inside the scan; the
     * moves are whole-file only. Zero Request-property writes; the writes
     * denominator holds. Measured from the phpunit red (2027), not predicted.
     * Re-pinned 2027→2028 by the W-min106 cluster (M-SERVER-83, 2026-10-31):
     * +1 — tests/Integration/Auth/UserProfileCreateLockRace83RealDbTest.php
     * (the real-MySQL users-row FOR UPDATE blocking proof, the cap and
     * first-active serialization re-checks, and the settings-leg rollback
     * witness). The edited src/Auth/UserProfileManager.php and src/Auth/
     * AuthManager.php were already inside the scan; no new Request-property
     * reads or writes. Measured from the phpunit red (2028), not predicted.
     *
     * Re-pinned 2028→2029 by the W-min107 cluster (M-SERVER-38, 2026-10-31):
     * +1 — tests/Unit/Config/DatabaseConfigCredentialGuardTest.php (the
     * boot-time production DB-credential warn/gate law of config/database.php,
     * measured red 4 arms at the parent). The edited config/database.php was
     * already inside the scan; the guard reads getenv only — no new
     * Request-property reads or writes. Measured from the phpunit red (2029),
     * not predicted.
     * Re-pinned 2029→2030 by the W-min107 cluster (M-SERVER-86, 2026-10-31):
     * +1 — tests/Unit/Auth/RegisterUsernameLawsTest.php (the character-count +
     * trim register gate; measured red 4 arms at the parent). The edited
     * AuthManager.php and LibraryController.php were already inside the scan;
     * the guards read no new Request properties. Measured from the phpunit
     * red (2030), not predicted.
     * Re-pinned 2030→2031 by the W-min108 cluster (M-SERVER-06, 2026-11-01):
     * +1 — tests/Unit/Auth/WebAuthn/WebAuthnControllerFailureCopyTest.php
     * (the four ceremony arms' user-safe copy + error_log pins; measured red
     * 5 arms at the parent). The edited WebAuthnController.php was already
     * inside the scan; the cure adds no Request reads. Measured from the
     * phpunit red (2031), not predicted.
     * Re-pinned 2031→2032 by the W-min108 cluster (M-SERVER-48, 2026-11-01):
     * +1 — tests/Unit/Server/Http/Controllers/TranscodeFileServerIfRangeTest.php
     * (the RFC 7233 §3.2 pins driving the trait's serveJobFile through an
     * anonymous host; measured red 3 stale arms at the parent). The edited
     * TranscodeFileServer.php + PreRouterFastPaths.php were already inside the
     * scan. Measured from the phpunit red (2032), not predicted.
     * Re-pinned 2032→2033 by the W-min108 cluster (M-SERVER-39, 2026-11-01):
     * +1 — tests/Unit/Plugins/Oidc/IdTokenValidatorKidRefetchTest.php (the
     * kid-miss throttled-refetch pins: forced bypass, throttle window,
     * adopt-only-when-present rotation recovery, absent-kid control). Reads
     * and writes denominators unchanged (the harness drives the OIDC HTTP
     * client seam, never Request members). Measured from the phpunit red
     * (2033), not predicted.
     * Re-pinned 2033→2034 by the W-min108 cluster (M-SERVER-81, 2026-11-01):
     * +1 — tests/Unit/LiveTv/RecorderStartGuardTest.php (recording-start
     * stream-guard pins: file-scheme / metadata / loopback refusals under
     * both modes, the strict-only private-literal refusal, two spawn
     * controls). Zero Request-member reads or writes — the harness drives
     * Connection/Logger mocks plus the launchDetached seam. Measured from
     * the phpunit red (2034), not predicted.
     * Re-pinned 2034→2035 by the W-min108 cluster (M-SERVER-78, 2026-11-01):
     * +1 — tests/Unit/Plugins/Ldap/LdapAdminControllerPlaintextWarnTest.php
     * (the plaintext-save warn pins: two measured refusals of silence +
     * three envelope/store controls). Measured from the phpunit red (2035),
     * not predicted.
     * Re-pinned 2035→2036 by the W-min109 cluster (M-SERVER-85, 2026-11-01):
     * +1 — tests/Unit/Session/SessionManagerCleanupCountTest.php (the sweep
     * two-phase pins: the DELETE rides the harvested ids, the DB-clock cutoff
     * is evaluated once, an empty harvest issues no DELETE). The harness
     * mocks the Connection and touches no Request members — reads and writes
     * denominators held. Measured from the phpunit red (2036), not predicted.
     * Re-pinned 2036→2038 by the W-min109 cluster (M-SERVER-33 + M-SERVER-40,
     * 2026-11-01): +2 — tests/Unit/Server/WebPortal/ViteAssetsMemoTest.php and
     * tests/Unit/Server/Http/Middleware/CorsManagerFromEnvMemoTest.php (the
     * per-worker memoization pins: fingerprint hold/bust + reset seam; env-key
     * identity reuse, cold-parse-on-change, reset seam). Measured from the
     * phpunit red (2038), not predicted.
     * Re-pinned 2038→2039 by server rider wave A (R-SERVER-19, 2026-10-31):
     * +1 — tests/Integration/Media/SmartRulesRatingRangeRealDbTest.php (the
     * real-MySQL proof that a rating_range rule RUNS: aggregate predicates
     * moved from WHERE (MySQL 1111 at the parent, measured) to HAVING after
     * the per-item GROUP BY, bindings in clause order). Measured from the
     * phpunit red (2039), not predicted.
     * Re-pinned 2039→2040 by server rider wave A (R-SERVER-11, 2026-10-31):
     * +1 — tests/Unit/Support/LicenseHeaderGuardTest.php (the executable
     * form of M44's "one truth" claim: every @license tag must equal the
     * license of its nearest ancestor manifest; the 13 surviving MIT
     * carriers are flipped in the same commit and the guard is
     * mutation-proven red on a planted relapse). Measured from the phpunit
     * red (2040), not predicted.
     * Re-pinned 2040→2041 by the playjump anchor-advance cure (2026-11-02):
     * +1 — tests/Unit/Session/SyncPlay/SyncPlayAnchorAdvanceEchoTest.php (the
     * red-first rubber-band pin: echoes carry anchor + whole-second advance
     * while playing, raw anchor paused/stopped, [0, duration] clamp, rate
     * respected, anchor stamp rides serialize/deserialize). Measured from the
     * phpunit red (2041), not predicted.
     * Re-pinned 2041→2042 by the INCIDENT playjump arbitration cure
     * (2026-11-02): +2 — tests/Unit/Session/SyncPlay/
     * GroupStateAnchorAdvanceTest.php and tests/Unit/Session/SyncPlay/
     * SyncPlayEchoAdvanceTest.php (pure projection units + the clock-seam
     * manager rail asserting the echo delta advances exactly with the
     * injected tick — the rubber-band red-pin); −1 — the superseded
     * duplicate-lane tests/Unit/Session/SyncPlay/
     * SyncPlayAnchorAdvanceEchoTest.php (whole-second quantization rejected
     * by arbitration; forensics archived outside the tree). Measured from
     * the phpunit red (2042), not predicted.
     */
    // M-SERVER-05 (+1 file = AdminSettingsControllerErrorEnvelopeTest.php).
    // +1 (+2 total) 2042→2044: this review-lane chain added
    // SecurityHeadersCspWebSocketTest.php (commit 14156288) and
    // GrantListCensusTest.php (commit 213850ca) without rotating the pin in
    // those commits (their authors' miss, disclosed); rotated HERE from the
    // measured red (2044), never predicted — the S431 forward-fix precedent.
    // +1 2044→2045: commit fd490c07 (M17 review lane) added
    // tests/Unit/Auth/RegisterDuplicateKeyRaceTest.php without rotating the pin
    // (its author's miss, disclosed); rotated HERE in the M28 batch from the
    // measured red (2045), never predicted — the S431 forward-fix precedent.
    // -2 2045→2043: this batch (review minor 56) deleted the dead QueryBuilder
    // (src/Common/Database/QueryBuilder.php) and its own-test file — zero
    // production instantiations repo-wide at removal time. Measured from the
    // red, per the S431 forward-fix precedent.
    // +3 2043→2046: the deferred-items lane (review minor #15) added
    // src/Server/Runtime/BootIdentity.php + tests/Unit/Server/Runtime/
    // BootIdentityTest.php + tests/Unit/Session/SyncPlay/
    // SyncPlayBridgeOwnerStampTest.php. Measured from the phpunit red (2046),
    // not predicted — the S431 forward-fix precedent.
    // +1 2046→2047: this cure added tests/Integration/Admin/
    // NewsletterQueueDedupMigration125RealDbTest.php (migration-125 survivor
    // precedence, review major-1). Measured from the phpunit red (2047).
    // +1 2047→2048: this cure added tests/Integration/Auth/
    // AdminPasswordHandoffRealDbTest.php (hash-once proof for the
    // AdminUserController double-hash CRITICAL, review server__srphp).
    // Measured from the phpunit red (2048), not predicted.
    // +1 2048→2049: this cure added tests/Unit/Admin/
    // NewsletterGrammarTruthTest.php (newsletter HTML-leg singular guard,
    // review server__copywriter SRV-M1). Measured from the phpunit red
    // (2049), not predicted.
    // +1 2049→2050: this cure added tests/Unit/Server/Core/
    // CollectionRoutesReadmeCitesTest.php (README collection-route cite
    // tripwire, review server__docmaint SRV-M2). Measured from the phpunit
    // red (2050), not predicted.
    // +1 2050→2051: this cure added tests/Unit/Session/SyncPlay/
    // SyncPlayDispatchErrorContainmentTest.php (R17-03 wire-containment pin
    // for the dispatch catch-all, review server__secnet SRV-M21). Measured
    // from the phpunit red (2051), not predicted.
    // +4 2051→2055: four first-party files joined the tree without the
    // same-commit rotation this pin demands (disclosed owed landings;
    // per-commit deltas measured by re-running this scan at each tip): +1
    // 2051→2052 tests/Unit/Auth/AuthManagerLatchGateTest.php (d8c834d5,
    // review server__pm), +1 2052→2053 tests/Unit/Server/WebPortal/
    // WebPortalRouterWatchHistoryGetTest.php (a86e0999, review
    // xrepo__server-ui), +1 2053→2054 tests/Unit/Server/Core/
    // ServerSelfDetailTest.php (8bb435cf, review xrepo__server-ui), +1
    // 2054→2055 this cure adds tests/Unit/Platform/
    // WorkermanVersionRequirementTruthTest.php (README Workerman version
    // truth pin, review server__devops SRV-m18). Measured from the phpunit
    // red (2055), not predicted.
    // +1 2055→2056 landed unrotated with 0acd8194 (disclosed owed landing,
    // same precedent as the a86e0999 reads row above): the SRV-M3 pin test
    // tests/Unit/Platform/ArchitectureTreeCoversSrcSubsystemsTest.php joined
    // the tree; this rotation carries it. Measured from the phpunit red
    // (2056), not predicted.
    // +1 2056→2057: this rework adds tests/Unit/Auth/
    // MintSeamLawTripwireTest.php (token-site enumeration pin of the
    // must-change-password mint law, SRV-M18 rework, review server__pm).
    // Measured from the phpunit red (2057), not predicted.
    // +1 2057→2058: this cure adds tests/Unit/Collections/
    // CollectionManagerSmartEdgeTest.php (SRV-M19 smart-edge oracle pin,
    // review server__pm). Measured from the phpunit red (2058), not
    // predicted.
    // +1 2058→2059: the SRV-M20 sibling adds tests/Unit/Webhooks/
    // WebhookServiceSsrfTest.php (delivery SSRF re-validation pin, review
    // server__secaudit), completing the staircase this pair measured red at
    // 2059.
    // +1 2059→2060: the SRV-M12 cure adds tests/Unit/Auth/
    // UserRowWireRedactionTest.php (admin user-list wire-redaction pins + the
    // single-source SECRET-set tripwire, review server__dba); measured from the
    // phpunit red (2060), not predicted.
    // +1 2060→2061: this parity lane adds tests/Unit/Webhooks/Plugins/
    // NotificationPluginSsrfParityTest.php (family-wide moment-of-use egress
    // guard, review server__secaudit); measured from the phpunit red in a clean
    // worktree (2061), not predicted.
    // +1 2061→2062: SRV-M17 adds tests/Unit/Server/Http/Controllers/
    // PasswordChangeRequiredHttpBoundaryTest.php (every served leg of the
    // account hold answers its 403, review server__pm); measured from the
    // clean-tip count (2061) plus this file, not predicted.
    // +1 2062→2063: SRV-M9 adds tests/Unit/Session/SyncPlay/
    // SyncPlayStaleTeardownTest.php (stale-sweep reverse-index + durable-row
    // teardown, review server__asphp); measured from the clean-tip red (2063)
    // plus this diff, not predicted.
    // +1 2063→2064: the U1 rework adds tests/Unit/Webhooks/Plugins/
    // NotificationPluginEgressRedirectTest.php (live loopback 302 fixture: the
    // guarded egress never follows a redirect, review server__secaudit);
    // measured from the rebased-tip count (2063) plus this file, not predicted.
    // +1 2064→2065: SRV-m42 adds tests/Unit/Auth/UserFacingErrorCopyTest.php
    // (retired-jargon copy tripwire over UserRepository/AuthManager/
    // SyncPlayManager, review server__copywriter); measured from the phpunit
    // red (2065) at tip 61e3a662, not predicted.
    // +1 2065→2066: the catalog egress-law alignment adds tests/Unit/Plugins/
    // Catalog/PluginCatalogEgressRedirectTest.php (live loopback 302 fixture
    // over PluginCatalogService's three transports, EGRESS_TRANSPORT_LAW /
    // 4187ff14 family); measured from the phpunit red (2066) at tip 10a82683.
    // +1 2066→2067: SRV-M22 adds tests/Unit/Server/Http/Controllers/
    // HubEnrollmentRefusalEnvelopeTest.php (flat {error, code} envelope pins
    // over the hub-enrollment refusal legs, review server__secnet); measured
    // from the phpunit red (2067) at tip b815e7d4, not predicted.
    // +4 2067→2071: the segment-cache lane (C5) adds src/Media/Transcoding/
    // SegmentCacheDirectory.php plus tests/Unit/Media/Transcoding/
    // SegmentCacheDirectoryTest.php, tests/Unit/Config/SegmentCacheDirConfigTest.php
    // and tests/Unit/Media/Transcoding/TranscodeManagerPersistentCacheBudgetTest.php;
    // DISCLOSED LATE ROTATION — the C5 commit (ac28d353) shipped without stepping
    // this denominator; the drift surfaced as the battery red (2072) below.
    // +1 2071→2072: C6 adds tests/Unit/Media/Transcoding/
    // TranscodeManagerPrewarmTest.php; 2072 measured from the phpunit battery red,
    // not predicted.
    // +2 2072-2074: the F-1 relay TLS-handshake drive adds
    // src/Hub/TlsRelayConnection.php plus its red-first drive test
    // tests/Unit/Hub/TlsRelayConnectionTest.php; 2074 measured from the phpunit
    // battery red at tip 622bdbc9, not predicted.
    // +1 2074→2075: the dev-hop lane adds tests/Unit/Plugins/Installer/
    // HttpInstallerGitHubHopTest.php (GitHub archive→codeload vetted-hop
    // predicate table; dev-channel install cure); 2075 measured from the phpunit
    // red in CI run 42160212024 and reproduced locally, not predicted.
    // DISCLOSED LATE ROTATION — the adding commit (45922861) shipped without
    // stepping this denominator; the drift surfaced as that run's single red.
    // +1 2075→2076: the hwaccel probe-selection lane adds
    // tests/Unit/Media/Transcoding/Hwaccel/VendorProbe/
    // HwaccelVendorProbeEncoderSelectionTest.php (codec-correct encoder maps
    // for the *_vaapi/*_qsv/*_amf/*_v4l2m2m/*_videotoolbox families — the
    // alphabetical `-encoders` list made av1_* the positional first match);
    // 2076 measured from the phpunit red at local tip 73a98001, not predicted.
    // DISCLOSED LATE ROTATION — the adding commit (73a98001) shipped without
    // stepping this denominator; the drift surfaced as this lane's battery red.
    // +1 2076→2077: Fix 3 (playback-lag) adds tests/Unit/Media/Transcoding/
    // TranscodeManagerAudioGroupPlaylistTest.php (self-describing video-rung
    // media playlists: multi-audio `-an` rungs carried ZERO #EXT-X-MEDIA
    // announcements outside the master, so a client loading a rung directly
    // played silent); 2077 measured from the phpunit red at local tip
    // 11e22571, not predicted.
    // +1 2077→2078: the probe-hygiene commit adds src/Media/Transcoding/
    // Hwaccel/VendorProbe/CodecEncoderMapping.php (the five vendor probes'
    // byte-identical mapEncodersByCodec() extracted to one trait, plus the
    // codec-correct primary-codec selector that the display-only `decoder:`
    // field now shares with `encoder:`); 2078 measured from the phpunit red,
    // not predicted.
    // +1 2078→2079: Fix A′′′ adds tests/Unit/Media/Transcoding/
    // TranscodeManagerStalePartTempPurgeTest.php (orphaned .part temps after
    // group-TERM aborts pinned out of the in-flight cap, prewarm budget and
    // cross-worker dedup snapshot once their age passes the wrapper-timeout
    // death bound); 2079 measured from the phpunit red, not predicted.
    // -12 2079→2067: the newsletter S340 sweep, the named-service 503 copy,
    // and the webhook notification-plugin family retirement together move
    // the tree +4 (src/Admin/NewsletterSchedule.php, tests/Unit/Admin/
    // NewsletterScheduleTest.php, tests/Unit/Server/WebPortal/
    // WebPortalRouterUnwiredServiceCopyTest.php, tests/Unit/Webhooks/
    // NotificationPluginFamilyRetirementTest.php) and -16 (the eight
    // Phlix\Webhooks\Plugins classes, config/notifications.php — the file
    // walker counts it, proven by this exact arithmetic — and the seven
    // family-only test files); 2067 measured from the phpunit red, not
    // predicted.
    // -8 2067→2059: SH-008/SH-009 zero-production-reference hygiene sweep —
    // four orphan classes (src/Auth/WebAuthnProvider.php, src/Common/Events/
    // StructuredLoggerPsrAdapter.php, src/LiveTv/ComskipPostProcessor.php,
    // src/Media/Metadata/FanartProvider.php) deleted with the four owning
    // test files in the same commit (ProviderFailureLoggingTest survives,
    // its Fanart section removed with the class it pinned); 2059 measured
    // from the phpunit red, not predicted.
    // +1 2059→2060: SH-011/SH-015 add tests/Unit/Admin/
    // NewsletterEmailCompositionTest.php (the mail() wire-composition law:
    // no untrusted string may break header framing, and the generator's
    // plain-text copy now rides a real multipart/alternative to the
    // recipient); 2060 measured from the phpunit red, not predicted.
    // +3 2060→2063: w17L3 adds tests/Unit/Auth/AuthManagerAccountRateLimitTest.php
    // (SH-017 per-account login budget), tests/Unit/Hub/
    // Ed25519KeyManagerResolveKeyPathTest.php (SH-019 key-path resolution
    // precedence + *.pem extinction pin) and tests/Unit/Media/Transcoding/
    // TranscodeJobSchemaTruthTest.php (SH-022 dead-schema tripwires);
    // 2063 measured from the phpunit red, not predicted.
    // +1 2063→2064: w17L3-round2 adds tests/Unit/Docker/
    // DockerDurabilityEnvPinsTest.php (SH-024 enforcement pins: the durability
    // ENV/start_period legs must be asserted in the shipped Dockerfiles,
    // compose examples and helm ConfigMap — the DD review measured the
    // revert-all at zero genuine convictions before this file existed);
    // 2064 measured from the phpunit red, not predicted.
    // +1 2064→2065: w18L1 adds tests/Unit/Deploy/
    // HubChartPlaceholderSecretGuardTest.php (SH-027: the phlix-hub chart's
    // placeholder-secret refusal pinned at source-text level — no helm
    // binary in the runner — plus the dirty-list parity leg against the
    // server chart and the README argv/truth pins);
    // 2065 measured from the phpunit red, not predicted.
    // +4 2065→2069: w28L1 (CP-002/CP-003 cookie dual-emit) adds
    // src/Auth/CookiePolicy.php (custody/scheme/master-switch policy),
    // tests/Unit/Auth/CookiePolicyTest.php, tests/Unit/Auth/
    // CookiePolicyWiringGuardTest.php and tests/Unit/Server/Http/Controllers/
    // CookieDualEmitTest.php (the §7 browser/device/scheme matrix);
    // 2069 measured from the phpunit red, not predicted.
    // +1 2069→2070: w18L1-round2 adds tests/Unit/Server/Runtime/
    // HttpWorkerQuotaWiringTest.php (SH-025 start.php wiring enforcement:
    // the DD review EXECUTED reverting the detectCpuQuotaCores() argument at
    // zero battery convictions — this pin is the missing enforcement leg);
    // 2070 measured from the phpunit red, not predicted.
    // +1 2070→2071: w20L2 adds tests/Unit/Auth/
    // CookiePolicyProductionInsecureWarnTest.php (SH-033: the warn-once
    // production gate on the insecure-cookie opt-out, latch test seam
    // included); 2071 measured from the phpunit red, not predicted.
    // +2 2071→2073: w21L5 adds tests/Unit/Server/WebPortal/
    // SharedUiSocketSeamTest.php (LW-077-a PHLIX_WS_URL/PHLIX_WS_PATH seam:
    // hub-mirrored grammars, fail-soft arms, shell-level injection and the
    // CSP extra-source same-host rule) and tests/Unit/Auth/
    // JwtClaimsServerHalfTest.php (LW-079-a validateClaims DTO view: both
    // token types, verification-first unforged arms, the aud-unchanged-at-
    // mint pin); 2073 measured from the phpunit red, not predicted.
    // +1 2073→2074: w22L2 SH-003 adds tests/Unit/Server/Http/Controllers/
    // Admin/ExceptionMessageContainmentTest.php (raw-exception-copy containment:
    // sentinel-driven legs for the unit-reachable admin 5xx arms, token-walked
    // structural leg over the nine cured classes, per-class generic-copy pins);
    // 2074 measured from the phpunit red, not predicted.
    // +2 2074→2076: w22L2 SH-007 adds src/Network/LocalAddressProbe.php (the
    // consolidated interface-scan/coroutine-probe/blocking-fallback family,
    // fork site of record in ForkInventoryGuardTest) and tests/Unit/Network/
    // LocalAddressProbeTest.php (edge-shape table, delegate-parity and
    // measured allow-list pins); 2076 measured from the phpunit red, not
    // predicted.
    // +2 2076→2078: w22L2 SH-023 adds tests/Unit/Media/Library/
    // ItemRepositorySearchCountTest.php (three-leg union-count parity: mode
    // decision, failure ladder, no-LIMIT structural pin) and tests/Unit/
    // Server/WebPortal/WebPortalRouterSearchTotalTest.php (library total
    // flows through the handler, key-set law, by-marker clamp-on-read era);
    // 2078 measured from the phpunit red, not predicted.
    // +2 2078→2080: w22L2 SH-041 adds src/Server/Http/Controllers/
    // ControllerCopy.php (the in-scope copy SSOT: segment-status vocabulary +
    // the hub-enrolment sentence lifted from its three verbatim copies) and
    // tests/Unit/Server/Http/Controllers/ControllerCopySweepTest.php (wire
    // byte-identity of every const, family-sentence sweeps, measured
    // allow-lists); 2080 measured from the phpunit red, not predicted.
    // +1 2084→2085: w30L1 CP-007 adds tests/Unit/Server/WebSocket/
    // WsQueryTokenGateTest.php (the PHLIX_WS_QUERY_TOKEN gate harness: real
    // parsed upgrade Requests over a temp stream-handler logger — query-carrier
    // telemetry/rejection redaction legs, bearer/cookie byte-identity under
    // both dispositions, fail-open parse table, config-surface env seam);
    // 2085 measured from the phpunit red, not predicted.
    // +3 2085→2088: w31L1 CP-008 adds tests/Support/ws-cookie-handshake-server.php
    // (the proc_open'd production WebSocketServer harness), tests/Integration/
    // Server/WebSocket/CookieWsHandshakeRealSocketTest.php (the REAL two-socket
    // carrier matrix: bearer > admitted-cookie > query over the wire, Origin-gate
    // fail-closed, marker-echo-on-accepted-carrier-only, CP-007 gate postures,
    // redacted-logging on real rejection paths) and tests/Unit/Server/Http/
    // CsrfMatrixTest.php (the dispatch-layer verb×carrier×Origin belt matrix
    // incl the Sec-Fetch belt and both parse-false convictions, byte-exact
    // shared 403 envelope); 2088 measured from the phpunit red, not predicted.
    // +2 2088→2090: the 2026-11-10 off-kit owner ruling wires the shared-
    // schema admin row auth.ws_query_token into the WS query-carrier gate as
    // tier 2 of a single SSOT resolver (env > admin row > PHASE B deny) —
    // src/Server/WebSocket/QueryTokenGatePolicy.php joins the tree with its
    // conviction cohort tests/Unit/Server/WebSocket/
    // WsQueryTokenAdminControlTest.php; 2090 measured from the phpunit red.
    // +1 2090→2091: CP-029 (D-1a session-family revocation) joins the tree with
    // src/Auth/TokenSessionRepository.php — migration 127's repository; the one
    // first-party file the wave adds, every other touched surface is an edit;
    // 2091 measured from the phpunit red.
    // +3 2091→2094: the CP-029 conviction cohort lands — tests/Unit/Auth/
    // TokenSessionFamilyTest.php (adjudication table, both faces), tests/Unit/
    // Auth/AuthTokenSessionWiringGuardTest.php (the PHP-DI optional-param law,
    // real container) and tests/Integration/Auth/TokenSessionFamilyMigration
    // 127RealDbTest.php (real-MySQL replay + grace-clock proof); the reads/
    // writes denominators re-run untouched (none of the three speaks on a
    // Request root); 2094 measured from the phpunit red.
    // +5 2094→2099: the fix-program tail lands five new first-party PHP files;
    // 2099 measured from the CI phpunit red (undeclared-read leg still green).
    // +7 2099→2106 (minors round): HeaderMap.php plus its test and the minors'
    // test files land; 2106 measured from the phpunit red.
    // +9 2106→2115 (perf/C round 5): the branch's nine new first-party test files
    // (AccessScheduleMemoTest, StreamSessionHeartbeatThrottleTest,
    // QuickConnectApprovalProfileTest, RefreshBoundProfileTest, RatingGateFilterMemoTest,
    // ApplicationScheduleGateTest, TranscodeFileServerCacheTest,
    // PreRouterFastPathsAccessScheduleTest, AccessScheduleNoProfileMemoTest). Measured from the
    // phpunit red at 2115 on the branch tip; no production file was added.
    // +1 2115→2116 (perf/C relay-identity wiring): HubServicesProviderRelayConsumerWiringTest, the
    // container-level pin that the production RelayConsumer receives the RelayIdentityResolver.
    // Measured from the phpunit red at 2116; no production file was added.
    // 2116→2139 (the merge of perf/A, perf/B, perf/C and perf/D onto master, HEAD b1870af9):
    // the merged tree's PHP file count, measured from the phpunit red at 2139 (no per-file breakdown kept here).
    // 2139→2154 (attributed pre-SRV-4 master drift): landed waves grew the tracked set to 2154
    // (`git ls-files '*.php'` measured at the tip this lane started from, 375f7992) without a
    // rotation — the file-count leg was already red at master tip when SRV-4 began.
    // +2 2154→2156 (SRV-4.1): src/Auth/PasswordHasher.php and tests/Unit/Auth/PasswordHasherTest.php
    // join the tree. Pinned to the TRACKED-set count after this commit (a clean CI checkout enumerates
    // exactly this); with concurrent lanes on the shared working tree the disk walk transiently shows
    // their untracked WIP too — that inflation is not baked in here. Reads/writes denominators are NOT
    // rotated by this lane: nothing SRV-4 adds speaks on a Request root, and the +3 writes drift
    // measured at this lane's arrival belongs to the sibling auth/stats waves, not to SRV-4.
    // 2156→2157 (attributed foreign delta, landed after SRV-4.1 commit 1): the SRV-3.1 stats lane
    // (379ea2bf) joined one new tracked file without rotating this pin.
    // +2 2157→2159 (SRV-4.1 part 2): tests/Unit/Auth/PasswordHasherAdoptionTest.php and
    // tests/Unit/Auth/PasswordHasherMintSiteCensusTest.php — the adoption pins and the executable
    // SSOT guard for the mint-site migration and login-path rehash wiring. Pinned to the TRACKED
    // set at this commit (git ls-files '*.php' = 2157 now; +2 mine); foreign untracked WIP on the
    // shared working tree is again excluded. Reads/writes remain the siblings' duty.
    //
    // Staircase continued — measured at 2ce2e981 (SRV-MICRO cure round, review SRV-MICRO-r3 MAJOR).
    // The pin sat at 2159 while ten tracked PHP files landed across five lanes without rotation:
    // +1 be1d607e (SRV-3.2): tests/Unit/Dlna/DeviceRegistryAddressFilterTest.php.
    // +1 30e140e2 (FRAME C-06): tests/Unit/Hub/RelayMessageFramerWireCorpusTest.php.
    // +3 04ad2870 (S-TOKEN): src/Common/Token.php + tests/Unit/Common/TokenMintCensusTest.php +
    //   tests/Unit/Common/TokenTest.php.
    // +1 3b010225 (W4 PREP): tests/Unit/Server/Http/EnvelopeWireCorpusTest.php.
    //   (2159→2165: all pre-existing drift, attributed to those lanes — the suite was already red
    //   2165/514/1301 at 9821f5f6^ where this lane began.)
    // +2 9821f5f6 (SRV-MICRO E-16): src/Common/Time/HttpDate.php +
    //   tests/Unit/Common/Time/HttpDateTest.php — E-16's own owed rotation: the adding commit
    //   shipped without it (the exact silence S431 exists to end; named by the r3 review and
    //   fixed forward here, not reverted).
    // +2 6662fa30 (E-07): src/Media/Metadata/Tmdb/ImageUrl.php + tests/Unit/Media/Metadata/Tmdb/
    //   ImageUrlTest.php.
    // +2 d8ba8d3c (E-17): src/Common/Fs/Mime.php + tests/Unit/Common/Fs/MimePinMatrixTest.php.
    // Pinned to the TRACKED set at this commit: git ls-files '*.php' = 2171 (SRV-MICRO's share is
    // the named +2; the +8 foreign rows are attribution, not absorption — those lanes owed their
    // own rotations and the file itself now says so). SRV-SCRATCHDB is live and will step this
    // again; expected, that lane blesses its own.
    // Reads (512 vs 514 measured) and writes (1274 vs 1306 measured) REMAIN RED and are NOT
    // rotated here: their deltas belong to 04ad2870's Token migration, 651a6bfe's rateLimited
    // seam, and later sibling Request-write work. SRV-MICRO touches zero Request reads/writes in
    // any commit of this lane, so rotating those legs would launder other lanes' censuses.
    //
    // Staircase continued — measured atop c150e3f4 (SRV-ROWMAP, E-09 pilot, commit 1 of 4).
    // +2 c150e3f4 (SRV-SCRATCHDB H-08): tests/Support/Database/UsesScratchDatabase.php +
    //   tests/Unit/Support/UsesScratchDatabaseTest.php — landed without rotating this pin;
    //   attributed, not absorbed (the lane's header above already anticipated its step).
    // +1 (SRV-ROWMAP's own): tests/Unit/Common/Util/RowMapAccessorsTest.php — the E-09
    //   value-coercion convention table joins the corpus.
    // +1 (SRV-ROWMAP commit 2): tests/Unit/Collections/CollectionFromRowByteIdentityTest.php
    //   — the legacy-narrowing oracle pin for Collection::fromRow.
    // +1 (SRV-ROWMAP commit 3): tests/Unit/Webhooks/WebhookRecordsFromRowByteIdentityTest.php
    //   — the trio's legacy-oracle pin.
    // +1 (SRV-ROWMAP commit 4): tests/Unit/Auth/Dto/WatchHistoryRowByteIdentityTest.php
    //   — the scalar-cast family oracle (properties + full wire structure).
    // Pinned to the TRACKED set after this commit: git ls-files '*.php' = 2177. The six
    // untracked src/Common/Process WIP files of the live SRV-PROCESS lane remain excluded
    // (disk inflation, not tracked truth — same discipline as every step above). Reads/writes
    // legs stay RED: SRV-ROWMAP speaks on zero Request roots.
    //
    // Staircase continued -- SRV-ENVELOPES batch 1 (E-10/A-05) atop c50e8bb1 (live master; pin measured at stage time).
    // +2 mine: tests/Unit/Server/Http/InlineErrorEnvelopeAdoptionTest.php -- 25-shape
    //   golden corpus pinning Response::errorPlain byte-identical to the legacy
    //   ->status(N)->json(['error' => X]) renders captured at the pristine base
    //   (register: gates/ENVEL-legacy-bytes-base.txt), plus
    //   InlineErrorEnvelopeExtinctionTest.php -- extinction census: zero inline
    //   half-envelope literals left in the two batch-1 files, exact 56/36 adoption
    //   counts, planted-form canary proving the counter has teeth.
    // Reads/writes legs stay RED and UNROTATED (law, repeated): the 92-site
    // conversion touches zero Request property reads/writes -- every adopted site
    // is a Response-only render, so there is nothing here to launder.
    // Pin: measured tracked set at commit time (git ls-files '*.php' over the
    // staged index; my two new tests are the +2). The 2180->2185 drift rode with
    // siblings' committed walks (3525bfe9 +1, b5ae02f4 +2, c50e8bb1 +1, one from
    // an earlier step's arithmetic) -- named, not absorbed; FILES green on measurement.
    //
    // Staircase continued -- SRV-STOREFAMILIES (D-10 job-store fold, commit 1 of 3).
    // +1 mine: tests/Unit/Media/Support/JsonJobStoreFormatTest.php -- the pre-fold
    //   byte-grammar pins for the Similarity/Collection/MetadataWrite clone trio
    //   (payload lines, LOCK_EX idempotence, sanitised file name, content-time drain
    //   order, corrupt/empty-line refusal, eviction-at-bound), green at the pristine
    //   parent so the fold's byte-identity claim is falsifiable against real bytes.
    //   Commit 2 adds src/Media/Support/JsonJobStore.php (+1) at the fold itself.
    // Reads/writes legs stay RED and UNROTATED (law, repeated): this lane's files
    //   contain zero $request roots (grep census: five lane files, all 0 hits).
    // Pin: 2189 tracked at stage time (git ls-files '*.php'), +1 mine = 2190.
    //
    // Staircase continued -- SRV-STOREFAMILIES commit 2 of 3 (the fold itself).
    // +1 mine: src/Media/Support/JsonJobStore.php -- the single base the trio now
    //   extends; the three stores and the format test were MODIFIED in that commit
    //   (no further new files), the fold census test asserting base-only constants
    //   rides with it.
    // Pin: 2190 tracked at stage time +1 = 2191.
    //
    // Staircase continued -- SRV-ENVELOPES-B4 commit 1 of 3 (ProfilesController adoption).
    // +1 mine: tests/Unit/Server/Http/ProfilesInlineEnvelopeAdoptionTest.php -- the
    //   byte-identity corpus for the 29 ProfilesController envelope sites converted in
    //   this commit (28 onto errorPlain, the SRV-M17 hold 403 onto the error seam).
    // Pin: 2200 tracked at stage time (git ls-files '*.php' measured 2200 over the
    //   staged index). The disk walk shows 2202 only because a FOREIGN untracked
    //   sibling file (ENVELOPES-b2/b3 MiddlewareErrorEnvelopeAdoptionTest.php) sits
    //   in the tree; it is the sibling's rotation duty at its own commit -- named,
    //   not absorbed. The committed tree is honest at 2201.
    // Reads/writes legs stay RED and UNROTATED (law): measured 514 vs 512 and
    //   1311 vs 1274 at this staging -- foreign sibling churn. Every batch-4 site is
    //   a Response-only render with zero Request property reads/writes, so there is
    //   nothing here to launder.
    //
    // Staircase continued -- SRV-ENVELOPES-B4 commit 2 of 3 (BookController adoption).
    // +1 mine: tests/Unit/Server/Http/BookInlineEnvelopeAdoptionTest.php (golden corpus
    //   for the 24 pure half-envelope sites converted in this commit).
    // Pin: 2201 tracked at stage time (git ls-files '*.php'), +1 mine = 2202. The disk
    //   walk shows 2203 because the foreign untracked sibling file
    //   (ENVELOPES-b2/b3 MiddlewareErrorEnvelopeAdoptionTest.php) is still on disk --
    //   the sibling rotates its own +1 at its own commit; named, not absorbed.
    // Reads/writes legs stay RED and UNROTATED: re-measured 514 vs 512 / 1311 vs 1274,
    //   foreign drift unchanged at this staging.
    //
    // Staircase continued -- SRV-ENVELOPES-B4 commit 3 of 3 (AudiobookController adoption).
    // +1 mine: tests/Unit/Server/Http/AudiobookInlineEnvelopeAdoptionTest.php (golden
    //   corpus for the 16 sites converted here, incl the 416 Content-Range hoist).
    // Pin: 2202 tracked at stage time (git ls-files '*.php'), +1 mine = 2203. The disk
    //   walk shows 2206: three foreign untracked sibling test files (ENVELOPES-b2/b3
    //   MiddlewareErrorEnvelopeAdoptionTest, SmartPlaylistDecodeInboundTest,
    //   SharedDelegationCensusTest) sit on top -- the siblings rotate their own at
    //   their own commits; named, not absorbed.
    // Reads/writes legs stay RED and UNROTATED: now 517 vs 512 / 1315 vs 1274 (foreign
    //   middleware-decode churn advanced during this lane; untouched per law).
    //
    // Staircase continued -- SRV-ENVELOPES-B3 (middleware/QuickConnect batch-3 adoption).
    // +1 mine: tests/Unit/Server/Http/MiddlewareErrorEnvelopeAdoptionTest.php (golden
    //   corpus for the 22 {error,code} sites converted here — QuickConnectController 15
    //   plus five middleware files — incl the OPDS challenge header-order leg; the
    //   extinction BATCH_THREE census rides the pre-existing InlineErrorEnvelope-
    //   ExtinctionTest, no new file).
    // Pin: 2203 tracked at the B4-3/3 tree; +1 from DECODE-ADOPT's
    //   SmartPlaylistDecodeInboundTest.php (landed as commit 7506f306 immediately
    //   before this staging WITHOUT its own staircase row — their lane's pin
    //   rotation was still in flight; their +1 is carried here, attributed),
    //   +1 mine = 2205. The disk walk shows 2207: two foreign sibling tests sit
    //   on top (SRV-CENSUS2 SharedDelegationCensusTest untracked + its staged-
    //   uncommitted WebAuthnLegacyDecodeParityTest) — those lanes rotate their
    //   own at their own commits; named, not absorbed. Reads/writes legs stay
    //   RED and UNROTATED: measured zero own-delta (no $request-> line added or
    //   removed across the six converted files); foreign churn 517 vs 512 /
    //   1315 vs 1274 untouched per law.
    //
    // Staircase continued -- SRV-CENSUS2 (shared-wave delegation census rebaseline).
    // +1 mine: tests/Unit/Security/SharedDelegationCensusTest.php (exact 68-site/
    //   11-family forward pins + carrier/member tables + import-completeness leg +
    //   quote-agnostic token grammar laws with two rent entries; teeth proven by
    //   executed M1/M2 mutants and a live staged-revert detection, register
    //   /tmp/opencode/refactor-exec-1119/SRV-CENSUS2.md). The staged
    //   WebAuthnLegacyDecodeParityTest named foreign (not absorbed) in the row
    //   above carried its own +1 when it landed at ee9f1c4c (number-only bump
    //   there; attributed here for the staircase record): 2205 + 1 theirs + 1
    //   mine = 2207 tracked at this commit. Reads/writes legs stay RED and
    //   UNROTATED: zero own-delta (src untouched); foreign 517 vs 512 / 1315 vs
    //   1274 per law.
    // Currency (CENSUS2 r1 review, 2026-11-19): that RED sentence was
    //   false-to-disk at landing — the direct parent 520c6b37 had ALREADY
    //   rotated READS to 517 and WRITES to 1315, and the full class is GREEN
    //   at tip (OK 6 tests, 7 assertions). 'UNROTATED / zero own-delta' stays
    //   true of this diff (staircase rows + the 2206→2207 bump only).
    // Staircase continued -- TXMUTEX-A r2 T1 (real-driver KILL-mid-tx leg,
    // r1 cure, reviewer MINOR-1). +1 mine: tests/Integration/Common/
    //   Database/PhlixMySQLConnectionGoneAwayRealDbTest.php — 2006 through
    //   the live mysqld into execute(): not-retried refusal wording, poison
    //   mark, stale-commit refusal, server-side-rollback counter-proof and
    //   recovery (UsesScratchDatabase two-connection venue; red-at-parent
    //   proven by disabling the arm in-tree, gate logs
    //   TXMUTEX-r2-A1srv-realdb-{parent-red,green}.log; measured pre-rotation
    //   red 2208-vs-2207 in TXMUTEX-r2-census-prerot.log, sole failure).
    //   Reads/writes legs untouched: zero own-delta (reads 517 / writes 1318
    //   are the owning cohorts' landed truth; this bump is file-count only).
    // Staircase continued -- SRV-WAVE-AB2 W2 (shared v0.57 consumer wave). -1
    //   mine: src/Common/Database/MysqlError.php DELETED — the server-local twin
    //   retired onto Phlix\Shared\Database\MysqlError after a 95-vector
    //   both-direction differential measured 0 deltas (gate log
    //   SRVWAVE2-w2-differential.log) and an external-FQCN census found zero
    //   code consumers of the retired name; six consumers repointed, retirement
    //   tripwires (class_exists + scan-based FQCN text extinction with
    //   own-coverage floor) landed in MysqlErrorTest (red-first at parent,
    //   logs SRVWAVE2-w2-{redfirst,green}.log). Reads/writes legs untouched:
    //   zero own-delta (no $request-> line added or removed); this bump is
    //   file-count only (2208 → 2207, measured red-first in
    //   SRVWAVE2-w2-census-redfirst.log).
    // Staircase continued -- SRV-WAVE-AB2 W3a (shared v0.57 consumer wave). -1
    //   mine: src/Common/Database/WriteResult.php DELETED — the server-local twin
    //   retired onto Phlix\Shared\Database\WriteResult (wroteNothing byte-identical;
    //   shared's affectedRows() is additive with ZERO server call sites today —
    //   keep-row). 13 import seats + 20 docblock FQCN seats re-pointed (33 lines
    //   across 23 files); WriteResultTest re-aimed at the shared kernel, widened
    //   with four strict-identity accept-set arms, and carries the W2 retirement
    //   tripwires (red-first SRVWAVE2-w3a-redfirst.log, green 18T/45A
    //   SRVWAVE2-w3a-green.log). Reads/writes legs untouched: zero own-delta;
    //   this bump is file-count only (2207 → 2206, measured red-first in
    //   SRVWAVE2-w3a-census-redfirst.log).
    // Staircase continued -- TXMUTEX-B-RETROFIT (tx-mutex mechanics onto the shared
    // machine). +1 mine: tests/Unit/Common/Database/TxMutexExtinctionSoleImplTest.php
    //   (D-02 sole-impl tripwires: retired-member extinction over comment-stripped
    //   code, machine-wording throw-scan across the whole src/ corpus, positive
    //   wiring pins; teeth proven M1-M4 + the M2 comment-laundering catch, logs
    //   TXBRET-srv-mutations{,-r2}.log). Delegation census rotates in the same
    //   commit: MysqlError 19→17 + new families MysqlTxLockState 1 / TxEnd 6 /
    //   MysqlRetryPolicy 1 (measured red TXBRET-srv-deleg-r1.log → green r2).
    //   Reads/writes legs untouched: zero own-delta (no $request-> line moved);
    //   this bump is file-count only (2206 → 2207, measured red-first in
    //   TXBRET-srv-censusexec.log, sole failure).
    // Staircase continued -- SRV-W2-UPSERT C1 (shared UpsertSyntax kernel adoption).
    // +2 mine: tests/Unit/Common/Database/UpsertSyntaxAdoptionTest.php (both-arms
    //   byte-differential corpus over the 36 site pairs, hub grammar-table port,
    //   dialect-oracle replay, sole-impl tripwire) and
    //   tests/Integration/Common/Database/UpsertSyntaxAdoptionRealDbTest.php
    //   (real-MySQL legacy-vs-row-alias effect parity, 13 legs). Delegation census
    //   rotates in the same commit: new family UpsertSyntax 1 (the connect() flavor
    //   probe; measured red UPSERT-C1-census-red.log → green UPSERT-C1-census-green.log).
    //   Reads/writes legs untouched: zero own-delta (no $request-> line moved);
    //   this bump is file-count only (2207 → 2209, measured red-first in
    //   UPSERT-C1-censusexec-red.log, sole failure).
    // Staircase continued -- W3-FORKINVENTORY (2026-11-20). +1: new test file
    //   tests/Unit/Network/UpnpIgdClientCoroutineForkTest.php (executes the
    //   UpnpIgdClient asyncHttpGet coroutine arm inside real swoole; restores
    //   the three lost SH-007-era guard rows, two of which cite pre-existing
    //   tests). File-count only (2209 → 2210, measured red-first in
    //   FORKINV-census-red.log, sole failure; zero $request-> line moved).
    // Staircase continued -- S-server-library-16 (2026-12-01). +1 mine:
    //   tests/Integration/Media/Library/AudiobookProgressStoreLockRaceRealDbTest.php
    //   (two-connection real-MySQL proof that the FOR UPDATE row lock
    //   serializes concurrent-device audiobook chapter completions;
    //   srvlib16 scratch DBs). +5 attributed foreign delta, landed after
    //   W3-FORKINVENTORY without a rotation: a8c7167f ProtocolSyncFrameRate-
    //   Test, 6d7840dc FuzzyMatcherTest, 6622b68e ProfileTagServiceWrite-
    //   ResultTest, f6b55ff8 ArtworkProviderPathGuardTest, 5a396c76
    //   WebAuthnChallengeStoreTest -- the file-count leg was already red at
    //   this lane's arrival (2218 disk-walk vs 2210, sole failure; reads/
    //   writes legs held). Pinned to the TRACKED-set count at this commit
    //   (git ls-files '*.php' = 2215 now; +1 mine = 2216; a clean CI
    //   checkout enumerates exactly this). The shared working tree's disk
    //   walk transiently shows 2218: foreign untracked LiveTv WIP
    //   (src/LiveTv/StreamUrlScrubber.php, tests/Unit/LiveTv/
    //   StreamUrlScrubberTest.php) -- that inflation is not baked in here
    //   (SRV-4.1 law). Reads/writes denominators untouched: this commit
    //   moves no $request-> line (2210 -> 2216).
    // Staircase continued -- S-server-stream-05 r2 (2026-12-01). +2: the
    //   two LiveTv files the library-16 note above named as foreign
    //   untracked WIP are now TRACKED (src/LiveTv/StreamUrlScrubber.php +
    //   tests/Unit/LiveTv/StreamUrlScrubberTest.php, landed at 0d33138a);
    //   this commit discharges that SRV-4.1 deferral. File-count only
    //   (2216 -> 2218; tracked set and shared-tree disk walk both measure
    //   2218 at this tip, r2's guard run red on
    //   testTheEstateFileCountIsPinned alone: "2218 is identical to
    //   2216"). Reads/writes denominators untouched: no $request-> line
    //   moved (the scrubber never touches Request roots).
    // Staircase continued -- S-server-devices-10 (2026-12-02). Net +2 2218 ->
    //   2220 = this lane's -5 deletions (the three phantom relay control-path
    //   source files and their two moving-with-them test files, enumerated by
    //   path in the commit message and the CHANGELOG entry this step banks)
    //   absorbed into +7 of
    //   unrotated foreign file-count drift measured at the lane-start tip: a
    //   replica disk walk over `git archive 722d0364` counted 2224 (pin was
    //   stale +6 before this lane began) and the 722d0364..6f8e1e9a landings
    //   that moved HEAD mid-lane added one tracked PHP (inert to the write
    //   denominators, per the writes-leg note below). Post-deletion disk walk
    //   and tracked-set count both measure 2220 at this commit. Re-pinned to
    //   restore guard equality, attributed; the phantom-control-path deletions
    //   are the -5 component and are disclosed in the commit message.
    // Staircase continued -- S-server-metadata-20 (2026-12-02). -4: 2220 ->
    //   2216: the four $_SESSION-backed OAuth state files this step deletes
    //   (src/Server/Integrations/Trakt/SessionTraktOAuthStateStore.php,
    //   src/Server/Integrations/Lastfm/SessionLastfmOAuthStateStore.php,
    //   tests/Unit/Server/Integrations/Lastfm/SessionLastfmOAuthStateStoreTest.php,
    //   tests/Unit/Server/Integrations/Trakt/TraktOAuthStateStoreTest.php).
    //   Measured via `git ls-files '*.php' | wc -l` = 2216 at tip.
    //   Reads/writes denominators untouched.
    // Staircase continued -- S-server-http-09 r1 fix (2026-12-04). Honest
    //   rotation of the integrated tree: files 2216-era -> 2235, writes
    //   1321-era -> 1375, both measured in a CLEAN CLONE at the final tip
    //   WITH this step's files on disk (the router conviction is an append to
    //   the existing WebPortalRouterPathsRedactionTest.php — zero new
    //   first-party files, zero new Request-root write sites; the delta is
    //   entirely foreign drift, absorbed under attribution per duty-5, the
    //   S431 forward-fix precedent — master goes green whole, not
    //   green-per-filter). CORRECTION OF THE RECORD, forward-only per the
    //   verbatim-history law (03b875a4 stays as pushed; its body is struck):
    //   companion 03b875a4 (2216->2215, 1321->1318) was false-to-disk —
    //   (1) its 'devices-10 deletion of SsdpReplicaScanLog.php' names a file
    //   that exists nowhere in repo history (PHANTOM; git log --all -S: zero
    //   hits); devices-10 (a797bcf1) actually rotated 2218 -> 2220; (2) the
    //   2216 value was authored by ccbfe6e0 (metadata-20, rung above); (3) its
    //   '97eb5796 (auth-21) added PreRouterFastPathsAccessScheduleTest.php
    //   without a rotation' is wrong twice over — 97eb5796 is the Nov-20
    //   heartbeat-timer CI-isolation commit (auth-21 is 4f80b690) and the
    //   named test joined the tree at 7e0e67df on Nov-17, long counted; (4)
    //   its 'measured at HEAD 4f80b690: ls-files 2215, writes 1318' matches no
    //   tree (4f80b690 measures 2229/1360). The rotation it shipped moved the
    //   pins AWAY from the integrated tree it claimed to serve. Guardian
    //   provenance: last green point ccbfe6e0 (2216/1321); first red
    //   c7c66183 (S-http-13, added files without rotation); drift then
    //   accumulated across ~13 sibling file-adds under the fleet-disclosed
    //   posture. Reads leg holds at 517 (re-verified green in the same run).
    // S-server-auth-04 convergent seat (2026-12-02) +5 2235->2240: measured from
    // my own phpunit red (2240) in a CLEAN /tmp clone at the landing tip
    // a4a2ba83, not predicted. Split: +3 files already lived at a4a2ba83^
    // (09fcca75 measured 2238 — sibling test-file joins landed unrotated between
    // the last rotation and the auth-04 chain, the same red-by-design drift class
    // the devices-10 entry documents); a4a2ba83 itself joins exactly +2
    // (MintSeamStatusLawTest.php, tests/Unit/Server/Http/Controllers/
    // AccountInactiveHttpBoundaryTest.php — git show --name-status). b10055b5
    // (once-045) moves no PHP path, so this commit's value is measured at the
    // final tip too. Reads leg 517 and both posture zeros re-verified untouched.
    // Staircase continued -- S-server-plugins-02 r1 fix (2026-12-02). +1:
    // 2243 -> 2244, measured from my own phpunit red in a CLEAN clone at the
    // landing tip e8cb9340 ("Failed asserting that 2244 is identical to
    // 2243"), not predicted. The +1 carrier is the class e8cb9340 itself
    // added: tests/Unit/Plugins/OutboundTlsContextCensusTest.php (git show
    // --name-status) — the adding commit shipped without the rotation, the
    // exact silence S431 was spawned to end; the step body's Conflicts row
    // named this duty ("new class rotates file-count census") and this
    // forward-fix commit discharges it. No other PHP path joins or leaves;
    // reads 517, writes 1385 and both posture zeros re-verified untouched
    // in the confirming green run of this whole file.
    // S-server-devices-15 (2026-12-02) +4 2244->2248: measured from my own phpunit red
    // in a CLEAN detached worktree at landing tip f9e240d7 with this step's files on
    // disk (red: 2248), not predicted. Split: +1 already lived at HEAD — the pristine
    // worktree measured 2245 against the stale 2244 pin (a foreign unrotated file
    // seed, same drift class named on the writes leg below; the drift-parent commits
    // are history and a red-by-design census reddens every later lane — the
    // W3-FORKINVENTORY lesson, per the S-server-http-09 precedent). This step adds the
    // remaining +3: PortForwardPendingActionTest.php,
    // AdminHubControllerPortForwardTest.php, HubClientHostnameCandidatesTest.php.
    // Reads/writes legs rotated from the same measured run in this same commit.
    // S-server-platform-03 (2026-12-02) +3 2248->2251: BackupMaintenanceTask.php
    // (src drainer) plus the two new test files (BackupMaintenanceTaskTest.php,
    // BackupControllerQueueDoorTest.php). Reads/writes legs rotated from the same
    // measured run; per-delta attribution lives on those entries.
    // S-server-platform-03 rebase leg (2026-12-02) +1 2251->2252: sibling 9e96b3e9
    // (S-server-stream-14) landed FfmpegRunnerBoundedCaptureTest.php mid-flight; the
    // rebased tree measured this from red, reads/writes legs stayed green (those six
    // commits carry no net Request-root delta).
    // S-server-http-18 (2026-12-02) +1 2252->2253: TranscodeManagerCappedProfileMemoTest.php
    // (new conviction test for the job-row memo). Reads/writes legs rotated from the
    // same measured run; attribution lives on those entries.
    // S-server-http-01 (2026-12-05) +1 2253->2254: HttpHandlerAnonPageDispatchPinTest.php
    // (the http-001 anonymous-404 pins). Rebase renumber: this step landed atop the
    // sibling http-18 leg; the rebased tree measured this from red (2254), not
    // predicted; the reads/writes legs rotated in this same commit from the same
    // measured run.
    // S-server-http-01 r2 (2026-12-06) +1 2254->2255: measured-from-red forward-fix
    // carrying S-server-platform-04's (40a21e5e) unrotated denominator — that commit
    // added tests/Unit/Admin/BackupManagerRestoreTest.php without rotating this pin
    // (origin/master was red at 2a758be0 before this commit). The adding commit is
    // pushed and rewrite-forbidden, so the rotation rides the first lawful carrier.
    // This r2 commit itself adds and removes no PHP file.
    // S-server-plugins-06 (2026-12-02) +4 2255->2259: measured-from-red rotation —
    // this commit adds src/Plugins/Catalog/PluginInstallJobRepository.php,
    // src/Plugins/Installer/InstallExecutionSeat.php and their two unit tests
    // (PluginInstallJobRepositoryTest, InstallExecutionSeatTest).
    // Re-measured from the phpunit red AFTER rebasing onto the post-base origin
    // chain (S-server-metadata-32 vendored fixtures +4); the sibling files could
    // not rotate their own pins while the repo-wide suite was fatally broken at
    // origin tip — the FakePluginLoader signature cure in this lane exposed them.
    // S-server-devices-04 (2026-12-02) +3 2263->2266: measured-from-red — the
    // devices-04 cast-push commit adds src/Common/Net/CastStreamTargetGuard.php
    // plus its two unit tests (CastStreamTargetGuardTest and
    // CastPushTargetValidationTest). Rotation rides the step's own commit stack
    // (this carrier) because the adding commit was already local when the red
    // was measured on the rebased tree.
    // S-server-plugins-18 (2026-12-03) +2 2266->2268: measured-from-red, split
    // attribution as the S431 silence-law demands. +1 is THIS step:
    // src/Plugins/Repository/PluginSettingsSaveVerdict.php. +1 is PRE-EXISTING
    // foreign drift ALREADY red at clean base c588cd33 (pristine-worktree probe
    // measured 2267 vs the 2266 pin before any of this step's files existed);
    // its adding commit is not in this step's tree and owes its own ledger row.
    // S-server-devices-06 (2026-12-03) +5 2268->2273: measured-from-red, split
    // attribution as the S431 silence-law demands. +1 is THIS step:
    // tests/Unit/Roku/RokuEcpClientDeferredPlayTest.php (one double class rides
    // in the same file). +4 is PRE-EXISTING foreign origin drift ALREADY red at
    // clean tip 0a1fc863 (git ls-tree probe measured 2272 vs the 2268 pin before
    // any of this step's files existed): +3 from S-server-devices-05 (72e80f8c —
    // src/Casting/CastPollBudget.php, tests/Unit/AirPlay/RaopClientReadTimeoutTest
    // and tests/Unit/Casting/CastPollBudgetTest.php) and +1 from S-server-auth-19
    // (f8100b97 — tests/Integration/Auth/DbLoginRateLimitStoreRealDbTest.php).
    // Those adding commits are pushed and rewrite-forbidden, so the rotation
    // rides the first lawful carrier; each owes its own ledger row. The shared
    // working tree additionally carries the live webhook-retry lane's UNTRACKED
    // files (measure time: src/Webhooks/WebhookRetrySweeperWorker.php +
    // tests/Unit/Webhooks/WebhookRetrySweeperWorkerTest.php — a local scanner
    // read of 2275; neither is in this commit) — that lane owns its rotation
    // when it lands. This pin is proven against the clean COMMIT TREE via a
    // fresh clone of origin/master plus this commit, not the shared tree.
    // S-server-plugins-10 (2026-12-03) +3 2273->2276: measured-from-red —
    // src/Webhooks/WebhookRetrySweeperWorker.php and
    // tests/Unit/Webhooks/WebhookRetrySweeperWorkerTest.php (the two files the
    // devices-06 row above pre-announced as this lane's) plus
    // tests/Unit/Server/Http/Controllers/Admin/AdminWebhooksDeleteSubscriptionTest.php
    // added later in the same lane for the -032 wire-truth acceptance leg. No
    // foreign drift in this delta; the probe matches the pin byte-for-byte.
    // S-server-plugins-10 r1 (2026-12-03) +2 2276->2278, split attribution as
    // the S431 silence-law demands. +1 is THIS step: tests/Integration/
    // Webhooks/WebhookDeliveryBatchIdSequenceRealDbTest.php, the real-MySQL
    // batch-id guard the round-1 review demanded for MAJOR-1 (a docblock had
    // cited a nonexistent test). +1 is PRE-EXISTING foreign origin drift
    // ALREADY red at tip 9c91c97d (git ls-tree probe measured 2277 vs the 2276
    // pin before any file of this round existed): S-server-metadata-08
    // (5eeab5b4 — tests/Unit/Media/Metadata/
    // LibraryMetadataMatcherFanOutWidthTest.php) landed without rotating this
    // pin; its adding commit is pushed and rewrite-forbidden, so the rotation
    // rides the first lawful carrier and it owes its own ledger row. Measured
    // from the phpunit red (2278), not predicted.
    // S-server-plugins-14 (2026-12-03) +4 2278->2282, split attribution as the
    // S431 silence-law demands. +2 are THIS step: src/Webhooks/
    // WebhookRetentionSweep.php and tests/Unit/Webhooks/
    // WebhookRetentionSweepTest.php. +2 are PRE-EXISTING foreign origin drift
    // ALREADY red at tip 840d3046 (git ls-tree probe measured 2280 vs the 2278
    // pin before any file of this step existed): tests/Unit/LiveTv/
    // RecorderGroupTerminateTest.php (840d3046) and tests/Unit/Media/Metadata/
    // MetadataHttpClientAsyncTransportTest.php (db44f179) landed without
    // rotating this pin; their adding commits are pushed and rewrite-forbidden,
    // so the rotation rides the first lawful carrier and each owes its own
    // ledger row. The shared working tree additionally carries the live
    // recorder lane's UNTRACKED tests/Unit/LiveTv/
    // RecorderStoredPidTerminateTest.php (local scanner read 2283; not in this
    // commit) — that lane owns its rotation when it lands. This pin is proven
    // against the clean COMMIT TREE via a fresh clone of origin/master plus
    // this commit, not the shared tree.
    // S-server-library-15 (2026-12-03) +20 2282->2302, split attribution as the
    // S431 silence-law demands. +2 are THIS step: src/Media/MediaAsset/
    // MediaAssetArtifactPruner.php and tests/Unit/Media/MediaAsset/
    // MediaAssetArtifactPrunerTest.php. +18 are PRE-EXISTING foreign origin
    // drift ALREADY red at tip 8bd6a271 (pristine-clone probe: the scanner
    // enumerated 2300 against the 2282 pin, and git ls-files '*.php' measured
    // the same 2300, before any file of this step existed — landed steps since
    // the 2282-era pin rotated it nowhere; their commits are pushed and
    // rewrite-forbidden, so the rotation rides the first lawful carrier and
    // each owes its own ledger row). No Request-root files among this step's
    // additions: the READS/WRITES legs move only by the reads pin below, and
    // the WRITES leg passed unmodified at the green run. Measured from the
    // phpunit red (2302), not predicted; CI-shape re-proven at the commit tree.
    // +1 are S-server-once-27 (2026-12-03) 2302->2303: the new
    // tests/Unit/Server/Core/ReadinessEndpointTest.php probe suite — the step's
    // src changes only touch existing files, so no src file joins. Measured from
    // the phpunit red (2303), not predicted.
    // S-server-stream-10 (2026-12-04) -10 2303->2293: the LiveTv relay island
    // retirement (DELETE branch of the stream-012/013 decision step) — src -4
    // (LiveTv/Relay/HlsRelayManager, HlsRelaySession, HlsSegmentPrefetcher,
    // SegmentCache), tests -5 (Unit/LiveTv/Relay's four suites and the
    // Support/Workerman/WorkermanTimerFixture trait they alone consumed),
    // config -1 (the orphaned hls_relay.php no surviving class reads). No
    // Request-root files among the removals: the READS/WRITES legs passed
    // unmodified at the gate. Measured from the phpunit red (2293), not
    // predicted.
    // S-server-platform-05 (2026-12-05) +3 2293->2296: +2 from this step — the new
    // src/Console/Commands/BackupRestoreCommand.php (backup:restore CLI parity) and
    // its CommandTester suite tests/Unit/Console/Commands/BackupRestoreCommandTest.php;
    // +1 is inherited drift S-server-stream-10b joined unrotated — it added
    // tests/Unit/Stats/StatsCollectorTopsWindowTest.php taking the tracked .php set
    // to 2294 at e1ecd2ab (git diff-tree c675587a..e1ecd2ab: the sole A leg; the
    // gate test evidently did not run on that lane). Measured from the phpunit red
    // (2296), not predicted.
    // S-server-stream-02 (2026-12-06) +5 2296->2301, split attribution as the
    // S431 silence-law demands. +1 is THIS step: tests/Unit/LiveTv/
    // RecorderInterruptedCaptureTest.php (the truncated-stop INTERRUPTED pins +
    // schedule-derived wrapper window pins; harness drives the launchDetached/
    // isPidAlive seams, touches no Request root — counted in this denominator
    // because it is tracked in the commit carrying this re-pin, the same
    // commit-leg mechanism that counted src/Webhooks/
    // WebhookRetentionSweepTest.php. +4 are PRE-EXISTING foreign
    // origin drift joined unrotated: b7548867 +1 tests/Unit/LiveTv/
    // RecorderMonotonicClockTest.php, 6abf50d6 +1 tests/Unit/LiveTv/
    // FakeClockLiveTvManager.php, b6528587 +1 tests/Unit/Server/Http/
    // Middleware/StreamLimitSignedTokenCountingTest.php (throwaway-worktree
    // probes in 88150c61..8ae9d36d: the writes leg measured 1437-green at
    // 88150c61; git ls-tree at f35efd66 counts 2299 tracked .php), and 659a32eb
    // (S-server-once-21) +1 tests/Unit/Server/Contracts/
    // OpenapiSecuritySurfaceTest.php joined unrotated at the 4d0ca2f6 tip this
    // step is rebased onto. Their adding commits are pushed and
    // rewrite-forbidden; the rotation rides the first lawful carrier and each
    // owes its own ledger row. Measured from the phpunit red (2301) at the push
    // tree 4d0ca2f6, not predicted.
    // +2 are the playlist carryover family: tests/Unit/Playlists/
    // PlaylistExportImportTest.php (a441bfef) and tests/Integration/
    // Playlists/PlaylistExportImportRoundTripTest.php (841982af) joined
    // unrotated at the dd63393f tip this step grounded on. +2 are this step:
    // tests/Unit/Media/Music/MusicScanLyricsReplayGainTest.php plus its
    // scanner double tests/Unit/Media/Music/LyricTagScanner.php (S-server-
    // once-35). Rotated from the phpunit red (2305), not predicted.
    // +1 is tests/Unit/Server/Http/Controllers/MusicControllerLyricsReplayGainTest.php
    // (S-server-once-35b). Rotated from the phpunit red (2306), not predicted.
    // +2 are S-server-once-36: tests/Unit/Media/Library/
    // ItemRepositoryVersionGroupTest.php (the create() twin-probe pins) plus
    // tests/Integration/Media/VersionGroupRealDbTest.php (migration-140 and
    // group-law proofs). Measured from the phpunit red (2313), not predicted.
    // -3 are S-server-stream-18: src/Media/Streaming/StreamManager.php and
    // StreamState.php retired with the now-playing re-home onto
    // PlaybackController::getActivePlaybackStates(), plus their companion
    // tests/Unit/Media/Streaming/StreamStateTest.php. Rotated from the
    // phpunit red (2310), not predicted.
    // +1 is 8da8e591 (S-server-stream-18 r2 fix):
    // tests/Integration/Session/ActivePlaybackStatesIntegrationTest.php — the
    // commit added it without moving this pin (the same silence S431 exists to
    // end; the 87→88/100→101 retroactive-catch class), so the tip sat at a
    // measured 2311. +4 are S-server-once-30: src/Media/Library/
    // LibraryRescanSweep.php plus tests/Unit/Media/Library/
    // LibraryRescanSweepTest.php and LibraryRescanSweepWiringTest.php and
    // tests/Integration/Media/Library/LibraryRescanSweepRealDbTest.php.
    // Absorbed here because this commit moves the count anyway; measured from
    // the phpunit red (2315), not predicted.
    // +2 are S-server-once-37: src/Server/Http/Controllers/LiveTvController.php
    // plus tests/Unit/LiveTv/LiveTvMemberRoutesTest.php — the member LiveTV
    // read/play landing pair. Rotated from the phpunit red (2317), not
    // predicted.
    // +1 is S-exec-1052: tests/Integration/Stats/
    // MetricsFlushRollupCollisionRealDbTest.php — the real-MySQL proof of the
    // metrics-flush ODKU 1052 cure (qualified existing-row refs under
    // AS new_row). Rotated from the phpunit red (2318), not predicted.
    // +9 are the plan-audit-1210 fix lane's nine added files: +1
    // S-server-auth-16 tests/Unit/Auth/AuthManagerHotPathBatchReadTest.php;
    // +2 S-server-auth-17 tests/Unit/Auth/TokenSessionRepositoryPruneThrottleTest.php
    // and tests/Integration/Auth/AuthTokenSessionsMigration144RealDbTest.php;
    // +5 S-server-stream-20 tests/Unit/Media/Playback/GaplessPlaybackManagerTest.php,
    // tests/Unit/Media/Transcoding/HardwareAcceleratorTest.php,
    // tests/Unit/Media/Transcoding/Hwaccel/ShellTimeoutTest.php,
    // tests/Unit/Media/Transcoding/Hwaccel/VendorProfileArgvTest.php and
    // tests/Unit/LiveTv/BoundedBodyReaderTest.php; +1 S-server-once-34
    // tests/Unit/Server/WebPortal/WebPortalRouterPeopleRailsTest.php. The
    // rotations belong to those commits by law but were MISSED there; this
    // forward-fix carries them, rotated from the phpunit red (2327), not
    // predicted — disclosed in the r2 register erratum. -1 PLATE-12b (shared
    // v0.60.0 cipher SSOT promotion): -2 retired src/Server/Integrations/Trakt/
    // {TokenCipher,SodiumTokenCipher}.php, +1 tests/Unit/Server/Integrations/
    // Trakt/CipherSharedDelegationTest.php; rotated from the measured red
    // (2326) in the same commit. +2 S120 re-anchor (owner ruling 2026-12-16):
    // tests/Support/AssertionEscape/AssertedContract.php and tests/Unit/Support/
    // AssertionCensusGuardTest.php; rotated from the measured red (2328) in the
    // same commit. +1 S-metadata-030: tests/Unit/Media/Metadata/
    // MetadataHttpClientConnectTimeoutTest.php, the option-shape guard for
    // finding phlix-server-metadata-033; rotated from the measured red (2328
    // pinned against 2329 counted) in the same commit. +1 S-shared-019:
    // tests/Unit/Auth/JwtKernelParityTest.php — the dual-mint/verify parity
    // proof pinned before the server's self-hash kernel collapsed onto the
    // shared Security\Jwt codec. +1 phlix-server__http::S-http-005:
    // tests/Unit/Server/Core/ApplicationAccessScheduleGateFailClosedTest.php — the
    // fail-closed construction guard for finding phlix-server-http-005; rotated from
    // the measured red (2333) in the same commit. +1 phlix-server__http::S-http-043:
    // tests/Unit/Server/Http/FastPath/ArtworkByteResponderTest.php — the unit
    // contract for the session/signed-URL cache-tag split (finding
    // phlix-server-http-061). Rotated from the measured red (2334) in the same
    // commit. +1 phlix-server__metadata::S-metadata-007: tests/Unit/Media/
    // Metadata/Writer/ExecExternalCommandRunnerMonotonicClockTest.php — the
    // comment-stripped source-form guard pinning the monotonic-clock extinction
    // for finding phlix-server-metadata-007 (a behavior-identical clock swap is
    // invisible to the happy-path runner tests, so the law is pinned
    // structurally). Rotated from the measured red (2334 pinned against 2335
    // counted) in the same commit. +1 phlix-server__plugins::S-plugins-043:
    // tests/Unit/Common/Container/Providers/
    // PluginCatalogServiceSingletonWiringTest.php — the production-binding
    // wiring pin for the PluginCatalogService container-shared factory entry
    // (finding phlix-server-plugins-050; PHP-DI 7 get()-caches factories, so
    // the pin guards the contract, not a v6 singleton swap). The rotation
    // belongs to that commit by law but was MISSED there; this forward-fix
    // carries it, rotated from the measured red (2335 pinned against 2336
    // counted), disclosed in the landing. +1 phlix-server__stream::S-stream-041:
    // tests/Unit/LiveTv/RecorderPostRollStorageGuardTest.php — the post-roll
    // storage-window refusal pin and the padding-default consolidation pins
    // for finding phlix-server-stream-044. Reads/writes no Request property.
    // Rotated from the measured red (2336 pinned against 2337 counted) in
    // the same commit. +1 phlix-server__http::S-http-031: tests/Unit/Server/
    // Http/FastPath/PreRouterFastPathsOncePerRequestTest.php — the once-per-
    // request pattern census pinning the couldHandle-returns-the-arm cure for
    // finding phlix-server-http-068. Reads/writes no Request property.
    // Rotated from the measured red (2337 pinned against 2338 counted) in
    // the same commit. +1 phlix-server__http::S-http-044: tests/Unit/Server/
    // Workerman/HttpHandlerDebugGateTest.php — the hybrid spy + source-shape
    // pin for the isDebug()-gated debug summaries (finding
    // phlix-server-http-062). Reads/writes no Request property.
    // Rotated from the measured red (2338 pinned against 2339 counted) in
    // the same commit. +1 phlix-server__library::S-library-020: tests/Unit/
    // Media/Library/ScanProgressSinkTest.php — the fail-soft sink-boundary
    // pins for finding phlix-server-library-015 (a throwing progress write
    // must warn once, not abort the scan). Reads/writes no Request property.
    // Rotated from the measured red (2339 pinned against 2340 counted) in
    // the same commit. +1 phlix-server__metadata::S-metadata-035: tests/Unit/
    // Server/Integrations/Trakt/TraktApiTest.php — the OAuth authorize-URL
    // shape pin for finding phlix-server-metadata-043 (getAuthUrl params
    // order, client_id carriage, S256 challenge derivation). Reads/writes no
    // Request property.
    // The rotation belongs to 07eccb02 by law but was MISSED there; this
    // forward-fix carries it, rotated from the measured red (2340 pinned
    // against 2341 counted), disclosed in the landing.
    // Rotated from the measured red (2341 pinned against 2342 counted) in
    // the same commit. +1 phlix-server__auth::S-auth-039: tests/Unit/Auth/
    // WebAuthn/WebAuthnRpIdFallbackWarnTest.php — the once-per-process latch
    // pin for the auth-069 rpId localhost-fallback prod-loud warning
    // (CookiePolicy SH-033 idiom). Reads/writes no Request property.
    // Rotated from the measured red (2342 pinned against 2343 counted) in
    // the same commit. +1 phlix-server__devices::S-devices-027: tests/Unit/
    // Dlna/DeviceRegistryIconBoundTest.php — the icon-count/url-length bound
    // pin for finding devices-031 (parse stops at MAX_ICONS, addIcon caps the
    // url). Reads/writes no Request property.
    // Rotated from the measured red (2343 pinned against 2345 counted) in the
    // same commit. +2 phlix-server__devices::S-devices-033: src/Hub/
    // HubTlsPosture.php — the cross-knob reader that names a split hub TLS
    // opt-out in one warning line — and tests/Unit/Config/
    // HubTlsOptOutSplitWarningTest.php, the guard test pinning it for both
    // asymmetric combinations and its absence when the posture is symmetric
    // (finding devices-053). Reads/writes no Request property.
    // +1 phlix-server__http::S-http-022: tests/Unit/Server/Http/Middleware/
    // StreamLimitProfileMemoTest.php — the claimless active-profile memo pin for
    // finding phlix-server-http-026. Reads/writes no Request property (its three
    // fixture seeds are counted under census number 3). Rotated from the measured
    // red (2346) in the same commit.
    // +1 phlix-server__http::S-http-027: tests/Unit/Server/Http/
    // FilesizeUnmeasurableArmTest.php — the four-seat filesize() === false arm pin
    // for finding phlix-server-http-035 (the vanished-file window at
    // HttpHandler::serveStatic(), TranscodeFileServer::serveJobFile(),
    // PreRouterFastPaths::serveMediaStream() and Response::finalizeFileHeaders()).
    // Its request seeds ARE counted (see EXPECTED_DECLARED_WRITES). Rotated from
    // the measured red (2346 pinned against 2347 counted) in the same commit.
    // -1 phlix-server__http::S-http-036: tests/Unit/Server/Http/
    // RouterMediaRoutesTest.php is DELETED — it existed only to pin the URL
    // shapes of the thirteen dead ungated Router registrars (finding
    // phlix-server-http-052), which this step removes; the replacement pin is a
    // reflection census inside the existing RouterTest.php (no new file).
    // Reads/writes no Request property. Rotated from the measured red (2347
    // pinned against 2346 counted) in the same commit.
    private const EXPECTED_PHP_FILES = 2346;

    /**
     * Census number 2 — dynamic-free property READS on Request roots, all on
     * declared members. S427 prose said 331 (drift +60 here; the prose's own
     * 332-minus-hand-ruled-1 arithmetic was not executable — see header).
     * Re-pinned 391→390 by S289: SyncPlayController::leaveGroup no longer copies
     * `$request->body` (a declared-member read) — identity is now the JWT subject
     * `$request->userId` (already read for the empty-guard), so the mutation reads
     * one fewer Request member. The other four rails are unchanged.
     * Re-pinned 390→391 by S73: the conditional-GET responder extracted out of
     * `PreRouterFastPaths::serveArtwork()` into
     * `src/Server/Http/FastPath/ArtworkByteResponder.php` is VERBATIM — its
     * Request-member reads (`userId`, `query` ×2 for the signed-URL arms) moved
     * with the code, so the extraction nets zero. The +1 is the new
     * `$request->query['w']` read in `WebPortalRouter::getPersonPhoto()`.
     * Every read stays on a declared property (S427 license — the
     * undeclared-read test in this file, not this number, guards that).
     * Re-pinned 391→395 by S518: `QuickConnectController` adds exactly four
     * declared-member reads — `$request->body` snapshotted once in each of
     * approve/token/heartbeat and `$request->userId` in approve's auth gate
     * (headers reach only through the `getHeader()` method, and the rate keys
     * only through `getTrustedClientIp()` — neither is a property read).
     * Re-pinned 395→397 by the auth-security lane (M-1/M-4, 2026-09-29):
     * `AuthController::logout` snapshots `$request->userId` for its server-side
     * revocation branch, and `SessionController::endSession` now reads
     * `$request->userId` a second time to pass the owner into the ownership-
     * scoped `SessionManager::endSession` (the comparison already read it
     * inline). The signed-URL/OPDS middleware changes call only methods
     * (`getTrustedClientIp()`), never properties; the five new files touch no
     * Request at all. Measured from the phpunit red on the final tree.
     * Re-pinned 398→423 by the M-4/M-6/L-1/L-2 security lane (2026-09-30): the
     * M-6 fix replaces the dead `setUserId()` property with request-identity
     * reads (`$request->userId` ×6 across the five book/audiobook handlers)
     * and canonical-body reads (`$request->body` ×2 in the two POST handlers);
     * the M-4 fix reads `$request->userId` in `authorize()` (initiator binding)
     * and `callback()` (identity match), and its test doubles read the declared
     * members their fixtures assert on. Every read names a DECLARED member.
     * Measured 423 from the phpunit red on the MERGED tree (which already
     * carries the da70cfa8 M-1/M-2/M-3 lane: an undocumented 397→398 bump from
     * its MediaItemController read sites), not predicted.
     * Re-pinned 423→422 by the L-bundle security-hygiene lane (2026-09-30):
     * net −1 declared-member READ — the L-5 deletion removed more Request
     * property reads (HubJwtMiddleware::__invoke + its test's hubUser asserts)
     * than the six new/updated test fixtures added. Every read still names a
     * declared member. Measured from the phpunit red, not predicted.
     * Re-pinned 444→446 by the MED-2 room-visibility lane (2026-10-02): +2
     * declared-member READS — the SyncPlayController read rails now gate on
     * the requester's identity ($request->userId in listGroups + getGroup).
     * Measured from the phpunit red, not predicted.
     * Re-pinned 446→448 by the LiveTV parental-gate lane (2026-10-02): +2
     * declared-member READS — LiveTvStreamController::recordingOverCap()
     * ($request->userId, production) and the new test's anonymous-signature
     * pin ($anonymous->userId assertNull). Measured from the phpunit red,
     * not predicted.
     * Re-pinned 448→451 by the theme-live-validation lane (2026-10-14): +3
     * declared-member READS — the three new WebPortalRouterSettingsTest
     * fixtures each mirror their stamped body into rawBody via one
     * `json_encode($request->body)` read. Zero src/ reads added (the fix
     * validates in UserRepository/Router bodies that read no new Request
     * members). Measured from the phpunit red (451), not predicted.
     * Re-pinned 451→452 by the theme micro-fix lane (2026-10-14): +1
     * declared-member READ — the new WebPortalRouterSettingsTest belt test
     * (playback-handler InvalidArgumentException → 400 catch) mirrors its
     * stamped body into rawBody via one `json_encode($request->body)` read,
     * the same fixture shape as its siblings above. Zero src/ reads added.
     * Measured from the phpunit red (452), not predicted.
     * Re-pinned 452→449 by the M-SERVER-40 legacy-redirect query-carry lane
     * (2026-10-29): −3 src/ declared-member READS — dispatchPhoto's four inline
     * `$request->query` reads collapse into the one inside the new
     * HttpHandler::legacyRedirect() helper (the photo targets keep carrying
     * byte-identical queries; the test file reads no Request members).
     * Measured from the phpunit red (449), not predicted.
     * Re-pinned 449→450 by the W-min98 / M-SERVER-52 router-405 lane
     * (2026-10-30): +1 src/ declared-member READ — Router::notFoundOrMethodNotAllowed
     * names the attempted method in the 405 envelope (`'does not support ' .
     * $request->method`). The new test file reads no Request members. Measured
     * from the phpunit red (450), not predicted.
     * Re-pinned 450→453 by the W-min108 cluster (M-SERVER-48, 2026-11-01):
     * +3 test-harness declared-member READS on Request roots — the three new
     * `$request->headers[...]` seed sites (the IfRange test's header-copy loop
     * + the two PreRouterFastPathsMediaStreamTest If-Range pins). The cure's
     * own src reads go through getHeader() (a method call, not a property
     * read) and are inert to this denominator. Measured from the phpunit red
     * (453), not predicted.
     * Re-pinned 453→455 by the W-min109 cluster (M-SERVER-40, 2026-11-01):
     * +2 bracket-write seed sites in the memo test's preflight helper
     * ($request->headers['Origin'] + ['Access-Control-Request-Method']) —
     * offset writes count here per the M-SERVER-48 law above. The memo cures'
     * own reads stay getHeader()-only, inert. Measured from the phpunit red
     * (455), not predicted.
     * Re-pinned 455→457 by the batch-18 commit (34ba3be2): the three
     * forced-logout gate tests it carried (HttpHandlerFastPathDecorationTest's
     * logout legs, authored in batch 17) added two bracket-seed read sites to
     * the Request roots; the rotation was owed in that commit and lands here
     * (disclosed). The minor-56 QueryBuilder deletion is inert to this
     * denominator (the file held zero $request property reads — probe-proven
     * via the at-HEAD run). Measured from the phpunit red (457), not predicted.
     * Re-pinned 457→458 by the 2026-11-03 review server__srphp CRITICAL cure
     * (markers dead-path fix): MediaMarkerController::createMarker replaced its
     * CGI-era file_get_contents('php://input') read with the declared
     * $request->rawBody read (+1 src site; the reworked ownership tests'
     * $request->method/->rawBody seeds are writes — counted below).
     * Measured from the phpunit red (458), not predicted.
     * +1 458→459 landed unrotated with a86e0999 (disclosed owed landing;
     * measured by re-running this scan at each tip). This cure adds zero
     * sites — its new test touches no Request root (probe-proven: 459
     * measured with the new file on disk). Measured from the phpunit red
     * (459), not predicted.
     * +1 459→460 by the SRV-M18 rework (this commit): the held-account
     * callback test in OidcCallbackControllerTest seeds
     * `$request->headers['Host']` — a bracket write, counted here per the
     * M-SERVER-48 law; zero src/ reads added. Measured from the phpunit
     * red (460), not predicted.
     * +1 460→461 by the INFO-SERVER-49 separator-safety twin pin (this
     * commit): the new query-bearing refusal test in the same file seeds
     * `$request->headers['Host']` — the same bracket-write, counted per the
     * M-SERVER-48 law; zero src/ reads added (probe-proven: the src-only
     * worktree at this change measures 460 green). Measured from the
     * phpunit red (461), not predicted.
     * +12 461→473 by the CP-003 cookie suite (w28L1): all twelve reads are
     * fixture sites in the new tests/Unit/Server/Http/Controllers/
     * CookieDualEmitTest.php (per-file token walk: base 344→work 356, that
     * file alone +12); zero src/ reads added — classifyRequest() reaches
     * headers only through getHeader(). Measured from the phpunit red
     * (473), not predicted.
     * +1 473→474 (w28L1 R2, DD M1): the new device-marked LDAP leg reads
     * $request->headers to seed the device marker (read-modify-write; the
     * walker counts the read once). Zero src/ reads added. Measured from
     * the phpunit red (474), not predicted.
     * +1 474→475 (w28L1 R2, DD M2): the OIDC cookie harness seeds Host via
     * an offset-write on a recognized factory-assigned root ($request->
     * headers['Host'] = …, read-classified per the walker docblock); the
     * leg bodies' header seeds sit behind a list-destructured binding the
     * root tracker does not classify (zero counted sites there). Zero src/
     * reads added — attachAuthCookies() reaches headers only through
     * getHeader(). Measured from the phpunit red (475), not predicted.
     * +5 476→481 (CP-029 / D-1a): the session-family surface reads its OWN
     * token lineage off the request five times — three `tokenSessionId` reads
     * (logout + logoutJson thread the family into the audit/dispatch event,
     * listTokenSessions computes the `current` flag) and two `userId` reads
     * (the two new guarded endpoints key their queries on the authenticated
     * subject). All on declared members, post-rotation; the undeclared-read
     * leg re-convicts any name not in DECLARED_MEMBERS, measured 481.
     */
    // +7 481→488 (fix-program tail): seven more reads, all on declared members;
    // 488 measured from the CI phpunit red; the undeclared-read leg still guards.
    // +1 488→489 (minors round): one more read on a declared member; measured.
    // +18 489→507 (perf/C round 5): the branch's net declared-member reads on Request roots.
    // Measurement basis: the census's own root inference, read off the phpunit failure message
    // at 507 on the branch tip. It is not re-derived per site here, and the pin is not reconciled
    // against an enumerated list. Reason: the census tracks Request roots through assignments and
    // closures, and a loose textual match over the 6cc6cd6f..HEAD diff gives 30 added and 2 removed
    // matching lines. That match also catches non-Request roots and assignments, so it cannot yield
    // the 18 net reads. The read sites on the branch are the gate, the artwork and avatar fast
    // paths, the quick-connect mint, and the new and updated tests. Only the census number is
    // pinned, and the undeclared-read test guards the declared-member licence.
    // +5 507→512 (perf/C gate-profile fix): TranscodeController::start() and status() each read
    // `$request->gatedProfileId`, and three reads of it in ApplicationScheduleGateTest. Measured from
    // the phpunit red at 512.
    // +5 512→517 (census-rotate closeout, measured at 016ea759): five program-era reads, all on
    // declared members — 379ea2bf's rawParam helper adds two `$request->query[$key] ??
    // $request->input($key)` query reads (the lines it replaced were $request->input() METHOD calls,
    // never counted), and 7506f306's DECODE-ADOPT regression pins add three assertSame reads
    // (rawBody once, body twice; the src json_decode→Json::decodeInbound swap is read-neutral 1:1).
    // Measured from the phpunit red (517), not predicted; per-delta attribution in
    // /tmp/opencode/refactor-exec-1119/SRV-CENSUS-ROTATE.md.
    // S-server-devices-15 (2026-12-02) +4 517->521: measured from the phpunit red
    // (521) in the same CLEAN detached worktree at f9e240d7, not predicted. This
    // step's own delta is ZERO reads — the +4 all lived at the HEAD baseline (the
    // pristine worktree measured 521 against the stale 517 pin): foreign
    // Request-root read seeds landed unrotated after the 517 rotation, the same
    // drift class as the files leg above. The undeclared/dynamic posture legs
    // passed unmodified in the confirming run.
    // S-server-platform-03 (2026-12-02) +4 521->525: measured from the phpunit red
    // (525), not predicted. Split, attributed via a git-archive HEAD probe of the
    // same commit this lands on (bd2a3f9a clean export measured 523 against the
    // stale 521 pin): +2 foreign unrotated Request-root read seeds already lived
    // at the baseline — same drift class named on the files leg — and this step
    // adds +2: BackupController's two queued doors each read $request->userId.
    // Undeclared/dynamic posture legs passed unmodified in the confirming run.
    // S-server-http-18 (2026-12-02) +2 525->527: measured from the phpunit red
    // (527), not predicted. Request::getHeader()'s new O(1) dig reads $this->headers
    // twice more — the array_key_exists probe inside the candidate loop and the
    // keyed-dig return — while the legacy insertion-ordered scan read stays verbatim.
    // Whole delta is this step's own; posture legs passed unmodified.
    // S-server-http-01 (2026-12-05) −1 527->526: measured from the phpunit red
    // on the rebased tree (526), not predicted
    // (sibling http-18 leg landed first; rebase renumber). The http-009 uid fix deleted the md5 re-assignment
    // line in HttpHandler::__invoke — that line's `$request->userId` was one
    // declared-member READ and it read provable-null there (authenticate() runs
    // after it), so removing it drops the denominator by one; the surviving
    // single uid source reads no Request member. The files leg moved with this
    // commit (+1 new pin file, see census 1); the WRITES leg moved with it too
    // (+6, see that staircase); the undeclared/dynamic posture legs passed
    // unmodified in the confirming run.
    // S-server-plugins-06 (2026-12-02) 526->527: measured-from-red at the rebased
    // tip; the +1 read arrived with the post-base origin chain (http-03 trickplay
    // gate era) and could not self-pin while the suite was repo-fatally broken.
    // S-server-library-15 (2026-12-03) 527->530: measured-from-red, split
    // attribution per the S431 silence-law. All +3 are PRE-EXISTING foreign
    // origin drift ALREADY red at tip 8bd6a271 — the pristine-clone probe
    // enumerated 530 against the 527 pin before any file of this step existed
    // (post-plugins-06 chain additions could not self-pin while the files leg
    // was repo-fatally broken; each adding commit owes its own ledger row).
    // THIS step's diff adds ZERO Request-root reads: an added-line probe over
    // every path this commit touches found none. The WRITES leg passed
    // unmodified at the green run.
    // +1 are S-server-platform-05 (2026-12-05) 530->531: measured from the
    // phpunit red on THIS step tree (531), not predicted — the baseline tree
    // (origin bb5b9904) measures the committed 530 green, so the delta is the
    // step's own lines (the controller restore body relay read above).
    // +1 is the playlist carryover family (a441bfef-era export/import tests,
    // file-set adjudicated against 7510c8ba). Rotated from the phpunit red
    // (532), not predicted.
    // +1 is S-server-once-34: the `$request->userId ?? ''` gate-resolution
    // read in the new getPersonItems handler (byte-copied from getMedia's
    // rating-gate idiom — declared-token seeds this staircase has carried
    // since its first re-pin). Rotated from the phpunit red (534), not
    // predicted.
    // +14 are S-server-once-37: the $request->userId / $request->query
    // declared reads in src/Server/Http/Controllers/LiveTvController.php plus
    // the $request-> property seeds in tests/Unit/LiveTv/
    // LiveTvMemberRoutesTest.php (declared-token seeds — the same class this
    // staircase has carried since its first re-pin). Rotated from the phpunit
    // red (548), not predicted.
    // +2 are S-server-once-37b: the paired $request->userId reads in the
    // createRecording stamp line (is_string guard + ternary value) of
    // src/Server/Http/Controllers/Admin/AdminLiveTvController.php —
    // declared-token reads this staircase has carried since its first
    // re-pin. Rotated from the phpunit red (550), not predicted.
    // +2 are S-ui-admin-28 server leg: the $request->query presence probes in
    // src/Server/Http/Controllers/Admin/AdminUserController.php::list() (the
    // array_key_exists checks for `limit` and `offset`) — declared-token
    // reads this staircase has carried since its first re-pin. Rotated from
    // the phpunit red (552), not predicted.
    // +1 is phlix-server__http::S-http-043: the `$userId = $request->userId`
    // read in src/Server/Http/FastPath/ArtworkByteResponder.php::serve() that
    // decides the cache-tag arm (finding phlix-server-http-061). It is the
    // same discriminator rejectUnlessSigned() already accepts on, snapshotted
    // once so the responder adds exactly one declared-member read. Rotated
    // from the phpunit red (553), not predicted.
    // +2 are phlix-server__http::S-http-023: the verb-case normalisation —
    // `$request->method = strtoupper($request->method)` in Router::dispatch()
    // (its own right-hand side is the read; the canonical verb is written BACK
    // onto the request because markHeadOnly(), the 405 envelope and the HEAD/PUT
    // handler arms all read $request->method, so a normalisation kept in a local
    // would route a lowercase `head` to the HEAD map and then ship its body) plus
    // the pin in RouterTest that asserts that write-back happened. Both are
    // declared-token sites, the idiom this staircase has carried since its first
    // re-pin. The census file is not named by the seat's Files list (the standing
    // seat-path drift class); the rotation belongs to this commit by law. Rotated
    // from the measured red (555), not predicted.
    private const EXPECTED_DECLARED_READS = 555;

    /**
     * Census number 5 — property WRITES (name directly assigned) on Request
     * roots. S427 prose said 1,037 (drift −97 — the 97 offset-write sites; unreachable under either
     * bracket convention — see header).
     * Re-pinned 940→949 by S435: the two new test classes assign nine declared
     * Request members directly (method/path ×4 unit sites, userId in the e2e
     * dispatch helper — every one on a DECLARED property, the S427 license intact).
     * Re-pinned 949→952 by S437: HealthRoutesAuthGuardTest's request() helper
     * assigns three declared Request members directly (method/path/remoteIp).
     * Re-pinned 952→956 by S438: PlaybackFinishIntegrationTest's postRequest()
     * helper assigns four declared Request members directly
     * (method/path/userId/body) — S427 license intact.
     * Re-pinned 956→960 by S289: SyncPlayIdentityRestTest's request() helper assigns
     * four declared Request members directly (method/path/userId/body) — the same
     * S438 shape, S427 license intact. The SyncPlayController identity change itself
     * adds no write sites (it reads $request->userId, already a declared read).
     * Re-pinned 960→964 by S73: tests/Unit/Server/WebPortal/
     * WebPortalRouterPersonPhotoTest.php's request() helper assigns four declared
     * Request members directly (method/path/userId/query) — the same S438/S289
     * shape, S427 license intact. The src/ change adds no write site.
     * Re-pinned 964→965 by S456: tests/Unit/Media/Storage/
     * ResizeImplementationCensusGuardTest.php's photo golden-byte pin assigns one
     * declared Request member directly ($request->query = […]) — the same
     * S438/S289/S73 shape, S427 license intact. The consolidation itself moves GD
     * resize arithmetic into ImageResizer and touches no Request property.
     * Re-pinned 965→969 by S445: tests/Integration/Session/SyncPlay/
     * SyncPlayWriteThroughBridgeTest.php's httpRequest() helper assigns four declared
     * Request members directly (method/path/userId/body) — the same S438/S289/S73
     * shape, S427 license intact. The src/ bridge adds no Request write site.
     * Re-pinned 969→970 by S240: tests/Integration/Server/Http/MusicQueryParamRouteTest.php's
     * dispatchWire() helper assigns one declared Request member directly
     * ($request->userId — the entry-point identity stamp, same S435 lane shape,
     * S427 license intact). The src/ handlers reach the name only through the
     * queryString() method; the READS denominator is measured unchanged (green at
     * the existing pin), and the zero-dynamic posture is untouched.
     * Re-pinned 970→973 by S508: tests/Unit/Server/Http/Controllers/
     * MediaItemControllerTest.php's three new playback-constraint pins each assign one
     * declared Request member directly (`$request->query = [...]` — the S435/S438
     * entry-point shape, S427 license intact). The src/ S508 change adds no write site.
     * The READS denominator stays pinned at 391 (green): the new `queryTruthy` reads in
     * `MediaItemController::playbackConstraintsFromQuery(Request $request): ?array`
     * are NOT counted for the same deterministic reason the pre-existing
     * `resolveRatingFilter(Request $request): ?array` reads are not — the final-parameter
     * branch of `rootsDeclaredInParams()` is dead: at the params-closing paren `$depth--`
     * runs BEFORE the `$depth !== 1` segment-boundary check, so depth is already 0 when the
     * boundary test fires and the last segment never registers. EVERY last parameter is
     * thereby unregistered as a Request root — any arity, any type or return shape, not just
     * single-param `?array` privates (`functionScopes()` itself does emit these method
     * scopes). This is a long-standing, version-independent property of the
     * tokenizer walk (identical under CI's PHP 8.3.16), not a change S508 introduces;
     * fixing the blind spot is out of scope and would move the denominator for code
     * S508 never touched.
     * Re-pinned 973→983 by S518: the two new controller-test request builders and
     * their per-case overrides assign ten declared Request members directly
     * (QuickConnectControllerTest: userId/body/headers/remoteIp in request(), plus
     * a query-override and a body-override site; QuickConnectControllerRateLimitTest:
     * the same quartet in xffRequest()) — the S435/S438/S289 entry-point shape,
     * S427 license intact. The src/ controller adds no write site.
     * Re-pinned 983→991 by the auth-security lane (2026-09-29), absorbing two
     * batches measured from the phpunit red on the final tree (HEAD probe: the
     * census at 13cdaf60 measured green at its own 1892/395/983; the media/
     * discovery lane 58bdd652 landed +1 file/+7 writes WITHOUT a re-pin — seven
     * site-verified test-builder assignments on $request->userId: six
     * `'user-1'/'viewer-1'` stamps and one `= null` — its one new src read
     * nets to zero against a replaced read; the census is not in that lane's
     * filter-gate vocabulary, which is how it slipped) plus this lane's own
     * +1 write (AuthControllerTest's logout identity-stamp, the same S435
     * entry-point shape) and +2 reads (documented under census number 2).
     * Every assignment lands on a DECLARED property; S427 license intact.
     * Re-pinned 1000→1014 by the M-4/M-6/L-1/L-2 security lane (2026-09-30):
     * the lane's request builders assign declared members only — `method`/
     * `path`/`remoteIp` in the two new production-router guard tests' helpers
     * (ServersAndJobsAuthGateTest, TraktOAuthFactoryWiringGuardTest), `query`/
     * `userId` in the rewritten Trakt callback fixture, and the book/audiobook
     * progress fixtures' `userId`/`body` stamps (the S435/S438 entry-point
     * shape again). Measured 1014 from the phpunit red on the MERGED tree
     * (absorbing da70cfa8's undocumented 991→1000 bump — its StreamLimit/
     * synthetic-session test request stamps), not predicted.
     * Re-pinned 1014→1018 by the L-bundle security-hygiene lane (2026-09-30):
     * net +4 declared-member WRITE — the six added test files stamp request
     * fixtures (`method`/`path`/`userId`/`headers`/`body`), minus the writes
     * removed with the L-5 HubJwtMiddleware deletion (its `$request->hubUser`
     * assignment) and its test. Re-pinned 1018→1019 by the F-08 metadata
     * allowlist lane: the new MediaItemControllerMetadataMerge test's single
     * `$request->body` patch-builder stamp. Measured from the phpunit red on
     * the final tree, not predicted.
     * Re-pinned 1024→1032 by the MED-2 room-visibility lane (2026-10-02):
     * +8 declared-member WRITES — the two new request() fixture builders in
     * SyncPlayVisibilityRestTest and SyncPlaySnapshotMembershipsRealDbTest
     * each stamp `method`/`path`/`userId`/`body` (4×2). Measured from the
     * phpunit red, not predicted.
     * Re-pinned 1032→1033 by the LiveTV parental-gate lane (2026-10-02):
     * +1 declared-member WRITE — the new test's cappedRequest() fixture
     * stamps `$req->userId`. Measured from the phpunit red, not predicted.
     * Re-pinned 1033→1030 by the collections-ownership lane (2026-10-02):
     * net −3 declared-member WRITES — CollectionsOwnerGateTest replaces
     * CollectionsAdminGateTest at +3 (the dispatch() quintet survives
     * verbatim; a new structural GET probe adds method/path/body), while
     * CollectionControllerTest collapses its eight per-test inline body
     * stamps into one shared request() helper at 2 write sites
     * (`$request->userId` + conditional `$request->body`, the S435
     * entry-point shape, S427 license intact). The src/ change reads only
     * (one new `$request->userId` read inside actorUserId()); the READS
     * denominator was re-verified green at its existing pin in the same
     * run — the last-parameter root-registration blind spot documented
     * under census number 2 keeps `actorUserId(Request $request)`'s single
     * parameter out of the counted roots. Measured from the phpunit red,
     * not predicted.
     * Re-pinned 1030→1033 by the shaper `library_id` lane (2026-10-02):
     * +3 declared-member WRITES — the new dispatch()-seam wire pin in
     * WebPortalRouterMediaTest stamps `$request->method`/`->path`/`->userId`
     * on its own `new Request()` root, the same S101 dispatch-test shape it
     * sits beside. All three name declared members; S427 license intact.
     * Measured from the phpunit red (1033), not predicted.
     * Re-pinned 1033→1039 by the F7 auth-method-policy lane (2026-10-03):
     * +6 declared-member WRITES, all request-stamp helpers in the new/
     * extended tests — WebAuthnControllerAuthMethodGateTest's request()
     * helper (`->body` + `->userId`, 2), AdminSettingsControllerAuthGuard-
     * Test's makeRequest (`->body`, 1), and the F7 site pins' inline stamps
     * (AccountLinkControllerTest `->userId` + `->body`, 2;
     * AuthControllerLdapLoginTest `->body`, 1). All name declared members;
     * S427 license intact. Measured from the phpunit red (1039), not
     * predicted.
     * Re-pinned 1039→1040 by the v0.51.0 re-vendor lane (2026-10-05):
     * +1 declared-member WRITE — AdminSettingsRealSchemaPutTest's put()
     * helper stamps `$request->body` (the declared Request member, same
     * S101 shape as the F7 lane's helpers above). S427 license intact.
     * Measured from the phpunit red (1040), not predicted.
     * Re-pinned 1040→1042 by the B2 auth-lock lane (2026-10-07):
     * +2 declared-member WRITEs — the put() helpers of
     * AdminSettingsControllerAuthLockTest.php and
     * AdminSettingsAuthLockB2Test.php each stamp `$request->body`
     * (same S101 shape as the helpers above). S427 license intact.
     * Measured from the phpunit red (1042), not predicted.
     * Re-pinned 1042→1051 by the theme-live-validation lane (2026-10-14):
     * +9 declared-member WRITES — the three new WebPortalRouterSettingsTest
     * fixtures (unknown-theme 400, valid-theme 200, legacy-RMW playback pin)
     * each stamp `$request->userId`/`->body`/`->rawBody` inline, the same
     * declared-member shape as the five fixtures already in that file.
     * S427 license intact. Measured from the phpunit red (1051), not
     * predicted.
     * Re-pinned 1051→1054 by the theme micro-fix lane (2026-10-14): +3
     * declared-member WRITES — the new WebPortalRouterSettingsTest belt test
     * stamps `$request->userId`/`->body`/`->rawBody` inline, the same
     * declared-member shape as the four fixtures already in that file. The
     * UserProfileManager::setActiveThemeId() deletion removes no Request
     * site (its body was a plain db->query). S427 license intact. Measured
     * from the phpunit red (1054), not predicted.
     * Re-pinned 1054→1058 by the SRV-HTTP remediation lane (2026-10-14): +4
     * declared-member WRITES — the R18-01 fail-closed harness
     * (ApplicationIndexBucketsFailClosedTest) stamps
     * `$request->method`/`->path`/`->remoteIp`/`->userId` to build the
     * live-route request, the same declared-member shape as the existing
     * fixture stamps. S427 license intact. Measured from the phpunit red
     * (1058), not predicted.
     * Re-pinned 1058→1066 by the SRV-HYGIENE remediation lane (2026-10-15):
     * +8 declared-member WRITES carried forward from foreign lanes — this arm
     * was ALREADY red (1066) at the lane's clean HEAD worktree BEFORE the
     * R18-07 deletions, which remove zero Request sites (1066 → 1066 across
     * the sweep, verified both sides). S427 license intact. Measured from the
     * phpunit red (1066), not predicted.
     * Re-pinned 1066→1068 by the M-SERVER-40 legacy-redirect query-carry lane
     * (2026-10-29): +2 declared-member WRITES — the new test fixture stamps
     * $request->path and $request->query before invoking dispatch(). Zero src/
     * writes added. Measured from the phpunit red (1068), not predicted.
     * Re-pinned 1068→1078 by the M-SERVER-41 library-path stat-check lane
     * (2026-10-29): +10 declared-member WRITES — the new test file stamps
     * $request->userId and $request->body once each in its five tests. Zero
     * src/ writes added (the validating loop reads the body array only; the
     * converted fixtures replaced path literals, not property stamps).
     * Measured from the phpunit red (1078), not predicted.
     * Re-pinned 1078→1094 by the M-SERVER-41r2 update-PUT path-validation
     * lane (2026-10-30): +16 declared-member WRITES — the new
     * LibraryUpdatePathValidationTest stamps $request->userId and
     * $request->body once each in its eight tests. Zero src/ writes added
     * (the gate reads the body array only; the create-side loop extraction
     * moved no Request site). Measured from the phpunit red (1094), not
     * predicted.
     * Re-pinned 1094→1096 by the W-min98 / M-SERVER-52 router-405 lane
     * (2026-10-30): +2 declared-member WRITES — the new RouterMethodNotAllowedTest
     * makeRequest helper stamps $request->method and $request->path. Zero src/
     * writes added. Measured from the phpunit red (1096), not predicted.
     * Re-pinned 1101→1103 by the srv-majors true-miss lane (M-SERVER-04,
     * 2026-10-31): +2 declared-member WRITES — the new
     * StreamLimitProfileNotFoundEnvelopeTest seeds $request->method and
     * $request->path on a bare `new Request()` — same sanctioned harness-seed
     * pattern. Zero src/ writes added (the envelope cures only swap label
     * strings). Measured from the phpunit red (1103), not predicted.
     * Re-pinned 1103→1107 by the W-min107 cluster (M-SERVER-86, 2026-10-31):
     * +4 declared-member WRITES — the two new LibraryControllerTest create()
     * pins each stamp $request->userId and $request->body on a bare
     * `new Request()` — the same sanctioned harness-seed pattern. Zero src/
     * writes added (trim() moves happen on locals/params only). Measured from
     * the phpunit red (1107), not predicted.
     */
    // M-SERVER-05 (+1 write = the new law test's makeRequest() seeding
    // $request->body, the same sanctioned pattern every sibling pin uses).
    // W-min100 / M-SERVER-84 (+3 writes = PageLimitSitesTest::queryRequest()
    // and the two new QuickConnect adminClients pins seeding $request->query
    // on a bare `new Request()` — same sanctioned harness-seed pattern).
    // W-min103 / M-SERVER-08 (+1 write = the new ProfilesControllerTest
    // form-size pin seeding $request->files — same sanctioned pattern; zero
    // src/ writes added).
    // srv-majors M-SERVER-04 (+2 writes = the new envelope law test seeding
    // $request->method + $request->path — same sanctioned harness-seed pattern).
    // W-min107 / M-SERVER-86 (+4 writes = the two new LibraryControllerTest
    // create() pins each seeding $request->userId + $request->body).
    // W-min108 / M-SERVER-06 (+8 writes = the five new
    // WebAuthnControllerFailureCopyTest arms each seeding $request->body,
    // plus the two registration-phase arms that also need $request->userId
    // — same sanctioned harness-seed pattern; zero src/ writes added).
    // W-min108 / M-SERVER-48 (+1 write = the IfRange test's $request->userId
    // seed; its $request->headers[...] seeds are offset-writes counted on the
    // READS denominator above — zero src/ writes added).
    // W-min108 / M-SERVER-78 (+1 write = the single '$request->body = $body;'
    // seed in the Ldap warn test's post() helper — one site, five call
    // invocations; the census counts sites. Zero src/ writes added).
    // W-min109 / M-SERVER-40 (+1 write = the memo test's preflight helper
    // assigning $request->method — one site, three invocations; the headers
    // bracket-writes land on the READS denominator; zero src/ writes added).
    // Deferred #73 (+1 write = the type-branch router pin's
    // '$request->query = ['type' => 'movie'];' seed in
    // WebPortalRouterRatingFilterTest — one site, the sanctioned
    // harness-seed pattern; zero src/ writes added).
    // 2026-11-03 review server__srphp CRITICAL cure (+4 writes = the two new
    // createMarker tests in MediaMarkerOwnershipTest each seed
    // $request->method + $request->rawBody — two sites per test, the
    // sanctioned harness-seed pattern; zero src/ writes added — the src delta
    // there is a READ, counted on the denominator above).
    // Measured from the phpunit red (1123), not predicted.
    // +1 by the 2026-11-03 review server__srphp CRITICAL cure (this commit):
    // the jsonRequest() harness seed in tests/Integration/Auth/
    // AdminPasswordHandoffRealDbTest.php assigns $request->body — one site,
    // the sanctioned harness-seed pattern; zero src/ writes added.
    // Measured from the phpunit red (1124), not predicted.
    // +28 1124→1152 landed unrotated across four cures (disclosed owed
    // landings; per-commit deltas measured by re-running this scan at each
    // tip): +5 1124→1129 with 03bf5c2b (browse types[]+maxRating, review
    // xrepo__server-ui), +8 1129→1137 with 4c81dc91 (CallbackUrl guard,
    // review server__fedev), +12 1137→1149 with a86e0999 (watch-history GET
    // on both wire paths, review xrepo__server-ui), +3 1149→1152 with
    // 8bb435cf (server self-detail GET, review xrepo__server-ui). This cure
    // adds zero sites on either denominator — its file-count +1 is its only
    // census delta. Measured from the phpunit red (1152), not predicted.
    // +4 1152→1156 by the SRV-M18 rework (this commit): the Oidc held-
    // callback test seeds $request->query (1), and the HubToken held-leg
    // test seeds $request->method + $request->path + $request->body (3) —
    // sanctioned harness-seed sites; zero src/ writes added. Measured from
    // the phpunit red (1156), not predicted.
    // +1 1156→1157 by the SRV-M12 cure: its pin test seeds $request->query
    // once (the ?status= admin-list conviction) — a declared member, the S427
    // license intact; zero src/ writes. Measured from the phpunit red (1157),
    // not predicted.
    // +7 1157→1164 by the SRV-M17 cure (boundary test): the harness seeds
    // $request->body (5), $request->path (1) and $request->userId (1) across
    // PasswordChangeRequiredHttpBoundaryTest — sanctioned harness-seed sites;
    // zero src/ writes added. Measured from the phpunit red (1164) in a clean
    // tip worktree plus this diff, not predicted.
    // +6 1164→1170 by the SRV-M18 RW2 cure (this commit): the two new legs in
    // HubTokenControllerTest (resolved-key consult pin, unlinked never-
    // consults-users pin) each seed $request->method + $request->path +
    // $request->body — sanctioned harness-seed sites; zero src/ writes added.
    // Measured from the phpunit red (1170), not predicted.
    // +1 1170→1171 by the INFO-SERVER-49 separator-safety twin pin (this
    // commit): the new query-bearing refusal test in OidcCallbackControllerTest
    // seeds $request->query (1) — sanctioned harness-seed site; zero src/ writes
    // added (probe-proven: the src-only worktree at this change measures 1170
    // green). Measured from the phpunit red (1171), not predicted.
    // +4 1171→1175 by the SRV-m43 wire-boundary tests: the
    // UserRowWireRedactionTest /me + profile-switch harnesses seed
    // $request->userId (2) and the quick-connect harness seeds $request->body
    // + $request->remoteIp (2) — sanctioned harness-seed sites; zero src/
    // writes added. The m43 commit (d0c948b0) measured off a stale b1f13dc1
    // worktree while the INFO-SERVER-49 rotation was still in flight and
    // pinned 1174/460 — re-measured from the phpunit red (1175/461) at the
    // rebased tip 947f7de8 in a clean worktree, forward-corrected in this
    // commit (the 1170→1171 stepped over it mid-flight).
    // +1 1175→1176 by ee526b05 (INFO-SERVER-51 E2 site-1, a foreign lane's
    // AdminHubControllerTest internalFailure harness seeding $request->body —
    // sanctioned harness-seed site; zero src/ writes). That commit shipped
    // with the pin unmoved; measured-red here proves pre-existence: a clean
    // ee526b05 worktree measures 1176 while ALL of this lane's files are
    // reverted (each individually bisected), and this lane's own edits add
    // only getHeader() method calls — not property writes — on Request roots.
    // Rotated forward in the first commit that lands atop it (this one),
    // attribution to the adding change per the 1170→1171 lesson above.
    // +5 1176→1181: SRV-M22 adds the new envelope test's harness — five
    // sanctioned Request property-write seeds (method, path, body; userId,
    // body), zero src/ writes (the cure swaps json payloads, adds no
    // Request sites). Measured from the phpunit red (1181) at tip b815e7d4.
    // +1 1181→1182: the named-service 503 copy lane adds the unwired-router
    // harness's single sanctioned Request property-write seed (userId) in
    // tests/Unit/Server/WebPortal/WebPortalRouterUnwiredServiceCopyTest.php;
    // zero src/ writes (the router cure replaces 503 literals, adds no
    // Request sites — the deleted family held none either, which is why the
    // -16 file sweep moves only the file count). Measured from the phpunit
    // red (1182) at tip c904aa4d, not predicted.
    // +1 1182→1183: SH-012 (tip a0d6c1c2) adds one sanctioned Request
    // property-write seed — the direct legacyRedirect pin in
    // tests/Unit/Server/Workerman/HttpHandlerLegacyRedirectTest.php assigns
    // $request->query to drive the separator law without a full dispatch.
    // Zero src/ writes: the cure edits header composition, adding no Request
    // sites. Measured from the phpunit red (1183) at tip 96a2ee90 — this
    // follow-through re-pin follows the d8cce76c precedent (caught by the
    // lane-closing full-gate pass, not predicted).
    // +14 1183→1197 (CP-003, w28L1): +12 fixture property
    // writes in the new CookieDualEmitTest.php and +2 in AuthControllerTest
    // (the two browser-class fixture headers the intended-scheme-gate
    // adaptation seeds) — per-file token walk base-vs-worktree attributes
    // every delta to test files, zero src/ writes added. Measured from the
    // phpunit red (1197) at 4edc8dc4+this commit, not predicted.
    // +1 1197→1198 (CP-003, w28L1 follow-through): the TokenTtlEnforcementTest
    // refreshCookies() fixture gains one sanctioned $request->headers
    // property-write seed (the browser-class Origin/Host pair the refresh
    // cookie-rotation law now requires). Zero src/ writes. Measured from the
    // phpunit red (1198), not predicted.
    // +5 1198→1203 (w28L1 R2, DD M1): five $request->body fixture seeds in
    // the new CookieDualEmitTest LDAP legs (two per master-off leg). Zero
    // src/ writes added. Measured from the phpunit red (1203), not predicted.
    // +1 1203→1204 (w28L1 R2, DD M2): the OIDC cookie harness seeds
    // $request->query (whole-property write on a recognized root). Zero src/
    // writes added. Measured from the phpunit red (1204), not predicted.
    // +5 1204→1209 (w22L2 SH-003): the ExceptionMessageContainmentTest request()
    // harness seeds $request->method/path/userId/body/query (five whole-property
    // writes on a recognized root, one helper serving every sentinel leg). Zero
    // src/ writes added. Measured from the phpunit red (1209), not predicted.
    // +3 1209→1212 (w22L2 SH-023): the WebPortalRouterSearchTotalTest fixtures
    // seed $request->query (request()), plus $request->userId and
    // $request->profileId in authedRequest() for the by-marker legs (three
    // whole-property writes on a recognized root). Zero src/ writes added.
    // Measured from the phpunit red (1212), not predicted.
    // +7 1223→1230 (CP-008, w31L1): seven whole-property Request-root seeds in
    // the CookieDualEmitTest grace/watermark additions ($deviceRequest->path+
    // body, $refreshRequest->cookies, $request->cookies/body and the two
    // $request->userId seeds the bearer-path re-delivery leg needs). The three
    // NEW files contribute ZERO (CsrfMatrixTest drives raw request lines; the
    // real-socket harness speaks on wires, not on Request objects). The 1212→
    // 1223 band carried no rungs when this lane measured (the documented
    // missing-step pattern named at the file's 671-note); this rung states the
    // full delta from the measured red, not a reconstruction of the band.
    // Zero src/ writes added. Measured from the phpunit red (1230), not
    // predicted.
    // +1 1230→1231 (CP-029 / D-1a): RequestAuthenticator's family fill — the
    // single `$request->tokenSessionId = …` assignment that publishes the
    // validated `sid` claim onto the request (src/Server/Http/
    // RequestAuthenticator.php); the controller legs only READ it. Measured
    // from the phpunit red (1231), not predicted.
    // +7 1231→1238 (minors round): measured from the phpunit red, declared members.
    // +26 1238→1264 (perf/C round 5): the branch's declared-member writes, all in test and
    // fixture files (ApplicationScheduleGateTest, PreRouterFastPathsAccessScheduleTest,
    // PreRouterFastPathsArtworkTest, QuickConnectControllerTest, TranscodeFileServerCacheTest,
    // tests/Support/Browser/s295-head-body-server.php). Measured from the phpunit red at 1264.
    // +3 1264→1267 (perf/C relayUnmapped fix): the relay consumer's write, plus one write each
    // in RelayImageDispatchTest and ApplicationScheduleGateTest, now that relayUnmapped is declared.
    // +3 1267→1270 (perf/C gate-profile fix): Application::scheduleGateFor() publishes the tested
    // profile as `$request->gatedProfileId = …`, plus two writes in ApplicationScheduleGateTest (a
    // `relayUnmapped` seed and a `query` seed on the relayed-token case). Measured from the phpunit red.
    // +3 1270→1273 (perf/C relay token gate test): RelayConsumerTest's mapped-principal case seeds
    // `$use->method`, `$use->path` and `$use->query` on a Request, to check the minted token on use.
    // Measured from the phpunit red ("1273 is identical to 1270").
    // 1273→1274 (the merge of perf/A, perf/B, perf/C and perf/D onto master, HEAD b1870af9):
    // the merged tree's declared-member write count, measured from the phpunit red ("1274").
    // +41 1274→1315 (census-rotate closeout, measured at 016ea759): the whole drift since the pins
    // were last green (0c4ab6e6) — every rung whole-property writes on recognized Request roots in
    // test and fixture files. Pre-program: 0dcdccf8 +3 (stream-memo builder seeds method/path/
    // userId). Program era: 379ea2bf +16 (stats-clamp fixtures' body/query seeds), a2aa8ad9 +6
    // (since query/body seeds; that commit's tree already measured 514/1299 with these pins red),
    // 3b010225 +2 (W4 EnvelopeWireCorpusTest method/headers), c04196a0 +5 (playback from/to seeds),
    // 80b7e557 +2 (A-13 parity helper seeds), 7506f306 +4 (DECODE-ADOPT method/body/method/
    // rawBody), 2d2ac30b +3 (ENVELOPES-B3 path/headers/path). Measured from the phpunit red (1315),
    // not predicted; per-delta attribution in /tmp/opencode/refactor-exec-1119/SRV-CENSUS-ROTATE.md.
    // +3 1315→1318 (cohort-5a unrotated own-delta, measured at 1b3db98d): three whole-property
    // seeds on a recognized Request root, both in cohort-5a oracle files — 941dca55 +1
    // ($request->userId, W4 AccountLinkControllerTest), 09e64fbf +2 ($request->userId +
    // $request->profileId, W5 WebPortalRouterWatchHistoryGetTest; names measured via git show).
    // TXMUTEX-A disclosed this leg red at 1316 (measured before 09e64fbf landed). The reads
    // leg measured UNCHANGED at its pin (517) and the files leg at its pin (2207) — both stay. Zero
    // src/ writes added. Measured from the phpunit red (1318), not predicted; per-file attribution
    // table in /tmp/opencode/refactor-exec-1119/SRV-ROWMAP.md §COHORT-5B.
    // S-server-devices-10 (2026-12-02) +3 1318→1321: measured from this lane's phpunit red, the
    // delta is FULLY PRE-EXISTING, not caused by it. A reflection replica of this scanner over
    // `git archive 722d0364` measured 1321 declared writes at the lane-start tip (pin was stale +3
    // there already — foreign Request-root seeds landed unrotated between this pin's last rotation
    // and 722d0364), and the same replica over the post-deletion working tree measures 1321 too:
    // this lane's deletions contribute net ZERO Request-root writes (the deleted
    // phantom control-path clients never touch a $request root; the removed shim and
    // mount ceremony wrote none). Reads leg re-verified unchanged at 517. Re-pinned to restore
    // guard equality (drift-parent commits are history; a red-by-design census reddens every later
    // lane — the W3-FORKINVENTORY lesson); attribution: replica scan logs, lane S-server-devices-10.
    // S-server-http-09 r1 fix (2026-12-04) +54 1321->1375: the whole unrotated foreign Request-root
    //   seed drift measured in a CLEAN CLONE at the final tip with this step's files on disk (this
    //   step's own delta is zero — the appended router conviction writes no $request root; the
    //   03b875a4 1321->1318 rotation it replaces was false-to-disk, correction under the files-leg
    //   staircase entry above). Measured from the phpunit red (1375), not predicted; reads leg and
    //   both posture zeros re-verified untouched in the same run.
    // S-server-auth-04 convergent seat (2026-12-02) +10 1375->1385: measured from
    // my own phpunit red (1385) in a CLEAN /tmp clone at the landing tip, not
    // predicted. Split: +8 already lived at a4a2ba83^ (09fcca75 measured 1383 —
    // foreign Request-root seeds landed unrotated, same drift class as the files
    // leg entry above); a4a2ba83 (auth-04) adds the remaining +2, its boundary
    // tests seeding $request writes on Request roots. b10055b5 (once-045) moves no
    // PHP path. Files leg rotated 2235->2240 in this same commit; reads leg 517
    // and both posture zeros re-verified untouched in the confirming run.
    // S-server-devices-15 (2026-12-02) +5 1385->1390: measured from the phpunit red
    // (1390) in the same CLEAN detached worktree at f9e240d7, not predicted. Split:
    // +4 already lived at the HEAD baseline (the pristine worktree measured 1389
    // against the stale 1385 pin — foreign unrotated Request-root writes, same
    // drift class as the files leg above). This step adds +1:
    // AdminHubControllerPortForwardTest.php's request() helper seeds $request->body
    // once, the same idiom the sibling AdminHubControllerTest has long carried.
    // Both posture zeros re-verified untouched in the confirming green run.
    // S-server-platform-03 (2026-12-02) +16 1390->1406: measured from the phpunit red
    // (1406), not predicted. Split, attributed via a git-archive HEAD probe of the
    // same commit this lands on (bd2a3f9a clean export measured 1401 against the
    // stale 1390 pin): +11 foreign unrotated Request-root writes already lived at
    // the baseline — the exact drift class named by S-server-devices-15 two rows
    // above — and this step adds +5: BackupControllerQueueDoorTest.php's request()
    // helper assigns five declared members (method/path/userId/body/query), the
    // same seed idiom this staircase has carried since its first re-pin.
    // Both posture zeros re-verified untouched in the confirming green run.
    // S-server-http-18 (2026-12-02) +1 1406->1407: measured from the phpunit red
    // (1407), not predicted. RequestTest's new dig-equivalence property seeds
    // $request->headers directly (a declared member), the same fixture-seed idiom
    // this staircase has carried since its first re-pin. Posture zeros untouched.
    // S-server-http-01 (2026-12-05) +6 1407->1413: measured from the phpunit red
    // on the rebased tree (1413), not predicted. All six are new test-file seeds on declared members,
    // the S427 license intact: HttpHandlerAnonPageDispatchPinTest's dispatchPath
    // helper (path/query) and HttpHandlerWiringTest's two sharedUi-memo dispatch
    // requests (path/query ×2). The src change itself writes no Request root.
    // The undeclared/dynamic posture legs passed unmodified in the confirming run.
    // S-server-plugins-06 (2026-12-02) 1413->1417: measured-from-red at the
    // rebased tip; the +4 writes arrived with the post-base origin chain
    // (metadata-10/http-03 era) and could not self-pin while the suite was
    // repo-fatally broken at origin tip — this lane's cure exposed the drift.
    // S-server-devices-04 (2026-12-02) +5 1417->1422: measured from the phpunit
    // red (1422), not predicted. All five are the CastPushTargetValidationTest
    // request() helper seeding declared members (method/path/remoteIp/body/
    // userId), the same fixture-seed idiom this staircase has carried since its
    // first re-pin. The src change itself writes no Request root; reads leg 527
    // untouched; both posture zeros passed unmodified in the confirming run.
    // S-server-devices-04-r1 (2026-12-02) +3 1422->1425: measured from the
    // phpunit red (1425), not predicted. All three are the [r1] cure's
    // Host-authority fixture seeds — CastPushTargetValidationTest::request(),
    // RendererListControllerTest::dispatch() and RokuControllerTest::dispatch()
    // each gained a $request->headers assignment (a declared member), the same
    // fixture-seed idiom this staircase has carried since its first re-pin.
    // The src cure itself writes no Request root; reads leg 527 untouched;
    // both posture zeros passed unmodified in the confirming run.
    // S-server-once-27 (2026-12-03) +3 1425->1428: measured from the phpunit
    // red (1428), not predicted. All three are the readiness fixture's
    // request() helper seeding declared members (method/path/remoteIp) in the
    // new ReadinessEndpointTest — the same fixture-seed idiom this staircase has
    // carried since its first re-pin. The src change writes no Request root
    // (probeDatabase never touches a Request; the route closure's $request
    // param stays unread); reads leg 527 untouched; both posture zeros passed
    // unmodified in the confirming run.
    // S-server-platform-05 (2026-12-05) +9 1428->1437: INHERITED drift, not
    // this step's lines — a detached baseline worktree at origin bb5b9904
    // (pristine, no step edits) measures 1437 against the 1428 pin: some lane
    // between the S431 pin era and the tip joined nine write sites unrotated
    // (the gate's own red at origin: 'Failed asserting that 1437 is identical
    // to 1428', captured this date; the files leg equally measured 2294 against
    // 2293, same unrotated-drift class). This step's own Request-root delta is
    // the controller's $request->body READ only (+1 on the READS leg, rotated
    // above; the diff walk added zero literal write sites). Rotated from the
    // phpunit red (1437), not predicted.
    // S-server-stream-02 (2026-12-06) +6 1437->1443: INHERITED drift, not this
    // step's lines — a throwaway detached worktree at origin 8ae9d36d (pristine,
    // no step edits) measures 1443 against the 1437 pin, while the same leg is
    // green (1437) at 88150c61: all six joined unrotated in that window. +2 are
    // the once-31 cluster (1ce7ba68 + 63b34845) — tests/Unit/Server/Http/
    // Controllers/MediaItemControllerTest.php gained a $request->query and a
    // $hevcRequest->query fixture seed (the token scanner counts any T_VARIABLE
    // typed Request, declared-member seeds, the idiom this staircase has carried
    // since its first re-pin); +4 are b6528587 (S-server-stream-24) —
    // tests/Unit/Server/Http/Middleware/
    // StreamLimitSignedTokenCountingTest.php:132-135 $request->method/path/
    // headers/query. This step's Recorder/config delta writes no Request root;
    // the READS leg (531) and both posture zeros passed unmodified in the
    // confirming run. Rotated from the phpunit red (1443), not predicted.
    // +4 are the playlist carryover family (a441bfef + 841982af export/import
    // tests: declared-root $request->userId / $request->body seeds, two each,
    // file-set adjudicated against 7510c8ba). Rotated from the phpunit red
    // (1447), not predicted.
    // +1 is S-server-once-35b: the $request->userId fixture seed in
    // tests/Unit/Server/Http/Controllers/MusicControllerLyricsReplayGainTest.php
    // (declared-token seed on a Request-typed variable — the idiom this
    // staircase has carried since its first re-pin). Rotated from the phpunit
    // red (1448), not predicted.
    // -14 is NOT this step: S-server-once-34's delta writes ZERO Request-root
    // properties (added-line probe across the whole diff — src AND tests —
    // counts none; the people rails only read $request->queryString() method
    // calls and the declared userId READ ledgered above). The tree at base
    // 944d665f measures 1442 against the committed 1456: pre-existing origin
    // drift (the retroactive-catch class this staircase and the adopters
    // counter both document), red before any file of this step existed.
    // Absorbed here so the count is once again the measured truth; rotated
    // from the phpunit red on this step tree (1442), not predicted.
    // +16 are S-server-once-37: the $request->method / $request->path /
    // $request->userId / $request->query declared-property seeds in
    // tests/Unit/LiveTv/LiveTvMemberRoutesTest.php — the member-rail harness
    // builds Requests by direct assignment, the family idiom. Rotated from
    // the phpunit red (1458), not predicted.
    // +1 is S-server-once-37b: the $request->userId = $userId fixture seed in
    // the post() helper of tests/Unit/Server/Http/Controllers/
    // Admin/AdminLiveTvControllerBehaviorTest.php — declared-token seed on a
    // Request-typed variable, the idiom this staircase has carried since its
    // first re-pin. Rotated from the phpunit red (1459), not predicted.
    // +5 are S-ui-admin-28 server leg: the $request->query = [...] fixture
    // seeds of the five new pagination tests in tests/Unit/Server/Http/
    // Controllers/Admin/AdminUserControllerTest.php — declared-token seeds,
    // the idiom this staircase has carried since its first re-pin. Rotated
    // from the phpunit red (1464), not predicted.
    // +5 are phlix-server__http::S-http-043: the `$request->method`/`->path`/
    // `->userId` fixture seeds of the new ArtworkByteResponderTest request
    // helper and the two `$request->headers = ["If-None-Match" => ...]` seeds
    // of its 304 arms — declared-token seeds, the idiom this staircase has
    // carried since its first re-pin. Rotated from the phpunit red (1469),
    // not predicted.
    // +3 are phlix-plugin-lastfm::S-lastfm-023: the three `$request->userId`
    // fixture seeds of the new status() tests in tests/Unit/Server/Http/
    // Controllers/Admin/LastfmControllerTest.php — declared-token seeds, the
    // idiom this staircase has carried since its first re-pin. Rotated from
    // the phpunit red (1472), not predicted.
    // +3 are phlix-server__auth::S-auth-007: the three `$request->body = [...]`
    // fixture seeds of the new lookalike-host, exact-loopback and
    // credentials-400 tests in tests/Unit/Plugins/Oidc/
    // OidcAdminControllerTest.php — declared-token seeds, the idiom this
    // staircase has carried since its first re-pin. The census file is not
    // named by the seat's Files list (the standing seat-path drift class);
    // the rotation belongs to d050099c by law but was MISSED there; this
    // forward-fix carries it, rotated from the measured red (1475), not
    // predicted, and is disclosed in the landing.
    // +3 are phlix-server__http::S-http-022: the `$request->method`/`->path`/
    // `->headers` fixture seeds of the new request() helper in tests/Unit/
    // Server/Http/Middleware/StreamLimitProfileMemoTest.php — declared-token
    // seeds, the idiom this staircase has carried since its first re-pin.
    // Rotated from the measured red (1478), not predicted.
    // +1 is phlix-server__http::S-http-023: the `$request->method =
    // strtoupper($request->method)` write-back in Router::dispatch() (finding
    // phlix-server-http-030) — a write to a DECLARED member on a Request root,
    // the same shape every http-030 sibling site in this staircase is. It is a
    // write and not merely a local because markHeadOnly(), the 405 envelope and
    // the HEAD/PUT handler arms all read $request->method downstream. Rotated
    // from the measured red (1479), not predicted.
    // +4 are phlix-server__http::S-http-027: the `$request->userId` fixture seed
    // of the transcode leg and the `$request->method`/`->path`/`->userId` seeds of
    // the stream leg in tests/Unit/Server/Http/FilesizeUnmeasurableArmTest.php —
    // declared-token seeds, the idiom this staircase has carried since its first
    // re-pin. Rotated from the measured red (1483), not predicted.
    private const EXPECTED_DECLARED_WRITES = 1483;

    /** Census numbers 3 and 4 — the posture claims; never re-pin, fix source. */
    private const EXPECTED_DYNAMIC_READS = 0;
    private const EXPECTED_DYNAMIC_WRITES = 0;

    /**
     * Files carved out of SITE scanning (never out of the estate count): the
     * S427 guard test probes the dynamic tripwire on purpose, and this test
     * spells the shapes in prose. The original census ran on a tree where
     * neither file existed; excluding them reproduces its scope, not its bugs.
     */
    private const GUARD_FIXTURE_FILES = [
        'tests/Unit/Server/Http/RequestDynamicPropertyGuardTest.php',
        'tests/Unit/Server/Http/RequestDynamicPropertyCensusExecutableTest.php',
    ];

    /** Estate path segments that are not first-party PHP. */
    private const EXCLUDED_SEGMENTS = ['vendor', 'node_modules'];

    /** Tokens that never carry meaning for any rule here. */
    private const IGNORED_TOKENS = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];

    /**
     * The whole-estate scan, computed once per PHPUnit process.
     *
     * @var array{
     *     files: int,
     *     declaredReads: int,
     *     declaredWrites: int,
     *     undeclaredReads: list<string>,
     *     undeclaredWrites: list<string>,
     *     dynamicReads: list<string>,
     *     dynamicWrites: list<string>,
     * }|null
     */
    private static ?array $census = null;

    public function testTheEstateFileCountIsPinned(): void
    {
        $this->assertSame(
            self::EXPECTED_PHP_FILES,
            self::census()['files'],
            'S431 [' . self::EXECUTABLE_CENSUS_TOKEN . ']: the estate now holds a different '
            . 'number of first-party PHP files than the '
            . 'pinned census denominator. A file joined or left the tree — update '
            . 'EXPECTED_PHP_FILES in the same commit (the enumeration must not drift silently; '
            . 'that silence is the exact defect S431 was spawned to end).',
        );
    }

    public function testTheDeclaredPropertyReadDenominatorIsPinned(): void
    {
        $this->assertSame(
            self::EXPECTED_DECLARED_READS,
            self::census()['declaredReads'],
            'S431: the count of declared-member property READS on Request roots changed. '
            . 'A Request property read was added or removed — update EXPECTED_DECLARED_READS '
            . 'in the same commit and re-check that the S427 census license (all reads on '
            . 'declared members) still holds: the undeclared-read test in this file, not '
            . 'this number, is what guards that.',
        );
    }

    public function testTheDeclaredPropertyWriteDenominatorIsPinned(): void
    {
        $this->assertSame(
            self::EXPECTED_DECLARED_WRITES,
            self::census()['declaredWrites'],
            'S431: the count of declared-member property WRITES on Request roots changed. '
            . 'Update EXPECTED_DECLARED_WRITES in the same commit (S427 licensed the guard '
            . 'against "1,037 declared write sites" — the executable number governs now).',
        );
    }

    /**
     * Posture claim, census number 3: zero dynamic-NAME reads (`->$k`,
     * `->{$expr}`) on Request roots. THIS is the test a planted S271-shaped
     * read reddens, naming the exact `file:line`.
     */
    public function testZeroDynamicPropertyReadsSurviveOnRequestRoots(): void
    {
        $found = self::census()['dynamicReads'];

        $this->assertSame(
            self::EXPECTED_DYNAMIC_READS,
            count($found),
            'S431: dynamic-NAME property reads on Request roots survived — the '
            . '`$request->$name` / `->{$expr}` shape. S271\'s `jsonBody` was invisible to PHPStan at any '
            . 'level exactly because the name is not in the source text; the S427 census '
            . 'measured zero such sites and that zero is what licenses the throwing __get. '
            . 'Remedy: read a declared member. Offending sites: ' . implode('; ', $found),
        );
    }

    /** Posture claim, census number 4: zero dynamic-name writes. */
    public function testZeroDynamicPropertyWritesSurviveOnRequestRoots(): void
    {
        $found = self::census()['dynamicWrites'];

        $this->assertSame(
            self::EXPECTED_DYNAMIC_WRITES,
            count($found),
            'S431: dynamic-NAME property WRITES on Request roots survived. Request declares '
            . 'no magic properties and no __set — such a write silently creates a dynamic slot '
            . '(PHP 8.2 deprecation territory) and reopens the exact bug class S427 closed. '
            . 'Offending sites: ' . implode('; ', $found),
        );
    }

    /**
     * The census invariant under the denominators: every NAMED property site
     * on a Request root references one of the 17 declared members. This is
     * the executable form of "331 reads — ALL on declared members" and of
     * "1,037 writes all declared": a static-name `jsonBody` anywhere —
     * guarded or not — names itself here (S271's shape in new code).
     */
    public function testEveryNamedPropertySiteOnRequestRootsIsADeclaredMember(): void
    {
        $readOffenders = self::census()['undeclaredReads'];
        $writeOffenders = self::census()['undeclaredWrites'];

        $this->assertSame(
            [],
            $readOffenders,
            'S431: property READS of undeclared names on Request roots exist. An unguarded '
            . 'one now throws LogicException at run time (the S427 tripwire); a `?? $default` '
            . 'one stays the S271 silent-null bug — either way it must be rewritten against '
            . 'a declared member (->body carries the decoded request body). Offenders: '
            . implode('; ', $readOffenders),
        );

        $this->assertSame(
            [],
            $writeOffenders,
            'S431: property WRITES to undeclared names on Request roots exist — silently '
            . 'dynamic slots, the same bug class from the other side. Offenders: '
            . implode('; ', $writeOffenders),
        );
    }

    /**
     * One tokenise-inspect-discard pass over the estate.
     *
     * @return array{
     *     files: int,
     *     declaredReads: int,
     *     declaredWrites: int,
     *     undeclaredReads: list<string>,
     *     undeclaredWrites: list<string>,
     *     dynamicReads: list<string>,
     *     dynamicWrites: list<string>,
     * }
     */
    private static function census(): array
    {
        if (self::$census !== null) {
            return self::$census;
        }

        $root = dirname(__DIR__, 4);

        $files = 0;
        $declaredReads = 0;
        $declaredWrites = 0;
        $undeclaredReads = [];
        $undeclaredWrites = [];
        $dynamicReads = [];
        $dynamicWrites = [];

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS),
        );

        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $path = $file->getPathname();
            $relative = substr($path, strlen($root) + 1);

            $segments = explode('/', $relative);
            if (array_intersect(self::EXCLUDED_SEGMENTS, $segments) !== []) {
                continue;
            }

            $files++;

            if (in_array($relative, self::GUARD_FIXTURE_FILES, true)) {
                continue;
            }

            /** @var list<array{0: int, 1: string, 2: int}|string> $tokens */
            $tokens = token_get_all((string) file_get_contents($path));

            $site = self::tokenizeRequestRoots($tokens, $relative);

            $declaredReads += $site['declaredReads'];
            $declaredWrites += $site['declaredWrites'];
            $undeclaredReads = array_merge($undeclaredReads, $site['undeclaredReads']);
            $undeclaredWrites = array_merge($undeclaredWrites, $site['undeclaredWrites']);
            $dynamicReads = array_merge($dynamicReads, $site['dynamicReads']);
            $dynamicWrites = array_merge($dynamicWrites, $site['dynamicWrites']);

            unset($tokens);
        }

        sort($undeclaredReads);
        sort($undeclaredWrites);
        sort($dynamicReads);
        sort($dynamicWrites);

        self::$census = [
            'files' => $files,
            'declaredReads' => $declaredReads,
            'declaredWrites' => $declaredWrites,
            'undeclaredReads' => $undeclaredReads,
            'undeclaredWrites' => $undeclaredWrites,
            'dynamicReads' => $dynamicReads,
            'dynamicWrites' => $dynamicWrites,
        ];

        return self::$census;
    }

    /**
     * Per-file: resolve aliases, infer Request roots per scope, classify sites.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     * @return array{
     *     declaredReads: int,
     *     declaredWrites: int,
     *     undeclaredReads: list<string>,
     *     undeclaredWrites: list<string>,
     *     dynamicReads: list<string>,
     *     dynamicWrites: list<string>,
     * }
     */
    private static function tokenizeRequestRoots(array $tokens, string $relative): array
    {
        $count = count($tokens);
        $inRequestFile = $relative === 'src/Server/Http/Request.php';

        [$namespace, $aliasMap] = self::namespaceAndImports($tokens);

        $scopes = self::functionScopes($tokens);

        $scopeRoots = [-1 => []];

        foreach ($scopes as $si => $scope) {
            foreach (self::rootsDeclaredInParams($tokens, $scope, $aliasMap, $namespace, $inRequestFile) as $var) {
                $scopeRoots[$si][$var] = true;
            }
            foreach (
                self::rootsDeclaredInDocblock((string) $scope['doc'], $aliasMap, $namespace, $inRequestFile) as $var
            ) {
                $scopeRoots[$si][$var] = true;
            }
        }

        if ($inRequestFile) {
            foreach (array_keys($scopes) as $si) {
                $scopeRoots[$si]['$this'] = true;
            }
        }

        $namedFns = [];
        foreach ($scopes as $si => $scope) {
            $name = $scope['name'];
            if ($name !== null) {
                $namedFns[$name] ??= $si;
            }
        }

        $visible = static function (int $idx) use ($scopes, &$scopeRoots): array {
            $vars = $scopeRoots[-1] ?? [];
            foreach ($scopes as $si => $scope) {
                if ($idx > $scope['body'][0] && $idx < $scope['body'][1]) {
                    foreach ($scopeRoots[$si] ?? [] as $var => $_) {
                        $vars[$var] = true;
                    }
                }
            }

            return $vars;
        };

        $isRequestExpr = static function (
            array $tokens,
            int $v
        ) use (
            $count,
            $aliasMap,
            $namespace,
            $inRequestFile
        ): bool {
            if ($v >= $count || !is_array($tokens[$v])) {
                return false;
            }
            if ($tokens[$v][0] === T_NEW) {
                $w = self::nextSignificant($tokens, $v + 1);

                return $w !== null && self::nameTargets($tokens[$w], $aliasMap, $namespace, $inRequestFile);
            }
            if (in_array($tokens[$v][0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                $colon = self::nextSignificant($tokens, $v + 1);
                if ($colon === null || !is_array($tokens[$colon]) || $tokens[$colon][0] !== T_DOUBLE_COLON) {
                    return false;
                }
                $method = self::nextSignificant($tokens, $colon + 1);

                return $method !== null && is_array($tokens[$method]) && $tokens[$method][0] === T_STRING
                    && in_array($tokens[$method][1], ['fromGlobals', 'fromWorkerman'], true)
                    && self::nameTargets($tokens[$v], $aliasMap, $namespace, $inRequestFile);
            }

            return false;
        };

        // Fixed point: assignments and same-file factory call sites.
        $factories = [];
        for ($iteration = 0; $iteration < 8; $iteration++) {
            $changed = false;
            $factories = self::computeFactories($tokens, $scopes, $namedFns, $visible, $isRequestExpr);

            foreach ($scopes as $si => $scope) {
                [$bodyOpen, $bodyClose] = $scope['body'];
                for ($j = $bodyOpen; $j < $bodyClose; $j++) {
                    $t = $tokens[$j];
                    if (!is_array($t) || $t[0] !== T_VARIABLE) {
                        continue;
                    }
                    $eq = self::nextSignificant($tokens, $j + 1);
                    if ($eq === null || $tokens[$eq] !== '=') {
                        continue;
                    }
                    $v = self::nextSignificant($tokens, $eq + 1);
                    if ($v === null) {
                        continue;
                    }

                    $mark = $isRequestExpr($tokens, $v);

                    if (!$mark && is_array($tokens[$v]) && $tokens[$v][0] === T_CLONE) {
                        $w = self::nextSignificant($tokens, $v + 1);
                        $mark = $w !== null && is_array($tokens[$w]) && $tokens[$w][0] === T_VARIABLE
                            && isset($visible($bodyOpen)[$tokens[$w][1]]);
                    } elseif (!$mark && is_array($tokens[$v]) && $tokens[$v][0] === T_VARIABLE) {
                        $next = self::nextSignificant($tokens, $v + 1);
                        $chain = $next !== null && is_array($tokens[$next])
                            && in_array(
                                $tokens[$next][0],
                                [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON],
                                true
                            );
                        if (!$chain) {
                            $mark = isset($visible($bodyOpen)[$tokens[$v][1]])
                                || ($next !== null && is_array($tokens[$next]) && $tokens[$next][0] === T_COALESCE
                                    && self::afterCoalesced($tokens, $next, $isRequestExpr));
                        } else {
                            $call = self::callShape($tokens, $v);
                            $mark = $call !== null && isset($factories[$call]);
                        }
                    } elseif (
                        !$mark && is_array($tokens[$v])
                        && in_array($tokens[$v][0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)
                    ) {
                        $call = self::callShape($tokens, $v);
                        $mark = $call !== null && isset($factories[$call]);
                    }

                    if ($mark && !isset($scopeRoots[$si][$t[1]])) {
                        $scopeRoots[$si][$t[1]] = true;
                        $changed = true;
                    }
                }
            }

            if (!$changed && $iteration > 0) {
                break;
            }
        }

        $out = [
            'declaredReads' => 0,
            'declaredWrites' => 0,
            'undeclaredReads' => [],
            'undeclaredWrites' => [],
            'dynamicReads' => [],
            'dynamicWrites' => [],
        ];

        for ($j = 0; $j < $count; $j++) {
            $t = $tokens[$j];
            if (!is_array($t) || $t[0] !== T_VARIABLE) {
                continue;
            }
            if (!isset($visible($j)[$t[1]])) {
                continue;
            }
            $op = self::nextSignificant($tokens, $j + 1);
            if (
                $op === null || !is_array($tokens[$op])
                || !in_array($tokens[$op][0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true)
            ) {
                continue;
            }
            $name = self::nextSignificant($tokens, $op + 1);
            if ($name === null) {
                continue;
            }
            $site = $relative . ':' . $t[2];

            $nm = $tokens[$name];

            if (is_array($nm) && $nm[0] === T_VARIABLE) {
                $after = self::nextSignificant($tokens, $name + 1);
                $isWrite = $after !== null && is_array($tokens[$after])
                    && in_array($tokens[$after][0], self::ASSIGN_OPERATORS, true);
                if ($isWrite) {
                    $out['dynamicWrites'][] = $site;
                } else {
                    $out['dynamicReads'][] = $site;
                }

                continue;
            }

            if ($nm === '{') {
                // `->{$expr}` — a property-read of a computed name. Find the
                // matching `}` and classify by what follows it.
                $depth = 0;
                $close = null;
                for ($k = $name; $k < $count; $k++) {
                    if (
                        $tokens[$k] === '{'
                        || (is_array($tokens[$k])
                            && in_array($tokens[$k][0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))
                    ) {
                        $depth++;
                    } elseif ($tokens[$k] === '}') {
                        $depth--;
                        if ($depth === 0) {
                            $close = $k;
                            break;
                        }
                    }
                }
                $after = $close === null ? null : self::nextSignificant($tokens, $close + 1);
                $isWrite = $after !== null && (
                    $tokens[$after] === '='
                    || (is_array($tokens[$after]) && in_array($tokens[$after][0], self::ASSIGN_OPERATORS, true))
                );
                if ($isWrite) {
                    $out['dynamicWrites'][] = $site;
                } else {
                    $out['dynamicReads'][] = $site;
                }

                continue;
            }

            if (!is_array($nm) || !in_array($nm[0], [T_STRING, T_ARRAY, T_CLASS], true)) {
                continue;
            }
            $propertyName = $nm[1];
            $after = self::nextSignificant($tokens, $name + 1);
            if ($after === null) {
                continue;
            }
            if ($tokens[$after] === '(') {
                continue; // method call
            }
            $isWrite = $tokens[$after] === '='
                || (is_array($tokens[$after]) && in_array($tokens[$after][0], self::ASSIGN_OPERATORS, true));
            $isDeclared = in_array($propertyName, self::DECLARED_MEMBERS, true);

            if ($isWrite) {
                if ($isDeclared) {
                    $out['declaredWrites']++;
                } else {
                    $out['undeclaredWrites'][] = $site . ' ' . $propertyName;
                }
            } elseif ($isDeclared) {
                $out['declaredReads']++;
            } else {
                $out['undeclaredReads'][] = $site . ' ' . $propertyName;
            }
        }

        return $out;
    }

    /** Compound/plain assignment operator ids beyond the `'='` char token. */
    private const ASSIGN_OPERATORS = [
        T_PLUS_EQUAL, T_MINUS_EQUAL, T_MUL_EQUAL, T_DIV_EQUAL, T_MOD_EQUAL,
        T_CONCAT_EQUAL, T_COALESCE_EQUAL, T_POW_EQUAL, T_SL_EQUAL, T_SR_EQUAL,
        T_AND_EQUAL, T_OR_EQUAL, T_XOR_EQUAL,
    ];

    /**
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     * @return array{0: string, 1: array<string,string>}
     */
    private static function namespaceAndImports(array $tokens): array
    {
        $count = count($tokens);
        $namespace = '';
        $aliasMap = [];

        for ($i = 0; $i < $count; $i++) {
            $t = $tokens[$i];
            if (!is_array($t)) {
                continue;
            }
            if ($t[0] === T_NAMESPACE) {
                for ($j = $i + 1; $j < $count; $j++) {
                    $q = $tokens[$j];
                    if (is_array($q) && in_array($q[0], [T_STRING, T_NAME_QUALIFIED], true)) {
                        $namespace = $q[1];
                        break;
                    }
                    if (!is_array($q) && ($q === ';' || $q === '{')) {
                        break;
                    }
                }
            }
            if ($t[0] !== T_USE) {
                continue;
            }
            $prev = self::prevSignificant($tokens, $i);
            if ($prev !== null && is_array($tokens[$prev]) === false && $tokens[$prev] === ')') {
                continue; // closure `use (...)`
            }
            for ($j = $i + 1; $j < $count; $j++) {
                $q = $tokens[$j];
                if (!is_array($q)) {
                    if ($q === ';') {
                        break;
                    }
                    continue;
                }
                if ($q[0] === T_FUNCTION || $q[0] === T_CONST) {
                    for (; $j < $count; $j++) {
                        $r = $tokens[$j];
                        if (!is_array($r) && $r === ';') {
                            break;
                        }
                    }
                    break;
                }
                if (in_array($q[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                    $fqn = ltrim($q[1], '\\');
                    $as = self::nextSignificant($tokens, $j + 1);
                    if ($as !== null && is_array($tokens[$as]) && $tokens[$as][0] === T_AS) {
                        $alias = self::nextSignificant($tokens, $as + 1);
                        if ($alias !== null && is_array($tokens[$alias])) {
                            $aliasMap[strtolower($tokens[$alias][1])] = $fqn;
                            $j = $alias;
                        }
                    } else {
                        $aliasMap[strtolower(self::shortName($fqn))] = $fqn;
                    }
                }
            }
        }

        return [$namespace, $aliasMap];
    }

    /**
     * Every T_FUNCTION/T_FN with a body: name, param range, body range, docblock.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     * @return list<array{name: string|null, params: array{0:int,1:int}, body: array{0:int,1:int}, doc: string|null}>
     */
    private static function functionScopes(array $tokens): array
    {
        $count = count($tokens);
        $scopes = [];

        for ($i = 0; $i < $count; $i++) {
            $t = $tokens[$i];
            if (!is_array($t) || !in_array($t[0], [T_FUNCTION, T_FN], true)) {
                continue;
            }
            $isArrow = $t[0] === T_FN;

            $name = null;
            $probe = self::nextSignificant($tokens, $i + 1);
            if ($probe !== null && is_array($tokens[$probe]) && $tokens[$probe][0] === T_STRING) {
                $name = $tokens[$probe][1];
            }

            $pOpen = null;
            for ($j = $i + 1; $j < $count; $j++) {
                if ($tokens[$j] === '(') {
                    $pOpen = $j;
                    break;
                }
            }
            if ($pOpen === null) {
                continue;
            }
            $pClose = self::matching($tokens, $pOpen, '(', ')');
            if ($pClose === null) {
                continue;
            }

            $bodyOpen = null;
            $bodyClose = null;
            for ($j = $pClose + 1; $j < $count; $j++) {
                $q = $tokens[$j];
                if ($isArrow && $q === '=>') {
                    $depth = 0;
                    for ($k = $j + 1; $k < $count; $k++) {
                        $r = $tokens[$k];
                        if ($r === '(' || $r === '[') {
                            $depth++;
                        } elseif ($r === ')' || $r === ']') {
                            if ($depth === 0) {
                                $bodyClose = $k;
                                break;
                            }
                            $depth--;
                        } elseif ($depth === 0 && $r === ';') {
                            $bodyClose = $k;
                            break;
                        }
                    }
                    $bodyOpen = $j;
                    break;
                }
                if ($q === '{') {
                    $bodyOpen = $j;
                    $bodyClose = self::matchingBrace($tokens, $j);
                    break;
                }
                if ($q === ';') {
                    break; // abstract/interface signature
                }
            }
            if ($bodyOpen === null || $bodyClose === null) {
                continue;
            }

            $doc = null;
            // $j >= max(0, $i - 60) restated conjunctively: same predicate, and Psalm
            // narrows $j to int<0, max> through the explicit >= 0 guard.
            for ($j = $i - 1; $j >= 0 && $j >= $i - 60; $j--) {
                $q = $tokens[$j];
                if (is_array($q) && $q[0] === T_DOC_COMMENT) {
                    $doc = $q[1];
                    break;
                }
                if (is_array($q) && in_array($q[0], [T_WHITESPACE, T_COMMENT], true)) {
                    continue;
                }
                $modifiers = [T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC, T_ABSTRACT, T_FINAL, T_READONLY];
                if (is_array($q) && in_array($q[0], $modifiers, true)) {
                    continue;
                }
                break;
            }

            $scopes[] = [
                'name' => $name,
                'params' => [$pOpen, $pClose],
                'body' => [$bodyOpen, $bodyClose],
                'doc' => $doc,
            ];
        }

        return $scopes;
    }

    /**
     * Parameters whose type chunk names the target class.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     * @param array{name: string|null, params: array{0: int, 1: int},
     *              body: array{0: int, 1: int}, doc: string|null} $scope
     * @param array<string,string> $aliasMap
     * @return list<string>
     */
    private static function rootsDeclaredInParams(
        array $tokens,
        array $scope,
        array $aliasMap,
        string $namespace,
        bool $inRequestFile
    ): array {
        [$pOpen, $pClose] = $scope['params'];
        $vars = [];
        $depth = 0;
        $segmentStart = $pOpen + 1;

        for ($j = $pOpen; $j <= $pClose; $j++) {
            $q = $tokens[$j];
            if ($q === '(' || $q === '[') {
                $depth++;
                continue;
            }
            $isFinal = $q === ')' && $depth === 1 && $j === $pClose;
            if ($q === ')' || $q === ']') {
                $depth--;
            }
            if ($depth !== 1 || ($q !== ',' && !$isFinal)) {
                continue;
            }
            for ($k = $segmentStart; $k < $j; $k++) {
                $r = $tokens[$k];
                if (is_array($r) && $r[0] === T_VARIABLE) {
                    if (self::chunkTargets($tokens, $segmentStart, $k - 1, $aliasMap, $namespace, $inRequestFile)) {
                        $vars[] = $r[1];
                    }
                    break;
                }
            }
            $segmentStart = $j + 1;
        }

        return $vars;
    }

    /**
     * `@param Request $x` / `@var Request $x` docblock hints.
     *
     * @param array<string,string> $aliasMap
     * @return list<string>
     */
    private static function rootsDeclaredInDocblock(
        string $doc,
        array $aliasMap,
        string $namespace,
        bool $inRequestFile
    ): array {
        $vars = [];
        if (!preg_match_all('/@(?:param|var)\s+([\\\\\w|&\[\]]+)\s+\$(\w+)/', $doc, $matches, PREG_SET_ORDER)) {
            return $vars;
        }
        foreach ($matches as $one) {
            foreach (preg_split('/[|&]/', $one[1]) ?: [] as $type) {
                $type = rtrim($type, '[]');
                $lower = strtolower(ltrim($type, '\\'));
                $hit = false;
                if ($lower === 'self' || $lower === 'static') {
                    $hit = $inRequestFile;
                } elseif (str_starts_with($lower, 'phlix\\server\\http\\')) {
                    $hit = $lower === strtolower(self::TARGET_CLASS);
                } else {
                    $short = strtolower(self::shortName($type));
                    if (isset($aliasMap[$short]) || $short === 'request') {
                        $resolved = $aliasMap[$short] ?? ($namespace . '\\' . $type);
                        $hit = strcasecmp($resolved, self::TARGET_CLASS) === 0;
                    }
                }
                if ($hit) {
                    $vars[] = '$' . $one[2];
                    break;
                }
            }
        }

        return $vars;
    }

    /**
     * Named functions in this file whose own body (excluding nested function
     * bodies) returns a Request expression or a visible root variable.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     * @param list<array{name: string|null, params: array{0: int, 1: int},
     *                   body: array{0: int, 1: int}, doc: string|null}> $scopes
     * @param array<string,int> $namedFns
     * @param callable(int): array<string,bool> $visible
     * @param callable(list<array{0: int, 1: string, 2: int}|string>, int): bool $isRequestExpr
     * @return array<string,true>
     */
    private static function computeFactories(
        array $tokens,
        array $scopes,
        array $namedFns,
        callable $visible,
        callable $isRequestExpr
    ): array {
        $count = count($tokens);
        $factories = [];

        foreach ($namedFns as $name => $si) {
            [$bodyOpen, $bodyClose] = $scopes[$si]['body'];
            $nested = [];
            foreach ($scopes as $sj => $other) {
                if ($sj !== $si && $other['body'][0] > $bodyOpen && $other['body'][1] < $bodyClose) {
                    $nested[] = $other['body'];
                }
            }
            for ($j = $bodyOpen + 1; $j < $bodyClose; $j++) {
                $t = $tokens[$j];
                if (!is_array($t) || $t[0] !== T_RETURN) {
                    continue;
                }
                $insideNested = false;
                foreach ($nested as [$n0, $n1]) {
                    if ($j > $n0 && $j < $n1) {
                        $insideNested = true;
                        break;
                    }
                }
                if ($insideNested) {
                    continue;
                }
                $v = self::nextSignificant($tokens, $j + 1);
                if ($v === null) {
                    break;
                }
                if ($isRequestExpr($tokens, $v)) {
                    $factories[$name] = true;
                } elseif (
                    is_array($tokens[$v])
                    && $tokens[$v][0] === T_VARIABLE
                    && isset($visible($j)[$tokens[$v][1]])
                ) {
                    $factories[$name] = true;
                }
                break; // first return decides
            }
        }

        return $factories;
    }

    /**
     * Does the type chunk between two token indices name the target class?
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     * @param array<string,string> $aliasMap
     */
    private static function chunkTargets(
        array $tokens,
        int $from,
        int $to,
        array $aliasMap,
        string $namespace,
        bool $inRequestFile
    ): bool {
        for ($i = $from; $i <= $to; $i++) {
            $t = $tokens[$i];
            if (!is_array($t) || !in_array($t[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                continue;
            }
            if (self::nameTargets($t, $aliasMap, $namespace, $inRequestFile)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Does a class-name token (after alias/namespace resolution) denote Request?
     *
     * @param array{0: int, 1: string, 2: int} $token
     * @param array<string,string> $aliasMap
     */
    private static function nameTargets(array $token, array $aliasMap, string $namespace, bool $inRequestFile): bool
    {
        if ($token[0] === T_STATIC) {
            return $inRequestFile;
        }
        if (!in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
            return false;
        }
        $word = $token[1];
        if ($inRequestFile && $token[0] === T_STRING && in_array(strtolower($word), ['self', 'static'], true)) {
            return true;
        }
        if ($token[0] === T_NAME_FULLY_QUALIFIED) {
            return strcasecmp(ltrim($word, '\\'), self::TARGET_CLASS) === 0;
        }
        if (str_contains($word, '\\')) {
            $first = substr($word, 0, strpos($word, '\\') ?: 0);
            $rest = substr($word, strlen($first) + 1);
            $resolved = $aliasMap[strtolower($first)] ?? ($namespace . '\\' . $first);

            return strcasecmp($resolved . '\\' . $rest, self::TARGET_CLASS) === 0;
        }
        $lower = strtolower($word);
        if (isset($aliasMap[$lower])) {
            return strcasecmp($aliasMap[$lower], self::TARGET_CLASS) === 0;
        }

        return $lower === 'request' && strcasecmp($namespace . '\\Request', self::TARGET_CLASS) === 0;
    }

    /**
     * `$x = $anything ?? <request-expr>` — the coalesce fallback still yields a Request.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     * @param callable(list<array{0: int, 1: string, 2: int}|string>, int): bool $isRequestExpr
     */
    private static function afterCoalesced(array $tokens, int $coalesceIndex, callable $isRequestExpr): bool
    {
        $q = self::nextSignificant($tokens, $coalesceIndex + 1);

        return $q !== null && $isRequestExpr($tokens, $q);
    }

    /**
     * When the token at $from begins a `->method(`/`::method(` call shape, its
     * method name; else null.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     */
    private static function callShape(array $tokens, int $from): ?string
    {
        $count = count($tokens);
        $w = self::nextSignificant($tokens, $from + 1);
        if (
            $w === null || !is_array($tokens[$w])
            || !in_array($tokens[$w][0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON], true)
        ) {
            return null;
        }
        $w = self::nextSignificant($tokens, $w + 1);
        if ($w === null || !is_array($tokens[$w]) || $tokens[$w][0] !== T_STRING) {
            return null;
        }
        $name = $tokens[$w][1];
        $p = self::nextSignificant($tokens, $w + 1);

        return $p !== null && $tokens[$p] === '(' ? $name : null;
    }

    /**
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     */
    private static function nextSignificant(array $tokens, int $from): ?int
    {
        $count = count($tokens);
        for ($i = $from; $i < $count; $i++) {
            if (!is_array($tokens[$i]) || !in_array($tokens[$i][0], self::IGNORED_TOKENS, true)) {
                return $i;
            }
        }

        return null;
    }

    /**
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     */
    private static function prevSignificant(array $tokens, int $from): ?int
    {
        for ($i = $from - 1; $i >= 0; $i--) {
            if (!is_array($tokens[$i]) || !in_array($tokens[$i][0], self::IGNORED_TOKENS, true)) {
                return $i;
            }
        }

        return null;
    }

    /**
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     */
    private static function matching(array $tokens, int $open, string $openChar, string $closeChar): ?int
    {
        $depth = 0;
        $count = count($tokens);
        for ($i = $open; $i < $count; $i++) {
            if ($tokens[$i] === $openChar) {
                $depth++;
            } elseif ($tokens[$i] === $closeChar) {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }

    /**
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     */
    private static function matchingBrace(array $tokens, int $open): ?int
    {
        $depth = 0;
        $count = count($tokens);
        for ($i = $open; $i < $count; $i++) {
            if (
                $tokens[$i] === '{'
                || (is_array($tokens[$i]) && in_array($tokens[$i][0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))
            ) {
                $depth++;
            } elseif ($tokens[$i] === '}') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }

    private static function shortName(string $name): string
    {
        $pos = strrpos($name, '\\');

        return $pos === false ? $name : substr($name, $pos + 1);
    }
}
