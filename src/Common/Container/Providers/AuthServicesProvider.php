<?php

/**
 * Phlix media server component: Providers.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Common\Container\Providers;

use DI\ContainerBuilder;
use Phlix\Admin\SettingsRepository;
use Phlix\Auth\AuthManager;
use Phlix\Auth\AuthMethodPolicy;
use Phlix\Auth\AuthProviderBootstrapper;
use Phlix\Auth\AuthProviderRegistry;
use Phlix\Auth\CookiePolicy;
use Phlix\Auth\DbLoginRateLimitStore;
use Phlix\Auth\TokenSessionRepository;
use Phlix\Auth\JwtHandler;
use Phlix\Auth\ProviderManager;
use Phlix\Auth\TokenTtlPolicy;
use Phlix\Auth\UserIdentityRepository;
use Phlix\Auth\UserProfileManager;
use Phlix\Auth\UserRepository;
use Phlix\Auth\WatchHistory;
use Phlix\Auth\WebAuthn\WebAuthnCredentialRepository;
use Phlix\Auth\WebAuthn\WebAuthnManager;
use Phlix\Auth\WebAuthn\WebAuthnSettings;
use Phlix\Common\Container\ServiceProviderInterface;
use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Common\RateLimit\DbRateLimiter;
use Phlix\Common\RateLimit\RateLimiter;
use Phlix\Common\RateLimit\RateLimitProfiles;
use Phlix\Hub\HubJwtValidatorInterface;
use Phlix\Media\RecommendationService;
use Phlix\Plugins\ThemeRegistryFleetSync;
use Phlix\Server\Http\Controllers\AuthController;
use Phlix\Server\Http\Controllers\Auth\QuickConnectController;
use Phlix\Server\Http\Controllers\AuthProviderController;
use Phlix\Server\Http\Controllers\ProfilesController;
use Phlix\Server\Http\Controllers\WebAuthnController;
use Phlix\Session\SessionManager;
use Phlix\Stats\StatsCollector;
use Phlix\Theming\ThemeSourceRegistry;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Workerman\MySQL\Connection;

use function DI\autowire;
use function DI\factory;
use function DI\get;

/**
 * Registers the auth subsystem: JWT handler, user repository, auth
 * manager, profiles, watch history.
 *
 * The JWT signing key is env-only: `start.php` runs
 * {@see self::assertSecretConfigured()} before `Worker::runAll()`, and an
 * empty `JWT_SECRET`, the shipped {@see self::DEFAULT_JWT_SECRET} sentinel,
 * or any publicly-known placeholder refuses to boot on every boot carrier
 * that runs this guard (docker, systemd, bare `php start.php`); keys shorter
 * than {@see self::MIN_SECRET_BYTES} are additionally refused outside
 * development. The `?: self::DEFAULT_JWT_SECRET` fallback in the factory
 * below can therefore never serve a key on a guarded boot. It is also the
 * value the unguarded container builders (the `bin/phlix` CLI,
 * `scripts/match-library-metadata.php`, `scripts/run-library-scan-worker.php`)
 * bind at registration time when the env var is unset — those carriers
 * resolve no `JwtHandler`/`AuthManager` from the container today, so the
 * bound sentinel signs nothing; keep it that way (a new consumer there would
 * need its carrier guarded first).
 *
 * @internal Phlix-internal service provider.
 *
 * @package Phlix\Common\Container\Providers
 * @since 0.10.0
 */
final class AuthServicesProvider implements ServiceProviderInterface
{
    /**
     * The historical shipped sentinel value — NOT a working default.
     *
     * Tier 2 of {@see self::secretViolation()} compares the configured
     * `JWT_SECRET` against this exact literal and refuses to boot on every
     * guarded boot carrier when it matches, so an un-migrated deployment
     * presenting it is stopped at startup rather than served. The constant
     * exists so that comparison can name the string, and so the JWT
     * factory's `getenv('JWT_SECRET') ?: self::DEFAULT_JWT_SECRET`
     * expression has a value for the test harness (which the boot guard
     * exempts); on a guarded boot the refusal above stops the process
     * before the fallback could ever sign with it, and on the unguarded
     * CLI/script carriers the bound value has no resolving consumer (see
     * the class header).
     */
    public const DEFAULT_JWT_SECRET = 'default-secret-change-me';

