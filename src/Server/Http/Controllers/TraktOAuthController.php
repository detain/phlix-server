<?php

/**
 * Phlix media server component: Controllers.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Server\Http\Controllers;

use Phlix\Server\Integrations\Trakt\HttpClient;
use Phlix\Server\Integrations\Trakt\DbTraktOAuthStateStore;
use Phlix\Server\Integrations\Trakt\InvalidOAuthStateException;
use Phlix\Server\Integrations\Trakt\TraktApi;
use Phlix\Server\Integrations\Trakt\TraktOAuthStateStore;
use Phlix\Server\Integrations\Trakt\TraktOperatorConfig;
use Phlix\Server\Integrations\Trakt\TraktSettings;
use Phlix\Plugins\Repository\PluginRepository;
use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Common\Token;
use Phlix\Admin\SettingsRepository;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\Response;
use Psr\Log\LoggerInterface;
use Workerman\MySQL\Connection;

/**
 * Handles the OAuth2 callback for Trakt.tv authentication.
 *
 * GET /api/v1/oauth/trakt/callback?code=XXX&state=YYY
 *
 * Exchanges the authorization code for tokens and stores them
 * in the plugin settings.
 *
 * @package Phlix\Server\Http\Controllers
 * @since   0.14.0
 */
final class TraktOAuthController
{
    private ?LoggerInterface $logger;
    private TraktOAuthStateStore $stateStore;
    private ?string $configFile;
    private ?SettingsRepository $settings;
    private ?PluginRepository $plugins;
    /**
     * @var mixed
     */
    private $cipher = null;

    /**
     * Plugin manifest name for the Trakt plugin.
     */
    private const TRAKT_PLUGIN_NAME = 'phlix-plugin-trakt';

    /*
     * The `trakt.client_id` / `trakt.client_secret` / `trakt.redirect_uri`
     * setting-key map used to live here. It now has ONE owner,
     * {@see TraktOperatorConfig::SETTING_KEY_MAP}, shared with
     * {@see \Phlix\Plugins\Scrobbler\Trakt\TraktPlugin} — which read the same
     * config file with NO overlay at all, so an operator's admin-saved
     * credentials reached the OAuth connect flow and never reached sync.
     */

