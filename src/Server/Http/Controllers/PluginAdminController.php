<?php

/**
 * Phlix media server component: Controllers.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Server\Http\Controllers;

use Phlix\Common\Logger\AuditLogger;
use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Common\Net\SsrfGuard;
use Phlix\Plugins\Catalog\PluginCatalogService;
use Phlix\Plugins\Catalog\PluginInstallJobRepository;
use Phlix\Plugins\Exception\PluginEnableException;
use Phlix\Plugins\Exception\PluginNotFoundException;
use Phlix\Plugins\InstalledPlugin;
use Phlix\Plugins\Installer\SourceUrlResolver;
use Phlix\Plugins\OAuth2\CallbackUrl;
use Phlix\Plugins\PluginFieldHelp;
use Phlix\Plugins\PluginLoader;
use Phlix\Plugins\SettingsMasker;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\Response;

/**
 * JSON API for the admin-only plugin lifecycle (Step A.5).
 *
 * Endpoints (all wired via
 * {@see \Phlix\Server\Http\Routes\AdminRoutes} under the
 * `/api/v1/admin` group, with
 * {@see \Phlix\Server\Http\Middleware\AdminMiddleware} in front):
 *
 *  - `GET    /api/v1/admin/plugins`                    → list installed
 *  - `POST   /api/v1/admin/plugins/install`            → queue install (202 + job id)
 *  - `GET    /api/v1/admin/plugins/jobs/{id}`          → poll a queued job
 *  - `GET    /api/v1/admin/plugins/{name}`             → detail + settings schema
 *  - `PUT    /api/v1/admin/plugins/{name}/settings`    → save settings
 *  - `POST   /api/v1/admin/plugins/{name}/enable`      → enable
 *  - `POST   /api/v1/admin/plugins/{name}/disable`     → disable
 *  - `POST   /api/v1/admin/plugins/{name}/test`        → test credentials
 *  - `DELETE /api/v1/admin/plugins/{name}`             → uninstall
 *
 * Failure modes are translated to HTTP shape:
 *
 *  | Exception                       | HTTP | Code in body                |
 *  | ------------------------------- | ---- | --------------------------- |
 *  | Missing input (`url`)           | 400  | `plugin.url.required`       |
 *  | Non-HTTPS scheme on install URL | 400  | `plugin.url.invalid_scheme` |
 *  | SSRF-blocked install URL        | 400  | `plugin.url.blocked`        |
 *  | Missing job id on status poll   | 400  | `invalid_request`       |
 *  | Unknown job id                  | 404  | `not_found`      |
 *  | {@see PluginNotFoundException}  | 404  | `plugin.not_found`          |
 *  | {@see PluginEnableException}    | 422  | `plugin.enable.failed`      |
 *
 * Install failures are NOT in this table by design (S-server-plugins-06):
 * a {@see \Phlix\Plugins\Exception\PluginInstallException} from the actual
 * install legs can no longer occur inside a request — the request only
 * queues, and the failure lands on the job row (`state=failed`, `error`)
 * where the status endpoint surfaces it.
 *
 * Every successful state-changing call emits one
 * {@see AuditLogger::logPluginAction()} audit entry so the operator can
 * see who installed / enabled / disabled / uninstalled what. The actor
 * user id comes from `$request->userId`, which
 * {@see \Phlix\Server\Http\Middleware\AdminMiddleware} guarantees is set
 * and admin.
 *
 * CSRF: the API is Bearer-token authenticated, so it is not subject to
 * cross-site cookie attacks. The middleware refuses anonymous traffic
 * with 401 before this controller ever sees the request.
 *
 * @package Phlix\Server\Http\Controllers
 * @since   0.10.0 (Step A.5)
 */
final class PluginAdminController
{
    /**
     * Minimum length at which a submitted setting value is scrubbed out of a
     * credential-test message even when the manifest does NOT flag it
     * `secret: true`.
     *
     * Matches the 8-character password floor already enforced elsewhere in this
     * codebase. No real API key or bearer token is shorter, while common short
     * non-credential values (`en`, `true`, `json`, a port) stay readable in
     * diagnostics. See {@see self::redactSubmittedSecrets()}.
     */
    private const REDACT_MIN_LENGTH = 8;

