<?php

/**
 * Phlix media server component: Installer.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Plugins\Installer;

use Phlix\Common\Env\EnvConfig;
use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Common\Net\SsrfGuard;
use Phlix\Plugins\Exception\PluginInstallException;
use Phlix\Plugins\Manifest;
use Phlix\Plugins\Util\RecursiveDelete;

/**
 * Downloads a plugin source from a URL (or local `file://` path) into
 * `var/plugins/<name>/`.
 *
 * The incoming URL is first run through {@see SourceUrlResolver::normalize()},
 * which rewrites a git-host **repository** URL
 * (`https://github.com/owner/repo`) to its default-branch tarball, so the
 * admin UI and CLI can accept a plain repo URL. After normalisation the
 * source is one of these flavours:
 *
 *  - `*.zip`     — fetched, extracted with PHP's `ZipArchive`.
 *  - `*.tar.gz`  — fetched, extracted with `PharData`.
 *  - `*.json`    — treated as a "stub" `plugin.json` whose `source`
 *                  field points to a real tarball or zip; that URL is
 *                  itself normalised and then fetched recursively.
 *
 * Non-HTTPS URLs are refused unless the `PHLIX_PLUGINS_ALLOW_HTTP=1`
 * env var is set (default off — HTTPS-only). The `file://` scheme is
 * allowed so unit and integration tests can stage local fixtures, but
 * when local source roots are configured (the `PHLIX_PLUGINS_LOCAL_SOURCES`
 * env var, or the `local_sources_roots` key of `config/plugins.php`) every
 * local source must resolve inside one of them, and a catalog-driven
 * install never reaches the local schemes at all (plugins-036).
 *
 * Two bounds close the remaining fetch-chain holes (plugins-001, plugins-002,
 * plugins-003). Every leg — the entry URL, each `*.json` stub target it
 * recurses into, and the vetted GitHub archive→codeload hop
 * ({@see self::assertHopUrlPublic()}) — is re-run through
 * {@see SsrfGuard::assertPublicUrl()}
 * before a single byte is requested, so a catalog entry pointing at a
 * link-local address (the cloud metadata endpoint) is refused with no socket
 * opened; scheme policy alone is not the boundary. And the stub recursion is
 * bounded: the chain carries a visited-source set plus a depth ceiling, so a
 * self-referential or cyclically chained stub raises a typed
 * {@see PluginInstallException} instead of recursing until the worker dies.
 *
 * @package Phlix\Plugins\Installer
 * @since 0.10.0
 */
class HttpInstaller
{
    /**
     * Hard ceiling on ONE fetched plugin artifact (M-SRV-38, review campaign
     * 2026-10-28, server__srphp M2). A plugin package is a composer-style
     * archive — legitimate artifacts in this estate are single-digit MB, while
     * the measured attack was a hostile/compromised release host streaming
     * HUNDREDS of MB into the admin-request worker (`install()` runs
     * synchronously in the PluginAdminController request path, and per
     * docs/dev/BLOCKING_IO_EXCEPTIONS.md one worker is ~1/14 of HTTP
     * capacity). Declared sizes are gated on the header BEFORE any body read;
     * undeclared (chunked) streams are gated by the pump budget. Either way
     * the oversized artifact never becomes a PHP string and the temp file is
     * released. Byte-pinned by HttpInstallerBoundedDownloadTest.
     *
     * Currency (S-server-plugins-06): the sentence above about `install()`
     * running "synchronously in the PluginAdminController request path" was
     * the DEFECT, not the design — the request path now enqueues a
     * plugin_install_jobs row (202 + job id) and these legs run only on the
     * marked seat enforced at {@see self::install()}.
     */
    private const MAX_PACKAGE_BYTES = 67108864; // 64 MiB

    /**
     * Explicit inactivity timeout, in seconds, for the artifact fetch
     * (M-SRV-38). The previous fetch named no bound at all and silently
     * inherited `default_socket_timeout` (60 s on stock builds) — "neither
     * named nor measured" is exactly the shape the blocking-I/O register
     * refuses. The http wrapper's `timeout` option is a per-read socket
     * timeout, so a large-but-steadily-progressing download is unaffected; a
     * stalled server trips the bound here instead of at whatever the ambient
     * php.ini happens to say. Byte-pinned by HttpInstallerBoundedDownloadTest.
     */
    private const FETCH_TIMEOUT_SECONDS = 30;

    /**
     * The User-Agent every fetch leg this class issues sends
     * (phlix-server-plugins-007). GitHub requires a UA and treats the
     * default SDK-less one variably; attribution/unblockability demands
     * the leg name itself, mirroring the catalog leg's
     * `Phlix-PluginCatalog` posture. SINGLE SOURCE: streamFetchOptions()
     * reads this constant and no other site in this file spells the UA
     * string inline (pinned by HttpInstallerBoundedDownloadTest), so the
     * entry leg and the vetted codeload hop — both fed by the same
     * context — can never diverge.
     */
    private const string USER_AGENT = 'Phlix-PluginInstaller';

    /**
     * Upper bound on stub-indirection hops inside one fetch chain
     * (phlix-server-plugins-001). A `.json` stub names another source and
     * the chain recurses; unbounded, a self-referential or maliciously
     * chained stub recursed until the worker died. Three hops covers the
     * legitimate estate pattern (stub -> versioned stub -> artifact) with
     * headroom; a deeper chain — or any source repeated along it — is
     * refused with a typed chain-bound error BEFORE the next fetch.
     * Cycle- and depth-check teeth are pinned by HttpInstallerTest.
     */
    public const MAX_STUB_FETCH_DEPTH = 3;

    /**
     * Upper bound on the total size an archive may DECLARE to extract
     * (phlix-server-plugins-023). The fetch cap above bounds the COMPRESSED
     * download; a zip/tar bomb declares gigabytes of member bytes that a
     * single small file unfolds into, so the sum of declared member sizes is
     * checked against this budget WHILE the headers are streamed out of the
     * gzip inflate — a bomb is refused at the offending header, before any
     * full inflation, decompression-to-disk, or extraction happens.
     */
    public const MAX_EXTRACTED_BYTES = 268435456; // 256 Mi + 4 MiB headroom

    /**
     * Upper bound on the number of members one archive may carry
     * (phlix-server-plugins-023 entry-count bomb: millions of 1-byte
     * members exhaust inodes, path tables, and the extraction loop).
     */
    public const MAX_EXTRACTED_ENTRIES = 10000;

    /**
     * Free-space reserve demanded on top of the declared extraction bytes
     * (phlix-server-plugins-025): filesystem metadata, block rounding, and
     * the staging → install rename all consume space the member headers do
     * not declare.
     */
    private const EXTRACTION_FREE_MARGIN_BYTES = 33554432; // 32 MiB

    /**
     * Explicit allowlist of filesystem roots for local (`file://` /
     * bare-path) plugin sources (phlix-server-plugins-036). The seam
     * value null means "not pinned by a caller" — resolution falls to
     * env and config; an empty array pins the law OFF for this process
     * (test determinism). See {@see self::localSourcesRoots()}.
     *
     * @var list<string>|null
     */
    private static ?array $localSourcesRoots = null;

    /**
     * Boot/test seam for the local-source root allowlist: pass the root
     * list to confine local installs, an empty array to force the law
     * off for this process, or null to restore env/config resolution.
     *
     * @param list<string>|null $roots
     */
    public static function setLocalSourcesRoots(?array $roots): void
    {
        self::$localSourcesRoots = $roots;
    }

    /**
     * Effective local-source root allowlist, or null when the law is
     * inactive (legacy dev/test mode — the historical "file:// is always
     * allowed" posture). Resolution order: the explicit seam, then the
     * `PHLIX_PLUGINS_LOCAL_SOURCES` env var (entries separated by commas
     * or the platform path separator), then the `local_sources_roots`
     * key of `config/plugins.php`.
     *
     * @return list<string>|null
     */
    public static function localSourcesRoots(): ?array
    {
        if (self::$localSourcesRoots !== null) {
            return self::$localSourcesRoots === [] ? null : self::$localSourcesRoots;
        }

        $fromEnv = self::splitRootList((string) getenv('PHLIX_PLUGINS_LOCAL_SOURCES'));
        if ($fromEnv !== []) {
            return $fromEnv;
        }

        /** @var mixed $config */
        $config = require dirname(__DIR__, 3) . '/config/plugins.php';
        $declared = self::cleanRootList(
            is_array($config) && isset($config['local_sources_roots'])
            && is_array($config['local_sources_roots'])
                ? $config['local_sources_roots']
                : [],
        );

        return $declared === [] ? null : $declared;
    }

