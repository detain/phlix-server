<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Http;

use Phlix\Access\AccessScheduleService;
use Phlix\Auth\AuthManager;
use Phlix\Auth\SignedUrl;
use Phlix\Auth\UserProfileManager;
use Phlix\Auth\UserRepository;
use Phlix\Media\Library\ItemRepository;
use Phlix\Media\Library\RatingGate;
use Phlix\Media\Storage\ArtworkStorage;
use Phlix\Media\Storage\AvatarStorage;
use Phlix\Server\Core\Application;
use Phlix\Server\Http\Controllers\TranscodeFileServer;
use Phlix\Server\Http\FastPath\PreRouterFastPaths;
use Phlix\Server\Http\Middleware\AccessScheduleMiddleware;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\RequestAuthenticator;
use Phlix\Server\Http\Response;
use Phlix\Server\Workerman\HttpHandler;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionMethod;
use Workerman\Protocols\Http\Request as WorkermanRequest;

/**
 * S-http-027 — finding phlix-server-http-035: every filesize() on a served file is
 * read through a === false arm, never through an (int)/(string) cast.
 *
 * ## The window these four tests drive
 *
 * At each seat the size is taken AFTER an is_file() gate, so a file that is simply
 * gone answers the missing-file arm and the cast never sees false. What makes the
 * cast see false in production is the gap between those two moments: a Workerman
 * worker lives across requests, so is_file() can answer TRUE from PHP's per-process
 * stat cache while the inode has meanwhile been removed by another process (a
 * rescan, a job reaper, an operator rm). filesize() on that path answers either the
 * STALE cached size — the lie these seats used to put on the wire — or, once the
 * measurement is taken past the cache (the clearstatcache(true, $path) + @filesize()
 * + === false discipline
 * {@see \Phlix\Server\Workerman\FileBodySender::send()} already ships), false. The
 * fix is that second measurement; the tests below are the disagreement between the
 * two, and each one is red against the code it pins.
 *
 * ## The two harnesses, and why there are two
 *
 * Seats 1, 2 and 4 drive the real filesystem: warm this process's stat (and, for
 * seat 1, realpath) cache on a file, then remove the inode from a short-lived CHILD,
 * which cannot touch the parent's caches. The window that opens is fragile in one
 * direction worth naming: touching any path this process has NOT already cached —
 * constructing a mock, autoloading a class file, or invoking a PHPUnit test double —
 * drops the warmed entry, so every object the seat needs is built before the vanish
 * and nothing but the seat itself runs after it. The child leaves no marker file for
 * the same reason; the removal is asserted at the END, once the seat has answered.
 *
 * Seat 3 cannot use that harness: its leg necessarily invokes mocks (the item
 * lookup, the profile lookup) between the vanish and the gate, and by the time the
 * gate is reached the entry is gone — the seat then answers the honest missing-file
 * 404 and the test passes without ever reaching the arm. So seat 3 pins the same
 * disagreement on a filesystem double instead: {@see VanishingStatWrapper} reports
 * the file for the FIRST stat this process asks and a failed stat for every one
 * after it, which is exactly gate-true-then-measurement-false, without depending on
 * when PHP happens to drop a cache entry.
 */
final class FilesizeUnmeasurableArmTest extends TestCase
{
    private const BODY_BYTE = 'X';

    /** @var array<string, true> */
    private array $dirs = [];

    #[\Override]
    protected function tearDown(): void
    {
        foreach (array_keys($this->dirs) as $dir) {
            foreach (glob($dir . '/*') ?: [] as $entry) {
                @unlink($entry);
            }
            @rmdir($dir);
        }
        $this->dirs = [];
        if (in_array('phlix027gone', stream_get_wrappers(), true)) {
            stream_wrapper_unregister('phlix027gone');
        }
        SignedUrl::resetSharedForTesting();
    }

    /** @return string A directory only this test uses, removed in tearDown(). */
    private function tempDir(string $prefix): string
    {
        $dir = (string) realpath(sys_get_temp_dir()) . '/' . $prefix . bin2hex(random_bytes(6));
        mkdir($dir, 0o777, true);
        $this->dirs[$dir] = true;

        return $dir;
    }

