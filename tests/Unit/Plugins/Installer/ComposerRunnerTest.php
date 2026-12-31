<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Installer;

use Phlix\Plugins\Installer\InstallExecutionSeat;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Plugins\Exception\PluginInstallException;
use Phlix\Plugins\Installer\ComposerRunner;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * ComposerRunner unit tests.
 *
 * S-server-plugins-23 (phlix-server-plugins-038): the install target is always
 * a PLUGIN DIRECTORY (`$this->pluginDir`) sitting one level under the install
 * root (`$this->tmpDir`), mirroring production's `var/plugins/<name>/`. The
 * shared COMPOSER_HOME now lands at root/.composer (`tmpDir/.composer`) — the
 * same path for every plugin under the root — so credential seeding and the
 * umask/mode assertions below all anchor there, and nothing escapes the
 * scratch tree during tests.
 */
final class ComposerRunnerTest extends TestCase
{
    private string $tmpDir = '';
    private string $pluginDir = '';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir() . '/phlix_composerrun_' . uniqid('', true);
        mkdir($this->tmpDir, 0775, true);
        $this->pluginDir = $this->tmpDir . '/plugin';
        mkdir($this->pluginDir, 0775, true);
    }

    #[\Override]
    protected function tearDown(): void
    {
        parent::tearDown();
        if (is_dir($this->tmpDir)) {
            @system('rm -rf ' . escapeshellarg($this->tmpDir));
        }
    }

    public function test_install_throws_when_composer_json_missing(): void
    {
        $runner = new ComposerRunner();

        $this->expectException(PluginInstallException::class);
        $this->expectExceptionMessage('missing composer.json');

        InstallExecutionSeat::runBlocking(fn () => $runner->install($this->pluginDir));
    }

    public function test_install_throws_when_composer_binary_unavailable(): void
    {
        file_put_contents($this->pluginDir . '/composer.json', '{}');

        // Point at a binary that surely does not exist on PATH so the
        // Process invocation fails immediately.
        $logger = $this->createMock(StructuredLogger::class);
        $runner = new ComposerRunner(
            timeoutSeconds: 5,
            composerBin: '/definitely/not/a/real/composer/binary',
            logger: $logger,
        );

        $this->expectException(PluginInstallException::class);
        InstallExecutionSeat::runBlocking(fn () => $runner->install($this->pluginDir));
    }

    #[Group('integration')]
    public function test_install_succeeds_on_minimal_composer_json(): void
    {
        if (trim((string) shell_exec('which composer 2>/dev/null')) === '') {
            $this->markTestSkipped(
                'composer binary not available on PATH - run in docker-compose for integration testing'
            );
        }
        file_put_contents(
            $this->pluginDir . '/composer.json',
            '{"name":"phlix/test-runner","autoload":{"psr-4":{"X\\\\":"src/"}}}',
        );
        mkdir($this->pluginDir . '/src', 0775, true);

        $logger = $this->createMock(StructuredLogger::class);
        $runner = new ComposerRunner(60, 'composer', $logger);
        InstallExecutionSeat::runBlocking(fn () => $runner->install($this->pluginDir));

        $this->assertFileExists($this->pluginDir . '/vendor/autoload.php');
    }

    public function test_install_throws_and_logs_when_composer_exits_non_zero(): void
    {
        file_put_contents($this->pluginDir . '/composer.json', '{}');

        // Build a tiny fake composer script that always exits 7 and
        // writes a known string to stderr — exercises the !isSuccessful()
        // branch in the runner without depending on a real composer.
        $fake = $this->tmpDir . '/fake-composer.sh';
        file_put_contents(
            $fake,
            "#!/usr/bin/env bash\n"
            . "echo 'composer-fake-stdout'\n"
            . "echo 'composer-fake-error' 1>&2\n"
            . "exit 7\n"
        );
        chmod($fake, 0755);

        // The fake exits 7 for BOTH `install` and the `dump-autoload` fallback,
        // so the runner exhausts the fallback and surfaces the install error.
        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects($this->once())
            ->method('error')
            ->with(
                'composer install + dump-autoload both failed',
                $this->callback(static function ($ctx): bool {
                    return is_array($ctx)
                        && ($ctx['install_exit'] ?? null) === 7
                        && is_string($ctx['install_stderr'] ?? null)
                        && str_contains((string) $ctx['install_stderr'], 'composer-fake-error');
                })
            );

        $runner = new ComposerRunner(30, $fake, $logger);

        $this->expectException(PluginInstallException::class);
        $this->expectExceptionMessageMatches('/composer install failed.*exit 7/');
        InstallExecutionSeat::runBlocking(fn () => $runner->install($this->pluginDir));
    }

    public function test_install_falls_back_to_dump_autoload_when_install_fails(): void
    {
        file_put_contents($this->pluginDir . '/composer.json', '{}');

        // A fake composer that FAILS `install` (exit 7) but SUCCEEDS for any
        // other subcommand (e.g. `dump-autoload`). Mirrors a token-less host
        // that can't fetch a vcs dep but can still generate the autoloader.
        $fake = $this->tmpDir . '/fallback-composer.sh';
        file_put_contents(
            $fake,
            "#!/usr/bin/env bash\n"
            . "if [ \"\$1\" = 'install' ]; then echo 'could not authenticate' 1>&2; exit 7; fi\n"
            . "exit 0\n"
        );
        chmod($fake, 0755);

        $logger = $this->createMock(StructuredLogger::class);
        // The install failure is a WARNING (not fatal); the fallback's success
        // is logged via info. No `error` is expected.
        $logger->expects($this->never())->method('error');

        $runner = new ComposerRunner(30, $fake, $logger);
        // No exception: the dump-autoload fallback installed the plugin.
        InstallExecutionSeat::runBlocking(fn () => $runner->install($this->pluginDir));
        $this->assertFileExists($this->pluginDir . '/composer.json');
    }

    public function test_install_times_out_and_logs_when_timeout_exceeded(): void
    {
        file_put_contents($this->pluginDir . '/composer.json', '{}');

        // Fake "composer" that just sleeps far longer than our timeout.
        $fake = $this->tmpDir . '/slow-composer.sh';
        file_put_contents(
            $fake,
            "#!/usr/bin/env bash\nsleep 30\n"
        );
        chmod($fake, 0755);

        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects($this->once())
            ->method('error')
            ->with(
                'composer timed out',
                $this->callback(static function ($ctx): bool {
                    return is_array($ctx)
                        && ($ctx['timeout'] ?? null) === 1
                        && is_string($ctx['plugin_dir'] ?? null);
                })
            );

        $runner = new ComposerRunner(1, $fake, $logger);

        try {
            InstallExecutionSeat::runBlocking(fn () => $runner->install($this->pluginDir));
            $this->fail('Expected PluginInstallException due to timeout');
        } catch (PluginInstallException $e) {
            $this->assertStringContainsString('timed out', $e->getMessage());
            $this->assertNotNull($e->getPrevious());
        }
    }

    public function test_install_arg_vector_contains_no_scripts_and_no_plugins(): void
    {
        // SV-S1b (RCE kill-switch): the `composer install` invocation MUST pass
        // --no-scripts AND --no-plugins so a malicious plugin's composer.json
        // scripts/plugins never execute as the server user. We capture the real
        // argv via a fake composer that records its arguments to a file.
        file_put_contents($this->pluginDir . '/composer.json', '{}');
        $argLog = $this->tmpDir . '/install-args.txt';

        $fake = $this->tmpDir . '/capture-composer.sh';
        file_put_contents(
            $fake,
            "#!/usr/bin/env bash\n"
            . 'echo "$@" >> ' . escapeshellarg($argLog) . "\n"
            . "exit 0\n"
        );
        chmod($fake, 0755);

        $logger = $this->createMock(StructuredLogger::class);
        $runner = new ComposerRunner(30, $fake, $logger);
        InstallExecutionSeat::runBlocking(fn () => $runner->install($this->pluginDir));

        $args = (string) file_get_contents($argLog);
        $this->assertStringContainsString('install', $args);
        $this->assertStringContainsString('--no-scripts', $args);
        $this->assertStringContainsString('--no-plugins', $args);
    }

    public function test_dump_autoload_fallback_arg_vector_contains_no_scripts_and_no_plugins(): void
    {
        // The dump-autoload fallback path (taken when `install` fails) must also
        // pass --no-scripts AND --no-plugins.
        file_put_contents($this->pluginDir . '/composer.json', '{}');
        $argLog = $this->tmpDir . '/dump-args.txt';

        // Fail `install` (exit 7), record + succeed for everything else (the
        // dump-autoload fallback), so we can inspect the fallback's argv.
        $fake = $this->tmpDir . '/capture-fallback-composer.sh';
        file_put_contents(
            $fake,
            "#!/usr/bin/env bash\n"
            . "if [ \"\$1\" = 'install' ]; then echo 'boom' 1>&2; exit 7; fi\n"
            . 'echo "$@" >> ' . escapeshellarg($argLog) . "\n"
            . "exit 0\n"
        );
        chmod($fake, 0755);

        $logger = $this->createMock(StructuredLogger::class);
        $runner = new ComposerRunner(30, $fake, $logger);
        InstallExecutionSeat::runBlocking(fn () => $runner->install($this->pluginDir));

        $args = (string) file_get_contents($argLog);
        $this->assertStringContainsString('dump-autoload', $args);
        $this->assertStringContainsString('--no-scripts', $args);
        $this->assertStringContainsString('--no-plugins', $args);
    }

    public function test_install_logs_info_on_success_path(): void
    {
        file_put_contents($this->pluginDir . '/composer.json', '{}');

        // Fake composer that succeeds quickly.
        $fake = $this->tmpDir . '/ok-composer.sh';
        file_put_contents(
            $fake,
            "#!/usr/bin/env bash\necho 'all-good'\nexit 0\n"
        );
        chmod($fake, 0755);

        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects($this->once())
            ->method('info')
            ->with('composer install completed', $this->isType('array'));

        $runner = new ComposerRunner(30, $fake, $logger);
        InstallExecutionSeat::runBlocking(fn () => $runner->install($this->pluginDir));
        $this->assertFileExists($this->pluginDir . '/composer.json');
    }

    private function okComposer(): string
    {
        $fake = $this->tmpDir . '/ok-composer.sh';
        file_put_contents($fake, "#!/usr/bin/env bash\nexit 0\n");
        chmod($fake, 0755);
        return $fake;
    }

    public function test_install_forces_no_api_on_github_vcs_repositories(): void
    {
        // A GitHub vcs repo without no-api is the exact shape that makes a
        // token-less host hit the API rate limit + SSH fallback. The runner
        // must rewrite it to no-api:true before invoking composer.
        file_put_contents(
            $this->pluginDir . '/composer.json',
            (string) json_encode([
                'name' => 'phlix/test',
                'repositories' => [
                    ['type' => 'vcs', 'url' => 'https://github.com/detain/phlix-shared.git'],
                ],
            ], JSON_PRETTY_PRINT),
        );

        $runner = new ComposerRunner(30, $this->okComposer(), $this->createMock(StructuredLogger::class));
        InstallExecutionSeat::runBlocking(fn () => $runner->install($this->pluginDir));

        /** @var array{repositories: array<int, array<string, mixed>>} $data */
        $data = json_decode((string) file_get_contents($this->pluginDir . '/composer.json'), true);
        $this->assertTrue($data['repositories'][0]['no-api']);
    }

    public function test_install_leaves_non_github_and_non_vcs_repositories_untouched(): void
    {
        file_put_contents(
            $this->pluginDir . '/composer.json',
            (string) json_encode([
                'name' => 'phlix/test',
                'repositories' => [
                    ['type' => 'vcs', 'url' => 'https://gitlab.example.com/foo/bar.git'],
                    ['type' => 'path', 'url' => '../local-pkg'],
                ],
            ], JSON_PRETTY_PRINT),
        );

        $runner = new ComposerRunner(30, $this->okComposer(), $this->createMock(StructuredLogger::class));
        InstallExecutionSeat::runBlocking(fn () => $runner->install($this->pluginDir));

        /** @var array{repositories: array<int, array<string, mixed>>} $data */
        $data = json_decode((string) file_get_contents($this->pluginDir . '/composer.json'), true);
        $this->assertArrayNotHasKey('no-api', $data['repositories'][0]);
        $this->assertArrayNotHasKey('no-api', $data['repositories'][1]);
    }

    public function test_install_warns_loudly_on_malformed_composer_json(): void
    {
        // S-plugins-006 (phlix-server-plugins-010): the no-api hardening pass
        // used to silent-return on json_decode failure, so a plugin shipped
        // with a malformed composer.json lost its hardening with no trace
        // anywhere. It must now log a WARNING naming the offending plugin
        // file — and must NOT dump the malformed body into the log.
        $canary = 'SECRET-MALFORMED-BODY-CANARY';
        file_put_contents(
            $this->pluginDir . '/composer.json',
            '{"name":"phlix/test","repositories":[' . $canary,
        );

        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with(
                'composer: composer.json is malformed — skipping no-api hardening',
                $this->callback(static function ($ctx) use ($canary): bool {
                    if (!is_array($ctx)) {
                        return false;
                    }
                    // Identifies the offending plugin by its composer.json path...
                    $path = $ctx['composer_json'] ?? null;
                    if (!is_string($path) || !str_contains($path, 'composer.json')) {
                        return false;
                    }
                    // ...and carries the decode error as the reason...
                    $err = $ctx['json_error'] ?? null;
                    if (!is_string($err) || $err === '') {
                        return false;
                    }
                    // ...but never dumps the malformed body itself.
                    foreach ($ctx as $value) {
                        if (is_string($value) && str_contains($value, $canary)) {
                            return false;
                        }
                    }
                    return true;
                })
            );

        $runner = new ComposerRunner(30, $this->okComposer(), $logger);
        InstallExecutionSeat::runBlocking(fn () => $runner->install($this->pluginDir));

        // Defensive-skip semantics unchanged: the file is left untouched.
        $this->assertStringContainsString(
            $canary,
            (string) file_get_contents($this->pluginDir . '/composer.json'),
        );
    }

    public function test_install_does_not_warn_on_valid_composer_json(): void
    {
        // Positive control for S-plugins-006: the warning is a malformed-json
        // signal only — a VALID composer.json (here one carrying a github vcs
        // repo the pass rewrites) must produce no warning record at all.
        file_put_contents(
            $this->pluginDir . '/composer.json',
            (string) json_encode([
                'name' => 'phlix/test',
                'repositories' => [
                    ['type' => 'vcs', 'url' => 'https://github.com/detain/phlix-shared.git'],
                ],
            ], JSON_PRETTY_PRINT),
        );

        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects($this->never())->method('warning');

        $runner = new ComposerRunner(30, $this->okComposer(), $logger);
        InstallExecutionSeat::runBlocking(fn () => $runner->install($this->pluginDir));

        // The hardening pass still did its job (not merely "no warning").
        /** @var array{repositories: array<int, array<string, mixed>>} $data */
        $data = json_decode((string) file_get_contents($this->pluginDir . '/composer.json'), true);
        $this->assertTrue($data['repositories'][0]['no-api']);
    }

    public function test_install_seeds_github_https_protocol_config(): void
    {
        file_put_contents($this->pluginDir . '/composer.json', '{}');

        $runner = new ComposerRunner(30, $this->okComposer(), $this->createMock(StructuredLogger::class));
        InstallExecutionSeat::runBlocking(fn () => $runner->install($this->pluginDir));

        $cfgFile = $this->tmpDir . '/.composer/config.json';
        $this->assertFileExists($cfgFile);
        /** @var array{config: array{github-protocols: array<int, string>}} $cfg */
        $cfg = json_decode((string) file_get_contents($cfgFile), true);
        $this->assertSame(['https'], $cfg['config']['github-protocols']);
    }

    public function test_install_writes_auth_json_when_github_token_present(): void
    {
        file_put_contents($this->pluginDir . '/composer.json', '{}');

        putenv('PHLIX_GITHUB_TOKEN=ghp_testtoken123');
        try {
            $runner = new ComposerRunner(30, $this->okComposer(), $this->createMock(StructuredLogger::class));
            InstallExecutionSeat::runBlocking(fn () => $runner->install($this->pluginDir));

            $authFile = $this->tmpDir . '/.composer/auth.json';
            $this->assertFileExists($authFile);
            /** @var array{github-oauth: array{'github.com': string}} $auth */
            $auth = json_decode((string) file_get_contents($authFile), true);
            $this->assertSame('ghp_testtoken123', $auth['github-oauth']['github.com']);
        } finally {
            putenv('PHLIX_GITHUB_TOKEN');
        }
    }

    // ------------------------------------------------------------------
    // S-server-plugins-23 (phlix-server-plugins-038): credential hygiene.
    // ------------------------------------------------------------------

    /**
     * The created auth.json must be 0600 AT THE FIRST BYTE: under a permissive
     * process umask (022) the code's internal umask(077) seal fixes the mode
     * on `fopen('x')` creation while the file is still empty, so no token byte
     * ever exists at a group/world-readable mode. The old file_put_contents +
     * chmod-after order failed exactly this probe (file landed 0644, sealed
     * only afterwards).
     */
    public function test_auth_json_is_sealed_0600_under_permissive_umask(): void
    {
        file_put_contents($this->pluginDir . '/composer.json', '{}');

        $previousUmask = umask(0o022);
        putenv('PHLIX_GITHUB_TOKEN=ghp_umaskprobe');
        try {
            $runner = new ComposerRunner(30, $this->okComposer(), $this->createMock(StructuredLogger::class));
            InstallExecutionSeat::runBlocking(fn () => $runner->install($this->pluginDir));

            $authFile = $this->tmpDir . '/.composer/auth.json';
            $this->assertFileExists($authFile);
            $this->assertSame(0600, fileperms($authFile) & 0777, 'auth.json must be owner-only at rest');
            // And the bytes did land (sealing must not lose the payload).
            /** @var array{github-oauth: array{'github.com': string}} $auth */
            $auth = json_decode((string) file_get_contents($authFile), true);
            $this->assertSame('ghp_umaskprobe', $auth['github-oauth']['github.com']);
        } finally {
            umask($previousUmask);
            putenv('PHLIX_GITHUB_TOKEN');
        }
    }

    /**
     * One shared COMPOSER_HOME per install root: two plugin installs under the
     * same root must seed a single auth.json at root/.composer — never a
     * token replica inside each plugin directory.
     */
    public function test_composer_home_is_shared_once_per_install_root(): void
    {
        $pluginA = $this->tmpDir . '/plugin-a';
        $pluginB = $this->tmpDir . '/plugin-b';
        mkdir($pluginA, 0775, true);
        mkdir($pluginB, 0775, true);
        file_put_contents($pluginA . '/composer.json', '{}');
        file_put_contents($pluginB . '/composer.json', '{}');

        putenv('PHLIX_GITHUB_TOKEN=ghp_sharedhome');
        try {
            $runner = new ComposerRunner(30, $this->okComposer(), $this->createMock(StructuredLogger::class));
            InstallExecutionSeat::runBlocking(fn () => $runner->install($pluginA));
            InstallExecutionSeat::runBlocking(fn () => $runner->install($pluginB));

            $sharedAuth = $this->tmpDir . '/.composer/auth.json';
            $this->assertFileExists($sharedAuth);
            // Exactly one token copy in the whole tree, at the shared home.
            $found = [];
            $walk = static function (string $dir) use (&$found, &$walk): void {
                foreach (scandir($dir) ?: [] as $entry) {
                    if ($entry === '.' || $entry === '..') {
                        continue;
                    }
                    $path = $dir . '/' . $entry;
                    if (is_dir($path)) {
                        $walk($path);
                    } elseif ($entry === 'auth.json') {
                        $found[] = $path;
                    }
                }
            };
            $walk($this->tmpDir);
            $this->assertSame([$sharedAuth], $found, 'every install must share one auth.json, not replicate it');

            // The per-plugin legacy locations must not be created any more.
            $this->assertFileDoesNotExist($pluginA . '/.composer');
            $this->assertFileDoesNotExist($pluginB . '/.composer');
        } finally {
            putenv('PHLIX_GITHUB_TOKEN');
        }
    }

    /**
     * A pre-existing auth.json at a lax mode (e.g. laid down by the old
     * sequence, or touched by an operator) is tightened to 0600 BEFORE the
     * rewrite, and ends up sealed with the fresh token.
     */
    public function test_preexisting_lax_auth_json_is_tightened_and_rewritten(): void
    {
        file_put_contents($this->pluginDir . '/composer.json', '{}');

        $home = $this->tmpDir . '/.composer';
        mkdir($home, 0775, true);
        $authFile = $home . '/auth.json';
        file_put_contents($authFile, (string) json_encode(['github-oauth' => ['github.com' => 'ghp_stale']]) . "\n");
        chmod($authFile, 0644); // deliberately lax, as the old bug left it
        $this->assertSame(0644, fileperms($authFile) & 0777);

        putenv('PHLIX_GITHUB_TOKEN=ghp_rotated');
        try {
            $runner = new ComposerRunner(30, $this->okComposer(), $this->createMock(StructuredLogger::class));
            InstallExecutionSeat::runBlocking(fn () => $runner->install($this->pluginDir));

            $this->assertSame(0600, fileperms($authFile) & 0777, 'lax leftover must be sealed on rewrite');
            /** @var array{github-oauth: array{'github.com': string}} $auth */
            $auth = json_decode((string) file_get_contents($authFile), true);
            $this->assertSame('ghp_rotated', $auth['github-oauth']['github.com']);
        } finally {
            putenv('PHLIX_GITHUB_TOKEN');
        }
    }
}
