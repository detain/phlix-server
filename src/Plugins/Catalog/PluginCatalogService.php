<?php

/**
 * Phlix media server component: Catalog.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Plugins\Catalog;

use Phlix\Admin\SettingsRepository;
use Phlix\Common\Http\TlsStreamContext;
use Phlix\Common\Net\SsrfGuard;

/**
 * Fetches and aggregates plugin **catalogs** for the admin Plugins section.
 *
 * A catalog is a `plugins.json` document (see
 * https://github.com/detain/phlix-plugins) listing installable plugins. The
 * server fetches catalogs *server-side* — not from the browser — both to
 * dodge cross-origin restrictions (GitHub raw does not send permissive CORS
 * headers) and to keep a single, auditable egress path.
 *
 * Egress posture: every fetcher REFUSES HTTP redirects, per estate
 * EGRESS_TRANSPORT_LAW (precedent 4187ff14 — see {@see defaultFetcher()}).
 *
 * Sources are layered:
 *
 *  - the **default** catalog (`plugins.catalog.default_source`, shipped as
 *    `config/plugins.php` → `detain/phlix-plugins`), always present and not
 *    removable; plus
 *  - any **extra** catalogs the operator adds, persisted as a JSON override
 *    under `plugins.catalog.sources` in `server_settings`.
 *
 * {@see CatalogSourceResolver} turns each repository URL into a raw
 * `plugins.json` URL before fetching. Fetch/parse failures raise
 * {@see CatalogFetchException}, which {@see aggregate()} catches per-source so
 * one dead catalog cannot blank the page. The same fault isolation applies
 * one level down: a single malformed entry inside a live catalog is skipped
 * and reported by {@see fetchCatalog()}, never fatal.
 *
 * The network fetch is injectable (`$fetcher`) so tests run offline.
 *
 * @package Phlix\Plugins\Catalog
 * @since 0.33.0
 */
final class PluginCatalogService
{
    /**
     * Settings key (dotted) for the immutable default catalog source. Its
     * value lives in `config/plugins.php` and may be overridden per-install.
     */
    public const KEY_DEFAULT_SOURCE = 'plugins.catalog.default_source';

    /** Settings key (dotted) for the operator-added extra catalog sources. */
    public const KEY_SOURCES = 'plugins.catalog.sources';

    /** Settings key (dotted) for the per-fetch timeout in seconds. */
    public const KEY_TIMEOUT = 'plugins.catalog.fetch_timeout';

    /** Settings key (dotted) for the auto-update toggle. */
    public const KEY_AUTO_UPDATE = 'plugins.auto_update';

    /**
     * Settings key (dotted) for the OFFICIAL catalog release channel (S27):
     * `stable` (default) or `dev`. See {@see channel()}.
     */
    public const KEY_CHANNEL = 'plugins.catalog.channel';

    /**
     * The accepted `plugins.catalog.channel` values, for input validation (S27).
     *
     * @var list<string>
     */
    public const CHANNEL_VALUES = [
        CatalogSourceResolver::CHANNEL_STABLE,
        CatalogSourceResolver::CHANNEL_DEV,
    ];

    /**
     * Hard-coded fallback used only when `config/plugins.php` is absent (e.g.
     * a partial checkout), so the section is never sourceless.
     */
    public const FALLBACK_DEFAULT_SOURCE = 'https://github.com/detain/phlix-plugins';

    /** Default fetch timeout (seconds) when the config omits one. */
    private const DEFAULT_TIMEOUT = 10;

    /**
     * Hard ceiling on ONE catalog response body (S-plugins-03 / finding
     * phlix-server-plugins-012). A `plugins.json` is a listing — legitimate
     * estate catalogs measure in the hundreds of KB, never megabytes — and
     * every transport used to slurp the whole response unbounded (cURL
     * RETURNTRANSFER, async `(string) getBody()`, stream `file_get_contents`
     * with no read limit), so a hostile or compromised catalog host could
     * stream unbounded bytes straight into the admin Plugins request path.
     * Enforced on the wire the same way the installer bounds artifacts
     * (HttpInstaller::MAX_PACKAGE_BYTES precedent): the cURL leg aborts via
     * a size-capped WRITEFUNCTION, the curl-less stream leg pumps at most
     * MAX_CATALOG_BYTES + 1 bytes and refuses on overflow, and the async
     * leg refuses a declared Content-Length past the cap before the body
     * is read and re-checks the materialized length after (the vendor
     * buffers before its callback fires, so it never surfaces the bytes).
     * All three refusals are byte-identical. Pinned by
     * PluginCatalogServiceTest.
     */
    public const MAX_CATALOG_BYTES = 2097152; // 2 MiB

