<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Installer;

use Phlix\Plugins\Exception\PluginInstallException;
use Phlix\Plugins\Installer\HttpInstaller;
use Phlix\Plugins\Util\RecursiveDelete;
use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\TestCase;

/**
 * M-SRV-38 (review campaign 2026-10-28, server__srphp M2): the installer used to
 * pull the whole remote artifact into worker memory with ONE uncapped
 * `file_get_contents()` and no named timeout — a hostile/compromised release
 * host answering with a multi-hundred-MB stream became one PHP string of that
 * size *plus* a second copy via `file_put_contents`, and the digest gate could
 * only reject the content AFTER the full body was already resident.
 *
 * The cure is the estate's own bounded-fetch idiom (the register's Exception 4
 * shape, `SsdpDiscovery::fetchOnceBounded()`): open with an explicit
 * `timeout`, reject a declared `Content-Length` over the cap BEFORE any body
 * is read, pump with a byte budget that stops at MAX_PACKAGE_BYTES + 1, and
 * release the temp file on overflow.
 *
 * The pins and what each kills:
 *  - testDeclaredContentLengthOverCapIsRejected — the header pre-check arm. On
 *    the parent this endpoint was a SUCCESSFUL 3-byte "download" (a forged
 *    Content-Length never reaches the byte budget through the old code at all),
 *    so the exception-type assertion is the red. Deleting only the pre-check
 *    redds it via the message: the body is 'abc' (3 bytes), so the capped pump
 *    would accept it and return the stub path.
 *  - testUnboundedStreamIsCutAtTheByteBudget — the pump arm (chunked body, no
 *    declared length). On the parent the whole 72 MiB became an in-memory
 *    string and the call returned normally; the exception assertion is the red.
 *  - the zero-residue ledger in both rejection arms kills deletion of the
 *    overflow `@unlink()` (house S439 discipline: the redirect path already
 *    learned this the hard way).
 *  - testStreamFetchOptionsCarryAnExplicitTimeoutAndZeroFollowBudget — the
 *    "named, not defaulted" arm: deleting `'timeout'` from the options, or
 *    rotating its value, or raising `max_redirects` off 1 redds it. The value
 *    is byte-pinned at 30 exactly like the sibling suites pin their law
 *    constants (a silent 0 — infinite — or 60 — inherited — is a law change).
 *  - testPumpArgumentIsOneBytePastThePackageCap — the budget ARGUMENT arm: an
 *    infinite stream can only be bounded by the read cap, which no behavioral
 *    leg can observe against a finite fixture, so it is pinned by source
 *    equality (house shape: the S440 guard's run-line pin).
 *  - testContentLengthExactlyAtTheCapIsAccepted — the boundary is INCLUSIVE:
 *    flipping the pre-check from `>` to `>=` redds it.
 *  - testSmallBodyStillStreamsToTheTempFile — vacuity control: the plumbing
 *    still fetches; a blanket rejection cannot satisfy the register quietly.
 *
 * plugins-069 scoping pair (finding phlix-server-plugins-069): the zero-residue
 * census used to `glob(sys_get_temp_dir().'/phlix_plugin_*')` and convict
 * whatever the shared /tmp held, so a parallel lane's (or the launcher's) own
 * installer temp files — same mint, same prefix, different process — could
 * redden THIS suite with no leak here at all. The census is now scoped to THIS
 * run's private sandbox: the fetch itself runs in a child php process spawned
 * with `TMPDIR` pointed at the sandbox (sys_get_temp_dir() is resolved at
 * process start — measured on 8.3.38, a runtime putenv() does NOT move it), so
 * every `phlix_plugin_*` file the installer mints lands INSIDE the census
 * scope while foreign shared-/tmp activity is invisible to it. The scoping is
 * pinned from BOTH sides — scoping, not gutting:
 *  - testCensusConvictsResidueUnderThisRunsOwnRecordedSandbox — TEETH: a file
 *    left under this run's own recorded prefix must still convict, as census
 *    data and through the shared assertion every rejection arm ends on.
 *    Gutting the census (asserting nothing) reddens here.
 *  - testForeignPhlixPluginResidueFromAnotherProcessCannotRedTheCensus —
 *    ISOLATION: the parallel-worker simulation — a foreign phlix_plugin_*
 *    file planted in the shared /tmp — must not move the census. Un-scoping
 *    the glob back to the shared /tmp reddens here.
 *  - the subject-in-scope pin inside testSmallBodyStillStreamsToTheTempFile —
 *    the installer's own live temp file must be enumerated by the census.
 *    Scoping the sandbox so far that the SUBJECT falls out of it (which would
 *    silently un-protect the S439 law this census exists for) reddens here.
 *
 * Venue mirrors the sibling HttpInstallerRedirectE2eTest (loopback `php -S`,
 * `exec` reassignment so proc_terminate signals the SERVER — house S315 law —
 * per-test fixture, hit-log ledger). The subject method is private: the
 * behavioral arms reach it through ReflectionMethod in a child process (the
 * TMPDIR redirect above), the source-equality pins through ReflectionMethod
 * in-process, the same seam that suite uses.
 */