    /**
     * Warm this process's stat and realpath caches on $path, then remove the inode
     * from a child process so the warmed entries survive. Call this LAST: anything
     * that touches a path this process has not already cached closes the window
     * again, which is why every object the seat needs is built before it.
     */
    private function vanishAfterWarmStat(string $path, int $bytes): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            self::markTestSkipped('pcntl_fork/posix_kill are required to remove a file out from under the stat cache.');
        }

        file_put_contents($path, str_repeat(self::BODY_BYTE, $bytes));
        clearstatcache();
        self::assertSame($bytes, filesize($path), 'the size must be measured while the file is there');
        // realpath() is cached separately from the stat, and serveStatic() consults
        // it first: warm both or the seat never reaches the arm under test.
        self::assertIsString(realpath($path));

        $pid = pcntl_fork();
        if ($pid === -1) {
            self::fail('pcntl_fork failed for the vanished-file harness');
        }

        if ($pid === 0) {
            // Child: drop the inode, then SIGKILL itself so no PHPUnit shutdown state
            // ever runs in it (the Ed25519KeyManagerTest idiom).
            @unlink($path);
            posix_kill(posix_getpid(), SIGKILL);
        }

        $status = 0;
        pcntl_waitpid($pid, $status);

        // The window is open only if this process still believes the file is there.
        self::assertTrue(is_file($path), 'the stat cache must still report the removed file');
        self::assertSame($bytes, @filesize($path), 'the cached size must still be the old one');
    }

    /** Proves the inode really went, once the seat under test has answered. */
    private function assertInodeWasRemoved(string $path): void
    {
        clearstatcache(true, $path);
        self::assertFalse(is_file($path), 'the child harness must actually have removed the file');
    }

    /**
     * Seat 1 — HttpHandler::serveStatic(), the HEAD arm that names the file's real
     * size in Content-Length. `(string) filesize()` rendered false as an EMPTY header
     * and a stale cached size as a truthful-looking one; the arm now declines the
     * request exactly as the missing file the guards above it do.
     */
    public function testStaticHeadDeclinesWhenTheFileSizeCannotBeMeasured(): void
    {
        $publicRoot = $this->tempDir('phlix-http027-static-');
        mkdir($publicRoot . '/assets/app', 0o777, true);
        $asset = $publicRoot . '/assets/app/gone-DaB12cd3.js';

        // Built before the vanish: creating these mocks writes class files, and a
        // path new to this process closes the window the seat is about to read.
        $handler = new HttpHandler(
            $this->createMock(ContainerInterface::class),
            new RequestAuthenticator($this->createMock(AuthManager::class)),
            $publicRoot,
            $this->createMock(Application::class),
            null,
        );
        $wr = new WorkermanRequest("HEAD /assets/app/gone-DaB12cd3.js HTTP/1.1\r\nHost: localhost\r\n\r\n");
        $serveStatic = new ReflectionMethod(HttpHandler::class, 'serveStatic');

        $this->vanishAfterWarmStat($asset, 2048);

        $reply = $serveStatic->invoke($handler, $wr);

        self::assertNull(
            $reply,
            'an unmeasurable static file must fall through to the dispatcher (which answers it)'
                . ' instead of shipping a HEAD whose Content-Length is empty or stale',
        );
        $this->assertInodeWasRemoved($asset);
    }

    /**
     * Seat 2 — TranscodeFileServer::serveJobFile(), the HLS/DASH/LiveTv file leg. Its
     * size read already sits behind a scoped clearstatcache() (the #13c ETag law), so
     * false was reachable here without changing the measurement; what was missing was
     * the arm, and the (int) cast turned it into a 0-length 200.
     */
    public function testTranscodeSegmentAnswersTheMissingFileArmWhenTheSizeCannotBeMeasured(): void
    {
        $jobDir = $this->tempDir('phlix-http027-job-');
        $segment = $jobDir . '/seg-1.m4s';

        // The trait is mixed into the HLS/DASH controllers; the anonymous host runs
        // the exact shipped serveJobFile() code path.
        $host = new class () {
            use TranscodeFileServer;
        };
        $request = new Request();
        $request->userId = 'u-http027';
        $serveJobFile = new ReflectionMethod($host, 'serveJobFile');

        $this->vanishAfterWarmStat($segment, 512);

        /** @var Response $response */
        $response = $serveJobFile->invoke($host, $request, $jobDir, 'seg-1.m4s');

        self::assertSame(404, $response->statusCode);
        self::assertStringContainsString('Segment not found', (string) $response->body);
        self::assertNull($response->filePath, 'an unmeasurable segment must not be attached as a body');
        $this->assertInodeWasRemoved($segment);
    }

    /**
     * Seat 3 — PreRouterFastPaths::serveMediaStream(), the direct-play leg. The size
     * feeds the Range window and the 416's Content-Range total, so an unmeasurable
     * file answers the same 404 its is_file()/is_readable() gate answers.
     *
     * Driven on the SESSION leg (a userId with no User-Agent: authorised without a
     * token verify, and passed straight through the stream-slot check) and against
     * {@see VanishingStatWrapper} rather than a real file — see the class docblock.
     * Harness per {@see PreRouterFastPathsStreamLimitTest}: RatingGate and
     * AccessScheduleMiddleware are final, so they are built for real over a scripted
     * Connection with no schedule windows.
     */
    public function testMediaStreamAnswersNotFoundWhenTheSizeCannotBeMeasured(): void
    {
        stream_wrapper_register('phlix027gone', VanishingStatWrapper::class);
        VanishingStatWrapper::$stats = [];
        $mediaPath = 'phlix027gone://movie-1.mp4';

        $repo = $this->createMock(ItemRepository::class);
        $repo->method('findById')->willReturn([
            'id' => 'movie-1',
            'type' => 'movie',
            'path' => $mediaPath,
        ]);
        $repo->method('effectiveContentRatingsForIds')->willReturn([]);

        $profiles = $this->createMock(UserProfileManager::class);
        $profiles->method('getActiveProfile')->willReturn(['id' => 'p1']);
        $profiles->method('getActiveRatingFilter')->willReturn(null);

        $users = $this->createMock(UserRepository::class);
        $users->method('findById')->willReturn(['id' => 'u1', 'is_admin' => 0]);

        $gate = new RatingGate($repo, $profiles, $users);

        // No windows in the schedule: this case tests the stream, not the gate.
        $noSchedule = $this->createMock(\Workerman\MySQL\Connection::class);
        $noSchedule->method('query')->willReturn([]);
        $unscheduled = new AccessScheduleMiddleware(new AccessScheduleService($noSchedule), $profiles);

        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->willReturnCallback(
            static fn (string $class): object => match ($class) {
                RatingGate::class => $gate,
                UserProfileManager::class => $profiles,
                AccessScheduleMiddleware::class => $unscheduled,
                default => $repo,
            },
        );

        $fastPaths = new PreRouterFastPaths(
            $this->createMock(ArtworkStorage::class),
            $this->createMock(AvatarStorage::class),
            $container,
        );

        $request = new Request();
        $request->method = 'GET';
        $request->path = '/media/movie-1/stream';
        $request->userId = 'u1';

        /** @var Response|null $response */
        $response = $fastPaths->dispatch($request);

        self::assertNotNull($response, 'the stream leg must answer, not fall through to the router');
        self::assertSame(404, $response->statusCode);
        self::assertSame('Media not found', (string) $response->body);
        self::assertNull($response->filePath, 'an unmeasurable stream must not be attached as a body');
        self::assertSame(
            ['gate', 're-measured'],
            VanishingStatWrapper::$stats,
            'the gate measured the file once and the guarded read re-measured it past the cache —'
                . ' a seat that trusts the cached entry never asks twice',
        );
    }

    /**
     * Seat 4 — Response::finalizeFileHeaders() (reached through materializeFileWindow()),
     * the CGI/HEAD mirror of Workerman's native withFile() header derivation. A
     * response object has no router to hand a 404 to, so its designed answer is the
     * one FileBodySender takes for the same condition: fabricate nothing. The
     * pre-existing is_file() guard already returns without a header block; an
     * unmeasurable size now joins it instead of advertising a length for bytes that
     * cannot be counted.
     */
    public function testFileBackedResponseFabricatesNoLengthWhenTheSizeCannotBeMeasured(): void
    {
        $dir = $this->tempDir('phlix-http027-response-');
        $path = $dir . '/payload.bin';

        $response = (new Response())->status(200)->withFile($path);

        $this->vanishAfterWarmStat($path, 4096);

        $materialized = $response->materializeFileWindow();

        self::assertArrayNotHasKey(
            'Content-Length',
            $materialized->headers,
            'an unmeasurable file must not be advertised with a length derived from a cast filesize()',
        );
        self::assertSame('', (string) $materialized->body);
        $this->assertInodeWasRemoved($path);
    }
}

