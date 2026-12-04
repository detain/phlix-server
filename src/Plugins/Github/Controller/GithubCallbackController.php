<?php

/**
 * Phlix media server component: Controller.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Plugins\Github\Controller;

use Phlix\Admin\SettingsRepository;
use Phlix\Auth\AccountInactiveException;
use Phlix\Auth\AuthProviderBootstrapper;
use Phlix\Auth\AuthProviderRegistry;
use Phlix\Auth\CookiePolicy;
use Phlix\Auth\JwtHandler;
use Phlix\Auth\PasswordChangeRequiredException;
use Phlix\Auth\SignupDisabledException;
use Phlix\Auth\UserIdentityRepository;
use Phlix\Auth\UserRepository;
use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Common\Token;
use Phlix\Plugins\Github\GithubOAuthProvider;
use Phlix\Plugins\Github\Plugin as GithubPlugin;
use Phlix\Plugins\OAuth2\CallbackUrl;
use Phlix\Plugins\OAuth2\DbOAuth2StateStore;
use Phlix\Plugins\OAuth2\InMemoryOAuth2StateStore;
use Phlix\Plugins\OAuth2\OAuth2StateStore;
use Phlix\Plugins\OAuth2\Pkce;
use Phlix\Plugins\OAuth2\StateCorrelation;
use Phlix\Server\Http\Controllers\ControllerCopy;
use Phlix\Server\Http\Controllers\AuthController;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\Response;
use Phlix\Shared\Auth\AuthResult;
use Workerman\MySQL\Connection;

/**
 * Handles the GitHub OAuth2 login + account-link browser flow.
 *
 * Routes:
 * - GET /auth/github/authorize        → redirect to GitHub's authorize endpoint (login)
 * - GET /auth/github/callback         → handle GitHub's redirect (login OR link)
 * - GET /auth/identities/link/github  → start a link (authenticated; {@see authorizeLink()})
 *
 * The login flow is hardened to the SAME level as the OIDC callback (S44/S45):
 *  - CSRF/replay protection via a one-shot server-side {@see OAuth2StateStore}
 *    (PKCE `code_verifier` kept server-side, keyed by an opaque `sid`);
 *  - the issued state is additionally BOUND TO THE INITIATING BROWSER by a
 *    short-lived HttpOnly correlation cookie, so a third party cannot feed a
 *    completed callback to a victim's browser and hand them a session for
 *    someone else's account ({@see StateCorrelation}, review r1 Finding 2);
 *  - a same-origin redirect ALLOWLIST on the return target ({@see isSafeRedirectTarget()});
 *  - session delivery as HttpOnly+Secure cookies, never tokens in the URL,
 *    gated by the shared {@see CookiePolicy} seam (§7 master switch + §2.1
 *    custody; w28L1 R2);
 *  - provider-scoped account resolution
 *    ({@see UserRepository::findOrCreateByExternalId()} with provider `github`);
 *  - request-path self-heal of the per-worker provider registry;
 *  - an ABSOLUTE `redirect_uri` ({@see resolveCallbackUrl()}) which is captured
 *    into the server-side state at authorize time and replayed verbatim at token
 *    exchange, so the two values can never disagree (review r1 Finding 1), with a
 *    HOST ALLOWLIST on the request-derived form (review r2 NEW-1) and a
 *    re-validation of the replayed value (NEW-8).
 *
 * Error codes handed back to the SPA come from a FIXED internal set
 * ({@see normalizeProviderError()}/{@see classifyAuthFailure()}); provider-supplied
 * error text is never reflected. `error=email_already_registered` means a local
 * account already owns the GitHub e-mail — as its `email` or as its `username`
 * (review r2 NEW-7): the user must sign in with that account and link GitHub
 * through `GET /auth/identities/link/github` (we deliberately do NOT match
 * accounts on e-mail — GitHub e-mails are not necessarily verified and that would
 * be an account-takeover primitive).
 *
 * The account-link branch mirrors the OIDC one: `link_user_id` comes ONLY from
 * the server-side state context (written by the authenticated {@see authorizeLink()}),
 * and the linked identity is ONLY the GitHub-verified `github.<id>` — never a
 * client-supplied value.
 *
 * @package Phlix\Plugins\Github\Controller
 * @since 0.102.0
 */
final class GithubCallbackController
{
    private AuthProviderRegistry $registry;
    private UserRepository $userRepository;
    private JwtHandler $jwtHandler;
    private OAuth2StateStore $stateStore;
    private ?AuthProviderBootstrapper $bootstrapper;
    private ?UserIdentityRepository $identities;

    /**
     * Settings source for the operator-configured absolute `redirect_uri`
     * ({@see resolveCallbackUrl()}). Optional so direct-construction call sites
     * (and unit tests) keep working; production DI binds it.
     */
    private ?GithubPlugin $plugin;

    /**
     * The auth-cookie policy seam (w28L1 R2, DD M2): the SAME
     * {@see CookiePolicy} the /auth arms consult governs this mint — the
     * `auth.cookie.enabled` master switch (§7 rollback), the §2.1 custody
     * classification, and the Secure-bit twin. Optional with a store-less
     * default so hand-built test constructions keep working; production DI
     * binds the container singleton.
     */
    private CookiePolicy $cookiePolicy;