    /**
     * Boot-time guard: refuse to serve when the JWT signing key is missing,
     * still the shipped {@see self::DEFAULT_JWT_SECRET} sentinel, or a member
     * of the publicly-known placeholder family that the docker entrypoint has
     * refused since S163 (review server__devops M11 lifted that guard from the
     * docker entrypoint to every serving boot — systemd units and bare
     * `php start.php` pass through `start.php` now and previously booted
     * happily on `JWT_SECRET=change_me_generate_with_openssl`; the unguarded
     * CLI container builders are covered by the class header's note).
     *
     * The secret protects far more than JWTs: {@see \Phlix\Auth\SignedUrl::fromEnv()}
     * HMAC-derives the media signed-URL key from `JWT_SECRET` whenever
     * `PHLIX_SIGNED_URL_SECRET` is unset, so a default/empty `JWT_SECRET` means
     * forgeable auth tokens AND forgeable stream URLs. We therefore fail fast at
     * boot (called from `start.php` before `Worker::runAll()`) rather than come up
     * with a guessable key.
     *
     * The check is skipped only in the test environment — when
     * `PHLIX_ENV === 'test'` or a PHPUnit runtime constant is defined — so the
     * suite (which never sets a real secret) is unaffected.
     *
     * @param string|false|null $secret Override for the configured secret; defaults
     *                                  to `getenv('JWT_SECRET')`. A test seam — the
     *                                  string `false`/`null` model an unset env var.
     *
     * @throws \RuntimeException When the secret is empty, equals the sentinel,
     *                           or matches the placeholder family in a non-test
     *                           environment.
     *
     * @return void
     *
     * @since 0.55.0
     */
    public static function assertSecretConfigured(string|false|null $secret = null): void
    {
        if (self::isTestEnvironment()) {
            return;
        }

        $value = (string) ($secret ?? getenv('JWT_SECRET') ?: '');

        // The policy itself lives in the pure seam below (unit-testable —
        // assertSecretConfigured can never run under PHPUnit because the
        // test-env early-return exists precisely so the suite boots without a
        // real secret).
        $violation = self::secretViolation($value, self::isDevEnvironment());
        if ($violation !== null) {
            throw new \RuntimeException($violation);
        }
    }

    /**
     * Pure JWT_SECRET policy (L-4, security audit 2026-09-29): returns the
     * fatal boot message for a weak secret, or null when it is acceptable.
     *
     * Four tiers, in order:
     *   1. empty                    → fatal everywhere (unsigned/forgeable JWTs
     *                                 AND forgeable media signed URLs, since
     *                                 SignedUrl::fromEnv() HMAC-derives from
     *                                 JWT_SECRET when PHLIX_SIGNED_URL_SECRET
     *                                 is unset);
     *   2. the shipped sentinel     → fatal everywhere (publicly guessable);
     *   3. a publicly-known         → fatal everywhere, dev included — a
     *      placeholder value         committed example is a PUBLIC key the
     *      ({@see self::PLACEHOLDER_SECRET_PREFIXES} /
     *       {@see self::PLACEHOLDER_SECRETS})
     *                                 moment it ships; the docker entrypoint
     *                                 has refused these since S163, the other
     *                                 carriers refused nothing (M11);
     *   4. shorter than
     *      {@see self::MIN_SECRET_BYTES} → fatal outside development. Dev mode
     *      keeps a friction-free path for local quick-starts with a throwaway
     *      key — the relaxation covers ONLY the length floor; tiers 1 through 3
     *      still refuse to boot a dev box with no key at all.
     *
     * @param string $value   The configured secret value.
     * @param bool   $devMode Whether the caller resolves to dev environment.
     *
     * @return string|null The RuntimeException message, or null when OK.
     */
    public static function secretViolation(string $value, bool $devMode = false): ?string
    {
        if ($value === '') {
            return 'CRITICAL: JWT_SECRET is not set. Refusing to start with an empty signing key — '
                . 'JWTs and media signed URLs would be unsigned/forgeable. '
                . 'Set a high-entropy JWT_SECRET environment variable (e.g. `openssl rand -hex 32`) '
                . 'before starting the server.';
        }

        if ($value === self::DEFAULT_JWT_SECRET) {
            return 'CRITICAL: JWT_SECRET is still the shipped default ("' . self::DEFAULT_JWT_SECRET . '"). '
                . 'Refusing to start with a guessable signing key — JWTs and media signed URLs would be forgeable. '
                . 'Set a unique high-entropy JWT_SECRET environment variable (e.g. `openssl rand -hex 32`) '
                . 'before starting the server.';
        }

        // Review server__devops M11: the publicly-known placeholder family
        // (change_me*, secret, password, ...). The docker entrypoint has
        // refused these since S163 (phlix_is_placeholder_secret()); on the
        // systemd/bare-metal carrier they sailed through the tiers above —
        // `change_me_generate_with_openssl` is 31 bytes, so even the length
        // floor only caught it outside dev, and a padded example caught
        // nothing. A committed example is a PUBLIC key: fatal on every
        // carrier, dev included.
        $placeholder = self::placeholderMatch($value);
        if ($placeholder !== null) {
            return 'CRITICAL: JWT_SECRET is a publicly-known placeholder value (matched "' . $placeholder . '"). '
                . 'Refusing to start with a committed example as the signing key — JWTs and media '
                . 'signed URLs would be forgeable by anyone. '
                . 'Generate a real one (e.g. `openssl rand -hex 32`) and set JWT_SECRET '
                . '(systemd: /etc/phlix/env; docker: leave it unset and the entrypoint generates and persists one).';
        }

        // L-4 (security audit 2026-09-29): length/entropy floor. Empty and the
        // shipped sentinel were refused, but so was everything else — a
        // 6-character "secret" passes those two checks and is offline-bruteforce
        // fodder for forging admin JWTs and every media signed URL. 32 bytes is
        // the HS256 key size the class docblocks already recommend ("min 32
        // bytes"), so enforce the recommendation rather than document it.
        if (!$devMode && strlen($value) < self::MIN_SECRET_BYTES) {
            return 'CRITICAL: JWT_SECRET is only ' . strlen($value) . ' bytes; at least '
                . self::MIN_SECRET_BYTES . ' are required outside development. '
                . 'A short HMAC key is offline-bruteforceable, forging admin JWTs and media signed URLs. '
                . 'Generate one with `openssl rand -hex 32` (64 chars) and re-export JWT_SECRET.';
        }

        return null;
    }

