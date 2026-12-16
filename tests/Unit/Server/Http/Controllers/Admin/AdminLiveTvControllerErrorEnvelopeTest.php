<?php

/**
 * S-http-10 (finding phlix-server-http-013) law pins: every error arm of
 * AdminLiveTvController renders through the flat {error} envelope that the
 * openapi Error schema declares required — the controller's ~50 call sites
 * previously emitted only {success:false, message, [detail]}, so no `error`
 * key ever reached the wire for this surface.
 *
 * The pins are deliberately mutation-toothed on both halves of the law:
 *   - envelope: exact key order ['error','success','message' (,'detail')]
 *     with `error` carrying the human text (reverting error() to the legacy
 *     success/message payload reddens every arm);
 *   - 5xx-detail-never-on-wire (consolidated review C2): a SQL-shaped secret
 *     planted in a thrown PDOException must appear in the captured log and
 *     NOT ANYWHERE in the raw body (restoring 'detail' at 500+ reddens the
 *     wire belt; deleting the LoggerFactory arm reddens the log pin);
 *   - SPA keys survive: `success`/`message` ride every error and `detail`
 *     still rides 4xx — the phlix-ui LiveTV admin pages consume errors via
 *     ApiClient.extractError(), which prefers `message` and falls back to
 *     `error`; both carry the same text here, so displayed copy is unchanged.
 *
 * Arms chosen as representatives of every shape class across the controller:
 * validation 400 before any container lookup, not-found 404, catch-500 with
 * exception detail, and the streamChannel generic 500 that passes no detail
 * at all. A seam census pins the funnel itself: error() is the single place
 * the controller builds error responses, and the legacy
 * `(new Response())->status(...)->json(...)` construction is extinct.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 *
 * @package Phlix\Tests\Unit\Server\Http\Controllers\Admin
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Http\Controllers\Admin;

use PDOException;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\LiveTv\LiveTvManager;
use Phlix\Server\Http\Controllers\Admin\AdminLiveTvController;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\Response;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionMethod;

final class AdminLiveTvControllerErrorEnvelopeTest extends TestCase
{
    /**
     * SQL-shaped secret planted in a thrown exception message. It must never
     * be found in a response body, and must always be found in the log file.
     */
    private const MARKER = 'SQL:SELECT tuner_secret FROM live_tuners WHERE id = 0xDEADBEEF '
        . '[SECURE-MARKER-9c2e] SQLSTATE[HY000]: General error: 1146';

    private string $tempDir = '';
    private string $logPath = '';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        LoggerFactory::reset();
        // 2026-12-16 (PHPUnit 12, CI-serial Server corpus): a bare reset here left
        // the factory uninitialized; the next LoggerFactory::get() in this one-process
        // run belted its once-014 announcement into that test's captured output.
        // Restore the shipped config at the boundary: deterministic file-start, no fallback.
        LoggerFactory::init(dirname(__DIR__, 6) . '/config/logger.php');
        $this->tempDir = sys_get_temp_dir() . '/s_http10_livetv_env_' . uniqid('', true);
        mkdir($this->tempDir, 0775, true);
        $this->logPath = $this->tempDir . '/app.log';
        // Same captured-logger config shape AdminSettingsControllerErrorEnvelopeTest writes.
        file_put_contents(
            $this->tempDir . '/logger.php',
            "<?php\nreturn [\n"
            . "    'default' => 'file',\n"
            . "    'handlers' => [\n"
            . "        'file' => [\n"
            . "            'type' => 'stream',\n"
            . "            'path' => " . var_export($this->logPath, true) . ",\n"
            . "            'level' => 'debug',\n"
            . "        ],\n"
            . "    ],\n"
            . "];\n",
        );
        LoggerFactory::init($this->tempDir . '/logger.php');
    }

    #[\Override]
    protected function tearDown(): void
    {
        LoggerFactory::reset();
        // 2026-12-16 (PHPUnit 12, CI-serial Server corpus): a bare reset here left
        // the factory uninitialized; the next LoggerFactory::get() in this one-process
        // run belted its once-014 announcement into that test's captured output.
        // Restore the shipped config at the boundary: deterministic file-start, no fallback.
        LoggerFactory::init(dirname(__DIR__, 6) . '/config/logger.php');
        foreach (glob($this->tempDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tempDir);

        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // 400 arm — validation before any manager lookup
    // ------------------------------------------------------------------

    public function testMissingTunerIdFortyHundredCarriesFlatErrorKey(): void
    {
        $container = $this->createMock(ContainerInterface::class);
        $container->expects($this->never())->method('get');

        $response = (new AdminLiveTvController($container))->getTuner(new Request(), []);

        $this->assertSame(400, $response->statusCode);
        $body = json_decode($response->body, true);
        $this->assertIsArray($body);
        $this->assertSame(['error', 'success', 'message'], array_keys($body));
        $this->assertSame('Missing tuner ID', $body['error']);
        $this->assertFalse($body['success']);
        // The SPA display slot survives with the same human text.
        $this->assertSame('Missing tuner ID', $body['message']);
    }

    public function testValidationMessageFortyHundredCarriesFlatErrorKey(): void
    {
        $container = $this->createMock(ContainerInterface::class);
        $container->expects($this->never())->method('get');

        $request = new Request();
        $request->body = ['title' => 'No channel given'];

        $response = (new AdminLiveTvController($container))->createRecording($request, []);

        $this->assertSame(400, $response->statusCode);
        $body = json_decode($response->body, true);
        $this->assertIsArray($body);
        $this->assertSame(['error', 'success', 'message'], array_keys($body));
        $this->assertSame('channel_id, start_time, and end_time are required', $body['error']);
    }

    // ------------------------------------------------------------------
    // 404 arm — not-found
    // ------------------------------------------------------------------

    public function testTunerNotFoundFortyFourCarriesFlatErrorKey(): void
    {
        $manager = $this->createMock(LiveTvManager::class);
        $manager->method('getTuner')->willReturn(null);

        $response = (new AdminLiveTvController($this->containerWith($manager)))
            ->getTuner(new Request(), ['id' => 'tuner-404']);

        $this->assertSame(404, $response->statusCode);
        $body = json_decode($response->body, true);
        $this->assertIsArray($body);
        $this->assertSame(['error', 'success', 'message'], array_keys($body));
        $this->assertSame('Tuner not found', $body['error']);
        $this->assertFalse($body['success']);
        $this->assertSame('Tuner not found', $body['message']);
    }

    // ------------------------------------------------------------------
    // 500 catch arms — SQL detail logged server-side, never on the wire
    // ------------------------------------------------------------------

    public function testFiftyHundredCatchArmScrubsSqlDetailFromWireButLogsIt(): void
    {
        $manager = $this->createMock(LiveTvManager::class);
        $manager->method('getTuner')->willReturn(['id' => 'tuner-1']);
        $manager->method('deleteTuner')->willThrowException(new PDOException(self::MARKER));

        $response = (new AdminLiveTvController($this->containerWith($manager)))
            ->deleteTuner(new Request(), ['id' => 'tuner-1']);

        $this->assertSame(500, $response->statusCode);
        $body = json_decode($response->body, true);
        $this->assertIsArray($body);
        // No 'detail' key survives at 500+ (consolidated review C2).
        $this->assertSame(['error', 'success', 'message'], array_keys($body));
        $this->assertSame('Failed to delete tuner', $body['error']);
        $this->assertSame('Failed to delete tuner', $body['message']);
        $this->assertFalse($body['success']);
        // Belt: the marker (SQL text) may not appear ANYWHERE in the raw body.
        $this->assertStringNotContainsString('SECURE-MARKER-9c2e', $response->body);
        $this->assertStringNotContainsString('live_tuners', $response->body);
        $this->assertStringNotContainsString('SQL:', $response->body);

        $this->assertFileExists($this->logPath, '500 detail must be logged server-side');
        $log = (string) file_get_contents($this->logPath);
        $this->assertStringContainsString('LiveTV admin action failed: Failed to delete tuner', $log);
        $this->assertStringContainsString(self::MARKER, $log);
    }

    public function testFiftyHundredCatchArmOnGetScrubsSqlDetailFromWire(): void
    {
        $manager = $this->createMock(LiveTvManager::class);
        $manager->method('getTuner')->willThrowException(new PDOException(self::MARKER));

        $response = (new AdminLiveTvController($this->containerWith($manager)))
            ->getTuner(new Request(), ['id' => 'tuner-boom']);

        $this->assertSame(500, $response->statusCode);
        $body = json_decode($response->body, true);
        $this->assertIsArray($body);
        $this->assertSame(['error', 'success', 'message'], array_keys($body));
        $this->assertSame('Failed to get tuner', $body['error']);
        $this->assertStringNotContainsString('SECURE-MARKER-9c2e', $response->body);
        $log = (string) file_get_contents($this->logPath);
        $this->assertStringContainsString(
            'LiveTV admin action failed: Failed to get tuner',
            $log,
        );
    }

    // ------------------------------------------------------------------
    // Generic 500 that passes no detail at all (streamChannel)
    // ------------------------------------------------------------------

    public function testGenericFiveHundredWithoutDetailStillCarriesFlatErrorKey(): void
    {
        $manager = $this->createMock(LiveTvManager::class);
        $manager->method('tuneToChannel')->willReturn([]);

        $response = (new AdminLiveTvController($this->containerWith($manager)))
            ->streamChannel(new Request(), ['id' => 'channel-1']);

        $this->assertSame(500, $response->statusCode);
        $body = json_decode($response->body, true);
        $this->assertIsArray($body);
        $this->assertSame(['error', 'success', 'message'], array_keys($body));
        $this->assertSame('Failed to obtain stream URL', $body['error']);
        $this->assertArrayNotHasKey('detail', $body);
    }

    // ------------------------------------------------------------------
    // Seam — 4xx detail still rides the wire (authored validation text)
    // ------------------------------------------------------------------

    public function testSeamKeepsDetailOnFourXxArms(): void
    {
        $error = new ReflectionMethod(AdminLiveTvController::class, 'error');
        $error->setAccessible(true);

        /** @var Response $response */
        $response = $error->invoke(
            new AdminLiveTvController($this->createMock(ContainerInterface::class)),
            400,
            'Missing rule ID',
            'rule_id must be a non-empty string',
        );

        $this->assertSame(400, $response->statusCode);
        $body = json_decode($response->body, true);
        $this->assertIsArray($body);
        $this->assertSame(['error', 'success', 'message', 'detail'], array_keys($body));
        $this->assertSame('Missing rule ID', $body['error']);
        $this->assertSame('rule_id must be a non-empty string', $body['detail']);
    }

    // ------------------------------------------------------------------
    // Census — the seam is the single funnel; legacy construction extinct
    // ------------------------------------------------------------------

    public function testErrorSeamIsTheSingleResponseFunnel(): void
    {
        $source = (string) file_get_contents(
            (new ReflectionMethod(AdminLiveTvController::class, 'error'))->getFileName(),
        );

        // error() is the only place building error responses, and it routes
        // through the flat-envelope seam exactly once.
        $this->assertSame(1, substr_count($source, '->errorPlain('));
        // The legacy `(new Response())->status(...)->json($payload)` error
        // construction is extinct across the whole controller (no ->status(
        // call remains anywhere in the file).
        $this->assertSame(0, substr_count($source, '->status('));
        // ~50 arms keep calling the one funnel.
        $this->assertGreaterThanOrEqual(40, substr_count($source, '$this->error('));
    }

    public function testOpenapiErrorSchemaRequiresTheErrorKey(): void
    {
        $yaml = (string) file_get_contents(
            dirname(__DIR__, 6) . '/openapi.yaml',
        );

        $this->assertMatchesRegularExpression(
            '/^    Error:\n(?:.*\n)*?      required: \["error"\]/m',
            $this->extractErrorSchemaBlock($yaml),
            'openapi components Error schema must keep required: ["error"] '
            . '(the wire envelope this test pins satisfies it)',
        );
    }

    /**
     * Everything from the `Error:` schema key to the next top-level schema key.
     */
    private function extractErrorSchemaBlock(string $yaml): string
    {
        $start = strpos($yaml, "\n    Error:\n");
        $this->assertIsInt($start, 'openapi.yaml must define components.schemas.Error');

        $rest = substr($yaml, $start + 1);
        $next = preg_match('/^    [A-Za-z]/m', substr($rest, 6), $matches, PREG_OFFSET_CAPTURE);
        $block = $next === 1 ? substr($rest, 0, 6 + (int) $matches[0][1]) : $rest;

        return $block;
    }

    /**
     * Container double that answers exactly one LiveTvManager lookup per
     * action call (all tested arms resolve only this manager).
     */
    private function containerWith(LiveTvManager $manager): ContainerInterface
    {
        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->willReturnCallback(
            static fn (string $id) => $id === LiveTvManager::class ? $manager : null,
        );

        return $container;
    }
}
