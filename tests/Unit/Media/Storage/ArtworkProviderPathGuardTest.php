<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Storage;

use Phlix\Common\Logger\StructuredLogger;
use Phlix\Media\Library\ItemRepository;
use Phlix\Media\Metadata\LibraryMetadataMatcher;
use Phlix\Media\Metadata\MovieMetadataResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * S-LIB-22 — the ArtworkStorage build-time provider-path gate.
 *
 * {@see \Phlix\Media\Storage\ArtworkStorage::downloadAndStore()} composes the
 * fetch URL from a metadata-supplied TMDB poster path. The fetch-side gate
 * (\Phlix\Common\Net\ProviderUrlAllowlist::assertFetchable()) pins scheme,
 * host and size segment but admits any NON-WHITESPACE tail as the path, so
 * values like '../..', 'a?x' or 'file#frag' previously rode a structurally
 * valid allowlisted URL all the way to the socket layer. The gate under test
 * refuses such values at BUILD time, before any I/O, throwing the same typed
 * \InvalidArgumentException the best-effort callers already log-and-skip on.
 *
 * Proved at two levels:
 *   (a) storage unit: hostile poster/logo paths refuse with ZERO attempted
 *       fetches (the recording seam throws LogicException if a fetch is
 *       attempted with no scripted response left — a clean refusal means it
 *       is never reached) — and a benign path from TMDB's real vocabulary
 *       still fetches, so the gate is not vacuous;
 *   (b) caller consequence: a real LibraryMetadataMatcher scan whose resolver
 *       hands back a hostile poster URL LOGS the skip (warning), persists the
 *       item with the REMOTE url kept (documented best-effort contract), and
 *       never issues a fetch.
 */