    /** Minimum accepted JWT_SECRET length in bytes (L-4 boot guard). */
    public const MIN_SECRET_BYTES = 32;

    /**
     * Lower-cased prefixes that mark a value as a committed example secret.
     *
     * Mirror of the docker-entrypoint `phlix_is_placeholder_secret()` star
     * patterns (`change_me*|changeme*|change-me*`); review server__devops M11
     * lifted that fail-closed posture from the docker entrypoint to every
     * serving boot (the `start.php` path).
     * The entrypoint guard stays in place as defense-in-depth (it refuses
     * before the app process even starts).
     *
     * @var list<string>
     */
    public const PLACEHOLDER_SECRET_PREFIXES = ['change_me', 'changeme', 'change-me'];

    /**
     * Exact lower-cased values that are publicly-known example secrets.
     *
     * Mirror of the docker-entrypoint exact patterns minus
     * `default-secret-change-me`, which the shipped-sentinel tier refuses
     * first with its own dedicated message.
     *
     * @var list<string>
     */
    public const PLACEHOLDER_SECRETS = [
        'your-secret-here',
        'your_secret_here',
        'secret',
        'password',
        'placeholder',
        'example',
        'test',
    ];

    /**
     * Match a configured secret against the publicly-known placeholder family.
     *
     * Returns the matched pattern rather than the caller's full value, so the
     * boot message never echoes back a secret that merely starts with a
     * placeholder prefix.
     *
     * @param string $value The configured secret value.
     *
     * @return string|null The matched (lower-cased) pattern, or null when the
     *                     value is not a known placeholder.
     */
    private static function placeholderMatch(string $value): ?string
    {
        $lower = strtolower($value);

        foreach (self::PLACEHOLDER_SECRET_PREFIXES as $prefix) {
            if (str_starts_with($lower, $prefix)) {
                return $prefix;
            }
        }

        return in_array($lower, self::PLACEHOLDER_SECRETS, true) ? $lower : null;
    }

    /**
     * Whether the process runs in an explicit development mode, where the
     * JWT_SECRET entropy floor is relaxed (empty/sentinel are STILL refused —
     * only short-but-real keys get the pass).
     *
     * @return bool
     */
    private static function isDevEnvironment(): bool
    {
        return in_array(getenv('PHLIX_ENV'), ['dev', 'development'], true);
    }

    /**
     * Whether the secret guard should be bypassed because the process is running
     * under the test harness.
     *
     * @return bool
     */
    private static function isTestEnvironment(): bool
    {
        return getenv('PHLIX_ENV') === 'test'
            || defined('PHPUNIT_COMPOSER_INSTALL')
            || defined('__PHPUNIT_PHAR__');
    }