final class HttpInstallerBoundedDownloadTest extends TestCase
{
    private const MAX_PACKAGE_BYTES = 67108864;

    private const FETCH_TIMEOUT_SECONDS = 30;

    private string $root = '';

    private string $base = '';

    private string $serverDir = '';

    /** the shared /tmp as the process sees it — where FOREIGN residue lives (plugins-069) */
    private string $realTmp = '';

    /**
     * this run's private temp dir — the census scope; named so it never
     * matches the guarded `phlix_plugin_*` pattern (plugins-069)
     */
    private string $tmpSandbox = '';

    /** path of the child fetch script written by setUp */
    private string $fetcher = '';

    /**
     * @var list<string> foreign /tmp files planted by the isolation pin;
     *                   unlinked in tearDown as belt to the body's finally
     */
    private array $foreignResidue = [];

    /** @var resource|null */
    private $serverProc = null;

    private int $serverPort = 0;

    private string $hitLog = '';

    /** @var list<string> sandbox phlix_plugin_* files present before each download call */
    private array $tempLedgerBefore = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->realTmp = sys_get_temp_dir();
        $this->root = $this->realTmp . '/phlix_http_bounded_' . uniqid('', true);
        $this->base = $this->root . '/var/plugins';
        $this->serverDir = $this->root . '/server';
        $this->hitLog = $this->root . '/hits.log';
        // plugins-069: the census scope. A child spawned with TMPDIR here is
        // the only way to move the installer's tempnam at runtime —
        // sys_get_temp_dir() is fixed at process start. Under $root so
        // tearDown's RecursiveDelete owns it with everything else.
        $this->tmpSandbox = $this->root . '/tmp';
        $this->fetcher = $this->root . '/fetcher.php';
        mkdir($this->base, 0775, true);
        mkdir($this->serverDir, 0775, true);
        mkdir($this->tmpSandbox, 0700, true);
        file_put_contents($this->serverDir . '/router.php', $this->routerScript());
        file_put_contents($this->fetcher, $this->fetcherScript());
        touch($this->hitLog);

