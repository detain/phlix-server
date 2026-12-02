<?php

/**
 * Phlix media server component: Library.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Media\Library;

use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Common\Logger\StructuredLogger;

/**
 * AudioScanner discovers and indexes audio files and harvests ID3/MP4 tags.
 *
 * This class extends MediaScanner to handle audio files specifically, parsing
 * metadata from FLAC (Vorbis comments), MP3 (ID3v2.3/2.4), M4A/AAC (MP4 atoms),
 * and OGG (Vorbis comments) formats. It uses pure-PHP parsing for maximum
 * portability - no external dependencies like getID3 required.
 *
 * @author Phlix Development Team
 * @version 1.0.0
 * @description Audio file scanner with ID3v2/MP4 tag harvesting
 * @see MediaScanner For base scanner functionality
 * @see MusicLibraryManager For library-level orchestration
 */
class AudioScanner extends MediaScanner
{
    /** @var array<string, array<string>> File extensions by audio format */
    private const AUDIO_EXTENSIONS = [
        'flac' => ['flac'],
        'mp3' => ['mp3'],
        'm4a' => ['m4a', 'aac', 'alac'],
        'ogg' => ['ogg', 'oga'],
        'opus' => ['opus'],
        'wav' => ['wav'],
        'wma' => ['wma'],
    ];

    /**
     * Ceiling for a single MP4 tag payload in bytes.
     *
     * A 'data' atom's declared length is attacker-influenced; every payload
     * read is clamped to this bound (the same 64 KiB clamp idiom as
     * AudiobookScanner::CHUNK_SIZE) so an oversized declaration can never
     * drive an unbounded allocation.
     */
    private const MP4_MAX_TAG_BYTES = 65536;

    /** @var list<string> Atom types the bounded descent records offsets for */
    private const MP4_MAP_TYPES = ['moov', 'udta', 'meta', 'ilst', 'mvhd', 'trak'];

    /**
     * @var list<string> iTunes-style metadata item types: every MP4 atom type
     *                   is exactly 4 bytes — the copyright-prefixed codes
     *                   carry the real 0xA9 byte (nam/ART/alb/day/gen/trk/
     *                   wrt/cmt) and aART/disk are plain. The old list used
     *                   single-quoted '\xA9' four-char literals plus bogus
     *                   5-byte '\xA9trkn'/'\xA9disk'/'\xA9aART' names, so no
     *                   item ever matched and the harvest was blind.
     */
    private const MP4_TAG_TYPES = [
        "\xA9nam", "\xA9ART", "\xA9alb", "aART", "\xA9day",
        "\xA9gen", "\xA9trk", "disk", "\xA9wrt", "\xA9cmt",
    ];

    /**
     * Harvests ID3/MP4/Ogg tags from an audio file.
     *
     * Returns a structured array with all available tag fields.
     * Never throws - returns partial results on best-effort basis.
     *
     * @param string $path Absolute filesystem path to the audio file
     * @return array<string, mixed> Tag metadata including:
     *   - title: Track title
     *   - artist: Primary artist name
     *   - album: Album name
     *   - album_artist: Album artist name
     *   - year: Release year
     *   - genre: Genre name(s)
     *   - track_number: Track number within album
     *   - disc_number: Disc number within set
     *   - duration_secs: Duration in seconds
     *   - bitrate: Bitrate in kbps
     *   - sample_rate: Sample rate in Hz
     *   - channels: Number of audio channels
     *   - composer: Composer name
     *   - comment: File comment
     *
     * @example
     * ```php
     * $tags = $scanner->harvestTags('/music/artist/album/01-track.mp3');
     * // ['title' => 'Track Name', 'artist' => 'Artist', 'album' => 'Album', ...]
     * ```
     */
    public function harvestTags(string $path): array
    {
        if (!file_exists($path) || !is_readable($path)) {
            return [];
        }

        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return match ($extension) {
            'mp3' => $this->harvestId3v2Tags($path),
            'flac' => $this->harvestFlacTags($path),
            'm4a', 'aac', 'alac' => $this->harvestMp4Tags($path),
            'ogg', 'oga', 'opus' => $this->harvestVorbisTags($path),
            'wav' => $this->harvestRiffTags($path),
            'wma' => $this->harvestAsfTags($path),
            default => [],
        };
    }

