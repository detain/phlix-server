<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\MediaAsset;

use Phlix\Media\MediaAsset\MediaAssetJob;
use Phlix\Media\MediaAsset\MediaAssetJobStore;
use PHPUnit\Framework\TestCase;

/**
 * S-server-library-08 (finding -013): the chapter-kind mirror of the engine's
 * bounded requeue ladder, implemented against MediaAssetJobStore's own
 * two-kind directory. Failed chapter runs requeue at the tail up to 3
 * consecutive failures (dot-named per-item sidecar), then dead-letter;
 * complete() resets; clear() sweeps; a tokenless fail is inert. Stream-probe
 * jobs keep their own payload-carried ladder and are untouched by this law.
 */
final class MediaAssetJobStoreChapterLadderTest extends TestCase
{
    private string $dir;
    private MediaAssetJobStore $store;

    #[\Override]
    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phlix_asset_ladder_' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0755, true);
        $this->store = new MediaAssetJobStore($this->dir);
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
            array_map('basename', (array) glob($this->dir . '/*.job.json')),
            static fn ($n): bool => is_string($n)
        ));
    }

    public function testAFailedChapterRunRequeuesAtTheTail(): void
    {
        $this->store->enqueue(new MediaAssetJob('item-1', '/media/item-1.mkv', 100));

        $job = $this->store->dequeue();
        $this->assertInstanceOf(MediaAssetJob::class, $job);
        $this->store->failAndRequeue('item-1');

        $this->assertSame(1, $this->store->queueSize(), 'the failed chapter job must ride back into the queue');
        $this->assertSame([], array_filter((array) glob($this->dir . '/*.inflight.*'), 'is_file'));
        $this->assertMatchesRegularExpression('/^\d{20}-item-1\.job\.json$/', $this->pendingNames()[0]);
        $this->assertStringEqualsFile($this->dir . '/.item-1.attempts', '1');
        $bytes = (string) file_get_contents($this->dir . '/' . $this->pendingNames()[0]);
        $this->assertStringContainsString('"item_id":"item-1"', $bytes, 'the payload bytes ride along unchanged');
    }

    public function testTheLadderDeadLettersAPoisonChapterJobAtTheBound(): void
    {
        $this->store->enqueue(new MediaAssetJob('item-1', '/media/item-1.mkv', 100));

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $this->assertInstanceOf(MediaAssetJob::class, $this->store->dequeue(), "attempt $attempt claims the entry");
            $this->store->failAndRequeue('item-1');
        }

        $this->assertSame(0, $this->store->queueSize(), 'the bound releases the queue');
        $this->assertFileDoesNotExist($this->dir . '/.item-1.attempts');

        $dead = (array) glob($this->dir . '/*.job.json.deadletter');
        $this->assertCount(1, $dead);
        $this->assertMatchesRegularExpression('/^\d{20}-item-1\.job\.json\.deadletter$/', basename($dead[0]));
        $bytes = (string) file_get_contents($dead[0]);
        $this->assertStringContainsString(
            '"item_id":"item-1"',
            $bytes,
            'dead-lettering preserves the payload for audit'
        );
    }

    public function testASuccessfulRunResetsTheLadderCounter(): void
    {
        $this->store->enqueue(new MediaAssetJob('item-1', '/media/item-1.mkv', 100));

        $this->store->dequeue();
        $this->store->failAndRequeue('item-1');
        $this->assertStringEqualsFile($this->dir . '/.item-1.attempts', '1');

        $this->store->dequeue();
        $this->store->complete('item-1');
        $this->assertFileDoesNotExist($this->dir . '/.item-1.attempts', 'success resets the consecutive-failure count');

        $this->store->enqueue(new MediaAssetJob('item-1', '/media/item-1.mkv', 100));
        $this->store->dequeue();
        $this->store->failAndRequeue('item-1');
        $this->assertStringEqualsFile($this->dir . '/.item-1.attempts', '1');
    }

    public function testAFailWithoutAnInFlightClaimTouchesNothing(): void
    {
        $this->store->enqueue(new MediaAssetJob('item-1', '/media/item-1.mkv', 100));
        $before = $this->pendingNames();

        $peer = new MediaAssetJobStore($this->dir);
        $peer->failAndRequeue('item-1');

        $this->assertSame($before, $this->pendingNames(), 'no blind sweep on the failure path');
        $this->assertFileDoesNotExist($this->dir . '/.item-1.attempts');
        $this->assertSame(1, $this->store->queueSize());
    }

    public function testClearSweepsTheLadderResidue(): void
    {
        $this->store->enqueue(new MediaAssetJob('item-1', '/media/item-1.mkv', 100));
        $this->store->dequeue();
        $this->store->failAndRequeue('item-1');
        $this->assertFileExists($this->dir . '/.item-1.attempts');

        $this->store->clear();

        $files = array_merge((array) glob($this->dir . '/*'), (array) glob($this->dir . '/.*'));
        $this->assertSame([], array_filter($files, static fn (mixed $f): bool => is_string($f) && is_file($f)));
    }
}
