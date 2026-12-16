<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Http\Controllers\Admin;

use Phlix\Common\Logger\LoggerFactory;
use Phlix\Hub\ClaimStatusResult;
use Phlix\Hub\HubClient;
use Phlix\Hub\RelayStateStore;
use Phlix\Server\Http\Controllers\Admin\AdminHubController;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\Response;
use PHPUnit\Framework\TestCase;

/**
 * Unit coverage for the S39 relay control surface on {@see AdminHubController}.
 *
 * The relay tunnel runs in a SEPARATE forked process; these endpoints must read
 * the cross-process state files (`relay-tunnel.state.json`,
 * `hub-heartbeat.state.json`) the forks write and persist the operator
 * kill-switch (`relay-control.json`) — NOT talk to a never-started
 * container-local `RelayConsumer`, run `exec('pgrep …')`, or scrape logs.
 *
 * Auth (401/403) is enforced by {@see \Phlix\Server\Http\Middleware\AdminMiddleware}
 * upstream and is covered by the middleware's own tests. The controller is
 * constructed with a null container + a seeded temp config dir, so the reads/
 * writes are exercised without any container wiring.
 */
final class AdminHubControllerTest extends TestCase
{
    private string $dir;

    /** @var string|false Saved PHLIX_RELAY_DISABLED env so tests can restore it. */
    private string|false $savedEnv;

