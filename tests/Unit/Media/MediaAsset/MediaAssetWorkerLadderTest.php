<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\MediaAsset;

use Phlix\Media\MediaAsset\MediaAssetGenerationJob;
use Phlix\Media\MediaAsset\MediaAssetJob;
use Phlix\Media\MediaAsset\MediaAssetJobStore;
use Phlix\Media\MediaAsset\MediaAssetWorker;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Workerman\Timer;
use Workerman\Worker;

/**
 * S-server-library-08: the MediaAssetWorker chapter path rides the store's
 * bounded requeue ladder on failure (finding -013), and its poll tick is
 * wrapped in the Timer Throwable barrier so a throw from store I/O outside
 * the per-job try can neither escape into the Swoole echo sink nor kill the
 * Select-fallback worker (finding -029).
 */
final class MediaAssetWorkerLadderTest extends TestCase
{
    private string $dir;

    #[\Override]
    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phlix_asset_worker_' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0755, true);
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach (array_merge((array) glob($this->dir . '/*'), (array) glob($this->dir . '/.*')) as $file) {
            if (is_string($file) && is_file($file)) {
                @unlink($file);
            }
        }
        if (is_dir($this->dir)) {
            @rmdir($this->dir);
        }
    }

    public function testAFailingChapterJobRidesTheLadderInsteadOfBeingDropped(): void
    {
        $store = new MediaAssetJobStore($this->dir);
        $store->enqueue(new MediaAssetJob('item-boom', '/media/item-boom.mkv', 100));

        $processor = $this->createMock(MediaAssetGenerationJob::class);
        $processor->method('process')->willThrowException(new RuntimeException('ffmpeg hiccup'));

        $worker = new MediaAssetWorker($store, $processor, null, 1);

        $this->assertSame(1, $worker->runOnce(), 'a failing job still counts as processed.');
        $this->assertSame(1, $store->queueSize(), 'the failed job must requeue, not be dropped (finding -013).');
        $this->assertStringEqualsFile($this->dir . '/.item-boom.attempts', '1');

        // The bound holds: three failed runs dead-letter the poison job.
        $worker->runOnce();
        $worker->runOnce();
        $this->assertSame(0, $store->queueSize(), 'the ladder is bounded: the poison job dead-letters.');
        $this->assertCount(1, (array) glob($this->dir . '/*.job.json.deadletter'));
    }

    public function testPollTickLogsAndSwallowsClaimFailure(): void
    {
        $workersProperty = new \ReflectionProperty(Worker::class, 'workers');
        $saved = $workersProperty->getValue();
        $stub = new Worker();
        $workersProperty->setValue(null, [spl_object_id($stub) => $stub]);
        Timer::delAll();

        try {
            $store = new MediaAssetJobStore($this->dir);
            $processor = $this->createMock(MediaAssetGenerationJob::class);

            $logger = $this->createMock(LoggerInterface::class);
            $logger->expects($this->once())
                ->method('error')
                ->with(
                    $this->stringContains('MediaAssetWorker: poll tick failed'),
                    $this->arrayHasKey('error')
                );

            // The barrier guards any throw out of the tick body; a runOnce
            // that throws simulates the dequeue/rename DB hiccup leak from
            // outside the per-job try.
            $worker = new class ($store, $processor, $logger, 1) extends MediaAssetWorker {
                #[\Override]
                public function runOnce(): int
                {
                    throw new RuntimeException('claim hiccup');
                }
            };

            $worker->start(5);

            $tasksProperty = new \ReflectionProperty(Timer::class, 'tasks');
            $tasks = $tasksProperty->getValue();
            $this->assertNotEmpty($tasks, 'start() must have armed the poll timer.');
            $byId = is_array($tasks) ? reset($tasks) : null;
            $task = is_array($byId) ? reset($byId) : null;
            $callback = is_array($task) ? ($task[0] ?? null) : null;
            $this->assertIsCallable($callback);

            $this->assertFalse($callback(), 'the barrier swallows the throw and reports an idle tick.');
        } finally {
            Timer::delAll();
            $workersProperty->setValue(null, $saved);
        }
    }
}