    /**
     * Hard ceiling on the decoded `plugins` array size (S-plugins-03 /
     * finding phlix-server-plugins-012). The body bound alone still admits
     * thousands of minimal-form entries into per-entry CatalogEntry work,
     * response serialization, and admin-page render; legitimate catalogs
     * measure in the low hundreds. A catalog past this ceiling is refused
     * whole — not silently shortened, per the same visibility law that
     * makes per-entry skips report instead of vanish.
     */
    public const MAX_CATALOG_ENTRIES = 2000;

    /**
     * @var callable(string, int): string
     * A fetcher mapping `(url, timeoutSeconds)` to a response body, throwing
     * {@see \RuntimeException} on transport failure.
     */
    private $fetcher;

    /**
     * @param SettingsRepository                  $settings Override/default store.
     * @param (callable(string, int): string)|null $fetcher  Network fetcher;
     *        defaults to a `file_get_contents` implementation. Injectable for
     *        deterministic, offline tests.
     */
    public function __construct(
        private readonly SettingsRepository $settings,
        ?callable $fetcher = null,
    ) {
        $this->fetcher = $fetcher ?? self::defaultFetcher();
    }

    /**
     * The immutable default catalog source URL.
     *
     * @since 0.33.0
     */
    public function defaultSource(): string
    {
        $value = $this->settings->getEffective(self::KEY_DEFAULT_SOURCE);
        if (is_string($value) && trim($value) !== '') {
            return trim($value);
        }
        return self::FALLBACK_DEFAULT_SOURCE;
    }

    /**
     * Whether plugins should be auto-updated by the background worker.
     *
     * @since 0.39.0
     */
    public function autoUpdateEnabled(): bool
    {
        return $this->settings->getEffective(self::KEY_AUTO_UPDATE) === true;
    }

    /**
     * Persist the auto-update toggle.
     *
     * @since 0.39.0
     */
    public function setAutoUpdate(bool $enabled): void
    {
        $this->settings->set(self::KEY_AUTO_UPDATE, $enabled, 'bool');
    }

    /**
     * The OFFICIAL catalog release channel: `stable` (default) or `dev` (S27).
     *
     * `dev` tracks the catalog repo's moving `master` branch and is **opt-in /
     * advanced**; `stable` — and any unrecognised/empty value, fail-safe — keeps
     * the audited {@see CatalogSourceResolver::OFFICIAL_PINNED_REF} pin. The
     * `PHLIX_PLUGINS_CATALOG_REF` env override still wins over the channel
     * (env > setting > default).
     *
     * Per-entry `ref` + `artifactSha256` install-time verification runs
     * unchanged on both channels, but it checks the artifact against pins the
     * catalog document asserts about itself. ⚠ On `dev` that document comes
     * from a moving branch, so the anchor those pins are trusted against is
     * mutable: whoever can push the branch can supply both the ref and the
     * digest. The channel widens discovery *and* weakens the trust anchor —
     * see {@see CatalogSourceResolver::CHANNEL_DEV}.
     *
     * @return CatalogSourceResolver::CHANNEL_STABLE|CatalogSourceResolver::CHANNEL_DEV
     *
     * @since 0.42.0
     */
    public function channel(): string
    {
        $value = $this->settings->getEffective(self::KEY_CHANNEL);
        if (is_string($value) && strtolower(trim($value)) === CatalogSourceResolver::CHANNEL_DEV) {
            return CatalogSourceResolver::CHANNEL_DEV;
        }
        return CatalogSourceResolver::CHANNEL_STABLE;
    }

    /**
     * Persist the OFFICIAL catalog release channel. Any value other than `dev`
     * is stored as `stable` (fail-safe default).
     *
     * @param string $channel `stable` or `dev`.
     *
     * @since 0.42.0
     */
    public function setChannel(string $channel): void
    {
        $normalized = strtolower(trim($channel)) === CatalogSourceResolver::CHANNEL_DEV
            ? CatalogSourceResolver::CHANNEL_DEV
            : CatalogSourceResolver::CHANNEL_STABLE;
        $this->settings->set(self::KEY_CHANNEL, $normalized, 'string');
    }