    /**
     * S-server-auth-07: the DB handle is kept so the JIT branch can read
     * `auth.signup_mode` through SettingsRepository exactly like the rest of
     * the auth stack does. Null on hand-built test constructions → the JIT
     * leg reports "no gate resolved" and keeps the legacy active-create.
     */
    private ?Connection $db;

    /** Provider family + default single-instance sentinel for GitHub. */
    private const string GITHUB_PROVIDER = 'github';
    private const string DEFAULT_INSTANCE = '';

    /** The state-context `intent` marker for an account-link authorize flow. */
    private const string LINK_INTENT = 'link';

    /** Safe same-origin fallback when a link flow omits redirect_uri. */
    private const string DEFAULT_LINK_REDIRECT = '/app';

    /** This server's GitHub callback path (the tail of the absolute redirect_uri). */
    private const string CALLBACK_PATH = '/auth/github/callback';

    /**
     * Browser-binding cookie for the issued OAuth state (review r1 Finding 2).
     * HttpOnly + Secure + SameSite=Lax, and short-lived: it only has to survive
     * the round trip to GitHub. The mechanics live in {@see StateCorrelation};
     * OIDC uses the same helper under its own cookie name.
     */
    private const string CORRELATION_COOKIE = 'phlix_oauth_github';

    /** The state-context key holding the authorize-time absolute redirect_uri. */
    private const string CALLBACK_URL_KEY = 'callback_url';

    /**
     * The PUBLIC body of the `callback_url_not_configured` 503.
     *
     * Deliberately generic (review r3, finding 6): `/auth/github/authorize` is
     * reachable unauthenticated, so the response must not hand an anonymous visitor
     * this server's deployment shape (`PHLIX_DOMAIN`, `scripts/install.sh`, which of
     * the two conditions fired). The machine-readable `error` code
     * `callback_url_not_configured` is the stable contract; the full operator
     * remedy lives in the AUTH-channel log line
     * ({@see self::callbackUrlNotConfigured()}).
     */
    private const string CALLBACK_URL_UNAVAILABLE = 'Sign-in with GitHub is not fully configured '
        . 'on this server. Ask the administrator to check the server log.';

    public function __construct(
        AuthProviderRegistry $registry,
        UserRepository $userRepository,
        JwtHandler $jwtHandler,
        ?OAuth2StateStore $stateStore = null,
        ?Connection $db = null,
        ?AuthProviderBootstrapper $bootstrapper = null,
        ?UserIdentityRepository $identities = null,
        ?GithubPlugin $plugin = null,
        ?CookiePolicy $cookiePolicy = null,
    ) {
        $this->registry = $registry;
        $this->userRepository = $userRepository;
        $this->jwtHandler = $jwtHandler;
        $this->bootstrapper = $bootstrapper;
        $this->identities = $identities;
        $this->plugin = $plugin;
        $this->cookiePolicy = $cookiePolicy ?? new CookiePolicy();
        $this->db = $db;

        if ($stateStore !== null) {
            $this->stateStore = $stateStore;
        } elseif ($db !== null) {
            $this->stateStore = new DbOAuth2StateStore($db, self::GITHUB_PROVIDER);
        } else {
            // Test-only fallback. Production DI injects Connection so the shared
            // oauth_state_store table is used (see AuthServicesProvider).
            $this->stateStore = new InMemoryOAuth2StateStore();
        }
    }

    /**
     * S-server-auth-07: resolve `auth.signup_mode` for the just-in-time JIT
     * create, mirroring AuthManager::resolveSignupMode()'s fail-closed law.
     *
     * The controller already holds the Connection production DI binds the
     * state store on, so the settings read uses the SHIPPED store semantics
     * (DB override, then the config-file default — currently 'approval').
     * A store that cannot be read fails closed to 'approval'; a hand-built
     * construction without a DB reports "no gate resolved" (null) so the
     * repository keeps its legacy byte-identical active-create.
     */
    private function resolveJitSignupMode(): ?string
    {
        if ($this->db === null) {
            return null;
        }

        try {
            $mode = (new SettingsRepository($this->db))->getEffective('auth.signup_mode');
        } catch (\Throwable $e) {
            LoggerFactory::get(LogChannels::AUTH)->error(
                'auth.signup_mode read failed for provider JIT: ' . $e->getMessage(),
            );

            return 'approval';
        }

        if (!is_string($mode)) {
            return 'approval';
        }

        return in_array($mode, ['open', 'approval', 'disabled'], true) ? $mode : 'approval';
    }

    /**
     * The registry INSTANCE KEY for the built-in GitHub provider (default
     * instance → the family name verbatim, `github`).
     */
    private static function githubInstanceKey(): string
    {
        return AuthProviderRegistry::instanceKey(self::GITHUB_PROVIDER, self::DEFAULT_INSTANCE);
    }

    /**
     * GET /auth/github/authorize — begin the login flow.
     *
     * @param Request $request
     * @param array<string, string> $params
     * @return Response
     */
    public function authorize(Request $request, array $params): Response
    {
        return $this->beginAuthorization($request, null);
    }

