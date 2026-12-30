<?php

/**
 * Phlix media server component: Metadata.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Media\Metadata;

use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use SimpleXMLElement;

/**
 * Local NFO file parser for movies and TV series metadata.
 *
 * This provider implements the MetadataProviderInterface to parse local NFO files
 * in XBMC/Kodi format. It supports parsing of movie, TV show, and episode NFO files,
 * both in XML format and simple ID-only format.
 *
 * ## Supported NFO Formats
 * - **Movie NFO**: movie.nfo - Contains movie metadata with TMDB/IMDB IDs
 * - **TV Show NFO**: tvshow.nfo - Contains series metadata with TVDB ID
 * - **Episode NFO**: episode.nfo - Contains episode-specific metadata
 *
 * ## XML Format Support
 * Parses standard XBMC/Kodi XML elements including:
 * - title, originaltitle, plot, year, premiered
 * - rating, votes, runtime, mpaa, tagline
 * - genre, studio, director, credits, actor
 * - tmdbid, imdbid, tvdbid
 *
 * ## Simple Format Support
 * Also supports simple format NFO files containing one ID per line:
 * - tmdb: 12345
 * - imdb: tt0137523
 * - tvdb: 789
 *
 * Fallback ID extraction is anchored: the keyword must stand alone within a
 * short non-digit gap of the number, and imdb ids must be in tt + 7-8 digit
 * form, so prose years and stray digit runs cannot mint external ids.
 *
 * ## Image Discovery
 * When parsing a directory, this provider can also discover related image files:
 * - posters: poster.jpg, cover.jpg, folder.jpg, movie.jpg, show.jpg, tvshow.jpg
 * - backdrops: fanart.jpg, backdrop.jpg, background.jpg, art.jpg
 *
 * @author Phlix Development Team
 * @version 1.0.0
 * @description Local NFO file parser for XBMC/Kodi format metadata
 * @see MetadataProviderInterface For provider contract
 * @see https://kodi.wiki/view/NFO_files for NFO format specification
 */
class LocalNfoProvider implements MetadataProviderInterface
{
    /**
     * Hard ceiling on NFO reads. Kodi-family NFO files are tiny; anything
     * beyond a few MiB is not an NFO worth slurping into memory. Oversized
     * inputs are refused with an honest skip (empty result + a warning
     * log line), never a partial parse and never an unbounded read.
     */
    public const MAX_NFO_BYTES = 2 * 1024 * 1024;

    /**
     * Hard ceiling on the genre elements one extraction may materialise
     * (finding metadata-021, FUZZ-05). MAX_NFO_BYTES bounds the READ, but a
     * single pipe-heavy <genre> line turned those bytes into ~2.8e5 separate
     * strings, so a bounded read no longer implied a bounded work set. The
     * cap is enforced while splitting — never by slicing an already-exploded
     * list — so the allocation itself stays bounded.
     */
    public const MAX_GENRE_ELEMENTS = 100;

    /**
     * The separator a single <genre> element may use to carry several genres.
     * Named so the bounded scan below (and the refusal counter) can refer to it
     * without repeating the literal, and so no call site can quietly swap the
     * scan back for an unbounded split.
     */
    private const GENRE_DELIMITER = '|';

    /**
     * Genre elements the most recent parse refused because the element cap was
     * already spent (reset by parseContent()). Per-instance state, same
     * posture as the diagnostics below: a single provider object is not shared
     * across concurrent parses.
     */
    private int $lastGenreRejections = 0;

    /**
     * libxml diagnostics captured by the most recent parseXmlNfo() attempt.
     * Per-instance state — a single provider object is not shared across
     * concurrent parses, matching the posture of every other stateful
     * provider in this namespace. Null until the first XML parse attempt.
     *
     * @var list<\LibXMLError>|null
     */
    private ?array $lastXmlDiagnostics = null;