    /**
     * @param PluginLoader              $loader  The lifecycle facade from Step A.4.
     * @param AuditLogger               $audit   Records every admin-initiated lifecycle action.
     * @param PluginCatalogService      $catalog Resolves a catalog entry's pinned
     *        trust metadata (`artifactSha256` + `ref`) so an official, pinned
     *        plugin install clears the SV-S2b default-deny gate (SV-B2).
     * @param PluginInstallJobRepository $jobs   Queue store: install requests
     *        are ENQUEUED here and executed by the plugin-auto-update worker
     *        seat, never inline on an HTTP worker (S-server-plugins-06).
     */
    public function __construct(
        private readonly PluginLoader $loader,
        private readonly AuditLogger $audit,
        private readonly PluginCatalogService $catalog,
        private readonly PluginInstallJobRepository $jobs,
    ) {
    }

    /**
     * List every installed plugin.
     *
     * `GET /api/v1/admin/plugins` →
     * `200 { "plugins": [InstalledPluginJson, ...] }`
     *
     * @param Request              $request The HTTP request.
     * @param array<string,string> $params  Path parameters (unused).
     *
     * @return Response JSON-encoded list of installed plugins.
     *
     * @since 0.10.0 (Step A.5)
     */
    public function index(Request $request, array $params): Response
    {
        $plugins = $this->loader->listInstalled();
        $payload = array_map([$this, 'serializeInstalled'], $plugins);
        return (new Response())->json(['plugins' => $payload]);
    }

    /**
     * Detail for a single installed plugin, including its manifest
     * settings SCHEMA (so the admin UI can render a configure form) and
     * its current persisted VALUES with secrets masked.
     *
     * `GET /api/v1/admin/plugins/{name}` →
     * `200 { "plugin": { name, version, type, enabled, installed_at,
     *        settings_schema: {key:{type,required,secret,label,description,default?}},
     *        settings: {key: value-or-***} } }`.
     *
     * @param Request              $request The HTTP request.
     * @param array<string,string> $params  Path parameters; `name` is the manifest name.
     *
     * @return Response 200 + detail, 404 if not found.
     *
     * @since 0.12.0 (S6 — plugin configure endpoint)
     */
    public function show(Request $request, array $params): Response
    {
        $name = self::pluginName($params);
        if ($name === null) {
            return $this->jsonError(400, 'plugin.name.required', 'A "name" path parameter is required.');
        }

        try {
            $plugin = $this->loader->getInstalled($name);
        } catch (PluginNotFoundException $e) {
            return $this->jsonError(404, 'plugin.not_found', $e->getMessage());
        }

        return (new Response())->json(['plugin' => $this->serializeDetail($plugin, $request)]);
    }

