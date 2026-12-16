<?php

namespace Phlix\Tests\Unit\Media\Markers\Detection;

use PHPUnit\Framework\TestCase;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Media\Markers\Detection\MarkerCandidateStore;

class MarkerCandidateStoreTest extends TestCase
{
    private string $testQueueDir;
    private MarkerCandidateStore $store;

    #[\Override]
    protected function setUp(): void
    {
        $this->testQueueDir = sys_get_temp_dir() . '/phlix_test_marker_' . uniqid();
        $this->store = new MarkerCandidateStore($this->testQueueDir);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->store->clear();

        if (is_dir($this->testQueueDir)) {
            $files = glob($this->testQueueDir . '/*');
            if ($files !== false) {
                foreach ($files as $file) {
                    unlink($file);
                }
            }
            rmdir($this->testQueueDir);
        }
    }

    public function testEnqueueAndDequeue(): void
    {
        $this->store->enqueueShow('show-1');

        $this->assertTrue($this->store->isEnqueued('show-1'));
        $this->assertEquals(1, $this->store->queueSize());

        $dequeued = $this->store->dequeueShow();
        $this->assertEquals('show-1', $dequeued);
    }

    public function testDequeueIsFifo(): void
    {
        $this->store->enqueueShow('show-1');
        $this->store->enqueueShow('show-2');
        $this->store->enqueueShow('show-3');

        $first = $this->store->dequeueShow();
        $second = $this->store->dequeueShow();
        $third = $this->store->dequeueShow();

        $this->assertEquals('show-1', $first);
        $this->assertEquals('show-2', $second);
        $this->assertEquals('show-3', $third);
    }

    public function testCompleteRemovesFromQueue(): void
    {
        $this->store->enqueueShow('show-1');
        $this->store->enqueueShow('show-2');

        $this->store->completeShow('show-1');

        $this->assertFalse($this->store->isEnqueued('show-1'));
        $this->assertTrue($this->store->isEnqueued('show-2'));
        $this->assertEquals(1, $this->store->queueSize());

        $pending = $this->store->getPendingShows();
        $this->assertCount(1, $pending);
        $this->assertEquals('show-2', $pending[0]);
    }

    public function testGetPendingShows(): void
    {
        $this->store->enqueueShow('show-1');
        $this->store->enqueueShow('show-2');
        $this->store->enqueueShow('show-3');

        $pending = $this->store->getPendingShows();

        $this->assertCount(3, $pending);
        $this->assertContains('show-1', $pending);
        $this->assertContains('show-2', $pending);
        $this->assertContains('show-3', $pending);
    }

    public function testEnqueueIsIdempotent(): void
    {
        $this->store->enqueueShow('show-1');
        $this->store->enqueueShow('show-1');
        $this->store->enqueueShow('show-1');

        $this->assertEquals(1, $this->store->queueSize());

        $pending = $this->store->getPendingShows();
        $this->assertCount(1, $pending);
    }

    public function testDequeueReturnsNullWhenEmpty(): void
    {
        $result = $this->store->dequeueShow();
        $this->assertNull($result);
    }

    public function testQueueSizeAfterOperations(): void
    {
        $this->assertEquals(0, $this->store->queueSize());

        $this->store->enqueueShow('show-1');
        $this->assertEquals(1, $this->store->queueSize());

        $this->store->enqueueShow('show-2');
        $this->assertEquals(2, $this->store->queueSize());

        $dequeued = $this->store->dequeueShow();
        $this->assertEquals('show-1', $dequeued);
        $this->assertEquals(1, $this->store->queueSize());

        // completeShow on show-2 (which was never dequeued) removes it
        $this->store->completeShow('show-2');
        $this->assertEquals(0, $this->store->queueSize());
    }

    public function testClearRemovesAllJobs(): void
    {
        $this->store->enqueueShow('show-1');
        $this->store->enqueueShow('show-2');
        $this->store->enqueueShow('show-3');

        $this->assertEquals(3, $this->store->queueSize());

        $this->store->clear();

        $this->assertEquals(0, $this->store->queueSize());
        $this->assertEmpty($this->store->getPendingShows());
    }

