<?php

/**
 * Phlix media server component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Workerman;

use Phlix\Auth\AuthManager;
use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Server\Core\Application;
use Phlix\Server\Http\RequestAuthenticator;
use Phlix\Server\Workerman\HttpHandler;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionMethod;
use ReflectionProperty;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Request as WorkermanRequest;

/**
 * S-http-044 (finding phlix-server-http-062): every debug-summary string in
 * HttpHandler::__invoke() must be BUILT only when a DEBUG record can actually
 * land on the HTTP channel — the shipped app.log floor is INFO (S130), so
 * before this fix the concatenations ran on every request and Monolog's
 * per-handler level filter dropped the result.
 *
 * The finding names four line-regions (START/parsed/preflight/static,
 * Application::dispatch pair, the WebPortalRouter + page-rendering group, and
 * the finally's END line); those four regions hold ELEVEN eager
 * `$httpLogger->debug(...)` call sites, and all eleven now sit inside
 * `if ($httpLogger->isDebug())` gates — the file's single gate idiom.
 *
 * ## What this class is, honestly
 *
 * A HYBRID pin, and the two halves certify different things:
 *
 *  - the BEHAVIOURAL tests drive a real `__invoke()` against a spy installed
 *    as the per-channel HTTP logger (LoggerFactory's private static map,
 *    reflection-set, exactly the seam the handler reads through): with
 *    isDebug() === false the spy's debug() must NEVER be reached (so neither
 *    the string nor the call is built — the arguments cannot be evaluated
 *    without the call), and with isDebug() === true the spy receives the
 *    exact five messages the happy dispatch path emits, byte-identical in
 *    shape to the pre-fix output (same literals, same uid correlation, END
 *    carries [duration=…ms]). One behavioural test additionally runs the REAL
 *    StructuredLogger against a temp stream file at the shipped INFO floor and
 *    asserts nothing lands there, and at a debug floor asserts START+END do.
 *  - the STRUCTURAL tests are source-shape pins, stated outright (the
 *    S-stream-033/http-031 honesty law): they read __invoke()'s source
 *    through Reflection, strip comments, collapse whitespace, and assert each
 *    of the eleven debug() call sites is immediately preceded by the gate,
 *    that the END site's duration BUILD (hrtime + round + concat) is inside
 *    the gate, and that all eleven message literals still exist verbatim.
 *    They certify the shape of the file, not runtime behavior — the spy
 *    half above is what observes the calls.
 *
 * Mutation proof recorded in the landing: un-gating any single site reddens
 * testNoDebugSummaryIsBuiltWhenDebugIsOff (the spy sees the call) AND
 * testEveryDebugCallSiteSitsDirectlyInsideTheIsDebugGate (the pair census
 * count drops below 11) — by name.
 */