    /** @var list<string> Throwaway logger dirs created by the E2W pins. */
    private array $loggerDirs = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/phlix-adminhub-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);

        // The kill-switch env var must be neutral for the default cases; save +
        // clear it so a leaked value from the host or another test cannot skew
        // the "disabled" reporting.
        $this->savedEnv = getenv('PHLIX_RELAY_DISABLED');
        putenv('PHLIX_RELAY_DISABLED');
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);

        if ($this->savedEnv === false) {
            putenv('PHLIX_RELAY_DISABLED');
        } else {
            putenv('PHLIX_RELAY_DISABLED=' . $this->savedEnv);
        }

        foreach ($this->loggerDirs as $dir) {
            foreach (glob($dir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
        $this->loggerDirs = [];
        LoggerFactory::reset();
        // PHPUnit 12.5.50 captures error_log per test: leave the factory
        // configured (repo handlers) instead of bare, so a later resolve in
        // this child never fires the once-014 belt notice as test output.
        \Phlix\Common\Logger\LoggerFactory::init(dirname(__DIR__, 6) . '/config/logger.php');

        parent::tearDown();
    }

    private function controller(): AdminHubController
    {
        // Null container: the relay control endpoints never need it — they read
        // and write files under $configDir.
        return new AdminHubController(null, $this->dir);
    }

    private function request(): Request
    {
        $request = new Request();
        $request->body = [];

        return $request;
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $body): array
    {
        $decoded = json_decode($body, true);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * A recent ISO-8601 `updatedAt`, i.e. one the S40 staleness gate accepts.
     *
     * The relay fork refreshes its state file on a fixed cadence, so a "tunnel
     * is up" fixture must be dated relative to NOW — a hard-coded calendar date
     * ages past the gate and silently stops meaning "a live fork wrote this".
     */
    private function fresh(int $secondsAgo = 0): string
    {
        return date('c', time() - $secondsAgo);
    }

    private function seedRelayState(string $json): void
    {
        file_put_contents($this->dir . '/' . RelayStateStore::RELAY_STATE_FILE, $json);
    }

    private function seedHeartbeatState(string $json): void
    {
        file_put_contents($this->dir . '/' . RelayStateStore::HEARTBEAT_STATE_FILE, $json);
    }

    // ---------------------------------------------------------------------
    // relayStatus — reads the seeded state file, not a live probe.
    // ---------------------------------------------------------------------

    public function testRelayStatusReadsSeededStateFile(): void
    {
        $updatedAt = $this->fresh();

        $this->seedRelayState(json_encode([
            'connected' => true,
            'active' => true,
            'reconnectAttempts' => 2,
            'activeSessions' => 4,
            'lastDisconnectTime' => '2026-07-23T10:00:00+00:00',
            'lastConnectError' => 'boom',
            'lastConnectErrorAt' => '2026-07-23T09:59:00+00:00',
            'updatedAt' => $updatedAt,
        ], JSON_THROW_ON_ERROR));

        $response = $this->controller()->relayStatus($this->request(), []);
        self::assertSame(200, $response->statusCode);

        $body = $this->decode($response->body);
        self::assertTrue($body['connected']);
        self::assertTrue($body['active']);
        self::assertSame(2, $body['reconnectAttempts']);
        self::assertSame(4, $body['activeSessions']);
        self::assertSame('2026-07-23T10:00:00+00:00', $body['lastDisconnectTime']);
        self::assertSame('boom', $body['lastConnectError']);
        self::assertSame('2026-07-23T09:59:00+00:00', $body['lastConnectErrorAt']);
        self::assertSame($updatedAt, $body['updatedAt']);
        self::assertFalse($body['disabled']);
        self::assertFalse($body['enrolled']);
        self::assertFalse($body['stale']);
    }

    public function testRelayStatusForcesAStaleTunnelDown(): void
    {
        // S40: the relay fork's state file survives its death, so a raw read
        // would keep answering "connected" forever after a SIGKILL.
        $this->seedRelayState(json_encode([
            'connected' => true,
            'active' => true,
            'reconnectAttempts' => 0,
            'activeSessions' => 4,
            'staleAfterSeconds' => 90,
            'updatedAt' => $this->fresh(3600),
        ], JSON_THROW_ON_ERROR));

        $body = $this->decode($this->controller()->relayStatus($this->request(), [])->body);
        self::assertFalse($body['connected']);
        self::assertFalse($body['active']);
        self::assertSame(0, $body['activeSessions']);
        self::assertTrue($body['stale']);
        self::assertStringContainsString('stale', (string) $body['lastConnectError']);
    }

    public function testRelayStatusReportsOfflineWhenStateFileMissing(): void
    {
        // No state file at all — a never-started fork must read as offline, not
        // throw and not 500.
        $response = $this->controller()->relayStatus($this->request(), []);
        self::assertSame(200, $response->statusCode);

        $body = $this->decode($response->body);
        self::assertFalse($body['connected']);
        self::assertFalse($body['active']);
        self::assertSame(0, $body['reconnectAttempts']);
        self::assertSame(0, $body['activeSessions']);
        self::assertNull($body['updatedAt']);
    }

    public function testRelayStatusReflectsPersistedKillSwitch(): void
    {
        $this->seedRelayState(json_encode(['connected' => true], JSON_THROW_ON_ERROR));
        (new RelayStateStore($this->dir))->setRelayDisabled(true);

        $body = $this->decode($this->controller()->relayStatus($this->request(), [])->body);
        self::assertTrue($body['disabled']);
    }

    public function testRelayStatusReflectsEnvKillSwitch(): void
    {
        putenv('PHLIX_RELAY_DISABLED=1');

        $body = $this->decode($this->controller()->relayStatus($this->request(), [])->body);
        self::assertTrue($body['disabled']);
    }

    public function testRelayStatusEnvKillSwitchAnswersTheSharedTrimLaw(): void
    {
        // SRV-ENVBOOL (E-04 convergence): the hand-rolled accept list here did
        // NOT trim, so `PHLIX_RELAY_DISABLED=" true"` answered OFF on this
        // endpoint while RelayTunnelBoot (which trims) answered ON — drift #6
        // of the same kill-switch. Under EnvConfig::bool() the padded truthy
        // word disables the tunnel. Disclosed flip class: padded TRUE words only.
        putenv('PHLIX_RELAY_DISABLED= true');
        $body = $this->decode($this->controller()->relayStatus($this->request(), [])->body);
        self::assertTrue($body['disabled'], 'padded truthy must mean disabled (SSOT trim law)');

        // Characterization legs — answers PRESERVED from the hand-rolled era
        // (green before and after the migration): falsy words, padding around
        // them, empty and junk all keep the kill-switch OFF. Junk gains only a
        // one-line error_log naming the knob (pinned by EnvConfigTest).
        putenv('PHLIX_RELAY_DISABLED=FALSE');
        $body = $this->decode($this->controller()->relayStatus($this->request(), [])->body);
        self::assertFalse($body['disabled'], 'a falsy word never disabled the tunnel');

        putenv('PHLIX_RELAY_DISABLED= false');
        $body = $this->decode($this->controller()->relayStatus($this->request(), [])->body);
        self::assertFalse($body['disabled'], 'padded falsy word keeps the falsy answer');

        putenv('PHLIX_RELAY_DISABLED=');
        $body = $this->decode($this->controller()->relayStatus($this->request(), [])->body);
        self::assertFalse($body['disabled'], 'empty reads not-provided, default OFF');

        // PHPUnit 12.5.50 captures error_log per test (TestCase.php:2537):
        // route the deliberate junk-read warning through a temp sink and
        // assert it there — the loud answer is product behavior under test,
        // not test output.
        $sink = tempnam(sys_get_temp_dir(), 'phlix-relaystatus-errlog-');
        $previous = ini_set('error_log', $sink);
        try {
            putenv('PHLIX_RELAY_DISABLED=maybe');
            $body = $this->decode($this->controller()->relayStatus($this->request(), [])->body);
            self::assertFalse($body['disabled'], 'junk answers the default (now loudly)');
        } finally {
            $log = (string) @file_get_contents($sink);
            ini_set('error_log', $previous);
            @unlink($sink);
        }
        self::assertStringContainsString(
            'neither a true word',
            $log,
            'the junk kill-switch read warns through the shared E-04 belt'
        );
    }

    public function testRelayStatusReportsEnrolledFromEnrollmentFile(): void
    {
        file_put_contents(
            $this->dir . '/hub-enrollment.json',
            json_encode(['server_id' => 'srv-1', 'hub_base_url' => 'https://hub.example'], JSON_THROW_ON_ERROR)
        );

        $body = $this->decode($this->controller()->relayStatus($this->request(), [])->body);
        self::assertTrue($body['enrolled']);
    }

    // ---------------------------------------------------------------------
    // relayDisable / relayEnable — honest levers, not fake {success:true} no-ops.
    // ---------------------------------------------------------------------

    public function testRelayDisablePersistsKillSwitchAndStatusReflectsIt(): void
    {
        $response = $this->controller()->relayDisable($this->request(), []);
        self::assertSame(200, $response->statusCode);

        $body = $this->decode($response->body);
        self::assertTrue($body['success']);
        self::assertTrue($body['disabled']);
        self::assertTrue($body['takesEffectOnReload']);

        // The flag is really persisted where the relay fork reads it.
        self::assertTrue((new RelayStateStore($this->dir))->isRelayDisabled());

        // And a subsequent status read reflects it.
        $status = $this->decode($this->controller()->relayStatus($this->request(), [])->body);
        self::assertTrue($status['disabled']);
    }

    public function testRelayEnableClearsKillSwitch(): void
    {
        (new RelayStateStore($this->dir))->setRelayDisabled(true);

        $response = $this->controller()->relayEnable($this->request(), []);
        self::assertSame(200, $response->statusCode);

        $body = $this->decode($response->body);
        self::assertTrue($body['success']);
        self::assertFalse($body['disabled']);
        self::assertTrue($body['takesEffectOnReload']);

        self::assertFalse((new RelayStateStore($this->dir))->isRelayDisabled());
        $status = $this->decode($this->controller()->relayStatus($this->request(), [])->body);
        self::assertFalse($status['disabled']);
    }

    public function testRelayEnableReportsEnvOverrideStillDisabled(): void
    {
        // The endpoint can clear the file flag but cannot unset an env kill-switch
        // — it must say so honestly rather than claim the relay is enabled.
        putenv('PHLIX_RELAY_DISABLED=1');

        $body = $this->decode($this->controller()->relayEnable($this->request(), [])->body);
        self::assertTrue($body['success']);
        self::assertTrue($body['disabled']);
        self::assertStringContainsStringIgnoringCase('environment', $body['message']);
    }

    public function testRelayEnableWhenNotEnrolledSaysSo(): void
    {
        $body = $this->decode($this->controller()->relayEnable($this->request(), [])->body);
        self::assertTrue($body['success']);
        self::assertFalse($body['enrolled']);
        self::assertStringContainsStringIgnoringCase('not paired', $body['message']);
    }

    public function testRelayEnableWhenEnrolledSaysWillReconnect(): void
    {
        file_put_contents(
            $this->dir . '/hub-enrollment.json',
            json_encode(['server_id' => 'srv-1', 'hub_base_url' => 'https://hub.example'], JSON_THROW_ON_ERROR)
        );

        $body = $this->decode($this->controller()->relayEnable($this->request(), [])->body);
        self::assertTrue($body['success']);
        self::assertTrue($body['enrolled']);
        self::assertFalse($body['disabled']);
        self::assertStringContainsStringIgnoringCase('reconnect', str_replace('(re)', 're', $body['message']));
    }

    public function testRelayEnableFailsWhenControlDirUnwritable(): void
    {
        $file = $this->dir . '/iam-a-file';
        file_put_contents($file, 'x');

        $controller = new AdminHubController(null, $file . '/cannot');
        $response = $controller->relayEnable($this->request(), []);

        self::assertSame(500, $response->statusCode);
        $body = $this->decode($response->body);
        self::assertFalse($body['success']);
    }

    public function testRelayDisableFailsWhenControlDirUnwritable(): void
    {
        // configDir under an existing FILE → the atomic write cannot land; the
        // load-bearing lever must report a genuine 500, not a fake success.
        $file = $this->dir . '/iam-a-file';
        file_put_contents($file, 'x');

        $controller = new AdminHubController(null, $file . '/cannot');
        $response = $controller->relayDisable($this->request(), []);

        self::assertSame(500, $response->statusCode);
        $body = $this->decode($response->body);
        self::assertFalse($body['success']);
    }

    // ---------------------------------------------------------------------
    // relayPing — persisted latency + connection state, never a live probe.
    // ---------------------------------------------------------------------

    public function testRelayPingReturnsPersistedLatencyNotLiveProbe(): void
    {
        $this->seedRelayState(json_encode([
            'connected' => true,
            'active' => true,
            'updatedAt' => $this->fresh(),
        ], JSON_THROW_ON_ERROR));
        $this->seedHeartbeatState(json_encode([
            'lastLatencyMs' => 42,
            'lastSuccessfulHeartbeat' => '2026-07-23T10:00:00+00:00',
        ], JSON_THROW_ON_ERROR));

        $response = $this->controller()->relayPing($this->request(), []);
        self::assertSame(200, $response->statusCode);

        $body = $this->decode($response->body);
        self::assertTrue($body['success']);
        self::assertTrue($body['connected']);
        self::assertTrue($body['active']);
        self::assertSame(42, $body['latencyMs']);
        self::assertSame('2026-07-23T10:00:00+00:00', $body['lastHeartbeatAt']);
        self::assertSame('persisted', $body['latencySource']);
        self::assertTrue(
            $body['heartbeatStale'],
            'that heartbeat snapshot carries no updatedAt, so it cannot be current'
        );
    }

    public function testRelayPingMarksAFreshHeartbeatAsNotStale(): void
    {
        $this->seedRelayState(json_encode([
            'connected' => true,
            'active' => true,
            'updatedAt' => $this->fresh(),
        ], JSON_THROW_ON_ERROR));
        $this->seedHeartbeatState(json_encode([
            'lastLatencyMs' => 42,
            'lastSuccessfulHeartbeat' => $this->fresh(30),
            'staleAfterSeconds' => 180,
            'updatedAt' => $this->fresh(30),
        ], JSON_THROW_ON_ERROR));

        $body = $this->decode($this->controller()->relayPing($this->request(), [])->body);
        self::assertSame(42, $body['latencyMs']);
        self::assertFalse($body['heartbeatStale']);
    }

    public function testRelayPingLatencyNullWhenNoHeartbeatRecorded(): void
    {
        // Connected, but no heartbeat state file yet (S40 not shipped / no beat
        // recorded) → honest null, not a fabricated timing.
        $this->seedRelayState(json_encode([
            'connected' => true,
            'active' => true,
            'updatedAt' => $this->fresh(),
        ], JSON_THROW_ON_ERROR));

        $body = $this->decode($this->controller()->relayPing($this->request(), [])->body);
        self::assertTrue($body['success']);
        self::assertNull($body['latencyMs']);
        self::assertSame('persisted', $body['latencySource']);
    }

    public function testRelayPingReturns409WhenTheStateFileIsStale(): void
    {
        // The tunnel "was" connected — but the fork stopped refreshing the file,
        // so ping must not answer success out of a frozen snapshot (S40).
        $this->seedRelayState(json_encode([
            'connected' => true,
            'active' => true,
            'staleAfterSeconds' => 90,
            'updatedAt' => $this->fresh(3600),
        ], JSON_THROW_ON_ERROR));

        $response = $this->controller()->relayPing($this->request(), []);
        self::assertSame(409, $response->statusCode);

        $body = $this->decode($response->body);
        self::assertFalse($body['connected']);
        self::assertStringContainsString('stale', (string) $body['lastConnectError']);
    }

    public function testRelayPingReturns409WhenNotConnected(): void
    {
        $this->seedRelayState(json_encode([
            'connected' => false,
            'active' => false,
            'lastConnectError' => 'handshake timeout',
            'lastConnectErrorAt' => '2026-07-23T09:00:00+00:00',
        ], JSON_THROW_ON_ERROR));

        $response = $this->controller()->relayPing($this->request(), []);
        self::assertSame(409, $response->statusCode);

        $body = $this->decode($response->body);
        self::assertFalse($body['success']);
        self::assertFalse($body['connected']);
        self::assertSame('handshake timeout', $body['lastConnectError']);
        self::assertSame('2026-07-23T09:00:00+00:00', $body['lastConnectErrorAt']);
    }

    public function testRelayPingReturns409WhenNoStateFile(): void
    {
        // No state file → not connected → 409, never a live probe / exception.
        $response = $this->controller()->relayPing($this->request(), []);
        self::assertSame(409, $response->statusCode);
        self::assertFalse($this->decode($response->body)['connected']);
    }

    // ---------------------------------------------------------------------
    // Regression guard: the relay control request path must not reintroduce a
    // blocking exec()/pgrep probe or a log-scrape in the resident event loop.
    // ---------------------------------------------------------------------

    public function testControllerHasNoBlockingExecOrLogScrapeInRequestPath(): void
    {
        $source = file_get_contents(
            dirname(__DIR__, 6) . '/src/Server/Http/Controllers/Admin/AdminHubController.php'
        );
        self::assertIsString($source);

        self::assertStringNotContainsString('exec(', $source, 'no shell exec() in the event loop');
        self::assertStringNotContainsString('pgrep', $source, 'no pgrep process probe');
        self::assertStringNotContainsString('proc_open', $source, 'no subprocess in the event loop');
        self::assertStringNotContainsString('popen(', $source, 'no popen() subprocess in the event loop');
        self::assertStringNotContainsString('passthru(', $source, 'no passthru() shell out in the event loop');
        self::assertStringNotContainsString('system(', $source, 'no system() shell out in the event loop');
        self::assertStringNotContainsString('events-', $source, 'no daily log-file scrape');
        self::assertStringNotContainsString('shell_exec', $source, 'no shell_exec in the event loop');
    }

    // ---------------------------------------------------------------------
    // INFO-SERVER-51 (E2 cluster, 2026-11-04): the raw-Throwable catch arms of
    // this controller must answer with the FIXED copy inside the byte-identical
    // 500 envelope `{success:false, message:<copy>}`, log class + cause to the
    // server-side stream, and NEVER echo $e->getMessage() onto the wire. At the
    // parent every arm below leaked the filesystem path or upstream prose of
    // the caught error into the admin JSON body (the estate R17-03 law, here
    // extended from the WS layer to HTTP; idiom = the cured
    // TranscodeController RuntimeException arm / M-SERVER-05 envelope test).
    // Zero new wire codes; status stays 500.
    // ---------------------------------------------------------------------

    /**
     * Drive an arm, assert the fixed wire copy, assert the caught exception's
     * own text (which embeds scratch paths / echoed input) appears nowhere in
     * the body, and assert it DID reach the captured log (class + message).
     *
     * @param array<string, mixed> $expectBody Decoded envelope expected verbatim.
     */
    private function assertE2WEnvelope(
        Response $response,
        string $logPath,
        string $expectContext,
        string $expectClass,
        string $leakNeedle,
        array $expectBody
    ): void {
        self::assertSame(500, $response->statusCode);
        self::assertSame($expectBody, json_decode((string) $response->body, true));
        self::assertStringNotContainsString($leakNeedle, (string) $response->body);

        $log = is_file($logPath) ? (string) file_get_contents($logPath) : '';
        self::assertStringContainsString($expectContext, $log, 'endpoint context reached the log');
        self::assertStringContainsString($expectClass, $log, 'exception class reached the log');
        self::assertStringContainsString($leakNeedle, $log, 'the cause itself is log-only, not wire');
    }

    /**
     * Run $drive while a proxy for the 'file' stream wrapper reports $path as
     * a present REGULAR file whose read is refused — the deterministic
     * stand-in for a real I/O failure that chmod-0222 cannot provide under
     * root (which reads any mode). The real file is laid down first, so the
     * truth the wrapper fabricates matches the disk; after the finally-
     * restore the bytes are readable again, proving the refusal was
     * wrapper-scoped. The window brackets exactly one controller call, and
     * both status endpoints touch only $path on the throw path.
     *
     * Two hazards this helper defuses, both observed on PHP 8.3:
     *  - PHPUnit turns the FIRST read warning into a TestStatus\Warning at
     *    some later point; if that autoload lands inside the window the
     *    proxy fails composer's stat checks and the class genuinely cannot
     *    load ('Class PHPUnit\Framework\TestStatus\Warning not found').
     *    The status vocabulary is therefore pre-loaded while the native
     *    wrapper is still in place.
     *  - stat results served by a userland wrapper land in PHP's per-request
     *    stat cache; clearstatcache() after the restore drops any poisoned
     *    entry so later is_file()/file_exists() calls see the disk again.
     *  - ANY class the driven code path autoloads mid-window dies on the
     *    proxy's failing open, and the endpoints' catch(Throwable) turns that
     *    death into the SAME byte-identical 500 — a pin passing for that wrong
     *    cause would stay green when the arm it convicts is reverted (test-
     *    order roulette under PHPUnit's randomized execution). Each calling
     *    test therefore primes its endpoint on an empty config dir FIRST, so
     *    Response + the json/catch machinery are provably warm before the
     *    window; the Response preload below documents the load-bearing class.
     *
     * @template T
     *
     * @param callable(): T $drive
     *
     * @return T
     */
    private function withUnreadableRegularFile(string $path, string $contents, callable $drive): mixed
    {
        if (!class_exists(\PHPUnit\Framework\TestStatus\Warning::class)) {
            self::fail('TestStatus\Warning must load outside the wrapper window');
        }
        class_exists(\PHPUnit\Framework\TestStatus\Notice::class);
        class_exists(\PHPUnit\Framework\TestStatus\Deprecation::class);
        class_exists(Response::class);
        // A suppressed read failure inside the window runs PHPUnit's error handler, which autoloads
        // ExcludeList and the Error\* wrappers - through the hijacked file:// they die and the
        // endpoint's catch turns that into a wrong-cause 500. Warm them before the window opens.
        class_exists(\PHPUnit\Util\ExcludeList::class);
        class_exists(\PHPUnit\Framework\Error\Warning::class);
        class_exists(\PHPUnit\Framework\Error\Notice::class);
        class_exists(\PHPUnit\Framework\Error\Deprecation::class);

        file_put_contents($path, $contents);

        AdminHubUnreadableFileWrapper::$blockedPath = $path;
        AdminHubUnreadableFileWrapper::$blockedSize = strlen($contents);

        // Proof the seed is natively readable BEFORE the window: after the priming call the engine stat
        // cache holds a negative entry for $path, so refresh it first. If the native layer cannot read
        // the file we seeded, no later 500 can be blamed on the wrapper's refusal.
        clearstatcache(true, $path);
        $seedOk = false !== file_get_contents($path);
        if (! $seedOk) {
            AdminHubUnreadableFileWrapper::$blockedPath = '';
            AdminHubUnreadableFileWrapper::$blockedSize = 0;

            self::fail('probe seed file not natively readable before window: ' . $path);
        }

        $unreg = stream_wrapper_unregister('file');
        $reg = stream_wrapper_register('file', AdminHubUnreadableFileWrapper::class);
        $wasBlocked = AdminHubUnreadableFileWrapper::$blockedPath;
        AdminHubUnreadableFileWrapper::$refusals = 0;

        try {
            if (! $unreg || ! $reg) {
                AdminHubUnreadableFileWrapper::$blockedPath = '';
                AdminHubUnreadableFileWrapper::$blockedSize = 0;

                return $drive();
            }

            try {
                return $drive();
            } catch (\Throwable $driveX) {
                fwrite(STDERR, 'DRIVEEX ' . get_class($driveX) . ': ' . $driveX->getMessage() . ' @ ' . $driveX->getFile() . ':' . $driveX->getLine() . "\n");

                throw $driveX;
            }
        } finally {
            stream_wrapper_restore('file');
            AdminHubUnreadableFileWrapper::$blockedPath = '';
            AdminHubUnreadableFileWrapper::$blockedSize = 0;
            clearstatcache(true);
            fwrite(STDERR, 'REGPROBE unreg=' . var_export($unreg, true) . ' reg=' . var_export($reg, true) . ' seed=' . var_export($seedOk, true) . ' refusals=' . AdminHubUnreadableFileWrapper::$refusals . "\n");
            AdminHubUnreadableFileWrapper::$blockedPath = $wasBlocked;
        }
    }

    /**
     * Point LoggerFactory at a throwaway stream handler (the estate
     * captured-logger idiom from AdminSettingsControllerErrorEnvelopeTest).
     */
    private function initCapturedLogger(): string
    {
        LoggerFactory::reset();
        // PHPUnit 12.5.50 captures error_log per test: leave the factory
        // configured (repo handlers) instead of bare, so a later resolve in
        // this child never fires the once-014 belt notice as test output.
        \Phlix\Common\Logger\LoggerFactory::init(dirname(__DIR__, 6) . '/config/logger.php');
        $dir = sys_get_temp_dir() . '/phlix-e2w-log-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        $this->loggerDirs[] = $dir;
        $logPath = $dir . '/app.log';
        file_put_contents(
            $dir . '/logger.php',
            "<?php\nreturn [\n"
            . "    'default' => 'file',\n"
            . "    'handlers' => [\n"
            . "        'file' => [\n"
            . "            'type' => 'stream',\n"
            . "            'path' => " . var_export($logPath, true) . ",\n"
            . "            'level' => 'debug',\n"
            . "        ],\n"
            . "    ],\n"
            . "];\n"
        );
        LoggerFactory::init($dir . '/logger.php');

        return $logPath;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function postBody(array $body): Request
    {
        $request = $this->request();
        $request->body = $body;

        return $request;
    }

    public function testHubPairRejectsNonHttpSchemeWith400(): void
    {
        $response = $this->controller()->hubPair(
            $this->postBody(['hubUrl' => 'file:///etc/passwd', 'serverName' => 'X']),
            []
        );

        $this->assertSame(400, $response->statusCode);
        $body = $this->decode($response->body);
        $this->assertFalse($body['success']);
        $this->assertSame('Hub URL must be an http:// or https:// URL.', $body['message']);
    }

    public function testHubCompleteRejectsNonHttpSchemeWith400(): void
    {
        foreach ([['gopher://h.test', 'https://h.test/jwks'], ['https://h.test', 'file:///x']] as [$hubUrl, $jwks]) {
            $response = $this->controller()->hubComplete(
                $this->postBody([
                    'enrollmentJwt' => 'jwt', 'hubJwksUrl' => $jwks, 'serverId' => 's', 'hubUrl' => $hubUrl,
                ]),
                []
            );

            $this->assertSame(400, $response->statusCode);
            $body = $this->decode($response->body);
            $this->assertSame(
                'Hub URL and hub JWKS URL must be http:// or https:// URLs.',
                $body['message']
            );
        }
        $this->assertFileDoesNotExist($this->dir . '/hub-enrollment.json');
    }

    /**
     * Controller whose HubClient is a mock returning $result from pollClaimStatus().
     * `$stored` flips true when storeEnrollment() is reached.
     */
    private function pollControllerReturning(ClaimStatusResult $result, bool &$stored): AdminHubController
    {
        $client = $this->getMockBuilder(HubClient::class)->disableOriginalConstructor()->getMock();
        $client->method('pollClaimStatus')->willReturn($result);
        $client->method('storeEnrollment')->willReturnCallback(function () use (&$stored): void {
            $stored = true;
        });
        $container = new class ($client) implements \Psr\Container\ContainerInterface {
            public function __construct(private object $client)
            {
            }

            #[\Override]
            public function get(string $id): mixed
            {
                return $this->client;
            }

            #[\Override]
            public function has(string $id): bool
            {
                return true;
            }
        };

        return new AdminHubController($container, $this->dir);
    }

    public function testHubPollRefusesToStoreANonHttpJwksUrlFromTheHub(): void
    {
        foreach (['file:///etc/passwd', 'javascript:alert(1)', 'gopher://h.test/jwks'] as $jwks) {
            $stored = false;
            $controller = $this->pollControllerReturning(
                new ClaimStatusResult(ClaimStatusResult::STATUS_CLAIMED, 'jwt', $jwks, 'srv-1'),
                $stored
            );
            $response = $controller->hubPoll(
                $this->postBody(['claimId' => 'abc123', 'hubUrl' => 'https://hub.test']),
                []
            );

            $this->assertSame(502, $response->statusCode, $jwks);
            $this->assertFalse($this->decode($response->body)['success']);
            $this->assertFalse($stored, 'non-http JWKS URL must never reach storeEnrollment()');
        }
    }

    public function testHubPollStoresAHttpsJwksUrl(): void
    {
        $stored = false;
        $controller = $this->pollControllerReturning(
            new ClaimStatusResult(
                ClaimStatusResult::STATUS_CLAIMED,
                'jwt',
                'https://hub.test/.well-known/jwks.json',
                'srv-1'
            ),
            $stored
        );
        $response = $controller->hubPoll(
            $this->postBody(['claimId' => 'abc123', 'hubUrl' => 'https://hub.test']),
            []
        );

        $this->assertSame(200, $response->statusCode);
        $this->assertTrue($stored);
    }

    public function testHubPairFailureAnswersFixedCopyAndLogsTheCause(): void
    {
        $logPath = $this->initCapturedLogger();
        // Corrupt key material: getOrCreateKeyPair() rejects the PEM and its
        // message quotes the ABSOLUTE key path — exactly the internal state a
        // leaking arm would have shipped to the admin client.
        file_put_contents($this->dir . '/hub-server-key.pem', 'e2w-not-a-pem');

        $response = $this->controller()->hubPair(
            $this->postBody(['hubUrl' => 'https://hub.e2w.test', 'serverName' => 'E2W']),
            []
        );

        $this->assertE2WEnvelope(
            $response,
            $logPath,
            'Admin hub endpoint failed: hub pair',
            'InvalidArgumentException',
            'hub-server-key.pem',
            ['success' => false, 'message' => 'Failed to start hub pairing.']
        );
    }

    public function testHubPollFailureAnswersFixedCopyAndLogsTheCause(): void
    {
        $logPath = $this->initCapturedLogger();

        // Malformed claimId: pollClaimStatus() parses it at its own boundary and
        // throws BEFORE any network — its message echoes the rejected token.
        $response = $this->controller()->hubPoll(
            $this->postBody(['claimId' => 'bad.id.e2w', 'hubUrl' => 'https://hub.e2w.test']),
            []
        );

        $this->assertE2WEnvelope(
            $response,
            $logPath,
            'Admin hub endpoint failed: hub poll',
            'HubClientException',
            'bad.id.e2w',
            ['success' => false, 'message' => 'Failed to poll claim status.']
        );
    }

    public function testHubCompleteFailureAnswersFixedCopyAndLogsTheCause(): void
    {
        $logPath = $this->initCapturedLogger();
        // configDir is a FILE: storeEnrollment() fails its temp-file step and
        // names the path it could not write into.
        $blockedDir = $this->dir . '/not-a-dir';
        file_put_contents($blockedDir, 'e2w');

        $response = (new AdminHubController(null, $blockedDir))->hubComplete(
            $this->postBody([
                'enrollmentJwt' => 'jwt',
                'hubJwksUrl' => 'https://hub.e2w.test/.well-known/jwks.json',
                'serverId' => 'srv-1',
                'hubUrl' => 'https://hub.e2w.test',
            ]),
            []
        );

        $this->assertE2WEnvelope(
            $response,
            $logPath,
            'Admin hub endpoint failed: hub complete',
            'RuntimeException',
            'not-a-dir',
            ['success' => false, 'message' => 'Failed to complete hub pairing.']
        );
    }

    public function testHubUnenrollDeletesTheEnrollmentFileAndReportsSuccess(): void
    {
        file_put_contents($this->dir . '/hub-enrollment.json', '{"server_id":"srv-1"}');

        $response = $this->controller()->hubUnenroll($this->request(), []);

        $this->assertSame(200, $response->statusCode);
        $this->assertSame(['success' => true], $this->decode($response->body));
        $this->assertFileDoesNotExist($this->dir . '/hub-enrollment.json');
    }

    public function testHubUnenrollIsIdempotentWhenNothingIsEnrolled(): void
    {
        // No file at all: the documented benign arm of the honest unlink —
        // absence IS "unenrolled", so success:true stands (no 500 theater).
        $response = $this->controller()->hubUnenroll($this->request(), []);

        $this->assertSame(200, $response->statusCode);
        $this->assertSame(['success' => true], $this->decode($response->body));
    }

    public function testHubUnenrollAnswersFixedCopyAndLogsTheCauseWhenRemovalIsRefused(): void
    {
        $logPath = $this->initCapturedLogger();
        // A DIRECTORY in the enrollment file's place: unlink() refuses with
        // EISDIR for every uid (root included), so the refused-removal branch
        // is deterministic without read-only mounts or privileges. The old arm
        // answered success:true over this doomed @unlink — success theater.
        $blocker = $this->dir . '/hub-enrollment.json';
        mkdir($blocker, 0700);

        try {
            $response = $this->controller()->hubUnenroll($this->request(), []);

            $this->assertE2WEnvelope(
                $response,
                $logPath,
                'Admin hub endpoint failed: hub unenroll',
                'RuntimeException',
                'could not be removed',
                ['success' => false, 'message' => 'Failed to unenroll from the hub.']
            );
            self::assertTrue(is_dir($blocker), 'a refused removal must leave the enrollment in place');
        } finally {
            @rmdir($blocker); // keep tearDown's @rmdir($this->dir) effective
        }
    }

    public function testHubStatusTreatsUnreadableEnrollmentAsAnErrorNotAsUnpaired(): void
    {
        // Absent → honest paired:false (never an error).
        $absent = $this->controller()->hubStatus($this->request(), []);
        $this->assertSame(200, $absent->statusCode);
        $this->assertSame(['paired' => false], $this->decode($absent->body));

        // Present but malformed JSON → still reported unpaired: a parse failure
        // is a shape statement, not an I/O failure (characterization pin).
        file_put_contents($this->dir . '/hub-enrollment.json', 'not-json');
        $malformed = $this->controller()->hubStatus($this->request(), []);
        $this->assertSame(200, $malformed->statusCode);
        $this->assertSame(['paired' => false], $this->decode($malformed->body));
        @unlink($this->dir . '/hub-enrollment.json');

        // Present but UNREADABLE (directory in the file's place): the old
        // reader returned null, so the SPA was told 'paired:false' over a
        // broken config — the lie this step kills. Now the fixed-copy 500.
        $blocker = $this->dir . '/hub-enrollment.json';
        mkdir($blocker, 0700);

        try {
            $unreadable = $this->controller()->hubStatus($this->request(), []);
            $this->assertSame(500, $unreadable->statusCode);
            $this->assertSame(
                ['success' => false, 'message' => 'Failed to load hub status.'],
                $this->decode($unreadable->body)
            );
            self::assertStringNotContainsString('paired', $unreadable->body);
            self::assertStringNotContainsString('unreadable', $unreadable->body);
            self::assertStringNotContainsString($this->dir, $unreadable->body);
        } finally {
            @rmdir($blocker);
        }
    }

    public function testSubdomainStatusTreatsUnreadableConfigAsAnErrorNotAsUnclaimed(): void
    {
        $absent = $this->controller()->subdomainStatus($this->request(), []);
        $this->assertSame(200, $absent->statusCode);
        $this->assertSame(['claimed' => false], $this->decode($absent->body));

        file_put_contents($this->dir . '/hub-subdomain.json', 'not-json');
        $malformed = $this->controller()->subdomainStatus($this->request(), []);
        $this->assertSame(200, $malformed->statusCode);
        $this->assertSame(['claimed' => false], $this->decode($malformed->body));
        @unlink($this->dir . '/hub-subdomain.json');

        // Present but UNREADABLE: 'claimed:false' over a broken config is the
        // same lie in the subdomain mirror of the reader — now a fixed-copy 500.
        $blocker = $this->dir . '/hub-subdomain.json';
        mkdir($blocker, 0700);

        try {
            $unreadable = $this->controller()->subdomainStatus($this->request(), []);
            $this->assertSame(500, $unreadable->statusCode);
            $this->assertSame(
                ['success' => false, 'message' => 'Failed to load subdomain status.'],
                $this->decode($unreadable->body)
            );
            self::assertStringNotContainsString('claimed', $unreadable->body);
            self::assertStringNotContainsString('unreadable', $unreadable->body);
            self::assertStringNotContainsString($this->dir, $unreadable->body);
        } finally {
            @rmdir($blocker);
        }
    }

    /**
     * S-server-http-23-r1 MINOR-1 conviction pin. The dir-blocker leg above
     * only ever reaches getHubEnrollment()'s `!is_file` guard — reverting the
     * real `file_get_contents() === false` arm to `return null` (mutation M3)
     * left the whole suite green. This drives that arm directly: a present
     * REGULAR file whose READ is refused (wrapper-proxied open failure) must
     * surface as the fixed-copy 500, never the `paired:false` lie.
     */
    public function testHubStatusReadRefusedEnrollmentFileFallsIntoTheFalseArm(): void
    {
        $path = $this->dir . '/hub-enrollment.json';
        $contents = '{"hub_base_url":"https://hub.invalid"}';
        $controller = $this->controller();
        $request = $this->request();

        // Prime OUTSIDE the window: absent file is the honest 200 path, and it
        // loads Response + json + the catch machinery on the native wrapper so
        // the 500 below cannot be a mid-window autoload death (see helper).
        $absent = $controller->hubStatus($request, []);
        self::assertSame(200, $absent->statusCode);
        self::assertSame(['paired' => false], $this->decode($absent->body));

        $unreadable = $this->withUnreadableRegularFile(
            $path,
            $contents,
            static function () use ($controller, $request): Response {
                @file_get_contents('/tmp/definitely-missing-probe-file-xyz');
                fwrite(STDERR, 'PROBEALIVE err=' . (error_get_last()['message'] ?? 'null') . "\n");

                return $controller->hubStatus($request, []);
            }
        );

        $this->assertSame(500, $unreadable->statusCode);
        $this->assertSame(
            ['success' => false, 'message' => 'Failed to load hub status.'],
            $this->decode($unreadable->body)
        );
        self::assertStringNotContainsString('paired', $unreadable->body);
        self::assertStringNotContainsString('unreadable', $unreadable->body);
        self::assertStringNotContainsString($this->dir, $unreadable->body);

        // The refusal was wrapper-scoped: the file on disk is intact and reads
        // normally once the native 'file' wrapper is restored.
        self::assertSame($contents, @file_get_contents($path));
    }

    /**
     * S-server-http-23-r1 MINOR-2 — MINOR-1's mirror for getSubdomainConfig():
     * a read refusal on a present regular config file must surface as the
     * fixed-copy 500, never `claimed:false` (reverting the `=== false` arm to
     * `return null` (mutation M5) reddens exactly this pin).
     */
    public function testSubdomainStatusReadRefusedConfigFileFallsIntoTheFalseArm(): void
    {
        $path = $this->dir . '/hub-subdomain.json';
        $contents = '{"subdomain":"honeypot"}';
        $controller = $this->controller();
        $request = $this->request();

        // Prime OUTSIDE the window (same autoload-warmth law as the hub pin).
        $absent = $controller->subdomainStatus($request, []);
        self::assertSame(200, $absent->statusCode);
        self::assertSame(['claimed' => false], $this->decode($absent->body));

        $unreadable = $this->withUnreadableRegularFile(
            $path,
            $contents,
            static fn (): Response => $controller->subdomainStatus($request, [])
        );

        $this->assertSame(500, $unreadable->statusCode);
        $this->assertSame(
            ['success' => false, 'message' => 'Failed to load subdomain status.'],
            $this->decode($unreadable->body)
        );
        self::assertStringNotContainsString('claimed', $unreadable->body);
        self::assertStringNotContainsString('unreadable', $unreadable->body);
        self::assertStringNotContainsString($this->dir, $unreadable->body);

        self::assertSame($contents, @file_get_contents($path));
    }

    public function testNoCatchArmEchoesExceptionTextOntoTheWire(): void
    {
        // Source tripwire for the arms no unit drive can reach deterministically
        // (hub unenroll / heartbeat, subdomain claim/release, relay enable/
        // disable/ping, port-forward enable/disable — the store is null-safe or
        // the vector is network-only). All 12 leak arms share one shape and now
        // share one exit: $this->internalFailure(). Reddening: ANY restored
        // `'message' => $e->getMessage()` or arm bypassing the helper.
        $source = file_get_contents(
            dirname(__DIR__, 6) . '/src/Server/Http/Controllers/Admin/AdminHubController.php'
        );
        self::assertIsString($source);

        // The ONLY remaining `'message' => $e->getMessage()` is the sanctioned
        // log-context line inside internalFailure() — one occurrence, server-side
        // only. A restored wire echo makes this 2+; a swallowed cause makes it 0.
        self::assertSame(1, substr_count($source, "'message' => " . '$' . "e->getMessage()"));
        self::assertSame(12, substr_count($source, 'return $this->internalFailure('));
        self::assertSame(1, substr_count($source, 'LoggerFactory::get(LogChannels::HTTP)->error('));
        self::assertStringContainsString("['exception' => get_class(\$e), 'message' => \$e->getMessage()]", $source);
    }
}

/**
 * Proxy for the 'file' stream wrapper used by AdminHubControllerTest's two
 * read-refusal pins: reports exactly one path as an existing regular file
 * (url_stat) while refusing to open it (stream_open returns false), so
 * `@file_get_contents()` yields false and error_get_last() carries the open
 * failure — the state production's `=== false` arms were written for.
 * Non-matching paths report absence; the registration window is a single
 * endpoint call that touches nothing else.
 *
 * url_stat returns numeric AND associative stat keys: the engine converts
 * the userland result through the named entries, and a numeric-only list
 * mis-parses (mode 0 → is_file() false), which would exercise the
 * `!is_file` guard instead of the read arm under test.
 */
final class AdminHubUnreadableFileWrapper
{
    /** @var resource|null Stream context (set by the engine; unused here). */
    public $context;

    /** Absolute path to report present-but-unreadable ('' blocks nothing). */
    public static string $blockedPath = '';

    /** Byte size to fabricate for the blocked path (keeps stat honest). */
    public static int $blockedSize = 0;

    /**
     * @return array<int|string, int>|false
     */
    public function url_stat(string $path, int $flags): array|false
    {
        if ($path !== self::$blockedPath) {
            return false;
        }

        $time = time();
        $numeric = [0, 0, 0100644, 1, 0, 0, 0, self::$blockedSize, $time, $time, $time, 4096, 8];
        $assoc = [
            'dev' => 0,
            'ino' => 0,
            'mode' => 0100644,
            'nlink' => 1,
            'uid' => 0,
            'gid' => 0,
            'rdev' => 0,
            'size' => self::$blockedSize,
            'atime' => $time,
            'mtime' => $time,
            'ctime' => $time,
            'blksize' => 4096,
            'blocks' => 8,
        ];

        return $numeric + $assoc;
    }

    public static int $refusals = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$opened_path): bool
    {
        ++AdminHubUnreadableFileWrapper::$refusals;

        return false;
    }
}