    public function testCompleteNonExistentShowIsNoOp(): void
    {
        $this->store->enqueueShow('show-1');

        $this->store->completeShow('non-existent');

        $this->assertEquals(1, $this->store->queueSize());
        $this->assertTrue($this->store->isEnqueued('show-1'));
    }

    public function testLegacyNamedLockDrainsBeforeStampedEntries(): void
    {
        $this->store->enqueueShow('show-1');

        // A pre-upgrade file: legacy sanitizer name, legacy two-line payload.
        file_put_contents(
            $this->testQueueDir . '/legacy-show.lock',
            "legacy-show\n" . (microtime(true) - 1000.0) . "\n",
            LOCK_EX
        );

        $this->assertTrue($this->store->isEnqueued('legacy-show'));

        $first = $this->store->dequeueShow();
        $this->assertSame('legacy-show', $first, 'legacy names drain first: they predate every stamped entry');
        $this->store->completeShow('legacy-show');

        $this->assertSame('show-1', $this->store->dequeueShow());
    }

    public function testDequeueClaimsByRenameAndAgedClaimIsReapedOnBoot(): void
    {
        $this->store->enqueueShow('show-1');

        $this->assertSame('show-1', $this->store->dequeueShow());
        $this->assertSame(0, $this->store->queueSize(), 'an in-flight claim is not pending');

        $claims = glob($this->testQueueDir . '/*.inflight.*');
        $this->assertCount(1, $claims);
        $this->assertStringContainsString('-show-1.lock.inflight.', basename($claims[0]));

        // Age the claim past the TTL by rewriting its claim stamp, then let a
        // fresh store reap it on its first dequeue (the boot-reap path).
        $aged = $this->testQueueDir . '/'
            . preg_replace('/\.inflight\.\d{20}$/', '.inflight.' . str_repeat('0', 19) . '1', basename($claims[0]));
        $this->assertTrue(rename($claims[0], $aged));

        $bootStore = new MarkerCandidateStore($this->testQueueDir);
        $this->assertSame(
            'show-1',
            $bootStore->dequeueShow(),
            'a killed-mid-detection show reappears after the TTL and drains again'
        );
    }

    public function testUnreadableEntryIsLeftInFlightAndNeverDeleted(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('chmod-based unreadability is not observable as root');
        }

        $this->store->enqueueShow('show-1');
        $pending = glob($this->testQueueDir . '/*-show-1.lock');
        $this->assertCount(1, $pending);
        chmod($pending[0], 0000);