/**
 * A filesystem double for the seat-3 test above: the FIRST stat this process asks
 * for any path it serves reports a regular file of
 * {@see self::$size} bytes, and every later one reports a failed stat. That is the
 * TOCTOU window the seat stands in — is_file() true, the size unmeasurable — made
 * deterministic instead of depending on when PHP happens to drop a cache entry.
 *
 * Each answer is logged with its role so the test can assert the seat really did ask
 * twice: a seat that trusts the cached entry asks once and ships the stale length.
 *
 * Declared beside its only consumer, the pattern phpcs-tests.xml keeps for test
 * doubles — that gate's header records 63 MultipleClasses errors as the corpus its
 * exclusion was measured against, a snapshot rather than a live count.
 */
final class VanishingStatWrapper
{
    /** @var list<string> One entry per url_stat() answer: 'gate' or 're-measured'. */
    public static array $stats = [];

    public static int $size = 1024;

    /** @var mixed The stream context, set by PHP when the wrapper is invoked. */
    public $context;

    /** @return array<string, int>|false */
    public function url_stat(string $path, int $flags): array|false
    {
        self::$stats[] = self::$stats === [] ? 'gate' : 're-measured';
        if (self::$stats !== ['gate']) {
            // PHP reads this as a failed stat; the seat's @filesize() is what
            // keeps it off the warning channel.
            return false;
        }

        return [
            'dev' => 0,
            'ino' => 1,
            'mode' => 0100644,
            'nlink' => 1,
            'uid' => function_exists('posix_getuid') ? posix_getuid() : 0,
            'gid' => function_exists('posix_getgid') ? posix_getgid() : 0,
            'rdev' => 0,
            'size' => self::$size,
            'mtime' => time(),
            'atime' => time(),
            'ctime' => time(),
            'blksize' => 4096,
            'blocks' => 2,
        ];
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$opened_path): bool
    {
        return false;
    }

    public function stream_read(int $count): string
    {
        return '';
    }

    public function stream_eof(): bool
    {
        return true;
    }

    /** The window never opens a stream: the seat declines before reading bytes. */
    public function stream_stat(): false
    {
        return false;
    }

    public function unlink(string $path): bool
    {
        return false;
    }
}
