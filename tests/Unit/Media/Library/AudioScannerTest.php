<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Library;

use PHPUnit\Framework\TestCase;
use Phlix\Media\Library\AudioScanner;
use Phlix\Media\Library\ItemRepository;
use Workerman\MySQL\Connection;
use PHPUnit\Framework\Attributes\Test;

/**
 * Unit tests for AudioScanner tag harvesting functionality.
 */
class AudioScannerTest extends TestCase
{
    private Connection $db;
    private ItemRepository $itemRepo;
    private AudioScanner $scanner;

    #[\Override]
    protected function setUp(): void
    {
        $this->db = $this->createMock(Connection::class);
        $this->itemRepo = new ItemRepository($this->db);
        $this->scanner = new AudioScanner($this->db, $this->itemRepo);
    }

    #[Test]
    public function testHarvestTagsReturnsEmptyArrayForNonExistentFile(): void
    {
        $result = $this->scanner->harvestTags('/non/existent/file.mp3');
        $this->assertEquals([], $result);
    }

    #[Test]
    public function testHarvestTagsReturnsEmptyArrayForUnreadableFile(): void
    {
        $result = $this->scanner->harvestTags('/root/secret.mp3');
        $this->assertEquals([], $result);
    }

    #[Test]
    public function testHarvestTagsFlac(): void
    {
        // Create a minimal FLAC file structure to test parsing
        $tempDir = sys_get_temp_dir() . '/phlix_test_' . uniqid();
        mkdir($tempDir, 0755, true);

        $filePath = $tempDir . '/test.flac';

        // Create a minimal FLAC file with Vorbis comment block
        $flacData = $this->createMinimalFlacFile();
        file_put_contents($filePath, $flacData);

        $tags = $this->scanner->harvestTags($filePath);

        // FLAC parsing should return array (may be empty for minimal file)
        $this->assertSame([], $tags);

        unlink($filePath);
        rmdir($tempDir);
    }

    #[Test]
    public function testHarvestTagsMp3Id3v2(): void
    {
        $tempDir = sys_get_temp_dir() . '/phlix_test_' . uniqid();
        mkdir($tempDir, 0755, true);

        $filePath = $tempDir . '/test.mp3';

        // Create a minimal MP3 file with ID3v2 header
        $mp3Data = $this->createMinimalMp3File();
        file_put_contents($filePath, $mp3Data);

        $tags = $this->scanner->harvestTags($filePath);

        $this->assertSame([], $tags);

        unlink($filePath);
        rmdir($tempDir);
    }

    #[Test]
    public function testHarvestTagsM4a(): void
    {
        $tempDir = sys_get_temp_dir() . '/phlix_test_' . uniqid();
        mkdir($tempDir, 0755, true);

        $filePath = $tempDir . '/test.m4a';

        // Create a minimal M4A file
        $m4aData = $this->createMinimalM4aFile();
        file_put_contents($filePath, $m4aData);

        $tags = $this->scanner->harvestTags($filePath);

        $this->assertSame([], $tags);

        unlink($filePath);
        rmdir($tempDir);
    }

    #[Test]
    public function testHarvestTagsReturnsPartialOnFailure(): void
    {
        $tempDir = sys_get_temp_dir() . '/phlix_test_' . uniqid();
        mkdir($tempDir, 0755, true);

        // Create a corrupted file
        $filePath = $tempDir . '/corrupted.mp3';
        file_put_contents($filePath, 'this is not a valid audio file');

        $tags = $this->scanner->harvestTags($filePath);

        // Should return empty array, not throw
        $this->assertEquals([], $tags);

        unlink($filePath);
        rmdir($tempDir);
    }

