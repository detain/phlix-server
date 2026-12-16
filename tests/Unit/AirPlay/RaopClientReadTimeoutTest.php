<?php

/**
 * Phlix media server component: AirPlay tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\AirPlay;

use PHPUnit\Framework\TestCase;
use Phlix\AirPlay\RaopClient;

/**
 * [S-server-devices-05] Regression pin: a RAOP host that accepts the TCP
 * connection and then never answers must be abandoned WITHIN the read
 * timeout.
 *
 * The historical defect: the 5 s fsockopen timeout bounds only the connect.
 * After a successful connect, fwrite()+fread() had NO bound at all, so a
 * stall-after-connect device pinned the calling worker until the OS or the
 * device itself ended the read. The responder here is a one-shot PHP listener
 * that accepts, answers nothing, and holds the socket open for
 * self::STALL_SECONDS. Without the stream_set_timeout() arm, announce()
 * returns only when the child closes the socket (elapsed >= STALL_SECONDS);
 * with it, the read gives up at the injected bound and announce() reports
 * the honest empty answer (['acked' => false, 'status' => 0]).
 *
 * These measured runtimes are the birth-certificate evidence cited by the
 * register entry (docs/dev/BLOCKING_IO_EXCEPTIONS.md, Exception 19).
 */
final class RaopClientReadTimeoutTest extends TestCase
{
    /** Seconds the stall responder holds an unanswered connection open. */
    private const STALL_SECONDS = 8;

    /** Read bound injected into the client under test (seconds). */
    private const READ_TIMEOUT_SECONDS = 2;

    /**
     * Upper wall bound for the abandoned call: the injected read timeout
     * plus ample connect/scheduling slack. Comfortably below STALL_SECONDS,
     * which is what makes the pin a conviction of the pre-fix shape.
     */
    private const ABANDON_CEILING_SECONDS = 4.5;

    /** @var resource|null */
    private $process = null;

    /** @var array<int, string> */
    private array $scratchFiles = [];

    private string $scratchDir = '';

    #[\Override]
    protected function setUp(): void
    {
        $this->scratchDir = sys_get_temp_dir() . '/phlix_raop_readtimeout_' . uniqid('', true);
        if (!is_dir($this->scratchDir) && !mkdir($this->scratchDir, 0700, true)) {
            $this->fail('could not create scratch directory');
        }
    }

    #[\Override]
    protected function tearDown(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process, SIGKILL);
            proc_close($this->process);
            $this->process = null;
        }

        foreach ($this->scratchFiles as $file) {
            @unlink($file);
        }

        if ($this->scratchDir !== '' && is_dir($this->scratchDir)) {
            @rmdir($this->scratchDir);
        }

        parent::tearDown();
    }

    public function testStallAfterConnectHostIsAbandonedWithinTheReadTimeoutBound(): void
    {
        $port = $this->startStallResponder();

        $client = new RaopClient('127.0.0.1', $port, null, self::READ_TIMEOUT_SECONDS);

        $started = microtime(true);
        $result = $client->announce("ANNOUNCE / RTP/1.0\r\n");
        $elapsed = microtime(true) - $started;

        $this->assertSame(
            ['acked' => false, 'status' => 0],
            $result,
            'A stalled RAOP device must surface as an empty (unacked) answer, never as a fabricated status'
        );
        $this->assertLessThan(
            self::ABANDON_CEILING_SECONDS,
            $elapsed,
            sprintf(
                'The read must be abandoned within the injected %ds bound; it took %.3fs'
                . ' (pre-fix shape holds the worker until the responder closes at %ds)',
                self::READ_TIMEOUT_SECONDS,
                $elapsed,
                self::STALL_SECONDS
            )
        );
        $this->assertGreaterThanOrEqual(
            self::READ_TIMEOUT_SECONDS - 0.5,
            $elapsed,
            'The bound must actually be waited on — returning early would mean the read never happened'
        );
    }

    public function testDefaultReadBoundEqualsTheRegisteredConstant(): void
    {
        // The register cites RaopClient::READ_TIMEOUT_SECONDS as the shipped
        // bound; this pin keeps the doc and the code from drifting apart.
        $this->assertSame(5, RaopClient::READ_TIMEOUT_SECONDS);
        $this->assertSame(5, RaopClient::CONNECT_TIMEOUT_SECONDS);
    }

    public function testZeroReadBoundIsRefusedAtTheBoundary(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new RaopClient('127.0.0.1', 7000, null, 0);
    }

    /**
     * Launch the accept-then-silence responder and return its port.
     *
     * The child writes a READY marker file the moment stream_socket_server()
     * has the port (connections are backlog-acceptable from then on), then
     * accepts one connection and answers nothing for STALL_SECONDS.
     */
    private function startStallResponder(): int
    {
        $port = $this->freePort();

        $listener = $this->scratchDir . '/stall_listener.php';
        $readyFile = $this->scratchDir . '/ready';
        $script = <<<'PHP'
<?php
$port = (int) $argv[1];
$readyFile = $argv[2];
$hold = (int) $argv[3];

$server = @stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, 'listen failed: ' . $errstr . "\n");
    exit(1);
}
touch($readyFile);

$socket = @stream_socket_accept($server, $hold + 2);
if (is_resource($socket)) {
    // Stall-after-connect shape: the bytes in are ignored, nothing goes out,
    // the socket stays open until the hold expires.
    sleep($hold);
    fclose($socket);
}
fclose($server);
PHP;

        if (file_put_contents($listener, $script) === false) {
            $this->fail('could not write stall listener');
        }

        $this->scratchFiles[] = $listener;
        $this->scratchFiles[] = $readyFile;

        // 'exec ' so proc_terminate() reaches php itself, not a wrapper shell (S315).
        $command = 'exec ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($listener)
            . ' ' . $port . ' ' . escapeshellarg($readyFile) . ' ' . self::STALL_SECONDS;

        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', '/dev/null', 'w'],
            2 => ['file', '/dev/null', 'w'],
        ];

        $process = @proc_open($command, $descriptors, $pipes);
        if (!is_resource($process)) {
            $this->fail('could not start stall listener');
        }
        $this->process = $process;

        $deadline = microtime(true) + 10.0;
        while (!file_exists($readyFile)) {
            if (microtime(true) >= $deadline) {
                $status = proc_get_status($process);
                $this->fail('stall listener did not bind the port' . ($status['running'] ? '' : ' (child exited)'));
            }
            usleep(50_000);
        }

        return $port;
    }

    private function freePort(): int
    {
        $server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($server === false) {
            $this->fail('could not probe a free port: ' . $errstr);
        }

        $name = (string) stream_socket_get_name($server, false);
        fclose($server);

        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        if ($port <= 0 || $port > 65535) {
            $this->fail('could not determine a free port');
        }

        return $port;
    }
}
