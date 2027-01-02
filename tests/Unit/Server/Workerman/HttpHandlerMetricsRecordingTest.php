<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Workerman;

use Phlix\Auth\AuthManager;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Server\Core\Application;
use Phlix\Server\Http\RequestAuthenticator;
use Phlix\Server\Workerman\HttpHandler;
use Phlix\Stats\Metrics\MetricsCollector;
use Phlix\Stats\Metrics\MetricsRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Request as WorkermanRequest;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 *
 * Pins the metrics-recording behaviour of {@see HttpHandler} — the per-request
 * `finally` hook that feeds {@see \Phlix\Stats\Metrics}. Two audit findings are
 * guarded here:
 *
 *  - #4: the recorded route must be a low-cardinality TEMPLATE (variable
 *    segments collapsed to `{id}`), not the raw path — otherwise every uuid
 *    mints its own route row and the cardinality cap folds everything into
 *    `__other__`.
 *  - #5 (and the finally/$request LOW): the recorder must persist the REAL
 *    captured status and read method/path from the always-defined Workerman
 *    request, so an early parse failure cannot corrupt the record.
 */
final class HttpHandlerMetricsRecordingTest extends TestCase
{
    private function makeHandler(?MetricsCollector $metrics): HttpHandler
    {
        $container = $this->createMock(ContainerInterface::class);
        $authenticator = new RequestAuthenticator($this->createMock(AuthManager::class));
        $application = $this->createMock(Application::class);

        return new HttpHandler(
            $container,
            $authenticator,
            '/var/www/phlix/public',
            $application,
            $metrics,
        );
    }

    /**
     * @param array{in?: int, out?: int} $bytes
     */
    private function makeConnection(array $bytes = []): TcpConnection
    {
        $conn = $this->createMock(TcpConnection::class);
        $conn->bytesRead = $bytes['in'] ?? 0;
        $conn->bytesWritten = $bytes['out'] ?? 0;

        return $conn;
    }

    private function makeRequest(string $method, string $path): WorkermanRequest
    {
        return new WorkermanRequest("{$method} {$path} HTTP/1.1\r\nHost: localhost\r\n\r\n");
    }

    /**
     * @return array{registry: MetricsRegistry, collector: MetricsCollector}
     */
    private function makeMetrics(bool $enabled = true): array
    {
        $registry = new MetricsRegistry();
        // Fixed clock so the drained bucket is deterministic.
        $collector = new MetricsCollector($registry, $enabled, static fn (): int => 1_725_000_000);

        return ['registry' => $registry, 'collector' => $collector];
    }

    private function invokeRecord(
        HttpHandler $handler,
        TcpConnection $conn,
        WorkermanRequest $wr,
        int $status,
        int $startIn = 0,
        int $startOut = 0,
    ): void {
        $m = new \ReflectionMethod(HttpHandler::class, 'recordRequestMetrics');
        // startTime is a monotonic hrtime(true) nanosecond reading (as captured in
        // __invoke); place it ~50 ms in the past so the elapsed millis are > 0.
        $m->invoke($handler, $conn, $wr, $status, hrtime(true) - 50_000_000, $startIn, $startOut);
    }

    private function invokeRouteTemplate(string $path): string
    {
        $m = new \ReflectionMethod(HttpHandler::class, 'routeTemplate');
        $result = $m->invoke(null, $path);
        self::assertIsString($result);

        return $result;
    }

    // --- routeTemplate() normalisation -------------------------------------

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function routeTemplateProvider(): array
    {
        return [
            'root'                 => ['/', '/'],
            'empty'                => ['', '/'],
            'static words kept'    => ['/api/v1/media', '/api/v1/media'],
            'uuid collapsed'       => [
                '/api/v1/media/550e8400-e29b-41d4-a716-446655440000/stream',
                '/api/v1/media/{id}/stream',
            ],
            'numeric id collapsed' => ['/photo/photos/12345/full', '/photo/photos/{id}/full'],
            'hex object id'        => ['/library/item/a1b2c3d4e5f6', '/library/item/{id}'],
            'vite asset hash'      => ['/assets/app/index-DaB12cd3.js', '/assets/app/{id}'],
            'season/episode kept'  => ['/library/show/s01e02', '/library/show/s01e02'],
            'version segment kept' => ['/api/v1/health', '/api/v1/health'],
            'stable asset kept'    => ['/favicon.ico', '/favicon.ico'],
            'quality token kept'   => ['/stream/1080p/master', '/stream/1080p/master'],
            // phlix-server-http-090: a plain route word carrying a trailing
            // version digit must survive templating even once it clears the
            // 8-char letter+digit line — the bare over-8 test used to fold
            // these into {id} and skew the cardinality labels.
            'systeminfo2 kept'     => ['/systeminfo2', '/systeminfo2'],
            'long word + digit kept' => ['/admin/dashboard2', '/admin/dashboard2'],
            'word + multichar digit kept' => ['/user/settings99', '/user/settings99'],
            // --- THE COLLAPSING DIRECTION, now pinned (S-http-045 r1 major) ---
            // The rows above pin only the side that stays literal, and the one
            // hex row (`a1b2c3d4e5f6`) has its digits INTERLEAVED with letters —
            // the single shape a trailing-digit carve-out can never touch. That
            // is how an unbounded `[0-9]*` run shipped while silently stopping
            // real ids from collapsing. Each row below is letters-then-digits
            // and clears 8 chars, so widening the version window again leaves
            // it verbatim and reddens these rows.
            'hex id with digit tail collapses' => [
                '/library/item/deadbeef00112233',
                '/library/item/{id}',
            ],
            'long decimal id collapses' => ['/media1234567', '/{id}'],
            'scan-shaped id collapses'  => ['/zzzzzzz99999', '/{id}'],
            // The carve-out is case-insensitive: the capitalised spelling of a
            // kept word must land on the SAME label as its lowercase form, not
            // a second rollup row.
            'capitalised word + digit kept' => ['/admin/SystemInfo2', '/admin/SystemInfo2'],
            // The version window is 1-2 digits. A 3-digit tail is an id even on
            // a word-shaped stem, so this row bounds the other direction.
            'stem + 3 digits collapses' => ['/Mixed123', '/{id}'],
        ];
    }

