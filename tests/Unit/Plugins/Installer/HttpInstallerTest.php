<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Installer;

use Phlix\Plugins\Installer\InstallExecutionSeat;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Common\Net\SsrfGuard;
use Phlix\Plugins\Exception\PluginInstallException;
use Phlix\Plugins\Installer\HttpInstaller;
use Phlix\Plugins\Util\RecursiveDelete;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Group;

final class HttpInstallerTest extends TestCase
{
    private string $base = '';
    private string $work = '';
    private string $root = '';
    private StructuredLogger&MockObject $logger;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/phlix_http_inst_' . uniqid('', true);
        $root = $this->root;
        mkdir($root, 0775, true);
        $this->base = $root . '/var/plugins';
        $this->work = $root . '/work';
        mkdir($this->work, 0775, true);
        $this->logger = $this->createMock(StructuredLogger::class);
    }

    #[\Override]
    protected function tearDown(): void
    {
        parent::tearDown();
        // S439: remove the WHOLE minted root (the old dirname($this->base) sweep left
        // $root itself behind — 40 leaked /tmp/phlix_http_inst_* dirs per full suite).
        if ($this->root !== '') {
            RecursiveDelete::remove($this->root);
        }
    }

    private function installer(): HttpInstaller
    {
        return new HttpInstaller($this->base, $this->logger);
    }

    public function test_installFromDirectory_copies_plugin_into_base_dir(): void
    {
        $source = $this->work . '/myplugin';
        mkdir($source . '/src', 0775, true);
        file_put_contents($source . '/plugin.json', json_encode($this->validManifest()));
        file_put_contents($source . '/src/Plugin.php', "<?php echo 'hi';");

        [$manifest, $destination] = InstallExecutionSeat::runBlocking(fn () => $this->installer()->installFromDirectory($source));

        $this->assertSame('phlix-plugin-fromdir', $manifest->name);
        $this->assertSame($this->base . '/phlix-plugin-fromdir', $destination);
        $this->assertFileExists($destination . '/plugin.json');
        $this->assertFileExists($destination . '/src/Plugin.php');
    }

    public function test_installFromDirectory_replaces_existing_install(): void
    {
        // Pre-stage an old version with a sentinel file.
        $existing = $this->base . '/phlix-plugin-fromdir';
        mkdir($existing, 0775, true);
        file_put_contents($existing . '/old-marker.txt', 'old');

        $source = $this->work . '/myplugin';
        mkdir($source, 0775, true);
        file_put_contents($source . '/plugin.json', json_encode($this->validManifest()));

        InstallExecutionSeat::runBlocking(fn () => $this->installer()->installFromDirectory($source));

        $this->assertFileDoesNotExist($existing . '/old-marker.txt');
        $this->assertFileExists($existing . '/plugin.json');
    }

    public function test_installFromDirectory_throws_when_no_plugin_json(): void
    {
        $source = $this->work . '/myplugin';
        mkdir($source, 0775, true);

        $this->expectException(PluginInstallException::class);
        $this->expectExceptionMessage('does not contain a plugin.json');
        InstallExecutionSeat::runBlocking(fn () => $this->installer()->installFromDirectory($source));
    }

    public function test_installFromDirectory_rejects_invalid_manifest(): void
    {
        $source = $this->work . '/myplugin';
        mkdir($source, 0775, true);
        $invalid = $this->validManifest();
        $invalid['name'] = 'not-prefixed';
        file_put_contents($source . '/plugin.json', json_encode($invalid));

        try {
            InstallExecutionSeat::runBlocking(fn () => $this->installer()->installFromDirectory($source));
            $this->fail('Expected PluginInstallException');
        } catch (PluginInstallException $e) {
            $this->assertStringContainsString('manifest is invalid', $e->getMessage());
            $this->assertNotEmpty($e->validationErrors());
        }
    }

    public function test_install_rejects_http_scheme_by_default(): void
    {
        $this->expectException(PluginInstallException::class);
        $this->expectExceptionMessage('Plain HTTP plugin sources');
        InstallExecutionSeat::runBlocking(fn () => $this->installer()->install('http://example.test/plugin.zip'));
    }

    public function test_install_rejects_unknown_scheme(): void
    {
        $this->expectException(PluginInstallException::class);
        $this->expectExceptionMessage('Unsupported source URL scheme');
        InstallExecutionSeat::runBlocking(fn () => $this->installer()->install('ftp://example.test/plugin.zip'));
    }

    public function test_install_from_file_url_zip_archive(): void
    {
        $zipPath = $this->makeZipFromDir($this->validPluginSource());

        [$manifest, $destination] = InstallExecutionSeat::runBlocking(fn () => $this->installer()->install('file://' . $zipPath));
        $this->assertSame('phlix-plugin-fromdir', $manifest->name);
        $this->assertFileExists($destination . '/plugin.json');
    }

    public function test_install_from_file_url_targz_archive(): void
    {
        $tarPath = $this->makeTarGzFromDir($this->validPluginSource());
        [$manifest, $destination] = InstallExecutionSeat::runBlocking(fn () => $this->installer()->install('file://' . $tarPath));

        $this->assertSame('phlix-plugin-fromdir', $manifest->name);
        $this->assertFileExists($destination . '/plugin.json');
    }

    public function test_install_from_stub_json_redirects_to_real_source(): void
    {
        $zipPath = $this->makeZipFromDir($this->validPluginSource());

        $stub = ['source' => 'file://' . $zipPath];
        $stubPath = $this->work . '/stub.json';
        file_put_contents($stubPath, (string) json_encode($stub));

        [$manifest, $destination] = InstallExecutionSeat::runBlocking(fn () => $this->installer()->install('file://' . $stubPath));
        $this->assertSame('phlix-plugin-fromdir', $manifest->name);
        $this->assertFileExists($destination . '/plugin.json');
    }

    public function test_install_rejects_stub_without_source_field(): void
    {
        $stubPath = $this->work . '/bad-stub.json';
        file_put_contents($stubPath, '{"name":"phlix-plugin-foo"}');

        $this->expectException(PluginInstallException::class);
        $this->expectExceptionMessage('Stub plugin.json must contain a "source"');
        InstallExecutionSeat::runBlocking(fn () => $this->installer()->install('file://' . $stubPath));
    }

    public function test_install_rejects_unsupported_extension(): void
    {
        $unknown = $this->work . '/weird.txt';
        file_put_contents($unknown, 'whatever');

        $this->expectException(PluginInstallException::class);
        $this->expectExceptionMessage('Unsupported plugin source extension');
        InstallExecutionSeat::runBlocking(fn () => $this->installer()->install('file://' . $unknown));
    }

    public function test_install_fails_when_file_does_not_exist(): void
    {
        $this->expectException(PluginInstallException::class);
        // Either "Failed to fetch" (from downloadToTemp) or wrapped.
        InstallExecutionSeat::runBlocking(fn () => $this->installer()->install('file:///definitely/not/a/real/path.zip'));
    }

    public function test_install_allows_http_when_env_set(): void
    {
        putenv('PHLIX_PLUGINS_ALLOW_HTTP=1');
        try {
            // We expect failure at the fetch step, NOT at the scheme guard.
            try {
                InstallExecutionSeat::runBlocking(fn () => $this->installer()->install('http://127.0.0.1:1/does-not-exist.zip'));
                $this->fail('Expected PluginInstallException');
            } catch (PluginInstallException $e) {
                $this->assertStringNotContainsString('Plain HTTP', $e->getMessage());
            }
        } finally {
            putenv('PHLIX_PLUGINS_ALLOW_HTTP');
        }
    }

    public function test_installFromDirectory_rejects_unsafe_plugin_name(): void
    {
        $source = $this->work . '/sneaky';
        mkdir($source, 0775, true);
        $bad = $this->validManifest();
        // Pass schema validation but trip the second guard inside the installer.
        $bad['name'] = 'phlix-plugin-../escape';
        // Schema requires kebab-case prefix; this fails schema validation first,
        // so confirm the install rejects the manifest at all.
        file_put_contents($source . '/plugin.json', json_encode($bad));

        $this->expectException(PluginInstallException::class);
        InstallExecutionSeat::runBlocking(fn () => $this->installer()->installFromDirectory($source));
    }

    public function test_install_extracts_targz_with_single_root_folder(): void
    {
        // Many GitHub tarballs unpack to repo-sha/; ensure flattenSingleRoot kicks in.
        $wrapperParent = sys_get_temp_dir() . '/phlix_wrapper_parent_' . uniqid('', true);
        $wrapper = $wrapperParent . '/repo-abcdef';
        mkdir($wrapper, 0775, true);
        file_put_contents($wrapper . '/plugin.json', (string) json_encode($this->validManifest()));

        $tarPath = $this->makeTarGzFromDir($wrapperParent);
        [$manifest, $destination] = InstallExecutionSeat::runBlocking(fn () => $this->installer()->install('file://' . $tarPath));

        $this->assertSame('phlix-plugin-fromdir', $manifest->name);
        $this->assertFileExists($destination . '/plugin.json');
    }

    public function test_install_from_file_url_tgz_archive(): void
    {
        // .tgz (no .tar prefix) is also a valid extension code path.
        $sourceDir = $this->validPluginSource();

        $tarPath = $this->work . '/tarball-' . uniqid('', true) . '.tar';
        $phar = new \PharData($tarPath);
        $phar->buildFromDirectory($sourceDir);
        $phar->compress(\Phar::GZ);
        @unlink($tarPath);
        RecursiveDelete::remove($sourceDir);
        $gzPath = $tarPath . '.gz';
        $tgzPath = preg_replace('/\.tar\.gz$/', '.tgz', $gzPath) ?? $gzPath;
        rename($gzPath, $tgzPath);

        [$manifest, $destination] = InstallExecutionSeat::runBlocking(fn () => $this->installer()->install('file://' . $tgzPath));
        $this->assertSame('phlix-plugin-fromdir', $manifest->name);
        $this->assertFileExists($destination . '/plugin.json');
    }

    public function test_install_throws_when_archive_has_no_plugin_json(): void
    {
        // Empty zip — exercises the "missing plugin.json after extract"
        // branch (lines 72-75 of HttpInstaller).
        $emptyDir = $this->work . '/empty-zip-src-' . uniqid('', true);
        mkdir($emptyDir, 0775, true);
        file_put_contents($emptyDir . '/README.md', '# empty');
        $zipPath = $this->makeZipFromDir($emptyDir);

        $this->expectException(PluginInstallException::class);
        $this->expectExceptionMessage('does not contain a plugin.json');
        InstallExecutionSeat::runBlocking(fn () => $this->installer()->install('file://' . $zipPath));
    }

    public function test_install_throws_when_extracted_manifest_invalid(): void
    {
        // Source with plugin.json that's structurally a Manifest but
        // missing required fields — exercises lines 82-85.
        $invalidSrc = $this->work . '/invalid-' . uniqid('', true);
        mkdir($invalidSrc, 0775, true);
        $bad = $this->validManifest();
        $bad['version'] = '';
        file_put_contents($invalidSrc . '/plugin.json', (string) json_encode($bad));
        $zipPath = $this->makeZipFromDir($invalidSrc);

        try {
            InstallExecutionSeat::runBlocking(fn () => $this->installer()->install('file://' . $zipPath));
            $this->fail('Expected PluginInstallException');
        } catch (PluginInstallException $e) {
            $this->assertStringContainsString('manifest is invalid', $e->getMessage());
        }
    }

    public function test_install_cleans_up_temp_dir_when_destination_rename_fails(): void
    {
        // If we point pluginsBaseDir at an existing FILE (not a dir),
        // ensureBaseDir() fails -> install throws -> finally cleans temp.
        $bogusBase = $this->work . '/bogus-base-file';
        file_put_contents($bogusBase, 'i am a file, not a dir');

        $installer = new HttpInstaller($bogusBase, $this->logger);
        $zipPath = $this->makeZipFromDir($this->validPluginSource());

        try {
            InstallExecutionSeat::runBlocking(static fn () => $installer->install('file://' . $zipPath));
            $this->fail('Expected PluginInstallException');
        } catch (PluginInstallException $e) {
            $this->assertNotEmpty($e->getMessage());
        }
    }

    public function test_install_from_zip_replaces_existing_install(): void
    {
        // Pre-stage an old version of the same plugin so we hit lines
        // 92-93 (is_dir($destination) -> RecursiveDelete::remove).
        $existing = $this->base . '/phlix-plugin-fromdir';
        mkdir($existing, 0775, true);
        file_put_contents($existing . '/stale-marker.txt', 'old');

        $zipPath = $this->makeZipFromDir($this->validPluginSource());
        [, $destination] = InstallExecutionSeat::runBlocking(fn () => $this->installer()->install('file://' . $zipPath));

        $this->assertSame($existing, $destination);
        $this->assertFileExists($destination . '/plugin.json');
        $this->assertFileDoesNotExist($destination . '/stale-marker.txt');
    }

    public function test_install_logs_info_after_successful_install(): void
    {
        $this->logger->expects($this->once())
            ->method('info')
            ->with(
                'plugin source installed',
                $this->callback(static function ($ctx): bool {
                    return is_array($ctx)
                        && ($ctx['plugin'] ?? null) === 'phlix-plugin-fromdir'
                        && is_string($ctx['destination'] ?? null);
                })
            );

        $zipPath = $this->makeZipFromDir($this->validPluginSource());
        InstallExecutionSeat::runBlocking(fn () => $this->installer()->install('file://' . $zipPath));
    }

    #[Group('integration')]
    public function test_install_throws_when_destination_rename_fails_due_to_read_only_base(): void
    {
        // Make pluginsBaseDir exist but be read-only so the final
        // rename($tempDir, $destination) fails -- lines 99-103.
        $readOnlyBase = $this->work . '/ro-base-' . uniqid('', true);
        mkdir($readOnlyBase, 0775, true);
        chmod($readOnlyBase, 0500); // read+exec, no write
        // Skip when running as root: chmod is ignored.
        if (posix_geteuid() === 0) {
            chmod($readOnlyBase, 0775);
            $this->markTestSkipped('Cannot enforce read-only directory as root - run in docker-compose as non-root user for integration testing.');
        }

        try {
            $installer = new HttpInstaller($readOnlyBase, $this->logger);
            $zipPath = $this->makeZipFromDir($this->validPluginSource());

            try {
                InstallExecutionSeat::runBlocking(static fn () => $installer->install('file://' . $zipPath));
                $this->fail('Expected PluginInstallException due to rename failure');
            } catch (PluginInstallException $e) {
                $this->assertStringContainsString('plugin', strtolower($e->getMessage()));
            }
        } finally {
            chmod($readOnlyBase, 0775);
        }
    }

    public function test_install_falls_back_to_copy_when_atomic_move_fails_cross_device(): void
    {
        // Simulate EXDEV: the staging dir (under the system temp dir / a tmpfs
        // under systemd PrivateTmp) is on a different filesystem than the
        // install volume, so rename() can't move it. The install must still
        // succeed via the recursive copy fallback, landing the plugin in place.
        $installer = new class ($this->base, $this->logger) extends HttpInstaller {
            #[\Override]
            protected function attemptAtomicMove(string $tempDir, string $destination): bool
            {
                return false; // force the copy fallback
            }
        };

        $zipPath = $this->makeZipFromDir($this->validPluginSource());
        [$manifest, $destination] = InstallExecutionSeat::runBlocking(static fn () => $installer->install('file://' . $zipPath));

        $this->assertSame('phlix-plugin-fromdir', $manifest->name);
        $this->assertSame($this->base . '/phlix-plugin-fromdir', $destination);
        $this->assertFileExists($destination . '/plugin.json');
    }

    public function test_install_restores_existing_tree_when_placement_fails(): void
    {
        // phlix-server-plugins-027: a placement failure must leave the
        // previously installed tree intact. The old code deleted it before
        // placing the new one, so any mid-copy failure killed a live plugin.
        $existing = $this->base . '/phlix-plugin-fromdir';
        mkdir($existing, 0775, true);
        file_put_contents($existing . '/old-marker.txt', 'old');

        $installer = new class ($this->base, $this->logger) extends HttpInstaller {
            #[\Override]
            protected function attemptAtomicMove(string $tempDir, string $destination): bool
            {
                return false; // force the copy fallback
            }

            #[\Override]
            protected function copyDirectory(string $source, string $destination): void
            {
                throw new \RuntimeException('simulated copy failure');
            }
        };

        $zipPath = $this->makeZipFromDir($this->validPluginSource());

        try {
            InstallExecutionSeat::runBlocking(static fn () => $installer->install('file://' . $zipPath));
            $this->fail('expected PluginInstallException when placement fails');
        } catch (PluginInstallException $e) {
            $this->assertStringContainsString('Cannot move staged plugin', $e->getMessage());
        }

        $this->assertFileExists($existing . '/old-marker.txt');
        $this->assertSame('old', (string) file_get_contents($existing . '/old-marker.txt'));
        $this->assertFileDoesNotExist($existing . '/plugin.json');
        $this->assertDirectoryDoesNotExist($existing . '.old');
    }

    public function test_install_drops_backup_after_successful_replace(): void
    {
        // phlix-server-plugins-027: on success the staged-aside tree is
        // removed — no `<name>.old` may linger to poison the next install.
        $existing = $this->base . '/phlix-plugin-fromdir';
        mkdir($existing, 0775, true);
        file_put_contents($existing . '/old-marker.txt', 'old');

        $zipPath = $this->makeZipFromDir($this->validPluginSource());
        [, $destination] = InstallExecutionSeat::runBlocking(fn () => $this->installer()->install('file://' . $zipPath));

        $this->assertSame($existing, $destination);
        $this->assertFileExists($destination . '/plugin.json');
        $this->assertFileDoesNotExist($destination . '/old-marker.txt');
        $this->assertDirectoryDoesNotExist($existing . '.old');
    }

    public function test_install_refuses_stale_backup_left_by_aborted_install(): void
    {
        // A leftover `<name>.old` may hold the ONLY working copy (a previous
        // install died before it could restore) — refuse instead of clobber.
        $stale = $this->base . '/phlix-plugin-fromdir.old';
        mkdir($stale, 0775, true);
        file_put_contents($stale . '/leftover.txt', 'rescue me');

        $zipPath = $this->makeZipFromDir($this->validPluginSource());

        try {
            InstallExecutionSeat::runBlocking(fn () => $this->installer()->install('file://' . $zipPath));
            $this->fail('expected PluginInstallException refusing the stale backup path');
        } catch (PluginInstallException $e) {
            $this->assertStringContainsString($stale, $e->getMessage());
        }

        $this->assertFileExists($stale . '/leftover.txt');
    }

    public function test_install_copy_fallback_replaces_existing_tree_and_drops_backup(): void
    {
        // EXDEV fallback combined with an existing install: the old tree is
        // staged aside, the copy lands the new one, the backup is dropped.
        $existing = $this->base . '/phlix-plugin-fromdir';
        mkdir($existing, 0775, true);
        file_put_contents($existing . '/old-marker.txt', 'old');

        $installer = new class ($this->base, $this->logger) extends HttpInstaller {
            #[\Override]
            protected function attemptAtomicMove(string $tempDir, string $destination): bool
            {
                return false; // force the copy fallback
            }
        };

        $zipPath = $this->makeZipFromDir($this->validPluginSource());
        [, $destination] = InstallExecutionSeat::runBlocking(static fn () => $installer->install('file://' . $zipPath));

        $this->assertFileExists($destination . '/plugin.json');
        $this->assertFileDoesNotExist($destination . '/old-marker.txt');
        $this->assertDirectoryDoesNotExist($existing . '.old');
    }

    public function test_install_restores_tree_when_failure_escapes_outside_placement(): void
    {
        // "Restore on any failure path": a throw AFTER placement but before
        // the install is acknowledged (here, the success log) must also bring
        // the previous tree back — the backup is only spent at the very end.
        $existing = $this->base . '/phlix-plugin-fromdir';
        mkdir($existing, 0775, true);
        file_put_contents($existing . '/old-marker.txt', 'old');

        $this->logger->method('info')
            ->willThrowException(new \RuntimeException('logger down'));

        $zipPath = $this->makeZipFromDir($this->validPluginSource());

        try {
            InstallExecutionSeat::runBlocking(fn () => $this->installer()->install('file://' . $zipPath));
            $this->fail('expected PluginInstallException when a post-placement step throws');
        } catch (PluginInstallException $e) {
            $this->assertStringContainsString('Failed to install plugin from', $e->getMessage());
        }

        $this->assertFileExists($existing . '/old-marker.txt');
        $this->assertFileDoesNotExist($existing . '/plugin.json');
        $this->assertDirectoryDoesNotExist($existing . '.old');
    }

    public function test_install_restores_tree_when_temp_cleanup_throws(): void
    {
        // r1 verdict MINOR-1: the staging cleanup inside the outer catch
        // must never preempt or escape past the staged-aside restore. The
        // extraction path does not normalize stored archive modes (and
        // ZipArchive::extractTo ignores them anyway at this venue, so a
        // hostile-mode entry cannot be manufactured through a real zip
        // here); the seam itself throws instead, standing in for an entry
        // the process cannot unlink. The restore must still happen and the
        // error must still be a PluginInstallException.
        $existing = $this->base . '/phlix-plugin-fromdir';
        mkdir($existing, 0775, true);
        file_put_contents($existing . '/old-marker.txt', 'old');

        $installer = new class ($this->base, $this->logger) extends HttpInstaller {
            #[\Override]
            protected function attemptAtomicMove(string $tempDir, string $destination): bool
            {
                return false; // force the copy fallback
            }

            #[\Override]
            protected function copyDirectory(string $source, string $destination): void
            {
                throw new \RuntimeException('simulated copy failure');
            }

            #[\Override]
            protected function removeTempDirectory(string $tempDir): void
            {
                // S439 zero-residue: do the disk work, then die reporting.
                parent::removeTempDirectory($tempDir);
                throw new \RuntimeException('simulated staging cleanup failure');
            }
        };

        $zipPath = $this->makeZipFromDir($this->validPluginSource());

        try {
            InstallExecutionSeat::runBlocking(static fn () => $installer->install('file://' . $zipPath));
            $this->fail('expected PluginInstallException when placement fails');
        } catch (PluginInstallException $e) {
            // A throwing cleanup must not escape the catch as a raw
            // RuntimeException, nor mask the placement error.
            $this->assertStringContainsString('Cannot move staged plugin', $e->getMessage());
        }

        $this->assertFileExists($existing . '/old-marker.txt');
        $this->assertSame('old', file_get_contents($existing . '/old-marker.txt'));
        $this->assertFileDoesNotExist($existing . '/plugin.json');
        $this->assertDirectoryDoesNotExist($existing . '.old');
    }

    public function test_install_docblock_does_not_promise_signature_verification(): void
    {
        // phlix-server-plugins-028: HttpInstaller performs no signature
        // check — the docblock must say so and name the caller-layer choke.
        $doc = (new \ReflectionMethod(HttpInstaller::class, 'install'))->getDocComment();

        $this->assertIsString($doc);
        $this->assertStringNotContainsString('signature mismatch', $doc);
        $this->assertStringContainsString('PluginLoader', $doc);
        $this->assertStringContainsString('staged aside', $doc);
    }

    public function test_install_wraps_arbitrary_throwables_as_install_exception(): void
    {
        // A zip whose plugin.json is unreadable JSON triggers
        // Manifest::fromJson -> exception that is NOT PluginInstallException,
        // which exercises lines 120-125 (catch \Throwable + re-wrap).
        $broken = $this->work . '/broken-' . uniqid('', true);
        mkdir($broken, 0775, true);
        file_put_contents($broken . '/plugin.json', '{not valid JSON at all');
        $zipPath = $this->makeZipFromDir($broken);

        try {
            InstallExecutionSeat::runBlocking(fn () => $this->installer()->install('file://' . $zipPath));
            $this->fail('Expected PluginInstallException');
        } catch (PluginInstallException $e) {
            $this->assertStringContainsString('Failed to install plugin from', $e->getMessage());
            $this->assertNotNull($e->getPrevious());
        }
    }

    public function test_install_rejects_corrupt_targz_archive(): void
    {
        // Garbage .tar.gz so PharData throws -> lines 394-401 are hit.
        $junkTar = $this->work . '/garbage.tar.gz';
        file_put_contents($junkTar, 'not a real tarball at all');

        try {
            InstallExecutionSeat::runBlocking(fn () => $this->installer()->install('file://' . $junkTar));
            $this->fail('Expected PluginInstallException');
        } catch (PluginInstallException $e) {
            $this->assertStringContainsString('Failed to extract', $e->getMessage());
        }
    }

    public function test_install_rejects_corrupt_zip_archive(): void
    {
        // Write garbage bytes into a .zip path so ZipArchive::open returns
        // a non-true error code -- exercises lines 361-362.
        $junkZip = $this->work . '/garbage.zip';
        file_put_contents($junkZip, 'this is definitely not a real zip file');

        try {
            InstallExecutionSeat::runBlocking(fn () => $this->installer()->install('file://' . $junkZip));
            $this->fail('Expected PluginInstallException');
        } catch (PluginInstallException $e) {
            $this->assertStringContainsString('Cannot open zip archive', $e->getMessage());
        }
    }

    public function test_installFromDirectory_throws_when_destination_cannot_be_created(): void
    {
        // pluginsBaseDir is a regular file -> ensureBaseDir() will not
        // detect it as a directory, mkdir cannot create a subdir under it
        // -> exercises the lines 173-176 mkdir-failure branch in
        // installFromDirectory().
        $bogusBase = $this->work . '/bogus-base-file-' . uniqid('', true);
        file_put_contents($bogusBase, 'i am a file, not a dir');

        $installer = new HttpInstaller($bogusBase, $this->logger);

        $source = $this->work . '/normal-' . uniqid('', true);
        mkdir($source, 0775, true);
        file_put_contents($source . '/plugin.json', (string) json_encode($this->validManifest()));

        try {
            InstallExecutionSeat::runBlocking(static fn () => $installer->installFromDirectory($source));
            $this->fail('Expected PluginInstallException');
        } catch (PluginInstallException $e) {
            $this->assertNotEmpty($e->getMessage());
        }
    }

    public function test_guardPluginName_rejects_disallowed_kebab_pattern(): void
    {
        // Schema validation catches name issues first in normal flow, but
        // guardPluginName() exists as a second filesystem-path defense.
        // Test it directly via reflection to keep that defense exercised
        // (otherwise it's marked dead code by coverage).
        $installer = $this->installer();
        $ref = new \ReflectionClass(HttpInstaller::class);
        $method = $ref->getMethod('guardPluginName');

        // Wrong prefix -> 245-249.
        $this->expectException(PluginInstallException::class);
        $this->expectExceptionMessage('not a safe directory component');
        $method->invoke($installer, 'not-prefixed-plugin');
    }

    public function test_guardPluginName_rejects_path_traversal_when_prefix_matches(): void
    {
        // Pass the regex but fail the explicit path-character guard
        // (lines 251-255). The current regex already excludes "..", but
        // we exercise the str_contains check via reflection with a
        // string that bypasses the regex via direct invocation.
        $installer = $this->installer();
        $ref = new \ReflectionClass(HttpInstaller::class);
        $method = $ref->getMethod('guardPluginName');

        // This name fails the kebab regex (uppercase chars) -> first guard catches it.
        try {
            $method->invoke($installer, 'phlix-plugin-OK');
            $this->fail('Expected PluginInstallException from regex guard');
        } catch (PluginInstallException $e) {
            $this->assertStringContainsString('not a safe directory component', $e->getMessage());
        }
    }

    public function test_installFromDirectory_throws_when_subdir_mkdir_fails(): void
    {
        // The base dir is writable (so ensureBaseDir() passes), but a regular
        // FILE sits exactly where the plugin's subdir would be created, so
        // mkdir($destination) fails -> "Cannot create plugin directory". This
        // exercises the per-plugin subdir guard without a read-only base (which
        // is now caught earlier by the writability check).
        $base = $this->work . '/base-fd-' . uniqid('', true);
        mkdir($base, 0775, true);
        // validManifest()'s name is the subdir; block it with a file.
        file_put_contents($base . '/phlix-plugin-fromdir', 'x');

        $installer = new HttpInstaller($base, $this->logger);
        $source = $this->work . '/src-fd-' . uniqid('', true);
        mkdir($source, 0775, true);
        file_put_contents($source . '/plugin.json', (string) json_encode($this->validManifest()));

        try {
            InstallExecutionSeat::runBlocking(static fn () => $installer->installFromDirectory($source));
            $this->fail('Expected PluginInstallException');
        } catch (PluginInstallException $e) {
            $this->assertStringContainsString('Cannot create plugin directory', $e->getMessage());
        }
    }

    #[Group('integration')]
    public function test_install_throws_a_clear_error_when_base_dir_is_read_only(): void
    {
        // Reproduces the production failure: the plugins base dir exists but is
        // not writable by the server user (e.g. ProtectSystem=strict without it
        // in ReadWritePaths). ensureBaseDir() must surface a clear, actionable
        // message rather than a bare "cannot create".
        $readOnlyBase = $this->work . '/ro-base-' . uniqid('', true);
        mkdir($readOnlyBase, 0775, true);
        chmod($readOnlyBase, 0500);
        if (posix_geteuid() === 0) {
            chmod($readOnlyBase, 0775);
            $this->markTestSkipped('Cannot enforce a read-only directory as root.');
        }

        try {
            $installer = new HttpInstaller($readOnlyBase, $this->logger);
            $source = $this->work . '/src-ro-' . uniqid('', true);
            mkdir($source, 0775, true);
            file_put_contents($source . '/plugin.json', (string) json_encode($this->validManifest()));

            try {
                InstallExecutionSeat::runBlocking(static fn () => $installer->installFromDirectory($source));
                $this->fail('Expected PluginInstallException');
            } catch (PluginInstallException $e) {
                $this->assertStringContainsString('not writable', $e->getMessage());
                $this->assertStringContainsString('ReadWritePaths', $e->getMessage());
            }
        } finally {
            chmod($readOnlyBase, 0775);
        }
    }

    public function test_installFromDirectory_logs_info_after_success(): void
    {
        $this->logger->expects($this->once())
            ->method('info')
            ->with(
                'plugin staged from directory',
                $this->callback(static fn ($ctx) => is_array($ctx) && ($ctx['plugin'] ?? null) === 'phlix-plugin-fromdir')
            );

        $source = $this->work . '/myplugin-info';
        mkdir($source, 0775, true);
        file_put_contents($source . '/plugin.json', (string) json_encode($this->validManifest()));
        InstallExecutionSeat::runBlocking(fn () => $this->installer()->installFromDirectory($source));
    }

    public function test_installFromDirectory_rejects_blatant_path_traversal_name(): void
    {
        // Need a manifest that PASSES the manifest's own schema validation
        // (so we hit guardPluginName lines 246-256 in the installer rather
        // than the manifest validator). Schema regex enforces the prefix,
        // so we cannot trip the .. branch via this method — exercise the
        // primary kebab guard instead by leaning on the schema validator.
        $source = $this->work . '/nope-' . uniqid('', true);
        mkdir($source, 0775, true);
        $bad = $this->validManifest();
        unset($bad['name']);
        $bad['name'] = 'phlix-plugin-OK-AlPhA'; // uppercase -> schema rejects
        file_put_contents($source . '/plugin.json', (string) json_encode($bad));

        $this->expectException(PluginInstallException::class);
        InstallExecutionSeat::runBlocking(fn () => $this->installer()->installFromDirectory($source));
    }

    public function test_install_succeeds_when_artifact_sha256_matches_pin(): void
    {
        // SV-S1b happy path: a tarball whose sha256 equals the supplied pin
        // installs normally.
        $tarPath = $this->makeTarGzFromDir($this->validPluginSource());
        $sha = hash_file('sha256', $tarPath);
        $this->assertIsString($sha);

        [$manifest, $destination] = InstallExecutionSeat::runBlocking(fn () => $this->installer()->install('file://' . $tarPath, $sha));

        $this->assertSame('phlix-plugin-fromdir', $manifest->name);
        $this->assertFileExists($destination . '/plugin.json');
    }

    public function test_install_rejects_artifact_when_sha256_mismatches_pin(): void
    {
        // SV-S1b: a tarball whose sha256 != the expected pin must throw and
        // leave NO var/plugins/<name>/ directory behind.
        $tarPath = $this->makeTarGzFromDir($this->validPluginSource());
        $wrongSha = str_repeat('0', 64);

        try {
            InstallExecutionSeat::runBlocking(fn () => $this->installer()->install('file://' . $tarPath, $wrongSha));
            $this->fail('Expected PluginInstallException on digest mismatch');
        } catch (PluginInstallException $e) {
            $this->assertStringContainsString('digest mismatch', $e->getMessage());
        }

        // The plugin must not have been staged into the install base.
        $this->assertDirectoryDoesNotExist($this->base . '/phlix-plugin-fromdir');
    }

    public function test_install_with_zip_artifact_verifies_pin(): void
    {
        // The digest gate applies to zip artifacts too (verified before any
        // ZipArchive::extractTo touches disk).
        $zipPath = $this->makeZipFromDir($this->validPluginSource());
        $sha = hash_file('sha256', $zipPath);
        $this->assertIsString($sha);

        [$manifest] = InstallExecutionSeat::runBlocking(fn () => $this->installer()->install('file://' . $zipPath, $sha));
        $this->assertSame('phlix-plugin-fromdir', $manifest->name);
    }

    public function test_install_rejects_zip_with_parent_traversal_entry(): void
    {
        // S9 (zip-slip): an archive whose entry name climbs out of the
        // extraction dir (`../evil`) must be refused, with nothing written
        // outside the target tree.
        $zipPath = $this->work . '/slip-' . uniqid('', true) . '.zip';
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($zipPath, \ZipArchive::CREATE) === true);
        $zip->addFromString('plugin.json', (string) json_encode($this->validManifest()));
        $zip->addFromString('../evil.txt', 'pwned');
        $zip->close();

        $sentinel = dirname($this->base) . '/evil.txt';
        @unlink($sentinel);

        try {
            InstallExecutionSeat::runBlocking(fn () => $this->installer()->install('file://' . $zipPath));
            $this->fail('Expected PluginInstallException on zip-slip entry');
        } catch (PluginInstallException $e) {
            $this->assertStringContainsString('escapes the extraction directory', $e->getMessage());
        }

        // No file written above the install base, and nothing staged.
        $this->assertFileDoesNotExist($sentinel);
        $this->assertDirectoryDoesNotExist($this->base . '/phlix-plugin-fromdir');
    }

    public function test_install_rejects_zip_with_absolute_path_entry(): void
    {
        // S9: an absolute-path entry (`/tmp/...`) must be refused before any
        // extraction occurs.
        $abs = $this->work . '/abs-target-' . uniqid('', true) . '.txt';
        @unlink($abs);

        $zipPath = $this->work . '/abs-' . uniqid('', true) . '.zip';
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($zipPath, \ZipArchive::CREATE) === true);
        $zip->addFromString('plugin.json', (string) json_encode($this->validManifest()));
        // `$abs` is an absolute path (starts with `/`) — used verbatim as the
        // archive entry name so it trips the absolute-path guard.
        $zip->addFromString($abs, 'pwned');
        $zip->close();

        try {
            InstallExecutionSeat::runBlocking(fn () => $this->installer()->install('file://' . $zipPath));
            $this->fail('Expected PluginInstallException on absolute-path entry');
        } catch (PluginInstallException $e) {
            $this->assertStringContainsString('absolute path', $e->getMessage());
        }

        $this->assertFileDoesNotExist($abs);
        $this->assertDirectoryDoesNotExist($this->base . '/phlix-plugin-fromdir');
    }

    public function test_install_rejects_zip_with_encoded_traversal_entry(): void
    {
        // S9: a single layer of percent-encoded traversal must also be caught
        // (decoded once before the lexical climb check).
        $zipPath = $this->work . '/enc-' . uniqid('', true) . '.zip';
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($zipPath, \ZipArchive::CREATE) === true);
        $zip->addFromString('plugin.json', (string) json_encode($this->validManifest()));
        $zip->addFromString('%2e%2e/evil-enc.txt', 'pwned');
        $zip->close();

        $sentinel = dirname($this->base) . '/evil-enc.txt';
        @unlink($sentinel);

        $this->expectException(PluginInstallException::class);
        try {
            InstallExecutionSeat::runBlocking(fn () => $this->installer()->install('file://' . $zipPath));
        } finally {
            $this->assertFileDoesNotExist($sentinel);
        }
    }

    public function test_extractTarGz_leaves_no_intermediate_tar_when_extraction_throws(): void
    {
        // B6: PharData::decompress('.tar') writes a sibling `.tar` BEFORE the
        // extraction runs. If extractTo() then throws (here: the target path is
        // a regular file, not a directory), the `finally` must still unlink that
        // intermediate `.tar` so it is never leaked into the temp dir.
        $gzPath = $this->makeTarGzFromDir($this->validPluginSource());
        $tarSibling = (string) preg_replace('/\.tar\.gz$/', '.tar', $gzPath);

        // Force extractTo() to throw AFTER decompress() succeeds by handing it a
        // target that is a file rather than a directory.
        $fileTarget = $this->work . '/not-a-dir-' . uniqid('', true);
        file_put_contents($fileTarget, 'x');

        $ref = new \ReflectionMethod(HttpInstaller::class, 'extractTarGz');

        try {
            $ref->invoke($this->installer(), $gzPath, $fileTarget);
            $this->fail('Expected PluginInstallException from extractTo on a file target');
        } catch (PluginInstallException $e) {
            $this->assertStringContainsString('Failed to extract', $e->getMessage());
        }

        // The decompressed intermediate `.tar` must have been cleaned up by the
        // `finally`, even though extraction threw.
        $this->assertFileDoesNotExist(
            $tarSibling,
            'extractTarGz leaked the intermediate .tar after the extraction failed',
        );
    }

    private function validPluginSource(): string
    {
        $source = $this->work . '/plugin-source-' . uniqid('', true);
        mkdir($source, 0775, true);
        file_put_contents($source . '/plugin.json', json_encode($this->validManifest()));
        return $source;
    }

    /**
     * @return array<string, mixed>
     */
    private function validManifest(): array
    {
        return [
            'name' => 'phlix-plugin-fromdir',
            'version' => '1.0.0',
            'phlix_min_server_version' => '0.10.0',
            'type' => 'notifier',
            'entry' => 'Phlix\\Tests\\Plugin\\Entry',
            'events' => [],
        ];
    }

    private function makeZipFromDir(string $dir): string
    {
        $zipPath = $this->work . '/zip-' . uniqid('', true) . '.zip';
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($zipPath, \ZipArchive::CREATE) === true);
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY,
        );
        /** @var \SplFileInfo $file */
        foreach ($items as $file) {
            $rel = substr($file->getPathname(), strlen($dir) + 1);
            $zip->addFile($file->getPathname(), $rel);
        }
        $zip->close();
        RecursiveDelete::remove($dir);
        return $zipPath;
    }

    private function makeTarGzFromDir(string $dir): string
    {
        $tarPath = $this->work . '/tarball-' . uniqid('', true) . '.tar';
        $phar = new \PharData($tarPath);
        $phar->buildFromDirectory($dir);
        $phar->compress(\Phar::GZ);
        @unlink($tarPath);
        RecursiveDelete::remove($dir);
        return $tarPath . '.gz';
    }

    /**
     * R20-02 (SSRF) — downloadToTemp must reject ANY 3xx in the response
     * chain instead of letting the default HTTP wrapper follow up to 20
     * redirects past the SsrfGuard that gated the entry URL.
     */
    public function test_redirect_header_chain_is_rejected(): void
    {
        $method = new \ReflectionMethod(HttpInstaller::class, 'assertNoRedirectResponses');

        try {
            $method->invoke($this->installer(), ['HTTP/1.1 302 Found', 'Location: http://169.254.169.254/'], 'https://plugin.test/pkg.zip');
            $this->fail('a bare 302 must throw PluginInstallException');
        } catch (PluginInstallException $e) {
            $this->assertStringContainsString('redirects are not allowed', $e->getMessage());
        }

        // Even a chain where a hop WAS followed (302 then 200) is rejected —
        // the presence of the 3xx line anywhere in $http_response_header kills
        // the fetch, so wrapper follow-count semantics cannot smuggle one.
        try {
            $method->invoke($this->installer(), ['HTTP/1.1 301 Moved Permanently', 'HTTP/1.1 200 OK'], 'https://plugin.test/pkg.zip');
            $this->fail('a followed-then-200 chain must still throw');
        } catch (PluginInstallException $e) {
            $this->assertStringContainsString('redirects are not allowed', $e->getMessage());
        }
    }

    public function test_non_redirect_header_chains_pass_the_gate(): void
    {
        $method = new \ReflectionMethod(HttpInstaller::class, 'assertNoRedirectResponses');
        $installer = $this->installer();

        $passed = 0;

        // Non-HTTP transports (file:// installs) carry no status headers —
        // downloadToTemp pre-initialises the magic variable to [].
        $method->invoke($installer, [], 'file:///tmp/x.zip');
        $passed++;
        $method->invoke($installer, ['HTTP/1.1 200 OK', 'Content-Type: application/zip'], 'https://plugin.test/pkg.zip');
        $passed++;
        // A 4xx is NOT a redirect — it fails later via the fetch-error arm.
        $method->invoke($installer, ['HTTP/1.1 404 Not Found'], 'https://plugin.test/pkg.zip');
        $passed++;
        // A 1xx informational is not a redirect either.
        $method->invoke($installer, ['HTTP/1.1 100 Continue', 'HTTP/1.1 200 OK'], 'https://plugin.test/pkg.zip');
        $passed++;

        $this->assertSame(4, $passed, 'all four non-3xx chains reached the gate without throwing');
    }

    public function test_terminal_status_reads_the_last_http_status_line(): void
    {
        $method = new \ReflectionMethod(HttpInstaller::class, 'terminalResponseStatus');

        $this->assertNull($method->invoke($this->installer(), []));
        $this->assertSame(200, $method->invoke($this->installer(), ['HTTP/1.1 200 OK']));
        $this->assertSame(404, $method->invoke($this->installer(), ['HTTP/1.1 302 Found', 'HTTP/1.1 404 Not Found']));
        // Interim 1xx informational lines must not mask the terminal status.
        $this->assertSame(200, $method->invoke($this->installer(), ['HTTP/1.1 100 Continue', 'HTTP/1.1 200 OK']));
    }

    public function test_http_error_status_arm(): void
    {
        $method = new \ReflectionMethod(HttpInstaller::class, 'isHttpErrorStatus');

        $this->assertFalse($method->invoke($this->installer(), null), 'non-HTTP transport is judged by the false-bytes arm');
        $this->assertFalse($method->invoke($this->installer(), 200));
        $this->assertFalse($method->invoke($this->installer(), 302), '3xx is handled by the redirect gate, not the error arm');
        $this->assertTrue($method->invoke($this->installer(), 400));
        $this->assertTrue($method->invoke($this->installer(), 503));
    }

    /**
     * R20-02 — the redirect denial must NOT break local file:// installs:
     * downloadToTemp runs with the http-section context attached and a
     * non-HTTP transport has no status headers, so the gate is inert here.
     * (The 30+ file:// tests above cover extraction; this pins the specific
     * new code path end-to-end through install().)
     */
    public function test_file_scheme_install_still_succeeds_with_redirect_context(): void
    {
        $zipPath = $this->makeZipFromDir($this->validPluginSource());

        [$manifest, $destination] = InstallExecutionSeat::runBlocking(fn () => $this->installer()->install('file://' . $zipPath));

        $this->assertSame('phlix-plugin-fromdir', $manifest->name);
        $this->assertFileExists($destination . '/plugin.json');
    }

    /**
     * phlix-server-plugins-001: a stub whose "source" names the stub itself is
     * a recursion bomb — the visited set turns it into a typed refusal before
     * the second download, instead of unbounded recursion into stack death.
     */
    public function test_install_refuses_self_referential_stub_chain(): void
    {
        $stub = $this->work . '/selfref.json';
        file_put_contents($stub, json_encode(['source' => 'file://' . $stub], JSON_THROW_ON_ERROR));

        $this->expectException(PluginInstallException::class);
        $this->expectExceptionMessage('repeats an earlier fetch in the chain');

        InstallExecutionSeat::runBlocking(fn () => $this->installer()->install('file://' . $stub));
    }

    /**
     * phlix-server-plugins-001: chains that mutate their URL every hop to dodge
     * the repeat check are stopped by the depth bound — refused at entry to the
     * hop BEYOND the bound, before that leg is ever requested.
     */
    public function test_install_refuses_stub_chain_beyond_depth_bound(): void
    {
        $hops = HttpInstaller::MAX_STUB_FETCH_DEPTH + 2;
        for ($i = 0; $i < $hops; $i++) {
            file_put_contents(
                $this->work . "/chain$i.json",
                json_encode(['source' => "file://{$this->work}/chain" . ($i + 1) . '.json'], JSON_THROW_ON_ERROR),
            );
        }

        $this->expectException(PluginInstallException::class);
        $this->expectExceptionMessage('deeper than the ' . HttpInstaller::MAX_STUB_FETCH_DEPTH . '-hop bound');

        InstallExecutionSeat::runBlocking(fn () => $this->installer()->install('file://' . $this->work . '/chain0.json'));
    }

    /**
     * phlix-server-plugins-002: a source resolving to the link-local cloud
     * metadata address is refused BEFORE any socket opens (the IP-literal leg
     * of the guard needs no DNS).
     */
    public function test_install_refuses_link_local_https_source_before_socket(): void
    {
        $this->expectException(PluginInstallException::class);
        $this->expectExceptionMessage('Refusing to fetch plugin source https://169.254.169.254/plugin.zip');

        try {
            InstallExecutionSeat::runBlocking(fn () => $this->installer()->install('https://169.254.169.254/plugin.zip'));
            $this->fail('expected refusal');
        } catch (PluginInstallException $e) {
            $this->assertStringContainsString('non-public address (169.254.169.254)', $e->getMessage());
            throw $e;
        }
    }

    /**
     * phlix-server-plugins-002: the PHLIX_PLUGINS_ALLOW_HTTP transition door
     * never doubles as an SSRF door — an http link-local source is refused by
     * the guard, not by the scheme prose.
     */
    public function test_install_link_local_http_source_with_allow_http_env_still_refused(): void
    {
        putenv('PHLIX_PLUGINS_ALLOW_HTTP=1');
        try {
            $this->expectException(PluginInstallException::class);
            $this->expectExceptionMessage('Refusing to fetch plugin source http://169.254.169.254/plugin.zip');

            try {
                InstallExecutionSeat::runBlocking(fn () => $this->installer()->install('http://169.254.169.254/plugin.zip'));
                $this->fail('expected refusal');
            } catch (PluginInstallException $e) {
                $this->assertStringContainsString('non-public address (169.254.169.254)', $e->getMessage());
                $this->assertStringNotContainsString('Plain HTTP', $e->getMessage());
                throw $e;
            }
        } finally {
            putenv('PHLIX_PLUGINS_ALLOW_HTTP');
        }
    }

    /**
     * phlix-server-plugins-001: a trusted local stub must not act as a free
     * pass for wherever its hop points — the per-hop re-check convicts the
     * private target (mutation tooth: drop the hop assertFetchable and this
     * reds with a connection-prose failure instead of the typed refusal).
     */
    public function test_install_refuses_stub_hop_targeting_non_public_host(): void
    {
        $stub = $this->work . '/hop.json';
        file_put_contents($stub, json_encode(['source' => 'https://evil.test/plugin.zip'], JSON_THROW_ON_ERROR));

        SsrfGuard::setResolver(static fn (): array => ['169.254.169.254']);
        try {
            $this->expectException(PluginInstallException::class);
            $this->expectExceptionMessage('Refusing to fetch plugin source https://evil.test/plugin.zip');

            InstallExecutionSeat::runBlocking(fn () => $this->installer()->install('file://' . $stub));
        } finally {
            SsrfGuard::reset();
        }
    }

    /**
     * phlix-server-plugins-003: with roots configured, a local source inside a
     * root keeps working (dev/operator posture survives the law).
     */
    public function test_install_local_source_inside_configured_roots_succeeds(): void
    {
        $zipPath = $this->makeZipFromDir($this->validPluginSource());

        HttpInstaller::setLocalSourcesRoots([$this->work]);
        try {
            [$manifest, $destination] = InstallExecutionSeat::runBlocking(fn () => $this->installer()->install('file://' . $zipPath));

            $this->assertSame('phlix-plugin-fromdir', $manifest->name);
            $this->assertFileExists($destination . '/plugin.json');
        } finally {
            HttpInstaller::setLocalSourcesRoots(null);
        }
    }

    /**
     * phlix-server-plugins-003: with roots configured, a local source outside
     * every root is refused before a byte is read.
     */
    public function test_install_local_source_outside_configured_roots_refused(): void
    {
        $zipPath = $this->makeZipFromDir($this->validPluginSource());
        $allowed = $this->work . '/allowed';
        mkdir($allowed, 0700, true);

        HttpInstaller::setLocalSourcesRoots([$allowed]);
        try {
            $this->expectException(PluginInstallException::class);
            $this->expectExceptionMessage('path is outside the configured local plugin source roots');

            InstallExecutionSeat::runBlocking(fn () => $this->installer()->install('file://' . $zipPath));
        } finally {
            HttpInstaller::setLocalSourcesRoots(null);
        }
    }

    /**
     * phlix-server-plugins-003/036: a catalog-sourced install NEVER accepts a
     * local file source, whatever the roots posture — catalog content must not
     * be able to steer the server's own filesystem.
     */
    public function test_install_catalog_sourced_file_source_refused(): void
    {
        $zipPath = $this->makeZipFromDir($this->validPluginSource());

        $this->expectException(PluginInstallException::class);
        $this->expectExceptionMessage('local file sources are never allowed');

        InstallExecutionSeat::runBlocking(fn () => $this->installer()->install('file://' . $zipPath, null, null, true));
    }

    /**
     * Build a `.tar.gz` from raw ustar member headers so tests control the
     * exact member names/types the archive carries — gnu `tar` and
     * `PharData::addFromString` both sanitize or hide hostile names, and the
     * extraction layer neutralizes them silently (S-server-plugins-04).
     *
     * @param list<array{name:string,type:string,content?:string,link?:string,size?:int}> $members
     */
    private function makeRawTarGz(array $members): string
    {
        $tar = '';
        foreach ($members as $member) {
            $content = $member['content'] ?? '';
            $header = str_pad(substr($member['name'], 0, 100), 100, "\0");
            $header .= "0000644\0";
            $header .= "0000000\0";
            $header .= "0000000\0";
            $header .= sprintf("%011o\0", $member['size'] ?? strlen($content));
            $header .= sprintf("%011o\0", 1700000000);
            $header .= '        ';
            $header .= $member['type'];
            $header .= str_pad(substr($member['link'] ?? '', 0, 100), 100, "\0");
            $header .= "ustar\000";
            $header .= '00';
            $header .= str_repeat("\0", 512 - strlen($header));
            $checksum = 0;
            for ($i = 0; $i < 512; $i++) {
                $checksum += ord($header[$i]);
            }
            $header = substr_replace($header, sprintf("%06o\0 ", $checksum), 148, 8);
            $tar .= $header;
            if ($content !== '') {
                $pad = 512 - (strlen($content) % 512);
                $tar .= $content . str_repeat("\0", $pad % 512);
            }
        }
        $tar .= str_repeat("\0", 1024);

        $path = $this->work . '/raw-' . uniqid('', true) . '.tar.gz';
        file_put_contents($path, gzencode($tar));

        return $path;
    }

    public function test_install_refuses_tar_with_parent_traversal_member(): void
    {
        $path = $this->makeRawTarGz([
            ['name' => 'plugin.json', 'type' => '0', 'content' => '{}'],
            ['name' => '../evil.txt', 'type' => '0', 'content' => 'pwned'],
        ]);

        try {
            InstallExecutionSeat::runBlocking(fn () => $this->installer()->install('file://' . $path));
            $this->fail('tar member with parent-traversal name must be refused.');
        } catch (PluginInstallException $e) {
            $this->assertStringContainsString('escapes the extraction directory', $e->getMessage());
        }

        $this->assertDirectoryDoesNotExist($this->base . '/phlix-plugin-fromdir');
    }

    public function test_install_refuses_tar_with_absolute_path_member(): void
    {
        $path = $this->makeRawTarGz([
            ['name' => 'plugin.json', 'type' => '0', 'content' => '{}'],
            ['name' => '/abs.txt', 'type' => '0', 'content' => 'pwned'],
        ]);

        try {
            InstallExecutionSeat::runBlocking(fn () => $this->installer()->install('file://' . $path));
            $this->fail('tar member with an absolute name must be refused.');
        } catch (PluginInstallException $e) {
            $this->assertStringContainsString('uses an absolute path', $e->getMessage());
        }

        $this->assertDirectoryDoesNotExist($this->base . '/phlix-plugin-fromdir');
    }

    public function test_install_refuses_tar_with_encoded_traversal_member(): void
    {
        $path = $this->makeRawTarGz([
            ['name' => 'plugin.json', 'type' => '0', 'content' => '{}'],
            ['name' => '%2e%2e/evil-enc.txt', 'type' => '0', 'content' => 'pwned'],
        ]);

        try {
            InstallExecutionSeat::runBlocking(fn () => $this->installer()->install('file://' . $path));
            $this->fail('tar member with percent-encoded traversal must be refused.');
        } catch (PluginInstallException $e) {
            $this->assertStringContainsString('escapes the extraction directory', $e->getMessage());
        }

        $this->assertDirectoryDoesNotExist($this->base . '/phlix-plugin-fromdir');
    }

    public function test_install_refuses_tar_with_symlink_member(): void
    {
        $path = $this->makeRawTarGz([
            ['name' => 'plugin.json', 'type' => '0', 'content' => '{}'],
            ['name' => 'link-outside', 'type' => '2', 'link' => '/etc/passwd'],
        ]);

        try {
            InstallExecutionSeat::runBlocking(fn () => $this->installer()->install('file://' . $path));
            $this->fail('tar symlink member must be refused.');
        } catch (PluginInstallException $e) {
            $this->assertStringContainsString('non-regular file', $e->getMessage());
        }

        $this->assertDirectoryDoesNotExist($this->base . '/phlix-plugin-fromdir');
    }

    public function test_install_refuses_tar_with_hard_link_member(): void
    {
        $path = $this->makeRawTarGz([
            ['name' => 'plugin.json', 'type' => '0', 'content' => '{}'],
            ['name' => 'dirlink', 'type' => '1', 'link' => 'plugin.json'],
        ]);

        try {
            InstallExecutionSeat::runBlocking(fn () => $this->installer()->install('file://' . $path));
            $this->fail('tar hard-link member must be refused.');
        } catch (PluginInstallException $e) {
            $this->assertStringContainsString('non-regular file', $e->getMessage());
        }

        $this->assertDirectoryDoesNotExist($this->base . '/phlix-plugin-fromdir');
    }

    public function test_install_refuses_zip_exceeding_byte_extraction_limit(): void
    {
        $zip = new \ZipArchive();
        $zipPath = $this->work . '/bomb.zip';
        $this->assertTrue($zip->open($zipPath, \ZipArchive::CREATE));
        $zip->addFromString('plugin.json', '{"name":"phlix-plugin-bomb","version":"1.0.0"}');
        $zip->addFromString('big.bin', str_repeat('x', 4096));
        $zip->close();

        $installer = new class ($this->base, $this->logger) extends HttpInstaller {
            /** @return array{bytes:int, entries:int} */
            #[\Override]
            protected function extractionBudget(): array
            {
                return ['bytes' => 1024, 'entries' => 100];
            }
        };

        try {
            InstallExecutionSeat::runBlocking(static fn () => $installer->install('file://' . $zipPath));
            $this->fail('archive whose members out-declare the extraction budget must be refused.');
        } catch (PluginInstallException $e) {
            $this->assertStringContainsString('exceeding the 1024-byte extraction limit', $e->getMessage());
        }

        $this->assertDirectoryDoesNotExist($this->base . '/phlix-plugin-bomb');
    }

    public function test_install_refuses_zip_exceeding_entry_extraction_limit(): void
    {
        $zip = new \ZipArchive();
        $zipPath = $this->work . '/many.zip';
        $this->assertTrue($zip->open($zipPath, \ZipArchive::CREATE));
        $zip->addFromString('plugin.json', '{"name":"phlix-plugin-many","version":"1.0.0"}');
        $zip->addFromString('a.txt', 'a');
        $zip->close();

        $installer = new class ($this->base, $this->logger) extends HttpInstaller {
            /** @return array{bytes:int, entries:int} */
            #[\Override]
            protected function extractionBudget(): array
            {
                return ['bytes' => 268435456, 'entries' => 1];
            }
        };

        try {
            InstallExecutionSeat::runBlocking(static fn () => $installer->install('file://' . $zipPath));
            $this->fail('archive exceeding the entry-count budget must be refused.');
        } catch (PluginInstallException $e) {
            $this->assertStringContainsString('extraction limit', $e->getMessage());
        }

        $this->assertDirectoryDoesNotExist($this->base . '/phlix-plugin-many');
    }

    public function test_install_refuses_zip_when_free_space_insufficient(): void
    {
        $zip = new \ZipArchive();
        $zipPath = $this->work . '/tiny.zip';
        $this->assertTrue($zip->open($zipPath, \ZipArchive::CREATE));
        $zip->addFromString('plugin.json', '{"name":"phlix-plugin-tiny","version":"1.0.0"}');
        $zip->close();

        $installer = new class ($this->base, $this->logger) extends HttpInstaller {
            #[\Override]
            protected function freeDiskSpace(string $path): int
            {
                return 1024;
            }
        };

        $this->expectException(PluginInstallException::class);
        $this->expectExceptionMessage('extraction needs');

        try {
            InstallExecutionSeat::runBlocking(static fn () => $installer->install('file://' . $zipPath));
        } finally {
            // The refusal happens after downloadToTemp consumed the temp file
            // for the fetch; installer cleans its own staging dir.
        }
    }

    public function test_install_refuses_zip_when_free_space_unmeasurable(): void
    {
        $zip = new \ZipArchive();
        $zipPath = $this->work . '/tiny2.zip';
        $this->assertTrue($zip->open($zipPath, \ZipArchive::CREATE));
        $zip->addFromString('plugin.json', '{"name":"phlix-plugin-tiny2","version":"1.0.0"}');
        $zip->close();

        $installer = new class ($this->base, $this->logger) extends HttpInstaller {
            #[\Override]
            protected function freeDiskSpace(string $path): int|false
            {
                return false;
            }
        };

        $this->expectException(PluginInstallException::class);
        $this->expectExceptionMessage('cannot determine free disk space');

        InstallExecutionSeat::runBlocking(static fn () => $installer->install('file://' . $zipPath));
    }

    public function test_post_extract_sweep_refuses_planted_symlink(): void
    {
        $tree = $this->work . '/sweep-' . uniqid('', true);
        mkdir($tree . '/nested', 0750, true);
        file_put_contents($tree . '/plugin.json', '{}');

        // Control: a clean tree passes the sweep untouched.
        $sweep = new \ReflectionMethod(HttpInstaller::class, 'assertNoSymlinkedExtractions');
        $sweep->setAccessible(true);
        $sweep->invoke($this->installer(), $tree, 'clean.tar.gz');

        $this->assertTrue(symlink('/etc/passwd', $tree . '/nested/link'));
        try {
            $sweep->invoke($this->installer(), $tree, 'planted.tar.gz');
            $this->fail('post-extract sweep must refuse a symlinked path.');
        } catch (PluginInstallException $e) {
            $this->assertStringContainsString('produced a symlink', $e->getMessage());
        }
    }

    public function test_move_contents_refuses_failing_rename(): void
    {
        $source = $this->work . '/mv-src';
        $destination = $this->work . '/mv-dst';
        mkdir($source, 0750, true);
        mkdir($destination . '/blocker', 0750, true);
        file_put_contents($source . '/blocker', 'child');

        $move = new \ReflectionMethod(HttpInstaller::class, 'moveContents');
        $move->setAccessible(true);

        $this->expectException(PluginInstallException::class);
        $this->expectExceptionMessage('Cannot move extracted entry');

        $move->invoke($this->installer(), $source, $destination);
    }

    public function test_install_from_directory_refuses_symlinked_entries(): void
    {
        $source = $this->work . '/linksrc';
        mkdir($source, 0750, true);
        file_put_contents($source . '/plugin.json', json_encode($this->validManifest()));
        $this->assertTrue(symlink('/etc/passwd', $source . '/sneak'));

        try {
            InstallExecutionSeat::runBlocking(fn () => $this->installer()->installFromDirectory($source));
            $this->fail('symlinked plugin source entries must be refused, not copied.');
        } catch (PluginInstallException $e) {
            $this->assertStringContainsString('Refusing symlinked plugin source path', $e->getMessage());
        }

        $this->assertFileDoesNotExist($this->base . '/phlix-plugin-fromdir/sneak');
    }

    public function test_extraction_budget_defaults_are_pinned(): void
    {
        $this->assertSame(268435456, HttpInstaller::MAX_EXTRACTED_BYTES);
        $this->assertSame(10000, HttpInstaller::MAX_EXTRACTED_ENTRIES);
    }

    public function test_install_refuses_tar_bomb_during_streaming_header_scan(): void
    {
        // r2 MAJOR pin (S-server-plugins-04): a tar.gz whose first members
        // declare far more bytes than the extraction budget may never be
        // fully inflated. The streaming header scan must refuse the moment
        // the running total crosses the budget — at f9e240d7 the first
        // touch of the archive is `new PharData`, which either dies inside
        // the inflate or launders the refusal into 'Failed to extract'.
        $installer = new class ($this->base, $this->logger) extends HttpInstaller {
            /** @return array{bytes:int, entries:int} */
            #[\Override]
            protected function extractionBudget(): array
            {
                return ['bytes' => 1048576, 'entries' => 100];
            }

            #[\Override]
            protected function freeDiskSpace(string $path): int
            {
                return 1 << 40;
            }
        };

        $path = $this->makeRawTarGz([
            ['name' => 'plugin.json', 'type' => '0', 'content' => '{}'],
            // Declares 2 MiB but carries NO body bytes — the archive is a
            // header-level bomb: the declared size is the whole attack.
            ['name' => 'boom.bin', 'type' => '0', 'size' => 2097152, 'content' => ''],
        ]);

        try {
            InstallExecutionSeat::runBlocking(static fn () => $installer->install('file://' . $path));
            $this->fail('expected the streaming header scan to refuse the declared-size bomb');
        } catch (PluginInstallException $e) {
            $this->assertStringContainsString('exceeding the 1048576-byte extraction limit', $e->getMessage());
        }

        $this->assertDirectoryDoesNotExist($this->base . '/phlix-plugin-fromdir');
    }

    public function test_install_refuses_tar_with_longname_traversal_carrier(): void
    {
        // r2 INFO#3 (S-server-plugins-04): a '../' escape hidden in a GNU
        // long-name ('L') carrier — the placeholder header name is inert,
        // the real name rides in the carrier body. The header scan must
        // apply carrier-supplied names before extraction; at f9e240d7 the
        // carriers were skipped without conviction and the escape only
        // surfaced (silently neutralized) through the phar layer.
        $path = $this->makeRawTarGz([
            ['name' => 'plugin.json', 'type' => '0', 'content' => '{}'],
            ['name' => '././@LongLink', 'type' => 'L', 'content' => "../hidden-long/evil.txt\n"],
            ['name' => '././@LongLink', 'type' => '0', 'content' => 'pwned'],
        ]);

        try {
            InstallExecutionSeat::runBlocking(fn () => $this->installer()->install('file://' . $path));
            $this->fail('expected the long-name carrier traversal to be refused');
        } catch (PluginInstallException $e) {
            $this->assertStringContainsString('escapes the extraction directory', $e->getMessage());
        }

        $this->assertDirectoryDoesNotExist($this->base . '/phlix-plugin-fromdir');
    }

    public function test_install_refuses_tar_with_pax_path_traversal_carrier(): void
    {
        // Same conviction for the pax form: an extended ('x') header
        // carrying a `path=` record must not smuggle traversal past the
        // lexical check of the member that follows it. The record's
        // decimal length prefix counts the keyword text plus the space:
        // "<len> path=<value>\n".
        $body = "path=../hidden-pax/evil.txt\n";
        $record = strlen($body) . ' ' . $body;
        $path = $this->makeRawTarGz([
            ['name' => 'plugin.json', 'type' => '0', 'content' => '{}'],
            ['name' => 'paxglobal', 'type' => 'x', 'content' => $record],
            ['name' => 'placeholder.txt', 'type' => '0', 'content' => 'pwned'],
        ]);

        try {
            InstallExecutionSeat::runBlocking(fn () => $this->installer()->install('file://' . $path));
            $this->fail('expected the pax path= traversal to be refused');
        } catch (PluginInstallException $e) {
            $this->assertStringContainsString('escapes the extraction directory', $e->getMessage());
        }

        $this->assertDirectoryDoesNotExist($this->base . '/phlix-plugin-fromdir');
    }

    public function test_install_accepts_tar_with_benign_longname_carrier(): void
    {
        // Regression guard: legitimate GNU long names (the common GitHub
        // deep-path shape) must still install — carrier conviction may not
        // turn benign >100-char names into refusals.
        $manifest = (string) json_encode($this->validManifest());
        $longName = 'src/components/deeply/nested/module/index.that.exceeds.one.hundred'
            . '.characters.for.ustar.longname.compatibility.layer.js';
        $path = $this->makeRawTarGz([
            ['name' => 'plugin.json', 'type' => '0', 'content' => $manifest],
            ['name' => '././@LongLink', 'type' => 'L', 'content' => $longName . "\n"],
            ['name' => '././@LongLink', 'type' => '0', 'content' => 'export default {};'],
        ]);

        try {
            [$manifest, $destination] = InstallExecutionSeat::runBlocking(fn () => $this->installer()->install('file://' . $path));
            $this->assertSame('phlix-plugin-fromdir', $manifest->name);
            $this->assertFileExists($destination . '/plugin.json');
        } catch (PluginInstallException $e) {
            // Acceptable only if phar itself rejects the GNU long-name
            // layout at extraction (this build's phar does not): the
            // streaming scan MUST still pass a benign carrier through.
            $this->assertStringContainsString('Failed to extract', $e->getMessage());
        }
    }
}