    /**
     * @param LoggerInterface|null      $logger             Optional PSR-3 logger
     * @param TraktOAuthStateStore|null $stateStore         Server-side store for the
     *                                                      per-request CSRF `state`
     *                                                      + PKCE `code_verifier`.
     *                                                      REQUIRED wiring: pass a
     *                                                      store explicitly, or pass
     *                                                      a $db Connection so the
     *                                                      DB-backed {@see
     *                                                      DbTraktOAuthStateStore}
     *                                                      is built; supplying
     *                                                      neither fails loudly at
     *                                                      construction.
     * @param string|null               $configFile         Absolute path to the Trakt operator-creds
     *                                                      config file. Defaults to {@see
     *                                                      self::configPath()} (the real
     *                                                      config/scrobblers/trakt.php); overridable
     *                                                      so the config-loading and "not
     *                                                      configured" paths are unit-testable
     *                                                      without a project-root file.
     * @param SettingsRepository|null   $settings           When supplied, operator
     *                                                      credentials saved in
     *                                                      the admin Settings page
     *                                                      (server_settings table)
     *                                                      take precedence over
     *                                                      the environment/file
     *                                                      config.
     * @param Connection|null           $db                 Workerman MySQL connection. When supplied,
     *                                                      the DB-backed {@see
     *                                                      DbTraktOAuthStateStore} is used instead of
     *                                                      an explicitly-passed store to avoid race
     *                                                      conditions in Workerman.
     * @param PluginRepository|null     $plugins            Repository for reading/writing
     *                                                      plugin settings (used to
     *                                                      persist OAuth tokens).
     * @param string|null               $tokenEncryptionKey 32-byte key for encrypting OAuth
     *                                                      tokens at rest. When null or
     *                                                      invalid, tokens are stored as
     *                                                      plaintext (not recommended for
     *                                                      production). Set via
     *                                                      `token_encryption_key` in
     *                                                      config/scrobblers/trakt.php or
     *                                                      TRAKT_TOKEN_ENCRYPTION_KEY env
     *                                                      var.
     * @param \Closure|null             $adminGate          M-4 (security audit 2026-09-30):
     *                                                      privileged-callback gate,
     *                                                      `fn(Request): ?Response` —
     *                                                      non-null return short-circuits
     *                                                      the callback with that Response
     *                                                      (the production wiring is
     *                                                      {@see \Phlix\Server\Http\Middleware\AdminMiddleware},
     *                                                      which 401s anonymous callers and
     *                                                      403s non-admins with the registered
     *                                                      `auth.required`/`auth.not_admin`
     *                                                      codes). FAIL-CLOSED: a null gate
     *                                                      denies the callback with 403
     *                                                      `auth.not_admin` — the gate can
     *                                                      never be skipped by omission.
     */
    public function __construct(
        ?LoggerInterface $logger = null,
        ?TraktOAuthStateStore $stateStore = null,
        ?string $configFile = null,
        ?SettingsRepository $settings = null,
        ?Connection $db = null,
        ?PluginRepository $plugins = null,
        ?string $tokenEncryptionKey = null,
        private readonly ?\Closure $adminGate = null,
    ) {
        $this->logger = $logger;
        $this->configFile = $configFile;
        $this->settings = $settings;
        $this->plugins = $plugins;

        // Initialize the token cipher from the shared v0.60.0 SSOT (the
        // plugin may not be installed, so the key can be absent). Degrades
        // to storing plaintext tokens when the cipher is unavailable. The
        // shared class logs only through its injected seam, so the seam is
        // pinned to the AUTH channel — the same channel the retired
        // server-side cipher hardcoded its three operator notices to
        // (key-file warning, plaintext-degrade warning, legacy-passthrough
        // notice). The container's default LoggerInterface is the
        // APPLICATION channel; passing it through would silently move the
        // "tokens stored in PLAINTEXT" warning off the auth log (PLATE-12b r1).
        if (
            $tokenEncryptionKey !== null
            && class_exists(\Phlix\Shared\Security\SodiumTokenCipher::class)
        ) {
            $this->cipher = \Phlix\Shared\Security\SodiumTokenCipher::fromConfig(
                $tokenEncryptionKey,
                null,
                LoggerFactory::get(LogChannels::AUTH),
            );
        } else {
            $this->cipher = null;
        }

        if ($stateStore !== null) {
            $this->stateStore = $stateStore;
        } elseif ($db !== null) {
            $this->stateStore = new DbTraktOAuthStateStore($db);
        } else {
            throw new \LogicException(
                'TraktOAuthController requires an OAuth state store: pass $stateStore explicitly or'
                . ' a $db Connection so the DB-backed DbTraktOAuthStateStore is built. The former'
                . ' $_SESSION-backed store was removed — it is not request-scoped under a'
                . ' process-resident (Workerman) server and cannot safely hold one-shot state.'
            );
        }
    }

