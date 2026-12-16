<?php

namespace Phlix\Tests\Unit\Media\Streaming;

use PHPUnit\Framework\TestCase;
use Phlix\Media\Streaming\HlsStreamer;
use Phlix\Media\Streaming\QualitySelector;

class HlsStreamerTest extends TestCase
{
    private HlsStreamer $hlsStreamer;
    private string $segmentDir;

    #[\Override]
    protected function setUp(): void
    {
        $this->segmentDir = sys_get_temp_dir() . '/phlix_test_segments_' . uniqid();
        mkdir($this->segmentDir, 0755, true);

        $this->hlsStreamer = new HlsStreamer(
            $this->segmentDir,
            'http://localhost:8096',
            new QualitySelector()
        );
    }

    #[\Override]
    protected function tearDown(): void
    {
        // Cleanup test directory
        $this->cleanupDirectory($this->segmentDir);
    }

    private function cleanupDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $files = glob("{$dir}/*") ?: [];
        foreach ($files as $file) {
            if (is_dir($file)) {
                $this->cleanupDirectory($file);
            } else {
                unlink($file);
            }
        }
        rmdir($dir);
    }

    public function testGenerateMasterPlaylist(): void
    {
        $levels = [
            ['bandwidth' => 5000000, 'width' => 1920, 'height' => 1080, 'name' => '1080p'],
        ];

        $playlist = $this->hlsStreamer->generateMasterPlaylist('test-job', $levels);

        $this->assertStringContainsString('#EXTM3U', $playlist);
        $this->assertStringContainsString('#EXT-X-STREAM-INF', $playlist);
        $this->assertStringContainsString('BANDWIDTH=5000000', $playlist);
    }

    public function testGenerateVariantPlaylist(): void
    {
        $segments = [
            ['duration' => 6],
            ['duration' => 6],
            ['duration' => 6],
        ];

        $playlist = $this->hlsStreamer->generateVariantPlaylist('test-job', 0, $segments, 6);

        $this->assertStringContainsString('#EXTM3U', $playlist);
        $this->assertStringContainsString('#EXTINF:6,', $playlist);
        $this->assertStringContainsString('#EXT-X-ENDLIST', $playlist);
    }

    public function testGetSegmentPath(): void
    {
        $path = $this->hlsStreamer->getSegmentPath('4535cc6a-0a25-4d69-a0f2-6fdc6804f749', 0, 5);

        $this->assertStringContainsString('4535cc6a-0a25-4d69-a0f2-6fdc6804f749', $path);
        $this->assertStringContainsString('segment_0_005', $path);
        $this->assertStringEndsWith('.ts', $path);
    }

    public function testSegmentExistsReturnsFalseForNonExistent(): void
    {
        $exists = $this->hlsStreamer->segmentExists('7f7a0b52-1c8d-4b0e-9f3a-2d6e5c4b3a19', 0, 0);

        $this->assertFalse($exists);
    }

    public function testGetPlaylistUrl(): void
    {
        $url = $this->hlsStreamer->getPlaylistUrl('25521eaa-1649-4e23-9414-786bd11bca5d');

        $this->assertStringContainsString('hls/25521eaa-1649-4e23-9414-786bd11bca5d/playlist.m3u8', $url);
    }

    public function testGetVariantPlaylistUrl(): void
    {
        $url = $this->hlsStreamer->getVariantPlaylistUrl('25521eaa-1649-4e23-9414-786bd11bca5d', 1);

        $this->assertStringContainsString('hls/25521eaa-1649-4e23-9414-786bd11bca5d/stream_1.m3u8', $url);
    }

    public function testGetSegmentCountReturnsZeroForEmptyJob(): void
    {
        $count = $this->hlsStreamer->getSegmentCount('3d9c1e77-5a04-4c81-b6f2-08e7d9a24c51', 0);

        $this->assertEquals(0, $count);
    }

    public function testCleanupJobRemovesDirectory(): void
    {
        $jobId = '91ab3f60-27c4-4d5e-8a1b-6f0c2d9e5b73';
        $jobDir = "{$this->segmentDir}/{$jobId}";
        mkdir($jobDir, 0755, true);
        file_put_contents("{$jobDir}/test.ts", 'test content');

        $this->assertTrue(is_dir($jobDir));

        $this->hlsStreamer->cleanupJob($jobId);

        $this->assertFalse(is_dir($jobDir));
    }

    public function testSavePlaylistCreatesDirectoryAndFile(): void
    {
        $jobId = '58c2d9a4-e10b-4f73-9c84-2a6d0f1b7e55';
        $filename = 'playlist.m3u8';
        $content = "#EXTM3U\n#EXT-X-VERSION:3\n";

        $this->hlsStreamer->savePlaylist($jobId, $content, $filename);

        $expectedPath = "{$this->segmentDir}/{$jobId}/{$filename}";
        $this->assertTrue(file_exists($expectedPath));
        $this->assertEquals($content, file_get_contents($expectedPath));
    }

    public function testGetJobDirectory(): void
    {
        $jobId = 'be04fd51-bd8e-4abb-885e-6048c18fcf48';
        $dir = $this->hlsStreamer->getJobDirectory($jobId);

        $this->assertEquals("{$this->segmentDir}/{$jobId}", $dir);
    }

    /**
     * Fail-loud shape law (2026-11-03 review server__secaudit, Critical): the
     * raw interpolation is now only callable with a canonical v4 id. Wire
     * callers gate upstream with the 400; this arm exists so a FUTURE internal
     * caller cannot silently re-inherit the traversal hole.
     */
    public function testGetJobDirectoryRefusesNonUuidShapes(): void
    {
        foreach (['..', '../..', '../../etc/passwd', 'job-1', ''] as $shape) {
            try {
                $this->hlsStreamer->getJobDirectory($shape);
                $this->fail('getJobDirectory accepted a non-UUID id: ' . $shape);
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('canonical UUID', $e->getMessage());
            }
        }
    }

    public function testGetSegmentDirectoryExposesTheTrustedBase(): void
    {
        $this->assertSame($this->segmentDir, $this->hlsStreamer->getSegmentDirectory());
    }

    /**
     * Defense symmetry (S-server-stream-30 / finding phlix-server-stream-035):
     * getJobDirectory's v4 gate is no longer the only door — every public
     * builder that interpolates a job id into a path or URL (directly or via
     * delegation) refuses a non-v4 id with the same fail-loud throw.
     * Mutating any single guard call away reddens exactly this suite.
     */
    public function testEveryInterpolatingBuilderRefusesNonUuidJobIds(): void
    {
        $seams = [
            'getSegmentPath' => fn (string $id): string => $this->hlsStreamer->getSegmentPath($id, 0, 1),
            'segmentExists' => fn (string $id): bool => $this->hlsStreamer->segmentExists($id, 0, 1),
            'getSegmentContent' => fn (string $id) => $this->hlsStreamer->getSegmentContent($id, 0, 1),
            'setSegmentContent' => fn (string $id) => $this->hlsStreamer->setSegmentContent($id, 0, 1, 'bytes'),
            'getSegmentUrl' => fn (string $id): string => $this->hlsStreamer->getSegmentUrl($id, 0, 1),
            'getPlaylistUrl' => fn (string $id): string => $this->hlsStreamer->getPlaylistUrl($id),
            'getVariantPlaylistUrl' => fn (string $id): string => $this->hlsStreamer->getVariantPlaylistUrl($id, 0),
            'getStreamUrl' => fn (string $id): string => $this->hlsStreamer->getStreamUrl(['id' => $id]),
            'getCastStreamUrl' => fn (string $id): string => $this->hlsStreamer->getCastStreamUrl(['id' => $id]),
            'getAirPlayStreamUrl' => fn (string $id): string => $this->hlsStreamer->getAirPlayStreamUrl(['id' => $id]),
            'getJobDirectory' => fn (string $id): string => $this->hlsStreamer->getJobDirectory($id),
            'savePlaylist' => fn (string $id) => $this->hlsStreamer->savePlaylist($id, "#EXTM3U\n", 'playlist.m3u8'),
            'cleanupJob' => fn (string $id) => $this->hlsStreamer->cleanupJob($id),
            'getSegmentCount' => fn (string $id): int => $this->hlsStreamer->getSegmentCount($id, 0),
        ];

        foreach ($seams as $name => $call) {
            foreach (['..', '../..', '../../etc/passwd', 'job-1', ''] as $shape) {
                try {
                    $call($shape);
                    $this->fail($name . ' accepted a non-UUID job id: ' . $shape);
                } catch (\InvalidArgumentException $e) {
                    $this->assertStringContainsString('canonical UUID', $e->getMessage());
                }
            }
        }
    }

    /**
     * Positive arm of the same law: the guarded delegates (URL trio derived
     * from getPlaylistUrl, segment readers derived from getSegmentPath) must
     * keep producing their exact pre-step strings for a canonical v4 id —
     * the gate must not break the happy path.
     */
    public function testDelegatingBuildersStillServeCanonicalUuidJobIds(): void
    {
        $jobId = '4535cc6a-0a25-4d69-a0f2-6fdc6804f749';

        $this->assertSame(
            'http://localhost:8096/hls/' . $jobId . '/playlist.m3u8',
            $this->hlsStreamer->getStreamUrl(['id' => $jobId]),
        );
        $this->assertSame(
            'http://localhost:8096/hls/' . $jobId . '/playlist.m3u8',
            $this->hlsStreamer->getCastStreamUrl(['id' => $jobId]),
        );
        $this->assertSame(
            $this->hlsStreamer->getSegmentPath($jobId, 1, 42),
            $this->hlsStreamer->getSegmentUrl($jobId, 1, 42),
        );
        $this->assertNull($this->hlsStreamer->getSegmentContent($jobId, 0, 0));
        $this->assertFalse($this->hlsStreamer->segmentExists($jobId, 0, 0));
    }
}
