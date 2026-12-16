<?php

/**
 * Phlix media server component: Database.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Common\Database;

use Closure;
use PHPUnit\Framework\TestCase;
use Phlix\Common\Database\ConnectionPool;
use ReflectionProperty;
use Workerman\MySQL\Connection as WorkermanConnection;
use Workerman\Worker;

/**
 * S-server-platform-10 — armWorkerStopCleanup ordering law.
 *
 * ConnectionPool::armWorkerStopCleanup() chains onto Worker::$onWorkerStop:
 * any previous handler runs FIRST (its teardown still expects a live DB
 * pool), then the worker's client TCP connections close, and only then
 * closeAll() drains the static DB pool — a client's onClose can write to the
 * DB (relay-session teardown), and a drain before those writes would
 * re-create a coroutine-hooked PDO that fatals the worker at RSHUTDOWN. The
 * exact event-sequence pins below redden on ANY reordering of the three
 * legs, and on the static connection map surviving the drain.
 */
final class ConnectionPoolShutdownTest extends TestCase
{
    /** @var list<string> */
    private array $events = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->events = [];
        $this->resetPoolMap();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->resetPoolMap();
    }

    public function testArmPreservesPreviousHandlerThenClientsThenPoolDrainInThatOrder(): void
    {
        $worker = new Worker();
        $previousRan = 0;
        $worker->onWorkerStop = function () use (&$previousRan): void {
            $previousRan++;
            $this->record('previous');
        };

        $this->seedPoolMap(['default' => $this->poolFake('pool:default')]);
        $worker->connections = [
            'alpha' => $this->clientFake('client:alpha'),
            'beta' => $this->clientFake('client:beta'),
        ];

        ConnectionPool::armWorkerStopCleanup($worker);

        // Arming installs the chained handler; it must not act yet.
        $this->assertSame([], $this->events, 'arming alone must close nothing');
        $this->assertSame(0, $previousRan, 'arming alone must not run the previous handler');
        $this->assertNotEmpty($this->readPoolMap(), 'arming alone must keep the pool');

        $this->invokeStopHandler($worker);

        $this->assertSame(
            ['previous', 'client:alpha', 'client:beta', 'pool:default'],
            $this->events,
            'exact cleanup order: previous handler, client closes in registry order, pool drain last'
        );
        $this->assertSame(1, $previousRan);
        $this->assertSame([], $this->readPoolMap(), 'closeAll must empty the static connection map');
    }

    public function testArmWithoutPreviousHandlerStillClosesClientsBeforePool(): void
    {
        $worker = new Worker();
        $worker->onWorkerStop = null;

        $this->seedPoolMap(['default' => $this->poolFake('pool:default')]);
        $worker->connections = ['alpha' => $this->clientFake('client:alpha')];

        ConnectionPool::armWorkerStopCleanup($worker);
        $this->invokeStopHandler($worker);

        $this->assertSame(
            ['client:alpha', 'pool:default'],
            $this->events,
            'no previous handler: clients still close before the pool drain'
        );
        $this->assertSame([], $this->readPoolMap());
    }

    /**
     * The drain leg is a foreach over whatever the map holds — a worker
     * stopped with an already-empty pool must run the rest of the chain
     * (previous handler, client closes) without error.
     */
    public function testArmHandlesAlreadyDrainedPool(): void
    {
        $worker = new Worker();
        $worker->onWorkerStop = function (): void {
            $this->record('previous');
        };
        $worker->connections = ['alpha' => $this->clientFake('client:alpha')];

        ConnectionPool::armWorkerStopCleanup($worker);
        $this->invokeStopHandler($worker);

        $this->assertSame(['previous', 'client:alpha'], $this->events);
        $this->assertSame([], $this->readPoolMap());
    }

    /**
     * Invoke the chained handler armWorkerStopCleanup installed.
     */
    private function invokeStopHandler(Worker $worker): void
    {
        $handler = $worker->onWorkerStop;
        $this->assertIsCallable($handler);

        /** @var callable(Worker): void $handler */
        $handler($worker);
    }

    private function record(string $event): void
    {
        $this->events[] = $event;
    }

    /**
     * A client TCP connection double: the arm loop only ever calls close()
     * on these — exactly the vendor TcpConnection surface it touches.
     */
    private function clientFake(string $label): object
    {
        $record = function (string $event): void {
            $this->events[] = $event;
        };

        return new class ($record, $label) {
            public function __construct(
                private Closure $record,
                private string $label
            ) {
            }

            public function close(): void
            {
                ($this->record)($this->label);
            }
        };
    }

    /**
     * A pool entry double. It extends the real Workerman MySQL Connection so
     * it is legal against the map's declared shape, but deliberately does NOT
     * call the parent constructor — the vendor opens a real PDO connection
     * eagerly there — and overrides closeConnection() so no parent code path
     * is reached.
     */
    private function poolFake(string $label): WorkermanConnection
    {
        $record = function (string $event): void {
            $this->events[] = $event;
        };

        return new class ($record, $label) extends WorkermanConnection {
            public function __construct(
                private Closure $record,
                private string $label
            ) {
                // Parent constructor intentionally not called — see docblock.
            }

            #[\Override]
            public function closeConnection(): void
            {
                ($this->record)($this->label);
            }
        };
    }

    /**
     * @param array<string, WorkermanConnection> $map
     */
    private function seedPoolMap(array $map): void
    {
        (new ReflectionProperty(ConnectionPool::class, 'connections'))->setValue(null, $map);
    }

    /**
     * @return array<string, mixed>
     */
    private function readPoolMap(): array
    {
        $map = (new ReflectionProperty(ConnectionPool::class, 'connections'))->getValue();

        return is_array($map) ? $map : [];
    }

    private function resetPoolMap(): void
    {
        (new ReflectionProperty(ConnectionPool::class, 'connections'))->setValue(null, []);
    }
}