    /**
     * Initiate OAuth2 PKCE flow — redirect user to Trakt.
     *
     * GET /api/v1/oauth/trakt
     *
     * @param Request               $request
     * @param array<string, string> $params
     *
     * @return Response
     *
     * @since 0.14.0
     */
    public function authorize(Request $request, array $params): Response
    {
        $config = $this->loadConfig();

        $clientId = is_string($config['client_id'] ?? null) ? $config['client_id'] : '';
        $clientSecret = is_string($config['client_secret'] ?? null) ? $config['client_secret'] : '';
        $redirectUri = is_string($config['redirect_uri'] ?? null)
            ? $config['redirect_uri']
            : 'https://localhost/api/v1/oauth/trakt/callback';

        if ($clientId === '' || $clientSecret === '') {
            // authorize() is reached by a full-page browser redirect from the
            // "Connect to Trakt" button, so a raw JSON 400 would dump unreadable
            // text at the user. Render a friendly HTML page explaining that the
            // operator must register a Trakt application and supply credentials.
            return $this->notConfiguredPage();
        }

        $state = Token::state();
        $codeVerifier = Token::pkceVerifier();

        $api = new TraktApi(new HttpClient(), $clientId, $clientSecret);
        $authUrl = $api->getAuthUrl($state, $codeVerifier, $redirectUri);

        // M-4 (security audit 2026-09-30): bind the state to the identity that
        // initiated the flow. The callback requires an admin whose id matches
        // this binding, so neither an anonymous-issued state nor one issued to
        // another user can ever complete a server-wide Trakt bind.
        $initiatingUserId = is_string($request->userId) && $request->userId !== ''
            ? $request->userId
            : null;
        $this->stateStore->put($state, $codeVerifier, $initiatingUserId);

        return (new Response())
            ->status(302)
            ->header('Location', $authUrl);
    }

