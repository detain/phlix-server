<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\MediaAsset;

use Phlix\Media\MediaAsset\MediaAssetArtifactPruner;
use PHPUnit\Framework\TestCase;

/**
 * S-server-library-15 (finding phlix-server-library-018): the pruner removes
 * exactly one item's chapters/<id> + trickplay/<id> subtrees — never the
 * sibling subtrees, never the transcode segment dirs, and never for an id
 * that is not a plain item id.
 */
final class MediaAssetArtifactPrunerTest extends TestCase
{
    private const BYTES = "JPEG-bytes\n";

    private string $root;

    /** @var list<string> Outside-target dirs planted as symlink destinations. */
    private array $outsideDirs = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/asset_pruner_' . uniqid('', true);
        foreach (['chapters', 'trickplay', 'segments'] as $sub) {
            mkdir($this->root . '/' . $sub, 0755, true);
        }
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
        foreach ($this->outsideDirs as $dir) {
            $this->removeDirectory($dir);
        }
    }

    /**
     * A real directory OUTSIDE the transcode tree with collateral inside —
     * the destination a planted symlink points at. It must never be entered.
     */
    private function makeOutsideTarget(): string
    {
        $dir = sys_get_temp_dir() . '/pruner_outside_' . uniqid('', true);
        mkdir($dir . '/deep', 0755, true);
        file_put_contents($dir . '/collateral.txt', self::BYTES);
        file_put_contents($dir . '/deep/inner.txt', self::BYTES);
        $this->outsideDirs[] = $dir;

        return $dir;
    }

    private function removeDirectory(string $dir): void
    {
        if (is_link($dir)) {
            unlink($dir);

            return;
        }
        if (!is_dir($dir)) {
            return;
        }
        foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $entry) {
            $path = $dir . '/' . $entry;
            if (is_link($path)) {
                unlink($path);
                continue;
            }
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }
        rmdir($dir);
    }

    private function seedItem(string $itemId, string $subdir, bool $nested = false): string
    {
        $dir = $this->root . '/' . $subdir . '/' . $itemId;
        mkdir($dir, 0755, true);
        if ($nested) {
            mkdir($dir . '/deep', 0755, true);
            file_put_contents($dir . '/deep/inner.jpg', self::BYTES);
        }
        file_put_contents($dir . '/file.jpg', self::BYTES);

        return $dir;
    }

    public function testPruneItemRemovesBothSubtreesIncludingNestedFiles(): void
    {
        $chapters = $this->seedItem('item-A', 'chapters', nested: true);
        $trickplay = $this->seedItem('item-A', 'trickplay');

        (new MediaAssetArtifactPruner($this->root))->pruneItem('item-A');

        $this->assertDirectoryDoesNotExist($chapters);
        $this->assertDirectoryDoesNotExist($trickplay);
    }

    public function testPruneItemLeavesOtherItemsAndSegmentDirsAlone(): void
    {
        $this->seedItem('item-A', 'chapters');
        $this->seedItem('item-A', 'trickplay');
        $otherChapters = $this->seedItem('item-B', 'chapters');
        $otherTrickplay = $this->seedItem('item-B', 'trickplay');
        $segmentDir = $this->root . '/segments/item-A';
        mkdir($segmentDir, 0755, true);
        file_put_contents($segmentDir . '/seg-0.ts', self::BYTES);

        (new MediaAssetArtifactPruner($this->root))->pruneItem('item-A');

        $this->assertDirectoryExists($otherChapters);
        $this->assertFileExists($otherChapters . '/file.jpg');
        $this->assertDirectoryExists($otherTrickplay);
        $this->assertFileExists($segmentDir . '/seg-0.ts', 'Transcode segment dirs are not the pruner\'s vocabulary.');
    }

    public function testUnsafeIdsAreRefusedAndRemoveNothing(): void
    {
        // A parent-escape id would resolve onto the sibling item below; the
        // grammar guard must refuse it instead of deleting through '..'.
        $this->seedItem('victim', 'chapters');
        $this->seedItem('victim', 'trickplay');
        $pruner = new MediaAssetArtifactPruner($this->root);

        foreach (['../victim', 'a/b', '', '.hidden', '-lead', 'sp ace'] as $bad) {
            $pruner->pruneItem($bad);
        }

        $this->assertDirectoryExists($this->root . '/chapters/victim');
        $this->assertDirectoryExists($this->root . '/trickplay/victim');
    }

    public function testArtifactDirResolvesPlainIdsAndRefusesTheRest(): void
    {
        $this->assertSame(
            $this->root . '/chapters/item-1_2.5-A',
            MediaAssetArtifactPruner::artifactDir($this->root, MediaAssetArtifactPruner::CHAPTERS_SUBDIR, 'item-1_2.5-A')
        );
        $this->assertNull(MediaAssetArtifactPruner::artifactDir($this->root, MediaAssetArtifactPruner::TRICKPLAY_SUBDIR, '../x'));
        $this->assertNull(MediaAssetArtifactPruner::artifactDir($this->root, MediaAssetArtifactPruner::TRICKPLAY_SUBDIR, '/abs'));
        $this->assertNull(MediaAssetArtifactPruner::artifactDir($this->root, MediaAssetArtifactPruner::TRICKPLAY_SUBDIR, '.'));
    }

    public function testTruncateChaptersDropsTheDirAndNeverTouchesTrickplay(): void
    {
        $chapters = $this->seedItem('item-C', 'chapters');
        $trickplay = $this->seedItem('item-C', 'trickplay');

        (new MediaAssetArtifactPruner($this->root))->truncateChapters('item-C');

        $this->assertDirectoryDoesNotExist($chapters);
        $this->assertDirectoryExists($trickplay);
    }

    public function testTruncateChaptersIsNoOpWhenAbsentAndNeverCreates(): void
    {
        $pruner = new MediaAssetArtifactPruner($this->root);

        $pruner->truncateChapters('never-existed');

        $this->assertDirectoryDoesNotExist($this->root . '/chapters/never-existed');
    }

    public function testPruneItemDoesNotFollowRootPositionSymlinkForChapters(): void
    {
        $outside = $this->makeOutsideTarget();
        $link = $this->root . '/chapters/item-D';
        symlink($outside, $link);

        (new MediaAssetArtifactPruner($this->root))->pruneItem('item-D');

        $this->assertFileExists(
            $outside . '/collateral.txt',
            'A symlink at the chapters subtree root must be unlinked, never entered.'
        );
        $this->assertDirectoryExists($outside);
        $this->assertFalse(is_link($link), 'the planted root-position link itself must be removed');
        $this->assertFileDoesNotExist($link);
    }

    public function testPruneItemDoesNotFollowRootPositionSymlinkForTrickplay(): void
    {
        $outside = $this->makeOutsideTarget();
        $link = $this->root . '/trickplay/item-E';
        symlink($outside, $link);
        $chapters = $this->seedItem('item-E', 'chapters');

        (new MediaAssetArtifactPruner($this->root))->pruneItem('item-E');

        $this->assertFileExists(
            $outside . '/deep/inner.txt',
            'A symlink at the trickplay subtree root must be unlinked, never entered.'
        );
        $this->assertDirectoryDoesNotExist($chapters, 'the real sibling subtree still prunes normally');
        $this->assertFalse(is_link($link), 'the planted root-position link itself must be removed');
    }

    public function testTruncateChaptersDoesNotFollowRootPositionSymlink(): void
    {
        $outside = $this->makeOutsideTarget();
        $link = $this->root . '/chapters/item-F';
        symlink($outside, $link);
        $trickplay = $this->seedItem('item-F', 'trickplay');

        (new MediaAssetArtifactPruner($this->root))->truncateChapters('item-F');

        $this->assertFileExists(
            $outside . '/collateral.txt',
            'truncate must unlink a root-position chapters symlink, not clear its target.'
        );
        $this->assertFalse(is_link($link), 'the planted root-position link itself must be removed');
        $this->assertDirectoryExists($trickplay);
    }
}