        try {
            $this->assertNull($this->store->dequeueShow());

            $claims = glob($this->testQueueDir . '/*.inflight.*');
            $this->assertCount(1, $claims, 'the claim survives; an unreadable show is never deleted');
            $this->assertSame(0, $this->store->reapStaleInFlight(), 'fresh claims are not reaped');

            chmod($claims[0], 0644);
            $aged = $this->testQueueDir . '/'
                . preg_replace('/\.inflight\.\d{20}$/', '.inflight.' . str_repeat('0', 19) . '1', basename($claims[0]));
            $this->assertTrue(rename($claims[0], $aged));
            $this->assertSame(1, $this->store->reapStaleInFlight());
            $this->assertSame(1, $this->store->queueSize());
            $this->assertSame('show-1', $this->store->dequeueShow());
        } finally {
            foreach (array_merge(glob($this->testQueueDir . '/*-show-1*') ?: []) as $file) {
                @chmod($file, 0644);
            }
        }
    }

    public function testCorruptEntryNullsExactlyOneCallAndIsDropped(): void
    {
        file_put_contents($this->testQueueDir . '/' . str_repeat('0', 19) . '5-creep.lock', "\n");
        $this->store->enqueueShow('show-9');

        $this->assertNull($this->store->dequeueShow());
        $this->assertFileDoesNotExist($this->testQueueDir . '/' . str_repeat('0', 19) . '5-creep.lock');
        $this->assertSame(1, $this->store->queueSize());
        $this->assertSame('show-9', $this->store->dequeueShow());
    }

    public function testCompleteAfterReEnqueueDoesNotReapTheNewPendingShow(): void
    {
        $this->store->enqueueShow('show-1');
        $this->assertSame('show-1', $this->store->dequeueShow());

        // The detection job for show-1 is queued again while the first run is
        // still in flight; completing the first run must not eat the newcomer.
        $this->store->enqueueShow('show-1');
        $this->assertSame(1, $this->store->queueSize());

        $this->store->completeShow('show-1');

        $this->assertSame(
            1,
            $this->store->queueSize(),
            'complete() consumes the dequeued claim (token), not the re-enqueued pending file'
        );
    }

    public function testEvictionAtBoundDropsOldestStampAndLogsIt(): void
    {
        $logDir = sys_get_temp_dir() . '/phlix_marker_evict_' . uniqid('', true);
        $appLog = $logDir . '/app.log';
        mkdir($logDir, 0777, true);
        $config = $logDir . '/logger.php';
        file_put_contents(
            $config,
            "<?php return ['default' => 'file', 'handlers' => ['file' => "
            . "['type' => 'stream', 'path' => " . var_export($appLog, true) . ", 'level' => 'debug']]];"
        );

        LoggerFactory::reset();
        try {
            LoggerFactory::init($config);

            $base = 5_000_000_000.0;
            $bound = $this->maxQueueSize();
            for ($i = 0; $i < $bound; $i++) {
                // Descending stamps: job-0999 is the OLDEST (first in drain
                // order) while job-0000 is lexicographically first — the two
                // laws must pick the stamp-oldest victim.
                $stamp = sprintf('%020d', (int) round(($base - $i) * 1000000));
                file_put_contents($this->testQueueDir . '/' . $stamp . '-job-' . sprintf('%04d', $i) . '.lock', "x\n");
            }
            $this->assertSame($bound, $this->store->queueSize());

            $this->store->enqueueShow('newcomer');

            $this->assertSame($bound, $this->store->queueSize(), 'the bound holds after eviction + insert');
            $this->assertSame([], glob($this->testQueueDir . '/0*-job-0999.lock'), 'the oldest stamp is the victim');
            $this->assertNotEmpty(glob(
                $this->testQueueDir . '/' . sprintf('%020d', (int) round($base * 1000000)) . '-job-0000.lock'
            ), 'the newest survives');
            $this->assertCount(1, glob($this->testQueueDir . '/0*-newcomer.lock'), 'the newcomer entered the queue');

            $log = is_file($appLog) ? (string) file_get_contents($appLog) : '';
            $this->assertStringContainsString('evicted', $log, 'eviction is never a silent hole');
            $this->assertStringContainsString('job-0999', $log, 'the dropped show id is named in the log');
        } finally {
            LoggerFactory::reset();
            // PHPUnit 12.5.50 captures error_log per test: leave the factory
            // configured (repo handlers) instead of bare, so a later resolve in
            // this child never fires the once-014 belt notice as test output.
            \Phlix\Common\Logger\LoggerFactory::init(dirname(__DIR__, 5) . '/config/logger.php');
            @unlink($config);
            @unlink($appLog);
            @rmdir($logDir);
            $leftovers = glob($this->testQueueDir . '/*.lock');
            if ($leftovers !== false) {
                foreach ($leftovers as $file) {
                    @unlink($file);
                }
            }
        }
    }

    /**
     * Read the queue bound through reflection: it is a private implementation
     * detail the store itself enforces.
     */
    private function maxQueueSize(): int
    {
        $constant = (new \ReflectionClass(MarkerCandidateStore::class))->getReflectionConstant('MAX_QUEUE_SIZE');
        $this->assertNotFalse($constant, 'the marker queue must carry its own bound');

        return (int) $constant->getValue();
    }
}