        $this->startServer();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->stopServer();
        // Belt-and-braces for the isolation pin's planted foreign file: the
        // test body removes it in `finally`, but a RED assertion before that
        // point must never leave a shared-/tmp phlix_plugin_* file for the
        // next lane's census to trip over — that litter is exactly what
        // plugins-069 exists to stop producing.
        foreach ($this->foreignResidue as $file) {
            @unlink($file);
        }
        $this->foreignResidue = [];
        if ($this->root !== '') {
            RecursiveDelete::remove($this->root);
        }
        parent::tearDown();
    }

    private function routerScript(): string
    {
        // The hit-log path is baked in with var_export (the php -S router
        // receives no usable $argv for extra args). Every served request
        // appends its path there. The caps are baked in as plain literals:
        // the fixture must not import production constants, or a rotation of
        // the constant would silently rotate the fixture's meaning too.
        $hitsExport = var_export($this->hitLog, true);
        $cap = self::MAX_PACKAGE_BYTES;
        $overCap = $cap + 1;

        return <<<PHP
<?php
\$uri = parse_url(\$_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '';
file_put_contents({$hitsExport}, \$uri . "\\n", FILE_APPEND);
if (\$uri === '/claims-huge') {
    header('Content-Length: 99999999999');
    echo 'abc';
    exit;
}
if (\$uri === '/claims-at-cap') {
    header('Content-Length: {$cap}');
    echo 'abc';
    exit;
}
if (\$uri === '/claims-over-cap') {
    header('Content-Length: {$overCap}');
    echo 'abc';
    exit;
}
if (\$uri === '/unbounded') {
    // No Content-Length: chunked output, 9 x 8 MiB = 72 MiB total — just over
    // the byte budget with a margin. connection_aborted() ends the pump as
    // soon as the client stops reading; the loop ceiling keeps the fixture
    // self-terminating even if the abort signal lags.
    header('Content-Type: application/octet-stream');
    for (\$i = 0; \$i < 9; \$i++) {
        echo str_repeat('A', 8388608);
        flush();
        if (connection_aborted()) {
            break;
        }
    }
    exit;
}
echo 'PAYLOAD-OK';
PHP;
    }

    private function fetcherScript(): string
    {
        // The child that runs downloadToTemp under the TMPDIR this test
        // spawns it with (argv: autoload, plugins base, URL). Verdict on
        // stdout: "OK\n<path>" or "ERR\n<class>\n<message>"; anything else
        // exits non-zero with the reason on stderr. The child exists because
        // sys_get_temp_dir() is resolved at process start — the only runtime
        // lever on where tempnam() lands is the environment of a fresh
        // process. The logger is null on purpose: downloadToTemp's rejection
        // arms never log, and the lazy logger() path must not fire here.
        return <<<'PHP'
<?php

declare(strict_types=1);

$autoload = $argv[1] ?? '';
if (!is_string($autoload) || !is_file($autoload)) {
    fwrite(STDERR, "fetcher: autoload not found\n");
    exit(2);
}
require $autoload;

$base = (string) ($argv[2] ?? '');
$url = (string) ($argv[3] ?? '');

$installer = new \Phlix\Plugins\Installer\HttpInstaller($base, null);
$method = new \ReflectionMethod(\Phlix\Plugins\Installer\HttpInstaller::class, 'downloadToTemp');

try {
    $result = $method->invoke($installer, $url);
    if (!is_string($result)) {
        fwrite(STDERR, 'fetcher: downloadToTemp returned ' . get_debug_type($result) . "\n");
        exit(3);
    }
    fwrite(STDOUT, "OK\n" . $result . "\n");
    exit(0);
} catch (\Phlix\Plugins\Exception\PluginInstallException $e) {
    fwrite(STDOUT, "ERR\n" . get_class($e) . "\n" . $e->getMessage() . "\n");
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, 'fetcher: unexpected ' . get_class($e) . ': ' . $e->getMessage() . "\n");
    exit(4);
}
PHP;
    }

    private function startServer(): void
    {
        $lastError = '';
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $port = $this->freePort();
            $out = $this->root . "/server-{$attempt}.out";

            // `exec ` is load-bearing (house S315 law, see the sibling suite):
            // without it proc_terminate() would signal the shell while
            // php -S keeps serving.
            $cmd = 'exec ' . implode(' ', array_map('escapeshellarg', [
                PHP_BINARY,
                '-S',
                "127.0.0.1:{$port}",
                $this->serverDir . '/router.php',
                $this->hitLog,
            ]));

            $proc = proc_open(
                $cmd,
                [0 => ['file', '/dev/null', 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $out, 'a']],
                $pipes,
            );
            $this->assertIsResource($proc, 'proc_open() refused to start the bounded-download fixture server');
            $this->serverProc = $proc;
            $this->serverPort = $port;

            if ($this->waitForReady()) {
                return;
            }

            $lastError = "port {$port}: " . (is_file($out) ? (string) file_get_contents($out) : '(no output)');
            $this->stopServer();
        }

        $this->fail("the bounded-download fixture server never became ready.\n{$lastError}");
    }

    private function waitForReady(): bool
    {
        $deadline = microtime(true) + 10.0;
        $context = stream_context_create(['http' => ['timeout' => 1.0, 'ignore_errors' => true]]);
        while (microtime(true) < $deadline) {
            if ($this->serverProc !== null && proc_get_status($this->serverProc)['running'] === false) {
                return false;
            }
            $body = @file_get_contents("http://127.0.0.1:{$this->serverPort}/ok", false, $context);
            if ($body === 'PAYLOAD-OK') {
                // The readiness probe itself hit /ok — reset the ledger so each
                // arm asserts on requests IT made.
                $this->resetHits();

                return true;
            }
            usleep(100_000);
        }

        return false;
    }

    private function stopServer(): void
    {
        if ($this->serverProc === null) {
            return;
        }
        $status = proc_get_status($this->serverProc);
        if ($status['running'] === true) {
            proc_terminate($this->serverProc, SIGTERM);
            $deadline = microtime(true) + 5.0;
            while (microtime(true) < $deadline && proc_get_status($this->serverProc)['running'] === true) {
                usleep(50_000);
            }
            if (proc_get_status($this->serverProc)['running'] === true) {
                proc_terminate($this->serverProc, SIGKILL);
                usleep(200_000);
            }
        }
        proc_close($this->serverProc);
        $this->serverProc = null;
    }

    private function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertIsResource($socket, "could not reserve a port: {$errstr} ({$errno})");
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        $this->assertGreaterThan(0, $port);

        return $port;
    }

    /** @return list<string> paths the fixture server actually served */
    private function hits(): array
    {
        $lines = preg_split('/\R/', (string) @file_get_contents($this->hitLog)) ?: [];

        return array_values(array_filter(array_map('trim', $lines), static fn (string $l): bool => $l !== ''));
    }

    private function resetHits(): void
    {
        file_put_contents($this->hitLog, '');
    }

    /**
     * The plugins-069 CENSUS: the phlix_plugin_* files in THIS RUN's own
     * sandbox temp dir — deliberately NOT a glob of the shared /tmp. Other
     * processes mint the same `phlix_plugin_` prefix (parallel lanes running
     * this very installer, launcher scratch); a census that convicts whatever
     * the shared glob finds turns every foreign file into a false positive
     * against this suite. The subject's files are inside the scope because
     * download() runs the fetch in a child spawned with TMPDIR here.
     *
     * @return list<string>
     */
    private function tempLedger(): array
    {
        $found = glob($this->tmpSandbox . '/phlix_plugin_*') ?: [];
        sort($found);

        return $found;
    }

    /**
     * Files the census convicts: present in this run's sandbox NOW but absent
     * from the baseline recorded before the last installer call. A correctly
     * rejected download creates its tempnam and unlinks it inside the window,
     * so it never appears here.
     *
     * @return list<string>
     */
    private function tempResidue(): array
    {
        $violation = array_values(array_diff($this->tempLedger(), $this->tempLedgerBefore));
        sort($violation);

        return $violation;
    }

    /**
     * The shared zero-residue law every download arm ends on — one assertion
     * so the teeth pin below convicts through the same code the arms run.
     */
    private function assertZeroTempResidue(string $law): void
    {
        $this->assertSame($this->tempLedgerBefore, $this->tempLedger(), $law);
    }

    /**
     * Run the PRIVATE downloadToTemp against the live fixture — in a CHILD
     * php process whose TMPDIR is this run's sandbox (see the plugins-069
     * note in the class docblock). Returns either the temp-file path (caller
     * unlinks) or the thrown exception, reconstructed from the child's
     * class+message verdict transport; the child only prints the ERR verdict
     * from its own `catch (PluginInstallException)`, and download() asserts
     * the transported class name is exactly that type, so the arms'
     * exception-type law still bites on the installer's real throw site.
     *
     * @return string|PluginInstallException
     */
    private function download(string $path)
    {
        $this->tempLedgerBefore = $this->tempLedger();
        $out = $this->root . '/fetcher.out';
        $err = $this->root . '/fetcher.err';
        @unlink($out);
        @unlink($err);

        // `exec ` is load-bearing for the same S315 reason the server spawn
        // carries it: proc_close() must reap the php child, not an
        // intermediate shell.
        $cmd = 'exec ' . implode(' ', array_map('escapeshellarg', [
            PHP_BINARY,
            $this->fetcher,
            dirname(__DIR__, 4) . '/vendor/autoload.php',
            $this->base,
            'http://127.0.0.1:' . $this->serverPort . $path,
        ]));

        // The child's TMPDIR is the whole point of the spawn: it is what
        // lands every tempnam the installer mints inside the census scope.
        $env = getenv();
        $env['TMPDIR'] = $this->tmpSandbox;

        $proc = proc_open(
            $cmd,
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $err, 'a']],
            $pipes,
            null,
            $env,
        );
        $this->assertIsResource($proc, 'proc_open() refused to start the bounded-download fetcher child');
        $status = proc_close($proc);

        $stdout = is_file($out) ? (string) file_get_contents($out) : '';
        $stderr = is_file($err) ? (string) file_get_contents($err) : '';
        $this->assertSame(
            0,
            $status,
            "the fetcher child exited {$status} for {$path}.\nstderr: {$stderr}\nstdout: {$stdout}",
        );

        $lines = explode("\n", $stdout, 3);
        // explode() always yields at least one element, so the verdict token
        // needs no ??; offsets 1 and 2 genuinely may not exist (short output).
        $verdict = $lines[0];
        if ($verdict === 'OK') {
            $resultPath = trim($lines[1] ?? '');
            $this->assertNotSame('', $resultPath, "the OK verdict for {$path} carried no temp path");

            return $resultPath;
        }
        if ($verdict === 'ERR') {
            $class = trim($lines[1] ?? '');
            $this->assertSame(
                PluginInstallException::class,
                $class,
                "the fetcher child for {$path} must fail with the typed PluginInstallException",
            );

            return new PluginInstallException(trim($lines[2] ?? ''));
        }

        $this->fail("unparsable fetcher verdict for {$path}: status={$status} stdout=[{$stdout}] stderr=[{$stderr}]");
    }

    /**
     * Assert the rejection arm fully: exception of the right law, its message,
     * the single served hit, and zero new temp residue IN THIS RUN'S SANDBOX
     * (plugins-069: the census scope). The result path is released in `finally`
     * so a RED parent run leaves no multi-MB litter behind.
     *
     * @param callable(PluginInstallException): void $messageLaw
     */
    private function assertRejected(string $path, callable $messageLaw): void
    {
        $result = $this->download($path);
        try {
            $this->assertInstanceOf(PluginInstallException::class, $result, "over-cap fetch of {$path} must throw, got a stored artifact");
            $messageLaw($result);
        } finally {
            if (is_string($result)) {
                @unlink($result);
            }
        }

        $this->assertSame([$path], $this->hits(), "the fixture must serve exactly {$path} for this arm");
        $this->assertZeroTempResidue(
            'a refused download must leave zero phlix_plugin_* residue in this run\'s sandbox',
        );
    }

    public function testStreamFetchOptionsCarryAnExplicitTimeoutAndZeroFollowBudget(): void
    {
        $method = new \ReflectionMethod(HttpInstaller::class, 'streamFetchOptions');
        /** @var array<string, array<string, mixed>> $options */
        $options = $method->invoke(null);

        $this->assertArrayHasKey('http', $options);
        // The named bound (M-SRV-38): a timeout must be IN the options array,
        // not inherited from default_socket_timeout. Byte-pinned at 30 exactly
        // like the sibling suites pin their law constants — rotating the value
        // is a law change and must redden here, not drift.
        $this->assertArrayHasKey('timeout', $options['http'], "M-SRV-38: the fetch context must carry an explicit 'timeout'");
        $this->assertSame(self::FETCH_TIMEOUT_SECONDS, $options['http']['timeout']);
        // R20-02 layer 1 stays visible from here too: raising max_redirects off
        // 1 re-enables wrapper-followed SSRF hops and must redden at the shape.
        $this->assertSame(1, $options['http']['max_redirects']);
        $this->assertTrue($options['http']['ignore_errors']);
    }

    public function testStreamFetchOptionsCarryThePhlixUserAgent(): void
    {
        // phlix-server-plugins-007: GitHub requires a User-Agent and treats
        // the default SDK-less one variably; the installer leg must name
        // itself. The shape test asserts the header is IN the one context
        // both fetch legs (entry + vetted codeload hop) share, so dropping
        // the 'header' key reddens here.
        $method = new \ReflectionMethod(HttpInstaller::class, 'streamFetchOptions');
        /** @var array<string, array<string, mixed>> $options */
        $options = $method->invoke(null);

        $this->assertArrayHasKey('header', $options['http'], "plugins-007: the fetch context must send a User-Agent");
        $this->assertSame(
            "User-Agent: Phlix-PluginInstaller\r\n",
            $options['http']['header'],
            'the UA header must be the byte-exact Phlix-PluginInstaller spelling on a CRLF-terminated stream header',
        );
    }

    public function testUserAgentIsSingleSourcedInHttpInstaller(): void
    {
        // plugins-007's actual point is SINGLE SOURCE: the UA string may be
        // spelled literally exactly once in HttpInstaller.php — the
        // USER_AGENT constant — and every other site must read the constant.
        // A second inline literal (or replacing the constant's use with one)
        // is the divergence this pin kills. Source-equality is the house
        // shape for facts no behavioral leg can observe.
        $source = (string) file_get_contents(
            (string) (new \ReflectionMethod(HttpInstaller::class, 'streamFetchOptions'))->getFileName(),
        );

        $this->assertSame(
            1,
            substr_count($source, 'Phlix-PluginInstaller'),
            'the UA literal must appear exactly once (the USER_AGENT constant); streamFetchOptions() reads the constant',
        );
        $this->assertStringContainsString("private const string USER_AGENT = 'Phlix-PluginInstaller';", $source);
        $this->assertStringContainsString("'header' => 'User-Agent: ' . self::USER_AGENT . \"\\r\\n\"", $source);
    }

    public function testPumpArgumentIsOneBytePastThePackageCap(): void
    {
        // Source-equality pin (house shape: the S440 guard's run-line pin, the
        // redirect suite's context-shape law): the THIRD argument of the pump
        // — the per-fetch read budget — is invisible to every behavioral leg,
        // because a finite server stream still trips the post-copy check with
        // the budget stripped. But the budget is what bounds an INFINITE
        // stream: `MAX_PACKAGE_BYTES + 1` never reads more than 64 MiB + 1
        // no matter what the host keeps sending. Mutating the argument to -1
        // (unbounded) or to a fatter literal reddens HERE, by string
        // equality, without needing a hostile 10 GB fixture.
        $method = new \ReflectionMethod(HttpInstaller::class, 'downloadToTemp');
        $source = (string) file_get_contents((string) $method->getFileName());

        $this->assertSame(
            1,
            preg_match(
                '/stream_copy_to_stream\(\$handle, \$out, self::MAX_PACKAGE_BYTES \+ 1\)/',
                $source,
            ),
            'the download pump must carry the MAX_PACKAGE_BYTES + 1 byte budget (M-SRV-38)',
        );
    }

    public function testDeclaredContentLengthOverCapIsRejected(): void
    {
        // Header pre-check arm. On the parent this leg was a SUCCESSFUL 3-byte
        // download: @file_get_contents returns the short body and the wrapper's
        // length mismatch is swallowed by the @, so the forged
        // 99999999999-byte declaration never reached any check at all.
        $this->assertRejected('/claims-huge', function (PluginInstallException $e): void {
            $this->assertStringContainsString('exceeds the ' . self::MAX_PACKAGE_BYTES . '-byte package size limit', $e->getMessage());
            $this->assertStringContainsString('99999999999', $e->getMessage());
        });
    }

    public function testDeclaredContentLengthOneByteOverCapIsRejected(): void
    {
        // The boundary is exactly at MAX_PACKAGE_BYTES: a cap+1 declaration is
        // refused, so the comparison is `>` and the arithmetic is off-by-one
        // clean on both sides of the constant.
        $this->assertRejected('/claims-over-cap', function (PluginInstallException $e): void {
            $this->assertStringContainsString('exceeds the ' . self::MAX_PACKAGE_BYTES . '-byte package size limit', $e->getMessage());
            $this->assertStringContainsString((string) (self::MAX_PACKAGE_BYTES + 1), $e->getMessage());
        });
    }

    public function testContentLengthExactlyAtTheCapIsAccepted(): void
    {
        // Inclusive-boundary pin: `>` flipped to `>=` → this reddens (the
        // pre-check would refuse the declaration and this leg gets an
        // exception instead of a path). The declared size EQUALS the cap, the
        // served body is 3 bytes, the fetch must succeed.
        $result = $this->download('/claims-at-cap');
        try {
            $this->assertIsString($result, 'a declaration exactly AT the cap is within the law');
            $this->assertSame('abc', file_get_contents($result));
        } finally {
            if (is_string($result)) {
                @unlink($result);
            }
        }
    }

    public function testUnboundedStreamIsCutAtTheByteBudget(): void
    {
        // Pump arm: chunked body with NO declared length — only the byte
        // budget can stop it. On the parent the whole 72 MiB became an
        // in-memory string and the call RETURNED normally; the exception-type
        // assertion is the red. Deleting the unlink turns the residue ledger
        // into the second red.
        $this->assertRejected('/unbounded', function (PluginInstallException $e): void {
            $this->assertStringContainsString('exceeds the ' . self::MAX_PACKAGE_BYTES . '-byte package size limit', $e->getMessage());
        });
    }

    public function testSmallBodyStillStreamsToTheTempFile(): void
    {
        // Vacuity + blanket-rejection control: the plumbing genuinely fetches
        // within budget and the staged content is byte-faithful.
        $result = $this->download('/ok');
        try {
            $this->assertIsString($result);
            $this->assertSame('PAYLOAD-OK', file_get_contents($result));
            // plugins-069 SUBJECT-IN-SCOPE pin: the installer's live temp
            // file must be inside the census scope and enumerated by it.
            // Without this, "scoping" the census could scope the SUBJECT out
            // too — a sandbox glob that never sees a real installer leak is a
            // census that silently stops protecting the S439 law. The child
            // spawn's TMPDIR redirect is what makes this hold; dropping the
            // redirect reddens here.
            $this->assertStringStartsWith(
                $this->tmpSandbox . '/phlix_plugin_',
                $result,
                "the installer temp file must land inside this run's census sandbox",
            );
            $this->assertContains(
                $result,
                $this->tempLedger(),
                "the census must enumerate the subject's live temp file",
            );
        } finally {
            if (is_string($result)) {
                @unlink($result);
            }
        }

        $this->assertSame(['/ok'], $this->hits());
        $this->assertZeroTempResidue(
            'a released download must leave zero phlix_plugin_* residue in this run\'s sandbox',
        );
    }

    public function testCensusConvictsResidueUnderThisRunsOwnRecordedSandbox(): void
    {
        // plugins-069 TEETH half: scoping the census to this run's sandbox
        // must not have declawed it — it exists to catch a REAL leak (this
        // process's own temp files surviving), so a file left under this
        // run's own recorded prefix must convict, both as census data and
        // through the shared assertion every rejection arm ends on. Gutting
        // the census (asserting nothing) reddens here.
        $this->tempLedgerBefore = $this->tempLedger();
        $leak = $this->tmpSandbox . '/phlix_plugin_' . bin2hex(random_bytes(4));
        try {
            $this->assertTrue(touch($leak), 'failed to plant the own-prefix leak fixture');

            $this->assertContains(
                $leak,
                $this->tempLedger(),
                "the census must enumerate residue under this run's own prefix",
            );
            $this->assertSame(
                [$leak],
                $this->tempResidue(),
                "plugins-069 teeth: the census must convict a file left under this run's own recorded prefix",
            );

            $convicted = false;
            try {
                $this->assertZeroTempResidue(
                    'a refused download must leave zero phlix_plugin_* residue in this run\'s sandbox',
                );
            } catch (ExpectationFailedException) {
                $convicted = true;
            }
            $this->assertTrue(
                $convicted,
                'plugins-069 teeth: the arm-level zero-residue assertion must FAIL while an '
                . 'own-prefix leak survives — an always-green census is no census',
            );
        } finally {
            @unlink($leak);
        }
    }

    public function testForeignPhlixPluginResidueFromAnotherProcessCannotRedTheCensus(): void
    {
        // plugins-069 ISOLATION half — the parallel-worker simulation: a
        // phlix_plugin_* file minted by ANOTHER process into the shared /tmp
        // (what the launcher repeatedly tripped this suite on) must be
        // invisible to this run's census. Under the pre-069 glob-wide law the
        // baseline taken before planting did not hold the foreign file while
        // the post-call ledger did — the addition convicted and the suite
        // went red with no leak here at all. Removing the sandbox scoping
        // (globbing the shared /tmp again) reddens THIS test.
        $before = $this->tempLedger();
        $foreign = $this->realTmp . '/phlix_plugin_foreign_' . bin2hex(random_bytes(4));
        $this->foreignResidue[] = $foreign;
        try {
            $this->assertTrue(touch($foreign), 'failed to plant the foreign-residue fixture');
            // Non-vacuity: the planted file really carries the historical
            // shared-/tmp census shape — a glob-wide census WOULD see it.
            $this->assertContains(
                $foreign,
                glob($this->realTmp . '/phlix_plugin_*') ?: [],
                'the foreign fixture must match the historical /tmp/phlix_plugin_* census shape',
            );

            $this->tempLedgerBefore = $before;
            $this->assertSame(
                [],
                $this->tempResidue(),
                'plugins-069 isolation: a foreign /tmp/phlix_plugin_* file must not convict this run',
            );
            $this->assertZeroTempResidue(
                'the census must stay green while a foreign phlix_plugin_* file sits in the shared temp dir',
            );

            // And a full rejection arm still passes end-to-end around it.
            $this->assertRejected('/claims-huge', function (PluginInstallException $e): void {
                $this->assertStringContainsString(
                    'exceeds the ' . self::MAX_PACKAGE_BYTES . '-byte package size limit',
                    $e->getMessage(),
                );
            });
        } finally {
            // The planted file must not survive to become the very litter
            // plugins-069 exists to stop: `finally` here, and the registry
            // unlink in tearDown as the belt to this brace.
            @unlink($foreign);
            $this->foreignResidue = array_values(array_filter(
                $this->foreignResidue,
                static fn (string $f): bool => $f !== $foreign,
            ));
        }
    }
}