    /**
     * Scans a music library folder and yields media item rows.
     *
     * This is a Generator to avoid loading 10,000 tracks into memory at once.
     * Each yield produces an array suitable for ItemRepository::create().
     *
     * @param string $libraryId The library's unique identifier
     * @param string $libraryPath Root path of the music library
     * @param string $folderPath Specific folder path to scan
     * @return \Generator<int, array<string, mixed>> Yields media item data arrays
     *
     * @example
     * ```php
     * foreach ($scanner->scanMusicLibrary('lib-1', '/music', '/music/Artist/Album') as $item) {
     *     // Process each item
     * }
     * ```
     */
    public function scanMusicLibrary(string $libraryId, string $libraryPath, string $folderPath): \Generator
    {
        if (!is_dir($folderPath) || !is_readable($folderPath)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($folderPath, \RecursiveDirectoryIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if (!($file instanceof \SplFileInfo)) {
                continue;
            }
            if ($file->isDir()) {
                continue;
            }
            // S-library-03 (-004 shape, audio family): getID3/ffprobe must
            // never touch a link target outside the library; linked entries are
            // skipped at the yield, same policy as the video scanners.
            if (is_link($file->getPathname())) {
                continue;
            }

            $extension = strtolower($file->getExtension());
            if (!$this->isSupportedAudioExtension($extension)) {
                continue;
            }

            if ($this->shouldSkipFile($file->getFilename())) {
                continue;
            }

            $tags = $this->harvestTags($file->getPathname());
            $metadata = $this->buildMetadataFromTags($tags, $file);

            yield [
                'library_id' => $libraryId,
                'name' => $tags['title'] ?? $file->getBasename('.' . $extension),
                'type' => 'track',
                'path' => $file->getPathname(),
                'metadata_json' => $metadata,
            ];
        }
    }

    /**
     * Determines if an extension is a supported audio format.
     *
     * @param string $extension File extension (without dot)
     * @return bool True if the extension is a supported audio format
     */
    private function isSupportedAudioExtension(string $extension): bool
    {
        foreach (self::AUDIO_EXTENSIONS as $format => $extensions) {
            if (in_array($extension, $extensions, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Builds metadata array from harvested tags.
     *
     * @param array<string, mixed> $tags Raw tag data
     * @param \SplFileInfo $file File info object
     * @return array<string, mixed> Formatted metadata for storage
     */
    private function buildMetadataFromTags(array $tags, \SplFileInfo $file): array
    {
        $metadata = [];

        if (isset($tags['title'])) {
            $metadata['title'] = $tags['title'];
        }
        if (isset($tags['artist'])) {
            $metadata['artist'] = $tags['artist'];
        }
        if (isset($tags['album'])) {
            $metadata['album'] = $tags['album'];
        }
        if (isset($tags['album_artist'])) {
            $metadata['album_artist'] = $tags['album_artist'];
        }
        if (isset($tags['year'])) {
            $metadata['year'] = $this->toInt($tags['year']);
        }
        if (isset($tags['genre'])) {
            $metadata['genre'] = is_array($tags['genre']) ? $tags['genre'] : [$tags['genre']];
        }
        if (isset($tags['track_number'])) {
            $metadata['track_number'] = $this->toInt($tags['track_number']);
        }
        if (isset($tags['disc_number'])) {
            $metadata['disc_number'] = $this->toInt($tags['disc_number']);
        }
        if (isset($tags['duration_secs'])) {
            $metadata['duration_secs'] = $this->toFloat($tags['duration_secs']);
        }
        if (isset($tags['bitrate'])) {
            $metadata['bitrate'] = $this->toInt($tags['bitrate']);
        }
        if (isset($tags['sample_rate'])) {
            $metadata['sample_rate'] = $this->toInt($tags['sample_rate']);
        }
        if (isset($tags['channels'])) {
            $metadata['channels'] = $this->toInt($tags['channels']);
        }
        if (isset($tags['composer'])) {
            $metadata['composer'] = $tags['composer'];
        }
        if (isset($tags['comment'])) {
            $metadata['comment'] = $tags['comment'];
        }

        // Add file-based metadata
        $metadata['file_size'] = $file->getSize();
        $metadata['file_mtime'] = $file->getMTime();

        // Look for cover art files in the same directory as the audio file
        $coverArt = $this->findCoverArtFile($file);
        if ($coverArt !== null) {
            $metadata['cover_art'] = $coverArt;
        }

        return $metadata;
    }

    /**
     * Narrows a mixed tag value to int, returning 0 if the value cannot be
     * meaningfully coerced. Numeric strings (including ID3 year tags such as
     * "2020") are accepted.
     *
     * @param mixed $value Raw tag value.
     */
    private function toInt(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_float($value)) {
            return (int) $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }
        return 0;
    }

    /**
     * Narrows a mixed tag value to float.
     *
     * @param mixed $value Raw tag value.
     */
    private function toFloat(mixed $value): float
    {
        if (is_float($value)) {
            return $value;
        }
        if (is_int($value)) {
            return (float) $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (float) $value;
        }
        return 0.0;
    }

    /**
     * Finds a cover art file in the same directory as the audio file.
     *
     * Checks for common cover art filenames in order of preference.
     *
     * @param \SplFileInfo $file Audio file info
     * @return string|null Path to cover art file, or null if not found
     */
    private function findCoverArtFile(\SplFileInfo $file): ?string
    {
        $directory = $file->getPath();
        if ($directory === '') {
            return null;
        }

        $coverFiles = [
            'cover.jpg',
            'cover.png',
            'folder.jpg',
            'folder.png',
            'album.jpg',
            'album.png',
            'front.jpg',
            'front.png',
        ];

        foreach ($coverFiles as $filename) {
            $path = $directory . DIRECTORY_SEPARATOR . $filename;
            if (file_exists($path) && is_readable($path)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * Reads a 32-bit big-endian unsigned integer from a binary string.
     *
     * Returns 0 if the substring is shorter than 4 bytes or unpack fails.
     *
     * @param string $data Binary buffer.
     * @param int $offset Byte offset within $data.
     */
    private function unpackUint32(string $data, int $offset): int
    {
        $slice = substr($data, $offset, 4);
        if (strlen($slice) < 4) {
            return 0;
        }
        $unpacked = unpack('N', $slice);
        if ($unpacked === false) {
            return 0;
        }
        $value = $unpacked[1] ?? 0;
        return is_int($value) ? $value : 0;
    }

    /**
     * Harvests ID3v2 tags from an MP3 file.
     *
     * Supports ID3v2.3 and ID3v2.4. Reads only the tag block at the
     * beginning of the file without loading the entire file into memory.
     *
     * @param string $path Path to the MP3 file
     * @return array<string, mixed> Parsed tag data
     */
    private function harvestId3v2Tags(string $path): array
    {
        $tags = [];
        $handle = fopen($path, 'rb');

        if ($handle === false) {
            return [];
        }

        try {
            // Read first 10 bytes to check for ID3v2 header
            $header = fread($handle, 10);

            if ($header === false || strlen($header) < 10) {
                return [];
            }

            // Check for ID3v2 magic bytes
            if (substr($header, 0, 3) !== 'ID3') {
                return [];
            }

            // Parse ID3v2 header
            $version = ord($header[3]);
            $revision = ord($header[4]);
            $flags = ord($header[5]);
            $size = $this->synchsafe28(substr($header, 6, 4));

            // Read tag frames (only if size is valid)
            $tags = [];
            if ($size > 0) {
                $tagData = fread($handle, $size);
                if ($tagData !== false) {
                    $tags = $this->parseId3v2Frames($tagData, $version);
                }
            }

            // Get duration from MP3 frame header
            $duration = $this->getMp3Duration($path);
            if ($duration !== null) {
                $tags['duration_secs'] = $duration;
            }
        } finally {
            fclose($handle);
        }

        return $tags;
    }

    /**
     * Parses ID3v2 frames from tag data.
     *
     * @param string $data Raw frame data
     * @param int $version ID3v2 version (3 or 4)
     * @return array<string, mixed> Parsed frame data
     */
    private function parseId3v2Frames(string $data, int $version): array
    {
        $tags = [];
        $offset = 0;
        $frameSize = $version === 4 ? 4 : 4;

        while ($offset < strlen($data) - 10) {
            // Check for frame sync (0x80 or higher in version 4, 0x00 in older)
            if ($version === 4 && ord($data[$offset]) < 0x80) {
                break;
            }

            $frameId = substr($data, $offset, 4);

            // Frame ID must be alphanumeric
            if (!ctype_alnum($frameId)) {
                break;
            }

            $offset += 4;

            if ($version === 4) {
                $frameSizeBytes = substr($data, $offset, 4);
                $frameSize = $this->synchsafe28($frameSizeBytes);
            } else {
                $frameSizeBytes = substr($data, $offset, 4);
                $frameSize = (
                    (ord($frameSizeBytes[0]) << 24) |
                    (ord($frameSizeBytes[1]) << 16) |
                    (ord($frameSizeBytes[2]) << 8) |
                    ord($frameSizeBytes[3])
                );
            }

            $offset += 4;
            $offset += 2; // Skip flags

            if ($frameSize <= 0 || $offset + $frameSize > strlen($data)) {
                break;
            }

            $frameData = substr($data, $offset, $frameSize);
            $offset += $frameSize;

            // Parse common frames
            $tags = $this->mapId3v2Frame($frameId, $frameData, $tags);
        }

        return $tags;
    }

    /**
     * Maps an ID3v2 frame to our tag format.
     *
     * @param string $frameId Frame identifier (e.g., 'TIT2', 'TYER')
     * @param string $frameData Raw frame data
     * @param array<string, mixed> $tags Current tags array
     * @return array<string, mixed> Updated tags
     */
    private function mapId3v2Frame(string $frameId, string $frameData, array $tags): array
    {
        // Text information frames ( начинаются с T)
        if (str_starts_with($frameId, 'T') && $frameId !== 'TXX') {
            if ($frameData === '') {
                return $tags;
            }
            $encoding = ord($frameData[0]);
            $text = $this->decodeId3String(substr($frameData, 1), $encoding);

            switch ($frameId) {
                case 'TIT2':
                    $tags['title'] = $text;
                    break;
                case 'TPE1':
                    $tags['artist'] = $text;
                    break;
                case 'TALB':
                    $tags['album'] = $text;
                    break;
                case 'TPE2':
                    $tags['album_artist'] = $text;
                    break;
                case 'TYER':
                case 'TDRC':
                    $tags['year'] = $text;
                    break;
                case 'TCON':
                    $tags['genre'] = $this->parseGenre($text);
                    break;
                case 'TRCK':
                    $parts = explode('/', $text);
                    $tags['track_number'] = (int)($parts[0] ?? 0);
                    break;
                case 'TPOS':
                    $parts = explode('/', $text);
                    $tags['disc_number'] = (int)($parts[0] ?? 0);
                    break;
                case 'TCOM':
                    $tags['composer'] = $text;
                    break;
            }
        }

        // Comment frame
        if ($frameId === 'COMM') {
            $tags['comment'] = $this->parseCommentFrame($frameData);
        }

        return $tags;
    }

    /**
     * Decodes an ID3v2 encoded string.
     *
     * @param string $data String data (after encoding byte)
     * @param int $encoding Encoding byte (0=ISO-8859-1, 1=UTF-16, 2=UTF-16BE, 3=UTF-8)
     * @return string Decoded string
     */
    private function decodeId3String(string $data, int $encoding): string
    {
        if (empty($data)) {
            return '';
        }

        return match ($encoding) {
            0 => $data, // ISO-8859-1
            1 => $this->convertToUtf8($data, 'UTF-16'), // UTF-16
            2 => $this->convertToUtf8($data, 'UTF-16BE'), // UTF-16BE
            3 => $data, // UTF-8
            default => $data,
        };
    }

    /**
     * Converts $data to UTF-8, falling back to the input when conversion fails.
     *
     * mb_convert_encoding() is typed `string|false`, and decodeId3String() is
     * declared `: string`, so the false branch has to be handled here rather
     * than returned to the caller.
     *
     * @param string $data         Raw tag bytes
     * @param string $fromEncoding Source encoding name
     * @return string UTF-8 text, or $data unchanged when conversion failed
     */
    private function convertToUtf8(string $data, string $fromEncoding): string
    {
        $converted = mb_convert_encoding($data, 'UTF-8', $fromEncoding);

        return is_string($converted) ? $converted : $data;
    }

    /**
     * Parses a genre string that may contain numeric genre references.
     *
     * @param string $genre Raw genre string
     * @return list<string> Parsed genre tokens (empty when no genre detected)
     */
    private function parseGenre(string $genre): array
    {
        // Remove parentheses and brackets (e.g., "(17)" or "((comment))")
        $cleaned = preg_replace('/[\(\[\(].*?[\)\]\)]/', '', $genre);
        if (!is_string($cleaned)) {
            return [];
        }
        $cleaned = trim($cleaned);

        if ($cleaned === '') {
            return [];
        }

        return [$cleaned];
    }

    /**
     * Parses an ID3v2 comment frame.
     *
     * @param string $data Frame data
     * @return string Comment text
     */
    private function parseCommentFrame(string $data): string
    {
        if (strlen($data) < 4) {
            return '';
        }

        $encoding = ord($data[0]);
        $language = substr($data, 1, 3);
        $rest = substr($data, 4);

        // Find null terminator (end of description)
        $nullPos = strpos($rest, "\x00");
        if ($nullPos === false) {
            return '';
        }

        $text = substr($rest, $nullPos + 1);
        return $this->decodeId3String($text, $encoding);
    }

    /**
     * Converts a synchsafe integer to a regular integer.
     *
     * Synchsafe integers are used in ID3v2 for sizes that must not
     * exceed 28 bits (seven usable bytes).
     *
     * @param string $bytes 4 bytes representing synchsafe integer
     * @return int Regular integer value
     */
    private function synchsafe28(string $bytes): int
    {
        return (
            ((ord($bytes[0]) & 0x7F) << 21) |
            ((ord($bytes[1]) & 0x7F) << 14) |
            ((ord($bytes[2]) & 0x7F) << 7) |
            (ord($bytes[3]) & 0x7F)
        );
    }

    /**
     * Gets duration of an MP3 file by scanning frame headers.
     *
     * @param string $path Path to the MP3 file
     * @return float|null Duration in seconds, or null if unknown
     */
    private function getMp3Duration(string $path): ?float
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return null;
        }

        try {
            // Skip ID3v2 tag if present
            $header = fread($handle, 10);
            if ($header !== false && substr($header, 0, 3) === 'ID3') {
                $size = $this->synchsafe28(substr($header, 6, 4));
                fseek($handle, 10 + $size);
            } else {
                fseek($handle, 0);
            }

            // Find first valid MP3 frame header
            $bitrate = null;
            $sampleRate = null;
            $padding = false;

            while (!feof($handle)) {
                $pos = ftell($handle);
                $byte = fread($handle, 1);

                if ($byte === false || ord($byte) !== 0xFF) {
                    continue;
                }

                $nextByte = fread($handle, 1);
                if ($nextByte === false) {
                    break;
                }

                $byte2 = ord($nextByte);

                // Check for valid frame sync (11 bits set: 11111111111 = 0x7FF)
                if (($byte2 & 0xE0) !== 0xE0) {
                    continue;
                }

                // MPEG Audio Layer III
                if (($byte2 & 0x18) !== 0x18) {
                    continue;
                }

                // Bitrate index
                $bitrateIndex = ($byte2 & 0x0C) >> 2;
                $bitrate = $this->mpegBitrate($bitrateIndex);
                if ($bitrate === null) {
                    continue;
                }

                // Sample rate index
                $sampleByte = fread($handle, 1);
                if ($sampleByte === false || $sampleByte === '') {
                    break;
                }
                $sampleRateIndex = ($byte2 & 0x03) << 1 | (ord($sampleByte) >> 7);
                $sampleRate = $this->mpegSampleRate($sampleRateIndex);
                if ($sampleRate === null) {
                    continue;
                }

                // Padding flag
                $padding = ((ord($nextByte) >> 1) & 1) === 1;

                break;
            }

            if ($bitrate !== null && $sampleRate !== null) {
                // Frame size = 144 * bitrate / sample rate
                $frameSize = (int)(144 * $bitrate * 1000 / $sampleRate);
                if ($padding) {
                    $frameSize++;
                }

                // Get file size and calculate duration
                $fileSize = filesize($path);
                if ($fileSize !== false && $frameSize > 0) {
                    return (float)(($fileSize - 10) / $frameSize * 8); // Approximate
                }
            }

            return null;
        } finally {
            fclose($handle);
        }
    }

    /**
     * Returns bitrate from MPEG bitrate index.
     *
     * @param int $index Bitrate index (0-15)
     * @return int|null Bitrate in kbps, or null if invalid
     */
    private function mpegBitrate(int $index): ?int
    {
        $bitrates = [
            0 => null, 1 => 32, 2 => 40, 3 => 48,
            4 => 56, 5 => 64, 6 => 80, 7 => 96,
            8 => 112, 9 => 128, 10 => 160, 11 => 192,
            12 => 224, 13 => 256, 14 => 320, 15 => null,
        ];
        return $bitrates[$index] ?? null;
    }

    /**
     * Returns sample rate from MPEG sample rate index.
     *
     * @param int $index Sample rate index (0-3)
     * @return int|null Sample rate in Hz, or null if invalid
     */
    private function mpegSampleRate(int $index): ?int
    {
        $rates = [
            0 => 44100, 1 => 48000, 2 => 32000, 3 => null,
        ];
        return $rates[$index] ?? null;
    }

    /**
     * Harvests Vorbis comments from a FLAC file.
     *
     * FLAC uses a standard metadata block system. The Vorbis comment block
     * contains key=value pairs with the same format as Ogg Vorbis comments.
     *
     * @param string $path Path to the FLAC file
     * @return array<string, mixed> Parsed tag data
     */
    private function harvestFlacTags(string $path): array
    {
        $tags = [];

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return [];
        }

        try {
            // Read 'fLaC' marker
            $marker = fread($handle, 4);
            if ($marker !== 'fLaC') {
                return [];
            }

            // Read metadata blocks
            while (!feof($handle)) {
                $headerByte = fread($handle, 1);
                if ($headerByte === false) {
                    break;
                }

                $isLast = (ord($headerByte) & 0x80) !== 0;
                $blockType = ord($headerByte) & 0x7F;

                // Read block length (24 bits)
                $lenBytes = fread($handle, 3);
                if ($lenBytes === false) {
                    break;
                }
                $blockLength = (ord($lenBytes[0]) << 16) | (ord($lenBytes[1]) << 8) | ord($lenBytes[2]);

                if ($blockType === 4) {
                    // Vorbis comment block
                    if ($blockLength <= 0) {
                        break;
                    }
                    $blockData = fread($handle, $blockLength);
                    if ($blockData !== false) {
                        $tags = $this->parseVorbisComments($blockData);
                    }
                    break;
                }

                if ($isLast) {
                    break;
                }

                fseek($handle, $blockLength, SEEK_CUR);
            }

            // Duration extraction from FLAC streaminfo - rewind and read STREAMINFO
            // block (always first) to get sample_rate and total_samples for duration.
            rewind($handle);
            $duration = $this->getFlacDurationFromHandle($handle);
            if ($duration !== null) {
                $tags['duration_secs'] = $duration;
            }
        } finally {
            fclose($handle);
        }

        return $tags;
    }

    /**
     * Parses Vorbis comment data.
     *
     * @param string $data Raw vorbis comment block data
     * @return array<string, mixed> Parsed comments
     */
    private function parseVorbisComments(string $data): array
    {
        $tags = [];
        $offset = 0;

        // Vendor string length and value
        $vendorLen = unpack('V', substr($data, $offset, 4))[1] ?? 0;
        $offset += 4 + $vendorLen;

        // Number of comments
        if ($offset + 4 > strlen($data)) {
            return [];
        }

        $commentCount = unpack('V', substr($data, $offset, 4))[1] ?? 0;
        $offset += 4;

        for ($i = 0; $i < $commentCount && $offset < strlen($data); $i++) {
            $len = unpack('V', substr($data, $offset, 4))[1] ?? 0;
            $offset += 4;

            if ($len <= 0 || $offset + $len > strlen($data)) {
                break;
            }

            $comment = substr($data, $offset, $len);
            $offset += $len;

            // Parse key=value
            $eqPos = strpos($comment, '=');
            if ($eqPos !== false) {
                $key = strtoupper(substr($comment, 0, $eqPos));
                $value = substr($comment, $eqPos + 1);

                $this->mapVorbisTag($key, $value, $tags);
            }
        }

        return $tags;
    }

    /**
     * Maps a Vorbis comment to our tag format.
     *
     * @param string $key Uppercase comment key
     * @param string $value Comment value
     * @param array<string, mixed> $tags Current tags array
     * @return void
     */
    private function mapVorbisTag(string $key, string $value, array &$tags): void
    {
        switch ($key) {
            case 'TITLE':
                $tags['title'] = $value;
                break;
            case 'ARTIST':
                $tags['artist'] = $value;
                break;
            case 'ALBUM':
                $tags['album'] = $value;
                break;
            case 'ALBUMARTIST':
                $tags['album_artist'] = $value;
                break;
            case 'DATE':
            case 'YEAR':
                if (!isset($tags['year'])) {
                    $tags['year'] = $value;
                }
                break;
            case 'GENRE':
                $tags['genre'] = array_map('trim', explode(';', $value));
                break;
            case 'TRACKNUMBER':
                $parts = explode('/', $value);
                $tags['track_number'] = (int)($parts[0] ?? 0);
                break;
            case 'DISCNUMBER':
                $parts = explode('/', $value);
                $tags['disc_number'] = (int)($parts[0] ?? 0);
                break;
            case 'COMPOSER':
                $tags['composer'] = $value;
                break;
            case 'COMMENT':
            case 'DESCRIPTION':
                if (!isset($tags['comment'])) {
                    $tags['comment'] = $value;
                }
                break;
        }
    }

    /**
     * Parses FLAC STREAMINFO data to extract duration.
     *
     * STREAMINFO block data layout (bytes 0-33 of STREAMINFO block):
     * - Bytes 0-1: minimum block size (in samples)
     * - Bytes 2-3: maximum block size (in samples)
     * - Bytes 4-6: sample rate (20 bits), channels (4 bits), bps (3 bits), reserved (1 bit)
     * - Bytes 7-10: total samples (36 bits)
     *
     * Duration is calculated as: total_samples / sample_rate
     *
     * @param string $data 18 bytes of STREAMINFO data (bytes 4-21 of STREAMINFO block)
     * @return int|null Duration in seconds, or null if it could not be determined
     */
    private function parseFlacDurationFromData(string $data): ?int
    {
        if (strlen($data) < 18) {
            return null;
        }

        // Sample rate: bytes 4-7 (first 20 bits), big-endian
        // Bits layout: [sample_rate:20][channels:4][bits_per_sample:4][reserved:4]
        $sampleRate = ((ord($data[4]) << 12) | (ord($data[5]) << 4) | (ord($data[6]) >> 4)) & 0xFFFFF;

        if ($sampleRate === 0 || $sampleRate > 655350) { // Invalid sample rate range
            return null;
        }

        // Total samples: bytes 7-10 (36 bits total)
        // byte 7: lower 4 bits contain total_samples[32:35]
        // bytes 8-10: lower 24 bits contain total_samples[8:31]
        $totalSamplesHigh = ord($data[7]) & 0xF;
        $totalSamplesLow = (ord($data[8]) << 16) | (ord($data[9]) << 8) | ord($data[10]);
        $totalSamples = ($totalSamplesHigh << 24) | $totalSamplesLow;

        // If total_samples is 0, we can't calculate duration
        if ($totalSamples === 0) {
            return null;
        }

        // Duration in seconds (as int for sub-second accuracy, floored)
        return (int) floor($totalSamples / $sampleRate);
    }

    /**
     * Gets duration of a FLAC file from an open file handle.
     *
     * Reads the STREAMINFO block (always first metadata block) to extract
     * sample_rate and total_samples, then calculates duration.
     *
     * @param resource $handle Open file handle to FLAC file (must be readable)
     * @return int|null Duration in seconds, or null if it could not be determined
     */
    private function getFlacDurationFromHandle($handle): ?int
    {
        // Read 'fLaC' marker
        $marker = fread($handle, 4);
        if ($marker !== 'fLaC') {
            return null;
        }

        // Read metadata block header (4 bytes)
        $header = fread($handle, 4);
        if ($header === false || strlen($header) < 4) {
            return null;
        }

        // First metadata block should be STREAMINFO (block type = 0)
        $blockType = ord($header[0]) & 0x7F;
        if ($blockType !== 0) {
            return null;
        }

        // Block length is 3 bytes (big-endian)
        $blockLength = (ord($header[1]) << 16) | (ord($header[2]) << 8) | ord($header[3]);
        if ($blockLength < 18) { // STREAMINFO min length is 34 bytes, but we only need first 11
            return null;
        }

        // Read STREAMINFO data (need at least bytes 4-11 for duration)
        $data = fread($handle, 18);
        if ($data === false || strlen($data) < 18) {
            return null;
        }

        return $this->parseFlacDurationFromData($data);
    }

    /**
     * Gets duration of a FLAC file by reading the STREAMINFO block.
     *
     * The STREAMINFO block contains:
     * - Bits 0-31: sample_rate (32 bits unsigned, but only first 20 bits used)
     * - Bits 32-63: total_samples (36 bits unsigned)
     *
     * Duration is calculated as: total_samples / sample_rate
     *
     * @param string $path Path to the FLAC file
     * @return int|null Duration in seconds, or null if it could not be determined
     */
    /**
     * Harvests tags from an M4A/AAC file (MP4 container).
     *
     * Descends the 'moov' > 'udta' > 'meta' > 'ilst' atom tree with bounded,
     * start-anchored box walks, parses 'ilst' items, and reads duration from
     * the 'mvhd' box (the old dangling fopen in the mvhd branch discarded its
     * handle without ever parsing anything).
     *
     * @param string $path Path to the M4A file
     * @return array<string, mixed> Parsed tag data
     */
    private function harvestMp4Tags(string $path): array
    {
        $tags = [];

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return [];
        }

        try {
            // Find moov atom
            $atomMap = $this->findMp4Atoms($handle);

            $fileSize = filesize($path);
            if ($fileSize === false) {
                return $tags;
            }

            if (isset($atomMap['moov'])) {
                fseek($handle, $atomMap['moov']);

                // Parse moov atom
                $tags = $this->parseMoovAtom($handle, $fileSize);
            }

            // Get duration from mvhd atom (inside moov, reached by descent)
            if (isset($atomMap['mvhd'])) {
                $duration = $this->parseMp4Duration($handle, $atomMap['mvhd'], $fileSize);
                if ($duration !== null) {
                    $tags['duration_secs'] = $duration;
                }
            }
        } finally {
            fclose($handle);
        }

        return $tags;
    }

    /**
     * Finds MP4 atoms by scanning the file.
     *
     * Walks top-level boxes and descends into 'moov' (then 'udta'/'meta'/
     * 'ilst') so that 'mvhd' and the item atoms are actually reachable - the
     * old flat top-level scan could never record them, and a 64-bit box
     * (size==1) fell into the sub-header-size bail, silently blinding the
     * whole walk. Malformed headers now log instead of vanishing.
     *
     * @param resource $handle File handle
     * @return array<string, int> Map of atom names to offsets
     */
    private function findMp4Atoms($handle): array
    {
        $atoms = [];
        $meta = stream_get_meta_data($handle);
        $uri = $meta['uri'] ?? null;
        if (!is_string($uri) || $uri === '') {
            return $atoms;
        }
        $fileSize = filesize($uri);
        if ($fileSize === false) {
            return $atoms;
        }

        $this->descendMp4Atoms($handle, 0, $fileSize, 0, $atoms);

        return $atoms;
    }

    /**
     * Walks one level of the MP4 atom tree, recording metadata offsets.
     *
     * Every seek is anchored to the box start (never to a drifted ftell()
     * after a child parse), and every boundary is clamped to the enclosing
     * container, so a corrupted length cannot skip past or beyond its parent.
     *
     * @param resource $handle File handle
     * @param int $childStart Offset of the first child box at this level
     * @param int $endPos Exclusive end boundary of the enclosing container
     * @param int $depth Descent depth (0 = top level)
     * @param array<string, int> $atoms Collected atom offsets (by reference)
     */
    private function descendMp4Atoms($handle, int $childStart, int $endPos, int $depth, array &$atoms): void
    {
        if (fseek($handle, $childStart) !== 0) {
            return;
        }

        while (true) {
            $box = $this->readMp4Box($handle, $endPos);
            if ($box === null) {
                return;
            }

            if (in_array($box['type'], self::MP4_MAP_TYPES, true)) {
                $atoms[$box['type']] = $box['start'];
            }

            if ($depth === 0 && $box['type'] === 'moov') {
                $this->descendMp4Atoms($handle, $box['start'] + 8, $box['end'], $depth + 1, $atoms);
            } elseif ($depth === 1 && ($box['type'] === 'udta' || $box['type'] === 'ilst')) {
                $this->descendMp4Atoms($handle, $box['start'] + 8, $box['end'], $depth + 1, $atoms);
            } elseif ($depth === 1 && $box['type'] === 'meta') {
                // 'meta' is a full box: its children start past version/flags.
                $this->descendMp4Atoms($handle, $box['start'] + 12, $box['end'], $depth + 1, $atoms);
            }

            if (fseek($handle, $box['end']) !== 0 || ftell($handle) <= $box['start']) {
                return;
            }
        }
    }

    /**
     * Reads the next MP4 box header at the current stream position.
     *
     * Honors both special size forms: size 0 means "extends to the end of
     * the enclosing box" and size 1 means the real 64-bit length follows in
     * an 8-byte largesize field (consumed exactly once). Any header smaller
     * than its own footprint, larger than the space remaining in the parent,
     * or otherwise nonsensical logs a warning and stops the walk - callers
     * never read past an atom boundary and never allocate from an
     * unvalidated length.
     *
     * @param resource $handle File handle positioned at the box header
     * @param int $endPos Exclusive end boundary of the enclosing container
     * @return array{start: int, end: int, type: string}|null
     */
    private function readMp4Box($handle, int $endPos): ?array
    {
        $start = ftell($handle);
        if ($start === false || $endPos - $start < 8) {
            return null;
        }

        $header = fread($handle, 8);
        if ($header === false || strlen($header) < 8) {
            return null;
        }

        $size = $this->unpackUint32($header, 0);
        $type = substr($header, 4, 4);
        $remaining = $endPos - $start;

        if ($size === 1) {
            $wide = fread($handle, 8);
            if ($wide === false || strlen($wide) < 8) {
                $this->logMalformedMp4Box($type, $start, 1);
                return null;
            }

            $size = unpack('J', $wide)[1] ?? 0;
            if ($size < 16 || $size > $remaining) {
                $this->logMalformedMp4Box($type, $start, $size);
                return null;
            }
        } elseif ($size === 0) {
            $size = $remaining;
        } elseif ($size < 8 || $size > $remaining) {
            $this->logMalformedMp4Box($type, $start, $size);
            return null;
        }

        return ['start' => $start, 'end' => $start + $size, 'type' => $type];
    }

    /**
     * Records a malformed MP4 box so a corrupted container is visible in the
     * log instead of silently truncating the tag walk.
     *
     * @param string $type Declared atom type
     * @param int $offset Box start offset
     * @param int $declaredSize Nonsensical declared length
     */
    private function logMalformedMp4Box(string $type, int $offset, int $declaredSize): void
    {
        $this->mp4Logger()->warning('Malformed MP4 atom header', [
            'atom' => $type,
            'offset' => $offset,
            'declared_size' => $declaredSize,
        ]);
    }

    /**
     * The shared MEDIA-channel logger for MP4 parse warnings.
     *
     * `LoggerFactory::get()` returns one cached instance per channel, so
     * calling this from the walk loop is cheap.
     *
     * @return StructuredLogger
     */
    private function mp4Logger(): StructuredLogger
    {
        return LoggerFactory::get(LogChannels::MEDIA);
    }

    /**
     * Parses the moov atom for metadata.
     *
     * The handle is expected to be positioned at the moov header. Children
     * of the udta/meta/ilst chain are walked with start-anchored, boundary-
     * clamped reads; the old loop bounded itself by `startPos + 0xFFFFFFFF`
     * and treated plain 'udta' as a full box, skipping 4 phantom bytes off
     * its first child's header and breaking the walk.
     *
     * @param resource $handle File handle
     * @param int $fileSize Total file size
     * @return array<string, mixed> Parsed tags
     */
    private function parseMoovAtom($handle, int $fileSize): array
    {
        $tags = [];

        $moov = $this->readMp4Box($handle, $fileSize);
        if ($moov === null) {
            return $tags;
        }

        fseek($handle, $moov['start'] + 8);
        while (true) {
            $container = $this->readMp4Box($handle, $moov['end']);
            if ($container === null) {
                return $tags;
            }

            if ($container['type'] === 'udta' || $container['type'] === 'ilst') {
                $this->parseMp4Container($handle, $container['start'] + 8, $container['end'], $tags);
            } elseif ($container['type'] === 'meta') {
                // 'meta' is a full box: its children start past version/flags.
                $this->parseMp4Container($handle, $container['start'] + 12, $container['end'], $tags);
            }

            if (fseek($handle, $container['end']) !== 0 || ftell($handle) <= $container['start']) {
                return $tags;
            }
        }
    }

    /**
     * Walks one metadata container level (udta/meta below moov) for ilst.
     *
     * Nesting shrinks the bound strictly (every box costs at least its own
     * 8-byte header), so recursion terminates on any input.
     *
     * @param resource $handle File handle
     * @param int $childStart Offset of the first child box
     * @param int $endPos Exclusive end boundary of the container
     * @param array<string, mixed> $tags Collected tags (by reference)
     */
    private function parseMp4Container($handle, int $childStart, int $endPos, array &$tags): void
    {
        if (fseek($handle, $childStart) !== 0) {
            return;
        }

        while (true) {
            $box = $this->readMp4Box($handle, $endPos);
            if ($box === null) {
                return;
            }

            if ($box['type'] === 'ilst') {
                $this->parseIlstAtom($handle, $box['start'], $box['end'], $tags);
            } elseif ($box['type'] === 'udta' || $box['type'] === 'meta') {
                $nestedStart = $box['type'] === 'meta' ? $box['start'] + 12 : $box['start'] + 8;
                $this->parseMp4Container($handle, $nestedStart, $box['end'], $tags);
            }

            if (fseek($handle, $box['end']) !== 0 || ftell($handle) <= $box['start']) {
                return;
            }
        }
    }

    /**
     * Parses the ilst (item list) atom.
     *
     * Bounded to the ilst box itself: the old walk ran to EOF with a drifted
     * file pointer, and its item list used single-quoted '\xA9' literals -
     * four characters that can never match the real 0xA9 byte in an atom
     * type, so every known item was silently skipped.
     *
     * @param resource $handle File handle
     * @param int $ilstStart Offset of the ilst box header
     * @param int $ilstEnd Exclusive end boundary of the ilst box
     * @param array<string, mixed> $tags Current tags array
     */
    private function parseIlstAtom($handle, int $ilstStart, int $ilstEnd, array &$tags): void
    {
        if (fseek($handle, $ilstStart + 8) !== 0) {
            return;
        }

        while (true) {
            $box = $this->readMp4Box($handle, $ilstEnd);
            if ($box === null) {
                return;
            }

            if (in_array($box['type'], self::MP4_TAG_TYPES, true)) {
                $this->parseMp4Item($handle, $box['end'], $box['type'], $tags);
            }

            if (fseek($handle, $box['end']) !== 0 || ftell($handle) <= $box['start']) {
                return;
            }
        }
    }

    /**
     * Parses an individual MP4 metadata item.
     *
     * Reads the 'data' child within the item's own boundary: the value
     * begins after the data box header (8), version/flags (4) and locale (4)
     * - 16 bytes from the data box start. The old code skipped only 4 of the
     * 8 prefix bytes, then subtracted the 8-byte header once from an already
     * half-consumed size, so the payload started four bytes late and could
     * overrun the atom. Reads here are clamped to MP4_MAX_TAG_BYTES, so an
     * over-large declaration never drives an unbounded allocation.
     *
     * @param resource $handle File handle positioned at the item's first child
     * @param int $itemEnd Exclusive end boundary of the item box
     * @param string $type Atom type
     * @param array<string, mixed> $tags Current tags array
     */
    private function parseMp4Item($handle, int $itemEnd, string $type, array &$tags): void
    {
        while (true) {
            $box = $this->readMp4Box($handle, $itemEnd);
            if ($box === null) {
                return;
            }

            if ($box['type'] === 'data') {
                $payloadStart = $box['start'] + 16;
                if ($box['end'] >= $payloadStart) {
                    $length = min($box['end'] - $payloadStart, self::MP4_MAX_TAG_BYTES);
                    if (fseek($handle, $payloadStart) === 0 && $length > 0) {
                        $value = fread($handle, $length);
                        if (is_string($value) && $value !== '') {
                            $this->mapMp4ItemValue($type, $value, $tags);
                        }
                    }
                }

                return;
            }

            // 'mean'/'name' qualifier children precede the data box.
            if (fseek($handle, $box['end']) !== 0 || ftell($handle) <= $box['start']) {
                return;
            }
        }
    }

    /**
     * Maps a decoded item payload onto the tag keys.
     *
     * Numeric iTunes trkn/disk payloads are 8 bytes: 2 padding, 2 value,
     * 2 total, 2 padding - the number lives at offset 2, not offset 0.
     *
     * @param string $type Atom type (real 0xA9 byte prefix)
     * @param string $value Raw payload (header and locale prefix removed)
     * @param array<string, mixed> $tags Current tags array
     */
    private function mapMp4ItemValue(string $type, string $value, array &$tags): void
    {
        switch ($type) {
            case "\xA9" . 'nam':
                $tags['title'] = trim($value);
                break;
            case "\xA9" . 'ART':
                $tags['artist'] = trim($value);
                break;
            case "\xA9" . 'alb':
                $tags['album'] = trim($value);
                break;
            case 'aART':
                $tags['album_artist'] = trim($value);
                break;
            case "\xA9" . 'day':
                $tags['year'] = trim($value);
                break;
            case "\xA9" . 'gen':
                $tags['genre'] = [trim($value)];
                break;
            case "\xA9" . 'wrt':
                $tags['composer'] = trim($value);
                break;
            case "\xA9" . 'cmt':
                $tags['comment'] = trim($value);
                break;
            case "\xA9" . 'trk':
                if (strlen($value) >= 4) {
                    $trackNum = unpack('n', substr($value, 2, 2))[1] ?? 0;
                    if ($trackNum > 0) {
                        $tags['track_number'] = $trackNum;
                    }
                }
                break;
            case 'disk':
                if (strlen($value) >= 4) {
                    $discNum = unpack('n', substr($value, 2, 2))[1] ?? 0;
                    if ($discNum > 0) {
                        $tags['disc_number'] = $discNum;
                    }
                }
                break;
        }
    }

    /**
     * Extracts the play duration (seconds) from an mvhd box.
     *
     * Version 0 stores 32-bit timescale/duration at payload offsets 12/16;
     * version 1 stores 64-bit creation/modification times, a 32-bit
     * timescale at offset 20 and a 64-bit duration at 24. The read is
     * bounded by the box's declared end. Replaces the dead fopen branch the
     * old code ran after the real handle was already closed.
     *
     * @param resource $handle File handle
     * @param int $mvhdStart Offset of the mvhd box header
     * @param int $fileSize Total file size
     * @return float|null Duration in seconds, or null when unavailable
     */
    private function parseMp4Duration($handle, int $mvhdStart, int $fileSize): ?float
    {
        if (fseek($handle, $mvhdStart) !== 0) {
            return null;
        }

        $box = $this->readMp4Box($handle, $fileSize);
        if ($box === null) {
            return null;
        }

        if ($box['type'] === 'meta') {
            return $this->parseMp4Duration($handle, $box['start'] + 12, $box['end']);
        }

        if ($box['type'] === 'udta' || $box['type'] === 'ilst') {
            return $this->parseMp4Duration($handle, $box['start'] + 8, $box['end']);
        }

        $payload = $box['end'] - $box['start'] - 8;
        if ($payload < 12) {
            return null;
        }

        $buffer = fread($handle, min($payload, 48));
        if (!is_string($buffer) || $buffer === '') {
            return null;
        }

        $version = ord($buffer[0]);
        if ($version === 1) {
            if (strlen($buffer) < 32) {
                return null;
            }
            $timescale = $this->unpackUint32($buffer, 20);
            $duration = unpack('J', substr($buffer, 24, 8))[1] ?? 0;
        } else {
            if (strlen($buffer) < 20) {
                return null;
            }
            $timescale = $this->unpackUint32($buffer, 12);
            $duration = $this->unpackUint32($buffer, 16);
        }

        if ($timescale <= 0 || $duration <= 0) {
            return null;
        }

        $seconds = $duration / $timescale;
        return is_finite($seconds) ? (float) $seconds : null;
    }

    /**
     * Harvests Vorbis comments from an OGG file.
     *
     * OGG containers store Vorbis comments in the first metadata packet.
     *
     * @param string $path Path to the OGG file
     * @return array<string, mixed> Parsed tag data
     */
    private function harvestVorbisTags(string $path): array
    {
        $tags = [];

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return [];
        }

        try {
            // OGG page header is 27 bytes
            $pageHeader = fread($handle, 27);
            if ($pageHeader === false || strlen($pageHeader) < 27) {
                return [];
            }

            // Check OGGS magic bytes
            if (substr($pageHeader, 0, 4) !== 'OggS') {
                return [];
            }

            // Skip to vorbis comment (first packet starts after page header)
            // This is a simplified implementation - proper OGG parsing would handle
            // page segments and packet spanning

            // For now, read and look for vorbis comment header
            $capturePattern = fread($handle, 7);
            if ($capturePattern === false || strlen($capturePattern) < 7) {
                return [];
            }

            // Read more data to find vorbis comment
            $packetData = fread($handle, 1024 * 64); // Read up to 64KB for headers
            if ($packetData === false) {
                return [];
            }

            // Look for vorbis comment header (1 = comment, 3 = vendor length)
            $vorbisPos = strpos($packetData, "\x03\xvorbis");
            if ($vorbisPos !== false) {
                $commentData = substr($packetData, $vorbisPos - 4);
                $tags = $this->parseVorbisComments($commentData);
            }
        } finally {
            fclose($handle);
        }

        return $tags;
    }

    /**
     * Harvests basic info from a WAV file.
     *
     * WAV files use RIFF chunks. This reads the fmt and data chunks
     * to extract basic audio properties.
     *
     * @param string $path Path to the WAV file
     * @return array<string, mixed> Basic audio properties
     */
    private function harvestRiffTags(string $path): array
    {
        $tags = [];

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return [];
        }

        try {
            $header = fread($handle, 12);
            if ($header === false || strlen($header) < 12) {
                return [];
            }

            // Check RIFF magic
            if (substr($header, 0, 4) !== 'RIFF' || substr($header, 8, 4) !== 'WAVE') {
                return [];
            }

            // Find fmt and data chunks
            while (!feof($handle)) {
                $chunkHeader = fread($handle, 8);
                if ($chunkHeader === false || strlen($chunkHeader) < 8) {
                    break;
                }

                $chunkSize = unpack('V', substr($chunkHeader, 4, 4))[1] ?? 0;
                $chunkType = substr($chunkHeader, 0, 4);

                if ($chunkType === 'fmt ') {
                    $fmtData = fread($handle, $chunkSize);
                    if ($fmtData !== false && strlen($fmtData) >= 16) {
                        $tags['sample_rate'] = unpack('v', substr($fmtData, 24, 2))[1] ?? 44100;
                        $tags['channels'] = unpack('v', substr($fmtData, 22, 2))[1] ?? 2;
                        $bitrateVal = unpack('v', substr($fmtData, 34, 2))[1] ?? 0;
                        $tags['bitrate'] = ($bitrateVal / 8) * $tags['sample_rate'] * $tags['channels'];
                    }
                } elseif ($chunkType === 'data') {
                    // Calculate approximate duration
                    if (isset($tags['sample_rate']) && isset($tags['channels'])) {
                        $byteRate = $tags['sample_rate'] * $tags['channels'] * 2; // 16-bit
                        if ($byteRate > 0) {
                            $tags['duration_secs'] = (float)$chunkSize / $byteRate;
                        }
                    }
                }

                // Pad to word boundary
                if ($chunkSize % 2 !== 0) {
                    fread($handle, 1);
                }
            }
        } finally {
            fclose($handle);
        }

        return $tags;
    }

    /**
     * Harvests basic info from a WMA file.
     *
     * WMA uses ASF container format. This is a simplified parser
     * that extracts basic properties from the header.
     *
     * @param string $path Path to the WMA file
     * @return array<string, mixed> Basic audio properties
     */
    private function harvestAsfTags(string $path): array
    {
        $tags = [];

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return [];
        }

        try {
            $header = fread($handle, 30);
            if ($header === false || strlen($header) < 30) {
                return [];
            }

            // Check ASF magic bytes
            if (substr($header, 0, 16) !== pack('H*', '3026b886d26e381c5f4b8a3c7021e9e4f7021e9e4')) {
                return [];
            }

            // ASF parsing is complex - for now just return empty
            // A proper implementation would parse the ASF header objects
        } finally {
            fclose($handle);
        }

        return $tags;
    }
}
