<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Http\Controllers\Admin;

use LogicException;
use PHPUnit\Framework\TestCase;
use Phlix\Network\PortForwardService;
use Phlix\Server\Http\Controllers\Admin\AdminHubController;
use Phlix\Server\Http\Request;

/**
 * S-server-devices-15 (phlix-server-devices-006) acceptance pin: the admin
 * port-forward endpoints must NEVER invoke the blocking chain (STUN probe /
 * port test / UPnP-NAT-PMP mapping) on the HTTP worker. The double below
 * explodes if any inline chain entry point is reached from a request; the
 * endpoints must instead queue durable pending actions and read the snapshot.
 */
final class AdminHubControllerPortForwardTest extends TestCase
{
    private string $dir;

    #[\Override]
    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phlix-adminhub-pf-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/config/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir . '/config');
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            is_dir($f) ? @rmdir($f) : @unlink($f);
        }
        @rmdir($this->dir);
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

    private function double(ChainRefusingPortForwardService $service): AdminHubController
    {
        return new AdminHubController(null, $this->dir, $service);
    }

    /** @return array<string, mixed>|null */
    private function readState(): ?array
    {
        $file = $this->dir . '/config/port-forward.json';
        if (!file_exists($file)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true);
        return is_array($data) ? $data : null;
    }

    /** @param array<string, mixed> $fields */
    private function seedState(array $fields): void
    {
        if (!is_dir($this->dir . '/config')) {
            mkdir($this->dir . '/config', 0755, true);
        }
        file_put_contents(
            $this->dir . '/config/port-forward.json',
            json_encode($fields, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
        );
    }

    public function testEnableQueuesAndNeverRunsChainInline(): void
    {
        $service = new ChainRefusingPortForwardService($this->dir);
        $response = $this->double($service)->portForwardEnable($this->request(), []);

        self::assertSame(200, $response->statusCode);
        self::assertSame(['success' => true, 'queued' => true], $this->decode($response->body));
        self::assertSame([], $service->inlineChainCalls, 'HTTP request executed the blocking chain inline');

        $state = $this->readState();
        self::assertIsArray($state);
        self::assertSame(PortForwardService::PENDING_ENABLE, $state['pending_action']);
    }

    public function testDisableQueuesAndNeverRunsChainInline(): void
    {
        $service = new ChainRefusingPortForwardService($this->dir);
        $response = $this->double($service)->portForwardDisable($this->request(), []);

        self::assertSame(200, $response->statusCode);
        self::assertSame(['success' => true, 'queued' => true], $this->decode($response->body));
        self::assertSame([], $service->inlineChainCalls);

        $state = $this->readState();
        self::assertIsArray($state);
        self::assertSame(PortForwardService::PENDING_DISABLE, $state['pending_action']);
    }

    public function testCandidatesReadsSnapshotAndQueuesRefreshWithoutProbing(): void
    {
        $this->seedState([
            'hostname_candidates' => [
                ['type' => 'public', 'url' => 'http://203.0.113.9:32400'],
                ['type' => 'lan', 'url' => 'http://10.0.0.5:32400'],
            ],
            'hostname_candidates_at' => time(),
        ]);

        $service = new ChainRefusingPortForwardService($this->dir);
        $response = $this->double($service)->portForwardCandidates($this->request(), []);

        self::assertSame(200, $response->statusCode);
        $decoded = $this->decode($response->body);
        self::assertSame([
            ['hostname' => 'http://203.0.113.9:32400', 'externalIp' => '203.0.113.9', 'port' => 32400],
            ['hostname' => 'http://10.0.0.5:32400', 'externalIp' => '10.0.0.5', 'port' => 32400],
        ], $decoded['candidates']);
        self::assertSame([], $service->inlineChainCalls);

        // The request triggered a refresh for the worker, and triggered it as a
        // queue write only.
        $state = $this->readState();
        self::assertIsArray($state);
        self::assertSame(PortForwardService::PENDING_CANDIDATES, $state['pending_action']);
    }

    public function testCandidatesEmptyBeforeFirstWorkerSnapshot(): void
    {
        $service = new ChainRefusingPortForwardService($this->dir);
        $response = $this->double($service)->portForwardCandidates($this->request(), []);

        self::assertSame(200, $response->statusCode);
        self::assertSame(['candidates' => []], $this->decode($response->body));
        self::assertSame([], $service->inlineChainCalls);
    }

    public function testStatusIsPurePersistedReadWithUnchangedShape(): void
    {
        $this->seedState([
            'enabled' => true,
            'method' => 'upnp',
            'external_ip' => '203.0.113.9',
            'port' => 32400,
        ]);

        $service = new ChainRefusingPortForwardService($this->dir);
        $response = $this->double($service)->portForwardStatus($this->request(), []);

        self::assertSame(200, $response->statusCode);
        self::assertSame([
            'enabled' => true,
            'method' => 'upnp',
            'externalIp' => '203.0.113.9',
            'externalPort' => 32400,
            'hostname' => '203.0.113.9:32400',
        ], $this->decode($response->body));
        self::assertSame([], $service->inlineChainCalls);
    }

    /**
     * Reflection probe of the private seam — the exact comparison r1-C1 says was
     * missing: the HTTP-side construction form and the maintenance-worker-side
     * construction form must resolve THE SAME state file, or the queue is a
     * silent dead end (enqueue into file B, drain-poll file A forever).
     */
    private function seamService(AdminHubController $controller): PortForwardService
    {
        $method = new \ReflectionMethod($controller, 'makePortForwardService');
        $method->setAccessible(true);

        /** @var PortForwardService $service */
        $service = $method->invoke($controller);

        return $service;
    }

    private function stateFilePath(PortForwardService $service): string
    {
        $method = new \ReflectionMethod($service, 'getConfigFilePath');
        $method->setAccessible(true);

        return (string) $method->invoke($service);
    }

    public function testControllerWithContainerResolvesTheContainerOwnedStateFile(): void
    {
        // The §4f-bis worker drains the CONTAINER-bound service (start.php gets
        // it via $container->get). Production configDir is ROOT/config — the
        // pre-cure raw-new form appended CONFIG_FILE onto it and landed on a
        // different file, making every queued action undrainable.
        $worker = new PortForwardService();
        $container = new class ($worker) implements \Psr\Container\ContainerInterface {
            public function __construct(private readonly PortForwardService $bound)
            {
            }

            #[\Override]
            public function get(string $id)
            {
                return $this->bound;
            }

            #[\Override]
            public function has(string $id): bool
            {
                return $id === PortForwardService::class;
            }
        };
        $rootConfig = \dirname(__DIR__, 6) . '/config';

        $controller = new AdminHubController($container, $rootConfig);

        self::assertSame(
            $this->stateFilePath($worker),
            $this->stateFilePath($this->seamService($controller)),
            'HTTP controller and maintenance worker resolved DIFFERENT port-forward state files (split-brain)'
        );
    }

    public function testControllerFallbackFormResolvesTheSameStateFileAsTheWorker(): void
    {
        // Container-less construction (tests, degraded wiring): the fallback
        // must still match the worker's autowire-default resolution — never the
        // bare config dir (r1-C1).
        $worker = new PortForwardService();
        $rootConfig = \dirname(__DIR__, 6) . '/config';

        $controller = new AdminHubController(null, $rootConfig);

        self::assertSame(
            $this->stateFilePath($worker),
            $this->stateFilePath($this->seamService($controller)),
            'Controller fallback construction split from the worker state file (split-brain)'
        );
    }

    public function testEnableAnswersHonestQueuedFalseWhenAutoDisabled(): void
    {
        // r1-m2: with port_forwarding.auto=false no drain timer is ever spawned,
        // so a 200 {queued:true} would be theater. The wire must say the action
        // is recorded but not scheduled.
        $service = new ChainRefusingPortForwardService($this->dir, false);
        $response = $this->double($service)->portForwardEnable($this->request(), []);

        self::assertSame(200, $response->statusCode);
        $decoded = $this->decode($response->body);
        self::assertTrue($decoded['success']);
        self::assertFalse($decoded['queued'], 'queued:true while no drain timer can ever run');
        self::assertArrayHasKey('message', $decoded);
    }
}

/**
 * Real service (inherits the genuine queue-write + file-read path) with every
 * blocking chain entry point converted into a tripwire: reaching any of them
 * from a controller request is the bug this step cures.
 */
final class ChainRefusingPortForwardService extends PortForwardService
{
    /** @var list<string> */
    public array $inlineChainCalls = [];

    public function __construct(string $configDir, bool $autoEnabled = true)
    {
        parent::__construct(null, null, null, null, 32400, $autoEnabled, $configDir);
    }

    #[\Override]
    public function autoConfigure(): array
    {
        $this->inlineChainCalls[] = 'autoConfigure';
        throw new LogicException('HTTP path executed the blocking port-forward chain inline');
    }

    #[\Override]
    public function disable(): bool
    {
        $this->inlineChainCalls[] = 'disable';
        throw new LogicException('HTTP path executed the blocking port-forward teardown inline');
    }

    #[\Override]
    public function discoverHostnameCandidates(): array
    {
        $this->inlineChainCalls[] = 'discoverHostnameCandidates';
        throw new LogicException('HTTP path executed the blocking STUN/probe candidate chain inline');
    }
}