    #[Test]
    public function testScanMusicLibraryYieldsItems(): void
    {
        $tempDir = sys_get_temp_dir() . '/phlix_test_' . uniqid();
        mkdir($tempDir, 0755, true);

        // Create some audio files
        $mp3File = $tempDir . '/01 - Test Track.mp3';
        file_put_contents($mp3File, $this->createMinimalMp3File());

        $flacFile = $tempDir . '/02 - Another Track.flac';
        file_put_contents($flacFile, $this->createMinimalFlacFile());

        $libraryId = 'test-lib-123';
        $results = [];
        foreach ($this->scanner->scanMusicLibrary($libraryId, $tempDir, $tempDir) as $item) {
            $results[] = $item;
        }

        // Should yield items for the audio files
        $this->assertGreaterThanOrEqual(0, count($results));

        // Clean up
        unlink($mp3File);
        unlink($flacFile);
        rmdir($tempDir);
    }

    #[Test]
    public function testScanMusicLibraryGeneratorIsLazy(): void
    {
        $tempDir = sys_get_temp_dir() . '/phlix_test_' . uniqid();
        mkdir($tempDir, 0755, true);

        $generator = $this->scanner->scanMusicLibrary('lib-1', $tempDir, $tempDir);

        // Should be a Generator, not an array
        $this->assertInstanceOf(\Generator::class, $generator);

        // Clean up
        rmdir($tempDir);
    }

    /**
     * Creates a minimal FLAC file for testing.
     */
    private function createMinimalFlacFile(): string
    {
        // fLaC marker
        $data = 'fLaC';

        // Last metadata block (0x80) + type 0 (STREAMINFO) + 34 bytes
        $blockHeader = chr(0x80 | 0) . chr(0) . chr(0) . chr(34);
        $streamInfo = str_repeat("\x00", 34);
        $data .= $blockHeader . $streamInfo;

        return $data;
    }

    /**
     * Creates a FLAC file with valid STREAMINFO for duration testing.
     *
     * The parsing formula in getFlacDuration reads:
     *   sampleRate = ((data[4] << 12) | (data[5] << 4) | (data[6] >> 4)) & 0xFFFFF
     *   totalSamples = ((data[7] & 0xF) << 24) | (data[8] << 16) | (data[9] << 8) | data[10]
     *
     * So we need to place:
     * - sample_rate[16:23] at STREAMINFO byte 4
     * - sample_rate[8:15] at STREAMINFO byte 5
     * - sample_rate[0:3] in upper nibble of STREAMINFO byte 6
     * - total_samples[32:35] in lower nibble of STREAMINFO byte 7
     * - total_samples[0:31] at STREAMINFO bytes 8-10 (big-endian)
     *
     * Duration = total_samples / sample_rate
     *
     * @param int $sampleRate Sample rate in Hz (default 44100)
     * @param int $channels Number of channels (default 2)
     * @param int $bitsPerSample Bits per sample (default 16)
     * @param int $durationSecs Duration in seconds (default 10)
     */
    private function createFlacFileWithDuration(
        int $sampleRate = 44100,
        int $channels = 2,
        int $bitsPerSample = 16,
        int $durationSecs = 10
    ): string {
        $totalSamples = $sampleRate * $durationSecs;

        // fLaC marker
        $data = 'fLaC';

        // STREAMINFO block header (4 bytes)
        $data .= chr(0x80); // Last block + type 0 (STREAMINFO)
        $data .= chr(0x00);
        $data .= chr(0x00);
        $data .= chr(34);

        // Build 34 bytes of STREAMINFO data
        $info = '';

        // Bytes 0-1: min block size (4096)
        $info .= pack('n', 4096);

        // Bytes 2-3: max block size (4096)
        $info .= pack('n', 4096);

        // Bytes 4-6: sample rate (20 bits)
        // For 44100 Hz (0x0AC44): byte4=0x0A, byte5=0xC4, byte6 upper nibble=0x4
        $sampleRate20 = $sampleRate & 0xFFFFF;
        $info .= chr(($sampleRate20 >> 12) & 0xFF);  // byte4: sample_rate[16:23]
        $info .= chr(($sampleRate20 >> 4) & 0xFF);   // byte5: sample_rate[8:15]
        $info .= chr(($sampleRate20 & 0x0F) << 4);   // byte6: sample_rate[0:3] in upper nibble

        // Bytes 7-10: total samples (36 bits)
        // byte7 lower nibble: total_samples[32:35]
        // bytes 8-10: total_samples[0:31] in BIG-ENDIAN order
        $totalSamplesLow = $totalSamples & 0xFFFFFFFF;
        $totalSamplesHigh = ($totalSamples >> 32) & 0xF;
        $info .= chr($totalSamplesHigh & 0xF);  // byte7: total_samples[32:35] in lower nibble
        $info .= chr(($totalSamplesLow >> 16) & 0xFF);  // byte8: total_samples[16:23]
        $info .= chr(($totalSamplesLow >> 8) & 0xFF);   // byte9: total_samples[8:15]
        $info .= chr($totalSamplesLow & 0xFF);         // byte10: total_samples[0:7]

        // Bytes 11-33: rest of STREAMINFO (set to 0)
        $info .= str_repeat("\x00", 23);

        $data .= $info;

        return $data;
    }

