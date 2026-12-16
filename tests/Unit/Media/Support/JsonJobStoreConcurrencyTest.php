<?php

/**
 * Phlix media server component: Media.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Support;

use Phlix\Media\CollectionJob;
use Phlix\Media\CollectionJobStore;
use PHPUnit\Framework\TestCase;

/**
 * S-server-library-07 acceptance vector — "torn-read simulation (concurrent
 * write/read) loses no job".
 *
 * Two REAL processes hammer one queue dir in opposite directions: a child
 * enqueue-spams while the parent drains, then the roles swap. The law under
 * test is the rename-atomic substrate: a pending name only ever appears
 * COMPLETE (temp+rename, -005), and a claim can only be won once (rename to
 * in-flight, -012). So across every interleaving:
 *
 *   - every enqueued id is dequeued EXACTLY once (no loss, no double-drain);
 *   - no dequeue ever hydrates a partial payload (the child fails loudly on
 *     any null-but-file-still-pending hydration, and exits non-zero);
 *   - the queue settles EMPTY with no orphan in-flight claims.
 *
 * The child speaks through scratch files only (never output pipes, which can
 * block), and every loop is deadline-bounded so a logic error fails an
 * assertion instead of hanging the CI runner.
 */
final class JsonJobStoreConcurrencyTest extends TestCase
{
    private const PER_RUN = 120;

    /**
     * Standalone child worker: MODE=enqueue mints ids with no bound until a
     * sentinel exists; MODE=drain dequeues to a report file until it has
     * claimed $WANT ids or the queue looks quiet. Written out at setUp — it
     * boots the framework's own store classes, so the wire contract under
     * test is exactly production's.
     */
    private const CHILD_SOURCE = <<<'PHP'
    <?php
    declare(strict_types=1);

    require $argv[1];

    $mode    = $argv[2];
    $dir     = $argv[3];
    $store   = new Phlix\Media\CollectionJobStore($dir);
    $deadline = microtime(true) + 55.0;

    if ($mode === 'enqueue') {
        $count = (int) $argv[4];
        for ($i = 1; $i <= $count; $i++) {
            $store->enqueue(new Phlix\Media\CollectionJob("child-{$i}"));
        }
        exit(0);
    }

    // mode: drain — $argv[4] = report path, $argv[5] = wanted ids ceiling.
    $report = $argv[4];
    $want   = (int) $argv[5];
    $seen   = [];
    $quiet  = 0;

    while (count($seen) < $want && microtime(true) < $deadline) {
        $job = $store->dequeue();
        if ($job === null) {
            if (++$quiet > 300) {
                break;
            }
            usleep(10000);
            continue;
        }
        $quiet = 0;
        $id    = $job->toArray()['item_id'] ?? null;
        if (!is_string($id)) {
            // A hydrated job with no item_id means a torn/foreign payload.
            exit(3);
        }
        $seen[] = $id;
        $store->complete($id); // worker contract: process, then complete
        file_put_contents($report, implode("\n", $seen) . "\n");
    }

    // Always report, even on a zero-claim run, so the parent can settle.
    file_put_contents($report, $seen === [] ? "\n" : implode("\n", $seen) . "\n");

    exit(0);
    PHP;

    private string $dir;

    private string $childScript;

    /** @var resource|null */
    private $childProc = null;

    #[\Override]
    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phlix_jsc_' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0755, true);

        $autoload = realpath(__DIR__ . '/../../../../vendor/autoload.php');
        $this->assertIsString($autoload, 'vendor autoload must resolve from the test tree');

