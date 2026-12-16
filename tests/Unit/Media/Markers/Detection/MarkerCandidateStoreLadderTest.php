<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Markers\Detection;

use Phlix\Media\Markers\Detection\MarkerCandidateStore;
use PHPUnit\Framework\TestCase;

/**
 * S-server-library-08 (finding -013): the show-queue mirror of the engine's
 * bounded requeue ladder, against MarkerCandidateStore's own `.lock` grammar.
 * A failed detection requeues the claimed entry at the tail up to 3
 * consecutive failures (dot-named per-show sidecar), then dead-letters the
 * bytes; completeShow() resets; clear() sweeps; a tokenless fail is inert.
 */
final class MarkerCandidateStoreLadderTest extends TestCase
{
    private string $dir;

    #[\Override]
    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phlix_show_ladder_' . bin2hex(random_bytes(6));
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

    /**
     * @return list<string>
     */
    private function pendingNames(): array
    {
        return array_values(array_filter(
            array_map('basename', (array) glob($this->dir . '/*.lock')),
            static fn ($n): bool => is_string($n)
        ));
    }

    public function testAFailedDetectionRequeuesTheShowAtTheTail(): void
    {
        $store = new MarkerCandidateStore($this->dir);
        $store->enqueueShow('show-1');

        $this->assertSame('show-1', $store->dequeueShow());
        $store->failAndRequeue('show-1');

        $this->assertSame(1, $store->queueSize(), 'the failed show must ride back into the queue');
        $this->assertSame([], array_filter((array) glob($this->dir . '/*.inflight.*'), 'is_file'));
        $this->assertSame(1, count($this->pendingNames()));
        $this->assertMatchesRegularExpression('/^\d{20}-show-1\.lock$/', $this->pendingNames()[0]);
        $this->assertStringEqualsFile($this->dir . '/.show-1.attempts', '1');
        $this->assertStringEqualsFile(
            $this->dir . '/' . $this->pendingNames()[0],
            "show-1\n",
            'the raw show-id payload rides along unchanged'
        );
    }

    public function testTheLadderDeadLettersAPoisonShowAtTheBound(): void
    {
        $store = new MarkerCandidateStore($this->dir);
        $store->enqueueShow('show-1');

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $this->assertSame('show-1', $store->dequeueShow(), "attempt $attempt claims the entry");
            $store->failAndRequeue('show-1');
        }

        $this->assertSame(0, $store->queueSize(), 'the bound releases the queue');
        $this->assertFileDoesNotExist($this->dir . '/.show-1.attempts');

        $dead = (array) glob($this->dir . '/*.lock.deadletter');
        $this->assertCount(1, $dead);
        $this->assertMatchesRegularExpression('/^\d{20}-show-1\.lock\.deadletter$/', basename($dead[0]));
        $this->assertStringEqualsFile($dead[0], "show-1\n", 'dead-lettering preserves the payload for audit');
    }

    public function testASuccessfulRunResetsTheLadderCounter(): void
    {
        $store = new MarkerCandidateStore($this->dir);
        $store->enqueueShow('show-1');

        $this->assertSame('show-1', $store->dequeueShow());
        $store->failAndRequeue('show-1');
        $this->assertStringEqualsFile($this->dir . '/.show-1.attempts', '1');

        $this->assertSame('show-1', $store->dequeueShow());
        $store->completeShow('show-1');
        $this->assertFileDoesNotExist($this->dir . '/.show-1.attempts', 'success resets the consecutive-failure count');

        $store->enqueueShow('show-1');
        $this->assertSame('show-1', $store->dequeueShow());
        $store->failAndRequeue('show-1');
        $this->assertStringEqualsFile($this->dir . '/.show-1.attempts', '1');
    }

    public function testAFailWithoutAnInFlightClaimTouchesNothing(): void
    {
        $owner = new MarkerCandidateStore($this->dir);
        $owner->enqueueShow('show-1');
        $before = $this->pendingNames();

        $peer = new MarkerCandidateStore($this->dir);
        $peer->failAndRequeue('show-1');

        $this->assertSame($before, $this->pendingNames(), 'no blind sweep on the failure path');
        $this->assertFileDoesNotExist($this->dir . '/.show-1.attempts');
        $this->assertSame(1, $owner->queueSize());
    }

    public function testClearSweepsTheLadderResidue(): void
    {
        $store = new MarkerCandidateStore($this->dir);
        $store->enqueueShow('show-1');
        $this->assertSame('show-1', $store->dequeueShow());
        $store->failAndRequeue('show-1');
        $this->assertFileExists($this->dir . '/.show-1.attempts');

        $store->clear();

        $files = array_merge((array) glob($this->dir . '/*'), (array) glob($this->dir . '/.*'));
        $this->assertSame([], array_filter($files, static fn (mixed $f): bool => is_string($f) && is_file($f)));
    }
}