    /**
     * GET /auth/identities/link/github (AUTHENTICATED) — begin a link flow.
     *
     * The initiating user id is read from the validated session ({@see Request::$userId},
     * gated by AuthMiddleware) and bound into the SERVER-SIDE state context — never
     * the client-visible `state` — so a client can neither forge nor swap it. This
     * is the defence against linking an external identity onto a victim's account.
     *
     * @param Request $request
     * @param array<string, string> $params
     * @return Response
     */
    public function authorizeLink(Request $request, array $params): Response
    {
        $userId = $request->userId;
        if (!is_string($userId) || $userId === '') {
            return (new Response())->status(401)->json([
                'error' => ControllerCopy::UNAUTHENTICATED_LABEL,
                'code' => 'auth.required',
            ]);
        }

        return $this->beginAuthorization($request, [
            'intent' => self::LINK_INTENT,
            'link_user_id' => $userId,
        ]);
    }

    /**
     * Shared authorize machinery for the login + link flows.
     *
     * @param array<string, mixed>|null $linkContext Server-side link envelope, or
     *                                              null for a plain login.
     */
    private function beginAuthorization(Request $request, ?array $linkContext): Response
    {
        $query = $request->query;
        $isLink = $linkContext !== null;

        $redirectUri = is_string($query['redirect_uri'] ?? null) ? $query['redirect_uri'] : '';
        if ($redirectUri === '' && $isLink) {
            $redirectUri = self::DEFAULT_LINK_REDIRECT;
        }
        if ($redirectUri === '') {
            return (new Response())->status(400)->json([
                'error' => 'missing_redirect_uri',
                'message' => 'redirect_uri query parameter is required',
            ]);
        }

        // Allowlist the return target BEFORE it is bound into the state envelope:
        // the callback mints a real session, so a foreign origin here would be an
        // account-takeover phishing vector.
        if (!self::isSafeRedirectTarget($redirectUri)) {
            return (new Response())->status(400)->json([
                'error' => 'invalid_redirect_uri',
                'message' => 'redirect_uri must be a same-origin relative path',
            ]);
        }

        // Reconcile THIS worker's registry with the persisted `auth.github.enabled`
        // flag (settings-only, no network I/O), so a worker that booted before
        // GitHub was enabled doesn't 503 here.
        $this->bootstrapper?->ensureProviderRegistered(AuthProviderBootstrapper::GITHUB);

        $provider = $this->resolveProvider();
        if ($provider === null) {
            return (new Response())->status(503)->json([
                'error' => 'provider_not_configured',
                'message' => 'GitHub provider is not enabled',
            ]);
        }

        // Finding 1 (HIGH) — GitHub matches the redirect_uri's scheme/host/port
        // against the registered OAuth-App callback, so it MUST be absolute. The
        // resolved value is bound into the server-side state below and replayed
        // verbatim at token exchange.
        $callbackUrl = $this->resolveCallbackUrl($request);
        if ($callbackUrl === null) {
            // Fail CLOSED: no state row is written and no correlation cookie is
            // issued, so nothing about this request survives it (review r3).
            return $this->callbackUrlNotConfigured($request);
        }

        // RFC 7636 PKCE — generated per request (GitHub ignores it today, but it
        // is harmless and future-proof); the CSRF `state` is the real protection.
        $codeVerifier = Pkce::generateCodeVerifier();
        $codeChallenge = Pkce::computeCodeChallenge($codeVerifier);

        $stateId = Token::state();
        $stateData = [
            'sid' => $stateId,
            'redirect_uri' => $redirectUri,
        ];
        $stateValue = base64_encode((string) json_encode($stateData));

        // Finding 2 (MED) — bind the state to THIS browser. Only the hash of the
        // correlation secret is persisted, so a database read cannot forge a
        // matching cookie.
        $correlation = StateCorrelation::issue();

        $context = $linkContext ?? [];
        $context[StateCorrelation::CONTEXT_KEY] = StateCorrelation::fingerprint($correlation);
        $context[self::CALLBACK_URL_KEY] = $callbackUrl;

        $this->stateStore->put($stateId, $codeVerifier, $context);

        $authorizationUrl = $provider->buildAuthorizationUrl(
            $callbackUrl,
            $stateValue,
            $codeChallenge,
        );

        $response = (new Response())->status(302)->header('Location', $authorizationUrl);
        StateCorrelation::attach($response, self::CORRELATION_COOKIE, $correlation);

        return $response;
    }