    /**
     * Constructor for LocalNfoProvider.
     *
     * @param string $mediaPath Reserved for future use (relative-path resolution).
     *                          Accepted for API compatibility but not currently consulted —
     *                          all parser entry points take absolute paths. The trailing
     *                          "phpstan-ignore constructor.unusedParameter" comment names
     *                          the only static proof of that: the parameter IS unused on
     *                          purpose (public contract kept for tests and DI config), so
     *                          the rule's complaint is real but intentionally accepted.
     */
    public function __construct(string $mediaPath = '') // @phpstan-ignore constructor.unusedParameter
    {
        // Reserved: $mediaPath was previously stored on the instance but never
        // read. Constructor parameter is kept to preserve the public contract
        // used by tests and DI configuration.
        unset($mediaPath);
    }

    /**
     * Search is not supported by local NFO provider.
     *
     * Local NFO files require direct file path access. This method always returns
     * an empty array. Use getDetails() with an NFO file path instead.
     *
     * @param string $query Ignored
     * @param array<string, mixed> $options Ignored
     * @return array<int, array{id: string, title: string, overview?: string, poster_path?: string}>
     *         Always empty - use getDetails() with file path. Typed to match
     *         MetadataProviderInterface::search() rather than the wider
     *         `array<int, mixed>` an override is not allowed to return.
     */
    #[\Override]
    public function search(string $query, array $options = []): array
    {
        // Local NFO doesn't support search
        return [];
    }

    /**
     * Parse NFO file or directory containing NFO files.
     *
     * @param string $externalId File path to NFO file OR directory containing NFO files
     * @param array<string, mixed> $options Ignored
     * @return array<string, mixed> Parsed metadata including:
     *     - For movie.nfo: type, name, overview, year, rating, genres, studios, actors, external_ids
     *     - For tvshow.nfo: type, name, overview, year, status, genres, studios, actors, external_ids
     *     - For episode.nfo: type, name, overview, season_number, episode_number, aired, rating
     *     - For directory: ['type' => 'movie'|'tvshow'|'generic', 'metadata' => [...]]
     *     - Empty array if file/directory not found or parsing fails
     */
    #[\Override]
    public function getDetails(string $externalId, array $options = []): array
    {
        // If externalId is a file path, parse that NFO
        if (str_ends_with($externalId, '.nfo') || is_file($externalId)) {
            return $this->parseNfoFile($externalId);
        }

        // If it's a directory, look for NFO files
        if (is_dir($externalId)) {
            return $this->parseDirectory($externalId);
        }

        return [];
    }

    /**
     * Find local image files in the same directory as the NFO or specified path.
     *
     * @param string $externalId Directory path to search for images
     * @return array<string, array<int, array{
     *                url: string,
     *                type: string,
     *                filename: string
     *            }>> Images grouped by type:
     *            - posters: Poster images found
     *            - backdrops: Background/fanart images found
     *            - logos: Logo images found (if recognized)
     *            - thumbs: Thumbnail images found (if recognized)
     */
    #[\Override]
    public function getImages(string $externalId): array
    {
        // Local NFO typically doesn't contain images, but we can
        // look for related image files in the same directory
        if (is_dir($externalId)) {
            return $this->findLocalImages($externalId);
        }

        $dir = dirname($externalId);
        return $this->findLocalImages($dir);
    }