    /**
     * Persist a plugin's settings from the configure form.
     *
     * `PUT /api/v1/admin/plugins/{name}/settings` body
     * `{ "settings": { "<key>": <value>, ... } }`.
     *
     * Validation mirrors {@see AdminSettingsController}:
     *  - every submitted key must EXIST in the manifest settings schema
     *    (unknown keys → 400 with the offending key);
     *  - each value's TYPE must match the manifest descriptor (string /
     *    boolean / integer / number) → 400 on mismatch.
     *
     * Secret handling: when a secret field's submitted value is the mask
     * sentinel {@see SettingsMasker::MASK} (the UI echoed the masked value
     * back unchanged) the stored secret is KEPT — only a genuinely new
     * value overwrites it. Otherwise saving the form would wipe API keys.
     *
     * The accepted keys are merged OVER the existing settings (keys the
     * UI did not send are preserved) and persisted via
     * {@see PluginLoader::updateSettings()}. Returns the refreshed detail
     * (same shape as {@see self::show()}, secrets masked).
     *
     * @param Request              $request The HTTP request (`body.settings`).
     * @param array<string,string> $params  Path parameters; `name` is the manifest name.
     *
     * @return Response 200 + refreshed detail, 400 on validation error, 404 if not found.
     *
     * @since 0.12.0 (S6 — plugin configure endpoint)
     */
    public function updateSettings(Request $request, array $params): Response
    {
        $name = self::pluginName($params);
        if ($name === null) {
            return $this->jsonError(400, 'plugin.name.required', 'A "name" path parameter is required.');
        }

        try {
            $plugin = $this->loader->getInstalled($name);
        } catch (PluginNotFoundException $e) {
            return $this->jsonError(404, 'plugin.not_found', $e->getMessage());
        }

        $submitted = $request->input('settings');
        if (!is_array($submitted)) {
            return $this->jsonError(
                400,
                'plugin.settings.invalid',
                'Body must contain a "settings" object.',
                ['settings'],
            );
        }

        // Normalize the manifest descriptors (guarantees a string 'type',
        // defaulting to 'mixed' for malformed/typeless descriptors so a bad
        // manifest can't trigger a 500 here).
        $schema = SettingsMasker::schema($plugin);
        $errors = [];
        /** @var array<string, mixed> $accepted */
        $accepted = [];

        /** @var mixed $value */
        foreach ($submitted as $key => $value) {
            if (!is_string($key) || !array_key_exists($key, $schema)) {
                $errors[is_string($key) ? $key : (string) $key] = 'Unknown setting key.';
                continue;
            }

            $descriptor = $schema[$key];
            $type     = $descriptor['type'];
            $isSecret = $descriptor['secret'] === true;

            // Secret echoed back unchanged → keep the stored value, skip.
            if ($isSecret && $value === SettingsMasker::MASK) {
                continue;
            }

            if (!self::valueMatchesType($value, $type)) {
                $errors[$key] = sprintf('Expected type %s.', $type);
                continue;
            }

            $accepted[$key] = self::coerceValue($value, $type);
        }

        if ($errors !== []) {
            return (new Response())->status(400)->json([
                'error'  => 'Validation failed.',
                'code'   => 'plugin.settings.validation_failed',
                'errors' => $errors,
            ]);
        }

        // Merge accepted values over the existing settings so keys the UI
        // did not send (including untouched secrets) are preserved.
        // Stamp the ever-secret region on the document before persisting
        // (finding phlix-server-plugins-037): keys that have ever been secret
        // with a storable value are remembered so the read-path masker keeps
        // masking them even if the manifest later renames them or drops the
        // flag. No-ops (byte-identical document) while no secret holds a value.
        $merged = SettingsMasker::record(array_merge($plugin->settings, $accepted), $plugin->manifest);
        $this->loader->updateSettings($name, $merged);

        $this->audit->logPluginAction(
            $this->actor($request),
            'configure',
            $name,
            ['source' => 'ui', 'keys' => array_keys($accepted)],
        );

        $refreshed = $this->loader->getInstalled($name);
        return (new Response())->json(['plugin' => $this->serializeDetail($refreshed, $request)]);
    }