    /**
     * GET /auth/github/callback — exchange the code and log in (or link).
     *
     * @param Request $request
     * @param array<string, string> $params
     * @return Response
     */
    public function callback(Request $request, array $params): Response
    {
        $query = $request->query;

        $code = is_string($query['code'] ?? null) ? $query['code'] : null;
        $state = is_string($query['state'] ?? null) ? $query['state'] : null;
        $error = is_string($query['error'] ?? null) ? $query['error'] : null;

        if ($error !== null) {
            // Finding 9 — never reflect provider-supplied error text; map it onto
            // a known internal code instead.
            return (new Response())->status(400)->json([
                'error' => self::normalizeProviderError($error),
                'message' => 'Authorization failed',
            ]);
        }

        if ($code === null) {
            return (new Response())->status(400)->json([
                'error' => 'missing_code',
                'message' => 'Authorization code is required',
            ]);
        }

        if ($state === null) {
            return (new Response())->status(400)->json([
                'error' => 'missing_state',
                'message' => 'State parameter is required',
            ]);
        }

        $stateDecoded = base64_decode($state, true);
        if ($stateDecoded === false || !is_array(json_decode($stateDecoded, true))) {
            return (new Response())->status(400)->json([
                'error' => 'invalid_state',
                'message' => 'State parameter is invalid',
            ]);
        }

        /** @var array<string, mixed> $stateArray */
        $stateArray = json_decode($stateDecoded, true);
        $redirectUri = is_string($stateArray['redirect_uri'] ?? null) ? $stateArray['redirect_uri'] : '';
        $stateId = is_string($stateArray['sid'] ?? null) ? $stateArray['sid'] : '';

        // Re-validate the return target read back from the state envelope before it
        // is used in ANY redirect below.
        if (!self::isSafeRedirectTarget($redirectUri)) {
            return (new Response())->status(400)->json([
                'error' => 'invalid_redirect_uri',
                'message' => 'redirect_uri must be a same-origin relative path',
            ]);
        }

        if ($stateId === '') {
            return (new Response())->status(403)->json([
                'error' => 'invalid_state',
                'message' => 'State parameter is missing the session identifier',
            ]);
        }

        // One-shot consume of the PKCE verifier issued alongside this state. A
        // missing/replayed entry is a CSRF/replay attempt → 403.
        $stored = $this->stateStore->consume($stateId);
        if ($stored === null) {
            // `sid` comes out of the client's base64-JSON `state` with no shape
            // validation, so it is fully attacker-chosen — same class of input as the
            // `Host` header and bounded the same way (review r3, finding 2).
            LoggerFactory::get(LogChannels::AUTH)->warning('GitHub state mismatch', [
                'sid' => CallbackUrl::sanitizeForLog($stateId),
            ]);
            return (new Response())->status(403)->json([
                'error' => 'invalid_state',
                'message' => 'State parameter does not match an issued request',
            ]);
        }

        $codeVerifier = $stored['code_verifier'];
        $context = isset($stored['context']) && is_array($stored['context']) ? $stored['context'] : [];
        $isLinkFlow = ($context['intent'] ?? null) === self::LINK_INTENT;

        // Finding 2 (MED) — the state must have been issued to THIS browser.
        // Without this an attacker could complete the flow with their own GitHub
        // account and then have a victim's browser issue the resulting callback,
        // which would hand the victim a session for the ATTACKER's account
        // (SameSite=Lax does not restrict Set-Cookie).
        if (!StateCorrelation::matches($request, self::CORRELATION_COOKIE, $context)) {
            LoggerFactory::get(LogChannels::AUTH)->warning('GitHub state not bound to this browser', [
                'sid' => CallbackUrl::sanitizeForLog($stateId),
            ]);
            return $this->clearCorrelation((new Response())->status(403)->json([
                'error' => 'invalid_state',
                'message' => 'State parameter was not issued to this browser session',
            ]));
        }

        // Finding 1 (HIGH) — replay the EXACT absolute redirect_uri the authorize
        // step sent (GitHub rejects the exchange when the two differ). NEW-8:
        // re-validate it on the way out (only server code writes that key, so this
        // is defence in depth); a value that no longer passes falls back to a fresh
        // resolve, which is also the path a state row issued before this field
        // existed takes.
        $configuredRedirectUri = $this->configuredRedirectUri();
        $callbackUrl = $this->replayCallbackUrl($context, $configuredRedirectUri)
            ?? $this->resolveCallbackUrl($request, $configuredRedirectUri);
        if ($callbackUrl === null) {
            return $this->clearCorrelation($this->callbackUrlNotConfigured($request));
        }

        // Request-path self-heal (see beginAuthorization()).
        $this->bootstrapper?->ensureProviderRegistered(AuthProviderBootstrapper::GITHUB);

        $provider = $this->resolveProvider();
        if ($provider === null) {
            return $this->clearCorrelation((new Response())->status(503)->json([
                'error' => 'provider_not_configured',
                'message' => 'GitHub provider is not enabled',
            ]));
        }

        try {
            $result = $provider->authenticate([
                'code' => $code,
                'redirect_uri' => $callbackUrl,
                'code_verifier' => $codeVerifier,
            ]);

            if ($result->isFailure()) {
                return $this->errorRedirect($redirectUri, self::classifyAuthFailure($result->error));
            }

            if ($isLinkFlow) {
                return $this->completeLink($result, $context, $redirectUri);
            }

            $userId = $result->userId;
            $externalId = is_string($result->externalId) ? $result->externalId : '';
            $email = $result->getEmail();
            $displayName = $result->getDisplayName();
            $providerName = is_string($result->attributes['provider'] ?? null)
                ? $result->attributes['provider']
                : self::GITHUB_PROVIDER;

            $newUserStatus = null;

            if ($userId === null) {
                // S-server-auth-07 (review r1 #3): the JIT create honors
                // `auth.signup_mode`, resolved from the same settings store the
                // rest of the auth stack reads; the repository then parks
                // approval-mode first-logins on the 'pending' status (no token
                // mint below) and refuses disabled-mode ones outright with
                // register()'s SignupDisabledException voice. The read lives
                // INSIDE the create-only branch: an existing identity must not
                // pay for a settings lookup it can never influence.
                $signupMode = $this->resolveJitSignupMode();
                $jitCreated = null;

                try {
                    $userId = $this->userRepository->findOrCreateByExternalId(
                        $providerName,
                        $externalId,
                        $email,
                        $displayName,
                        $jitCreated,
                        $signupMode,
                        $newUserStatus,
                    );
                } catch (SignupDisabledException $e) {
                    // Known signup-disabled voice (register()'s own machine
                    // code — zero new wire codes); detail to the auth log, not
                    // the URL beyond the stable code.
                    LoggerFactory::get(LogChannels::AUTH)->warning(
                        'GitHub login refused: signups are closed on this server',
                        [
                            'external_id' => $externalId,
                            'error' => $e->getMessage(),
                        ],
                    );

                    return $this->errorRedirect(
                        $redirectUri,
                        SignupDisabledException::ERROR_CODE,
                    );
                } catch (\Throwable $e) {
                    // Finding 4 (MED) — `users.username`/`users.email` are NOT NULL
                    // UNIQUE, so an existing local/OIDC account holding the GitHub
                    // e-mail makes the INSERT fail. Classify it by re-reading (the
                    // row's presence is the authoritative signal) and hand back an
                    // ACTIONABLE code instead of an opaque `internal`, so the user
                    // is told to sign in and link at /auth/identities/link/github.
                    // We never resolve the login onto that account by e-mail.
                    //
                    // Review r2 NEW-7: the USERNAME twin counts too —
                    // UserRepository::findOrCreateByExternalId() seeds
                    // `username = $email`, so a local account whose *username* is
                    // this e-mail (with a different e-mail column) hits
                    // UNIQUE(username) and would otherwise dead-end on `internal`.
                    if ($this->identifierAlreadyRegistered($email)) {
                        LoggerFactory::get(LogChannels::AUTH)->warning(
                            'GitHub login blocked: e-mail already belongs to a local account',
                            ['external_id' => $externalId],
                        );
                        return $this->errorRedirect($redirectUri, 'email_already_registered');
                    }

                    throw $e;
                }
            }

            // S-server-auth-07: an approval-parked JIT account must leave this
            // callback with NO session — zero token mint, zero auth cookies.
            // The user is told (in the register() family's notice voice, whose
            // copy this is) that the account awaits administrator approval.
            if ($newUserStatus === 'pending') {
                LoggerFactory::get(LogChannels::AUTH)->warning(
                    'GitHub JIT account parked for administrator approval; no session issued',
                    ['external_id' => $externalId],
                );

                return $this->errorRedirect($redirectUri, AccountInactiveException::ERROR_PENDING);
            }

            // S-server-auth-07 (review r1 CRITICAL): the parked-status flag only
            // covers the row created on THIS request. An owner whose account is
            // still 'pending' (or was later disabled) resolved on a RETRY
            // callback would otherwise mint straight through. The mint seat gains
            // the live status read the REST seam (AuthManager::blockingMintStatus,
            // S-server-auth-04) already enforces on every other path: a
            // non-active status refuses with AccountInactiveException's own
            // machine codes — zero new wire codes, zero cookies. A non-string
            // status (unresolved/mock double) keeps the legacy pass-through.
            $accountStatus = $this->userRepository->getStatus($userId);
            if (is_string($accountStatus) && $accountStatus !== 'active') {
                LoggerFactory::get(LogChannels::AUTH)->warning(
                    'GitHub sign-in refused: the account is not active',
                    [
                        'external_id' => $externalId,
                        'status' => $accountStatus,
                    ],
                );

                return $this->errorRedirect(
                    $redirectUri,
                    AccountInactiveException::forStatus($accountStatus)->errorCode,
                );
            }

            try {
                $tokens = $this->createTokensForUser($userId);
            } catch (PasswordChangeRequiredException) {
                // SRV-M18 rework (review server__pm): a held account is
                // answered like every other callback sign-in refusal — the
                // fixed code on the allowlisted redirect, NO cookies. Caught
                // here so it never falls into the generic ?error=internal arm.
                LoggerFactory::get(LogChannels::AUTH)->warning(
                    'GitHub sign-in refused: the account carries the must-change-password hold',
                    ['user_id' => $userId],
                );

                return $this->errorRedirect($redirectUri, 'password_change_required');
            }

            // Deliver the session as HttpOnly cookies and 302 to the clean,
            // allowlisted same-origin path with NO token query string. The
            // now-spent correlation cookie is expired on the same response
            // (NEW-10).
            $response = $this->clearCorrelation(
                (new Response())->status(302)->header('Location', $redirectUri),
            );
            $this->attachAuthCookies($response, $tokens, $request);

            return $response;
        } catch (\Throwable $e) {
            LoggerFactory::get(LogChannels::AUTH)->error('GitHub callback failed', [
                'error' => $e->getMessage(),
            ]);

            return $this->errorRedirect($redirectUri, 'internal');
        }
    }

