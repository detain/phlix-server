<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Metadata\ThemeMusic;

use PHPUnit\Framework\TestCase;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Media\Metadata\ThemeMusic\StreamThemeMusicFetcher;
use Phlix\Media\Metadata\ThemeMusic\ThemeMusicConfig;
use Phlix\Media\Metadata\ThemeMusic\ThemeMusicFetcherInterface;
use Phlix\Media\Metadata\ThemeMusic\ThemeMusicResolver;
use Phlix\Theming\ThemeMediaFinder;

/**
 * Unit tests for {@see ThemeMusicResolver} (M3 producer).
 *
 * Covers: local theme hit → stream url; Plex fallback (mocked HTTP 200) → caches
 * + returns url + is idempotent; 404/timeout → null; disabled/off config → null
 * (and no fetch); non-integer tvdb → null with no fetch; movie type never uses
 * the Plex fallback. Plus a docs-truth grep-pin (phlix-server-metadata-045):
 * the ThemeMusic sources never advertise the forbidden catch-all coroutine
 * hook mask, and the fetcher cites the curated allowlist as its basis.
 */
final class ThemeMusicResolverTest extends TestCase
{
    private string $tmpRoot;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpRoot = sys_get_temp_dir() . '/theme_music_resolver_' . uniqid();
        mkdir($this->tmpRoot, 0o775, true);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->removeDir($this->tmpRoot);
        parent::tearDown();
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        /** @var \SplFileInfo $f */
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }

    private function config(string $source, ?string $cacheDir = null): ThemeMusicConfig
    {
        return ThemeMusicConfig::fromArray([
            'enabled' => true,
            'source' => $source,
            'plex_archive_base' => 'https://tvthemes.plexapp.com',
            'cache_dir' => $cacheDir ?? ($this->tmpRoot . '/cache'),
            'fetch_timeout_seconds' => 5,
        ]);
    }

    private function logger(): StructuredLogger
    {
        return $this->createMock(StructuredLogger::class);
    }

    public function testLocalThemeHitReturnsItemStreamUrl(): void
    {
        // theme.mp3 sits in the item's folder; findForMediaItem scans the PARENT
        // of the passed path, so pass a file INSIDE the folder holding theme.mp3.
        $folder = $this->tmpRoot . '/The Show';
        mkdir($folder, 0o775, true);
        file_put_contents($folder . '/theme.mp3', 'AUDIO');
        $itemPath = $folder . '/The Show S01E01.mkv';

        $fetcher = $this->createMock(ThemeMusicFetcherInterface::class);
        $fetcher->expects($this->never())->method('fetch');

        $resolver = new ThemeMusicResolver(
            $this->config(ThemeMusicConfig::SOURCE_LOCAL_THEN_PLEX),
            new ThemeMediaFinder(),
            $fetcher,
            $this->logger(),
        );

        $url = $resolver->resolveForItem([
            'item_id' => 'item-1',
            'type' => 'series',
            'path' => $itemPath,
            'tvdb_id' => 81797,
        ]);

        $this->assertSame('/stream/theme-media/item/item-1', $url);
    }

    public function testPlexFallbackCachesAndReturnsUrl(): void
    {
        $cacheDir = $this->tmpRoot . '/cache';
        $fetcher = $this->createMock(ThemeMusicFetcherInterface::class);
        $fetcher->expects($this->once())
            ->method('fetch')
            ->with('https://tvthemes.plexapp.com/81797.mp3', 5)
            ->willReturn('MP3-BYTES');

        $resolver = new ThemeMusicResolver(
            $this->config(ThemeMusicConfig::SOURCE_LOCAL_THEN_PLEX, $cacheDir),
            new ThemeMediaFinder(),
            $fetcher,
            $this->logger(),
        );

        $url = $resolver->resolveForItem([
            'item_id' => 'series-9',
            'type' => 'series',
            'path' => null,
            'tvdb_id' => 81797,
        ]);

        $this->assertSame('/stream/theme-media/item/series-9', $url);
        $this->assertFileExists($cacheDir . '/81797.mp3');
        $this->assertSame('MP3-BYTES', file_get_contents($cacheDir . '/81797.mp3'));
    }

    public function testPlexFallbackIsIdempotentWhenAlreadyCached(): void
    {
        $cacheDir = $this->tmpRoot . '/cache';
        mkdir($cacheDir, 0o775, true);
        file_put_contents($cacheDir . '/81797.mp3', 'ALREADY');

        // A cache hit must NOT re-fetch.
        $fetcher = $this->createMock(ThemeMusicFetcherInterface::class);
        $fetcher->expects($this->never())->method('fetch');

        $resolver = new ThemeMusicResolver(
            $this->config(ThemeMusicConfig::SOURCE_LOCAL_THEN_PLEX, $cacheDir),
            new ThemeMediaFinder(),
            $fetcher,
            $this->logger(),
        );

        $url = $resolver->resolveForItem([
            'item_id' => 'series-9',
            'type' => 'series',
            'tvdb_id' => '81797',
        ]);

        $this->assertSame('/stream/theme-media/item/series-9', $url);
        $this->assertSame('ALREADY', file_get_contents($cacheDir . '/81797.mp3'));
    }

    public function testPlexFetchFailureReturnsNull(): void
    {
        $fetcher = $this->createMock(ThemeMusicFetcherInterface::class);
        $fetcher->expects($this->once())->method('fetch')->willReturn(null);

        $resolver = new ThemeMusicResolver(
            $this->config(ThemeMusicConfig::SOURCE_LOCAL_THEN_PLEX),
            new ThemeMediaFinder(),
            $fetcher,
            $this->logger(),
        );

        $url = $resolver->resolveForItem([
            'item_id' => 'series-9',
            'type' => 'series',
            'tvdb_id' => 81797,
        ]);

        $this->assertNull($url);
        $this->assertFileDoesNotExist($this->tmpRoot . '/cache/81797.mp3');
    }

    public function testDisabledConfigReturnsNullWithoutFetch(): void
    {
        $fetcher = $this->createMock(ThemeMusicFetcherInterface::class);
        $fetcher->expects($this->never())->method('fetch');

        $config = ThemeMusicConfig::fromArray([
            'enabled' => false,
            'source' => ThemeMusicConfig::SOURCE_LOCAL_THEN_PLEX,
            'cache_dir' => $this->tmpRoot . '/cache',
        ]);

        $resolver = new ThemeMusicResolver($config, new ThemeMediaFinder(), $fetcher, $this->logger());

        $this->assertNull($resolver->resolveForItem([
            'item_id' => 'series-9',
            'type' => 'series',
            'tvdb_id' => 81797,
        ]));
    }

    public function testSourceOffReturnsNullWithoutFetch(): void
    {
        $fetcher = $this->createMock(ThemeMusicFetcherInterface::class);
        $fetcher->expects($this->never())->method('fetch');

        $resolver = new ThemeMusicResolver(
            $this->config(ThemeMusicConfig::SOURCE_OFF),
            new ThemeMediaFinder(),
            $fetcher,
            $this->logger(),
        );

        $this->assertNull($resolver->resolveForItem([
            'item_id' => 'series-9',
            'type' => 'series',
            'tvdb_id' => 81797,
        ]));
    }

    public function testLocalOnlySourceNeverFetchesPlex(): void
    {
        $fetcher = $this->createMock(ThemeMusicFetcherInterface::class);
        $fetcher->expects($this->never())->method('fetch');

        $resolver = new ThemeMusicResolver(
            $this->config(ThemeMusicConfig::SOURCE_LOCAL_ONLY),
            new ThemeMediaFinder(),
            $fetcher,
            $this->logger(),
        );

        // Series with a valid tvdb but NO local theme → local_only yields null.
        $this->assertNull($resolver->resolveForItem([
            'item_id' => 'series-9',
            'type' => 'series',
            'path' => $this->tmpRoot . '/nope/file.mkv',
            'tvdb_id' => 81797,
        ]));
    }

    public function testNonIntegerTvdbSkipsFetchAndReturnsNull(): void
    {
        $fetcher = $this->createMock(ThemeMusicFetcherInterface::class);
        $fetcher->expects($this->never())->method('fetch');

        $resolver = new ThemeMusicResolver(
            $this->config(ThemeMusicConfig::SOURCE_LOCAL_THEN_PLEX),
            new ThemeMediaFinder(),
            $fetcher,
            $this->logger(),
        );

        foreach (['abc', '12a', '-5', '', '0', null] as $bad) {
            $this->assertNull($resolver->resolveForItem([
                'item_id' => 'series-9',
                'type' => 'series',
                'tvdb_id' => $bad,
            ]), 'tvdb=' . var_export($bad, true));
        }
    }

    public function testMovieTypeNeverUsesPlexFallback(): void
    {
        $fetcher = $this->createMock(ThemeMusicFetcherInterface::class);
        $fetcher->expects($this->never())->method('fetch');

        $resolver = new ThemeMusicResolver(
            $this->config(ThemeMusicConfig::SOURCE_LOCAL_THEN_PLEX),
            new ThemeMediaFinder(),
            $fetcher,
            $this->logger(),
        );

        // Movie with a tvdb id but no local theme → no fetch, null.
        $this->assertNull($resolver->resolveForItem([
            'item_id' => 'movie-1',
            'type' => 'movie',
            'path' => $this->tmpRoot . '/nope/movie.mkv',
            'tvdb_id' => 81797,
        ]));
    }

    public function testMissingItemIdReturnsNull(): void
    {
        $fetcher = $this->createMock(ThemeMusicFetcherInterface::class);
        $fetcher->expects($this->never())->method('fetch');

        $resolver = new ThemeMusicResolver(
            $this->config(ThemeMusicConfig::SOURCE_LOCAL_THEN_PLEX),
            new ThemeMediaFinder(),
            $fetcher,
            $this->logger(),
        );

        $this->assertNull($resolver->resolveForItem(['type' => 'series', 'tvdb_id' => 81797]));
    }

    /**
     * Docs-truth grep-pin (phlix-server-metadata-045). The coroutine safety of
     * {@see \Phlix\Media\Metadata\ThemeMusic\StreamThemeMusicFetcher} comes
     * from {@see \Phlix\Server\Runtime\SwooleRuntime}'s curated network+sleep
     * hook allowlist — the catch-all mask is deliberately never enabled (it
     * crashed workers with general-protection faults in swoole.so). This pins
     * that no ThemeMusic source re-advertises the catch-all mask, and that the
     * fetcher cites the true allowlist basis.
     */
    public function testTheFetcherCitesTheCuratedHookAllowlistNotTheCatchAllMask(): void
    {
        $themeMusicDir = dirname(__DIR__, 5) . '/src/Media/Metadata/ThemeMusic';
        $forbiddenClaim = 'SWOOLE_HOOK_ALL';

        $advertising = [];
        foreach (glob($themeMusicDir . '/*.php') ?: [] as $source) {
            if (str_contains((string) file_get_contents($source), $forbiddenClaim)) {
                $advertising[] = basename($source);
            }
        }
        $this->assertSame(
            [],
            $advertising,
            'ThemeMusic sources must never cite the catch-all coroutine hook mask; '
            . 'the shipped mask is the curated network+sleep allowlist.'
        );

        $fetcher = (string) file_get_contents($themeMusicDir . '/StreamThemeMusicFetcher.php');
        $this->assertStringContainsString(
            'SAFE_HOOK_NAMES',
            $fetcher,
            'the fetcher must cite the curated hook-allowlist basis for its coroutine safety'
        );
    }

    /**
     * metadata-011: the fetcher's byte cap is pinned to the estate precedent
     * (phlix-shared TrashGuidesProvider MAX_RESPONSE_BYTES).
     */
    public function testFetcherResponseSizeCapMatchesTheEstatePrecedent(): void
    {
        $cap = (new \ReflectionClassConstant(StreamThemeMusicFetcher::class, 'MAX_RESPONSE_BYTES'))->getValue();

        $this->assertSame(33_554_432, $cap);
    }

    /**
     * metadata-011: over the cap the real stream transport returns null — the
     * fetcher's transport-failure surface — and a body of exactly the cap is
     * still accepted. This is the group-wide cap made live: the read is bounded
     * at cap+1 bytes, and the surplus byte convicts the response. The cache-
     * write refusal is the resolver's existing fetch-null arm (a null fetch
     * never reaches file_put_contents), which this closes end to end.
     */
    public function testOversizedFetchReturnsNullAndExactCapBodyIsAccepted(): void
    {
        $this->startByteServer();

        try {
            $fetcher = new StreamThemeMusicFetcher(null, 64);

            $oversized = $fetcher->fetch("http://127.0.0.1:{$this->byteServerPort}/bytes?n=69", 5);
            $this->assertNull($oversized, 'cap+5 bytes on the wire must abort the fetch');

            $atCap = $fetcher->fetch("http://127.0.0.1:{$this->byteServerPort}/bytes?n=64", 5);
            $this->assertIsString($atCap);
            $this->assertSame(64, strlen($atCap), 'exactly the cap is within bounds');
        } finally {
            $this->stopByteServer();
        }
    }

    /** @var resource|null */
    private $byteServerProc = null;

    private int $byteServerPort = 0;

    private string $byteServerDir = '';

    private function startByteServer(): void
    {
        $this->byteServerDir = sys_get_temp_dir() . '/phlix_themusic_cap_' . uniqid('', true);
        mkdir($this->byteServerDir, 0775, true);
        file_put_contents($this->byteServerDir . '/router.php', $this->byteRouterScript());

        $lastError = '';
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $port = $this->freeTcpPort();
            $out = $this->byteServerDir . "/server-{$attempt}.out";

            // `exec ` is load-bearing (house S315 law): without it
            // proc_terminate() would signal the shell while php -S keeps serving.
            $cmd = 'exec ' . implode(' ', array_map('escapeshellarg', [
                PHP_BINARY,
                '-S',
                "127.0.0.1:{$port}",
                $this->byteServerDir . '/router.php',
            ]));

            $proc = proc_open(
                $cmd,
                [0 => ['file', '/dev/null', 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $out, 'a']],
                $pipes,
            );
            $this->assertIsResource($proc, 'proc_open() refused to start the byte-cap fixture server');
            $this->byteServerProc = $proc;
            $this->byteServerPort = $port;

            if ($this->waitForByteReady()) {
                return;
            }

            $lastError = "port {$port}: " . (is_file($out) ? (string) file_get_contents($out) : '(no output)');
            $this->stopByteServer();
        }

        $this->fail("the byte-cap fixture server never became ready.\n{$lastError}");
    }

    private function byteRouterScript(): string
    {
        return <<<'PHP'
<?php
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '';
if ($uri === '/bytes') {
    header('Content-Type: application/octet-stream');
    echo str_repeat('a', max(0, (int) ($_GET['n'] ?? 0)));
    exit;
}
if ($uri === '/ready') {
    echo 'PAYLOAD-OK';
    exit;
}
http_response_code(500);
echo 'unexpected arm';
PHP;
    }

    private function waitForByteReady(): bool
    {
        $deadline = hrtime(true) + 10_000_000_000;
        $context = stream_context_create(['http' => ['timeout' => 1.0, 'ignore_errors' => true]]);
        while (hrtime(true) < $deadline) {
            if ($this->byteServerProc !== null && proc_get_status($this->byteServerProc)['running'] === false) {
                return false;
            }
            $body = @file_get_contents("http://127.0.0.1:{$this->byteServerPort}/ready", false, $context);
            if ($body === 'PAYLOAD-OK') {
                return true;
            }
            usleep(100_000);
        }

        return false;
    }

    private function stopByteServer(): void
    {
        if ($this->byteServerProc !== null) {
            $status = proc_get_status($this->byteServerProc);
            if ($status['running'] === true) {
                proc_terminate($this->byteServerProc, SIGTERM);
                $deadline = hrtime(true) + 5_000_000_000;
                while (hrtime(true) < $deadline && proc_get_status($this->byteServerProc)['running'] === true) {
                    usleep(50_000);
                }
                if (proc_get_status($this->byteServerProc)['running'] === true) {
                    proc_terminate($this->byteServerProc, SIGKILL);
                    usleep(200_000);
                }
            }
            proc_close($this->byteServerProc);
            $this->byteServerProc = null;
        }

        if ($this->byteServerDir !== '') {
            foreach (glob($this->byteServerDir . '/*') ?: [] as $file) {
                unlink($file);
            }
            @rmdir($this->byteServerDir);
            $this->byteServerDir = '';
        }
    }

    private function freeTcpPort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertIsResource($socket, "could not reserve a port: {$errstr} ({$errno})");
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        $this->assertGreaterThan(0, $port);

        return $port;
    }
}
