<?php

/**
 * Phlix media server component: Installer.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Plugins\Installer;

use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Plugins\Exception\PluginInstallException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Wraps the per-plugin `composer install --no-dev --no-interaction`
 * shell-out used by {@see HttpInstaller} after the source has been
 * extracted into `var/plugins/<name>/`.
 *
 * Every plugin MUST ship a `composer.json` — that is how each plugin
 * gets its own isolated `vendor/` tree (no global vendor pollution).
 * The runner refuses to proceed when `composer.json` is missing.
 *
 * Composer is invoked via {@see Process}; stdout/stderr is captured
 * and logged on the `plugins` channel for postmortem. The default
 * timeout is 120 seconds, override via the
 * `PHLIX_PLUGINS_COMPOSER_TIMEOUT` env var or constructor argument.
 *
 * @package Phlix\Plugins\Installer
 * @since 0.10.0
 */
class ComposerRunner
{
    /**
     * Default timeout in seconds applied to the composer subprocess.
     */
    public const DEFAULT_TIMEOUT_SECONDS = 120;

    /**
     * Default composer binary path. The runner looks for this exact
     * filename on `$PATH` via {@see Process}; if the operator has
     * composer aliased or installed as a phar, set the `composer_bin`
     * constructor argument.
     */
    public const DEFAULT_COMPOSER_BIN = 'composer';

    /**
     * @param int          $timeoutSeconds Hard cap on composer execution time.
     * @param string       $composerBin    Composer binary name or absolute path.
     * @param StructuredLogger|null $logger Optional logger; lazy-loaded on first use.
     */
    public function __construct(
        private readonly int $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
        private readonly string $composerBin = self::DEFAULT_COMPOSER_BIN,
        private ?StructuredLogger $logger = null,
    ) {
    }

    /**
     * Run `composer install --no-dev --no-interaction --no-progress`
     * inside the given plugin directory.
     *
     * @param string $pluginDir Absolute path to a plugin source root.
     *
     * @throws PluginInstallException When `composer.json` is missing or
     *         composer exits non-zero / times out.
     *
     * @since 0.10.0
     */
    public function install(string $pluginDir): void
    {
        // S-server-plugins-06: a 120-second blocking Symfony Process leg. It
        // belongs to a marked install seat only (worker drain / CLI / wrapped
        // test); on an HTTP worker it starves every other request. The same
        // guard sits at HttpInstaller::install() for the download leg.
        // {@see InstallExecutionSeat}.
        InstallExecutionSeat::assertBlockingSeat('ComposerRunner::install');

        $composerJson = $pluginDir . DIRECTORY_SEPARATOR . 'composer.json';
        if (!is_file($composerJson)) {
            throw new PluginInstallException(sprintf(
                'Plugin at %s is missing composer.json — every plugin must be a Composer project.',
                $pluginDir,
            ));
        }

        // Composer needs a writable HOME for its config + cache. The server
        // user's real $HOME/.cache is read-only under the systemd sandbox
        // (ProtectSystem=strict / ProtectHome), so point COMPOSER_HOME +
        // COMPOSER_CACHE_DIR at a writable dir beside the plugins. HOME is
        // pointed there too so any git/ssh subprocess never reaches into the
        // daemon user's real (often absent, root-owned) ~/.ssh.
        //
        // S-server-plugins-23 (phlix-server-plugins-038): the home is ONE
        // `.composer` dir at the install root (dirname($pluginDir), i.e.
        // `var/plugins/.composer`) shared by every plugin install, instead of
        // a per-plugin copy. That means one cache and — the point — a single
        // auth.json holding the GitHub token rather than a token replica in
        // every installed plugin directory.
        //
        // CLEANUP IMPLICATION (documented per the plan): the home now lives
        // OUTSIDE `var/plugins/<name>/`, so deleting a plugin's own directory
        // no longer purges its cache or the shared auth.json. Token material
        // persists in the install-root home until the home itself is removed
        // (or the token is rotated — every install rewrites the file in place
        // at 0600). An uninstall path that wants to scrub credentials must
        // remove the shared home; removing per-plugin `.composer` leftovers
        // (which old installs still have) is not sufficient.
        $composerHome = dirname($pluginDir) . DIRECTORY_SEPARATOR . '.composer';
        @mkdir($composerHome . DIRECTORY_SEPARATOR . 'cache', 0700, true);
        $env = [
            'HOME' => $composerHome,
            'COMPOSER_HOME' => $composerHome,
            'COMPOSER_CACHE_DIR' => $composerHome . DIRECTORY_SEPARATOR . 'cache',
            'COMPOSER_NO_INTERACTION' => '1',
        ];

        // First-party deps (e.g. detain/phlix-shared) are declared via a GitHub
        // `vcs` repository. A resident, token-less host cannot install them:
        // composer hits the anonymous GitHub API rate limit ("Could not
        // authenticate against github.com"), then falls back to an SSH source
        // clone (git@github.com:…) that fails because the daemon user has no
        // writable ~/.ssh (Host key verification failed). Fix both, offline-safe:
        //  (1) force `no-api` on GitHub vcs repos so composer git-clones the repo
        //      over HTTPS directly — no API call, no rate limit, no SSH; and
        //  (2) seed COMPOSER_HOME with github-protocols=https plus an auth.json
        //      when a token is present (raises the API limit / unlocks private).
        $this->seedComposerHome($composerHome);
        $this->forceHttpsGithubVcs($composerJson);

        // SECURITY (S1 — RCE kill-switch): `--no-scripts` AND `--no-plugins`
        // stop any `composer.json` `scripts` hook (post-install-cmd, …) or
        // third-party composer plugin shipped inside the fetched plugin from
        // executing arbitrary code as the resident server user. Plugins ship
        // runtime code only and have no legitimate install-time script need.
        $install = $this->runComposer(
            ['install', '--no-dev', '--no-interaction', '--no-progress', '--no-ansi', '--no-scripts', '--no-plugins'],
            $pluginDir,
            $env,
        );

        if ($install->isSuccessful()) {
            $this->logger()->info('composer install completed', ['plugin_dir' => $pluginDir]);
            return;
        }

        // `composer install` failed — almost always because a required package
        // (e.g. detain/phlix-shared, declared via a github vcs repository) can't
        // be fetched: a token-less host hits the GitHub API rate limit ("Could
        // not authenticate against github.com"), or the box is offline. Those
        // shared packages are PROVIDED BY THE HOST at runtime, so fall back to
        // generating just the plugin's OWN autoloader — no network needed. The
        // plugin's classes load and host-provided deps (phlix-shared, PSR)
        // resolve against the already-registered host autoloader.
        $this->logger()->warning('composer install failed; falling back to dump-autoload', [
            'plugin_dir' => $pluginDir,
            'exit_code' => $install->getExitCode(),
            'stderr' => trim($install->getErrorOutput()),
        ]);

        // Same RCE kill-switch on the fallback: dump-autoload must never run
        // the plugin's scripts/plugins either.
        $dump = $this->runComposer(
            ['dump-autoload', '--no-dev', '--no-interaction', '--no-ansi', '--no-scripts', '--no-plugins'],
            $pluginDir,
            $env,
        );

        if ($dump->isSuccessful()) {
            $this->logger()->info('composer dump-autoload completed (install fallback)', [
                'plugin_dir' => $pluginDir,
            ]);
            return;
        }

        // Both failed — surface the original install error (the meaningful one).
        $this->logger()->error('composer install + dump-autoload both failed', [
            'plugin_dir' => $pluginDir,
            'install_exit' => $install->getExitCode(),
            'install_stderr' => trim($install->getErrorOutput()),
            'dump_stderr' => trim($dump->getErrorOutput()),
        ]);
        throw new PluginInstallException(sprintf(
            'composer install failed for %s (exit %d): %s',
            $pluginDir,
            (int) $install->getExitCode(),
            trim($install->getErrorOutput()) ?: trim($install->getOutput()),
        ));
    }