    /**
     * True when `$sourceUrl` names a local path that resolves (realpath)
     * inside one of the configured roots. An unresolvable path or a
     * non-local URL is never inside a root — the check fails closed.
     */
    public static function pathWithinLocalSourceRoots(string $sourceUrl): bool
    {
        $path = self::localPathFromUrl($sourceUrl);
        if ($path === null) {
            return false;
        }

        $resolved = realpath($path);
        if ($resolved === false) {
            return false;
        }

        $roots = self::localSourcesRoots();
        if ($roots === null) {
            return false;
        }

        foreach ($roots as $root) {
            $resolvedRoot = realpath($root);
            if ($resolvedRoot === false) {
                continue;
            }

            if ($resolved === $resolvedRoot || str_starts_with($resolved, $resolvedRoot . DIRECTORY_SEPARATOR)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Split an env-style separator-delimited root list into a non-empty
     * entry list (order preserved).
     *
     * @return list<string>
     */
    private static function splitRootList(string $value): array
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return [];
        }

        $parts = preg_split('/[,' . preg_quote(PATH_SEPARATOR, '/') . ']+/', $trimmed);

        return self::cleanRootList($parts ?: []);
    }

    /**
     * Trimmed non-empty string entries of a raw root list, in order.
     *
     * @param array<array-key, mixed> $raw
     *
     * @return list<string>
     */
    private static function cleanRootList(array $raw): array
    {
        $roots = array_values(array_filter(
            array_map(
                static fn (mixed $root): string => is_string($root) ? trim($root) : '',
                array_values($raw),
            ),
            static fn (string $root): bool => $root !== '',
        ));

        /** @var list<string> $roots */
        return $roots;
    }

    /**
     * The filesystem path a local scheme (`file://` or bare path) names,
     * or null when the URL is not a local source.
     */
    private static function localPathFromUrl(string $sourceUrl): ?string
    {
        $trimmed = trim($sourceUrl);
        if ($trimmed === '') {
            return null;
        }

        $scheme = strtolower((string) parse_url($trimmed, PHP_URL_SCHEME));
        if ($scheme === 'file') {
            $path = parse_url($trimmed, PHP_URL_PATH);

            return is_string($path) && $path !== '' ? $path : null;
        }

        return $scheme === '' ? $trimmed : null;
    }

    /**
     * @param string $pluginsBaseDir Absolute path to the directory under
     *        which `<plugin-name>/` install subdirs are created.
     * @param StructuredLogger|null $logger Plugins-channel logger.
     */
    public function __construct(
        private readonly string $pluginsBaseDir,
        private ?StructuredLogger $logger = null,
    ) {
    }

    /**
     * Fetch the plugin source at `$sourceUrl`, validate its manifest, and
     * stage it under `var/plugins/<name>/`.
     *
     * Signature trust is NOT enforced here. install() validates the manifest
     * only; signature verification belongs to the caller layer that runs
     * AFTER staging: PluginLoader::finalizeInstall() checks the installed
     * tree against SignatureVerifier (src/Plugins/PluginLoader.php:219) and
     * refuses untrusted plugins before anything loads them
     * (phlix-server-plugins-028 truth pass).
     *
     * An existing destination tree is never deleted up front
     * (phlix-server-plugins-027). It is staged aside to
     * `<destination>.old`, the new tree lands, and the backup is dropped
     * only once the install has fully succeeded; any failure in between
     * restores the previous tree. A leftover `<destination>.old` from an
     * install that died before it could restore is refused by the next
     * install until it is inspected — it may hold the only working copy.
     *
     * @param string      $sourceUrl     HTTPS URL, `file://` URL, or absolute path.
     * @param string|null $expectedSha256 When non-null, the lowercase 64-hex
     *        sha256 the downloaded artifact MUST hash to (SV-S1b). The artifact
     *        is verified after download and BEFORE extraction; a mismatch
     *        deletes the temp file and throws. `null` = legacy un-pinned path
     *        (governed by the loader's default-deny, see SV-S2b).
     * @param string|null $pinnedRef     When non-null, a GitHub repository URL is
     *        resolved to `/archive/<pinnedRef>.tar.gz` so the bytes hashed are
     *        the bytes pinned.
     * @param bool $catalogSourced   When true, the source URL arrived from a
     *        catalog entry. Local schemes (`file://` / bare path) are then
     *        refused outright — catalog bytes must come over a validated
     *        public network path (phlix-server-plugins-036).
     *
     * @return array{0: Manifest, 1: string} Parsed manifest plus the
     *         absolute install directory.
     *
     * @throws PluginInstallException On any failure (download, validation,
     *         digest mismatch, IO errors, SSRF refusal, stub-chain bound,
     *         staging failure).
     *
     * @since 0.10.0
     */
    public function install(
        string $sourceUrl,
        ?string $expectedSha256 = null,
        ?string $pinnedRef = null,
        bool $catalogSourced = false,
    ): array {
        // S-server-plugins-06: this is the blocking leg the finding measured —
        // it may only run on a marked install seat (the plugin-auto-update
        // worker's queue drain, the CLI, or an explicitly wrapped test), never
        // inline on a serving HTTP worker. {@see InstallExecutionSeat}.
        InstallExecutionSeat::assertBlockingSeat('HttpInstaller::install');

        $sourceUrl = SourceUrlResolver::normalize($sourceUrl, $pinnedRef);
        $this->guardScheme($sourceUrl);

        $tempDir = $this->createTempDir();

        // Staging bookkeeping; the outer catch restores the previous tree
        // whenever a stage-aside is still unresolved (phlix-server-plugins-027).
        $destination = '';
        $backup = '';
        $stagedAside = false;

        try {
            $this->fetchInto($sourceUrl, $tempDir, $expectedSha256, 0, [], $catalogSourced);

            $manifestPath = $tempDir . DIRECTORY_SEPARATOR . 'plugin.json';
            if (!is_file($manifestPath)) {
                throw new PluginInstallException(sprintf(
                    'Extracted plugin source at %s does not contain a plugin.json.',
                    $tempDir,
                ));
            }

            $manifestRaw = (string) file_get_contents($manifestPath);
            $manifest = Manifest::fromJson($manifestRaw);
            $errors = $manifest->validate();
            if ($errors !== []) {
                throw new PluginInstallException(
                    sprintf('Plugin manifest is invalid: %d error(s).', count($errors)),
                    $errors,
                );
            }

            $name = $manifest->name;
            $this->guardPluginName($name);

            $destination = $this->pluginsBaseDir . DIRECTORY_SEPARATOR . $name;
            $this->ensureBaseDir();

            // Never delete the running plugin up front: stage it aside and
            // keep it restorable until the new tree has fully landed.
            $backup = $destination . '.old';
            if (file_exists($backup) || is_link($backup)) {
                // A leftover backup may hold the ONLY working copy after an
                // earlier crash mid-restore — refuse until a human inspects.
                throw new PluginInstallException(sprintf(
                    'Refusing install: a previous aborted install left %s in place. '
                    . 'Verify or remove that path and retry.',
                    $backup,
                ));
            }

            if (is_dir($destination)) {
                if (!@rename($destination, $backup)) {
                    throw new PluginInstallException(sprintf(
                        'Cannot stage aside existing plugin at %s.',
                        $destination,
                    ));
                }
                $stagedAside = true;
            }

            if (!$this->attemptAtomicMove($tempDir, $destination)) {
                // rename() cannot move across filesystems (EXDEV). The staging
                // dir lives under the system temp dir — a tmpfs under systemd
                // PrivateTmp — while the destination is on the install volume,
                // so a bare rename always fails there. Fall back to a recursive
                // copy + delete of the staging tree.
                try {
                    if (!is_dir($destination) && !@mkdir($destination, 0750, true) && !is_dir($destination)) {
                        throw new PluginInstallException(sprintf('Cannot create plugin directory %s.', $destination));
                    }
                    $this->copyDirectory($tempDir, $destination);
                    RecursiveDelete::remove($tempDir);
                } catch (\Throwable $e) {
                    throw new PluginInstallException(sprintf(
                        'Cannot move staged plugin from %s to %s: %s',
                        $tempDir,
                        $destination,
                        $e->getMessage(),
                    ));
                }
            }

            $this->logger()->info('plugin source installed', [
                'plugin' => $name,
                'destination' => $destination,
                'source_url' => $sourceUrl,
            ]);

            if ($stagedAside) {
                // The new tree is in place and acknowledged — the previous
                // copy is spent. (Dropped AFTER the log: if anything before
                // it still fails, the outer catch restores the old tree.)
                $this->dropStagedAside($backup);
            }

            return [$manifest, $destination];
        } catch (\Throwable $e) {
            // The single failure-restore path (phlix-server-plugins-027):
            // ANY throw after the stage-aside — placement failure, throwing
            // seam, logging — brings the previous tree back before the
            // install error propagates. restoreStagedAside() itself can
            // never throw, so it runs FIRST: from here on the tree is back
            // in place whatever else fails below.
            if ($stagedAside) {
                $this->restoreStagedAside($destination, $backup);
            }
            // Nothing may escape between catch entry and the typed rethrow
            // below (phlix-server-plugins-027 r1, MINOR-1): the extraction
            // path never normalizes stored archive modes, so clearing the
            // staging directory can meet an entry this process cannot
            // unlink. A throw there would escape the catch — PHP does not
            // re-enter it — stranding the previous tree and replacing
            // install()'s @throws PluginInstallException contract with a
            // raw RuntimeException. Cleanup is therefore best effort and
            // logged, in the same shape as dropStagedAside().
            try {
                $this->removeTempDirectory($tempDir);
            } catch (\Throwable $cleanup) {
                $this->logger()->error('failed to remove plugin staging directory after install failure', [
                    'temp_directory' => $tempDir,
                    'detail' => $cleanup->getMessage(),
                ]);
            }
            if ($e instanceof PluginInstallException) {
                throw $e;
            }
            throw new PluginInstallException(
                sprintf('Failed to install plugin from %s: %s', $sourceUrl, $e->getMessage()),
                [],
                0,
                $e,
            );
        }
    }

    /**
     * Stage a plugin already present on the local filesystem (typically
     * a Git checkout or a release tarball that has been pre-extracted).
     *
     * @param string $sourceDir Absolute path to a directory containing `plugin.json`.
     *
     * @return array{0: Manifest, 1: string} Parsed manifest plus the
     *         absolute install directory.
     *
     * @throws PluginInstallException
     *
     * @since 0.10.0
     */
    public function installFromDirectory(string $sourceDir): array
    {
        $manifestPath = rtrim($sourceDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'plugin.json';
        if (!is_file($manifestPath)) {
            throw new PluginInstallException(sprintf(
                'Plugin source directory %s does not contain a plugin.json.',
                $sourceDir,
            ));
        }

        $manifestRaw = (string) file_get_contents($manifestPath);
        $manifest = Manifest::fromJson($manifestRaw);
        $errors = $manifest->validate();
        if ($errors !== []) {
            throw new PluginInstallException(
                sprintf('Plugin manifest is invalid: %d error(s).', count($errors)),
                $errors,
            );
        }

        $name = $manifest->name;
        $this->guardPluginName($name);

        $destination = $this->pluginsBaseDir . DIRECTORY_SEPARATOR . $name;
        if (is_dir($destination)) {
            RecursiveDelete::remove($destination);
        }

        $this->ensureBaseDir();

        if (!@mkdir($destination, 0750, true) && !is_dir($destination)) {
            throw new PluginInstallException(sprintf(
                'Cannot create plugin directory %s.',
                $destination,
            ));
        }

        $this->copyDirectory($sourceDir, $destination);

        $this->logger()->info('plugin staged from directory', [
            'plugin' => $name,
            'source' => $sourceDir,
            'destination' => $destination,
        ]);

        return [$manifest, $destination];
    }

    /**
     * Ensure the configured plugins base directory exists, creating it
     * with safe permissions if missing.
     *
     * @throws PluginInstallException
     */
    private function ensureBaseDir(): void
    {
        if (is_dir($this->pluginsBaseDir)) {
            // Exists but the daemon can't write it — the usual cause is a
            // sandboxed systemd unit (ProtectSystem=strict) whose ReadWritePaths
            // omits this directory, or wrong ownership after a manual change.
            if (!is_writable($this->pluginsBaseDir)) {
                throw new PluginInstallException(sprintf(
                    'Plugins base directory %s exists but is not writable by the '
                    . 'server user. Ensure it is owned by the service user; under a '
                    . 'sandboxed systemd unit it must also be listed in the unit\'s '
                    . 'ReadWritePaths. Re-running install.sh --update fixes both.',
                    $this->pluginsBaseDir,
                ));
            }
            return;
        }
        if (!@mkdir($this->pluginsBaseDir, 0750, true) && !is_dir($this->pluginsBaseDir)) {
            // Surface the OS-level reason (e.g. "Permission denied" / "Read-only
            // file system") plus the fix, instead of a bare "cannot create".
            $reason = error_get_last()['message'] ?? 'unknown error';
            throw new PluginInstallException(sprintf(
                'Cannot create plugins base directory %s (%s). It must exist and be '
                . 'writable by the server user; under a sandboxed systemd unit it must '
                . 'also be in the unit\'s ReadWritePaths. Re-running install.sh '
                . '--update creates and permits it.',
                $this->pluginsBaseDir,
                $reason,
            ));
        }
    }

    /**
     * Refuse non-HTTPS URLs unless explicitly allowed.
     *
     * @throws PluginInstallException
     */
    private function guardScheme(string $sourceUrl): void
    {
        $scheme = strtolower((string) parse_url($sourceUrl, PHP_URL_SCHEME));
        if ($scheme === '' || $scheme === 'file' || $scheme === 'https') {
            return;
        }
        if ($scheme === 'http') {
            if (EnvConfig::bool('PHLIX_PLUGINS_ALLOW_HTTP')) {
                return;
            }

            throw new PluginInstallException(
                'Plain HTTP plugin sources are forbidden. Set PHLIX_PLUGINS_ALLOW_HTTP=1 to override.',
            );
        }

        throw new PluginInstallException(sprintf('Unsupported source URL scheme "%s".', $scheme));
    }

    /**
     * Validate one fetch leg before any socket or reader touches it
     * (phlix-server-plugins-002/003/036). HTTP(S) legs face the SSRF guard
     * — link-local, loopback, and private ranges are refused even when
     * `PHLIX_PLUGINS_ALLOW_HTTP` has already admitted the scheme, and even
     * when the URL arrives as a stub hop rather than the entry URL. Local
     * legs (`file://` / bare path) are never admitted for a catalog-sourced
     * chain; when a root allowlist is configured the path must resolve
     * inside one of those roots. Roots unset = the legacy dev/test allow,
     * which the estate's own test fixtures (and nothing in production
     * catalog config) depend on.
     *
     * @throws PluginInstallException
     */
    private function assertFetchable(string $sourceUrl, bool $catalogSourced): void
    {
        $scheme = strtolower((string) parse_url($sourceUrl, PHP_URL_SCHEME));

        if ($scheme === 'http' || $scheme === 'https') {
            try {
                SsrfGuard::assertPublicUrl($sourceUrl);
            } catch (\InvalidArgumentException $e) {
                throw new PluginInstallException(sprintf(
                    'Refusing to fetch plugin source %s: %s',
                    $sourceUrl,
                    $e->getMessage(),
                ), [], 0, $e);
            }

            return;
        }

        if ($scheme === '' || $scheme === 'file') {
            if ($catalogSourced) {
                throw new PluginInstallException(sprintf(
                    'Refusing catalog-sourced plugin install from %s: local file sources are never allowed.',
                    $sourceUrl,
                ));
            }
            if (self::localSourcesRoots() !== null && !self::pathWithinLocalSourceRoots($sourceUrl)) {
                throw new PluginInstallException(sprintf(
                    'Refusing local plugin source %s: path is outside the configured local plugin source roots '
                    . '(PHLIX_PLUGINS_LOCAL_SOURCES / config local_sources_roots).',
                    $sourceUrl,
                ));
            }

            return;
        }

        // Scheme policy (guardScheme) already refuses anything else at every
        // call site; fail closed here too so assertFetchable is the complete
        // per-leg boundary on its own.
        throw new PluginInstallException(sprintf('Unsupported source URL scheme "%s".', $scheme));
    }

    /**
     * Refuse plugin names that contain path components or anything
     * outside the kebab-case alphabet the Manifest already validates
     * for. This is the second layer of defense for the filesystem
     * path component.
     *
     * @throws PluginInstallException
     */
    private function guardPluginName(string $name): void
    {
        if (!preg_match('/^phlix-plugin-[a-z0-9][a-z0-9-]*$/', $name)) {
            throw new PluginInstallException(sprintf(
                'Plugin name %s is not a safe directory component.',
                $name,
            ));
        }
        if (str_contains($name, '..') || str_contains($name, '/') || str_contains($name, '\\')) {
            throw new PluginInstallException(sprintf(
                'Plugin name %s contains forbidden path characters.',
                $name,
            ));
        }
    }

    /**
     * Download `$sourceUrl` and explode it into `$tempDir`.
     *
     * @param string|null $expectedSha256 Optional pinned artifact digest
     *        (SV-S1b); verified after download, before extraction.
     * @param int $depth           Stub-indirection hops already taken to reach
     *        this leg (phlix-server-plugins-001); bounds the recursion.
     * @param list<string> $visited Sources already fetched in this chain; a
     *        repeat is a cycle, refused before the re-fetch.
     * @param bool $catalogSourced Threaded from install() — a catalog-driven
     *        chain never lands on a local scheme (phlix-server-plugins-036).
     *
     * @throws PluginInstallException
     */
    private function fetchInto(
        string $sourceUrl,
        string $tempDir,
        ?string $expectedSha256 = null,
        int $depth = 0,
        array $visited = [],
        bool $catalogSourced = false,
    ): void {
        // phlix-server-plugins-001: every stub hop re-enters here, and both
        // chain bounds run BEFORE a single byte of this leg is requested.
        // The visited set turns a self-referential stub into a typed refusal
        // instead of unbounded recursion; the depth bound backstops chains
        // that mutate their URL to dodge the repeat check.
        if (in_array($sourceUrl, $visited, true)) {
            throw new PluginInstallException(sprintf(
                'Plugin stub fetch chain exceeded: source %s repeats an earlier fetch in the chain.',
                $sourceUrl,
            ));
        }
        if ($depth > self::MAX_STUB_FETCH_DEPTH) {
            throw new PluginInstallException(sprintf(
                'Plugin stub fetch chain exceeded: chain at source %s is deeper than the %d-hop bound.',
                $sourceUrl,
                self::MAX_STUB_FETCH_DEPTH,
            ));
        }
        $this->assertFetchable($sourceUrl, $catalogSourced);

        // PharData inspects the file extension to choose a codec, so we
        // need to preserve the source URL's suffix when staging the
        // download locally. Pre-compute the extension before fetching.
        $extension = '';
        if (preg_match('/\.zip$/i', $sourceUrl)) {
            $extension = '.zip';
        } elseif (preg_match('/\.tar\.gz$/i', $sourceUrl)) {
            $extension = '.tar.gz';
        } elseif (preg_match('/\.tgz$/i', $sourceUrl)) {
            $extension = '.tgz';
        } elseif (preg_match('/\.json$/i', $sourceUrl)) {
            $extension = '.json';
        }

        $localFile = $this->downloadToTemp($sourceUrl, $extension);

        try {
            // SECURITY (SV-S1b): a `.json` stub is an indirection, not the final
            // artifact — the pinned digest must be checked against the real
            // archive the stub points at, so defer verification to the recursive
            // fetch. Every other (terminal) artifact is verified here, BEFORE
            // any extraction touches the filesystem.
            if ($extension !== '.json') {
                $this->verifyArtifactDigest($localFile, $expectedSha256);
            }

            if ($extension === '.zip') {
                $this->extractZip($localFile, $tempDir);
                return;
            }
            if ($extension === '.tar.gz' || $extension === '.tgz') {
                $this->extractTarGz($localFile, $tempDir);
                return;
            }
            if ($extension === '.json') {
                $stub = (string) file_get_contents($localFile);
                /** @var mixed $decoded */
                $decoded = json_decode($stub, true);
                if (!is_array($decoded) || !isset($decoded['source']) || !is_string($decoded['source'])) {
                    throw new PluginInstallException(
                        'Stub plugin.json must contain a "source" field pointing at a tarball or zip.',
                    );
                }
                $stubSource = SourceUrlResolver::normalize($decoded['source']);
                $this->guardScheme($stubSource);
                // phlix-server-plugins-003: the hop recurses through the top of
                // this method, so the new target is cycle-, depth-, SSRF- and
                // root-checked per leg. A trusted stub is never a free pass for
                // wherever it points.
                $this->fetchInto(
                    $stubSource,
                    $tempDir,
                    $expectedSha256,
                    $depth + 1,
                    array_merge($visited, [$sourceUrl]),
                    $catalogSourced,
                );
                return;
            }

            throw new PluginInstallException(sprintf(
                'Unsupported plugin source extension for %s — expected .zip, .tar.gz, .tgz, or .json.',
                $sourceUrl,
            ));
        } finally {
            // S457: failure paths above may already have removed it (recorded warning).
            if (is_file($localFile)) {
                @unlink($localFile);
            }
        }
    }

    /**
     * Stream `$sourceUrl` into a temp file under the M-SRV-38 byte budget
     * ({@see self::MAX_PACKAGE_BYTES}) with the named fetch timeout. Returns
     * the local path.
     *
     * R20-02 (SSRF) governs every fetch leg: the response we ACT on must
     * itself be redirect-free ({@see self::assertNoRedirectResponses()}).
     * One controlled exception lives here, because every catalog/dev-channel
     * source in this estate is a GitHub archive URL and GitHub answers EVERY
     * `/archive/<ref>.<kind>` URL with a `302` hop to its canonical
     * `codeload.github.com` artifact location (measured at diagnosis: all
     * four shapes — HEAD, branch ref, tag ref, zip — answer 302 + a
     * `Location:` to codeload). The hop is taken exactly once, and only when
     * {@see self::vettedGitHubArtifactRedirect()} proves the response is a
     * single-3xx chain whose ONLY Location names the canonical codeload path
     * for the same owner/repo/kind. That is a deliberate RE-REQUEST of a
     * fully vetted destination, not the wrapper following hops blindly; the
     * hop leg then runs every gate a normal fetch runs, and it is terminal —
     * a 3xx on the hop leg is rejected (zero multi-hop). Without this the
     * owner-visible symptom is "installing theme plugins from the dev channel
     * fails with HTTP redirects are not allowed (received HTTP/1.1 302 ...)".
     *
     * @param string $sourceUrl Remote or local URL to download.
     * @param string $extension Optional suffix to preserve on the local
     *        file (e.g. `.tar.gz`) so downstream codec detection works.
     *
     * @throws PluginInstallException
     */
    private function downloadToTemp(string $sourceUrl, string $extension = ''): string
    {
        $localFile = tempnam(sys_get_temp_dir(), 'phlix_plugin_');
        if ($localFile === false) {
            throw new PluginInstallException('Cannot allocate temporary file for plugin download.');
        }

        if ($extension !== '') {
            $renamed = $localFile . $extension;
            if (!@rename($localFile, $renamed)) {
                @unlink($localFile);
                throw new PluginInstallException('Cannot rename temporary file for plugin download.');
            }
            $localFile = $renamed;
        }

        // R20-02 (SSRF): the 'http' options keep the wrapper from following
        // redirect hops the SsrfGuard never vetted; the full rationale and the
        // belt-and-suspenders chain rejection live in
        // {@see self::streamFetchOptions()} and
        // {@see self::assertNoRedirectResponses()}. The single controlled
        // exception — the vetted GitHub archive→codeload hop — is described
        // in {@see self::downloadToTemp()}'s docblock and executed below.
        $context = stream_context_create(self::streamFetchOptions());

        // M-SRV-38 (server__srphp M2): the artifact is STREAMED into the temp
        // file under a byte budget — never materialized as one giant PHP
        // string. The previous `file_get_contents()` + `file_put_contents()`
        // pair buffered a hostile host's entire body (twice: string, then
        // write) in a resident worker, and the digest gate could only reject
        // the content AFTER it was already resident. This is the estate's own
        // bounded-fetch idiom — the register's Exception 4 shape,
        // SsdpDiscovery::fetchOnceBounded(): open with a NAMED timeout, gate a
        // declared Content-Length before reading, pump at most
        // MAX_PACKAGE_BYTES + 1 so an oversized undeclared body is detectable
        // AND bounded, release the tempnam on every rejection (the tempnam
        // discipline the redirect path learned the hard way).
        // Pre-initialised so the magic variable is defined on non-HTTP
        // transports too; the HTTP wrapper overwrites it on open (house
        // precedent: Media/Metadata/ThemeMusic/StreamThemeMusicFetcher, and
        // the SsdpDiscovery fetchOnceBounded it mirrors).
        $http_response_header = [];

        // The URL actually being fetched, which is $sourceUrl until the ONE
        // vetted GitHub hop (if any) is taken. Every error below names this
        // var so an operator sees WHICH leg failed, and the existing
        // rejection messages keep their byte-exact shape (entry-leg fetches
        // are $sourceUrl, so their output is unchanged).
        $fetchUrl = $sourceUrl;

        // Leg 1 (entry) consults the hop predicate; the hop leg never does,
        // making it terminal: ANY 3xx on it is rejected. One iteration per
        // leg, so the whole download takes at most two requests.
        $mayHop = true;
        for (;;) {
            $handle = @fopen($fetchUrl, 'rb', false, $context);

            // The predicate runs BEFORE assertNoRedirectResponses() gets a
            // chance to kill a legitimate hop: it returns a target only for
            // the fully-vetted GitHub archive→codeload shape, and null for
            // everything else — a null return falls through to the UNCHANGED
            // rejection path, whose message stays byte-identical.
            if ($mayHop) {
                $hopUrl = $this->vettedGitHubArtifactRedirect($http_response_header, $fetchUrl);
                if ($hopUrl !== null) {
                    // phlix-server-plugins-003: shape-vetting the hop is not
                    // a substitute for re-running the SSRF guard ON it — the
                    // hop URL is a URL we fetch, so it passes
                    // SsrfGuard::assertPublicUrl() before the re-entered leg
                    // opens a single byte of socket.
                    $this->assertHopUrlPublic($hopUrl);
                    // Vetted hop: release THIS response handle, reset the
                    // chain ledger, and re-enter the same fetch sequence
                    // against the vetted target. No tempnam release here —
                    // the download continues, it just continues elsewhere.
                    if (is_resource($handle)) {
                        fclose($handle);
                    }
                    $http_response_header = [];
                    $fetchUrl = $hopUrl;
                    $mayHop = false;
                    continue;
                }
            }

            try {
                $this->assertNoRedirectResponses($http_response_header, $fetchUrl);
            } catch (PluginInstallException $e) {
                // REVIEW-FIX: the redirect rejection threw WITHOUT releasing
                // the tempnam above — every refused install left a 0-byte
                // /tmp/phlix_plugin_* file (the S439 zero-residue census caught
                // it the moment the e2e suite started taking this path).
                // Release the response handle too (M-SRV-38 opened one this
                // path never had), keep the exception byte-identical.
                if (is_resource($handle)) {
                    fclose($handle);
                }
                @unlink($localFile);
                throw $e;
            }

            if ($handle === false || $this->isHttpErrorStatus($this->terminalResponseStatus($http_response_header))) {
                if (is_resource($handle)) {
                    fclose($handle);
                }
                @unlink($localFile);
                throw new PluginInstallException(sprintf('Failed to fetch plugin source from %s.', $fetchUrl));
            }

            // Header pre-check: a DECLARED size over cap is refused before a
            // single body byte is pumped (the cheap refusal for well-formed
            // liars). `>` not `>=`: exactly AT cap is within the law.
            $declared = $this->declaredContentLength($http_response_header);
            if ($declared !== null && $declared > self::MAX_PACKAGE_BYTES) {
                fclose($handle);
                @unlink($localFile);
                throw new PluginInstallException(sprintf(
                    'Plugin source at %s declares %d bytes, which exceeds the %d-byte package size limit.',
                    $fetchUrl,
                    $declared,
                    self::MAX_PACKAGE_BYTES,
                ));
            }

            $out = @fopen($localFile, 'wb');
            if ($out === false) {
                fclose($handle);
                @unlink($localFile);
                throw new PluginInstallException(sprintf(
                    'Cannot write temporary file for plugin download of %s.',
                    $fetchUrl
                ));
            }

            $copied = @stream_copy_to_stream($handle, $out, self::MAX_PACKAGE_BYTES + 1);
            fclose($handle);
            fclose($out);

            if ($copied === false) {
                @unlink($localFile);
                throw new PluginInstallException(sprintf('Failed to fetch plugin source from %s.', $fetchUrl));
            }
            if ($copied > self::MAX_PACKAGE_BYTES) {
                // The pump read one byte PAST the budget and stopped — the body
                // is oversized (or lied by omission). The staged partial file
                // dies.
                @unlink($localFile);
                throw new PluginInstallException(sprintf(
                    'Plugin source at %s exceeds the %d-byte package size limit.',
                    $fetchUrl,
                    self::MAX_PACKAGE_BYTES,
                ));
            }

            return $localFile;
        }
    }

    /**
     * The ONE controlled exception to the R20-02 rejection, as a pure header
     * predicate: given the response chain PHP's HTTP wrapper surfaced for a
     * fetch of `$sourceUrl`, return the target of a vetted GitHub
     * archive→codeload hop, or null when the response must fall through to
     * the unchanged rejection path in {@see self::assertNoRedirectResponses()}.
     *
     * GitHub answers EVERY `https://github.com/{owner}/{repo}/archive/{ref}`
     * URL with a 302 hop to `https://codeload.github.com/{owner}/{repo}/`
     * `{tar.gz|zip}/...` (measured at diagnosis — the three ref shapes and
     * the zip form all answer 302, and codeload answers 200-direct). The
     * hop destination is vetted to the last byte of shape before it is ever
     * re-requested; ALL of the following must hold:
     *
     *  - `$sourceUrl` itself is `https`, on host `github.com` or
     *    `www.github.com`, with a path shaped exactly
     *    `/owner/repo/archive/<ref>.tar.gz` or `/owner/repo/archive/<ref>.zip`
     *    (owner/repo in the archive-character alphabet, so a foreign URL
     *    form — releases, raw, codeload-direct, any other host — never
     *    even reaches the hop logic).
     *  - The chain carries EXACTLY ONE HTTP status line and it is one of
     *    301/302/303/307/308 (chain length 1 — a multi-hop chain is not a
     *    canonical GitHub answer and is refused).
     *  - The headers carry EXACTLY ONE usable `Location` (a duplicate is
     *    ambiguous — refused). CR and LF are stripped from the raw value
     *    before parsing, the same response-splitting defense
     *    assertNoRedirectResponses() names.
     *  - The Location parses to scheme `https`, host EXACTLY
     *    `codeload.github.com` (case-insensitive host compare), with NO
     *    port, NO userinfo, NO query, NO fragment.
     *  - Its path is `/{owner}/{repo}/tar.gz/<ref>` when the entry asked
     *    for tar.gz, or `/{owner}/{repo}/zip/<ref>` when it asked for zip,
     *    with owner/repo matching the entry case-insensitively (GitHub's
     *    canonical Location preserves the entry's owner/repo bytes, so
     *    case-insensitive equality is the vetting, not a loosening) and a
     *    non-empty ref remainder.
     *
     * Deliberately NOT pre-rewriting the entry URL to codeload's raw alias:
     * those aliases can produce DIFFERENT bytes than the canonical
     * Location, and the catalog's artifactSha256 pins
     * ({@see \Phlix\Plugins\Catalog\CatalogEntry}) are computed over the
     * codeload tarball bytes GitHub's own hop names. Following GitHub's
     * canonical Location is what keeps digests matching; this method is
     * pure — it reads the surfaced chain and never touches the network.
     *
     * @param array<int, string> $responseHeaders The `$http_response_header`
     *        chain the wrapper surfaced for the fetch of `$sourceUrl`.
     * @param string             $sourceUrl       The URL that was requested.
     *
     * @return string|null The vetted hop target, or null (= not a vetted
     *         GitHub hop — fall through to the general rejection).
     */
    private function vettedGitHubArtifactRedirect(array $responseHeaders, string $sourceUrl): ?string
    {
        $entry = parse_url($sourceUrl);
        if (!is_array($entry)) {
            return null;
        }
        if (strtolower((string) ($entry['scheme'] ?? '')) !== 'https') {
            return null;
        }
        $entryHost = strtolower((string) ($entry['host'] ?? ''));
        if ($entryHost !== 'github.com' && $entryHost !== 'www.github.com') {
            return null;
        }
        $entryPath = (string) ($entry['path'] ?? '');
        if (
            preg_match(
                '~^/([A-Za-z0-9._-]+)/([A-Za-z0-9._-]+)/archive/(.+)\.(tar\.gz|zip)$~',
                $entryPath,
                $entryMatch,
            ) !== 1
        ) {
            return null;
        }
        $owner = $entryMatch[1];
        $repo = $entryMatch[2];
        $kind = $entryMatch[4];

        // Exactly one status line, and it is a redirect. The wrapper surfacing
        // two would mean it followed a hop itself (which streamFetchOptions()
        // exists to prevent) — that is not a vetted answer, it is the chain
        // shape the R20-02 law was written for.
        $statusLines = [];
        foreach ($responseHeaders as $headerLine) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})\b#', $headerLine, $statusMatch) === 1) {
                $statusLines[] = (int) $statusMatch[1];
            }
        }
        if (count($statusLines) !== 1) {
            return null;
        }
        if (!in_array($statusLines[0], [301, 302, 303, 307, 308], true)) {
            return null;
        }

        // Exactly one usable Location header value.
        $locations = [];
        foreach ($responseHeaders as $headerLine) {
            if (preg_match('#^Location:\s*(.*)$#i', $headerLine, $locationMatch) === 1) {
                $value = str_replace(["\r", "\n"], '', trim($locationMatch[1]));
                if ($value !== '') {
                    $locations[] = $value;
                }
            }
        }
        if (count($locations) !== 1) {
            return null;
        }

        $hop = parse_url($locations[0]);
        if (!is_array($hop)) {
            return null;
        }
        if (strtolower((string) ($hop['scheme'] ?? '')) !== 'https') {
            return null;
        }
        if (strtolower((string) ($hop['host'] ?? '')) !== 'codeload.github.com') {
            return null;
        }
        if (isset($hop['port']) || isset($hop['user']) || isset($hop['pass'])) {
            return null;
        }
        if (isset($hop['query']) || isset($hop['fragment'])) {
            return null;
        }
        $hopPath = (string) ($hop['path'] ?? '');
        $expectedPrefix = '/' . $owner . '/' . $repo . '/' . ($kind === 'zip' ? 'zip/' : 'tar.gz/');
        if (strlen($hopPath) <= strlen($expectedPrefix) || stripos($hopPath, $expectedPrefix) !== 0) {
            return null;
        }

        return $locations[0];
    }

    /**
     * phlix-server-plugins-003: the vetted GitHub archive→codeload hop is a
     * SECOND request this class issues itself, and R20-02's law is that EVERY
     * URL we fetch passes {@see SsrfGuard::assertPublicUrl()} — the entry leg
     * gets that re-check through {@see self::assertFetchable()} at the top of
     * fetchInto(), and the hop leg must not be the one leg that skips it.
     * Shape-vetting (https, pinned host literals, same owner/repo/kind)
     * narrows the target space but convicts nothing: a host that resolves
     * into internal space AT HOP TIME would otherwise be fetched with no
     * guard ever seeing the hop URL. Same refusal shape as
     * assertFetchable(): a typed installer exception naming the refused URL,
     * raised before the re-entered leg opens a socket.
     *
     * @throws PluginInstallException
     */
    private function assertHopUrlPublic(string $hopUrl): void
    {
        try {
            SsrfGuard::assertPublicUrl($hopUrl);
        } catch (\InvalidArgumentException $e) {
            throw new PluginInstallException(sprintf(
                'Refusing to fetch plugin source %s: %s',
                $hopUrl,
                $e->getMessage(),
            ), [], 0, $e);
        }
    }

    /**
     * Stream options for a remote artifact fetch, single-sourced so the shape
     * is pinnable without a live socket.
     *
     * R20-02 (SSRF): PHP's HTTP stream wrapper follows up to 20 redirects by
     * default, and every hop is fetched WITHOUT any re-check of the SsrfGuard
     * that gated the entry URL — a public host answering
     * 3xx -> http://169.254.169.254/... turns the installer into a blind
     * internal port-probe (the digest gate still guards artifact CONTENT,
     * but the request itself leaves the public-host jail). max_redirects=1
     * stops the wrapper at the first 3xx; ignore_errors=true lets the 3xx/
     * 4xx/5xx response surface for inspection instead of a bare false.
     * Belt-and-suspenders, assertNoRedirectResponses() rejects ANY 3xx seen
     * anywhere in the chain, so the wrapper's exact follow-count cannot
     * weaken the guarantee. The one lawful departure is NOT this option
     * loosening: the vetted GitHub archive→codeload hop
     * ({@see self::vettedGitHubArtifactRedirect()}) is a SECOND request this
     * class issues itself to a fully vetted destination that is ALSO re-run
     * through the SSRF guard ({@see self::assertHopUrlPublic()}) before the
     * re-entered leg opens a socket — the wrapper still
     * never follows anything. The 'http' section is inert for file:// and the
     * other schemes guardScheme() admits, so local installs are untouched.
     * M-SRV-38 adds the named 'timeout' ({@see self::FETCH_TIMEOUT_SECONDS}).
     * S-plugins-02 unions in the strict 'ssl' section from
     * {@see \Phlix\Common\Http\TlsStreamContext}: peer + name verification,
     * the vendor's self-signed acceptance dropped, and the operator's
     * PHLIX_CA_BUNDLE honored — the estate's single spelling, so both stream
     * legs this provider feeds (entry fetch and the vetted codeload hop) can
     * never dial on permissive context defaults.
     *
     * @return array{http: array{max_redirects: int, ignore_errors: bool, timeout: int, header: string},
     *                ssl: array<string, bool|string>}
     */
    private static function streamFetchOptions(): array
    {
        return [
            'http' => [
                'max_redirects' => 1,
                'ignore_errors' => true,
                'timeout' => self::FETCH_TIMEOUT_SECONDS,
                // phlix-server-plugins-007: the UA rides the ONE context both
                // legs share (entry fetch and the vetted codeload hop), read
                // from the single-source constant — never spelled inline.
                'header' => 'User-Agent: ' . self::USER_AGENT . "\r\n",
            ],
        ] + \Phlix\Common\Http\TlsStreamContext::verified();
    }

    /**
     * The terminal response's declared body size, or null when the transport
     * carried no parseable Content-Length (non-HTTP schemes, chunked bodies).
     * `$http_response_header` carries the whole fetch chain IN ORDER, so the
     * LAST match belongs to the terminal response — matching how
     * {@see self::terminalResponseStatus()} already reads the chain.
     *
     * @param array<int, string> $responseHeaders
     */
    private function declaredContentLength(array $responseHeaders): ?int
    {
        $declared = null;
        foreach ($responseHeaders as $headerLine) {
            if (preg_match('#^Content-Length:\s*(\d+)\s*$#i', $headerLine, $matches) === 1) {
                $declared = (int) $matches[1];
            }
        }

        return $declared;
    }

    /**
     * R20-02 — reject a fetch whose response chain contains ANY 3xx status.
     *
     * $http_response_header carries every status line seen, in order, so even
     * a wrapper that followed one hop before surfacing the chain cannot smuggle
     * a redirect past this gate. Non-HTTP fetches (file://) surface the empty
     * pre-initialised array (no status lines) and pass through untouched.
     *
     * The general law stands: every response we ACT on must itself be
     * redirect-free. The single exception is applied BEFORE this gate, not
     * inside it — {@see self::vettedGitHubArtifactRedirect()} recognises the
     * canonical GitHub archive→codeload hop and downloadToTemp() RE-REQUESTS
     * that vetted destination as a fresh leg, whose response this method then
     * judges unchanged (a 3xx on the hop leg throws right here). Callers that
     * let the predicate run first pass unrecognised chains through with the
     * byte-identical message; nothing in this method itself knows about hops.
     *
     * @param array<int, string> $responseHeaders
     *
     * @throws PluginInstallException
     */
    private function assertNoRedirectResponses(array $responseHeaders, string $sourceUrl): void
    {
        foreach ($responseHeaders as $headerLine) {
            if (preg_match('#^HTTP/\S+\s+(3\d\d)\b#', $headerLine) === 1) {
                throw new PluginInstallException(sprintf(
                    'Failed to fetch plugin source from %s: HTTP redirects are not allowed (received %s).',
                    $sourceUrl,
                    $headerLine,
                ));
            }
        }
    }

    /**
     * The status of the LAST response line in a fetch chain, or null when the
     * transport was not HTTP (the pre-initialised empty array — no status
     * lines to read).
     *
     * @param array<int, string> $responseHeaders
     */
    private function terminalResponseStatus(array $responseHeaders): ?int
    {
        $terminal = null;
        foreach ($responseHeaders as $headerLine) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})\b#', $headerLine, $matches) === 1) {
                $terminal = (int) $matches[1];
            }
        }

        return $terminal;
    }

    /**
     * True only for a parsed status of 400+; a null (non-HTTP transport)
     * status is not an error here — download failures surface as false bytes.
     */
    private function isHttpErrorStatus(?int $status): bool
    {
        return $status !== null && $status >= 400;
    }

    /**
     * Verify a freshly-downloaded artifact against its pinned sha256 (SV-S1b).
     *
     * Called BEFORE extraction so a tampered/substituted archive never touches
     * the install tree. A mismatch deletes the temp file and throws; a `null`
     * pin is a no-op (the loader's default-deny in {@see PluginLoader} decides
     * whether an un-pinned install is allowed at all).
     *
     * @param string      $localFile      Absolute path to the downloaded archive.
     * @param string|null $expectedSha256 Lowercase 64-hex pin, or `null`.
     *
     * @throws PluginInstallException On digest mismatch.
     */
    private function verifyArtifactDigest(string $localFile, ?string $expectedSha256): void
    {
        if ($expectedSha256 === null || $expectedSha256 === '') {
            return;
        }

        $expected = strtolower(trim($expectedSha256));
        $actual = hash_file('sha256', $localFile);
        if (!is_string($actual) || !hash_equals($expected, strtolower($actual))) {
            if (is_file($localFile)) {  // S457: unreadable digests can mean the file is already gone
                @unlink($localFile);
            }
            throw new PluginInstallException(sprintf(
                'Plugin artifact digest mismatch — refusing install (expected sha256 %s, got %s).',
                $expected,
                is_string($actual) ? strtolower($actual) : '<unreadable>',
            ));
        }
    }

    /**
     * Extract a zip archive into the target directory.
     *
     * SECURITY (S9, zip-slip): `ZipArchive::extractTo($dir)` honours the
     * literal entry names inside the archive, so an entry like `../evil`
     * or `/etc/cron.d/x` would be written OUTSIDE `$targetDir`. Unlike the
     * tar path (which uses PharData strict mode), the zip API has no such
     * guard, so we validate every entry name first and only extract the
     * explicit list of validated names. A single malicious entry aborts the
     * whole install, having written nothing.
     *
     * @throws PluginInstallException
     */
    private function extractZip(string $zipPath, string $targetDir): void
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new PluginInstallException('PHP zip extension is required to install zip plugin sources.');
        }
        $zip = new \ZipArchive();
        $opened = $zip->open($zipPath);
        if ($opened !== true) {
            throw new PluginInstallException(sprintf('Cannot open zip archive %s (code %d).', $zipPath, (int) $opened));
        }

        try {
            $names = $this->validateZipEntries($zip, $zipPath, $targetDir);
            if (!$zip->extractTo($targetDir, $names)) {
                throw new PluginInstallException(sprintf('Failed to extract zip archive %s.', $zipPath));
            }
        } finally {
            $zip->close();
        }

        $this->flattenSingleRoot($targetDir);
        $this->assertNoSymlinkedExtractions($targetDir, $zipPath);
    }

    /**
     * Validate every entry name in an open zip archive against zip-slip
     * (S9) and the extraction budget (phlix-server-plugins-023/025), and
     * return the explicit list of safe names to extract.
     *
     * An entry is rejected when its name is absolute, starts with a slash
     * or backslash, contains a backslash separator, or — once URL-decoded
     * to defeat encoded traversal — resolves (purely lexically, without
     * touching the filesystem) to a path that escapes `$targetDir` via
     * `..` segments. The summed DECLARED member sizes and the entry count
     * are checked against the extraction budget, and the destination
     * filesystem must be able to hold them, all before anything is written.
     * The first offending entry aborts the install.
     *
     * @return list<string> The validated entry names, in archive order.
     *
     * @throws PluginInstallException On any unsafe or over-budget archive.
     */
    private function validateZipEntries(\ZipArchive $zip, string $zipPath, string $targetDir): array
    {
        $names = [];
        $declaredBytes = 0;
        $entryLimit = $this->extractionBudget()['entries'];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if ($name === false) {
                throw new PluginInstallException(sprintf(
                    'Cannot read entry %d of zip archive %s.',
                    $i,
                    $zipPath,
                ));
            }
            $stat = $zip->statIndex($i);
            if (!is_array($stat)) {
                throw new PluginInstallException(sprintf(
                    'Cannot stat entry %d of zip archive %s.',
                    $i,
                    $zipPath,
                ));
            }
            $declaredBytes += (int) ($stat['size'] ?? 0);
            $this->assertSafeArchiveEntry($name, $zipPath, 'zip');
            $names[] = $name;
            if (count($names) > $entryLimit) {
                throw new PluginInstallException(sprintf(
                    'Refusing zip archive %s: %d entries exceed the %d-entry extraction limit.',
                    $zipPath,
                    count($names),
                    $entryLimit,
                ));
            }
        }
        $this->guardExtractionBudget('zip', $zipPath, $targetDir, count($names), $declaredBytes);
        return $names;
    }

    /**
     * Reject a single archive entry name that would escape the extraction
     * root (zip-slip / path-traversal). Pure lexical check — never touches
     * the filesystem — so it is safe to call before anything is written.
     * Used for zip entries and for tar member names read from headers.
     *
     * @throws PluginInstallException
     */
    private function assertSafeArchiveEntry(string $name, string $archivePath, string $kind = 'zip'): void
    {
        // Decode once so a single layer of percent-encoded traversal
        // (e.g. `%2e%2e%2fevil`) is caught.
        $decoded = rawurldecode($name);

        foreach ([$name, $decoded] as $candidate) {
            // Normalise separators so a backslash cannot smuggle traversal
            // past a forward-slash-only check.
            $normalised = str_replace('\\', '/', $candidate);

            // Absolute paths (POSIX `/foo`, Windows `C:\foo` / `C:/foo`).
            if (str_starts_with($normalised, '/') || preg_match('#^[A-Za-z]:#', $normalised) === 1) {
                throw new PluginInstallException(sprintf(
                    'Refusing %s archive %s: entry "%s" uses an absolute path.',
                    $kind,
                    $archivePath,
                    $name,
                ));
            }

            // Lexically resolve `.`/`..` segments and ensure we never climb
            // above the (virtual) extraction root.
            $depth = 0;
            foreach (explode('/', $normalised) as $segment) {
                if ($segment === '' || $segment === '.') {
                    continue;
                }
                if ($segment === '..') {
                    $depth--;
                    if ($depth < 0) {
                        throw new PluginInstallException(sprintf(
                            'Refusing %s archive %s: entry "%s" escapes the extraction directory.',
                            $kind,
                            $archivePath,
                            $name,
                        ));
                    }
                    continue;
                }
                $depth++;
            }
        }
    }

    /**
     * Stream the raw ustar member headers of a `.tar.gz` archive straight out
     * of the gzip inflate (gzopen/gzread on the ORIGINAL payload, pre-phar)
     * and convict, as the headers pass: every name that would escape the
     * extraction root (phlix-server-plugins-024, including names supplied by
     * GNU long-name 'L' and pax `path=` carriers), every non-regular member
     * (symlink/hardlink/device/fifo), and the entry-count + declared-size
     * budget (phlix-server-plugins-023/025).
     *
     * Budget enforcement binds DURING inflation, not after it: the scan
     * accumulates the running total of declared member bytes as each header
     * is read and refuses at the offending header, so a gzip bomb never gets
     * fully inflated, never reaches disk, and never touches PharData (which
     * would otherwise die inside its own inflate with no typed refusal).
     * Member bodies are read only to skip past them — the inflated bytes are
     * discarded, never materialised.
     *
     * This MUST read the raw headers, not the PharData member view: phar
     * silently rewrites `../evil.txt` and `/abs.txt` members into paths
     * inside the target (and hides the originals from public iteration) and
     * its `decompress()` re-emits link members as regular files, so the
     * sanitized views cannot judge what the archive actually carried.
     * Refusing the hostile archive outright — instead of installing a
     * silently-mangled package — is the typed refusal this lane owes.
     *
     * A stream that ends mid-member is NOT refused here: truncation is left
     * for PharData to fail loud on ('Failed to extract'), never laundered.
     *
     * @throws PluginInstallException
     */
    private function assertTarMembers(string $gzPath, string $targetDir): void
    {
        $gz = @gzopen($gzPath, 'rb');
        if ($gz === false) {
            throw new PluginInstallException(sprintf(
                'Cannot open tar.gz archive %s for member validation.',
                $gzPath,
            ));
        }

        $budget = $this->extractionBudget();
        $entryCount = 0;
        $declaredBytes = 0;
        $pendingName = null;
        $truncated = false;
        try {
            while (!$truncated) {
                $header = $this->readTarHeader($gz);
                if ($header === null) {
                    $truncated = true;
                    break; // stream ended mid-block: phar fails loud later
                }
                if ($header === '') {
                    break; // clean end-of-stream at a block boundary
                }
                if (strspn($header, "\0") === 512) {
                    break; // zero block = end-of-archive marker
                }

                $name = trim(substr($header, 0, 100), "\0 ");
                $prefix = trim(substr($header, 345, 155), "\0 ");
                if ($prefix !== '') {
                    $name = $prefix . '/' . $name;
                }
                $type = substr($header, 156, 1);

                $sizeField = trim(substr($header, 124, 12), "\0 ");
                if ($sizeField !== '' && !ctype_digit($sizeField)) {
                    // Phar rejects base-256 sizes at open; anything else
                    // non-octal is fail-loud here rather than silently zero.
                    throw new PluginInstallException(sprintf(
                        'Refusing tar archive %s: member "%s" uses an unsupported size encoding.',
                        $gzPath,
                        $name,
                    ));
                }
                $size = (int) octdec($sizeField === '' ? '0' : $sizeField);
                $blocks = (int) ceil($size / 512);

                // Metadata carriers are NOT skipped silently (r2 INFO):
                // 'L'/'K' bodies carry the real name of the member that
                // follows, and pax 'x'/'X' records can override it via
                // `path=`. Their bytes are inflated and counted against the
                // budget too, and the captured name is convicted before a
                // carrier-supplied member is trusted.
                if (in_array($type, ['x', 'X', 'L', 'K', 'V'], true)) {
                    $declaredBytes += $size;
                    if ($declaredBytes > $budget['bytes']) {
                        throw new PluginInstallException(sprintf(
                            'Refusing tar archive %s: members declare %d bytes, ' .
                            'exceeding the %d-byte extraction limit.',
                            $gzPath,
                            $declaredBytes,
                            $budget['bytes'],
                        ));
                    }
                    $body = $this->skipTarMember($gz, $blocks, $truncated);
                    if ($truncated) {
                        break;
                    }
                    if ($type === 'L' || $type === 'K') {
                        if ($body !== null) {
                            $pendingName = rtrim(rtrim($body, "\0"), "\r\n");
                        }
                    } elseif ($type === 'x' && $body !== null) {
                        foreach (explode("\n", $body) as $record) {
                            if (preg_match('/^[0-9]+ path=(.*)$/', $record, $match) === 1) {
                                $pendingName = $match[1];
                            }
                        }
                    }
                    continue;
                }

                if ($pendingName !== null) {
                    $name = $pendingName;
                    $pendingName = null;
                }

                $entryCount++;
                if ($entryCount > $budget['entries']) {
                    throw new PluginInstallException(sprintf(
                        'Refusing tar archive %s: %d entries exceed the %d-entry extraction limit.',
                        $gzPath,
                        $entryCount,
                        $budget['entries'],
                    ));
                }

                if ($type === '' || $type === "\0" || $type === '0' || $type === '7') {
                    $declaredBytes += $size;
                    if ($declaredBytes > $budget['bytes']) {
                        throw new PluginInstallException(sprintf(
                            'Refusing tar archive %s: members declare %d bytes, ' .
                            'exceeding the %d-byte extraction limit.',
                            $gzPath,
                            $declaredBytes,
                            $budget['bytes'],
                        ));
                    }
                    $this->assertSafeArchiveEntry($name, $gzPath, 'tar');
                } elseif ($type === '5') {
                    $this->assertSafeArchiveEntry($name, $gzPath, 'tar');
                } else {
                    // '1' hard link, '2' symlink, '3' char, '4' block,
                    // '6' fifo — no legitimate plugin package carries these,
                    // and every escape story around them starts here.
                    throw new PluginInstallException(sprintf(
                        'Refusing tar archive %s: member "%s" is a non-regular file (type "%s").',
                        $gzPath,
                        $name,
                        $type,
                    ));
                }

                $this->skipTarMember($gz, $blocks, $truncated);
            }
        } finally {
            gzclose($gz);
        }

        $this->guardExtractionBudget('tar', $gzPath, $targetDir, $entryCount, $declaredBytes);
    }

    /**
     * Read exactly `$length` bytes from a gz stream. Returns the block, ''
     * for a clean end-of-stream at a block boundary, or null when the stream
     * ended (or errored) mid-block — the caller treats null as truncation
     * and defers the loud failure to PharData.
     *
     * @param resource $gz
     */
    private function readTarHeader($gz, int $length = 512): ?string
    {
        $buffer = '';
        while (strlen($buffer) < $length) {
            $chunk = gzread($gz, $length - strlen($buffer));
            if ($chunk === false) {
                return null;
            }
            if ($chunk === '') {
                return $buffer === '' ? '' : null;
            }
            $buffer .= $chunk;
        }
        return $buffer;
    }

    /**
     * Stream past one member's data blocks, discarding the inflated bytes —
     * they are never materialised, so a within-budget archive costs only the
     * inflate bandwidth it already paid for, and an over-budget archive never
     * gets this far (the caller refused it at the header). Returns the
     * member body capped at 4096 bytes when it is a metadata carrier whose
     * contents the scan must interpret, '' when there is no body, and null
     * when the stream ended mid-body (truncation — set by reference).
     *
     * @param resource $gz
     */
    private function skipTarMember($gz, int $blocks, bool &$truncated): ?string
    {
        if ($blocks === 0) {
            return '';
        }
        $remaining = $blocks * 512;
        $capture = '';
        while ($remaining > 0) {
            $chunk = gzread($gz, min($remaining, 65536));
            if ($chunk === false || $chunk === '') {
                $truncated = true;
                return null;
            }
            $remaining -= strlen($chunk);
            if (strlen($capture) < 4096) {
                $capture .= $chunk;
            }
        }
        return $capture;
    }

    /**
     * Belt to the header scanner: after extraction, lstat every path under
     * `$targetDir` and refuse any symbolic link. Modern extractors neutralise
     * archive-borne links, but the install tree must never contain one that
     * a later component would read through (phlix-server-plugins-046 posture:
     * refuse, never silently sanitize).
     *
     * @throws PluginInstallException
     */
    private function assertNoSymlinkedExtractions(string $targetDir, string $archivePath): void
    {
        if (!is_dir($targetDir)) {
            return; // extractor wrote nothing (B6-style callers); nothing to sweep
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($targetDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );

        /** @var \SplFileInfo $item */
        foreach ($iterator as $item) {
            if ($item->isLink()) {
                throw new PluginInstallException(sprintf(
                    'Refusing archive %s: extraction produced a symlink at %s.',
                    $archivePath,
                    $item->getPathname(),
                ));
            }
        }
    }

    /**
     * Extract a `.tar.gz` archive into the target directory using
     * PHP's PharData wrapper.
     *
     * @throws PluginInstallException
     */
    private function extractTarGz(string $tarballPath, string $targetDir): void
    {
        if (!class_exists(\PharData::class)) {
            throw new PluginInstallException('PHP phar extension is required to install tar.gz plugin sources.');
        }

        // phlix-server-plugins-025 (free-disk floor): a gz stream says
        // nothing on disk about how far it will inflate, so before anything
        // is written demand a destination filesystem that could hold the
        // whole extraction budget outright. The byte/entry caps and the
        // member-name conviction bind DURING the streaming header scan
        // below, which runs BEFORE any PharData construction, decompression,
        // or extraction (phlix-server-plugins-023/-024, r2 ordering).
        $this->guardExtractionBudget(
            'tar',
            $tarballPath,
            $targetDir,
            0,
            $this->extractionBudget()['bytes'],
        );
        $this->assertTarMembers($tarballPath, $targetDir);

        // PharData::decompress() strips the .gz suffix and writes a sibling
        // file. For `.tar.gz` -> `.tar`; for `.tgz` -> `.tar`. Pre-compute the
        // sibling path so the `finally` can clean it up even when decompress(),
        // `new PharData($tarPath)`, or extractTo() throws (B6: the intermediate
        // `.tar` must never be left behind in the system temp dir).
        $tarPath = preg_replace('/\.(tar\.gz|tgz)$/i', '.tar', $tarballPath) ?? ($tarballPath . '.tar');
        $phar = null;
        $tar = null;
        try {
            $phar = new \PharData($tarballPath);
            $phar->decompress('.tar');
            // The streaming scan already validated the ORIGINAL payload
            // (phar's decompress() re-emits link members as regular files,
            // so its post-image is not a trustworthy judge of what the
            // archive carried); extraction of an archive that passed the
            // scan proceeds here.
            $tar = new \PharData($tarPath);
            $tar->extractTo($targetDir, null, true);
        } catch (\Throwable $e) {
            throw new PluginInstallException(
                sprintf('Failed to extract %s: %s', $tarballPath, $e->getMessage()),
                [],
                0,
                $e,
            );
        } finally {
            // Release the Phar handles before unlinking: PHP caches PharData by
            // filename, which can otherwise pin the `.tar` open and defeat the
            // unlink on some platforms (B6).
            unset($phar, $tar);
            if (is_file($tarPath)) {  // S457: a failed compress/move path may leave nothing behind
                @unlink($tarPath);
            }
        }

        $this->flattenSingleRoot($targetDir);
        $this->assertNoSymlinkedExtractions($targetDir, $tarballPath);
    }

    /**
     * Many GitHub tarballs unpack into a single `<repo>-<sha>/` root
     * directory. Detect that and lift its contents to the target dir
     * so `plugin.json` lives at the expected depth.
     */
    private function flattenSingleRoot(string $targetDir): void
    {
        $entries = array_values(array_filter(
            scandir($targetDir) ?: [],
            static fn (string $name): bool => $name !== '.' && $name !== '..',
        ));
        if (count($entries) !== 1) {
            return;
        }
        $singleEntry = $targetDir . DIRECTORY_SEPARATOR . $entries[0];
        if (!is_dir($singleEntry)) {
            return;
        }
        if (is_file($targetDir . DIRECTORY_SEPARATOR . 'plugin.json')) {
            return;
        }
        $this->moveContents($singleEntry, $targetDir);
        @rmdir($singleEntry);
    }

    /**
     * Move every immediate child of `$source` into `$destination`.
     */
    private function moveContents(string $source, string $destination): void
    {
        $children = scandir($source) ?: [];
        foreach ($children as $child) {
            if ($child === '.' || $child === '..') {
                continue;
            }
            $from = $source . DIRECTORY_SEPARATOR . $child;
            $to = $destination . DIRECTORY_SEPARATOR . $child;
            if (!@rename($from, $to)) {
                throw new PluginInstallException(sprintf(
                    'Cannot move extracted entry "%s" from %s to %s.',
                    $child,
                    $source,
                    $destination,
                ));
            }
        }
    }

    /**
     * Attempt an atomic, same-filesystem move of the staged plugin into place.
     *
     * Returns false (rather than throwing) when `rename()` cannot complete —
     * most commonly EXDEV, because the staging dir is on a different filesystem
     * (a tmpfs under systemd `PrivateTmp`) than the install volume — so the
     * caller can fall back to a recursive copy. Extracted as a seam so the
     * cross-device copy fallback is unit-testable.
     *
     * @return bool True on a successful atomic move; false to trigger the copy fallback.
     */
    protected function attemptAtomicMove(string $tempDir, string $destination): bool
    {
        return @rename($tempDir, $destination);
    }

    /**
     * Remove the staging directory of a failed install.
     *
     * Protected as a test seam (same idiom as {@see attemptAtomicMove()})
     * so failure-path tests can drive a throwing cleanup — realistic, since
     * the extraction path never normalizes stored archive modes and the
     * staging tree can hold entries this process cannot unlink. May throw;
     * the outer catch in install() wraps the call so such a throw never
     * displaces the staged-aside restore or the typed install error.
     *
     * @throws \Throwable From RecursiveDelete::remove() when an entry cannot be deleted.
     */
    protected function removeTempDirectory(string $tempDir): void
    {
        if (is_dir($tempDir)) {
            RecursiveDelete::remove($tempDir);
        }
    }

    /**
     * Bring a staged-aside plugin tree back into place after a failed
     * install (phlix-server-plugins-027). Best effort by necessity: when the
     * partial new tree cannot be cleared or the restore rename itself fails,
     * the previous copy survives under `$backup` and the stale-backup guard
     * in install() refuses the next install until a human inspects it. The
     * original install error still propagates from the caller.
     */
    private function restoreStagedAside(string $destination, string $backup): void
    {
        $obstacle = null;

        if (is_dir($destination)) {
            try {
                RecursiveDelete::remove($destination);
            } catch (\Throwable $e) {
                $obstacle = $e->getMessage();
            }
        }

        if ($obstacle === null && !@rename($backup, $destination)) {
            $obstacle = 'rename refused';
        }

        if ($obstacle !== null) {
            $this->logger()->error('failed to restore staged-aside plugin after install failure', [
                'plugin_directory' => $destination,
                'backup_directory' => $backup,
                'detail' => $obstacle,
            ]);
        }
    }

    /**
     * Remove the staged-aside backup after a successful install. A failure
     * here is NOT an install failure — the new tree has fully landed; the
     * leftover backup is logged, and the stale-backup guard refuses the next
     * install until it is inspected rather than silently clobbering it.
     */
    private function dropStagedAside(string $backup): void
    {
        try {
            RecursiveDelete::remove($backup);
        } catch (\Throwable $e) {
            $this->logger()->error('failed to remove staged-aside plugin backup after install', [
                'backup_directory' => $backup,
                'detail' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Test seam (same idiom as {@see attemptAtomicMove()}): the per-archive
     * extraction budget. Production returns the class constants; tests lower
     * the ceiling so a bomb arm is convicted with a small fixture instead of
     * minting 256 MiB of member bytes.
     *
     * @return array{bytes: int, entries: int}
     */
    protected function extractionBudget(): array
    {
        return [
            'bytes' => self::MAX_EXTRACTED_BYTES,
            'entries' => self::MAX_EXTRACTED_ENTRIES,
        ];
    }

    /**
     * Test seam: free bytes on the filesystem holding `$path`, or false when
     * the platform cannot answer. Wraps `disk_free_space()` so the
     * insufficient-/unmeasurable-space refusal is unit-testable without
     * filling a real disk. The underlying call yields float on volumes that
     * overflow the int conversion, hence the union.
     */
    protected function freeDiskSpace(string $path): int|float|false
    {
        return @disk_free_space($path);
    }

    /**
     * Refuse an archive whose members declare more content, or more entries,
     * than the extraction budget allows — or whose destination filesystem
     * cannot honestly hold the declared bytes plus a metadata margin
     * (phlix-server-plugins-023/025).
     *
     * The budget arithmetic uses the archive's own DECLARED sizes: the best
     * signal available before anything is written. A member that lies about
     * its size is still caught by the fetch cap and the post-extract sweep.
     *
     * @throws PluginInstallException
     */
    private function guardExtractionBudget(
        string $kind,
        string $archivePath,
        string $targetDir,
        int $entryCount,
        int $declaredBytes,
    ): void {
        $limits = $this->extractionBudget();
        if ($entryCount > $limits['entries']) {
            throw new PluginInstallException(sprintf(
                'Refusing %s archive %s: %d entries exceed the %d-entry extraction limit.',
                $kind,
                $archivePath,
                $entryCount,
                $limits['entries'],
            ));
        }
        if ($declaredBytes > $limits['bytes']) {
            throw new PluginInstallException(sprintf(
                'Refusing %s archive %s: members declare %d bytes, exceeding the %d-byte extraction limit.',
                $kind,
                $archivePath,
                $declaredBytes,
                $limits['bytes'],
            ));
        }

        // disk_free_space() wants a directory; B6-style callers may hand us a
        // not-yet-existing (or deliberately non-directory) target.
        $probe = is_dir($targetDir) ? $targetDir : dirname($targetDir);
        $free = $this->freeDiskSpace($probe);
        if ($free === false) {
            throw new PluginInstallException(sprintf(
                'Refusing %s archive %s: cannot determine free disk space on %s.',
                $kind,
                $archivePath,
                $probe,
            ));
        }
        $needed = $declaredBytes + self::EXTRACTION_FREE_MARGIN_BYTES;
        if ($free < $needed) {
            throw new PluginInstallException(sprintf(
                'Refusing %s archive %s: extraction needs %d free bytes on %s, only %d available.',
                $kind,
                $archivePath,
                $needed,
                $probe,
                (int) $free,
            ));
        }
    }

    /**
     * Copy `$source` into `$destination` recursively.
     *
     * Protected as a test seam (same idiom as {@see attemptAtomicMove()}) so
     * the placement-failure restore path of install() is unit-testable
     * without failing a real disk.
     *
     * @throws PluginInstallException On a symlinked source entry, or when a
     *         directory or file cannot be created/written.
     */
    protected function copyDirectory(string $source, string $destination): void
    {
        $source = rtrim($source, DIRECTORY_SEPARATOR);
        $destination = rtrim($destination, DIRECTORY_SEPARATOR);

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );

        /** @var \SplFileInfo $item */
        foreach ($iterator as $item) {
            // Refuse BEFORE any read: following a symlink here would copy the
            // link TARGET (e.g. /etc/passwd) into the plugin tree
            // (phlix-server-plugins-046 arms).
            if ($item->isLink()) {
                throw new PluginInstallException(sprintf(
                    'Refusing symlinked plugin source path %s.',
                    $item->getPathname(),
                ));
            }
            $sub = substr($item->getPathname(), strlen($source) + 1);
            $target = $destination . DIRECTORY_SEPARATOR . $sub;
            if ($item->isDir()) {
                if (!is_dir($target) && !@mkdir($target, 0750, true) && !is_dir($target)) {
                    throw new PluginInstallException(sprintf('Cannot create directory %s.', $target));
                }
            } else {
                $parent = dirname($target);
                if (!is_dir($parent) && !@mkdir($parent, 0750, true) && !is_dir($parent)) {
                    throw new PluginInstallException(sprintf('Cannot create directory %s.', $parent));
                }
                if (!@copy($item->getPathname(), $target)) {
                    throw new PluginInstallException(sprintf(
                        'Failed to copy %s to %s.',
                        $item->getPathname(),
                        $target,
                    ));
                }
            }
        }
    }

    /**
     * Create a fresh, isolated temporary directory.
     *
     * @throws PluginInstallException
     */
    private function createTempDir(): string
    {
        $base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'phlix_plugin_' . bin2hex(random_bytes(8));
        if (!@mkdir($base, 0700, true) && !is_dir($base)) {
            throw new PluginInstallException(sprintf('Cannot create temp directory %s.', $base));
        }
        return $base;
    }

    /**
     * Lazy-load the plugins-channel logger.
     */
    private function logger(): StructuredLogger
    {
        if ($this->logger === null) {
            $this->logger = LoggerFactory::get(LogChannels::PLUGINS);
        }
        return $this->logger;
    }
}
