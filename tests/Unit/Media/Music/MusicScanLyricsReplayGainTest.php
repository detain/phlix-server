<?php

/**
 * Phlix media server test: Media\Music.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Music;

use Phlix\Common\Logger\StructuredLogger;
use Phlix\Media\Music\MusicLibraryScanner;
use Phlix\Media\Transcoding\FfmpegRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

/**
 * S-once-35 — lyrics extraction + ReplayGain, measured from the vendor.
 *
 * The finding (phlix-server-once-035) said the scanner's tuned getID3 reader
 * keeps `option_tag_lyrics3` and `option_tag_apetag` TRUE but parses the
 * results into nothing, and ReplayGain is never read at all. Every shape
 * asserted below was MEASURED against the vendored parser on this host before
 * the extraction code was written — no documentation-guessing:
 *
 *  - USLT  -> $info['comments']['unsynchronised_lyric'] (plain text);
 *  - SYLT  -> NOT comment-mapped by this vendor version; the parsed frame
 *             lives raw at $info['id3v2']['SYLT'][0]['lyrics'] as
 *             [{data, timestamp}] entries (flattened here);
 *  - Lyrics3v2 -> $info['comments']['unsynchedlyrics'] with '[mm:ss]'
 *             prefixes already stripped by the vendor, lines joined \r\n;
 *  - APEv2 items -> $info['ape']['items'] keyed lowercase, each
 *             ['data' => string | list] (UTF-8-flagged items arrive exploded
 *             on their NUL); the vendor's own $info['replay_gain'] parse is
 *             rigid-MP3Gain-only and measured NULL for '−7.05 dB'-style
 *             values — the scanner reads the items itself;
 *  - TXXX  -> $info['comments']['text'] as an ASSOCIATIVE
 *             description => value map (tolerating list-shaped legacy
 *             'DESC\0value' entries too);
 *  - VorbisComment ReplayGain fields are DROPPED by getID3's flac module
 *             (measured) — ffprobe sees them, so the probeViaFfprobe path
 *             covers FLAC/OGG gains; no second read is added to the
 *             getID3-success path (S122c tag-read-cost law).
 *
 * Storage half: end-to-end scan persistence through SkipSchemaConnection —
 * the 10-column INSERT, the NULL-safe 9-field unchanged predicate (a re-stamp
 * with identical tags must NOT UPDATE), and the gain-change UPDATE whose id
 * lands in position 9 (the S145 positional landmine, rotated in the same
 * commit as its docblock says).
 */
final class MusicScanLyricsReplayGainTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    /** @var list<string> */
    private array $dirs = [];

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        foreach ($this->dirs as $dir) {
            self::removeTree($dir);
        }
        $this->files = [];
        $this->dirs = [];
    }

    // ------------------------------------------------------------------
    //  Synthetic-file builders (framing verified against the vendored
    //  module.tag.id3v2 / tag.apetag / tag.lyrics3 parsers, not the specs).
    // ------------------------------------------------------------------

    private function writeTemp(string $name, string $bytes): string
    {
        $path = sys_get_temp_dir() . '/' . $name;
        file_put_contents($path, $bytes);
        $this->files[] = $path;

        return $path;
    }

    private function mp3Audio(int $frames = 24): string
    {
        return str_repeat("\xFF\xFB\x90\x00" . str_repeat("\x00", 413), $frames);
    }

    /** @param list<string> $frames */
    private function id3v2(array $frames): string
    {
        $body = implode('', $frames);
        $size = strlen($body);

        return 'ID3' . "\x03\x00\x00"
            . chr(($size >> 21) & 0x7F) . chr(($size >> 14) & 0x7F)
            . chr(($size >> 7) & 0x7F) . chr($size & 0x7F)
            . $body;
    }

    private function textFrame(string $id, string $text): string
    {
        $body = "\x00" . $text;

        return $id . pack('N', strlen($body)) . "\x00\x00" . $body;
    }

    private function txxxFrame(string $description, string $value): string
    {
        $body = "\x00" . $description . "\x00" . $value;

        return 'TXXX' . pack('N', strlen($body)) . "\x00\x00" . $body;
    }

    private function usltFrame(string $text, string $description = ''): string
    {
        $body = "\x00" . 'eng' . $description . "\x00" . $text;

        return 'USLT' . pack('N', strlen($body)) . "\x00\x00" . $body;
    }

    /**
     * Canonical v2.3 SYLT: <enc><lang><tsfmt><ctype><desc \x00>, then each
     * datum + "\x00" + (4-byte BE timestamp) — except the FIRST datum, whose
     * timestamp the spec lets a tag omit and the vendor heuristic (issue
     * #444) detects by peeking the next byte. Timestamp payloads deliberately
     * carry NO zero bytes: the vendor's "fooled by Unicode" guard consumes the
     * byte after a terminator when it is NUL, which would swallow a leading
     * zero of a small millisecond value.
     *
     * @param list<string> $syllables
     */
    private function syltFrame(array $syllables, int $timestampFormat = 2, int $contentType = 1): string
    {
        $body = "\x00" . 'eng' . chr($timestampFormat) . chr($contentType) . "\x00";
        foreach ($syllables as $index => $syllable) {
            $body .= $syllable . "\x00";
            if ($index > 0) {
                $body .= pack('N', 0x0A0B0C0D + $index * 0x01010101);
            }
        }

        return 'SYLT' . pack('N', strlen($body)) . "\x00\x00" . $body;
    }

    /**
     * Lyrics3v2 with the vendor's NON-standard framing (field = name +
     * 5-digit ASCII size + data; trailer = 6-digit ASCII strlen of the tag
     * start + 'LYRICS200' at EOF) — proven to parse on this host.
     */
    private function lyrics3v2(string $text): string
    {
        // The vendor field walk reads a THREE-character name + 5-digit size
        // (official Lyrics3v2 framing): the text field is 'LYR', and a lying
        // size aborts the walk before it is read. 'IND' carries the flag
        // bytes under its declared 6.
        $fields = 'IND' . '00006' . str_repeat("\x00", 6)
            . 'LYR' . sprintf('%05d', strlen($text)) . $text;
        $begin = 'LYRICSBEGIN' . $fields;

        return $begin . sprintf('%06d', strlen($begin)) . 'LYRICS200';
    }

    /**
     * APEv2 footer-only tag at EOF. Item = value_size(4 LE) + flags(4 LE) +
     * key + "\x00" + value (measured framing — no key-size field).
     *
     * Flag 2 is BINARY per the vendor: CopyTagsToComments refuses to merge
     * binary items into `comments` (measured) while the raw value — including
     * its \x00 delimiters — survives in `ape.items`. `$binaryKeys` flags only
     * the listed items so identity tags stay mergeable.
     *
     * @param array<string, string> $items
     * @param list<string>          $binaryKeys
     */
    private function apev2(array $items, array $binaryKeys = []): string
    {
        $body = '';
        foreach ($items as $key => $value) {
            $flags = in_array($key, $binaryKeys, true) ? 2 : 0;
            $body .= pack('V', strlen($value)) . pack('V', $flags) . $key . "\x00" . $value;
        }
        $footer = 'APETAGEX' . pack('V', 2000) . pack('V', 32 + strlen($body))
            . pack('V', count($items)) . pack('V', 0) . str_repeat("\x00", 8);

        return $body . $footer;
    }

    private function scanner(): TagReadingScanner
    {
        return new TagReadingScanner(
            $this->createMock(Connection::class),
            $this->createMock(FfmpegRunner::class),
            $this->createMock(StructuredLogger::class),
        );
    }

    // ------------------------------------------------------------------
    //  Extraction through the REAL vendored reader.
    // ------------------------------------------------------------------

    public function testUsltLyricsAndTxxxReplayGainAreExtracted(): void
    {
        $path = $this->writeTemp('p35-uslt.mp3', $this->id3v2([
            $this->textFrame('TIT2', 'Track One'),
            $this->textFrame('TPE1', 'Artist One'),
            $this->usltFrame("line one\nline two"),
            $this->txxxFrame('REPLAYGAIN_TRACK_GAIN', '-8.42 dB'),
            $this->txxxFrame('REPLAYGAIN_ALBUM_GAIN', '+1.50 dB'),
        ]) . $this->mp3Audio());

        $tags = $this->scanner()->readTags($path);

        self::assertIsArray($tags);
        self::assertSame("line one\nline two", $tags['lyrics']);
        self::assertSame(-8.42, $tags['replay_gain_track']);
        self::assertSame(1.5, $tags['replay_gain_album']);
    }

    public function testSyltFrameIsFlattenedWhenNoUnsynchronisedLyricExists(): void
    {
        $path = $this->writeTemp('p35-sylt.mp3', $this->id3v2([
            $this->textFrame('TIT2', 'Track One'),
            $this->textFrame('TPE1', 'Artist One'),
            $this->syltFrame(['never', 'gonna', 'give', 'you', 'up']),
        ]) . $this->mp3Audio());

        $tags = $this->scanner()->readTags($path);

        self::assertIsArray($tags);
        self::assertIsString($tags['lyrics']);
        self::assertStringContainsString('never', $tags['lyrics']);
        self::assertStringContainsString('up', $tags['lyrics']);
    }

    public function testUnsynchronisedLyricWinsOverSylt(): void
    {
        $path = $this->writeTemp('p35-both.mp3', $this->id3v2([
            $this->textFrame('TIT2', 'Track One'),
            $this->textFrame('TPE1', 'Artist One'),
            $this->usltFrame('the plain one'),
            $this->syltFrame(['the', 'synced', 'one']),
        ]) . $this->mp3Audio());

        $tags = $this->scanner()->readTags($path);

        self::assertIsArray($tags);
        self::assertSame('the plain one', $tags['lyrics']);
    }

    public function testLyrics3v2TrailerIsExtracted(): void
    {
        // The lyrics ride the Lyrics3v2 trailer; a small ID3v2 header carries
        // the identifying tags the probe's null-guard requires (an
        // identity-free file legitimately falls through to the ffprobe path
        // in production — this test isolates the Lyrics3 extraction itself).
        $path = $this->writeTemp('p35-ly3.mp3', $this->id3v2([
            $this->textFrame('TIT2', 'Bopper'),
            $this->textFrame('TPE1', 'Inside You'),
        ]) . $this->mp3Audio() . $this->lyrics3v2(
            "never gonna give you up\r\nnever gonna let you down"
        ));

        $tags = $this->scanner()->readTags($path);

        self::assertIsArray($tags);
        self::assertSame("never gonna give you up\nnever gonna let you down", $tags['lyrics']);
    }

    public function testApev2ItemsCarryReplayGainAndLyrics(): void
    {
        $path = $this->writeTemp('p35-ape.mp3', $this->mp3Audio() . $this->apev2([
            'Title' => 'Ape Track',
            'Artist' => 'Ape Artist',
            'Album' => 'Ape Album',
            'Lyrics' => "ape line one\nape line two",
            'Replaygain_Track_Gain' => '-7.05 dB',
            'Replaygain_Album_Gain' => '2.10 dB',
        ]));

        $tags = $this->scanner()->readTags($path);

        self::assertIsArray($tags);
        self::assertSame("ape line one\nape line two", $tags['lyrics']);
        self::assertSame(-7.05, $tags['replay_gain_track']);
        self::assertSame(2.1, $tags['replay_gain_album']);
    }

    public function testApev2BinaryItemsSurviveViaFirstSegment(): void
    {
        $path = $this->writeTemp('p35-ape8.mp3', $this->mp3Audio() . $this->apev2([
            'Title' => 'Ape Track',
            'Artist' => 'Ape Artist',
            'Album' => 'Ape Album',
            'Lyrics' => "first line\nsecond line",
            'Replaygain_Track_Gain' => "-3.50 dB\x00second-noise",
        ], binaryKeys: ['Replaygain_Track_Gain']));

        $tags = $this->scanner()->readTags($path);

        // The binary-flagged gain item never merges into `comments` (vendor
        // behavior, measured) — it arrives raw through `ape.items` with its
        // NUL delimiter intact; the first segment is the effective value.
        self::assertIsArray($tags);
        self::assertSame(-3.5, $tags['replay_gain_track']);
        self::assertSame("first line\nsecond line", $tags['lyrics']);
    }

    public function testFilesWithoutLyricsOrGainCarryNullKeys(): void
    {
        $path = $this->writeTemp('p35-plain.mp3', $this->id3v2([
            $this->textFrame('TIT2', 'Bare'),
            $this->textFrame('TPE1', 'Artist'),
        ]) . $this->mp3Audio());

        $tags = $this->scanner()->readTags($path);

        self::assertIsArray($tags);
        self::assertArrayHasKey('lyrics', $tags);
        self::assertNull($tags['lyrics']);
        self::assertNull($tags['replay_gain_track']);
        self::assertNull($tags['replay_gain_album']);
    }

    // ------------------------------------------------------------------
    //  Gain-string parsing edges (private static seam).
    // ------------------------------------------------------------------

    /** @return array<string, array{0:string,1:?float}> */
    public static function gainStringProvider(): array
    {
        return [
            'negative dB' => ['-8.42 dB', -8.42],
            'positive with sign' => ['+1.50 dB', 1.5],
            'bare number' => ['8.42', 8.42],
            'no space' => ['-9.01dB', -9.01],
            'unicode minus' => ["\u{2212}7.05 dB", -7.05],
            'decimal comma' => ['6,85 dB', 6.85],
            'zero' => ['0.00 dB', 0.0],
            'NA' => ['N/A', null],
            'infinite' => ['infinite', null],
            'garbage' => ['loudness war', null],
            'empty' => ['', null],
            'double unit junk' => ['-8.42 dB dB', null],
        ];
    }

    #[DataProvider('gainStringProvider')]
    public function testGainStringParsing(string $raw, ?float $expected): void
    {
        $method = new \ReflectionMethod(MusicLibraryScanner::class, 'parseGainDbString');

        self::assertSame($expected, $method->invoke(null, $raw));
    }

    public function testTxxxBagToleratesLegacyListShape(): void
    {
        $track = null;
        $album = null;
        $bag = [
            'REPLAYGAIN_TRACK_GAIN' . "\x00" . '-4.00 dB',
            'PLAIN_COMMENT',
        ];
        $method = new \ReflectionMethod(MusicLibraryScanner::class, 'scanReplayGainBag');
        $method->invokeArgs($this->scanner(), [&$bag, &$track, &$album]);

        self::assertSame(-4.0, $track);
        // assertSame rather than assertNull: the analyzer cannot see by-ref
        // out-parameters and reads $album as literal null — the runtime
        // assertion still has teeth (a leaked PLAIN_COMMENT would flip it).
        self::assertSame(null, $album);
    }

    // ------------------------------------------------------------------
    //  ffprobe path: the VorbisComment gains getID3's flac module drops.
    // ------------------------------------------------------------------

    public function testFfprobePathMapsVorbisReplayGainAndLyrics(): void
    {
        $ffmpeg = $this->createMock(FfmpegRunner::class);
        $ffmpeg->method('probe')->willReturn([
            'format' => [
                'duration' => '123.4',
                'tags' => [
                    'title' => 'Flac Track',
                    'artist' => 'Flac Artist',
                    'album' => 'Flac Album',
                    'track' => '2',
                    'disc' => '1',
                    'date' => '2001',
                    'genre' => 'Rock',
                    'replaygain_track_gain' => '-9.01 dB',
                    'lyrics' => 'flac lyric line',
                ],
            ],
        ]);
        $scanner = new class (
            $this->createMock(Connection::class),
            $ffmpeg,
            $this->createMock(StructuredLogger::class),
        ) extends MusicLibraryScanner {
            /** @return array<string, mixed>|null */
            public function ffprobeTags(string $path): ?array
            {
                return $this->probeViaFfprobe($path);
            }
        };

        $tags = $scanner->ffprobeTags('/dev/null');

        self::assertIsArray($tags);
        self::assertSame('flac lyric line', $tags['lyrics']);
        self::assertSame(-9.01, $tags['replay_gain_track']);
        self::assertNull($tags['replay_gain_album']);
    }

    // ------------------------------------------------------------------
    //  Persistence: INSERT shape, NULL-safe predicate, gain-change UPDATE.
    // ------------------------------------------------------------------

    /**
     * @return array{0: string, 1: SkipSchemaConnection}
     */
    private function persistFixture(): array
    {
        $dir = sys_get_temp_dir() . '/p35-scan-' . bin2hex(random_bytes(6));
        mkdir($dir);
        mkdir($dir . '/Album');
        $this->dirs[] = $dir;
        file_put_contents($dir . '/Album/one.mp3', str_repeat('a', 100));

        return [$dir, new SkipSchemaConnection()];
    }

    public function testScanPersistsLyricsAndReplayGainOnInsert(): void
    {
        [$dir, $db] = $this->persistFixture();
        $scanner = new LyricTagScanner(
            $db,
            $this->createMock(FfmpegRunner::class),
            $this->createMock(StructuredLogger::class),
        );
        $scanner->lyrics = "first line\nsecond line";
        $scanner->replayGainTrack = -6.25;
        $scanner->replayGainAlbum = 1.75;

        $scanner->scanDirectory($dir, null, 'lib-1');

        $inserts = array_values(array_filter(
            $db->statements,
            static fn (string $s): bool => str_starts_with($s, 'INSERT INTO music_tracks')
        ));
        self::assertCount(1, $inserts);
        self::assertStringContainsString('lyrics, replay_gain_track, replay_gain_album', $inserts[0]);

        self::assertCount(1, $db->tracks);
        $row = reset($db->tracks);
        self::assertSame("first line\nsecond line", $row['lyrics']);
        self::assertSame(-6.25, $row['replay_gain_track']);
        self::assertSame(1.75, $row['replay_gain_album']);
    }

    public function testIdenticalReLyricsAfterRescanSkipTheTrackWithoutUpdate(): void
    {
        [$dir, $db] = $this->persistFixture();
        $scanner = new LyricTagScanner(
            $db,
            $this->createMock(FfmpegRunner::class),
            $this->createMock(StructuredLogger::class),
        );
        $scanner->lyrics = "first line\nsecond line";
        $scanner->replayGainTrack = -6.25;
        $scanner->replayGainAlbum = 1.75;

        $scanner->scanDirectory($dir, null, 'lib-1');
        self::assertSame(0, $this->countStatements($db, 'UPDATE music_tracks SET title'));

        // Force the walk past the identity skip: bump mtime so the file is
        // re-probed, tags stay identical -> the 9-field predicate must hold.
        touch($dir . '/Album/one.mp3', time() + 300);
        $scanner->resetProbes();
        $scanner->scanDirectory($dir, null, 'lib-1');

        self::assertSame(1, $scanner->probeCount, 're-stamp must re-probe');
        self::assertSame(
            0,
            $this->countStatements($db, 'UPDATE music_tracks SET title'),
            'identical lyrics/gain must not UPDATE'
        );
        $row = reset($db->tracks);
        self::assertSame(-6.25, $row['replay_gain_track']);
    }

    public function testGainChangeTriggersUpdateWithIdInPositionNine(): void
    {
        [$dir, $db] = $this->persistFixture();
        $scanner = new LyricTagScanner(
            $db,
            $this->createMock(FfmpegRunner::class),
            $this->createMock(StructuredLogger::class),
        );
        $scanner->lyrics = 'steady lyric';
        $scanner->replayGainTrack = -6.25;

        $scanner->scanDirectory($dir, null, 'lib-1');

        touch($dir . '/Album/one.mp3', time() + 300);
        $scanner->resetProbes();
        $scanner->replayGainTrack = -5.0;
        $scanner->scanDirectory($dir, null, 'lib-1');

        $updates = array_values(array_filter(
            $db->statements,
            static fn (string $s): bool => str_contains($s, 'UPDATE music_tracks SET title')
        ));
        self::assertCount(1, $updates);
        self::assertStringContainsString('lyrics = ?, replay_gain_track = ?, replay_gain_album = ?', $updates[0]);

        $row = reset($db->tracks);
        self::assertSame(-5.0, $row['replay_gain_track']);
        self::assertSame('steady lyric', $row['lyrics']);

        // Third scan, same state: the new equality must hold.
        touch($dir . '/Album/one.mp3', time() + 600);
        $scanner->resetProbes();
        $scanner->scanDirectory($dir, null, 'lib-1');
        $updatesAfter = array_values(array_filter(
            $db->statements,
            static fn (string $s): bool => str_contains($s, 'UPDATE music_tracks SET title')
        ));
        self::assertCount(1, $updatesAfter);
    }

    public function testNullLyricsRowStaysStableAcrossRescans(): void
    {
        [$dir, $db] = $this->persistFixture();
        $scanner = new LyricTagScanner(
            $db,
            $this->createMock(FfmpegRunner::class),
            $this->createMock(StructuredLogger::class),
        );

        $scanner->scanDirectory($dir, null, 'lib-1');

        touch($dir . '/Album/one.mp3', time() + 300);
        $scanner->resetProbes();
        $scanner->scanDirectory($dir, null, 'lib-1');

        self::assertSame(0, $this->countStatements($db, 'UPDATE music_tracks SET title'), 'NULL vs NULL must be equal');
        $row = reset($db->tracks);
        self::assertNull($row['lyrics']);
        self::assertNull($row['replay_gain_track']);
    }

    private function countStatements(SkipSchemaConnection $db, string $needle): int
    {
        $n = 0;
        foreach ($db->statements as $sql) {
            if (str_contains($sql, $needle)) {
                $n++;
            }
        }

        return $n;
    }

    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path)) {
                self::removeTree($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
