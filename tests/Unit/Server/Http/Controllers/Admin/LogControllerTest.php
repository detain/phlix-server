<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Http\Controllers\Admin;

use Phlix\Server\Http\Controllers\Admin\LogController;
use Phlix\Server\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Unit coverage for the admin log viewer: listing, tailing, line clamping, and
 * — most importantly — that the `file` parameter cannot escape the log dir
 * (traversal / absolute path / non-.log).
 */
final class LogControllerTest extends TestCase
{
    private string $dir;

    #[\Override]
    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phlix_logtest_' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        file_put_contents($this->dir . '/app.log', "l1\nl2\nl3\nl4\nl5\n");
        file_put_contents($this->dir . '/error.log', "e1\ne2\n");
        // A non-log file + a secret outside the dir that traversal must not reach.
        file_put_contents($this->dir . '/notes.txt', "secret\n");
        file_put_contents(dirname($this->dir) . '/phlix_outside_secret', "TOPSECRET\n");
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach (['app.log', 'error.log', 'notes.txt', 'late.log'] as $f) {
            @unlink($this->dir . '/' . $f);
        }
        @unlink(dirname($this->dir) . '/phlix_outside_secret');
        @rmdir($this->dir);
    }

    /**
     * @param array<string, mixed> $query
     */
    private function req(array $query): Request
    {
        $r = new Request();
        $r->userId = 'admin-1';
        $r->query = $query;
        return $r;
    }

    public function testIndexListsOnlyLogFiles(): void
    {
        $controller = new LogController($this->dir);
        /** @var array{files: array<int, array<string, mixed>>} $body */
        $body = json_decode($controller->index(new Request(), [])->body, true);

        $names = array_map(
            static function (array $f): string {
                $name = $f['name'] ?? '';
                return is_string($name) ? $name : '';
            },
            $body['files'],
        );
        sort($names);
        $this->assertSame(['app.log', 'error.log'], $names); // notes.txt excluded
        $this->assertArrayHasKey('size', $body['files'][0]);
        $this->assertArrayHasKey('modified_at', $body['files'][0]);
    }

    public function testIndexSortsNewestFirstByIntegerMtime(): void
    {
        file_put_contents($this->dir . '/old.log', "o\n");
        touch($this->dir . '/app.log', 1_700_000_000);
        touch($this->dir . '/error.log', 1_900_000_000);
        touch($this->dir . '/old.log', 1_600_000_000);

        $controller = new LogController($this->dir);
        /** @var array{files: array<int, array<string, mixed>>} $body */
        $body = json_decode($controller->index(new Request(), [])->body, true);
        $names = array_column($body['files'], 'name');
        @unlink($this->dir . '/old.log');

        $this->assertSame(['error.log', 'app.log', 'old.log'], $names);
        $this->assertSame(date('c', 1_900_000_000), $body['files'][0]['modified_at']);
        $this->assertArrayNotHasKey('mtime', $body['files'][0]);
    }

    public function testTailReturnsLastNLines(): void
    {
        $controller = new LogController($this->dir);
        $resp = $controller->tail($this->req(['file' => 'app.log', 'lines' => '2']), []);

        $this->assertSame(200, $resp->statusCode);
        /** @var array<array-key, mixed> $body */
        $body = json_decode($resp->body, true);
        $this->assertSame(['l4', 'l5'], $body['lines']);
        $this->assertSame('app.log', $body['file']);
    }

    public function testTailDefaultsAndReturnsAllWhenFewerLines(): void
    {
        $controller = new LogController($this->dir);
        /** @var array<array-key, mixed> $body */
        $body = json_decode($controller->tail($this->req(['file' => 'error.log']), [])->body, true);
        $this->assertSame(['e1', 'e2'], $body['lines']);
    }

    #[DataProvider('maliciousFileNames')]
    public function testTailRejectsTraversalAndNonLogNames(string $file, int $expectedStatus): void
    {
        $controller = new LogController($this->dir);
        $resp = $controller->tail($this->req(['file' => $file]), []);
        $this->assertSame($expectedStatus, $resp->statusCode);
        // Never leaks the out-of-jail secret.
        $this->assertStringNotContainsString('TOPSECRET', $resp->body);
        $this->assertStringNotContainsString('secret', $resp->body);
    }

    /** @return array<string, array{0: string, 1: int}> */
    public static function maliciousFileNames(): array
    {
        return [
            'parent traversal'      => ['../phlix_outside_secret', 400],
            'absolute path'         => ['/etc/passwd', 400],
            'non-log extension'     => ['notes.txt', 400],
            'rolled-shard lookalike' => ['app.log.bak', 400],
            'nested traversal .log' => ['../../etc/shadow.log', 404],
            'empty'                 => ['', 400],
        ];
    }

    public function testMissingFileReturns404(): void
    {
        $controller = new LogController($this->dir);
        $resp = $controller->tail($this->req(['file' => 'nope.log']), []);
        $this->assertSame(404, $resp->statusCode);
    }

    public function testTailAllMergesEveryLogFileTaggedBySource(): void
    {
        $controller = new LogController($this->dir);
        /** @var array{files: array<int, mixed>, lines: array<int, string>, truncated: mixed} $body */
        $body = json_decode($controller->tailAll($this->req([]), [])->body, true);

        // Lists every .log file that was merged (notes.txt excluded).
        sort($body['files']);
        $this->assertSame(['app.log', 'error.log'], $body['files']);

        // Every source line appears, each prefixed with its file name.
        $joined = implode("\n", $body['lines']);
        $this->assertStringContainsString('app.log', $joined);
        $this->assertStringContainsString('error.log', $joined);
        foreach (['l1', 'l5', 'e1', 'e2'] as $needle) {
            $this->assertStringContainsString($needle, $joined);
        }
        // app.log (5) + error.log (2) = 7 merged lines.
        $this->assertCount(7, $body['lines']);
        $this->assertFalse($body['truncated']);
        // Never leaks the non-.log file.
        $this->assertStringNotContainsString('secret', $joined);
    }

    public function testTailAllOrdersByLeadingTimestampAcrossFiles(): void
    {
        // Two files whose timestamped lines interleave chronologically.
        file_put_contents(
            $this->dir . '/a.log',
            "[2026-05-15T10:00:00.000000-04:00] a.INFO: first\n"
            . "[2026-05-15T10:00:30.000000-04:00] a.INFO: third\n",
        );
        file_put_contents(
            $this->dir . '/b.log',
            "[2026-05-15T10:00:15.000000-04:00] b.INFO: second\n"
            . "[2026-05-15T10:00:45.000000-04:00] b.INFO: fourth\n",
        );

        $controller = new LogController($this->dir);
        /** @var array{lines: array<int, string>} $body */
        $body = json_decode($controller->tailAll($this->req([]), [])->body, true);
        $joined = implode("\n", $body['lines']);

        $this->assertLessThan(strpos($joined, 'second'), strpos($joined, 'first'));
        $this->assertLessThan(strpos($joined, 'third'), strpos($joined, 'second'));
        $this->assertLessThan(strpos($joined, 'fourth'), strpos($joined, 'third'));

        @unlink($this->dir . '/a.log');
        @unlink($this->dir . '/b.log');
    }

    public function testTailAllRespectsLineCap(): void
    {
        $controller = new LogController($this->dir);
        // app.log has 5, error.log 2 → 7 total; cap at 3.
        /** @var array{lines: array<int, mixed>, truncated: mixed} $body */
        $body = json_decode($controller->tailAll($this->req(['lines' => '3']), [])->body, true);

        $this->assertCount(3, $body['lines']);
        $this->assertTrue($body['truncated']);
    }

    /**
     * TTL boundary of the glob cache on the monotonic (hrtime(true) ns) clock:
     * a pinned clock proves the entry stays fresh for strictly less than the
     * 30 s ns band and re-globs exactly at the band. The cache must never
     * follow the wall clock (S-server-http-19 / phlix-server-http-038).
     */
    public function testGlobCacheTtlBoundaryOnMonotonicClock(): void
    {
        $ttlNs = 30 * 1_000_000_000;
        $nowNs = 0;
        $clock = static function () use (&$nowNs): int {
            return $nowNs;
        };

        $controller = new LogController($this->dir, $clock);

        // Warm the cache at t=0: app.log + error.log.
        /** @var array{files: array<int, mixed>} $warm */
        $warm = json_decode($controller->index(new Request(), [])->body, true);
        $this->assertCount(2, $warm['files']);

        // A new file lands after the cache was stamped.
        file_put_contents($this->dir . '/late.log', "n\n");

        // One nanosecond short of the band: still served from cache (hidden).
        $nowNs = $ttlNs - 1;
        /** @var array{files: array<int, mixed>} $fresh */
        $fresh = json_decode($controller->index(new Request(), [])->body, true);
        $this->assertCount(2, $fresh['files']);

        // Exactly at the band: strict-`<` expiry re-globs and late.log shows.
        $nowNs = $ttlNs;
        /** @var array{files: array<int, mixed>} $stale */
        $stale = json_decode($controller->index(new Request(), [])->body, true);
        $this->assertCount(3, $stale['files']);
        $names = array_column($stale['files'], 'name');
        $this->assertContains('late.log', $names);
    }

    /**
     * The stamp is forward-only monotonic ns: whatever the wall clock does in
     * between requests, a re-glob happens only when the pinned ns clock
     * crosses the TTL band — a 40 s cache can never be stretched or poisoned
     * by the clock running backwards the way `time()` allowed.
     */
    public function testGlobCacheTtlScalesWithMonotonicBand(): void
    {
        $nowNs = 1_000 * 1_000_000_000; // an arbitrary large monotonic epoch
        $clock = static function () use (&$nowNs): int {
            return $nowNs;
        };

        $controller = new LogController($this->dir, $clock);
        /** @var array{files: array<int, mixed>} $warm */
        $warm = json_decode($controller->index(new Request(), [])->body, true);
        $this->assertCount(2, $warm['files']);

        file_put_contents($this->dir . '/late.log', "n\n");

        // Still inside the band measured from the stamp: cache serves.
        $nowNs += 10 * 1_000_000_000;
        /** @var array{files: array<int, mixed>} $inside */
        $inside = json_decode($controller->index(new Request(), [])->body, true);
        $this->assertCount(2, $inside['files']);

        // Past the band: re-glob.
        $nowNs += 25 * 1_000_000_000;
        /** @var array{files: array<int, mixed>} $past */
        $past = json_decode($controller->index(new Request(), [])->body, true);
        $this->assertCount(3, $past['files']);

        @unlink($this->dir . '/late.log');
    }

    public function testRolledShardsAreListedAndTailable(): void
    {
        // once-013: SizeRotatingFileHandler keeps the active stream name
        // stable and rolls history to numeric shards (app.log.1, …). The
        // viewer used to hide every shard behind a bare `*.log` glob.
        file_put_contents($this->dir . '/app.log.1', "s1a\ns1b\n");
        file_put_contents($this->dir . '/app.log.2', "s2a\n");
        file_put_contents($this->dir . '/app.log.bak', "hidden\n");

        $controller = new LogController($this->dir);
        /** @var array{files: array<int, mixed>} $body */
        $body = json_decode($controller->index(new Request(), [])->body, true);
        $names = array_column($body['files'], 'name');
        sort($names);
        $this->assertSame(
            ['app.log', 'app.log.1', 'app.log.2', 'error.log'],
            $names,
            'numeric rolled shards are listed; foreign suffixes are not',
        );

        $tail = $controller->tail($this->req(['file' => 'app.log.1']), []);
        $this->assertSame(200, $tail->statusCode);
        /** @var array{file: string, lines: array<int, string>} $tailBody */
        $tailBody = json_decode($tail->body, true);
        $this->assertSame('app.log.1', $tailBody['file']);
        $this->assertSame(['s1a', 's1b'], $tailBody['lines']);

        /** @var array{files: array<int, mixed>, lines: array<int, string>} $all */
        $all = json_decode($controller->tailAll($this->req([]), [])->body, true);
        sort($all['files']);
        $this->assertContains('app.log.1', $all['files']);
        $this->assertStringContainsString('s2a', implode("\n", $all['lines']));
        $this->assertStringNotContainsString('hidden', implode("\n", $all['lines']));

        @unlink($this->dir . '/app.log.1');
        @unlink($this->dir . '/app.log.2');
        @unlink($this->dir . '/app.log.bak');
    }
}