    /**
     * Register the auth bindings.
     *
     * @param ContainerBuilder<\DI\Container> $builder
     * @param array<string, mixed>            $appConfig
     *
     * @return void
     *
     * @since 0.10.0
     */
    #[\Override]
    public function register(ContainerBuilder $builder, array $appConfig): void
    {
        $jwtSecret = (string)(getenv('JWT_SECRET') ?: self::DEFAULT_JWT_SECRET);
        // The TTLs deliberately do NOT come from $appConfig. They used to be
        // read from $appConfig['jwt'], but `config/server.php` has never
        // composed a `jwt` key, so that branch was dead and the 3600/604800
        // fallbacks were ALWAYS what shipped. The lifetimes now live in
        // `config/auth.php` and are resolved LIVE per mint by TokenTtlPolicy,
        // so `auth.access_ttl` / `auth.refresh_ttl` apply without a restart.
        // The algorithm is NOT exposed as a setting (see plan §10 Phase 5
        // "DO NOT EXPOSE") and stays boot-only.
        $jwtConfig = is_array($appConfig['jwt'] ?? null) ? $appConfig['jwt'] : [];
        $jwtAlgorithm = is_string($jwtConfig['algorithm'] ?? null) ? $jwtConfig['algorithm'] : 'HS256';

        $builder->addDefinitions([
            JwtHandler::class => factory(
                static function (ContainerInterface $c) use ($jwtSecret, $jwtAlgorithm): JwtHandler {
                    // PHP-DI would skip the optional $ttlPolicy parameter during
                    // autowiring and silently leave the handler on its ctor
                    // defaults, making both settings inert (read-path class
                    // (g)). It must be passed explicitly.
                    //
                    // DEFERRED, not eager: SettingsRepository needs a live DB
                    // connection, and resolving it here would make JwtHandler —
                    // a pure crypto object — transitively un-resolvable in any
                    // context that has not run ConnectionPool::init() yet.
                    $ttlPolicy = TokenTtlPolicy::deferred(
                        static function () use ($c): ?SettingsRepository {
                            $resolved = $c->get(SettingsRepository::class);

                            return $resolved instanceof SettingsRepository ? $resolved : null;
                        }
                    );

                    return new JwtHandler(
                        $jwtSecret,
                        $jwtAlgorithm,
                        TokenTtlPolicy::DEFAULT_ACCESS_TTL,
                        TokenTtlPolicy::DEFAULT_REFRESH_TTL,
                        $ttlPolicy
                    );
                }
            ),

            // `themeSources` is named explicitly: PHP-DI skips optional ctor
            // params during autowiring (same law as UserProfileManager's
            // `settings` below), which would leave theme writes blind to
            // enabled plugin themes. It must be the container singleton — the
            // same instance PluginLoader enables into and ThemesController
            // lists from — never a fresh `new ThemeSourceRegistry()`.
            // `themeFleetSync` follows the same law since the 2026-11-06
            // settings-path cure: a theme-carrying PUT reconciles this
            // worker's registry through the S498 sync before validating, so a
            // peer worker's enable never 400s against a stale process view.
            // The value is a GUARDED factory, not a bare get(): harnesses that
            // register AuthServicesProvider WITHOUT PluginsProvider must
            // resolve null (the pre-cure validation law) rather than let
            // PHP-DI's autowire fallback explode the UserRepository chain —
            // exactly the failure a bare get() produced in
            // AuthServicesProviderControllerWiringTest at the cure's first
            // shape. In the stock container the inner get() lands on
            // PluginsProvider's canonical binding: one stamp tracker per
            // worker, shared with every other consumer.
            UserRepository::class => autowire()
                ->constructorParameter('themeSources', get(ThemeSourceRegistry::class))
                ->constructorParameter('themeFleetSync', factory(
                    static function (ContainerInterface $c): ?ThemeRegistryFleetSync {
                        try {
                            $candidate = $c->get(ThemeRegistryFleetSync::class);
                        } catch (\Throwable $e) {
                            LoggerFactory::get(LogChannels::AUTH)->error(
                                'auth: theme fleet sync unavailable for this container; settings theme '
                                . 'validation keeps the process-local law: ' . $e->getMessage(),
                            );

                            return null;
                        }

                        return $candidate instanceof ThemeRegistryFleetSync ? $candidate : null;
                    }
                )),

            // S46: the `user_identities` join table (migration 092) repository.
            // Autowired — it needs only a Workerman MySQL Connection, resolved
            // the same way UserRepository's is. UserRepository dual-writes via a
            // local `new UserIdentityRepository($this->db)` (so it shares the
            // same connection/transaction and needs no ctor change), but this
            // entry is the canonical DI home the S45 account-linking controller
            // and S47 unlink will consume.
            UserIdentityRepository::class => autowire(),

            // `settings` is named explicitly: PHP-DI skips optional ctor params
            // during autowiring, which would leave the profile cap pinned at
            // MAX_PROFILES_PER_USER and make `auth.max_profiles` inert.
            UserProfileManager::class => autowire()
                ->constructorParameter('settings', get(SettingsRepository::class)),
            // `recommendationService` is named explicitly: PHP-DI skips optional
            // ctor params with defaults, so it stayed null and the P4-S2 background
            // step in WatchHistory::updateProgress() —
            // `if ($newlyCompleted && $this->recommendationService !== null)`
            // ({@see \Phlix\Auth\WatchHistory}:744) — could never run. The binding
            // is CORRECT but CURRENTLY INERT, and the distinction matters:
            //
            //  - {@see \Phlix\Auth\WatchHistory::updateProgress()} and
            //    {@see \Phlix\Auth\WatchHistory::markCompleted()} have ZERO callers
            //    repo-wide. Live playback progress is written by
            //    {@see \Phlix\Session\PlaybackController} against `playback_state`,
            //    not through this class (WebPortalRouter only ever calls
            //    getNextUp()/removeFromHistory()/clearHistory() on it). So nothing
            //    reaches the guarded branch today.
            //  - It therefore does NOT by itself make
            //    `GET /api/v1/me/recommendations` non-empty: nothing writes
            //    `user_recommendations` after this change either. Reviving that
            //    endpoint needs a caller, which is a separate piece of work.
            //
            // Bound anyway because it is the right wiring the moment a caller
            // exists, and because leaving it null keeps the same silent-null trap
            // fixed elsewhere in this provider. No cycle: RecommendationService
            // takes the Connection + SimilarityService (which takes
            // ItemRepository), none of which reach back to WatchHistory.
            //
            // ⚠ FOLLOW-UP (not this step): before ANY caller is wired, move the
            // recompute behind the existing job queue (cf.
            // {@see \Phlix\Media\SimilarityJobStore} +
            // {@see \Phlix\Media\SimilarityWorker}).
            // {@see \Phlix\Media\RecommendationService::computeBecauseYouWatched()}
            // issues one getSimilar() query PER watched item, inline on the
            // single-threaded event loop; the per-call fan-out is now capped by
            // RecommendationService::MAX_WATCHED_SEEDS, but a bounded synchronous
            // fan-out in an HTTP handler is still the wrong place for it.
            WatchHistory::class => autowire()
                ->constructorParameter('recommendationService', get(RecommendationService::class)),

            AuthProviderRegistry::class => autowire(),
            ProviderManager::class => autowire(),

            // S48: DB-backed settings store for the bundled auth-provider plugins
            // (plugin_settings table, migration 093). Autowired — it needs only a
            // Workerman MySQL Connection.
            \Phlix\Plugins\Repository\PluginSettingsRepository::class => autowire(),

            // S48: the bundled auth-provider plugin entry classes now read/write
            // their config via the DB-backed PluginSettingsRepository. The `store`
            // ctor param is OPTIONAL (so unit tests can `new Plugin()` and fall
            // back to the file store), and PHP-DI skips optional params during
            // autowiring — so it MUST be bound explicitly here, otherwise
            // production would silently keep using settings.json.
            \Phlix\Plugins\Oidc\Plugin::class => autowire()
                ->constructorParameter('store', get(\Phlix\Plugins\Repository\PluginSettingsRepository::class)),
            \Phlix\Plugins\Ldap\Plugin::class => autowire()
                ->constructorParameter('store', get(\Phlix\Plugins\Repository\PluginSettingsRepository::class)),
            \Phlix\Plugins\Github\Plugin::class => autowire()
                ->constructorParameter('store', get(\Phlix\Plugins\Repository\PluginSettingsRepository::class)),

            // S44/S48: persists auth.oidc/ldap/github.enabled and (re-)registers
            // enabled+configured providers into the per-worker registry. The
            // `githubPlugin` ctor param is optional (last), so PHP-DI skips it
            // during autowiring — bind it explicitly so GitHub is buildable at
            // runtime. OIDC/LDAP plugin params autowire via the explicit
            // store-bound Plugin definitions above.
            AuthProviderBootstrapper::class => autowire()
                ->constructorParameter('githubPlugin', get(\Phlix\Plugins\Github\Plugin::class)),

            // F7: the auth-method policy (SSOT for the five `auth.<method>.enabled`
            // toggles + the R1/R2 lock-out guard). Its `logger` is an optional
            // ctor param PHP-DI would otherwise skip — bind it to the AUTH
            // channel so the all-disabled fallback event is never unheard. Every
            // other ctor dep (settings, users, webauthn creds, identities,
            // bootstrapper) autowires from the bindings above.
            AuthMethodPolicy::class => autowire()
                ->constructorParameter('logger', get('logger.auth')),

            AuthProviderController::class => autowire()
                ->constructorParameter('authPolicy', get(AuthMethodPolicy::class)),

            // S48: the GitHub OAuth2 authorize/callback + link controller. Same DI
            // shape as OidcCallbackController — `db` builds the DB-backed OAuth2
            // state store (shared oauth_state_store table; a per-worker in-memory
            // store would lose PKCE/CSRF state across the resident workers),
            // `bootstrapper` provides the request-path self-heal of the per-worker
            // registry from the persisted `auth.github.enabled` flag, and
            // `identities` backs the account-link branch. All three are optional
            // ctor params PHP-DI would skip during autowiring, so bind explicitly.
            // `plugin` supplies the operator-configured ABSOLUTE redirect_uri
            // (review r1 Finding 1); without it the flow falls back to deriving the
            // callback URL from the request Host.
            \Phlix\Plugins\Github\Controller\GithubCallbackController::class => autowire()
                ->constructorParameter('db', get(\Workerman\MySQL\Connection::class))
                ->constructorParameter('bootstrapper', get(AuthProviderBootstrapper::class))
                ->constructorParameter('identities', get(UserIdentityRepository::class))
                ->constructorParameter('plugin', get(\Phlix\Plugins\Github\Plugin::class))
                // w28L1 R2 (DD M2): the callback mint shares the /auth arms'
                // policy seam. Optional ctor param PHP-DI would skip — without
                // the binding the lever is inert on this surface (guarded by
                // CookiePolicyWiringGuardTest).
                ->constructorParameter('cookiePolicy', get(CookiePolicy::class)),

            // S48 review r1 Finding 3: `bootstrapper` lets a settings save rebuild
            // the live provider in this worker instead of leaving it authenticating
            // with the previous client_secret until a restart. Optional ctor param,
            // so PHP-DI needs it named explicitly.
            \Phlix\Plugins\Github\Controller\GithubAdminController::class => autowire()
                ->constructorParameter('bootstrapper', get(AuthProviderBootstrapper::class)),

            // S44: the (previously dead) OIDC authorize/callback controller.
            // `db` is named explicitly so it constructs the DB-backed
            // DbOidcStateStore — PHP-DI skips optional ctor params during
            // autowiring, which would otherwise leave $db null and fall back to
            // the per-worker InMemoryOidcStateStore. Under Workerman a
            // process-local OAuth-state store leaks/loses state across the
            // resident workers and concurrent requests (see CLAUDE.md
            // "Workerman Session Model"), so the shared oauth_state_store table
            // is mandatory for the PKCE/CSRF state to survive the round trip.
            \Phlix\Plugins\Oidc\Controller\OidcCallbackController::class => autowire()
                ->constructorParameter('db', get(\Workerman\MySQL\Connection::class))
                // S44 Finding 3: request-path self-heal of the per-worker
                // provider registry from the persisted `auth.oidc.enabled` flag.
                // PHP-DI skips optional ctor params during autowiring, so bind it
                // explicitly — without it the controller can 503 on workers that
                // booted before OIDC was enabled.
                ->constructorParameter('bootstrapper', get(AuthProviderBootstrapper::class))
                // S45: the account-link store the OIDC callback's link branch
                // writes to. Optional ctor param (PHP-DI skips it during
                // autowiring), so bind explicitly — without it a link flow 503s.
                ->constructorParameter('identities', get(UserIdentityRepository::class))
                // S48 review r1 Finding 1: the OIDC plugin settings supply the
                // operator-configured ABSOLUTE redirect_uri. A relative one can
                // never match a registered IdP redirect URI, so without this the
                // authorize page answers redirect_uri_mismatch.
                ->constructorParameter('plugin', get(\Phlix\Plugins\Oidc\Plugin::class))
                // w28L1 R2 (DD M2): the callback mint shares the /auth arms'
                // policy seam. Optional ctor param PHP-DI would skip — without
                // the binding the lever is inert on this surface (guarded by
                // CookiePolicyWiringGuardTest).
                ->constructorParameter('cookiePolicy', get(CookiePolicy::class)),

            // S45/S47: the authenticated account-linking endpoints (list, link
            // LDAP, and the S47 DELETE unlink). `bootstrapper` + `userRepository`
            // are optional ctor params (PHP-DI skips optional params during
            // autowiring), so bind them explicitly — `bootstrapper` for the
            // request-path LDAP self-heal, `userRepository` for the unlink
            // last-sign-in-method safety guard (without it that guard fails safe
            // and would refuse removing the last identity). `identities` +
            // `registry` autowire.
            // S301: `hubJwtValidator` (optional) binds the hub-link endpoint's
            // cryptographic proof of the hub identity — without it linkHub
            // refuses 503 like an un-enrolled server.
            \Phlix\Server\Http\Controllers\AccountLinkController::class => autowire()
                ->constructorParameter('bootstrapper', get(AuthProviderBootstrapper::class))
                ->constructorParameter('userRepository', get(UserRepository::class))
                ->constructorParameter('hubJwtValidator', get(HubJwtValidatorInterface::class)),

            // `statsCollector` is wired so successful logins/logouts land in
            // stats_user_activity (the admin dashboard activity feed). PHP-DI
            // skips optional ctor params with defaults during autowiring, so it
            // must be named explicitly — without this it stays null and no
            // activity is recorded.
            AuthManager::class => autowire()
                ->constructorParameter('logger', get('logger.auth'))
                ->constructorParameter('eventDispatcher', get(EventDispatcherInterface::class))
                ->constructorParameter('db', get(\Workerman\MySQL\Connection::class))
                ->constructorParameter('statsCollector', get(StatsCollector::class))
                // Wired so register() honours the `auth.signup_mode` setting
                // (open|approval|disabled). PHP-DI skips optional ctor params
                // with defaults during autowiring, so it must be named.
                ->constructorParameter('settingsRepository', get(SettingsRepository::class))
                // S44: bridge to the external-provider system so an `ldap:`-prefixed
                // login reaches ProviderManager's prefix dispatch. PHP-DI skips
                // optional ctor params during autowiring, so without naming it
                // AuthManager::$providerManager stays null and loginWithProvider()
                // throws "ProviderManager is not configured" — LDAP login would 500.
                ->constructorParameter('providerManager', get(ProviderManager::class))
                // SV-1.10: the central DB-backed login rate-limit store. Named
                // for the same PHP-DI reason — without it, AuthManager falls back
                // to the UNBOUNDED per-worker static array (no sweep/LRU/cap, and
                // ×workers), leaving brute-force protection weak and leaky. With
                // it wired, the brute-force budget is unified across workers and
                // bounded by TTL cleanup (login_rate_limit table, migration 074).
                ->constructorParameter('loginRateLimitStore', get(DbLoginRateLimitStore::class))
                // S80: stamps the `profile_id` claim onto every minted token, and
                // re-verifies the claim on every validateAccessToken(). Named for
                // the same PHP-DI reason as everything above it — left unnamed,
                // AuthManager::$profileManager stays null, no token ever carries a
                // profile, and profile context silently collapses back to the
                // account-wide `user_profiles.is_active` flag. That degradation is
                // invisible to every hand-wired unit test, which is why
                // tests/Unit/Auth/AuthManagerProfileClaimWiringGuardTest resolves
                // this binding out of the real container.
                ->constructorParameter('profileManager', get(UserProfileManager::class))
                // M-1 (security audit 2026-09-29, rework fix 2): the device-session
                // teardown on logout. PHP-DI skips optional ctor params for the
                // same reason as every line above — left unnamed,
                // AuthManager::$sessionManager stays null, `logout()` silently
                // skips endAllUserSessions(), and cookie-backed sessions outlive
                // the "real server-side logout" the openapi description and the
                // AuthController::logout() comment promise. Named for
                // tests/Unit/Auth/AuthManagerSessionTeardownWiringGuardTest to pin.
                ->constructorParameter('sessionManager', get(SessionManager::class))
                // F7 (auth.method_disabled gate): the password-toggle policy.
                ->constructorParameter('authPolicy', get(AuthMethodPolicy::class))
                // CP-029 / D-1a: the session-family store behind the `sid`
                // claim. The same PHP-DI optional-param law as every line above
                // applies with extra force HERE: left unnamed,
                // AuthManager::$tokenSessions stays null, minted tokens carry
                // NO family claim, per-device revocation and reuse detection are
                // silently inert, and a sid-carrying token (once minted by any
                // wired path) would fail closed against the unwired read —
                // i.e. the composition cannot be fixed after the fact without
                // logging everyone out. Named so
                // tests/Unit/Auth/AuthTokenSessionWiringGuardTest can pin the
                // wired form out of the REAL container.
                ->constructorParameter('tokenSessions', get(TokenSessionRepository::class)),

            // CP-029 / D-1a: repository over the migration-127 tables
            // (auth_token_sessions + auth_refresh_grants). Its `db` is the same
            // pool-backed Connection::class binding DbLoginRateLimitStore uses
            // (CoreServicesProvider), so the auth hot path shares the pool.
            TokenSessionRepository::class => autowire()
                ->constructorParameter('db', get(\Workerman\MySQL\Connection::class)),

            // SV-4.15(f): register/refresh get their OWN per-surface DB-backed
            // rate limiters. AuthController is otherwise autowired; the limiter
            // ctor params are optional (PHP-DI skips optional params during
            // autowiring), so each must be bound EXPLICITLY to its
            // RateLimitProfiles container id — an unbound limiter would silently
            // stay null and leave the surface unprotected.
            AuthController::class => autowire()
                ->constructorParameter('registerLimiter', get(RateLimitProfiles::REGISTER))
                ->constructorParameter('refreshLimiter', get(RateLimitProfiles::REFRESH))
                // S44 Finding 3: request-path self-heal of the per-worker provider
                // registry from the persisted `auth.ldap.enabled` flag, so the
                // `ldap:` login path doesn't 503 on workers that booted before LDAP
                // was enabled. PHP-DI skips optional ctor params during autowiring,
                // so bind it explicitly.
                ->constructorParameter('providerBootstrapper', get(AuthProviderBootstrapper::class))
                // CP-003: browser/device custody classification for the
                // dual-emit (COOKIE-DESIGN §2.2). Unbound it would keep the
                // store-less shipped-default policy (safe posture, inert
                // toggles), so bind the settings-backed instance explicitly.
                ->constructorParameter('cookiePolicy', get(CookiePolicy::class)),

            // CP-003 (COOKIE-DESIGN §2.1/§2.4): the settings-backed
            // auth-cookie policy. PHP-DI skips optional ctor params, so the
            // store must be named or the admin-facing auth.cookie.* toggles
            // would silently stay unread (store-less defaults would still be
            // safe — enabled, env-only insecure — but not admin-controllable).
            CookiePolicy::class => autowire()
                ->constructorParameter('settings', get(SettingsRepository::class)),

            // WebAuthn — rpId/rpName/rpOrigin come from $appConfig['webauthn'].
            // Without this factory, php-di would try to autowire string scalars
            // and fail with "Parameter $rpId of __construct() has no value defined".
            WebAuthnSettings::class => factory(
                static function () use ($appConfig): WebAuthnSettings {
                    $cfg = is_array($appConfig['webauthn'] ?? null) ? $appConfig['webauthn'] : [];
                    return WebAuthnSettings::fromConfig($cfg);
                }
            ),
            // Both `logger` params are named explicitly: PHP-DI skips optional
            // ctor params with defaults, so both stayed null and every
            // `$this->logger?->…` / `if ($this->logger)` site was skipped —
            // passkey registration/authentication produced NO log line at all
            // (WebAuthnCredentialRepository has no fallback; the manager's
            // log() helper is a no-op without one). Bound to the same AUTH
            // channel AuthManager uses below; the alias resolves to a
            // StructuredLogger, which satisfies both the repository's
            // Psr\Log\LoggerInterface param and the manager's StructuredLogger
            // param.
            WebAuthnCredentialRepository::class => autowire()
                ->constructorParameter('logger', get('logger.auth')),
            WebAuthnManager::class => autowire()
                ->constructorParameter('logger', get('logger.auth')),
            // SV-4.15(f): the start/finish WebAuthn authentication ceremonies get
            // their own per-surface DB-backed limiters, bound explicitly to their
            // RateLimitProfiles container ids for the same optional-param reason
            // as AuthController above.
            WebAuthnController::class => autowire()
                ->constructorParameter('startAuthLimiter', get(RateLimitProfiles::WEBAUTHN_START))
                ->constructorParameter('finishAuthLimiter', get(RateLimitProfiles::WEBAUTHN_FINISH))
                // F7: the `auth.webauthn.enabled` gate on both login ceremonies.
                ->constructorParameter('authPolicy', get(AuthMethodPolicy::class)),

            // S81: the self-service profile PIN-verify endpoint is a
            // brute-force oracle unless throttled, so the controller's limiter
            // param is REQUIRED and bound explicitly to its RateLimitProfiles
            // container id — the same optional-param reason as the auth
            // limiters above (PHP-DI skips optional params during autowiring).
            ProfilesController::class => autowire()
                ->constructorParameter('pinVerifyLimiter', get(RateLimitProfiles::PIN_VERIFY)),

            // S518 (AD-25/AD-27): the quick-connect pairing + client telemetry
            // controller. `db` is named explicitly so the controller builds its
            // QuickConnectStateStore / ClientHeartbeatStore on the SHARED pooled
            // connection (PHP-DI skips optional ctor params during autowiring —
            // the exact silent-null hazard documented on every binding above:
            // an unbound limiter would leave the pairing surfaces UNLIMITED).
            // The four limiters bind to their own profile instances; the stores
            // stay null in the container-less test venue, where handlers 503.
            // `serverUrl` comes from the hub config so the paired TV is
            // advertised the operator's absolute URL when one is configured
            // ('' ⇒ per-request Host derivation, see the controller).
            QuickConnectController::class => autowire()
                ->constructorParameter('db', get(Connection::class))
                ->constructorParameter('initiateLimiter', get(RateLimitProfiles::QUICK_CONNECT_INITIATE))
                ->constructorParameter('statusLimiter', get(RateLimitProfiles::QUICK_CONNECT_STATUS))
                ->constructorParameter('approveLimiter', get(RateLimitProfiles::QUICK_CONNECT_APPROVE))
                ->constructorParameter('telemetryLimiter', get(RateLimitProfiles::TELEMETRY_HEARTBEAT))
                ->constructorParameter('serverUrl', (static function () use ($appConfig): string {
                    $hub = is_array($appConfig['hub'] ?? null) ? $appConfig['hub'] : [];
                    $url = $hub['public_url'] ?? '';

                    return is_string($url) ? $url : '';
                })()),
        ]);

        $this->registerRateLimiters($builder, $appConfig);
    }