    /**
     * Queue a plugin install from a URL.
     *
     * `POST /api/v1/admin/plugins/install` body `{"url": "..."}` →
     * `202 { "job": { "id": ..., "kind": "install", "state": "queued" } }`.
     *
     * S-server-plugins-06 (finding phlix-server-plugins-017): an install is
     * minutes of blocking work — download, extraction, up to two 120 s
     * Composer legs — and it used to run INLINE on a resident HTTP worker,
     * freezing ~1/14 of fleet capacity for its duration. The request now does
     * only the CHEAP validation it must answer with (scheme + SSRF + catalog
     * pin), stores the intent as a `plugin_install_jobs` row, and returns 202
     * with the id. The count=1 plugin-auto-update worker fork drains the
     * queue; {@see self::jobStatus()} reports progress and the terminal
     * result. {@see \Phlix\Plugins\Installer\InstallExecutionSeat} makes the
     * inline path mechanically impossible.
     *
     * The URL scheme is restricted to `https://` and `file://` for
     * defence-in-depth — the underlying `HttpInstaller` also enforces
     * this in A.4. We refuse `http://` even when the underlying
     * installer would tolerate it via `PHLIX_PLUGINS_ALLOW_HTTP=1`,
     * because the admin UI surface MUST stay secure by default.
     *
     * @param Request              $request The HTTP request (`body.url`).
     * @param array<string,string> $params  Path parameters (unused).
     *
     * @return Response 202 + job id on acceptance, 4xx on validation failure.
     *
     * @since 0.10.0 (Step A.5); queue semantics 1.10 (S-server-plugins-06)
     */
    public function install(Request $request, array $params): Response
    {
        $url = $request->input('url');
        if (!is_string($url) || trim($url) === '') {
            return $this->jsonError(400, 'plugin.url.required', 'A "url" field is required.', ['url']);
        }
        $url = trim($url);

        // Repository URLs (e.g. https://github.com/owner/repo) are rewritten
        // to a tarball before the scheme is validated, so a scheme-less
        // `github.com/owner/repo` paste is accepted rather than 400-rejected.
        $normalized = SourceUrlResolver::normalize($url);
        if (!self::isAllowedInstallUrl($normalized)) {
            return $this->jsonError(
                400,
                'plugin.url.invalid_scheme',
                'Install URL must be an https:// archive or repository URL (or file:// for local sources).',
                ['url'],
            );
        }

        // SSRF guard on the resolved http(s) install URL: reject loopback/
        // link-local/private/metadata targets at admin-config time. `file://`
        // sources are exempt (isAllowedInstallUrl permits them and they are
        // operator-local). Blocking DNS here is fine — this is an operator
        // admin action, off the media-serving hot path.
        $scheme = strtolower((string) (parse_url($normalized, PHP_URL_SCHEME) ?? ''));
        if ($scheme === 'http' || $scheme === 'https') {
            try {
                SsrfGuard::assertPublicUrl($normalized);
            } catch (\InvalidArgumentException $e) {
                return $this->jsonError(400, 'plugin.url.blocked', $e->getMessage(), ['url']);
            }
        }

        $actor = $this->actor($request);

        // SV-B2: resolve the catalog pin for this source (matched by `repo` URL
        // or manifest `name`) and store it on the job. A pinned official entry
        // passes `[artifactSha256, ref]` so it clears the SV-S2b default-deny;
        // an operator-added URL not in any catalog yields `[null, null]`,
        // preserving the existing default-deny behaviour (install refused
        // unless PHLIX_PLUGINS_ALLOW_UNVERIFIED=1). The unresolved
        // operator-pasted URL is the lookup key so it matches the catalog
        // entry's verbatim `repo`. This read is cheap; the BLOCKING legs it
        // feeds run later on the worker seat (S-plugins-06).
        [$sha, $ref] = $this->catalog->pinFor($url);

        $jobId = $this->jobs->enqueue(
            PluginInstallJobRepository::KIND_INSTALL,
            ['url' => $url, 'sha' => $sha, 'ref' => $ref],
            $actor === 'system' ? null : $actor,
        );

        // The plugin name is not known until the worker parses the manifest,
        // so the enqueue-time audit row carries the URL as the subject with
        // the job id as the join key; the worker logs completion per-job.
        $this->audit->logPluginAction($actor, 'install', '*', [
            'source' => 'ui',
            'url'    => $url,
            'job_id' => $jobId,
        ]);

        return (new Response())->status(202)->json([
            'job' => [
                'id'    => $jobId,
                'kind'  => PluginInstallJobRepository::KIND_INSTALL,
                'state' => 'queued',
            ],
        ]);
    }

    /**
     * Poll the status of a queued plugin job.
     *
     * `GET /api/v1/admin/plugins/jobs/{id}` →
     * `200 { "job": { "id", "kind", "state", "result", "error", ... } }` or
     * `404 not_found (registered generic)`.
     *
     * `state` walks `queued → running → done|failed`. On `done` the `result`
     * object carries what the job did — for an install, the plugin's
     * `name`/`version`; for an update-all, the per-plugin updated/failed
     * lists — the information the pre-queue endpoints returned inline.
     *
     * @param Request              $request The HTTP request.
     * @param array<string,string> $params  Path parameters (`id`).
     *
     * @return Response 200 + job on known id, 404 otherwise.
     *
     * @since 1.10 (S-server-plugins-06)
     */
    public function jobStatus(Request $request, array $params): Response
    {
        $jobId = trim($params['id'] ?? '');
        if ($jobId === '') {
            return $this->jsonError(400, 'invalid_request', 'A job id is required.', ['id']);
        }

        $job = $this->jobs->findById($jobId);
        if ($job === null) {
            return $this->jsonError(404, 'not_found', 'No plugin job with that id.');
        }

        return (new Response())->json(['job' => [
            'id'            => $job['id'],
            'kind'          => $job['kind'],
            'state'         => $job['state'],
            'result'        => $job['result'],
            'error'         => $job['error'],
            'requested_by'  => $job['requested_by'],
            'queued_at'     => $job['queued_at'],
            'started_at'    => $job['started_at'],
            'completed_at'  => $job['completed_at'],
        ]]);
    }