    #[DataProvider('routeTemplateProvider')]
    public function testRouteTemplateNormalisation(string $path, string $expected): void
    {
        self::assertSame($expected, $this->invokeRouteTemplate($path));
    }

    // --- the recorded label, measured AT THE SINK --------------------------

    /**
     * What {@see HttpHandler::__invoke()} actually hands the metrics backend.
     *
     * A correct `routeTemplate()` return value proves nothing on its own: the
     * only production caller is the `finally` leg of `__invoke()`, and the
     * S-http-045 r1 regression (an id-shaped hex segment recorded RAW, so every
     * object id minted its own cardinality row) was visible ONLY there. These
     * rows therefore drive the real request seam with a live collector and
     * assert the RECORDED label, rather than reconstructing it by reflection the
     * way `invokeRecord()` above does.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function recordedRouteLabelProvider(): array
    {
        return [
            'uuid collapses at the sink' => [
                '/api/v1/media/550e8400-e29b-41d4-a716-446655440000/stream',
                '/api/v1/media/{id}/stream',
            ],
            'hex id with digit tail collapses at the sink' => [
                '/library/item/deadbeef00112233',
                '/library/item/{id}',
            ],
            'long decimal id collapses at the sink' => ['/media1234567', '/{id}'],
            'version word stays literal at the sink' => ['/systeminfo2', '/systeminfo2'],
        ];
    }

    #[DataProvider('recordedRouteLabelProvider')]
    public function testRecordedRouteLabelIsTheTemplate(string $path, string $expectedLabel): void
    {
        ['registry' => $registry, 'collector' => $collector] = $this->makeMetrics();
        $handler = $this->makeHandler($collector);
        $logFile = $this->captureHttpLog();

        try {
            $handler->__invoke($this->makeConnection(), $this->makeRequest('GET', $path));
        } finally {
            LoggerFactory::reset();
            @unlink($logFile);
            @unlink(dirname($logFile) . '/logger.php');
            @rmdir(dirname($logFile));
        }

        $routes = $registry->drainRollups(1_725_000_000)['routes'];

        self::assertNotEmpty($routes, "GET {$path} must reach the sink even when no route owns it.");
        self::assertSame(
            $expectedLabel,
            $routes[0]['route'],
            "the label RECORDED for GET {$path} must be the collapsed template"
        );
    }

    // --- recordRequestMetrics() end-to-end ---------------------------------

    public function testRecordsNormalisedRouteAndByteDeltas(): void
    {
        ['registry' => $registry, 'collector' => $collector] = $this->makeMetrics();
        $handler = $this->makeHandler($collector);
        $conn = $this->makeConnection(['in' => 1_500, 'out' => 5_500]);
        $wr = $this->makeRequest('GET', '/api/v1/media/550e8400-e29b-41d4-a716-446655440000/stream');

        $this->invokeRecord($handler, $conn, $wr, 206, startIn: 500, startOut: 500);

        $drained = $registry->drainRollups(1_725_000_000);

        self::assertCount(1, $drained['routes']);
        $route = $drained['routes'][0];
        self::assertSame('GET', $route['method']);
        self::assertSame('/api/v1/media/{id}/stream', $route['route']);
        self::assertSame(1, $route['request_count']);
        self::assertSame(0, $route['error_count']);

        $overall = array_values($drained['overall'])[0];
        self::assertSame(1_000, $overall['bytes_in']);
        self::assertSame(5_000, $overall['bytes_out']);
        self::assertSame(1, $overall['request_count']);
    }

    public function testCapturedServerErrorStatusIncrementsErrorCount(): void
    {
        ['registry' => $registry, 'collector' => $collector] = $this->makeMetrics();
        $handler = $this->makeHandler($collector);

        $this->invokeRecord($handler, $this->makeConnection(), $this->makeRequest('POST', '/api/v1/scan'), 503);

        $overall = array_values($registry->drainRollups(1_725_000_000)['overall'])[0];
        self::assertSame(1, $overall['request_count']);
        self::assertSame(1, $overall['error_count'], 'A 5xx status must classify as an error.');
    }

    public function testCapturedRedirectStatusIsNotAnError(): void
    {
        ['registry' => $registry, 'collector' => $collector] = $this->makeMetrics();
        $handler = $this->makeHandler($collector);

        // A 302 (e.g. "/" -> "/app") must NOT count as an error, and previously
        // every request was hardcoded to 200 regardless of the real status.
        $this->invokeRecord($handler, $this->makeConnection(), $this->makeRequest('GET', '/'), 302);

        $overall = array_values($registry->drainRollups(1_725_000_000)['overall'])[0];
        self::assertSame(0, $overall['error_count']);
    }

    public function testDisabledCollectorRecordsNothing(): void
    {
        ['registry' => $registry, 'collector' => $collector] = $this->makeMetrics(enabled: false);
        $handler = $this->makeHandler($collector);

        $this->invokeRecord($handler, $this->makeConnection(['in' => 10, 'out' => 20]), $this->makeRequest('GET', '/x'), 200);

        $drained = $registry->drainRollups(1_725_000_000);
        self::assertSame([], $drained['routes']);
        self::assertSame([], $drained['overall']);
    }

    public function testNullCollectorIsANoOp(): void
    {
        $handler = $this->makeHandler(null);

        // Must not throw when no collector was injected (metrics-off construction).
        $this->invokeRecord($handler, $this->makeConnection(), $this->makeRequest('GET', '/x'), 200);

        $this->expectNotToPerformAssertions();
    }

    /**
     * Point the LoggerFactory at a temp stream file (HlsControllerTest's
     * captureHttpLog idiom) so the __invoke debug lines become assertable.
     */
    private function captureHttpLog(): string
    {
        $logDir = sys_get_temp_dir() . '/phlix-http009-log-' . uniqid('', true);
        mkdir($logDir, 0775, true);
        $logFile = $logDir . '/http.log';
        file_put_contents(
            $logDir . '/logger.php',
            "<?php\nreturn [\n"
            . "    'default' => 'file',\n"
            . "    'handlers' => [\n"
            . "        'file' => [\n"
            . "            'type' => 'stream',\n"
            . "            'path' => " . var_export($logFile, true) . ",\n"
            . "            'level' => 'debug',\n"
            . "        ],\n"
            . "    ],\n"
            . "];\n"
        );
        LoggerFactory::reset();
        LoggerFactory::init($logDir . '/logger.php');

        return $logFile;
    }