    /**
     * Channel state + option metadata for the admin UI, including the opt-in /
     * advanced labelling of the `dev` channel (S27). Server-side source of truth
     * so the admin SPA renders one consistent, auditable description of what the
     * channel does and how `dev` differs.
     *
     * @return array{
     *     channel: string,
     *     options: list<array{value: string, label: string, description: string, advanced: bool}>
     * }
     *
     * @since 0.42.0
     */
    public function channelInfo(): array
    {
        return [
            'channel' => $this->channel(),
            'options' => [
                [
                    'value'       => CatalogSourceResolver::CHANNEL_STABLE,
                    'label'       => 'Stable (recommended)',
                    'description' => 'Tracks the audited, pinned catalog release. The default and recommended channel.',
                    'advanced'    => false,
                ],
                [
                    'value'       => CatalogSourceResolver::CHANNEL_DEV,
                    'label'       => 'Development (advanced)',
                    'description' => 'Opt-in / advanced: tracks the catalog repository\'s moving "'
                        . CatalogSourceResolver::DEV_REF
                        . '" branch to surface the newest, unreleased catalog entries. '
                        . 'Every install is still verified against the commit and artifact checksum '
                        . 'the catalog pins, but on this channel those pins are read from a moving '
                        . 'branch instead of an audited release tag — so anyone able to push that '
                        . 'branch can choose both the commit and the checksum you verify against. '
                        . 'This channel changes what is discovered AND what you are trusting.',
                    'advanced'    => true,
                ],
            ],
        ];
    }

    /**
     * Normalise a catalog URL to its raw `plugins.json`, applying the current
     * release channel to the OFFICIAL catalog's ref (S27). Non-official repos
     * are unaffected. Centralised so every normalize call in this service uses
     * one consistent channel ref (canonical dedup comparisons stay coherent).
     */
    private function normalizeSource(
        string $url,
        string $file = CatalogSourceResolver::CATALOG_FILE,
    ): string {
        return CatalogSourceResolver::normalize(
            $url,
            $file,
            CatalogSourceResolver::refForChannel($this->channel()),
        );
    }

    /**
     * Operator-added extra catalog sources (excludes the default).
     *
     * @return list<string>
     *
     * @since 0.33.0
     */
    public function extraSources(): array
    {
        $value = $this->settings->getEffective(self::KEY_SOURCES);
        if (!is_array($value)) {
            return [];
        }

        $out = [];
        foreach ($value as $entry) {
            if (is_string($entry) && trim($entry) !== '') {
                $out[] = trim($entry);
            }
        }
        return $out;
    }

    /**
     * All catalog sources: the default first, then extras, de-duplicated.
     *
     * @return list<string>
     *
     * @since 0.33.0
     */
    public function sources(): array
    {
        $sources = [$this->defaultSource()];
        foreach ($this->extraSources() as $extra) {
            if (!in_array($extra, $sources, true)) {
                $sources[] = $extra;
            }
        }
        return $sources;
    }

    /**
     * Add an extra catalog source.
     *
     * Validates that the URL is a non-empty `http(s)` URL, normalises it, and
     * — unless it duplicates the default or an existing extra — persists it.
     *
     * @param string $url The catalog repository or `plugins.json` URL.
     *
     * @return list<string> The full source list after the add.
     *
     * @throws \InvalidArgumentException When the URL is empty or not http(s).
     *
     * @since 0.33.0
     */
    public function addSource(string $url): array
    {
        $clean = self::requireHttpUrl($url);
        // Compare CANONICAL fetch URLs so trailing-slash / .git / ref variants of
        // the same repo are recognised (github.com/detain/phlix-plugins,
        // …/phlix-plugins/, …/phlix-plugins.git all normalise to one raw URL).
        $normalized = $this->normalizeSource($clean);

        // Adding the built-in default (the exact "silent no-op" users hit) — tell
        // them clearly instead of returning 200 with no visible change.
        if ($normalized === $this->normalizeSource($this->defaultSource())) {
            throw new \InvalidArgumentException(
                'That is the built-in default catalog — it is always available and does not need to be added.',
                409,
            );
        }

        $extras = $this->extraSources();
        foreach ($extras as $existing) {
            if ($this->normalizeSource($existing) === $normalized) {
                throw new \InvalidArgumentException('That catalog is already in your list.', 409);
            }
        }

        $extras[] = $clean;
        $this->settings->set(self::KEY_SOURCES, array_values($extras), 'json');

        return $this->sources();
    }

    /**
     * Remove an extra catalog source. The default source cannot be removed
     * (the call is a no-op for it).
     *
     * @param string $url The source URL to remove.
     *
     * @return list<string> The full source list after the remove.
     *
     * @since 0.33.0
     */
    public function removeSource(string $url): array
    {
        $clean = trim($url);
        $extras = array_values(array_filter(
            $this->extraSources(),
            static fn (string $s): bool => $s !== $clean,
        ));
        $this->settings->set(self::KEY_SOURCES, $extras, 'json');

        return $this->sources();
    }