    /**
     * Enable a previously-installed plugin.
     *
     * `POST /api/v1/admin/plugins/{name}/enable` →
     * `200 { "plugin": {"name": ..., "enabled": true} }`.
     *
     * @param Request              $request The HTTP request.
     * @param array<string,string> $params  Path parameters; `name` is the manifest name.
     *
     * @return Response 200 on success, 404 if unknown, 422 if enable failed.
     *
     * @since 0.10.0 (Step A.5)
     */
    public function enable(Request $request, array $params): Response
    {
        $name = self::pluginName($params);
        if ($name === null) {
            return $this->jsonError(400, 'plugin.name.required', 'A "name" path parameter is required.');
        }

        try {
            $this->loader->enable($name);
        } catch (PluginNotFoundException $e) {
            return $this->jsonError(404, 'plugin.not_found', $e->getMessage());
        } catch (PluginEnableException $e) {
            return $this->jsonError(422, 'plugin.enable.failed', $e->getMessage());
        }

        $this->audit->logPluginAction(
            $this->actor($request),
            'enable',
            $name,
            ['source' => 'ui'],
        );

        return (new Response())->json([
            'plugin' => ['name' => $name, 'enabled' => true],
        ]);
    }

    /**
     * Disable a currently-enabled plugin.
     *
     * `POST /api/v1/admin/plugins/{name}/disable` →
     * `200 { "plugin": {"name": ..., "enabled": false} }`.
     *
     * @param Request              $request The HTTP request.
     * @param array<string,string> $params  Path parameters; `name` is the manifest name.
     *
     * @return Response 200 on success, 404 if unknown.
     *
     * @since 0.10.0 (Step A.5)
     */
    public function disable(Request $request, array $params): Response
    {
        $name = self::pluginName($params);
        if ($name === null) {
            return $this->jsonError(400, 'plugin.name.required', 'A "name" path parameter is required.');
        }

        try {
            $this->loader->disable($name);
        } catch (PluginNotFoundException $e) {
            return $this->jsonError(404, 'plugin.not_found', $e->getMessage());
        }

        $this->audit->logPluginAction(
            $this->actor($request),
            'disable',
            $name,
            ['source' => 'ui'],
        );

        return (new Response())->json([
            'plugin' => ['name' => $name, 'enabled' => false],
        ]);
    }

    /**
     * Uninstall a plugin entirely (removes files + DB row).
     *
     * `DELETE /api/v1/admin/plugins/{name}` →
     * `204 No Content` on success.
     *
     * @param Request              $request The HTTP request.
     * @param array<string,string> $params  Path parameters; `name` is the manifest name.
     *
     * @return Response 200 `{uninstalled:true,name}` on success, 404 if unknown.
     *
     * @since 0.10.0 (Step A.5)
     */
    public function uninstall(Request $request, array $params): Response
    {
        $name = self::pluginName($params);
        if ($name === null) {
            return $this->jsonError(400, 'plugin.name.required', 'A "name" path parameter is required.');
        }

        try {
            $this->loader->uninstall($name);
        } catch (PluginNotFoundException $e) {
            return $this->jsonError(404, 'plugin.not_found', $e->getMessage());
        }

        $this->audit->logPluginAction(
            $this->actor($request),
            'uninstall',
            $name,
            ['source' => 'ui'],
        );

        return (new Response())->status(200)->json(['uninstalled' => true, 'name' => $name]);
    }