    /**
     * Run composer with the given args in $pluginDir, returning the finished
     * Process (success or failure). Only a hard timeout throws.
     *
     * @param list<string>         $args Composer arguments (after the binary).
     * @param array<string,string> $env  Extra environment, merged over the parent.
     *
     * @throws PluginInstallException On timeout.
     */
    private function runComposer(array $args, string $pluginDir, array $env): Process
    {
        $process = new Process(
            array_merge([$this->composerBin], $args),
            $pluginDir,
            $env,
        );
        $process->setTimeout((float) $this->timeoutSeconds);

        try {
            $process->run();
        } catch (ProcessTimedOutException $e) {
            $this->logger()->error('composer timed out', [
                'plugin_dir' => $pluginDir,
                'timeout' => $this->timeoutSeconds,
                'args' => $args,
            ]);
            throw new PluginInstallException(
                sprintf('composer timed out after %d seconds for %s.', $this->timeoutSeconds, $pluginDir),
                [],
                0,
                $e,
            );
        }

        return $process;
    }

    /**
     * Patch the plugin's composer.json so every GitHub `vcs` repository is
     * fetched with `no-api: true`. Composer then git-clones the repo over the
     * declared HTTPS url instead of calling the (anonymously rate-limited)
     * GitHub API and falling back to an SSH clone the daemon user cannot do.
     *
     * Idempotent and defensive: malformed JSON, a missing `repositories` key,
     * non-array/non-vcs entries, and non-GitHub urls are all left untouched —
     * malformed JSON additionally logs a WARNING naming the offending file
     * (phlix-server-plugins-010) so the skipped hardening pass is visible in
     * plugins.log instead of silent. Only writes the file when something
     * actually changed.
     *
     * @param string $composerJsonPath Absolute path to the plugin composer.json.
     */
    private function forceHttpsGithubVcs(string $composerJsonPath): void
    {
        $raw = @file_get_contents($composerJsonPath);
        if ($raw === false) {
            return;
        }

        /** @var mixed $data */
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            // S-plugins-006 (phlix-server-plugins-010): this branch used to
            // silent-return, so a plugin shipped with malformed composer.json
            // lost its no-api hardening with no trace anywhere. Warn loudly:
            // the path identifies the offending plugin (var/plugins/<name>/
            // composer.json); the raw body is deliberately NOT dumped.
            $this->logger()->warning('composer: composer.json is malformed — skipping no-api hardening', [
                'composer_json' => $composerJsonPath,
                'json_error' => json_last_error_msg(),
            ]);
            return;
        }
        $repositories = $data['repositories'] ?? null;
        if (!is_array($repositories)) {
            return;
        }