    /**
     * Expire the spent correlation cookie (review r2 NEW-10). Applied to every
     * response returned AFTER the one-shot state was consumed — the binding has
     * served its purpose at that point, so leaving the cookie for the remaining
     * TTL only invites a confusing 403 on a later, unrelated flow.
     */
    private function clearCorrelation(Response $response): Response
    {
        return StateCorrelation::clear($response, self::CORRELATION_COOKIE);
    }

    /**
     * Whether a local account already owns this e-mail — as its `email` OR as its
     * `username` (the r2 NEW-7 twin: {@see UserRepository::findOrCreateByExternalId()}
     * seeds `username = $email`). The classification for Finding 4. Read-only and
     * failure-tolerant: any error here means "not the duplicate case", so the
     * caller re-throws the original create failure.
     */
    private function identifierAlreadyRegistered(?string $email): bool
    {
        if (!is_string($email) || $email === '') {
            return false;
        }

        try {
            if ($this->userRepository->emailExists($email)) {
                return true;
            }

            return $this->userRepository->usernameExists($email);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * 302 back to the allowlisted same-origin target with a fixed internal error
     * code, using the correct query separator (Finding 9 — the old code appended
     * `'?error='` unconditionally, producing `/app?a=1?error=…`).
     *
     * The join itself lives in the family's single source,
     * {@see StateCorrelation::errorRedirect()}, shared with the OIDC leg since
     * INFO-SERVER-49; the spent correlation cookie is expired there too
     * because every call site is downstream of the state consume (NEW-10).
     */
    private function errorRedirect(string $redirectUri, string $code): Response
    {
        return StateCorrelation::errorRedirect($redirectUri, $code, self::CORRELATION_COOKIE);
    }

    /**
     * Map a provider-supplied `error` query value onto the known OAuth2/GitHub
     * code set, or `provider_error` for anything else (Finding 9: the raw value
     * is never reflected back to the client).
     */
    private static function normalizeProviderError(string $error): string
    {
        $known = [
            'access_denied',
            'application_suspended',
            'redirect_uri_mismatch',
            'bad_verification_code',
            'incorrect_client_credentials',
            'unverified_user_email',
            'invalid_scope',
            'unsupported_response_type',
            'invalid_request',
            'server_error',
            'temporarily_unavailable',
        ];

        return in_array(strtolower($error), $known, true) ? strtolower($error) : 'provider_error';
    }

    /**
     * Collapse an {@see AuthResult::$error} (which may embed provider text) onto a
     * fixed internal code for the SPA (Finding 9).
     */
    private static function classifyAuthFailure(?string $error): string
    {
        $error = is_string($error) ? $error : '';

        if (str_starts_with($error, 'auth_error') || $error === 'missing_access_token') {
            return 'token_exchange_failed';
        }
        if (
            $error === 'profile_request_failed'
            || $error === 'invalid_profile_response'
            || $error === 'missing_user_id'
        ) {
            return 'profile_unavailable';
        }

        return 'auth_failed';
    }

    /**
     * Resolve THIS worker's registered GitHub provider, or null when it is not
     * registered / of the wrong type.
     */
    private function resolveProvider(): ?GithubOAuthProvider
    {
        if (!$this->registry->hasProvider(self::githubInstanceKey())) {
            return null;
        }
        $provider = $this->registry->getProvider(self::githubInstanceKey());

        return $provider instanceof GithubOAuthProvider ? $provider : null;
    }

    /**
     * Persist a verified GitHub identity as a link on the initiating user's
     * account, then 302 back to the same-origin app path. Same invariants +
     * conflict handling as the OIDC link branch.
     *
     * @param array<string, mixed> $context Server-side link context.
     */
    private function completeLink(AuthResult $result, array $context, string $redirectUri): Response
    {
        $linkUserId = is_string($context['link_user_id'] ?? null) ? $context['link_user_id'] : '';
        if ($linkUserId === '') {
            return (new Response())->status(400)->json([
                'error' => 'invalid_link_state',
                'message' => 'Link request is missing the initiating user',
            ]);
        }

        if ($this->identities === null) {
            LoggerFactory::get(LogChannels::AUTH)->error('GitHub link attempted without identity repository');
            return (new Response())->status(503)->json([
                'error' => 'link_unavailable',
                'message' => 'Account linking is not available',
            ]);
        }

        $externalId = is_string($result->externalId) ? $result->externalId : '';
        if ($externalId === '') {
            return (new Response())->status(400)->json([
                'error' => 'invalid_identity',
                'message' => 'Provider did not return a verified identity',
            ]);
        }

        $existing = $this->identities->findByProviderExternalId(
            self::GITHUB_PROVIDER,
            self::DEFAULT_INSTANCE,
            $externalId,
        );
        if ($existing !== null) {
            $ownerId = is_string($existing['user_id'] ?? null) ? $existing['user_id'] : '';
            if ($ownerId === $linkUserId) {
                return $this->linkSuccessRedirect($redirectUri);
            }
            return $this->identityConflict();
        }

        $providerData = $this->buildLinkProviderData($result);

        try {
            $this->identities->create(
                $linkUserId,
                self::GITHUB_PROVIDER,
                self::DEFAULT_INSTANCE,
                $externalId,
                $providerData,
            );
        } catch (\Throwable $e) {
            // Classify the failure by re-reading (the row's presence is the
            // authoritative signal — the MySQL wrapper flattens dup-key/FK/NOT-NULL
            // to SQLSTATE 23000 alike).
            $raced = $this->identities->findByProviderExternalId(
                self::GITHUB_PROVIDER,
                self::DEFAULT_INSTANCE,
                $externalId,
            );
            if ($raced === null) {
                LoggerFactory::get(LogChannels::AUTH)->error('GitHub identity link create failed', [
                    'error' => $e->getMessage(),
                ]);
                throw $e;
            }
            if (($raced['user_id'] ?? null) === $linkUserId) {
                return $this->linkSuccessRedirect($redirectUri);
            }
            LoggerFactory::get(LogChannels::AUTH)->warning('GitHub identity link conflict', [
                'error' => $e->getMessage(),
            ]);
            return $this->identityConflict();
        }

        return $this->linkSuccessRedirect($redirectUri);
    }

    /**
     * Build the (non-secret) provider metadata stored on a linked identity row.
     *
     * @return array<string, string>|null
     */
    private function buildLinkProviderData(AuthResult $result): ?array
    {
        $data = [];
        $email = $result->getEmail();
        if (is_string($email) && $email !== '') {
            $data['email'] = $email;
        }
        $name = $result->getDisplayName();
        if (is_string($name) && $name !== '') {
            $data['name'] = $name;
        }

        return $data === [] ? null : $data;
    }

    /**
     * 302 back to the allowlisted same-origin path with a `linked=github` marker.
     * Only reachable from the post-consume link branch, so the spent correlation
     * cookie is expired here too (NEW-10).
     */
    private function linkSuccessRedirect(string $redirectUri): Response
    {
        $separator = str_contains($redirectUri, '?') ? '&' : '?';
        $location = $redirectUri . $separator . 'linked=' . self::GITHUB_PROVIDER;

        return $this->clearCorrelation((new Response())->status(302)->header('Location', $location));
    }

    /**
     * 409 when the verified identity is already linked to a DIFFERENT account.
     */
    private function identityConflict(): Response
    {
        return $this->clearCorrelation((new Response())->status(409)->json([
            'error' => 'identity_already_linked',
            'message' => 'This external identity is already linked to another account',
        ]));
    }

    /**
     * The ABSOLUTE GitHub callback URL to advertise as `redirect_uri`, or null
     * when neither the operator setting nor the request yields one.
     *
     * GitHub compares the value's scheme/host/port with the registered OAuth-App
     * callback URL, so a path-only value (what this returned before review r1
     * Finding 1) always fails with `redirect_uri_mismatch`. Precedence:
     * the operator-configured `redirect_uri` plugin setting, else the request's
     * own scheme+Host — the latter ONLY when that Host is the operator's
     * configured public hostname (review r2 NEW-1), and NOT AT ALL when no public
     * hostname is configured (review r3 — fail closed). See {@see CallbackUrl}.
     *
     * Accepted consequence, documented so it is not a surprise: with `PHLIX_DOMAIN`
     * set, hitting `/auth/github/authorize` over a LAN IP, `localhost` or the relay
     * hostname now answers {@see callbackUrlNotConfigured()} instead of deriving.
     * That flow could never have completed anyway — the GitHub OAuth App has the
     * registered domain, not the LAN IP — and the `redirect_uri` setting covers an
     * operator who really does serve auth on a second hostname.
     *
     * @param string|null $configured Pre-read `redirect_uri` setting, so the
     *        callback path performs ONE settings read instead of two (NEW-6).
     */
    private function resolveCallbackUrl(Request $request, ?string $configured = null): ?string
    {
        return CallbackUrl::resolve(
            $configured ?? $this->configuredRedirectUri(),
            $request->getHeader('Host'),
            $request->getHeader('X-Forwarded-Proto'),
            self::CALLBACK_PATH,
            CallbackUrl::configuredHost(),
        );
    }

    /**
     * The `503 callback_url_not_configured` answer.
     *
     * The RESPONSE is generic (finding 6 — the route is unauthenticated); the LOG
     * line carries the whole actionable story: which of the two conditions fired,
     * the presented Host, the configured domain and both remedies.
     *
     * Emitted on both legs. On the authorize leg this is reached BEFORE the state
     * row and the correlation cookie are created, so a refused request leaves no
     * trace and cannot be resumed.
     */
    private function callbackUrlNotConfigured(Request $request): Response
    {
        $allowedHost = CallbackUrl::configuredHost();
        LoggerFactory::get(LogChannels::AUTH)->warning(
            'GitHub sign-in refused: no absolute callback URL could be resolved',
            [
                'reason' => $allowedHost === ''
                    ? 'PHLIX_DOMAIN is not set, so no callback may be derived from the request Host'
                    : 'the request Host is not the configured PHLIX_DOMAIN (the port is compared too)',
                'request_host' => CallbackUrl::sanitizeHostForLog($request->getHeader('Host')),
                'phlix_domain' => $allowedHost,
                'remedy' => 'set PHLIX_DOMAIN to this server\'s public host[:port] '
                    . '(scripts/install.sh --domain <domain>), or set an absolute redirect_uri '
                    . '(https://<domain>' . self::CALLBACK_PATH . ') in the GitHub provider settings '
                    . '— it must match the callback URL registered with the GitHub OAuth App',
            ],
        );

        return (new Response())->status(503)->json([
            'error' => 'callback_url_not_configured',
            'message' => self::CALLBACK_URL_UNAVAILABLE,
        ]);
    }

    /**
     * The state-carried authorize-time callback URL, re-validated (review r2
     * NEW-8), or null when the state carries none / it no longer passes.
     *
     * @param array<string, mixed> $context    The trusted server-side state context.
     * @param string               $configured The `redirect_uri` setting (pre-read).
     */
    private function replayCallbackUrl(array $context, string $configured): ?string
    {
        $stored = is_string($context[self::CALLBACK_URL_KEY] ?? null) ? $context[self::CALLBACK_URL_KEY] : '';
        if ($stored === '') {
            return null;
        }

        return CallbackUrl::isReplayable($stored, $configured, CallbackUrl::configuredHost())
            ? $stored
            : null;
    }

    /**
     * The operator-configured absolute `redirect_uri` plugin setting, or '' when
     * unset / no settings source is wired.
     */
    private function configuredRedirectUri(): string
    {
        if ($this->plugin === null) {
            return '';
        }
        $settings = $this->plugin->getSettings();

        return is_string($settings['redirect_uri'] ?? null) ? $settings['redirect_uri'] : '';
    }

    /**
     * Mint an access + refresh token pair for a user.
     *
     * @return array<string, string>
     */
    private function createTokensForUser(string $userId): array
    {
        // SRV-M18 rework (review server__pm): this leg minted full sessions
        // around the must-change-password hold — the browser-callback analogue
        // of the seam the finding named. The refusal law is the shared guard
        // every minter calls; callback() answers it via errorRedirect() the
        // way this surface answers every other sign-in refusal.
        PasswordChangeRequiredException::refuseIfHeld(
            $this->userRepository,
            null,
            $userId,
            'github_callback',
        );

        return [
            'access_token' => $this->jwtHandler->createAccessToken($userId),
            'refresh_token' => $this->jwtHandler->createRefreshToken($userId),
        ];
    }

    /**
     * Attach the minted session as HttpOnly cookies (never URL tokens) — through
     * the SAME {@see CookiePolicy} seam {@see AuthController::attachAuthCookies()}
     * uses (w28L1 R2, DD M2). Three laws govern the attach:
     *
     *  - §7 master switch: `auth.cookie.enabled=false` suppresses the pair on
     *    THIS path too (before this round the callback ignored the lever and
     *    persisted a session anyway — the rollback was a no-op here);
     *  - §2.1 custody: a device marker or a non-same-site Origin classifies the
     *    exchange bearer-side, and bearer-class responses never receive
     *    Set-Cookie. formEra=true: a top-level IdP redirect back to
     *    /auth/github/callback is the form-era browser surface by construction
     *    (no fetch metadata accompanies it), so the browser-class limb is the
     *    shipped posture and the two vetoes above remain the only demotion path;
     *  - CD-3a Secure bit: {@see CookiePolicy::cookiesSecure()} — the env
     *    switch now joins its stored `auth.cookie.insecure` twin (the previous
     *    bare `getenv('PHLIX_COOKIE_INSECURE')` read honored only the env form).
     *
     * The §2.4 scheme gate is deliberately NOT applied on this surface: the
     * callback's redirect target is decided by the IdP round trip, and gating
     * issuance on X-Forwarded-Proto here would change the shipped LAN-https
     * behavior beyond the DD's enumerated deltas (banked follow-up row in the
     * round-2 register for a wave aligning scheme across surfaces).
     *
     * @param array<string, string> $tokens access_token + refresh_token pair.
     */
    private function attachAuthCookies(Response $response, array $tokens, Request $request): void
    {
        if (!$this->cookiePolicy->cookieModeEnabled()) {
            return;
        }

        if (
            $this->cookiePolicy->custodyMode(
                true,
                $request->getHeader('X-Phlix-Device-Type'),
                $request->getHeader('Origin'),
                $request->getHeader('Host'),
                $request->getHeader('Sec-Fetch-Site'),
            ) !== CookiePolicy::MODE_COOKIE
        ) {
            return;
        }

        $secure = $this->cookiePolicy->cookiesSecure();

        $response->cookie(
            AuthController::SESSION_COOKIE,
            $tokens['access_token'],
            maxAge: $this->jwtHandler->accessTtl(),
            secure: $secure,
            httpOnly: true,
            sameSite: 'Lax',
        );
        $response->cookie(
            AuthController::REFRESH_COOKIE,
            $tokens['refresh_token'],
            maxAge: $this->jwtHandler->refreshTtl(),
            secure: $secure,
            httpOnly: true,
            sameSite: 'Lax',
        );
    }

    /**
     * Same-origin relative-path allowlist for the post-login return target — the
     * same rule the OIDC callback enforces (rejects absolute/scheme-relative URLs
     * and CR/LF header injection).
     */
    private static function isSafeRedirectTarget(string $uri): bool
    {
        if ($uri === '') {
            return false;
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $uri) === 1) {
            return false;
        }
        if ($uri[0] !== '/') {
            return false;
        }
        if (str_starts_with($uri, '//') || str_starts_with($uri, '/\\')) {
            return false;
        }

        return true;
    }
}