    /**
     * SV-4.15(d): register ONE rate-limiter instance per surface under its
     * {@see RateLimitProfiles} container id, with `{max, window}` sourced from
     * `config/server.php`'s `rate_limit` section (falling back to
     * {@see RateLimitProfiles::defaults()} per-key).
     *
     * Each id resolves to a DISTINCT instance via an explicit `factory()`
     * closure — the server registers Common services with explicit factories,
     * never autowiring, to avoid the PHP-DI optional-ctor-param landmine (a
     * skipped `$cap`/`$clock` default is silently accepted, but a skipped
     * required scalar throws).
     *
     * Backend per surface follows {@see RateLimitProfiles::isDbBacked()}:
     *
     * - `register` / `refresh` / `webauthn_start` / `webauthn_finish` →
     *   {@see DbRateLimiter} (shared, DB-backed, migration 085) so the
     *   brute-force counter is TRUE-global across ALL HTTP workers. The
     *   {@see Connection} injected is the SAME pooled `mysql` one
     *   {@see \Phlix\Auth\DbLoginRateLimitStore} uses (bound to
     *   `Connection::class` in `CoreServicesProvider`), NOT a dedicated `txn`
     *   connection: these are single-statement upsert/select/delete calls, not a
     *   multi-statement transaction.
     * - `jwks` / `ws_connect` → worker-local in-memory {@see RateLimiter}
     *   (`jwks` is a cache-frontable public DoS surface; the `:8097` WS worker
     *   runs `count=1`, so per-worker == global there).
     *
     * `login` is intentionally NOT registered here — it keeps its own
     * {@see \Phlix\Auth\DbLoginRateLimitStore} (migration 074), wired into
     * {@see AuthManager} above.
     *
     * @param ContainerBuilder<\DI\Container> $builder
     * @param array<string, mixed>            $appConfig
     *
     * @return void
     */
    private function registerRateLimiters(ContainerBuilder $builder, array $appConfig): void
    {
        $section = $appConfig['rate_limit'] ?? null;
        $rateLimit = is_array($section) ? $section : [];

        $definitions = [];

        foreach (RateLimitProfiles::defaults() as $id => $spec) {
            $surfaceRaw = $rateLimit[$spec['key']] ?? null;
            $surface = is_array($surfaceRaw) ? $surfaceRaw : [];

            // Clamped, not trusted. `$appConfig['rate_limit']` now carries
            // admin-editable `server.rate_limit.*` overrides (via
            // EffectiveConfig's boot overlay), and a `max` of 0 would reject
            // every request to the surface — `refresh` at 0 signs out the whole
            // install as access tokens expire. RateLimitProfiles::MIN_MAX is
            // the lock-out fail-safe.
            $max = RateLimitProfiles::clampMax(self::intOr($surface, 'max', $spec['max']));
            $window = RateLimitProfiles::clampWindow(self::intOr($surface, 'window', $spec['window']));

            if (RateLimitProfiles::isDbBacked($id)) {
                // Shared DB-backed limiter — TRUE-global across every HTTP worker.
                // The closure captures $window/$max BY VALUE at definition time so
                // each surface keeps its own thresholds and its own instance; the
                // Connection is resolved from the container (bound in
                // CoreServicesProvider), mirroring DbLoginRateLimitStore.
                $definitions[$id] = factory(
                    static fn (Connection $db): DbRateLimiter => new DbRateLimiter($db, $window, $max)
                );
                continue;
            }

            // Worker-local in-memory limiter (jwks / ws_connect). Arrow fn
            // captures $window/$max BY VALUE, so each surface gets its own
            // thresholds and its own instance.
            $definitions[$id] = factory(
                static fn (): RateLimiter => new RateLimiter($window, $max)
            );
        }

        $builder->addDefinitions($definitions);
    }

    /**
     * Read an int from a `rate_limit` sub-array, coercing numeric strings and
     * falling back to `$default` for absent/non-numeric values.
     *
     * @param array<array-key, mixed> $config
     *
     * @return int
     */
    private static function intOr(array $config, string $key, int $default): int
    {
        /**
         * @var mixed $value
         */
        $value = $config[$key] ?? null;
        if (is_int($value)) {
            return $value;
        }
        if (is_numeric($value)) {
            return (int) $value;
        }
        return $default;
    }
}