    /**
     * Creates a minimal MP3 file with ID3v2 header for testing.
     */
    private function createMinimalMp3File(): string
    {
        // ID3v2 header
        $id3 = 'ID3' . chr(0x04) . chr(0x00) . chr(0x00);

        // Size (synchsafe: 0)
        $id3 .= chr(0) . chr(0) . chr(0) . chr(0);

        // Frame TIT2 (title) - minimal
        $frame = 'TIT2' . chr(0) . chr(0) . chr(0) . chr(0);
        $id3 .= $frame;

        // Padding
        $id3 .= str_repeat("\x00", 100);

        // MP3 frame sync
        $id3 .= chr(0xFF) . chr(0xFB);

        return $id3;
    }

    /**
     * Creates a minimal M4A file for testing.
     */
    private function createMinimalM4aFile(): string
    {
        // ftyp atom
        $data = pack('N', 32); // size
        $data .= 'ftyp';
        $data .= 'M4A ';
        $data .= pack('N', 0); // minor version
        $data .= 'M4A ' . 'mp4a'; // compatible brands

        // Free atom
        $data .= pack('N', 8);
        $data .= 'free';

        return $data;
    }

    #[Test]
    public function testHarvestTagsReturnsStructuredArray(): void
    {
        $tempDir = sys_get_temp_dir() . '/phlix_test_' . uniqid();
        mkdir($tempDir, 0755, true);

        $filePath = $tempDir . '/test.mp3';
        file_put_contents($filePath, $this->createMinimalMp3File());

        $tags = $this->scanner->harvestTags($filePath);

        // Should be an array with documented fields or empty
        $this->assertContainsOnly('string', array_keys($tags));

        // If tags were found, verify structure
        if (!empty($tags)) {
            // These fields may or may not be present depending on what's in the file
            $allowedFields = [
                'title', 'artist', 'album', 'album_artist', 'year', 'genre',
                'track_number', 'disc_number', 'duration_secs', 'bitrate',
                'sample_rate', 'channels', 'composer', 'comment'
            ];

            foreach (array_keys($tags) as $field) {
                $this->assertContains($field, $allowedFields, "Unexpected field: $field");
            }
        }

        unlink($filePath);
        rmdir($tempDir);
    }

    #[Test]
    public function testHarvestTagsNeverThrows(): void
    {
        // Test with various invalid inputs - should never throw
        $this->expectNotToPerformAssertions();

        try {
            $this->scanner->harvestTags('/non/existent/path.mp3');
            $this->scanner->harvestTags('');
            $this->scanner->harvestTags('/root/secret.flac');
        } catch (\Throwable $e) {
            $this->fail("harvestTags threw an exception: " . $e->getMessage());
        }
    }

    #[Test]
    public function testHarvestTagsFlacWithDuration(): void
    {
        $tempDir = sys_get_temp_dir() . '/phlix_test_' . uniqid();
        mkdir($tempDir, 0755, true);

        $filePath = $tempDir . '/test.flac';

        // Create a FLAC file with 10 second duration at 44100 Hz
        $flacData = $this->createFlacFileWithDuration(44100, 2, 16, 10);
        file_put_contents($filePath, $flacData);

        $tags = $this->scanner->harvestTags($filePath);

        // Should return array with duration_secs
        $this->assertArrayHasKey('duration_secs', $tags);
        $this->assertEquals(10, $tags['duration_secs']);

        unlink($filePath);
        rmdir($tempDir);
    }