final class HttpHandlerDebugGateTest extends TestCase
{
    /** The eleven debug() call sites the finding's four regions actually contain. */
    private const DEBUG_CALL_SITES = 11;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // The gate's whole contract is the handler-level floor, so this file
        // must not inherit a PHLIX_LOG_LEVEL a neighbouring knob test left
        // live in the shared process (R3-08 overrides every level-driven
        // handler when set).
        putenv(LogChannels::LOG_LEVEL_ENV . '=');
        putenv(LogChannels::LOG_LEVEL_ENV);
    }

    #[\Override]
    protected function tearDown(): void
    {
        parent::tearDown();
        putenv(LogChannels::LOG_LEVEL_ENV);
        // The spy tests replace the process-wide channel map; restore the
        // shipped config so the next file in the one-process run never
        // resolves a stubbed logger (same law as HttpHandlerMetricsRecordingTest).
        LoggerFactory::reset();
        LoggerFactory::init(dirname(__DIR__, 4) . '/config/logger.php');
    }

    // ------------------------------------------------------------------
    // Behavioural half: the gate decides whether debug() is reached at all.
    // ------------------------------------------------------------------

    public function testNoDebugSummaryIsBuiltWhenDebugIsOff(): void
    {
        $spy = $this->installLoggerSpy(false);

        // The gate is consulted per site, and the summary is never built:
        // a debug() call cannot happen because its argument expression lives
        // inside the gated branch. Five sites fire on this path (START,
        // parsed, dispatch, dispatch done, END-in-finally); the preflight,
        // static, portal and page-render sites are on early-return /
        // fall-through branches this request never takes.
        $spy->expects($this->exactly(5))->method('isDebug');
        $spy->expects($this->never())->method('debug');

        $this->invokeHandler();
    }

    public function testDebugOnEmitsTheUnchangedSummaryStrings(): void
    {
        $messages = [];
        $spy = $this->installLoggerSpy(true);
        $spy->method('debug')->willReturnCallback(
            static function (string|\Stringable $message) use (&$messages): void {
                $messages[] = (string) $message;
            }
        );

        $this->invokeHandler();

        // Happy path = START, Request parsed, dispatch, dispatch done, END.
        // Exactly five: no site double-fires, none is silently dropped.
        $this->assertCount(5, $messages, 'debug-on must emit every happy-path summary, once each');

        $this->assertMatchesRegularExpression(
            '/^HttpHandler\.__invoke START GET \/dbg-gate-\w+ \[uid=[0-9a-f]{16}\]$/',
            $messages[0]
        );
        $this->assertMatchesRegularExpression(
            '/^HttpHandler\.__invoke Request parsed \[uid=([0-9a-f]{16})\] \[userId=\]$/',
            $messages[1],
            $messages[1]
        );
        $this->assertStringStartsWith('HttpHandler.__invoke Application::dispatch [uid=', $messages[2]);
        $this->assertMatchesRegularExpression(
            '/^HttpHandler\.__invoke Application::dispatch done \[uid=[0-9a-f]{16}\] \[status=200\]$/',
            $messages[3]
        );
        $this->assertMatchesRegularExpression(
            '/^HttpHandler\.__invoke END GET \/dbg-gate-\w+ \[uid=[0-9a-f]{16}\] \[status=200\] \[duration=\d+(\.\d+)?ms\]$/',
            $messages[4],
            'END must carry the duration exactly as before the gate was added'
        );

        // The phlix-server-http-009 law still holds through the gates: one uid,
        // every line.
        preg_match_all('/\[uid=([0-9a-f]{16})\]/', implode("\n", $messages), $uids);
        $this->assertSame([$uids[1][0]], array_values(array_unique($uids[1])));
    }

    public function testRealLoggerAtShippedInfoFloorWritesNothingWhileDebugFloorWritesBothEnds(): void
    {
        // End-to-end through the REAL StructuredLogger/Monolog routing: an
        // INFO floor (the shipped app.log shape) receives no __invoke line;
        // a DEBUG floor receives START and END verbatim — the gate consults
        // the same level resolution Monolog uses, so the two agree.
        $infoLog = $this->pointFactoryAtFloor('info');
        try {
            $this->invokeHandler();
            $this->assertStringNotContainsString('__invoke', (string) @file_get_contents($infoLog));
        } finally {
            LoggerFactory::reset();
        }

        $debugLog = $this->pointFactoryAtFloor('debug');
        try {
            $this->invokeHandler();
            $written = (string) file_get_contents($debugLog);
            $this->assertStringContainsString('__invoke START', $written);
            $this->assertStringContainsString('__invoke END', $written);
            $this->assertMatchesRegularExpression(
                '/__invoke END GET \/dbg-gate-\w+ \[uid=[0-9a-f]{16}\] \[status=200\] \[duration=\d+(\.\d+)?ms\]/',
                $written
            );
        } finally {
            LoggerFactory::reset();
            @unlink($infoLog);
            @unlink(dirname($infoLog) . '/logger.php');
            @rmdir(dirname($infoLog));
            @unlink($debugLog);
            @unlink(dirname($debugLog) . '/logger.php');
            @rmdir(dirname($debugLog));
        }
    }

    // ------------------------------------------------------------------
    // Structural half: source-shape pins. See the class docblock — these
    // certify the file's shape; the spy tests above observe the behavior.
    // ------------------------------------------------------------------

    public function testEveryDebugCallSiteSitsDirectlyInsideTheIsDebugGate(): void
    {
        $body = $this->normalizedInvokeBody();

        $this->assertSame(
            self::DEBUG_CALL_SITES,
            substr_count($body, '$httpLogger->debug('),
            'the census of debug() call sites changed shape — update this pin DELIBERATELY'
        );
        $pairs = preg_match_all(
            '/if \(\$httpLogger->isDebug\(\)\) \{ '
            . '(?:\$durationMs = \(hrtime\(true\) - \$startTime\) \/ 1_000_000\.0; )?'
            . '\$httpLogger->debug\(/',
            $body,
        );
        $this->assertSame(
            self::DEBUG_CALL_SITES,
            $pairs,
            'every debug() call must sit directly inside an isDebug() gate (the END site may '
                . 'precede its call with the gated duration computation); an un-gated call '
                . 're-introduces the eager summary build (phlix-server-http-062)'
        );
        $this->assertSame(
            self::DEBUG_CALL_SITES,
            substr_count($body, '$httpLogger->isDebug()'),
            'exactly one gate per site, no shared gate block swallowing several sites'
        );
    }

    public function testTheEndDurationIsMeasuredAndFormattedInsideTheGate(): void
    {
        $body = $this->normalizedInvokeBody();

        // The perf claim specific to the END line: hrtime() + round() + concat
        // are ALL inside the gate — $durationMs has no reader outside it (the
        // metrics call below re-derives elapsed time from $startTime itself).
        $this->assertStringContainsString(
            'if ($httpLogger->isDebug()) { $durationMs = (hrtime(true) - $startTime) / 1_000_000.0;'
                . ' $httpLogger->debug(',
            $body,
            'the END summary build (hrtime, round, concat) must sit inside the isDebug() gate'
        );
        $this->assertStringNotContainsString(
            '$durationMs = (hrtime(true) - $startTime) / 1_000_000.0;',
            $this->normalizedInvokeBodyWithoutGates(),
            'no un-gated duration computation may remain in __invoke'
        );
    }

    public function testAllElevenDebugMessageLiteralsAreUnchanged(): void
    {
        // "debug output UNCHANGED when enabled" — pinned at the source level
        // for the six literals the happy-path spy cannot reach (preflight,
        // static, WebPortalRouter pair, page-rendering pair): the strings the
        // gate now wraps verbatim are the same ones the pre-fix code built.
        $literals = [
            'HttpHandler.__invoke START ',
            'HttpHandler.__invoke Request parsed',
            'HttpHandler.__invoke CORS preflight ',
            'HttpHandler.__invoke Static file served ',
            'HttpHandler.__invoke Application::dispatch [uid=',
            'HttpHandler.__invoke Application::dispatch done',
            'HttpHandler.__invoke WebPortalRouter::dispatch [uid=',
            'HttpHandler.__invoke WebPortalRouter::dispatch done',
            'HttpHandler.__invoke page rendering [uid=',
            'HttpHandler.__invoke page rendering done ',
            'HttpHandler.__invoke END ',
        ];

        $body = $this->normalizedInvokeBody();
        foreach ($literals as $literal) {
            $this->assertSame(
                1,
                substr_count($body, $literal),
                'debug summary literal drifted: ' . $literal
            );
        }
    }

    public function testIsDebugAgreesWithMonologLevelResolution(): void
    {
        // The gate's contract: isDebug() mirrors what debug() would really do
        // on the same instance — false under an INFO floor, true under DEBUG,
        // and latched (the handler calls it per request; the handler set is
        // frozen at construction, so the answer cannot drift mid-process).
        // The zero-handler case below would belt the once-014 stderr notice
        // into the test transcript (risky-output) whenever this file is the
        // first in the process to trigger it — route error_log() at a temp
        // file for the duration of the case.
        $errLog = sys_get_temp_dir() . '/phlix-http044-errlog-' . uniqid('', true) . '.log';
        $prev = (string) ini_get('error_log');
        ini_set('error_log', $errLog);

        try {
            $infoLogger = new StructuredLogger('test-isdebug', [
                'handlers' => ['file' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'info']],
            ]);
            $this->assertFalse($infoLogger->isDebug());

            $debugLogger = new StructuredLogger('test-isdebug', [
                'handlers' => ['file' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']],
            ]);
            $this->assertTrue($debugLogger->isDebug());

            $this->assertTrue(
                (new StructuredLogger('test-isdebug', []))->isDebug(),
                'the once-014 zero-handler stderr fallback sinks at Debug, so isDebug() must say true'
            );

            // Latching: the answer is memoised per instance (see $debugCapable).
            $ref = new ReflectionProperty(StructuredLogger::class, 'debugCapable');
            $this->assertIsBool($ref->getValue($debugLogger));
            $this->assertSame($debugLogger->isDebug(), $ref->getValue($debugLogger));
        } finally {
            ini_set('error_log', $prev);
            @unlink($errLog);
        }
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * Replace the process-wide HTTP channel logger with a mock StructuredLogger
     * whose isDebug() answers $debugCapable — the seam the handler reads
     * through (LoggerFactory::get() hands back exactly this map entry).
     */
    private function installLoggerSpy(bool $debugCapable): MockObject&StructuredLogger
    {
        $spy = $this->createMock(StructuredLogger::class);
        $spy->method('isDebug')->willReturn($debugCapable);

        $map = new ReflectionProperty(LoggerFactory::class, 'loggers');
        $map->setValue(null, [LogChannels::HTTP => $spy]);

        return $spy;
    }

    /**
     * Point the LoggerFactory at a temp stream-file config at the given floor
     * (the HttpHandlerMetricsRecordingTest captureHttpLog idiom, level
     * parameterized).
     */
    private function pointFactoryAtFloor(string $level): string
    {
        $logDir = sys_get_temp_dir() . '/phlix-http044-log-' . uniqid('', true);
        mkdir($logDir, 0775, true);
        $logFile = $logDir . '/http.log';
        file_put_contents(
            $logDir . '/logger.php',
            "<?php\nreturn [\n"
            . "    'handlers' => [\n"
            . "        'file' => [\n"
            . "            'type' => 'stream',\n"
            . "            'path' => " . var_export($logFile, true) . ",\n"
            . "            'level' => '" . $level . "',\n"
            . "        ],\n"
            . "    ],\n"
            . "];\n"
        );
        LoggerFactory::init($logDir . '/logger.php');

        return $logFile;
    }

    /**
     * Run one happy-path request through the real handler pipeline (mocked
     * collaborators, same shape as HttpHandlerMetricsRecordingTest).
     */
    private function invokeHandler(): void
    {
        $container = $this->createMock(ContainerInterface::class);
        $authenticator = new RequestAuthenticator($this->createMock(AuthManager::class));
        $application = $this->createMock(Application::class);

        $handler = new HttpHandler(
            $container,
            $authenticator,
            '/var/www/phlix/public',
            $application,
        );

        $connection = $this->createMock(TcpConnection::class);
        $connection->bytesRead = 0;
        $connection->bytesWritten = 0;

        $path = '/dbg-gate-' . bin2hex(random_bytes(4));
        $handler->__invoke(
            $connection,
            new WorkermanRequest("GET {$path} HTTP/1.1\r\nHost: localhost\r\n\r\n"),
        );
    }

    /**
     * The __invoke source, comments removed and whitespace run-collapsed —
     * STRUCTURAL helper; see the class docblock for what it can certify.
     */
    private function normalizedInvokeBody(): string
    {
        $reflection = new ReflectionMethod(HttpHandler::class, '__invoke');
        $lines = file((string) $reflection->getFileName());
        $this->assertIsArray($lines);

        $body = implode('', array_slice(
            $lines,
            $reflection->getStartLine() - 1,
            $reflection->getEndLine() - $reflection->getStartLine() + 1
        ));

        return $this->normalizedCode($body);
    }

    /**
     * Same normalization, with the gated debug blocks themselves removed, so
     * the residue can be searched for un-gated builds.
     */
    private function normalizedInvokeBodyWithoutGates(): string
    {
        $body = $this->normalizedInvokeBody();
        $gate = 'if ($httpLogger->isDebug()) {';
        while (true) {
            $at = strpos($body, $gate);
            if ($at === false) {
                break;
            }
            $depth = 0;
            $end = $at + strlen($gate);
            $len = strlen($body);
            while ($end < $len) {
                $ch = $body[$end];
                if ($ch === '{') {
                    $depth++;
                } elseif ($ch === '}') {
                    if ($depth === 0) {
                        break;
                    }
                    $depth--;
                }
                $end++;
            }
            $this->assertLessThan($len, $end, 'unbalanced braces in the normalized __invoke body');
            $body = substr($body, 0, $at) . substr($body, $end + 1);
        }

        return $body;
    }

    private function normalizedCode(string $source): string
    {
        // The reflection slice starts mid-class with no `<?php` tag — without
        // the prefix, token_get_all() lexes the WHOLE fragment as inline HTML
        // and the comment-stripping below silently does nothing (a comment
        // naming the gate would then count as a call site).
        $kept = '';
        foreach (\PhpToken::tokenize("<?php\n" . $source) as $token) {
            if (is_int($token->id) && ($token->id === T_COMMENT || $token->id === T_DOC_COMMENT)) {
                continue;
            }
            $kept .= $token->text;
        }

        return (string) preg_replace('/\s+/', ' ', $kept);
    }
}