    /**
     * Fetch and parse a single catalog.
     *
     * Parsing is per-entry fault-isolated: an element the entry hydrator
     * rejects (not an object, missing `name`/`repo`, or a `phlix-plugin-*`
     * name-pattern violation — the {@see CatalogEntry::fromArray()} throw
     * site) is recorded in `skipped` and the rest of the document still
     * parses. One bad entry can never fail a whole catalog — the "one dead
     * catalog cannot blank the page" law extended one level down.
     *
     * @param string $source The catalog repository or `plugins.json` URL.
     *
     * @return array{source: string, name: string, plugins: list<CatalogEntry>, skipped: list<string>}
     *
     * @throws CatalogFetchException On transport failure, non-JSON body, or a
     *         document missing a `plugins` array.
     *
     * @since 0.33.0
     */
    public function fetchCatalog(string $source): array
    {
        $source = trim($source);
        if ($source === '') {
            throw new CatalogFetchException($source, 'Catalog source URL is empty.');
        }

        $url = $this->normalizeSource($source);

        // SSRF guard at fetch time on the resolved raw URL: the normalizer can
        // rewrite a repo URL into a different host, so re-validate before the
        // server-side fetch. Catalog fetch runs in the admin Plugins section,
        // off the media-serving hot path.
        try {
            SsrfGuard::assertPublicUrl($url);
        } catch (\InvalidArgumentException $e) {
            throw new CatalogFetchException($source, 'Catalog URL is not allowed: ' . $e->getMessage());
        }

        try {
            $body = ($this->fetcher)($url, $this->timeout());
        } catch (\Throwable $e) {
            throw new CatalogFetchException($source, 'Could not fetch catalog: ' . $e->getMessage());
        }

        /** @var mixed $decoded */
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            throw new CatalogFetchException($source, 'Catalog response was not valid JSON.');
        }

        if (!isset($decoded['plugins']) || !is_array($decoded['plugins'])) {
            throw new CatalogFetchException($source, 'Catalog JSON is missing a "plugins" array.');
        }

        // S-plugins-03 (finding phlix-server-plugins-012): the entry count is
        // bounded on top of the transport byte caps — a within-budget body
        // can still decode to a wall of minimal entries. Refuse whole.
        $declaredEntries = count($decoded['plugins']);
        if ($declaredEntries > self::MAX_CATALOG_ENTRIES) {
            throw new CatalogFetchException($source, sprintf(
                'Catalog declares %d plugin entries, which exceeds the %d-entry catalog limit.',
                $declaredEntries,
                self::MAX_CATALOG_ENTRIES,
            ));
        }

        $name = isset($decoded['name']) && is_string($decoded['name']) && trim($decoded['name']) !== ''
            ? trim($decoded['name'])
            : $source;

        // Per-entry isolation: one malformed element is a skip-and-report,
        // never a whole-catalog failure. The valid siblings — before and
        // after it — are kept.
        $plugins = [];
        $skipped = [];
        foreach (array_values($decoded['plugins']) as $index => $raw) {
            try {
                $entry = CatalogEntry::fromArray($raw);
            } catch (\Throwable $e) {
                $skipped[] = sprintf('plugins[%d]: %s', $index, $e->getMessage());
                continue;
            }
            if ($entry === null) {
                $skipped[] = sprintf(
                    'plugins[%d]: entry is not an object or is missing the required "name"/"repo" fields.',
                    $index,
                );
                continue;
            }
            $plugins[] = $entry;
        }