    /**
     * Get provider name aliases.
     *
     * @return array<string> Provider names: ['local', 'nfo']
     */
    #[\Override]
    public function getProviders(): array
    {
        return ['local', 'nfo'];
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function getSourceName(): string
    {
        return 'local';
    }

    /**
     * libxml diagnostics from the most recent XML parse attempt.
     *
     * The malformed-XML fallback branch (parseXmlNfo -> parseSimpleNfo) is
     * otherwise silent: this exposes what libxml actually complained about,
     * so callers/tests can tell "clean XML" from "XML failed, we degraded".
     *
     * @return list<\LibXMLError> Empty when the last parse was clean or no
     *                            XML parse has run on this instance yet.
     */
    public function getLastXmlDiagnostics(): array
    {
        return $this->lastXmlDiagnostics ?? [];
    }

    /**
     * Genre elements refused by the element cap during the most recent parse
     * attempt.
     *
     * The cap is only honest if it is observable: a split that silently
     * discarded the excess would be indistinguishable from a genre line that
     * genuinely held that many names. Zero means the cap was never reached.
     */
    public function getLastGenreRejections(): int
    {
        return $this->lastGenreRejections;
    }

    /**
     * Parse a movie NFO file.
     *
     * Supports both XML format and simple ID-per-line format.
     *
     * @param string $filePath Absolute path to movie.nfo file
     * @return array<string, mixed> Movie metadata including:
     *                           - type: 'movie'
     *                           - name, original_name, overview, year, premiered
     *                           - rating, votes, runtime, mpaa, tagline
     *                           - genres, studios, directors, credits, actors
     *                           - external_ids: ['tmdb' => ..., 'imdb' => ...]
     *                           - Empty array if file not found or parsing fails
     */
    public function parseMovieNfo(string $filePath): array
    {
        if (!file_exists($filePath)) {
            return [];
        }

        $content = $this->readBounded($filePath);
        if ($content === null || $content === '') {
            return [];
        }

        // XML when it declares itself, simple ID-per-line format otherwise
        return $this->parseContent($content, 'movie');
    }

    /**
     * Parse a TV show NFO file.
     *
     * Supports both XML format and simple ID-per-line format.
     *
     * @param string $filePath Absolute path to tvshow.nfo file
     * @return array<string, mixed> TV show metadata including:
     *                           - type: 'tvshow'
     *                           - name, original_name, overview, year, premiered
     *                           - rating, votes, status, episode_run_time
     *                           - genres, studios, actors
     *                           - external_ids: ['tvdb' => ..., 'imdb' => ...]
     *                           - Empty array if file not found or parsing fails
     */
    public function parseTvShowNfo(string $filePath): array
    {
        if (!file_exists($filePath)) {
            return [];
        }

        $content = $this->readBounded($filePath);
        if ($content === null || $content === '') {
            return [];
        }

        return $this->parseContent($content, 'tvshow');
    }

    /**
     * Parse an episode NFO file.
     *
     * Supports both XML format and simple ID-per-line format.
     *
     * @param string $filePath Absolute path to episode.nfo file
     * @return array<string, mixed> Episode metadata including:
     *                           - type: 'episode'
     *                           - name, overview, season_number, episode_number
     *                           - aired, rating, runtime
     *                           - director, credits
     *                           - Empty array if file not found or parsing fails
     */
    public function parseEpisodeNfo(string $filePath): array
    {
        if (!file_exists($filePath)) {
            return [];
        }

        $content = $this->readBounded($filePath);
        if ($content === null || $content === '') {
            return [];
        }

        return $this->parseContent($content, 'episodedetails');
    }

    /**
     * Find and parse all NFO files in a directory.
     *
     * Searches for tvshow.nfo (TV series) or movie.nfo (movie) in the directory.
     * Falls back to any .nfo file if standard files not found.
     *
     * @param string $dirPath Absolute path to media directory
     * @return array<string, mixed> Result including:
     *                           - type: 'tvshow' | 'movie' | 'generic' | 'unknown'
     *                           - metadata: Parsed NFO data or empty if no NFO found
     *                           - 'unknown' type with empty metadata if no NFO files found
     */
    public function parseDirectory(string $dirPath): array
    {
        $dirPath = rtrim($dirPath, '/');
        $result = [
            'type' => 'unknown',
            'metadata' => [],
        ];

        // Look for tvshow.nfo (TV series)
        $tvshowPath = $dirPath . '/tvshow.nfo';
        if (file_exists($tvshowPath)) {
            $result['type'] = 'tvshow';
            $result['metadata'] = $this->parseTvShowNfo($tvshowPath);
            return $result;
        }

        // Look for movie.nfo or a single .nfo file with movie content
        $moviePath = $dirPath . '/movie.nfo';
        if (file_exists($moviePath)) {
            $result['type'] = 'movie';
            $result['metadata'] = $this->parseMovieNfo($moviePath);
            return $result;
        }

        // Look for any .nfo file
        $nfoFiles = glob($dirPath . '/*.nfo');
        if (!empty($nfoFiles)) {
            $result['type'] = 'generic';
            $result['metadata'] = $this->parseNfoFile($nfoFiles[0]);
            return $result;
        }

        return $result;
    }

    /**
     * Parse an NFO file, auto-detecting format and type.
     *
     * @param string $filePath Path to NFO file (with or without .nfo extension)
     * @return array<string, mixed> Parsed metadata based on file content/type
     */
    private function parseNfoFile(string $filePath): array
    {
        $extension = pathinfo($filePath, PATHINFO_EXTENSION);

        if ($extension !== 'nfo') {
            $filePath .= '.nfo';
        }

        if (!file_exists($filePath)) {
            return [];
        }

        // Determine type by filename
        $filename = basename($filePath);

        if ($filename === 'tvshow.nfo') {
            return $this->parseTvShowNfo($filePath);
        }

        if ($filename === 'movie.nfo') {
            return $this->parseMovieNfo($filePath);
        }

        // Check content to determine type — single read, dispatched on the
        // content we already hold rather than re-opening the file per branch.
        $content = $this->readBounded($filePath);
        if ($content === null || $content === '') {
            return [];
        }

        $type = match (true) {
            str_contains($content, 'episodedetails') => 'episodedetails',
            str_contains($content, '<tvshow') => 'tvshow',
            default => 'movie',
        };

        return $this->parseContent($content, $type);
    }

    /**
     * Read at most MAX_NFO_BYTES of a file, refusing anything larger.
     *
     * @return string|null Raw content, or null when the file is unreadable
     *                     or exceeds the size ceiling — the honest skip: a
     *                     warning is logged and the calling parser returns
     *                     an empty result instead of slurping unbounded input.
     */
    private function readBounded(string $filePath): ?string
    {
        $size = @filesize($filePath);
        if ($size === false) {
            return null;
        }

        if ($size > self::MAX_NFO_BYTES) {
            LoggerFactory::get(LogChannels::MEDIA)->warning('Refusing oversized NFO file', [
                'path' => $filePath,
                'size_bytes' => $size,
                'limit_bytes' => self::MAX_NFO_BYTES,
            ]);
            return null;
        }

        $handle = @fopen($filePath, 'rb');
        if ($handle === false) {
            return null;
        }

        try {
            $content = fread($handle, self::MAX_NFO_BYTES + 1);
        } finally {
            fclose($handle);
        }

        if ($content === false) {
            return null;
        }

        if (strlen($content) > self::MAX_NFO_BYTES) {
            // File grew past the ceiling between the stat and the read —
            // same honest skip, no partial-parse surprise.
            LoggerFactory::get(LogChannels::MEDIA)->warning('Refusing oversized NFO file (grew during read)', [
                'path' => $filePath,
                'limit_bytes' => self::MAX_NFO_BYTES,
            ]);
            return null;
        }

        return $content;
    }

    /**
     * Dispatch already-read NFO content to the XML or simple-format parser.
     *
     * @param string $content Raw NFO content (read once by the caller)
     * @param string $type    XML content type: 'movie', 'tvshow',
     *                        'episodedetails' (ignored by the simple parser)
     * @return array<string, mixed>
     */
    private function parseContent(string $content, string $type): array
    {
        // Per-parse, not per-extraction: the refusal count describes the whole
        // most recent parse, including one that found no genres at all.
        $this->lastGenreRejections = 0;

        if (str_contains($content, '<?xml')) {
            return $this->parseXmlNfo($content, $type);
        }

        return $this->parseSimpleNfo($content);
    }

    /**
     * Parse XML format NFO content.
     *
     * Defense posture (finding metadata-010):
     * - LIBXML_NONET: entity declarations inside an NFO can never reach the
     *   network while being parsed.
     * - LIBXML_NOCDATA: CDATA merges into text nodes, so the extractors see
     *   plain strings through one code path.
     * - libxml errors go through internal error capture (never the global
     *   error handler), are surfaced via getLastXmlDiagnostics(), and the
     *   malformed branch logs before falling back to the simple parser.
     *
     * @param string $content Raw XML content
     * @param string $type Content type: 'movie', 'tvshow', 'episodedetails'
     * @return array<string, mixed> Parsed XML metadata
     */
    private function parseXmlNfo(string $content, string $type): array
    {
        $previous = libxml_use_internal_errors(true);

        try {
            $xml = simplexml_load_string($content, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
            /** @var list<\LibXMLError> $diagnostics */
            $diagnostics = libxml_get_errors();
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        $this->lastXmlDiagnostics = $diagnostics;

        if (!$xml instanceof SimpleXMLElement) {
            $log = LoggerFactory::get(LogChannels::MEDIA);
            foreach (array_slice($diagnostics, 0, 3) as $error) {
                $log->warning('Local NFO XML parse failed, falling back to simple format', [
                    'level' => $error->level,
                    'code' => $error->code,
                    'message' => trim($error->message),
                ]);
            }

            return $this->parseSimpleNfo($content);
        }

        return match ($type) {
            'movie' => $this->extractMovieFromXml($xml),
            'tvshow' => $this->extractTvShowFromXml($xml),
            'episodedetails' => $this->extractEpisodeFromXml($xml),
            default => [],
        };
    }

    /**
     * Extract movie metadata from XML element.
     *
     * @param SimpleXMLElement $xml Parsed XML element
     * @return array<string, mixed> Movie metadata with structure:
     *                           - type: 'movie'
     *                           - name, original_name, overview, year, premiered
     *                           - rating, votes, runtime, mpaa, tagline
     *                           - genres, studios, credits, directors, actors
     *                           - external_ids: ['tmdb' => ..., 'imdb' => ...]
     */
    private function extractMovieFromXml(\SimpleXMLElement $xml): array
    {
        $result = [
            'type' => 'movie',
            'name' => (string) ($xml->title ?? ''),
            'original_name' => (string) ($xml->originaltitle ?? ''),
            'overview' => (string) ($xml->plot ?? ''),
            'year' => $this->extractYear((string) ($xml->year ?? '')),
            'premiered' => (string) ($xml->premiered ?? ''),
            'rating' => $this->parseFloat((string) ($xml->rating ?? 0)),
            'votes' => $this->parseInt((string) ($xml->votes ?? 0)),
            'runtime' => $this->parseInt((string) ($xml->runtime ?? 0)),
            'mpaa' => (string) ($xml->mpaa ?? ''),
            'tagline' => (string) ($xml->tagline ?? ''),
            'genres' => $this->extractGenres($xml),
            'studios' => $this->extractStudios($xml),
            'credits' => $this->extractCredits($xml),
            'directors' => $this->extractDirectors($xml),
            'actors' => $this->extractActors($xml),
        ];

        // Extract external IDs
        $result['external_ids'] = [
            'tmdb' => (string) ($xml->tmdbid ?? ''),
            'imdb' => (string) ($xml->imdbid ?? ''),
        ];

        return array_filter($result, fn($v) => $v !== '' && $v !== null && $v !== []);
    }

    /**
     * Extract TV show metadata from XML element.
     *
     * @param SimpleXMLElement $xml Parsed XML element
     * @return array<string, mixed> TV show metadata with structure:
     *                           - type: 'tvshow'
     *                           - name, original_name, overview, year, premiered
     *                           - rating, votes, status, episode_run_time
     *                           - genres, studios, actors
     *                           - external_ids: ['tvdb' => ..., 'imdb' => ...]
     */
    private function extractTvShowFromXml(\SimpleXMLElement $xml): array
    {
        $result = [
            'type' => 'tvshow',
            'name' => (string) ($xml->title ?? ''),
            'original_name' => (string) ($xml->originaltitle ?? ''),
            'overview' => (string) ($xml->plot ?? ''),
            'year' => $this->extractYear((string) ($xml->premiered ?? '')),
            'premiered' => (string) ($xml->premiered ?? ''),
            'rating' => $this->parseFloat((string) ($xml->rating ?? 0)),
            'votes' => $this->parseInt((string) ($xml->votes ?? 0)),
            'status' => (string) ($xml->status ?? ''),
            'episode_run_time' => $this->parseInt((string) ($xml->episode_run_time ?? 0)),
            'genres' => $this->extractGenres($xml),
            'studios' => $this->extractStudios($xml),
            'actors' => $this->extractActors($xml),
        ];

        // Extract TVDB ID
        $result['external_ids'] = [
            'tvdb' => (string) ($xml->tvdbid ?? ''),
            'imdb' => (string) ($xml->imdbid ?? ''),
        ];

        return array_filter($result, fn($v) => $v !== '' && $v !== null && $v !== []);
    }

    /**
     * Extract episode metadata from XML element.
     *
     * @param SimpleXMLElement $xml Parsed XML element
     * @return array<string, mixed> Episode metadata with structure:
     *                           - type: 'episode'
     *                           - name, overview, season_number, episode_number
     *                           - aired, rating, runtime
     *                           - director, credits
     */
    private function extractEpisodeFromXml(\SimpleXMLElement $xml): array
    {
        $result = [
            'type' => 'episode',
            'name' => (string) ($xml->title ?? ''),
            'overview' => (string) ($xml->plot ?? ''),
            'season_number' => $this->parseInt((string) ($xml->season ?? 0)),
            'episode_number' => $this->parseInt((string) ($xml->episode ?? 0)),
            'aired' => (string) ($xml->aired ?? ''),
            'rating' => $this->parseFloat((string) ($xml->rating ?? 0)),
            'runtime' => $this->parseInt((string) ($xml->runtime ?? 0)),
            'director' => (string) ($xml->director ?? ''),
            'credits' => (string) ($xml->credits ?? ''),
        ];

        // No array slots in episode metadata, so we only need to strip empty strings and nulls.
        return array_filter($result, fn($v): bool => $v !== '' && $v !== null);
    }

    /**
     * Extract genre elements from XML.
     *
     * Genres can be either multiple <genre> elements or pipe-separated within
     * a single genre element.
     *
     * The split is bounded WHILE it walks the string (finding metadata-021,
     * FUZZ-05): MAX_GENRE_ELEMENTS names may be taken across the whole
     * extraction and every further element is counted as a refusal. The old
     * shape exploded the entire element first, so one <genre> line sized to
     * the read bound allocated ~2.8e5 strings — MAX_NFO_BYTES bounded the
     * bytes read, but not the work set those bytes turned into. Scanning by
     * offset instead of splitting is what makes the refusal cheap: the bytes
     * past the cap are counted, never copied.
     *
     * @param SimpleXMLElement $xml Parsed XML element
     * @return array<int, string> Array of unique, non-empty genre names
     */
    private function extractGenres(\SimpleXMLElement $xml): array
    {
        $genres = [];

        if (isset($xml->genre)) {
            foreach ($xml->genre as $genre) {
                $genreStr = trim((string) $genre);
                if ($genreStr === '') {
                    continue;
                }

                $budget = self::MAX_GENRE_ELEMENTS - count($genres);
                if ($budget <= 0) {
                    // Cap already spent by earlier <genre> elements: count this
                    // whole line as refused without looking inside it.
                    $this->lastGenreRejections += substr_count($genreStr, self::GENRE_DELIMITER) + 1;
                    continue;
                }

                $kept = 0;
                $offset = 0;
                $length = strlen($genreStr);

                while ($offset <= $length) {
                    $next = strpos($genreStr, self::GENRE_DELIMITER, $offset);
                    $part = trim($next === false
                        ? substr($genreStr, $offset)
                        : substr($genreStr, $offset, $next - $offset));

                    if ($part !== '') {
                        $genres[] = $part;
                        $kept++;
                    }

                    if ($next === false) {
                        break;
                    }

                    $offset = $next + 1;

                    if ($kept >= $budget) {
                        // Refuse the rest of this line: counted, and never
                        // allocated. The delimiter count past $offset plus the
                        // span it closes is what this element still held.
                        $this->lastGenreRejections += substr_count($genreStr, self::GENRE_DELIMITER, $offset) + 1;
                        break;
                    }
                }
            }
        }

        return array_unique(array_filter($genres));
    }

    /**
     * Extract studio elements from XML.
     *
     * @param SimpleXMLElement $xml Parsed XML element
     * @return array<int, string> Array of studio names
     */
    private function extractStudios(\SimpleXMLElement $xml): array
    {
        $studios = [];

        if (isset($xml->studio)) {
            foreach ($xml->studio as $studio) {
                $studioStr = trim((string) $studio);
                if (!empty($studioStr)) {
                    $studios[] = $studioStr;
                }
            }
        }

        return $studios;
    }

    /**
     * Extract writer credits from XML.
     *
     * @param SimpleXMLElement $xml Parsed XML element
     * @return array<int, string> Array of writer names
     */
    private function extractCredits(\SimpleXMLElement $xml): array
    {
        $credits = [];

        if (isset($xml->credits)) {
            foreach ($xml->credits as $credit) {
                $creditStr = trim((string) $credit);
                if (!empty($creditStr)) {
                    $credits[] = $creditStr;
                }
            }
        }

        return $credits;
    }

    /**
     * Extract director names from XML.
     *
     * @param SimpleXMLElement $xml Parsed XML element
     * @return array<int, string> Array of director names
     */
    private function extractDirectors(\SimpleXMLElement $xml): array
    {
        $directors = [];

        if (isset($xml->director)) {
            foreach ($xml->director as $director) {
                $directorStr = trim((string) $director);
                if (!empty($directorStr)) {
                    $directors[] = $directorStr;
                }
            }
        }

        return $directors;
    }

    /**
     * Extract actor information from XML.
     *
     * @param SimpleXMLElement $xml Parsed XML element
     * @return array<int, array{
     *                name: string,
     *                role: string,
     *                order: int
     *            }> Array of actor details
     */
    private function extractActors(\SimpleXMLElement $xml): array
    {
        $actors = [];

        if (isset($xml->actor)) {
            $order = 0;
            foreach ($xml->actor as $actor) {
                $name = trim((string) ($actor->name ?? ''));
                $role = trim((string) ($actor->role ?? ''));

                if (!empty($name)) {
                    $actors[] = [
                        'name' => $name,
                        'role' => $role,
                        'order' => $order++,
                    ];
                }
            }
        }

        return $actors;
    }

    /**
     * Parse simple ID-per-line NFO format.
     *
     * Simple format uses one ID per line with patterns like:
     * - tmdb: 12345
     * - imdb: tt0137523
     * - tvdb: 789
     *
     * Anchored by construction (finding metadata-010): the keyword must
     * stand alone at a word boundary within a short non-digit gap of the
     * number, and imdb ids must carry the canonical tt + 7-8 digit form.
     * Prose such as "tmdb lookup failed in 2019", or a stray tt sequence
     * inside a word, therefore mints nothing.
     *
     * @param string $content Raw NFO content
     * @return array<string, mixed> Metadata with external_ids and type
     */
    private function parseSimpleNfo(string $content): array
    {
        $lines = array_filter(array_map('trim', explode("\n", $content)));
        $result = [
            'type' => 'movie',
            'external_ids' => [],
        ];

        foreach ($lines as $line) {
            // Skip XML tags and empty lines
            if (empty($line) || str_starts_with($line, '<')) {
                continue;
            }

            // Look for anchored ID patterns (the gap limit admits the real
            // shapes 'tmdb: 12345' and 'themoviedb.org/movie/550' but not
            // narrative prose with numbers buried in it). The gap is a greedy
            // \D{1,12}: byte-equivalent to the previous [^\d]{0,12}? — a
            // zero-length gap is unreachable because the preceding \b cannot
            // hold between a token letter and a digit, and \D can never cross
            // a digit, so both engines land on the same first digit run — but
            // it avoids the bounded-LAZY quantifier that reproduced a null
            // match ONLY on the CI-bundled PCRE2 (2026-12-08 CI Unit leg;
            // host PCRE 10.49 never reproduced). Same refusal law, no JIT
            // backtracking shape.
            if (preg_match('/\b(?:themoviedb|tmdb)\b\D{1,12}(\d{1,10})\b/i', $line, $matches) === 1) {
                $result['external_ids']['tmdb'] = $matches[1];
            }
            // IMDb ids only in canonical tt-form: bare years glued to an
            // in-word 'tt' substring are exactly the junk being excluded
            if (preg_match('/\btt(\d{7,8})\b/', $line, $matches) === 1) {
                $result['external_ids']['imdb'] = 'tt' . $matches[1];
            }
            if (preg_match('/\b(?:thetvdb|tvdb)\b\D{1,12}(\d{1,10})\b/i', $line, $matches) === 1) {
                $result['external_ids']['tvdb'] = $matches[1];
                $result['type'] = 'tvshow';
            }
        }

        return $result;
    }

    /**
     * Find local image files in a directory.
     *
     * Searches for common image naming patterns:
     * - Posters: poster, cover, folder, movie, show, tvshow
     * - Backdrops: fanart, backdrop, background, art
     *
     * @param string $dirPath Directory path to search
     * @return array<string, array<int, array{
     *                url: string,
     *                type: string,
     *                filename: string
     *            }>> Images grouped by type (posters, backdrops, logos, thumbs)
     */
    private function findLocalImages(string $dirPath): array
    {
        $images = [
            'posters' => [],
            'backdrops' => [],
            'logos' => [],
            'thumbs' => [],
        ];

        // Common poster filenames
        $posterPatterns = ['poster', 'cover', 'folder', 'movie', 'show', 'tvshow'];
        // Common backdrop/fanart filenames
        $backdropPatterns = ['fanart', 'backdrop', 'background', 'art'];

        $files = glob($dirPath . '/*.{jpg,jpeg,png}', GLOB_BRACE);
        if ($files === false) {
            $files = [];
        }

        foreach ($files as $file) {
            $filename = strtolower(basename($file, '.jpg'));
            $stripped = strtok($filename, '.'); // Remove any suffix after extension
            if ($stripped === false) {
                continue;
            }
            $filename = $stripped;

            foreach ($posterPatterns as $pattern) {
                if (str_contains($filename, $pattern)) {
                    $images['posters'][] = [
                        'url' => $file,
                        'type' => 'local',
                        'filename' => basename($file),
                    ];
                    break;
                }
            }

            foreach ($backdropPatterns as $pattern) {
                if (str_contains($filename, $pattern)) {
                    $images['backdrops'][] = [
                        'url' => $file,
                        'type' => 'local',
                        'filename' => basename($file),
                    ];
                    break;
                }
            }
        }

        return array_filter($images, fn($v) => !empty($v));
    }

    /**
     * Extract year from date string.
     *
     * @param string $dateStr Date string (e.g., '2023-05-15', '2023')
     * @return int|null Extracted year or null if not found
     */
    private function extractYear(string $dateStr): ?int
    {
        if (empty($dateStr)) {
            return null;
        }

        if (preg_match('/(\d{4})/', $dateStr, $matches)) {
            return (int) $matches[1];
        }

        return null;
    }

    /**
     * Parse float value from string.
     *
     * @param string $value String value to parse
     * @return float|null Parsed float or null if invalid
     */
    private function parseFloat(string $value): ?float
    {
        $value = trim($value);
        if ($value === '' || !is_numeric($value)) {
            return null;
        }
        return (float) $value;
    }

    /**
     * Parse integer value from string.
     *
     * @param string $value String value to parse
     * @return int|null Parsed integer or null if invalid
     */
    private function parseInt(string $value): ?int
    {
        $value = trim($value);
        if ($value === '' || !is_numeric($value)) {
            return null;
        }
        return (int) $value;
    }
}
