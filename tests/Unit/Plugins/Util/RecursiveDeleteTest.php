<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Util;

use Phlix\Plugins\Util\RecursiveDelete;
use PHPUnit\Framework\TestCase;

final class RecursiveDeleteTest extends TestCase
{
    private string $tmpDir = '';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir() . '/phlix_recdel_' . uniqid('', true);
        mkdir($this->tmpDir, 0775, true);
    }

    #[\Override]
    protected function tearDown(): void
    {
        parent::tearDown();
        if (is_dir($this->tmpDir)) {
            @system('rm -rf ' . escapeshellarg($this->tmpDir));
        }
    }

    public function test_remove_no_op_for_missing_path(): void
    {
        $this->expectNotToPerformAssertions();
        RecursiveDelete::remove($this->tmpDir . '/does-not-exist');
    }

    public function test_remove_deletes_single_file(): void
    {
        $file = $this->tmpDir . '/foo.txt';
        file_put_contents($file, 'hi');

        RecursiveDelete::remove($file);

        $this->assertFileDoesNotExist($file);
    }

    public function test_remove_deletes_directory_tree(): void
    {
        $root = $this->tmpDir . '/tree';
        mkdir($root . '/a/b/c', 0775, true);
        file_put_contents($root . '/top.txt', 'x');
        file_put_contents($root . '/a/b/c/leaf.txt', 'y');

        RecursiveDelete::remove($root);

        $this->assertDirectoryDoesNotExist($root);
    }

    /**
     * phlix-server-plugins-047: pins the traversal guard
     * `$entry->isDir() && !$entry->isLink()` — a symlinked entry must go down
     * the unlink branch, so the delete consumes the LINK and never follows it
     * into content outside the deleted tree. Without the guard the link to a
     * directory hits rmdir() (ENOTDIR on the link itself) and the whole delete
     * throws.
     */
    public function test_remove_deletes_symlink_children_without_following_them(): void
    {
        $root = $this->tmpDir . '/tree';
        mkdir($root . '/nested', 0775, true);
        file_put_contents($root . '/top.txt', 'x');
        file_put_contents($root . '/nested/leaf.txt', 'y');

        $externalDir = $this->tmpDir . '/outside';
        mkdir($externalDir, 0775, true);
        $externalFile = $externalDir . '/precious.txt';
        file_put_contents($externalFile, 'do not delete me');

        $this->assertTrue(symlink($externalDir, $root . '/escape'));
        $this->assertTrue(symlink($externalFile, $root . '/escape_file'));

        RecursiveDelete::remove($root);

        // Delete-scope: the staged tree itself is gone...
        $this->assertDirectoryDoesNotExist($root);
        // ...but the refusal never followed either link outward.
        $this->assertDirectoryExists($externalDir);
        $this->assertFileExists($externalFile);
        $this->assertSame('do not delete me', (string) file_get_contents($externalFile));
    }

    /**
     * phlix-server-plugins-047: the top-level arm is the same fail-safe at the
     * root — a symlink passed AS the path is unlinked, its target survives.
     */
    public function test_remove_on_symlink_path_unlinks_the_link_only(): void
    {
        $target = $this->tmpDir . '/target.txt';
        file_put_contents($target, 'keep');
        $link = $this->tmpDir . '/link.txt';
        $this->assertTrue(symlink($target, $link));

        RecursiveDelete::remove($link);

        $this->assertFalse(is_link($link));
        $this->assertFileExists($target);
        $this->assertSame('keep', (string) file_get_contents($target));
    }
}