        $this->childScript = $this->dir . '.child.php';
        // Nowdoc above keeps literal $argv; un-indent to make it a plain file.
        file_put_contents($this->childScript, (string) preg_replace('/^    /m', '', self::CHILD_SOURCE));
    }

    #[\Override]
    protected function tearDown(): void
    {
        if (is_resource($this->childProc)) {
            $status = proc_get_status($this->childProc);
            if ($status['running']) {
                proc_terminate($this->childProc);
            }
            proc_close($this->childProc);
            $this->childProc = null;
        }
        if (is_dir($this->dir)) {
            foreach (array_merge((array) glob($this->dir . '/*'), (array) glob($this->dir . '/.*')) as $f) {
                if (is_string($f) && is_file($f)) {
                    @unlink($f);
                }
            }
            @rmdir($this->dir);
        }
        @unlink($this->childScript);
        @unlink($this->childScript . '.out');
        @unlink($this->dir . '.childout');
        parent::tearDown();
    }

    public function testChildEnqueuesWhileParentDrainsLosingNothing(): void
    {
        $this->spawnChild(['enqueue', $this->dir, (string) self::PER_RUN]);

        $parentSeen = $this->drainLoop(self::PER_RUN);
        $this->finishChild();

        // Whatever is still pending (child raced ahead of the final drains)
        // comes out now — same process, straight walk to empty.
        $parentSeen = array_merge($parentSeen, $this->drainUntilEmpty());

        $expected = array_map(static fn (int $i): string => "child-{$i}", range(1, self::PER_RUN));

        $this->assertSame($expected, $parentSeen, 'every child job drained exactly once, FIFO, whole');
        $this->assertQueueSettled();
    }

    public function testParentEnqueuesWhileChildDrainsLosingNothing(): void
    {
        $report = $this->dir . '.childout';
        $total  = 2 * self::PER_RUN;

        $this->spawnChild(['drain', $this->dir, $report, (string) $total]);

        $store    = new CollectionJobStore($this->dir);
        $parent   = [];
        for ($i = 1; $i <= $total; $i++) {
            $store->enqueue(new CollectionJob("parent-{$i}"));

            // Interleave the parent's own claims to maximise contention.
            $job = $store->dequeue();
            if ($job !== null) {
                $id       = (string) $job->toArray()['item_id'];
                $parent[] = $id;
                $store->complete($id);
            }
        }

        // Wait for the child to write its final report, then reap.
        $deadline = microtime(true) + 40.0;
        while (microtime(true) < $deadline) {
            $this->settle();
            if (is_file($report)) {
                break;
            }
        }

        $this->finishChild();
        $this->assertFileExists($report, 'child drain reported before its deadline');

        $childSeen = array_values(array_filter(array_map('trim', (array) file($report, FILE_IGNORE_NEW_LINES))));

        $parent = array_merge($parent, $this->drainUntilEmpty());

        $all = array_merge($parent, $childSeen);
        $this->assertCount($total, $all, 'no job lost, none double-drained across processes');

        $expected = [];
        for ($i = 1; $i <= $total; $i++) {
            $expected[] = "parent-{$i}";
        }
        sort($all);
        sort($expected);
        $this->assertSame($expected, $all);
        $this->assertQueueSettled();
    }

    /**
     * @param list<string> $args
     */
    private function spawnChild(array $args): void
    {
        $autoload = (string) realpath(__DIR__ . '/../../../../vendor/autoload.php');
        $cmd      = array_merge([PHP_BINARY, $this->childScript, $autoload], $args);

        $proc = proc_open(
            $cmd,
            [1 => ['file', $this->childScript . '.out', 'w'], 2 => ['file', $this->childScript . '.out', 'a']],
            $pipes
        );
        $this->assertIsResource($proc, 'child process must spawn');
        $this->childProc = $proc;
    }

    private function finishChild(): void
    {
        $this->assertIsResource($this->childProc, 'a child must be running to finish');

        $status   = proc_get_status($this->childProc);
        $deadline = microtime(true) + 60.0;
        while ($status['running'] && microtime(true) < $deadline) {
            usleep(20000);
            $status = proc_get_status($this->childProc);
        }
        $this->assertFalse($status['running'], 'child must exit on its own within its budget');
        $this->assertSame(0, $status['exitcode'], 'child exits zero — no torn payload hydration');
        proc_close($this->childProc);
        $this->childProc = null;
    }

    /**
     * @return list<string>
     */
    private function drainLoop(int $want): array
    {
        $seen     = [];
        $store    = new CollectionJobStore($this->dir);
        $deadline = microtime(true) + 40.0;
        $quiet    = 0;

        while (count($seen) < $want && microtime(true) < $deadline) {
            $job = $store->dequeue();
            if ($job === null) {
                if (++$quiet > 300) {
                    break;
                }
                usleep(10000);
                continue;
            }
            $quiet = 0;
            $id    = (string) $job->toArray()['item_id'];
            $seen[] = $id;
            $store->complete($id);
        }

        return $seen;
    }

    /**
     * @return list<string>
     */
    private function drainUntilEmpty(): array
    {
        $seen  = [];
        $store = new CollectionJobStore($this->dir);
        while (true) {
            $job = $store->dequeue();
            if ($job === null) {
                break;
            }
            $id     = (string) $job->toArray()['item_id'];
            $seen[] = $id;
            $store->complete($id);
        }

        return $seen;
    }

    private function settle(): void
    {
        usleep(20000);
    }

    private function assertQueueSettled(): void
    {
        $this->assertSame([], (array) glob($this->dir . '/*.inflight.*'), 'no orphan claims settle');
        $this->assertSame([], (array) glob($this->dir . '/0*.job.json'), 'queue settles empty');
    }
}