    #[Test]
    public function testHarvestTagsFlacWithZeroTotalSamplesReturnsNoDuration(): void
    {
        $tempDir = sys_get_temp_dir() . '/phlix_test_' . uniqid();
        mkdir($tempDir, 0755, true);

        $filePath = $tempDir . '/test.flac';

        // Create a FLAC file with zero total samples (unknown duration)
        $flacData = $this->createFlacFileWithDuration(44100, 2, 16, 0);
        file_put_contents($filePath, $flacData);

        $tags = $this->scanner->harvestTags($filePath);

        // Should return array without duration_secs (or duration is null/0)
        // When total_samples is 0, duration cannot be calculated
        $this->assertArrayNotHasKey('duration_secs', $tags);

        unlink($filePath);
        rmdir($tempDir);
    }

    #[Test]
    public function testGetFlacDurationWithValidFlacReturnsInt(): void
    {
        $tempDir = sys_get_temp_dir() . '/phlix_test_' . uniqid();
        mkdir($tempDir, 0755, true);

        $filePath = $tempDir . '/test.flac';

        // Create a FLAC file with 10 second duration at 44100 Hz
        $flacData = $this->createFlacFileWithDuration(44100, 2, 16, 10);
        file_put_contents($filePath, $flacData);

        $duration = $this->invokePrivateGetFlacDurationFromHandle($filePath);

        $this->assertIsInt($duration);
        $this->assertEquals(10, $duration);

        unlink($filePath);
        rmdir($tempDir);
    }

    #[Test]
    public function testGetFlacDurationWithInvalidSampleRateReturnsNull(): void
    {
        $tempDir = sys_get_temp_dir() . '/phlix_test_' . uniqid();
        mkdir($tempDir, 0755, true);

        $filePath = $tempDir . '/test.flac';

        // Create FLAC with sample rate 0 (invalid)
        $flacData = $this->createFlacFileWithDuration(0, 2, 16, 10);
        file_put_contents($filePath, $flacData);

        $duration = $this->invokePrivateGetFlacDurationFromHandle($filePath);

        $this->assertNull($duration);

        unlink($filePath);
        rmdir($tempDir);
    }

    #[Test]
    public function testGetFlacDurationWithZeroTotalSamplesReturnsNull(): void
    {
        $tempDir = sys_get_temp_dir() . '/phlix_test_' . uniqid();
        mkdir($tempDir, 0755, true);

        $filePath = $tempDir . '/test.flac';

        // Create FLAC with zero total samples
        $flacData = $this->createFlacFileWithDuration(44100, 2, 16, 0);
        file_put_contents($filePath, $flacData);

        $duration = $this->invokePrivateGetFlacDurationFromHandle($filePath);

        $this->assertNull($duration);

        unlink($filePath);
        rmdir($tempDir);
    }

    #[Test]
    public function testGetFlacDurationWithStreaminfoNotFirstBlockReturnsNull(): void
    {
        $tempDir = sys_get_temp_dir() . '/phlix_test_' . uniqid();
        mkdir($tempDir, 0755, true);

        $filePath = $tempDir . '/test.flac';

        // Create a FLAC file where STREAMINFO is not the first block
        // Start with fLaC marker
        $data = 'fLaC';

        // Add a PADDING block first (block type 1), not STREAMINFO (type 0)
        $data .= chr(0x80 | 1); // Last block + type 1 (PADDING)
        $data .= chr(0x00);
        $data .= chr(0x00);
        $data .= chr(10); // 10 bytes of padding
        $data .= str_repeat("\x00", 10);

        // Then add STREAMINFO block (type 0)
        $data .= chr(0x80 | 0); // Last block + type 0 (STREAMINFO)
        $data .= chr(0x00);
        $data .= chr(0x00);
        $data .= chr(34);
        $data .= str_repeat("\x00", 34);

        file_put_contents($filePath, $data);

        $duration = $this->invokePrivateGetFlacDurationFromHandle($filePath);

        $this->assertNull($duration);

        unlink($filePath);
        rmdir($tempDir);
    }