        $changed = false;
        foreach ($repositories as $key => $repo) {
            if (!is_array($repo)) {
                continue;
            }
            $url = $repo['url'] ?? null;
            if (
                ($repo['type'] ?? null) === 'vcs'
                && is_string($url)
                && str_contains($url, 'github.com')
                && ($repo['no-api'] ?? null) !== true
            ) {
                $repo['no-api'] = true;
                $repositories[$key] = $repo;
                $changed = true;
            }
        }

        if (!$changed) {
            return;
        }

        $data['repositories'] = $repositories;
        $encoded = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            return;
        }
        @file_put_contents($composerJsonPath, $encoded . "\n");
        $this->logger()->info('composer: forced no-api on github vcs repositories', [
            'composer_json' => $composerJsonPath,
        ]);
    }

    /**
     * Seed COMPOSER_HOME with a config.json that prefers HTTPS for GitHub source
     * clones (belt-and-suspenders against an SSH fallback), and — when a GitHub
     * token is present in the environment — an auth.json so the API is
     * authenticated (5000/hr instead of 60/hr, and private repos unlocked).
     *
     * S-server-plugins-23 (phlix-server-plugins-038) — credential hygiene:
     * a fresh auth.json is created with `fopen(..., 'x')` under a temporary
     * `umask(077)`, which fixes the mode at 0600 while the file is still
     * empty — the first token byte never exists at a group/world-readable
     * mode. A pre-existing file is sealed with `chmod(0600)` BEFORE the
     * `fopen(..., 'w')` rewrite (which also tightens files laid down by the
     * old buggy sequence). The old `file_put_contents` + `chmod` order wrote
     * the secret at the process umask (e.g. 0644 under umask 022) and only
     * sealed the mode afterwards, leaving a group/world-readable window on
     * every install. If the mode cannot be sealed the token is refused
     * (composer still works unauthenticated) and no secret is exposed.
     *
     * @param string $composerHome Writable COMPOSER_HOME directory.
     */
    private function seedComposerHome(string $composerHome): void
    {
        $configPath = $composerHome . DIRECTORY_SEPARATOR . 'config.json';
        if (!is_file($configPath)) {
            @file_put_contents(
                $configPath,
                json_encode(
                    ['config' => ['github-protocols' => ['https']]],
                    JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
                ) . "\n",
            );
        }

        $token = $this->discoverGithubToken();
        if ($token === null) {
            return;
        }
        $payload = json_encode(
            ['github-oauth' => ['github.com' => $token]],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
        ) . "\n";

        $authPath = $composerHome . DIRECTORY_SEPARATOR . 'auth.json';
        if (!is_file($authPath)) {
            // Atomic seal: umask(077) fixes the creation mode at 0600 while
            // the file is still EMPTY, so the first byte never exists at a
            // lax mode. (Chosen over handle-based fchmod, which some builds
            // do not expose; `fopen('x')` under the seal refuses existing
            // paths — including symlinks — so there is nothing to leak into.)
            // Process-wide window is microseconds, and installs run only in
            // a blocking seat (InstallExecutionSeat), never mid-request.
            $umask = umask(0o077);
            try {
                $handle = @fopen($authPath, 'x');
            } finally {
                umask($umask);
            }
            if ($handle === false) {
                $this->logger()->warning('composer: cannot create auth.json — token not seeded', [
                    'auth_path' => $authPath,
                ]);
                return; // someone else owns the path — do not touch it
            }
        } else {
            // Pre-existing file: seal the mode FIRST, so the rewrite can never
            // expose token bytes at a lax mode (also tightens files laid down
            // by the old, buggy sequence). 'w' truncates only after this.
            if (!@chmod($authPath, 0600)) {
                $this->logger()->warning('composer: cannot seal auth.json to 0600 — token write refused', [
                    'auth_path' => $authPath,
                ]);
                return;
            }
            $handle = @fopen($authPath, 'w');
            if ($handle === false) {
                $this->logger()->warning('composer: cannot rewrite auth.json — token not seeded', [
                    'auth_path' => $authPath,
                ]);
                return;
            }
        }

        fwrite($handle, $payload);
        fclose($handle);
    }

    /**
     * Discover a GitHub token from the environment, in priority order. Returns
     * null when none is set (the token-less path stays fully functional).
     */
    private function discoverGithubToken(): ?string
    {
        foreach (['PHLIX_GITHUB_TOKEN', 'GITHUB_TOKEN', 'GH_TOKEN'] as $var) {
            $val = getenv($var);
            if (is_string($val) && trim($val) !== '') {
                return trim($val);
            }
        }
        return null;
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