    /**
     * Handle OAuth2 callback — exchange code for tokens.
     *
     * GET /api/v1/oauth/trakt/callback
     *
     * @param Request               $request
     * @param array<string, string> $params
     *
     * @return Response
     *
     * @since 0.14.0
     */
    public function callback(Request $request, array $params): Response
    {
        // M-4 (security audit 2026-09-30): the admin gate runs BEFORE any
        // state handling — a caller who may never complete the bind must not
        // be able to burn (consume) a legitimately-issued one-shot state
        // either. Deny returns the gate's own 401/403 Response.
        $denial = $this->denyUnlessAdmin($request);
        if ($denial !== null) {
            return $denial;
        }

        $code = $request->queryString('code') ?? '';
        $state = $request->queryString('state') ?? '';
        $error = $request->queryString('error') ?? '';

        if ($error !== '') {
            $this->logger?->warning('Trakt OAuth error', ['error' => $error]);
            return $this->redirect('/app/admin/services?trakt=error');
        }

        if ($code === '' || $state === '') {
            return $this->redirect('/app/admin/services?trakt=error');
        }

        try {
            $entry = $this->consumeState($state);
        } catch (InvalidOAuthStateException $e) {
            $this->logger?->warning(
                'Trakt OAuth state validation failed',
                [
                'reason' => $e->getMessage(),
                ]
            );
            return $this->redirect('/app/admin/services?trakt=error');
        }

        // M-4: the admin COMPLETING the bind must be the SAME identity that
        // INITIATED it, and the state must have been issued to somebody at all.
        // An unbound row (pre-M-4 issuance, or authorize() reached without an
        // authenticated session) is refused outright — never a wildcard pass.
        $callerUserId = is_string($request->userId) ? $request->userId : '';
        $boundUserId = $entry['user_id'];
        if ($boundUserId === null || !hash_equals($boundUserId, $callerUserId)) {
            $this->logger?->warning(
                'Trakt OAuth callback identity mismatch',
                [
                'reason' => $boundUserId === null ? 'state_not_bound_to_an_identity' : 'state_bound_to_another_user',
                ]
            );
            return $this->redirect('/app/admin/services?trakt=error');
        }

        $codeVerifier = $entry['code_verifier'];

        $config = $this->loadConfig();

        $clientId = is_string($config['client_id'] ?? null) ? $config['client_id'] : '';
        $clientSecret = is_string($config['client_secret'] ?? null) ? $config['client_secret'] : '';
        $redirectUri = is_string($config['redirect_uri'] ?? null)
            ? $config['redirect_uri']
            : 'https://localhost/api/v1/oauth/trakt/callback';

        if ($clientId === '' || $clientSecret === '') {
            return $this->redirect('/app/admin/services?trakt=error');
        }

        try {
            $api = new TraktApi(new HttpClient(), $clientId, $clientSecret);
            $tokens = $api->exchangeCode($code, $codeVerifier, $redirectUri);

            $expiresInRaw = $tokens['expires_in'] ?? 0;
            $expiresIn = is_numeric($expiresInRaw) ? (int) $expiresInRaw : 0;
            $expiresAt = time() + $expiresIn;

            $accessToken = is_string($tokens['access_token'] ?? null) ? $tokens['access_token'] : '';
            $refreshToken = is_string($tokens['refresh_token'] ?? null) ? $tokens['refresh_token'] : '';

            // Fetch username from Trakt /users/me endpoint
            $username = '';
            $userProfile = $api->getMe($accessToken);
            if ($userProfile !== null) {
                $username = is_string($userProfile['username'] ?? null) ? $userProfile['username'] : '';
            }

            // Persist tokens and username via PluginRepository.
            // Tokens are encrypted via toStorageArray($cipher) before storage,
            // matching how TraktPlugin stores rotated tokens.
            if ($this->plugins !== null && $accessToken !== '') {
                $currentSettings = $this->loadTraktSettingsArray();

                $settingsObj = new TraktSettings(
                    accessToken: $accessToken,
                    refreshToken: $refreshToken,
                    expiresAt: $expiresAt,
                    username: $username,
                    syncEnabled: is_bool($currentSettings['sync_enabled'] ?? null)
                        ? $currentSettings['sync_enabled']
                        : true,
                    syncIntervalMinutes: is_int($currentSettings['sync_interval_minutes'] ?? null)
                        ? $currentSettings['sync_interval_minutes']
                        : 30,
                    scrobbleEnabled: is_bool($currentSettings['scrobble_enabled'] ?? null)
                        ? $currentSettings['scrobble_enabled']
                        : true,
                );

                // MERGE, never replace. PluginRepository::updateSettings() does a
                // wholesale `SET settings_json = ?`, and TraktSettings owns only 7 of
                // the manifest's 8 keys -- it has no `enabled` field at all. Writing
                // the DTO directly therefore DELETED the master on/off toggle every
                // time an admin completed the OAuth flow, and start.php:387 reads
                // `settings['enabled'] ?? false`, so the pull-sync timer silently
                // never armed again. Production was in exactly that state: valid
                // tokens, `sync_enabled: true`, and no `enabled` key.
                $this->plugins->updateSettings(
                    self::TRAKT_PLUGIN_NAME,
                    array_merge($currentSettings, $settingsObj->toStorageArray($this->cipher))
                );
            }

            $this->logger?->info(
                'Trakt OAuth success',
                [
                'username' => $username,
                ]
            );

            return $this->redirect('/app/admin/services?trakt=connected');
        } catch (\Exception $e) {
            $this->logger?->warning(
                'Trakt OAuth token exchange failed',
                [
                'error' => $e->getMessage(),
                ]
            );
            return $this->redirect('/app/admin/services?trakt=error');
        }
    }

    /**
     * Consume the saved (state, code_verifier) pair for an inbound callback,
     * reporting the identity the entry was bound to at initiation (M-4).
     *
     * @return array{code_verifier: string, user_id: ?string}
     *
     * @throws InvalidOAuthStateException when the state has never been
     *     issued, was already consumed, or does not match.
     */
    private function consumeState(string $state): array
    {
        $entry = $this->stateStore->consumeWithIdentity($state);
        if ($entry === null) {
            throw new InvalidOAuthStateException(
                'state mismatch or already consumed'
            );
        }
        return $entry;
    }

    /**
     * Run the M-4 privileged-callback gate.
     *
     * Returns the gate's denial Response (401 `auth.required` / 403
     * `auth.not_admin`) when the caller may not complete the bind, or null to
     * continue. A MISSING gate denies: fail-closed by construction, so the
     * gate can never be skipped by forgetting to wire it (S282 lesson — the
     * old nullable-and-skip shape failed OPEN; here null means REFUSE).
     */
    private function denyUnlessAdmin(Request $request): ?Response
    {
        if ($this->adminGate === null) {
            return (new Response())->status(403)->json([
                'error' => 'Forbidden',
                'code'  => 'auth.not_admin',
            ]);
        }

        return ($this->adminGate)($request);
    }