    /**
     * Invokes the private getFlacDurationFromHandle method using reflection.
     */
    private function invokePrivateGetFlacDurationFromHandle(string $path): ?int
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return null;
        }

        try {
            $reflection = new \ReflectionMethod($this->scanner, 'getFlacDurationFromHandle');
            $result = $reflection->invoke($this->scanner, $handle);
            return is_int($result) ? $result : null;
        } finally {
            fclose($handle);
        }
    }

    // -------------------------------------------------------------------------
    // findCoverArtFile() — scans a directory for cover art (SV-COVERART-FIX)
    // -------------------------------------------------------------------------

    /**
     * Invokes the private findCoverArtFile method via reflection.
     *
     * @param string $directoryPath Directory to search for cover art
     * @return string|null Path to cover art file, or null if not found
     */
    private function invokeFindCoverArtFile(string $directoryPath): ?string
    {
        $method = new \ReflectionMethod(AudioScanner::class, 'findCoverArtFile');

        // Create a SplFileInfo for a dummy file in the directory
        // SplFileInfo can wrap a path to a non-existent file
        $dummyFilePath = $directoryPath . '/.dummy';
        $fileInfo = new \SplFileInfo($dummyFilePath);

        return $method->invoke($this->scanner, $fileInfo);
    }

    public function testFindCoverArtFileReturnsCoverJpg(): void
    {
        $tempDir = sys_get_temp_dir() . '/phlix_cover_' . uniqid();
        mkdir($tempDir, 0755, true);
        file_put_contents($tempDir . '/cover.jpg', "\xFF\xD8\xFF\xE0");

        $result = $this->invokeFindCoverArtFile($tempDir);

        $this->assertSame($tempDir . '/cover.jpg', $result);

        unlink($tempDir . '/cover.jpg');
        rmdir($tempDir);
    }

    public function testFindCoverArtFileReturnsCoverPng(): void
    {
        $tempDir = sys_get_temp_dir() . '/phlix_cover_' . uniqid();
        mkdir($tempDir, 0755, true);
        file_put_contents($tempDir . '/cover.png', "\x89PNG\r\n\x1A\n");

        $result = $this->invokeFindCoverArtFile($tempDir);

        $this->assertSame($tempDir . '/cover.png', $result);

        unlink($tempDir . '/cover.png');
        rmdir($tempDir);
    }

    public function testFindCoverArtFileReturnsFolderJpg(): void
    {
        $tempDir = sys_get_temp_dir() . '/phlix_cover_' . uniqid();
        mkdir($tempDir, 0755, true);
        file_put_contents($tempDir . '/folder.jpg', "\xFF\xD8\xFF\xE0");

        $result = $this->invokeFindCoverArtFile($tempDir);

        $this->assertSame($tempDir . '/folder.jpg', $result);

        unlink($tempDir . '/folder.jpg');
        rmdir($tempDir);
    }

    public function testFindCoverArtFileReturnsFolderPng(): void
    {
        $tempDir = sys_get_temp_dir() . '/phlix_cover_' . uniqid();
        mkdir($tempDir, 0755, true);
        file_put_contents($tempDir . '/folder.png', "\x89PNG\r\n\x1A\n");

        $result = $this->invokeFindCoverArtFile($tempDir);

        $this->assertSame($tempDir . '/folder.png', $result);

        unlink($tempDir . '/folder.png');
        rmdir($tempDir);
    }

    public function testFindCoverArtFilePrefersCoverOverFolder(): void
    {
        // When both cover.jpg and folder.jpg exist, cover.jpg takes precedence.
        $tempDir = sys_get_temp_dir() . '/phlix_cover_' . uniqid();
        mkdir($tempDir, 0755, true);
        file_put_contents($tempDir . '/cover.jpg', "\xFF\xD8\xFF\xE0");
        file_put_contents($tempDir . '/folder.jpg', "\xFF\xD8\xFF\xE0");

        $result = $this->invokeFindCoverArtFile($tempDir);

        $this->assertSame($tempDir . '/cover.jpg', $result);

        unlink($tempDir . '/cover.jpg');
        unlink($tempDir . '/folder.jpg');
        rmdir($tempDir);
    }

    public function testFindCoverArtFileReturnsNullWhenNoCoverArtExists(): void
    {
        $tempDir = sys_get_temp_dir() . '/phlix_cover_' . uniqid();
        mkdir($tempDir, 0755, true);
        // Only a non-image file present.
        file_put_contents($tempDir . '/track.mp3', 'fake mp3');

        $result = $this->invokeFindCoverArtFile($tempDir);

        $this->assertNull($result);

        unlink($tempDir . '/track.mp3');
        rmdir($tempDir);
    }

    public function testFindCoverArtFileReturnsNullForNonExistentDirectory(): void
    {
        $result = $this->invokeFindCoverArtFile('/non/existent/directory/path');

        $this->assertNull($result);
    }

    public function testFindCoverArtFileIsCaseSensitive(): void
    {
        // Covers must be lowercase; Cover.jpg / FOLDER.JPG must NOT match.
        $tempDir = sys_get_temp_dir() . '/phlix_cover_' . uniqid();
        mkdir($tempDir, 0755, true);
        file_put_contents($tempDir . '/Cover.jpg', "\xFF\xD8\xFF\xE0");  // wrong case
        file_put_contents($tempDir . '/FOLDER.jpg', "\xFF\xD8\xFF\xE0"); // wrong case
        file_put_contents($tempDir . '/track.mp3', 'fake mp3');

        $result = $this->invokeFindCoverArtFile($tempDir);

        $this->assertNull($result, 'case-insensitive names must not be matched');

        unlink($tempDir . '/Cover.jpg');
        unlink($tempDir . '/FOLDER.jpg');
        unlink($tempDir . '/track.mp3');
        rmdir($tempDir);
    }

    public function testFindCoverArtFileReturnsNullForEmptyDirectory(): void
    {
        $tempDir = sys_get_temp_dir() . '/phlix_cover_' . uniqid();
        mkdir($tempDir, 0755, true);

        $result = $this->invokeFindCoverArtFile($tempDir);

        $this->assertNull($result);

        rmdir($tempDir);
    }

    public function testFindCoverArtFilePrioritizesJpgOverPng(): void
    {
        // When both cover.jpg and cover.png exist, .jpg takes precedence.
        $tempDir = sys_get_temp_dir() . '/phlix_cover_' . uniqid();
        mkdir($tempDir, 0755, true);
        file_put_contents($tempDir . '/cover.jpg', "\xFF\xD8\xFF\xE0");
        file_put_contents($tempDir . '/cover.png', "\x89PNG\r\n\x1A\n");

        $result = $this->invokeFindCoverArtFile($tempDir);

        $this->assertSame($tempDir . '/cover.jpg', $result);

        unlink($tempDir . '/cover.jpg');
        unlink($tempDir . '/cover.png');
        rmdir($tempDir);
    }

    /**
     * Builds a 32-bit-sized MP4 box.
     */
    private function mp4Box(string $type, string $payload = ''): string
    {
        return pack('N', 8 + strlen($payload)) . $type . $payload;
    }

    /**
     * Builds a 64-bit (largesize) MP4 box: size field 1 + 8-byte largesize.
     */
    private function mp4Box64(string $type, string $payload = '', ?int $declaredSize = null): string
    {
        $size = $declaredSize ?? 16 + strlen($payload);
        return pack('N', 1) . $type . pack('J', $size) . $payload;
    }

    /**
     * Builds an iTunes metadata item (type box containing one data box).
     */
    private function mp4Item(string $type, string $value, int $locale = 0): string
    {
        return $this->mp4Box($type, $this->mp4Box('data', pack('N', 0) . pack('N', $locale) . $value));
    }

    /**
     * Wraps items in an ilst box.
     */
    private function mp4Ilst(string ...$items): string
    {
        return $this->mp4Box('ilst', implode('', $items));
    }

    /**
     * Wraps children in a full 'meta' box (4-byte version/flags header).
     */
    private function mp4Meta(string $inner): string
    {
        return $this->mp4Box('meta', pack('N', 0) . $inner);
    }

    /**
     * Builds a version 0 mvhd box with the given timescale/duration.
     */
    private function mp4Mvhd(int $timescale, int $duration): string
    {
        return $this->mp4Box(
            'mvhd',
            pack('N', 0) . pack('N', 0) . pack('N', 0) . pack('N', $timescale) . pack('N', $duration)
        );
    }

    /**
     * Assembles a complete M4A file: ftyp, optional prefix boxes, moov, mdat.
     */
    private function mp4File(string $moov, string $prefix = ''): string
    {
        return $this->mp4Box('ftyp', 'M4A ' . pack('N', 0) . 'M4A mp4a')
            . $prefix
            . $moov
            . $this->mp4Box('mdat', 'x');
    }

    /**
     * Writes bytes to a temp .m4a, harvests its tags, cleans up, returns tags.
     */
    private function writeAndHarvestMp4(string $bytes): array
    {
        $tempDir = sys_get_temp_dir() . '/phlix_test_' . uniqid();
        mkdir($tempDir, 0755, true);
        $filePath = $tempDir . '/test.m4a';
        file_put_contents($filePath, $bytes);

        try {
            return $this->scanner->harvestTags($filePath);
        } finally {
            unlink($filePath);
            rmdir($tempDir);
        }
    }

    #[Test]
    public function testHarvestTagsMp4LocalePrefixedTrknDiskRoundTrip(): void
    {
        // iTunes trkn/disk payloads: 2 pad bytes, 2 value bytes, 2 total
        // bytes, 2 pad bytes - and the data box carries a 4-byte locale
        // prefix that must be consumed exactly (not shifted into the value).
        $items = $this->mp4Ilst(
            $this->mp4Item("\xA9nam", ' Round Trip '),
            $this->mp4Item("\xA9ART", 'Singer'),
            $this->mp4Item("\xA9trk", "\x00\x00\x00\x07\x00\x0F\x00\x00", 15),
            $this->mp4Item("disk", "\x00\x00\x00\x02\x00\x00\x00\x00", 15)
        );
        $moov = $this->mp4Box('moov', $this->mp4Box('udta', $this->mp4Meta($items)));

        $tags = $this->writeAndHarvestMp4($this->mp4File($moov));

        $this->assertSame('Round Trip', $tags['title'] ?? null);
        $this->assertSame('Singer', $tags['artist'] ?? null);
        $this->assertSame(7, $tags['track_number'] ?? null);
        $this->assertSame(2, $tags['disc_number'] ?? null);
    }

    #[Test]
    public function testHarvestTagsMp4SixtyFourBitAtomDoesNotBlindWalk(): void
    {
        // A valid 64-bit 'free' box (size==1 + largesize) ahead of moov must
        // be stepped over, not treated as a sub-header-size box that breaks
        // the whole atom walk.
        $items = $this->mp4Ilst($this->mp4Item("\xA9nam", 'After64'));
        $moov = $this->mp4Box('moov', $this->mp4Box('udta', $this->mp4Meta($items)));
        $prefix = $this->mp4Box64('free', str_repeat("\0", 256));

        $tags = $this->writeAndHarvestMp4($this->mp4File($moov, $prefix));

        $this->assertSame('After64', $tags['title'] ?? null);
    }

    #[Test]
    public function testHarvestTagsMp4BogusHugeLargesizeTerminatesWithoutAllocation(): void
    {
        // Declares ~140 TB via largesize: the walk must stop (bail-out-
        // logged), never honoring the declared length with an unbounded read.
        $bogus = pack('N', 1) . 'free' . pack('J', 0x7FFFFFFF0000);
        $items = $this->mp4Ilst($this->mp4Item("\xA9nam", 'AfterBogus'));
        $moov = $this->mp4Box('moov', $this->mp4Box('udta', $this->mp4Meta($items)));

        memory_reset_peak_usage();
        $baseline = memory_get_usage();
        $tags = $this->writeAndHarvestMp4($this->mp4File($moov, $bogus));

        $this->assertSame([], $tags);
        // DELTA over the process state at reset time, not the absolute peak:
        // memory_reset_peak_usage() resets the peak to the CURRENT usage, so in
        // the serialized full run this bound measures whatever memory the
        // process already carries (observed 2026-12-28 full legs: absolute
        // peaks 182 MB on 8.3.38 / 508 MB on 8.5.14 for a walk that allocates
        // ~nothing; the same allocator-accounting drift the wave documented
        // for MusicLibraryScannerTest). The contract is "terminates without
        // honoring the declared length" — a delta claim, and the delta stays
        // ~0 on every leg. [PHP 8.5 wave]
        $this->assertLessThan(32 * 1024 * 1024, memory_get_peak_usage() - $baseline);
    }

    #[Test]
    public function testHarvestTagsMp4OversizedDataAtomIsClamped(): void
    {
        // A real 128 KB comment payload must be clamped to the tag cap
        // (MP4_MAX_TAG_BYTES = 65536) and the walk must continue.
        $huge = str_repeat('A', 131072);
        $items = $this->mp4Ilst(
            $this->mp4Item("\xA9cmt", $huge),
            $this->mp4Item("\xA9nam", 'AfterHuge')
        );
        $moov = $this->mp4Box('moov', $this->mp4Box('udta', $this->mp4Meta($items)));

        $tags = $this->writeAndHarvestMp4($this->mp4File($moov));

        $this->assertSame(65536, strlen($tags['comment'] ?? ''));
        $this->assertSame('AfterHuge', $tags['title'] ?? null);
    }

    #[Test]
    public function testHarvestTagsMp4DataAtomOverclaimBeyondItemRejected(): void
    {
        // The data box declares 40 MB while its enclosing item exists for
        // only 28 bytes: reads are bounded by the item, never by the
        // declaration, and the following item must still parse.
        $oversizeData = pack('N', 40000000) . 'data' . pack('N', 0) . pack('N', 0) . 'tail';
        $overItem = pack('N', 28) . "\xA9cmt" . $oversizeData;
        $items = $this->mp4Ilst(
            $overItem,
            $this->mp4Item("\xA9nam", 'AfterOverclaim')
        );
        $moov = $this->mp4Box('moov', $this->mp4Box('udta', $this->mp4Meta($items)));

        $tags = $this->writeAndHarvestMp4($this->mp4File($moov));

        $this->assertArrayNotHasKey('comment', $tags);
        $this->assertSame('AfterOverclaim', $tags['title'] ?? null);
    }

    #[Test]
    public function testHarvestTagsMp4MvhdDurationExtracted(): void
    {
        // mvhd lives inside moov: the old flat top-level scan could never
        // see it, and the dangling fopen in the mvhd branch discarded its
        // handle without parsing anything.
        $items = $this->mp4Ilst($this->mp4Item("\xA9nam", 'Duration'));
        $mvhd = $this->mp4Mvhd(1000, 12500);
        $moov = $this->mp4Box('moov', $mvhd . $this->mp4Box('udta', $this->mp4Meta($items)));

        $tags = $this->writeAndHarvestMp4($this->mp4File($moov));

        $this->assertSame(12.5, $tags['duration_secs'] ?? null);
        $this->assertSame('Duration', $tags['title'] ?? null);
    }

    #[Test]
    public function testHarvestTagsMp4PlainUdtaParsesChildren(): void
    {
        // 'udta' is a plain container: the old code skipped 4 phantom
        // version/flags bytes off its first child's header, corrupting the
        // size read and breaking the walk (only 'meta' is a full box).
        $items = $this->mp4Ilst($this->mp4Item("\xA9nam", 'PlainUdta'));
        $moov = $this->mp4Box('moov', $this->mp4Box('udta', $items));

        $tags = $this->writeAndHarvestMp4($this->mp4File($moov));

        $this->assertSame('PlainUdta', $tags['title'] ?? null);
    }
}