        return ['source' => $source, 'name' => $name, 'plugins' => $plugins, 'skipped' => $skipped];
    }

    /**
     * Fetch every configured catalog, returning the successful catalogs and a
     * per-source error list (so the caller can render both). Per-entry skips
     * recorded by {@see fetchCatalog()} surface in that same error channel,
     * so a partially-broken catalog is visible instead of silently shortened.
     *
     * @return array{
     *     sources: list<string>,
     *     catalogs: list<array{source: string, name: string, plugins: list<CatalogEntry>, skipped: list<string>}>,
     *     errors: list<array{source: string, error: string}>
     * }
     *
     * @since 0.33.0
     */
    public function aggregate(): array
    {
        $sources = $this->sources();
        $catalogs = [];
        $errors = [];

        foreach ($sources as $source) {
            try {
                $catalog = $this->fetchCatalog($source);
                $catalogs[] = $catalog;
                foreach ($catalog['skipped'] as $note) {
                    $errors[] = ['source' => $source, 'error' => 'Skipped catalog entry: ' . $note];
                }
            } catch (CatalogFetchException $e) {
                $errors[] = ['source' => $source, 'error' => $e->getMessage()];
            }
        }

        return ['sources' => $sources, 'catalogs' => $catalogs, 'errors' => $errors];
    }

    /**
     * Resolve the pinned trust metadata (`ref` + `artifactSha256`) for a
     * catalog entry, looked up by its `repo` URL or `name` (SV-S1b/SV-S2b).
     *
     * Callers that drive a catalog install thread the returned pin into
     * {@see PluginLoader::install()} so the installer downloads the pinned
     * commit and verifies the artifact digest. Returns `[null, null]` when the
     * identifier is not found in any catalog or the matched entry is un-pinned
     * (schemaVersion 1) — which leaves the install on the default-deny path.
     *
     * @param string $repoOrName A catalog entry `repo` URL or manifest `name`.
     *
     * @return array{0: ?string, 1: ?string} `[artifactSha256, ref]` or `[null, null]`.
     *
     * @since 0.40.0
     */
    public function pinFor(string $repoOrName): array
    {
        $needle = trim($repoOrName);
        if ($needle === '') {
            return [null, null];
        }

        foreach ($this->aggregate()['catalogs'] as $catalog) {
            foreach ($catalog['plugins'] as $entry) {
                if (($entry->repo === $needle || $entry->name === $needle) && $entry->verified()) {
                    return [$entry->artifactSha256, $entry->ref];
                }
            }
        }

        return [null, null];
    }

    /**
     * The configured per-fetch timeout in seconds (≥1).
     */
    private function timeout(): int
    {
        $value = $this->settings->getEffective(self::KEY_TIMEOUT);
        if (is_int($value) && $value >= 1) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value) && (int) $value >= 1) {
            return (int) $value;
        }
        return self::DEFAULT_TIMEOUT;
    }

    /**
     * Validate + trim a catalog source URL, requiring an `http`/`https`
     * scheme (catalogs are network documents).
     *
     * @throws \InvalidArgumentException
     */
    private static function requireHttpUrl(string $url): string
    {
        $clean = trim($url);
        if ($clean === '') {
            throw new \InvalidArgumentException('A catalog URL is required.');
        }

        $scheme = strtolower((string) (parse_url($clean, PHP_URL_SCHEME) ?? ''));
        if ($scheme !== 'http' && $scheme !== 'https') {
            throw new \InvalidArgumentException('Catalog URL must be an http:// or https:// URL.');
        }

        // SSRF guard at config time: reject loopback/link-local/private/metadata
        // hosts. Admin "add source" action, off the media hot path.
        SsrfGuard::assertPublicUrl($clean);

        return $clean;
    }

    /**
     * Build the default catalog fetcher.
     *
     * The GET is issued with **cURL** rather than `file_get_contents` + a
     * `stream_context_create()` SSL/HTTP context. Under Swoole's coroutine
     * runtime hooks the custom stream-context path marshals through the
     * `Swoole\RemoteObject` bridge and throws `Swoole\RemoteObject\Exception`
     * (`@swoole/library/core/RemoteObject/Client.php`), which crashes the
     * catalog fetch — including the always-present default catalog, blanking
     * the Plugins listings.
     *
     * **Async routing (SV-4.11):** When a worker event loop is running AND the
     * caller is inside a Swoole coroutine (`getCid() > 0`) AND the URL does not
     * require blocking curl (per {@see EventLoopTls}), the fetch is routed
     * through `Workerman\Http\Client` via a Channel-based cooperative wait,
     * keeping the worker responsive. The coroutine gate is mandatory: the
     * `Swoole\Coroutine\Channel` in {@see asyncFetch()} is only valid inside a
     * coroutine, so outside one (`getCid() == 0`, e.g. the plugin auto-update
     * worker or a plain HTTP handler) `Channel::pop()` would return false
     * immediately and raise a spurious "async fetch timed out" while the
     * callback is still pending (S-F12 / SV-0.4). When no event loop is active,
     * the caller is not in a coroutine, or blocking curl is required (e.g.
     * HTTPS + Swoole TLS read stall), native cURL is used as a synchronous
     * fallback.
     *
     * Note: `SWOOLE_HOOK_NATIVE_CURL` is deliberately excluded from the
     * runtime hook mask (see AGENTS.md "Coroutine/Swoole hooks"); native cURL
     * is therefore NOT hook-safe in this environment and is used only as a
     * synchronous fallback when the async path is unavailable.
     *
     * Sends a Phlix User-Agent + `Accept: application/json`, REFUSES HTTP
     * redirects, and verifies TLS on every leg: the async client carries the
     * strict {@see TlsStreamContext} (the vendor pool otherwise defaults to
     * verify_peer=false / allow_self_signed=true), the cURL leg sets
     * VERIFYPEER/VERIFYHOST, and the curl-less stream fallback unions the
     * same factory ssl section into its context. Redirect refusal is estate egress law
     * (EGRESS_TRANSPORT_LAW, precedent 4187ff14 / R20-01 / R20-02): every
     * fetcher here is configured not to follow 3xx responses and throws when
     * the terminal response is one, so a catalog response can never move the
     * egress path to an unvalidated host (and no redirect chain exists to
     * downgrade to `file://` because following is disabled outright). The
     * raw `plugins.json` / `plugin.json` URLs this service fetches are served
     * 200-direct by GitHub (measured); archive tarballs redirect to codeload
     * and must be requested by their direct codeload URL. When ext-curl is
     * unavailable the fetcher falls back to the previous stream-context
     * implementation so curl-less environments still work.
     *
     * @return callable(string, int): string
     */
    public static function defaultFetcher(): callable
    {
        static $asyncClient = null;
        return static function (string $url, int $timeout) use (&$asyncClient): string {
            if (!function_exists('curl_init')) {
                return self::streamFetch($url, $timeout);
            }

            // SV-4.11: async routing only when a worker event loop is running
            // AND the caller is inside a Swoole coroutine (getCid() > 0), and
            // the URL does not require blocking curl (Swoole TLS read stall).
            // asyncFetch() waits on a Swoole\Coroutine\Channel, which is ONLY
            // valid inside a coroutine; outside one Channel::pop() returns false
            // immediately = a spurious "async fetch timed out" while the async
            // callback is still pending (S-F12 / SV-0.4). Gate on inCoroutine()
            // (not isEventLoopRunning() alone) and fall back to blocking cURL.
            $useAsync = \Phlix\Common\Runtime\WorkerContext::isEventLoopRunning()
                && \Phlix\Common\Runtime\WorkerContext::inCoroutine()
                && !\Phlix\Common\Http\EventLoopTls::requiresBlockingCurl($url);

            if ($useAsync) {
                // Lazy-init shared async client (same timeout as cURL path).
                if ($asyncClient === null) {
                    // S-plugins-02: the 'context' option replaces the vendor
                    // pool's ssl defaults (verify OFF / self-signed ON) with
                    // the estate's single strict spelling. SNI/peer_name come
                    // from the ssl:// transport URI host.
                    $asyncClient = new \Workerman\Http\Client([
                        'timeout' => $timeout,
                        'context' => TlsStreamContext::verified(),
                    ]);
                }
                return self::asyncFetch($asyncClient, $url, $timeout);
            }

            return self::curlFetch($url, $timeout);
        };
    }

    /**
     * Synchronous HTTP GET using native cURL. Refuses HTTP redirects (estate
     * egress law — see {@see defaultFetcher()}); TLS peer + hostname checks are
     * enforced here by CURLOPT_SSL_VERIFYPEER / CURLOPT_SSL_VERIFYHOST.
     *
     * Uses native PHP cURL for synchronous catalog fetching. This is the fallback
     * path when no Swoole event loop is running or when the URL requires blocking
     * curl. Note: `SWOOLE_HOOK_NATIVE_CURL` is deliberately excluded from the
     * runtime hook mask, so native cURL is NOT hook-safe in this environment.
     *
     * @throws \RuntimeException On transport failure, an HTTP redirect (3xx)
     *         response, or an HTTP status ≥ 400.
     */
    private static function curlFetch(string $url, int $timeout): string
    {
        if ($url === '') {
            throw new \RuntimeException('URL cannot be empty');
        }

        $ch = curl_init();
        if ($ch === false) {
            throw new \RuntimeException('Failed to initialize cURL');
        }

        curl_setopt($ch, CURLOPT_URL, $url);
        // S-plugins-03 (finding phlix-server-plugins-012): bound the body on
        // the wire. RETURNTRANSFER used to buffer the entire response —
        // arbitrarily large — before the caller ever saw it. The write
        // callback keeps at most MAX_CATALOG_BYTES and aborts the transfer
        // (a short return is CURLE_WRITE_ERROR) on the first byte past the
        // cap, mirroring the installer's bounded-download precedent.
        $captured = '';
        $overflow = false;
        curl_setopt($ch, CURLOPT_BUFFERSIZE, 8192);
        curl_setopt($ch, CURLOPT_WRITEFUNCTION, static function ($ch, string $chunk) use (&$captured, &$overflow): int {
            if (strlen($captured) + strlen($chunk) > self::MAX_CATALOG_BYTES) {
                $overflow = true;
                return 0;
            }
            $captured .= $chunk;
            return strlen($chunk);
        });
        curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $timeout);
        // Estate egress law (4187ff14 / R20-01 family): never follow redirects.
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'User-Agent: Phlix-PluginCatalog',
            'Accept: application/json',
        ]);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

        $body = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);

        if ($body === false && !$overflow) {
            throw new \RuntimeException('request failed or timed out: ' . ($curlError ?: 'Unknown error'));
        }

        if ($status >= 300 && $status < 400) {
            // Egress law: the terminal response IS a redirect — refuse it.
            // Message names no URL (87616b0f disclosure law).
            throw new \RuntimeException('HTTP redirect refused (' . $status . ' not followed)');
        }

        if ($status >= 400) {
            throw new \RuntimeException('HTTP ' . $status);
        }

        if ($overflow) {
            // S-plugins-03: the wire cap tripped mid-transfer of an
            // in-classified status — the over-cap body was never assembled.
            // Checked after the status taxonomy so every transport
            // classifies the same terminal response identically
            // (plugins-022 parity law). Message names no URL.
            throw new \RuntimeException(self::catalogBodyTooLarge());
        }

        return $captured;
    }

    /**
     * Async HTTP GET using Workerman\Http\Client with cooperative Channel wait.
     *
     * Routes through the Swoole event loop so the worker is not blocked during
     * the network I/O wait. Falls back to a RuntimeException on timeout or
     * connection failure. Refuses HTTP redirects (estate egress law — see
     * {@see defaultFetcher()}); the vendor default would follow up to 5.
     * Refuses HTTP statuses >= 400 with the exact message shape of
     * {@see curlFetch()}, so every transport leg treats the same error
     * response identically.
     *
     * @param \Workerman\Http\Client $client Async HTTP client (lazy-initd by caller).
     * @param string                 $url    Full URL to fetch.
     * @param int                    $timeout Seconds to wait before timing out.
     *
     * @return string Response body.
     *
     * @throws \RuntimeException On timeout, connection error, an HTTP redirect
     *         (3xx) response, or an HTTP status >= 400.
     */
    private static function asyncFetch(\Workerman\Http\Client $client, string $url, int $timeout): string
    {
        $channel = new \Swoole\Coroutine\Channel(1);
        $state = ['body' => null, 'error' => null, 'status' => null, 'declared' => null];

        $client->request($url, [
            'method'  => 'GET',
            'headers' => [
                'User-Agent' => 'Phlix-PluginCatalog',
                'Accept'     => 'application/json',
            ],
            // Estate egress law (4187ff14 / R20-01 precedent): the vendor
            // default follows up to 5 redirects; refuse them outright like
            // every other egress path in the estate.
            'allow_redirects' => ['max' => 0],
            'success' => static function (\Psr\Http\Message\ResponseInterface $response) use ($channel, &$state): void {
                $state['status'] = $response->getStatusCode();
                // S-plugins-03 (finding phlix-server-plugins-012): keep the
                // declared size — this leg cannot abort mid-transfer (the
                // vendor buffers the full body before this callback fires),
                // so an over-cap declared Content-Length is refused before
                // the body string is assembled, and an undeclared overflow
                // (chunked / lying host) is caught by the length re-check.
                $length = $response->getHeaderLine('Content-Length');
                $state['declared'] = $length !== '' && ctype_digit($length) ? (int) $length : null;
                $state['body'] = (string) $response->getBody();
                $channel->push(true);
            },
            'error' => static function (\Throwable $e) use ($channel, &$state): void {
                $state['error'] = $e->getMessage();
                $channel->push(true);
            },
        ]);

        $channel->pop((float) $timeout);

        if ($state['error'] !== null) {
            throw new \RuntimeException('async fetch failed: ' . $state['error']);
        }

        if (is_int($state['status']) && $state['status'] >= 300 && $state['status'] < 400) {
            // Egress law: refuse the redirect. Message names no URL.
            throw new \RuntimeException('HTTP redirect refused (' . $state['status'] . ' not followed)');
        }

        if ($state['body'] === null) {
            throw new \RuntimeException('async fetch timed out after ' . $timeout . 's');
        }

        // Status parity with the curlFetch/streamFetch legs: the vendor
        // routes 4xx/5xx through the SUCCESS callback (the transport itself
        // is fine), so without this check the same 429/403 body would parse
        // differently depending on which transport the worker took. Message
        // shape is byte-identical to curlFetch's; it names no URL.
        if (is_int($state['status']) && $state['status'] >= 400) {
            throw new \RuntimeException('HTTP ' . $state['status']);
        }

        // S-plugins-03 (finding phlix-server-plugins-012): the size bound,
        // checked after the status taxonomy so a 4xx carrying an oversized
        // body classifies identically on all three transports (parity law).
        // The declared arm rejects a lying Content-Length; the materialized
        // arm is the truth bound for chunked streams.
        if (is_int($state['declared']) && $state['declared'] > self::MAX_CATALOG_BYTES) {
            throw new \RuntimeException(self::catalogBodyTooLarge());
        }

        if (is_string($state['body']) && strlen($state['body']) > self::MAX_CATALOG_BYTES) {
            throw new \RuntimeException(self::catalogBodyTooLarge());
        }

        return $state['body'];
    }

    /**
     * Fallback `file_get_contents` + stream-context GET, used only when
     * ext-curl is unavailable. Refuses HTTP redirects (estate egress law —
     * see {@see defaultFetcher()}); TLS verification comes from the strict
     * {@see TlsStreamContext} ssl section — same spelling as the async pool,
     * with self-signed acceptance dropped and the operator's PHLIX_CA_BUNDLE
     * honored (the previously hand-rolled pair pinned no bundle and left the
     * vendor's self-signed acceptance semantics to chance).
     *
     * @throws \RuntimeException On transport failure, an HTTP redirect (3xx)
     *         response, or an HTTP status ≥ 400.
     */
    private static function streamFetch(string $url, int $timeout): string
    {
        $headers = "User-Agent: Phlix-PluginCatalog\r\nAccept: application/json\r\n";
        $http = [
            'timeout'        => $timeout,
            // Estate egress law (4187ff14 / R20-02 precedent): follow nothing.
            'follow_location' => 0,
            'max_redirects'  => 0,
            'header'         => $headers,
            'ignore_errors'  => false,
        ];
        // S-plugins-02: the ssl section is the estate's single strict
        // spelling (factory union replaces the previously hand-rolled pair,
        // which pinned no CA and left self-signed acceptance at default).
        $context = stream_context_create(
            ['http' => $http, 'https' => $http] + TlsStreamContext::verified()
        );

        // The HTTP wrapper replaces `$http_response_header` in THIS scope;
        // the pre-declared-empty + named-read idiom is the HttpInstaller-
        // proven form (get_defined_vars() does NOT surface the magic var —
        // measured). No replacement = transport-layer failure = stays [].
        $http_response_header = [];
        // S-plugins-03 (finding phlix-server-plugins-012): capped pump in
        // place of the unbounded file_get_contents slurp — the installer's
        // stream_copy_to_stream(cap + 1) idiom, string form: read at most
        // one byte past the ceiling and refuse on overflow. fopen replaces
        // file_get_contents 1:1 here (same wrapper, same $http_response_header
        // population, same ignore_errors semantics); on transport failure
        // or a 4xx with ignore_errors=false the open fails and the status
        // read below preserves the exact existing message shapes.
        $stream = @fopen($url, 'rb', false, $context);
        $body = $stream === false
            ? false
            : stream_get_contents($stream, self::MAX_CATALOG_BYTES + 1);
        if ($stream !== false) {
            fclose($stream);
        }
        $status = self::lastHttpStatus($http_response_header === [] ? null : $http_response_header);

        if ($body === false) {
            throw new \RuntimeException(
                $status !== null ? 'HTTP ' . $status : 'request failed or timed out',
            );
        }

        // Measured: with follow_location=0 a refused 3xx completes WITHOUT an
        // error (empty body, terminal status in the response headers), so the
        // refusal needs an explicit status check on the success path.
        if ($status !== null && $status >= 300 && $status < 400) {
            // Egress law: refuse the redirect. Message names no URL.
            throw new \RuntimeException('HTTP redirect refused (' . $status . ' not followed)');
        }

        // S-plugins-03: size bound after the status taxonomy, exactly as on
        // the other two legs; byte-identical refusal message.
        if (strlen($body) > self::MAX_CATALOG_BYTES) {
            throw new \RuntimeException(self::catalogBodyTooLarge());
        }

        return $body;
    }

    /**
     * Byte-identical over-cap refusal shared by every catalog transport
     * (S-plugins-03 / finding phlix-server-plugins-012). Names no URL
     * (87616b0f disclosure law); fetchCatalog() surfaces it through the
     * existing 'Could not fetch catalog: ...' error channel.
     */
    private static function catalogBodyTooLarge(): string
    {
        return 'catalog response exceeds the ' . self::MAX_CATALOG_BYTES . '-byte limit';
    }

    /**
     * Extract the numeric status from a `$http_response_header` array, if any.
     *
     * @param mixed $headers The magic `$http_response_header` local.
     */
    private static function lastHttpStatus(mixed $headers): ?int
    {
        if (!is_array($headers)) {
            return null;
        }
        foreach ($headers as $line) {
            if (is_string($line) && preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
                return (int) $m[1];
            }
        }
        return null;
    }
}