    /**
     * Build a 302 redirect to the given location.
     *
     * @param string $location Redirect target URL
     *
     * @return Response
     */
    private function redirect(string $location): Response
    {
        return (new Response())->status(302)->header('Location', $location);
    }

    /**
     * Load current Trakt settings from the plugins table.
     *
     * @return TraktSettings
     *
     * @throws \RuntimeException When plugin is not installed or settings cannot be loaded
     */
    private function loadTraktSettings(): TraktSettings
    {
        if ($this->plugins === null) {
            return new TraktSettings();
        }

        $plugin = $this->plugins->findByName('phlix-plugin-trakt');
        $settingsArray = $plugin->settings;

        return TraktSettings::fromArray($settingsArray);
    }

    /**
     * Load current Trakt settings as an array from the plugins table.
     *
     * @return array<string, mixed>
     */
    private function loadTraktSettingsArray(): array
    {
        if ($this->plugins === null) {
            return [];
        }

        try {
            $plugin = $this->plugins->findByName(self::TRAKT_PLUGIN_NAME);
            /**
 * @var array<string, mixed>
*/
            return $plugin->settings;
        } catch (\Exception $e) {
            $this->logger?->error(
                'Failed to load Trakt settings array',
                [
                'error' => $e->getMessage(),
                ]
            );
            return [];
        }
    }

    /**
     * Load Trakt plugin configuration.
     *
     * @return array<string, mixed>
     */
    private function loadConfig(): array
    {
        return TraktOperatorConfig::load($this->configPath(), $this->settings);
    }

    /**
     * Absolute path to the Trakt operator-creds config file.
     *
     * This controller lives at src/Server/Http/Controllers/, four directories
     * below the project root, so the file is dirname(__DIR__, 4) —
     * NOT dirname(__DIR__, 7), which resolved to "/home/config/..." (well above
     * the project) and meant loadConfig() ALWAYS returned [], so the operator's
     * client_id was never read and every Connect attempt reported "missing
     * client_id". Overridable via the constructor for tests.
     */
    private function configPath(): string
    {
        return $this->configFile ?? self::defaultConfigFile();
    }

    /**
     * Absolute path to the shipped Trakt operator-creds config file.
     *
     * Public so the composition root ({@see \Phlix\Server\Core\Application})
     * resolves the SAME file/env the controller will read at request time —
     * including the `token_encryption_key` it must pass into this controller's
     * constructor (M-4b) — instead of re-deriving the path and drifting.
     */
    public static function defaultConfigFile(): string
    {
        return dirname(__DIR__, 4) . '/config/scrobblers/trakt.php';
    }