    /**
     * Test a plugin's credentials by calling its `testCredentials()` method.
     *
     * `POST /api/v1/admin/plugins/{name}/test` body `{"settings": {...}}` →
     * `200 {"success": bool, "message": string}`.
     *
     * If the plugin entry class does not implement a `testCredentials()`
     * method, returns 501 with `plugin.test_not_supported`.
     *
     * @param Request              $request The HTTP request (`body.settings`).
     * @param array<string,string> $params  Path parameters; `name` is the manifest name.
     *
     * @return Response 200 on success, 400 if name missing, 404 if not found,
     *                  501 if plugin does not support credential testing.
     *
     * @since 0.18.0
     */
    public function testCredentials(Request $request, array $params): Response
    {
        $name = self::pluginName($params);
        if ($name === null) {
            return $this->jsonError(400, 'plugin.name.required', 'A "name" path parameter is required.');
        }

        try {
            $plugin = $this->loader->getInstalled($name);
        } catch (PluginNotFoundException $e) {
            return $this->jsonError(404, 'plugin.not_found', $e->getMessage());
        }

        $submitted = $request->input('settings');
        if (!is_array($submitted)) {
            return $this->jsonError(
                400,
                'plugin.settings.invalid',
                'Body must contain a "settings" object.',
                ['settings'],
            );
        }

        // Instantiate the plugin entry to call testCredentials().
        // We need to load the plugin's autoloader and create the entry instance.
        $entryInstance = $this->loader->getEntryInstance($name);
        if ($entryInstance === null) {
            return $this->jsonError(404, 'plugin.not_found', 'Plugin entry class could not be instantiated.');
        }

        if (!method_exists($entryInstance, 'testCredentials')) {
            return $this->jsonError(
                501,
                'plugin.test_not_supported',
                'This plugin does not support credential testing.',
            );
        }

        // Every message below is passed through self::redactSubmittedSecrets()
        // before it leaves this method. See that helper for why.
        try {
            /** @var mixed $result */
            $result = $entryInstance->testCredentials($submitted);
            if (is_array($result)) {
                // Allow plugin to return structured result with 'success' and 'message' keys
                $success = isset($result['success']) && is_bool($result['success']) ? $result['success'] : true;
                $message = isset($result['message']) && is_string($result['message']) ? $result['message'] : 'OK';
                return (new Response())->json([
                    'success' => $success,
                    'message' => self::redactSubmittedSecrets($message, $submitted, $plugin),
                ]);
            }
            // Boolean return: true = success, false = failure
            if (is_bool($result)) {
                return (new Response())->json([
                    'success' => $result,
                    'message' => $result ? 'Credentials are valid.' : 'Credentials are invalid.',
                ]);
            }
            // String return is treated as an error message
            if (is_string($result)) {
                return (new Response())->json([
                    'success' => false,
                    'message' => self::redactSubmittedSecrets($result, $submitted, $plugin),
                ]);
            }
            // Default: assume success with no message
            return (new Response())->json([
                'success' => true,
                'message' => 'Credentials validated successfully.',
            ]);
        } catch (\Throwable $e) {
            // INFO-SERVER-51 (E2 cluster): the raw-Throwable arm of the ONE
            // credential-test endpoint in the estate used to relay the plugin
            // code's exception text (redacted only for submitted secrets).
            // Third-party throw messages carry upstream URLs, tokens of other
            // shapes, and stack-flavoured prose no admin client needs. The wire
            // keeps the byte-identical 200 envelope with the fixed copy; the
            // class + message — still scrubbed of the just-submitted values —
            // go to the HTTP log only. The typed/string-return relay paths
            // above stay as designed (plugin-authored result copy, not
            // exception text).
            LoggerFactory::get(LogChannels::HTTP)->error(
                'Plugin credential test failed: ' . $name,
                [
                    'exception' => get_class($e),
                    'message' => self::redactSubmittedSecrets($e->getMessage(), $submitted, $plugin),
                ]
            );

            return (new Response())->json([
                'success' => false,
                'message' => 'Credential test failed.',
            ]);
        }
    }

    /**
     * Strip any submitted credential value out of a message before it is
     * returned to the client.
     *
     * {@see self::testCredentials()} hands operator-supplied secrets to
     * third-party plugin code and then relays that code's returned-string
     * message straight back in the JSON body (the caught-exception path,
     * since INFO-SERVER-51, answers a fixed copy and passes the exception
     * message through here on its way to the server-side log). That is a
     * plaintext-credential leak waiting to happen: HTTP client exceptions
     * routinely embed the full request URI, and several
     * provider APIs carry the API key as a *query parameter* (OMDb's
     * `?apikey=…` is the in-tree example), so one `RequestException` would put
     * the key in the response verbatim. The controller knows which values it
     * just passed in, so it is the right place to scrub them.
     *
     * A value is redacted when EITHER:
     *
     *  - the manifest flags that setting `secret: true` (any length), or
     *  - it is a string of at least {@see self::REDACT_MIN_LENGTH} characters.
     *
     * The second rule is deliberate defence-in-depth: `secret` is
     * plugin-authored advisory metadata, so a manifest that forgets to flag a
     * `password`/`token` field must not become a leak. The length floor keeps
     * short non-credential values (`en`, `true`, `json`, a port number) from
     * mangling otherwise-useful diagnostics; it matches the 8-character minimum
     * this codebase already enforces on passwords, and no real API key or token
     * is shorter.
     *
     * URL-encoded forms are redacted too, since the value most often surfaces
     * inside a URI rather than as a bare substring.
     *
     * @param string               $message   The candidate message to sanitise.
     * @param array<mixed, mixed>  $submitted The settings map posted to this endpoint.
     * @param InstalledPlugin      $plugin    Installed plugin, for its manifest's `secret` flags.
     *
     * @return string The message with every submitted credential replaced by
     *                {@see SettingsMasker::MASK}.
     *
     * @since 1.3.0
     */
    private static function redactSubmittedSecrets(
        string $message,
        array $submitted,
        InstalledPlugin $plugin
    ): string {
        if ($message === '') {
            return $message;
        }

        $declared = SettingsMasker::declaredSettings($plugin->manifest);
        $markers = SettingsMasker::everSecretMarkers($plugin->settings);

        foreach ($submitted as $key => $value) {
            if (!is_scalar($value)) {
                continue;
            }
            $raw = (string) $value;
            if ($raw === '') {
                continue;
            }

            $isSecret = false;
            if (is_string($key)) {
                // The same monotonic verdict the read path uses
                // (finding phlix-server-plugins-037): a key flagged secret in
                // any leg — current manifest, stored region, or name — scrubs
                // with NO length floor; only a key no leg claims still needs
                // the ≥REDACT_MIN_LENGTH guess.
                $isSecret = SettingsMasker::isSecretSetting($key, $declared[$key] ?? null, $markers);
            }

            if (!$isSecret && mb_strlen($raw) < self::REDACT_MIN_LENGTH) {
                continue;
            }

            // Redact the literal value plus both URL-encoded spellings, since a
            // leaked credential usually arrives embedded in a URI.
            $needles = array_unique([$raw, rawurlencode($raw), urlencode($raw)]);
            $message = str_replace($needles, SettingsMasker::MASK, $message);
        }

        return $message;
    }