final class ArtworkProviderPathGuardTest extends TestCase
{
    private string $tmpDir;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->tmpDir = sys_get_temp_dir() . '/artwork-pathguard-test-' . bin2hex(random_bytes(8));
        mkdir($this->tmpDir, 0755, true);
    }

    #[\Override]
    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeDirectory($this->tmpDir);
    }

    /**
     * Poster/provider paths that must refuse at build time. Each row either
     * carries a dot sequence or a character outside [A-Za-z0-9/._-]; the
     * first two are the plan's named shapes ('../', 'a?x').
     *
     * @return array<string, array{0: string}>
     */
    public static function hostilePosterPaths(): array
    {
        return [
            'parent traversal'         => ['../'],
            'mid-path traversal'       => ['/a/../../secret/poster.jpg'],
            'query string smuggle'     => ['a?x'],
            'query on real-looking id' => ['/poster.jpg?token=zzz'],
            'fragment'                 => ['/poster#frag.jpg'],
            'percent-encoding'         => ['/pos%74er.jpg'],
            'space'                    => ['/poster page.jpg'],
            'non-ascii'                => ['/포스터.jpg'],
        ];
    }

    #[DataProvider('hostilePosterPaths')]
    public function test_downloadAndStoreRefusesHostileProviderPathBeforeAnyFetch(string $posterPath): void
    {
        $storage = new TestableArtworkStorage($this->tmpDir);
        $storage->forceBlocking = true;
        // Deliberately NO scripted responses: if the code attempted a fetch,
        // the recording seam would throw LogicException and the test below
        // would fail for the WRONG reason — reaching it is itself the breach.
        $storage->scriptedBlockingResponses = [];

        try {
            $storage->downloadAndStore('item-guard', $posterPath);
            self::fail('Expected InvalidArgumentException for hostile provider path: ' . $posterPath);
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('Artwork provider path refused', $e->getMessage());
        }

        // Refusal happened BEFORE the fetch seam: zero recorded URLs...
        self::assertSame([], $storage->blockingFetchUrls);
        // ...and zero filesystem effects — downloadToTemp never ran.
        self::assertDirectoryDoesNotExist($this->tmpDir . '/item-guard');
    }

    #[DataProvider('hostilePosterPaths')]
    public function test_downloadAndStoreLogoRefusesHostileProviderPathBeforeAnyFetch(string $logoPath): void
    {
        // The logo pipeline shares buildTmdbUrl; same gate must hold there.
        $storage = new TestableArtworkStorage($this->tmpDir);
        $storage->forceBlocking = true;
        $storage->scriptedBlockingResponses = [];

        try {
            $storage->downloadAndStoreLogo('item-guard-logo', $logoPath);
            self::fail('Expected InvalidArgumentException for hostile logo path: ' . $logoPath);
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('Artwork provider path refused', $e->getMessage());
        }

        self::assertSame([], $storage->blockingFetchUrls);
        self::assertDirectoryDoesNotExist($this->tmpDir . '/item-guard-logo');
    }

    /**
     * The discriminating counterpart: a path made only of TMDB's real
     * vocabulary characters still fetches. Without this, a gate that refused
     * everything would pass the hostile suite.
     */
    public function test_benignProviderPathStillBuildsAndFetches(): void
    {
        $storage = new TestableArtworkStorage($this->tmpDir);
        $storage->forceBlocking = true;
        $storage->blockingResponseBody = $this->makeJpegBytes(800, 1200);
        $storage->scriptedBlockingResponses = [['code' => 200]];

        $variants = $storage->downloadAndStore('item-benign', '/abc-123_x.jpg');

        self::assertNotEmpty($variants);
        self::assertCount(1, $storage->blockingFetchUrls);
        self::assertStringEndsWith('/original/abc-123_x.jpg', $storage->blockingFetchUrls[0]);
    }

    /**
     * Caller consequence (the plan's "refused with logged skip"): a real
     * matcher scan with a poisoned TMDB poster URL logs the warning, keeps the
     * REMOTE url in the persisted metadata (best-effort contract), and never
     * touches the fetch seam.
     */
    public function test_matcherLogsSkipAndKeepsRemoteUrlForRefusedPosterPath(): void
    {
        $hostileUrl = 'https://image.tmdb.org/t/p/w500/evil?x.jpg';

        $storage = new TestableArtworkStorage($this->tmpDir);
        $storage->forceBlocking = true;
        $storage->scriptedBlockingResponses = [];

        $logged = [];
        $logger = $this->createMock(StructuredLogger::class);
        $logger->method('warning')->willReturnCallback(
            /** @param array<array-key, mixed> $context */
            static function (string|\Stringable $message, array $context = []) use (&$logged): void {
                $logged[] = ['message' => (string) $message, 'context' => $context];
            }
        );

        $items = $this->createMock(ItemRepository::class);
        $items->method('getByLibrary')->willReturnOnConsecutiveCalls(
            [['id' => 'm1', 'type' => 'movie', 'name' => 'The Matrix', 'metadata' => []]],
            []
        );

        $updates = [];
        $items->method('update')->willReturnCallback(
            static function (string $id, array $data) use (&$updates): void {
                $updates[$id] = is_array($data['metadata_json'] ?? null) ? $data['metadata_json'] : [];
            }
        );

        $resolver = $this->createMock(MovieMetadataResolver::class);
        $resolver->method('resolve')->willReturn([
            'external_ids' => ['tmdb' => '603'],
            'poster_url'   => $hostileUrl,
            'sources'      => ['tmdb'],
        ]);

        // Positional ctor mirrors ArtworkDownloadPolicyTest::runMovieMatch;
        // null policy = downloads enabled (shipped default).
        $matcher = new LibraryMetadataMatcher(
            $items,
            $resolver,
            null,
            $logger,
            null,
            null,
            null,
            null,
            null,
            null,
            $storage,
            false,
            null
        );
        $matcher->matchLibrary('lib-1');

        // The refusal was logged as a skip, not a crash — the scan completed.
        self::assertArrayHasKey('m1', $updates);
        $meta = $updates['m1'];
        self::assertSame(
            $hostileUrl,
            $meta['poster_url'] ?? null,
            'A refused download must leave the REMOTE provider url in place.'
        );

        $skipLogs = array_values(array_filter(
            $logged,
            static fn (array $row): bool => $row['message'] === 'Failed to cache artwork locally'
        ));
        self::assertCount(1, $skipLogs, 'The matcher must log-and-skip exactly once for the refused path.');
        self::assertStringContainsString(
            'Artwork provider path refused',
            is_string($skipLogs[0]['context']['error'] ?? null) ? $skipLogs[0]['context']['error'] : ''
        );

        // And the gate did its job: no fetch was ever attempted, no dir made.
        self::assertSame([], $storage->blockingFetchUrls);
        self::assertDirectoryDoesNotExist($this->tmpDir . '/m1');
    }

    /**
     * Generate valid JPEG bytes of the given dimensions via GD.
     *
     * @param int<1, max> $width
     * @param int<1, max> $height
     */
    private function makeJpegBytes(int $width, int $height): string
    {
        $img = imagecreatetruecolor($width, $height);
        self::assertNotFalse($img);
        $color = imagecolorallocate($img, 120, 80, 200);
        imagefilledrectangle($img, 0, 0, $width - 1, $height - 1, $color === false ? 0 : $color);

        ob_start();
        imagejpeg($img, null, 85);
        $bytes = ob_get_clean();
        unset($img); // PHP 8.5 wave: imagedestroy() is a no-op since 8.0, deprecated since 8.5

        self::assertIsString($bytes);
        self::assertNotSame('', $bytes);

        return $bytes;
    }

    private function removeDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $entries = scandir($dir);
        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($dir);
    }
}