    public function testStartRequestParsedAndEndLogLinesShareOneUid(): void
    {
        // phlix-server-http-009: the uid was minted twice — START logged an
        // 8-hex mt_rand value, then a md5-derived 16-hex value OVERWROTE it
        // before the parse, so END never matched START and the pair could not
        // be correlated in the log. The uid is now assigned exactly once (16
        // hex chars from a CSPRNG) and every line shares it. Red at parent:
        // the START line carries an 8-hex id that fails the {16} pattern.
        $logFile = $this->captureHttpLog();

        try {
            $handler = $this->makeHandler(null);
            $handler->__invoke($this->makeConnection(), $this->makeRequest('GET', '/uid-census-42'));

            $log = (string) file_get_contents($logFile);
        } finally {
            LoggerFactory::reset();
            @unlink($logFile);
            @unlink(dirname($logFile) . '/logger.php');
            @rmdir(dirname($logFile));
        }

        self::assertSame(
            1,
            preg_match_all('/__invoke START GET \/uid-census-42 \[uid=([0-9a-f]{16})\]/', $log, $start),
            'START line with a 16-hex uid expected. Log head: ' . substr($log, 0, 400)
        );
        self::assertSame(
            1,
            preg_match_all('/__invoke Request parsed \[uid=([0-9a-f]{16})\]/', $log, $parsed),
            'Request parsed line with a 16-hex uid expected. Log head: ' . substr($log, 0, 400)
        );
        self::assertSame(
            1,
            preg_match_all('/__invoke END GET \/uid-census-42 \[uid=([0-9a-f]{16})\]/', $log, $end),
            'END line with a 16-hex uid expected. Log head: ' . substr($log, 0, 400)
        );

        self::assertSame($start[1][0], $parsed[1][0], 'the parsed line must reuse the START uid');
        self::assertSame($start[1][0], $end[1][0], 'END must correlate back to START by uid');
    }

    #[\Override]
    protected function tearDown(): void
    {
        parent::tearDown();
        // 2026-12-16 (PHPUnit 12, CI-serial Server corpus): this file points the logging
        // factory at a temp config; restore the shipped config at every test exit so the
        // next file in the one-process run never resolves a deleted path and belts its
        // zero-handler announcement into an innocent test.
        LoggerFactory::reset();
        LoggerFactory::init(dirname(__DIR__, 4) . '/config/logger.php');
    }
}