    /**
     * Serialise an {@see InstalledPlugin} to its JSON-API shape.
     *
     * @return array<string, mixed>
     */
    private function serializeInstalled(InstalledPlugin $plugin): array
    {
        return [
            'id'           => $plugin->id,
            'name'         => $plugin->manifest->name,
            'version'      => $plugin->manifest->version,
            'type'         => $plugin->manifest->type,
            'entry'        => $plugin->manifest->entry,
            'enabled'      => $plugin->enabled,
            'installed_at' => $plugin->installedAt->format(\DateTimeInterface::ATOM),
            'signed'       => $plugin->manifest->signature !== null,
            'settings'     => SettingsMasker::mask($plugin),
        ];
    }

    /**
     * Serialise an {@see InstalledPlugin} to the configure-form detail
     * shape: identity + manifest settings schema + masked current values.
     *
     * @return array<string, mixed>
     *
     * @since 0.12.0 (S6 — plugin configure endpoint)
     */
    private function serializeDetail(InstalledPlugin $plugin, Request $request): array
    {
        return [
            'name'            => $plugin->manifest->name,
            'version'         => $plugin->manifest->version,
            'type'            => $plugin->manifest->type,
            'enabled'         => $plugin->enabled,
            'installed_at'    => $plugin->installedAt->format(\DateTimeInterface::ATOM),
            // Manifest schema, enriched by the server-side field-help overlay so
            // installed plugins show improved labels/descriptions/"where to get
            // it" links even before they are updated to carry that text.
            'settings_schema' => PluginFieldHelp::decorate(
                $plugin->manifest->name,
                SettingsMasker::schema($plugin),
            ),
            'settings'        => SettingsMasker::mask($plugin),
            // Per-secret set/length so the UI can distinguish a set secret from
            // an unset one (both mask identically in `settings`). Never carries
            // the secret value itself.
            'secret_status'   => SettingsMasker::secretStatus($plugin),
            // OAuth redirect URL for plugins that support it (scrobblers).
            // SRV-M15: null when no operator-allowlisted host exists — the
            // panel hides the copy affordance rather than show a forged URL.
            'redirect_url'    => $this->buildOAuthRedirectUrl($plugin, $request),
        ];
    }

    /**
     * Build an absolute OAuth callback URL for plugins that support OAuth.
     *
     * Scrobbler-type plugins use OAuth, so the redirect URL follows the
     * pattern `/api/v1/oauth/{plugin_name}/callback`.
     *
     * SRV-M15 (review server__fedev): the URL is displayed to the admin as
     * the value to register at the provider, and it used to be built from
     * the RAW request Host with an unvalidated X-Forwarded-Proto — a spoofed
     * header made the panel instruct the admin to register an attacker
     * domain. It now goes through the estate {@see CallbackUrl} guard: the
     * host is honored only when it matches the operator-allowlisted
     * PHLIX_DOMAIN, otherwise NO URL is offered (null) instead of a forged
     * one.
     *
     * @return string|null The absolute URL, or null when the plugin type does
     *                     not support OAuth or no trusted host exists.
     */
    private function buildOAuthRedirectUrl(InstalledPlugin $plugin, Request $request): ?string
    {
        // Only scrobblers currently support OAuth in this codebase.
        // The manifest type is kebab-case (e.g. "scrobbler").
        if ($plugin->manifest->manifestType() !== \Phlix\Shared\Plugin\ManifestType::Scrobbler) {
            return null;
        }

        $pluginName = strtolower($plugin->manifest->name);

        // Strip the phlix-plugin- prefix if present to get the OAuth route name
        $oauthName = preg_replace('/^phlix-plugin-/', '', $pluginName);

        return CallbackUrl::resolve(
            '',
            $request->getHeader('Host'),
            $request->getHeader('X-Forwarded-Proto'),
            '/api/v1/oauth/' . $oauthName . '/callback',
            CallbackUrl::configuredHost(),
        );
    }