    /**
     * Render the "Trakt not configured" HTML page shown when the operator has
     * not supplied client_id/client_secret. Returned from authorize() (a
     * full-page redirect target) instead of a raw JSON 400.
     */
    private function notConfiguredPage(): Response
    {
        $html = <<<'HTML'
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Trakt.tv not configured — Phlix</title>
<style>
  body { font-family: system-ui, sans-serif; max-width: 40rem; margin: 4rem auto;
         padding: 0 1.5rem; line-height: 1.6; color: #1a1a1a; }
  h1 { font-size: 1.5rem; }
  code { background: #f3f3f3; padding: 0.1rem 0.35rem; border-radius: 4px; }
  ol { padding-left: 1.25rem; }
  a { color: #b81d24; }
  .back { margin-top: 2rem; display: inline-block; }
</style>
</head>
<body>
<h1>Trakt.tv is not configured</h1>
<p>
  Connecting to Trakt needs an application that <strong>you</strong> register —
  Phlix can't ship one because every Trakt app is tied to its owner and
  redirect URI.
</p>
<ol>
  <li>Create an application at
    <a href="https://app.trakt.tv/settings/apps/api/new" target="_blank" rel="noopener noreferrer"
    >app.trakt.tv/settings/apps/api/new</a>.</li>
  <li>Set its <em>Redirect URI</em> to your server's <code>/api/v1/oauth/trakt/callback</code> URL.</li>
  <li>
    Supply the resulting credentials either by setting the
    <code>TRAKT_CLIENT_ID</code> and <code>TRAKT_CLIENT_SECRET</code>
    environment variables (and <code>TRAKT_REDIRECT_URI</code>) and restarting
    the server, or via the admin <strong>Settings</strong> page.
  </li>
</ol>
<a class="back" href="/app/admin/services">&larr; Back to Services</a>
</body>
</html>
HTML;

        return (new Response())->status(503)->html($html);
    }

    /**
     * `GET /api/v1/admin/services/trakt/status` — JSON status for the SPA.
     *
     * Checks whether OAuth tokens are present via TraktSettings repository.
     *
     * @param Request               $request
     * @param array<string, string> $params
     *
     * @return Response
     *
     * @since 1.4c
     */
    public function status(Request $request, array $params): Response
    {
        $config = $this->loadConfig();

        $clientId = is_string($config['client_id'] ?? null) ? $config['client_id'] : '';
        $clientSecret = is_string($config['client_secret'] ?? null) ? $config['client_secret'] : '';

        $configured = $clientId !== '' && $clientSecret !== '';

        // Read tokens and username from TraktSettings repository
        $connected = false;
        $username = null;

        if ($this->plugins !== null && $configured) {
            // Load current settings to check token presence
            try {
                $currentSettings = $this->loadTraktSettings();
                $connected = $currentSettings->hasTokens();
                $username = $connected ? $currentSettings->username : null;
            } catch (\Exception $e) {
                $this->logger?->warning(
                    'Failed to load Trakt settings',
                    [
                    'error' => $e->getMessage(),
                    ]
                );
                $connected = false;
            }
        }

        return (new Response())->json(
            [
            // True only when the operator has supplied app credentials — the SPA
            // uses this to show a "register an app" hint instead of a Connect
            // button that would dead-end on the not-configured page.
            'configured' => $configured,
            'connected'  => $connected,
            'username'   => $username,
            ]
        );
    }

    /**
     * `POST /api/v1/admin/services/trakt/disconnect` — clear stored tokens.
     *
     * @param Request               $request
     * @param array<string, string> $params
     *
     * @return Response
     *
     * @since 1.4c
     */
    public function disconnect(Request $request, array $params): Response
    {
        if ($this->plugins !== null) {
            try {
                // Load current settings to preserve sync/scrobble preferences
                $currentSettings = $this->loadTraktSettingsArray();

                // Clear only the OAuth tokens, preserve user preferences
                $clearedSettings = [
                    'access_token' => null,
                    'refresh_token' => null,
                    'expires_at' => null,
                    'username' => '',
                    'sync_enabled' => $currentSettings['sync_enabled'] ?? true,
                    'sync_interval_minutes' => $currentSettings['sync_interval_minutes'] ?? 30,
                    'scrobble_enabled' => $currentSettings['scrobble_enabled'] ?? true,
                ];

                // Same merge rule as the connect path: this block's own comment
                // says "preserve user preferences", but `enabled` is a user
                // preference and was not in the array, so a disconnect wiped it too.
                $this->plugins->updateSettings(
                    self::TRAKT_PLUGIN_NAME,
                    array_merge($currentSettings, $clearedSettings)
                );
            } catch (\Exception $e) {
                $this->logger?->warning(
                    'Failed to clear Trakt tokens on disconnect',
                    [
                    'error' => $e->getMessage(),
                    ]
                );
            }
        }

        return (new Response())->json(
            [
            'message' => 'Disconnected.',
            ]
        );
    }
}