    /**
     * Whether a raw submitted value is acceptable for a manifest setting
     * type. Mirrors {@see \Phlix\Server\Http\Controllers\Admin\AdminSettingsController}
     * but keyed on the manifest's JSON-Schema-style type vocabulary
     * (`string`/`boolean`/`integer`/`number`); unknown types accept any
     * scalar/array so the UI is never blocked by an exotic descriptor.
     *
     * Numeric strings are accepted for integer/number and the canonical
     * bool-ish set for boolean (JSON/form bodies often arrive as strings).
     *
     * @param mixed  $value Raw submitted value.
     * @param string $type  Manifest setting type.
     */
    private static function valueMatchesType(mixed $value, string $type): bool
    {
        return match ($type) {
            'boolean', 'bool' => is_bool($value)
                || (is_int($value) && ($value === 0 || $value === 1))
                || (is_string($value) && in_array(strtolower($value), ['0', '1', 'true', 'false'], true)),
            'integer', 'int' => is_int($value)
                || (is_string($value) && preg_match('/^-?\d+$/', $value) === 1),
            'number', 'float' => is_int($value) || is_float($value)
                || (is_string($value) && is_numeric($value)),
            'string' => is_string($value),
            'array', 'object', 'json' => is_array($value),
            default  => is_scalar($value) || is_array($value),
        };
    }

    /**
     * Coerce a validated raw value into its canonical PHP type for
     * storage. Mirrors {@see \Phlix\Server\Http\Controllers\Admin\AdminSettingsController::coerce()}.
     *
     * @param mixed  $value Raw submitted value (already type-validated).
     * @param string $type  Manifest setting type.
     */
    private static function coerceValue(mixed $value, string $type): mixed
    {
        return match ($type) {
            'boolean', 'bool' => is_bool($value)
                ? $value
                : (is_string($value) ? in_array(strtolower($value), ['1', 'true'], true) : (bool) $value),
            'integer', 'int' => (int) (is_numeric($value) ? $value : 0),
            'number', 'float' => (float) (is_numeric($value) ? $value : 0),
            default => $value,
        };
    }

    /**
     * Extract the `{name}` path parameter, returning null if missing or empty.
     *
     * @param array<string,string> $params
     */
    private static function pluginName(array $params): ?string
    {
        $name = $params['name'] ?? '';
        $name = trim((string) $name);
        return $name === '' ? null : $name;
    }

    /**
     * Resolve the actor user id from the request, defaulting to
     * "system" if for some reason the middleware did not populate it
     * (which would itself be a bug, but we don't want the audit log to
     * silently lose attribution).
     */
    private function actor(Request $request): string
    {
        $id = $request->userId;
        return is_string($id) && $id !== '' ? $id : 'system';
    }

    /**
     * Standard JSON error body shape.
     *
     * @param int               $status  HTTP status code.
     * @param string            $code    Machine-readable error code.
     * @param string            $message Human-readable summary.
     * @param list<string>|null $fields  Optional list of offending field names.
     */
    private function jsonError(int $status, string $code, string $message, ?array $fields = null): Response
    {
        $body = ['error' => $message, 'code' => $code];
        if ($fields !== null) {
            $body['fields'] = $fields;
        }
        return (new Response())->status($status)->json($body);
    }

    /**
     * Whether the given install URL is allowed by the admin API.
     * Defence-in-depth check — the HttpInstaller enforces it too.
     */
    private static function isAllowedInstallUrl(string $url): bool
    {
        $scheme = parse_url($url, PHP_URL_SCHEME);
        if (!is_string($scheme)) {
            return false;
        }
        $scheme = strtolower($scheme);
        return $scheme === 'https' || $scheme === 'file';
    }
}
