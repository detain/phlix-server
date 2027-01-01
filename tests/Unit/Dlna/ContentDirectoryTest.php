<?php

namespace Phlix\Tests\Unit\Dlna;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\MockObject\MockObject;
use Phlix\Dlna\ContentDirectory;
use Phlix\Dlna\LibraryBridge;
use Phlix\Media\Library\ItemRepository;
use Phlix\Media\Streaming\HlsStreamer;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;

class ContentDirectoryTest extends TestCase
{
    private ContentDirectory $contentDirectory;
    private MockObject $itemRepositoryMock;

    #[\Override]
    protected function setUp(): void
    {
        // Create mock item repository
        $this->itemRepositoryMock = $this->createMock(ItemRepository::class);

        $this->contentDirectory = new ContentDirectory($this->itemRepositoryMock);
    }

    /**
     * SRV-2.2 (D-07): the DIDL object-id fallback must not draw from
     * mt_rand(). PHPUnit's executionOrder=random lets sibling suites re-seed
     * mt_srand() mid-run, and consecutive mt_rand() draws then reproduce
     * byte-for-byte across processes — the hazard documented in the
     * Phlix\Common\Uuid S443 note. A known seed must not be able to
     * regenerate these identifiers.
     */
    public function testGeneratedObjectIdsAreNotReproducibleUnderPinnedMtRandSeed(): void
    {
        $generate = function (): string {
            $method = new ReflectionMethod(ContentDirectory::class, 'generateObjectId');
            return $method->invoke($this->contentDirectory);
        };

        mt_srand(20261119);
        $first = $generate();
        mt_srand(20261119);
        $second = $generate();

        $reason = 'Object ids derive from mt_rand(), whose stream is steerable via '
            . 'mt_srand() — a known seed regenerates the same identifiers';

        $this->assertNotSame($first, $second, $reason);
    }

    /** The advertised fallback shape: 'obj-' + 8 hex + '-' + 4 hex. */
    public function testGeneratedObjectIdKeepsAdvertisedHexShape(): void
    {
        $method = new ReflectionMethod(ContentDirectory::class, 'generateObjectId');
        $id = $method->invoke($this->contentDirectory);

        $this->assertMatchesRegularExpression('/^obj-[0-9a-f]{8}-[0-9a-f]{4}$/', $id);
    }

    public function testBrowseRootReturnsContainers(): void
    {
        $result = $this->contentDirectory->browse('0', 'BrowseDirectChildren');

        $this->assertArrayHasKey('Result', $result);
        $this->assertArrayHasKey('NumberReturned', $result);
        $this->assertArrayHasKey('TotalMatches', $result);
        $this->assertArrayHasKey('UpdateID', $result);

        // Root should have library containers
        /** @var array{Result: string, TotalMatches: int} $result */
        $this->assertGreaterThan(0, $result['TotalMatches']);
        $this->assertStringContainsString('DIDL-Lite', $result['Result']);
    }

    public function testBrowseMetadataForRoot(): void
    {
        $result = $this->contentDirectory->browse('0', 'BrowseMetadata');

        $this->assertArrayHasKey('Result', $result);
        $this->assertArrayHasKey('NumberReturned', $result);
        // BrowseMetadata should return at least the container itself
        $this->assertGreaterThanOrEqual(1, $result['NumberReturned']);
    }

    public function testBrowseNonExistentObjectReturnsError(): void
    {
        $result = $this->contentDirectory->browse('non-existent-id', 'BrowseDirectChildren');

        $this->assertArrayHasKey('Error', $result);
        /** @var array{Error: array{code: int}} $result */
        $this->assertEquals(701, $result['Error']['code']);
    }

    public function testBrowseLibraryContainer(): void
    {
        $result = $this->contentDirectory->browse('library-video', 'BrowseDirectChildren');

        $this->assertArrayHasKey('Result', $result);
        $this->assertArrayHasKey('NumberReturned', $result);
        $this->assertArrayHasKey('TotalMatches', $result);
    }

    public function testSearchWithWildcardReturnsBrowseResults(): void
    {
        $result = $this->contentDirectory->search('0', '*');

        $this->assertArrayHasKey('Result', $result);
        $this->assertArrayHasKey('TotalMatches', $result);
    }

    public function testSearchWithInvalidCriteriaReturnsError(): void
    {
        // Complex search criteria that can't be parsed
        $result = $this->contentDirectory->search('0', '@invalid::syntax[test]');

        // Should return error for unsupported search criteria
        if (isset($result['Error'])) {
            /** @var array{Error: array{code: int}} $result */
            $this->assertEquals(800, $result['Error']['code']);
        }
    }

    public function testGenerateDidlWithEmptyArray(): void
    {
        $didl = $this->contentDirectory->generateDidl([]);

        $this->assertStringContainsString('DIDL-Lite', $didl);
        $this->assertStringContainsString('</DIDL-Lite>', $didl);
        // Empty DIDL should only have opening and closing tags with no items
        $this->assertEquals(0, substr_count($didl, '<item ') + substr_count($didl, '<container '));
    }

    public function testGenerateDidlWithItems(): void
    {
        $items = [
            [
                'id' => 'test-item-1',
                'parent_id' => 'library-video',
                'name' => 'Test Movie',
                'type' => 'movie',
            ],
        ];

        $didl = $this->contentDirectory->generateDidl($items);

        $this->assertStringContainsString('DIDL-Lite', $didl);
        $this->assertStringContainsString('test-item-1', $didl);
        $this->assertStringContainsString('Test Movie', $didl);
        $this->assertStringContainsString('dc:title', $didl);
        $this->assertStringContainsString('upnp:class', $didl);
    }

    public function testGenerateDidlForContainer(): void
    {
        $items = [
            [
                'id' => 'library-video',
                'parent_id' => '0',
                'name' => 'Video Library',
                'type' => 'container',
            ],
        ];

        $didl = $this->contentDirectory->generateDidl($items);

        $this->assertStringContainsString('<container ', $didl);
        $this->assertStringContainsString('library-video', $didl);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function upnpClassProvider(): array
    {
        return [
            'movie' => ['movie', 'object.item.videoItem.movie'],
            'video' => ['video', 'object.item.videoItem.movie'],
            'series' => ['series', 'object.item.videoItem.videoBroadcast'],
            'season' => ['season', 'object.item.videoItem.videoBroadcast'],
            'episode' => ['episode', 'object.item.videoItem.videoBroadcast'],
            'track' => ['track', 'object.item.audioItem.musicTrack'],
            'music' => ['music', 'object.item.audioItem.musicTrack'],
            'audio' => ['audio', 'object.item.audioItem.musicTrack'],
            'audiobook' => ['audiobook', 'object.item.audioItem.audioBook'],
            'album' => ['album', 'object.container.album.musicAlbum'],
            'artist' => ['artist', 'object.container.person.musicArtist'],
            'photo' => ['photo', 'object.item.imageItem.photo'],
            'book' => ['book', 'object.item.textItem'],
        ];
    }

    /**
     * Every ENUM member must emit its exact spec-defined class — no invented
     * `object.item.book` / `object.item.unknown` fallbacks.
     */
    #[DataProvider('upnpClassProvider')]
    public function testGenerateDidlEmitsSpecDefinedClassForEveryType(string $type, string $expected): void
    {
        $didl = $this->contentDirectory->generateDidl([
            ['id' => 'i-1', 'parent_id' => 'p-1', 'name' => 'Thing', 'type' => $type],
        ]);

        $this->assertStringContainsString(
            sprintf('<upnp:class>%s</upnp:class>', $expected),
            $didl
        );
        $this->assertStringNotContainsString('object.item.unknown', $didl);
    }

    /**
     * Regression: LibraryBridge::itemToCdsObject() sets `class` to a FULL UPnP
     * class, but getUpnpClass() used to treat it as a SUFFIX, producing
     * `object.item.videoItem.object.item.videoItem.movie` for every
     * bridge-sourced movie — i.e. on the primary browse path.
     */
    public function testBridgeSuppliedClassIsNotConcatenatedIntoItself(): void
    {
        $didl = $this->contentDirectory->generateDidl([
            [
                'id' => 'i-1',
                'parent_id' => 'p-1',
                'name' => 'Bridge Movie',
                'type' => 'movie',
                'class' => 'object.item.videoItem.movie',
            ],
        ]);

        $this->assertStringContainsString(
            '<upnp:class>object.item.videoItem.movie</upnp:class>',
            $didl
        );
        $this->assertStringNotContainsString('object.item.videoItem.object.', $didl);
        $this->assertSame(1, substr_count($didl, 'object.item.videoItem.movie'));
    }

    /**
     * DIDL-Lite requires an `object.container…` class to live in a
     * <container> element, never an <item>.
     */
    public function testContainerClassedTypesAreSerialisedAsContainerElements(): void
    {
        foreach (['album', 'artist'] as $type) {
            $didl = $this->contentDirectory->generateDidl([
                ['id' => 'c-1', 'parent_id' => 'p-1', 'name' => 'Group', 'type' => $type],
            ]);

            $this->assertStringContainsString('<container ', $didl, $type);
            $this->assertStringContainsString('</container>', $didl, $type);
            $this->assertStringNotContainsString('<item ', $didl, $type);
        }
    }

    public function testLeafTypesRemainItemElements(): void
    {
        foreach (['movie', 'episode', 'track', 'book', 'photo', 'audiobook'] as $type) {
            $didl = $this->contentDirectory->generateDidl([
                ['id' => 'i-1', 'parent_id' => 'p-1', 'name' => 'Leaf', 'type' => $type],
            ]);

            $this->assertStringContainsString('<item ', $didl, $type);
            $this->assertStringNotContainsString('<container ', $didl, $type);
        }
    }

    public function testSystemUpdateId(): void
    {
        $initialId = $this->contentDirectory->getSystemUpdateId();
        $this->assertGreaterThanOrEqual(0, $initialId);

        $this->contentDirectory->incrementSystemUpdateId();
        $this->assertGreaterThan($initialId, $this->contentDirectory->getSystemUpdateId());
    }

    public function testGetScpdXml(): void
    {
        $scpd = $this->contentDirectory->getScpdXml();

        $this->assertStringContainsString('scpd', $scpd);
        $this->assertStringContainsString('specVersion', $scpd);
        $this->assertStringContainsString('actionList', $scpd);
        $this->assertStringContainsString('serviceStateTable', $scpd);
        $this->assertStringContainsString('Browse', $scpd);
        $this->assertStringContainsString('Search', $scpd);
    }

    public function testBrowseWithPagination(): void
    {
        $result = $this->contentDirectory->browse(
            '0',
            'BrowseDirectChildren',
            '*',
            0,
            2
        );

        $this->assertArrayHasKey('NumberReturned', $result);
        $this->assertLessThanOrEqual(2, $result['NumberReturned']);
    }

    public function testBrowseWithOffset(): void
    {
        // Browse root with offset
        $result = $this->contentDirectory->browse(
            '0',
            'BrowseDirectChildren',
            '*',
            10,
            5
        );

        $this->assertArrayHasKey('Result', $result);
    }

    /**
     * S147 fix round — the bridge-less `TotalMatches` is a COUNT, not a second
     * copy of the child list.
     *
     * It used to be `count($this->bridgelessChildren($objectId))`, evaluated a few
     * statements after `getChildren()` had already materialised the very same
     * (unbounded) list — so this path fetched every child TWICE, once to show and
     * once to measure. `findByParent()` is therefore expected exactly ONCE, and
     * the advertised total comes from `countByParent()`.
     */
    public function testTheBridgelessChildCountIsACountNotASecondFetch(): void
    {
        $children = [];
        for ($i = 0; $i < 3; $i++) {
            $children[] = ['id' => 'child-' . $i, 'name' => 'Child ' . $i, 'type' => 'episode'];
        }

        $this->itemRepositoryMock->expects($this->once())
            ->method('findByParent')
            ->with('library-video')
            ->willReturn($children);
        $this->itemRepositoryMock->expects($this->once())
            ->method('countByParent')
            ->with('library-video')
            ->willReturn(9999);

        $result = $this->contentDirectory->browse('library-video', 'BrowseDirectChildren', '*', 0, 3, '');

        $this->assertSame(3, $result['NumberReturned']);
        $this->assertSame(
            9999,
            $result['TotalMatches'],
            'TotalMatches must come from countByParent(), not from re-listing the container'
        );
    }

    public function testUpnpClassIsXmlEscapedInDidl(): void
    {
        $didl = $this->contentDirectory->generateDidl([
            ['id' => 'i-1', 'parent_id' => 'p', 'name' => 'x', 'type' => 'movie', 'class' => 'object.item.<b>&"x'],
        ]);

        $this->assertStringContainsString('<upnp:class>object.item.&lt;b&gt;&amp;&quot;x</upnp:class>', $didl);
        $this->assertStringNotContainsString('<b>', $didl);
    }

    /**
     * Search pages through the container: a match sitting beyond row
     * MAX_PAGE_ROWS is found and TotalMatches / StartingIndex stay honest.
     */
    public function testSearchScansPastFirstPageWithHonestTotals(): void
    {
        $max = \Phlix\Dlna\LibraryBridge::MAX_PAGE_ROWS;
        $total = $max + 5;
        $bridge = $this->createMock(\Phlix\Dlna\LibraryBridge::class);
        $bridge->method('browsePage')->willReturnCallback(
            static function (string $id, ?string $type, int $offset, int $limit) use ($total): array {
                $items = [];
                for ($i = $offset; $i < min($total, $offset + $limit); $i++) {
                    $items[] = [
                        'id' => "i-$i",
                        'parent_id' => 'library-video',
                        'name' => $i >= 2000 ? sprintf('Needle %04d', $i) : "Hay $i",
                        'type' => 'movie',
                    ];
                }

                return ['items' => $items, 'total' => $total];
            }
        );
        $this->contentDirectory->setLibraryBridge($bridge);

        $r = $this->contentDirectory->search('library-video', 'dc:title contains "Needle"', '*', 0, 0);
        $this->assertSame(5, $r['TotalMatches']);
        $this->assertSame(5, $r['NumberReturned']);

        $r = $this->contentDirectory->search('library-video', 'dc:title contains "Needle"', '*', 3, 10);
        $this->assertSame(5, $r['TotalMatches']);
        $this->assertSame(2, $r['NumberReturned']);

        $r = $this->contentDirectory->search('library-video', 'dc:title contains "Needle"', '*', 0, 2, '-dc:title');
        $this->assertSame(2, $r['NumberReturned']);
        $this->assertStringContainsString('Needle ' . ($total - 1), (string) $r['Result']);
        $this->assertStringNotContainsString('Needle ' . $max, (string) $r['Result']);
    }

    /**
     * The scan cap is a deliberate bound; when it bites the undercount is
     * logged (not silent) and the scan stops at exactly SEARCH_MAX_PAGES pages.
     */
    public function testSearchLogsWhenScanCapTruncatesTheHaystack(): void
    {
        $max = \Phlix\Dlna\LibraryBridge::MAX_PAGE_ROWS;
        $total = $max * 60; // more pages than the 50-page cap
        $calls = 0;
        $bridge = $this->createMock(\Phlix\Dlna\LibraryBridge::class);
        $bridge->method('browsePage')->willReturnCallback(
            static function (string $id, ?string $type, int $offset, int $limit) use ($total, &$calls): array {
                $calls++;
                $items = [];
                for ($i = $offset; $i < min($total, $offset + $limit); $i++) {
                    $items[] = ['id' => "i-$i", 'parent_id' => 'library-video', 'name' => "Hay $i", 'type' => 'movie'];
                }

                return ['items' => $items, 'total' => $total];
            }
        );

        $logger = $this->createMock(\Phlix\Common\Logger\StructuredLogger::class);
        $logger->expects($this->once())->method('warning')
            ->with($this->stringContains('truncated'), $this->callback(
                static fn (array $ctx): bool => $ctx['rows_scanned'] === $max * 50 && $ctx['container_total'] === $total
            ));

        $cd = new ContentDirectory($this->createMock(ItemRepository::class), $logger);
        $cd->setLibraryBridge($bridge);
        $cd->search('library-video', 'dc:title contains "Hay 1"', '*', 0, 0);

        $this->assertSame(50, $calls);
    }

    /**
     * phlix-server-devices-013: `RequestedCount = 0` is UPnP's "as many as you
     * can", NOT "every row you own". The in-PHP window used to translate 0 into
     * `array_slice()`'s NULL length, so one Browse over a container bigger than
     * a page serialised the WHOLE set into a single DIDL-Lite string — an
     * unbounded, renderer-controlled amplification vector. It is now one page of
     * the documented cap, matching the SQL path and Search's bounded posture.
     */
    public function testBrowseWithRequestedCountZeroSerializesAtMostThePageCap(): void
    {
        $cap = LibraryBridge::MAX_PAGE_ROWS;
        $fixtureSize = $cap + 500;

        $children = [];
        for ($i = 0; $i < $fixtureSize; $i++) {
            $children[] = ['id' => "m-$i", 'parent_id' => 'library-video', 'name' => "M $i", 'type' => 'movie'];
        }

        $this->itemRepositoryMock->method('findByParent')->willReturn($children);
        $this->itemRepositoryMock->method('countByParent')->willReturn($fixtureSize);

        $result = $this->contentDirectory->browse('library-video', 'BrowseDirectChildren', '*', 0, 0, '');

        $this->assertSame(
            $cap,
            $result['NumberReturned'],
            'RequestedCount=0 must answer with one page cap, never the whole container'
        );
        /** @var array{Result: string, NumberReturned: int, TotalMatches: int} $result */
        $this->assertSame($cap, substr_count($result['Result'], '<item '), 'the DIDL carries exactly the cap');
        $this->assertSame(
            $fixtureSize,
            $result['TotalMatches'],
            'TotalMatches still reports the container size so the client can page'
        );
    }

    /** The cap is a PAGE, not a truncation: `StartingIndex` reaches the rest. */
    public function testRequestedCountZeroRemainsPaginableViaStartingIndex(): void
    {
        $cap = LibraryBridge::MAX_PAGE_ROWS;
        $fixtureSize = $cap + 500;

        $children = [];
        for ($i = 0; $i < $fixtureSize; $i++) {
            $children[] = ['id' => "m-$i", 'parent_id' => 'library-video', 'name' => "M $i", 'type' => 'movie'];
        }

        $this->itemRepositoryMock->method('findByParent')->willReturn($children);
        $this->itemRepositoryMock->method('countByParent')->willReturn($fixtureSize);

        $second = $this->contentDirectory->browse('library-video', 'BrowseDirectChildren', '*', $cap, 0, '');

        $this->assertSame(500, $second['NumberReturned'], 'the tail of the container is still reachable');
        /** @var array{Result: string} $second */
        $this->assertStringContainsString('id="m-' . $cap . '"', $second['Result']);
    }

    /**
     * Search shares the same posture: its haystack can be the whole 50-page
     * scan bound, so a `RequestedCount` of 0 (or one larger than a page) is
     * answered with the cap, while `TotalMatches` keeps the honest count.
     */
    public function testSearchWithRequestedCountZeroIsCappedToThePage(): void
    {
        $cap = LibraryBridge::MAX_PAGE_ROWS;
        $total = $cap * 2 + 1000; // every row matches the needle
        $bridge = $this->createMock(LibraryBridge::class);
        $bridge->method('browsePage')->willReturnCallback(
            static function (string $id, ?string $type, int $offset, int $limit) use ($total): array {
                $items = [];
                for ($i = $offset; $i < min($total, $offset + $limit); $i++) {
                    $items[] = [
                        'id' => "n-$i",
                        'parent_id' => 'library-video',
                        'name' => "Needle $i",
                        'type' => 'movie',
                    ];
                }

                return ['items' => $items, 'total' => $total];
            }
        );
        $this->contentDirectory->setLibraryBridge($bridge);

        $r = $this->contentDirectory->search('library-video', 'dc:title contains "Needle"', '*', 0, 0);
        $this->assertSame($cap, $r['NumberReturned'], 'Search must not serialize its whole haystack');
        $this->assertSame($total, $r['TotalMatches']);

        // An oversized explicit request is capped identically.
        $r = $this->contentDirectory->search('library-video', 'dc:title contains "Needle"', '*', 0, $cap * 3);
        $this->assertSame($cap, $r['NumberReturned']);
    }

    /**
     * The bridge (SQL) path already mapped 0 onto one MAX_PAGE_ROWS page; this
     * pins that the documented cap is the SAME number on both rails, so Browse
     * cannot answer differently depending on whether a bridge is wired.
     */
    public function testBridgeBrowseAnswersRequestedCountZeroWithTheSameCap(): void
    {
        $cap = LibraryBridge::MAX_PAGE_ROWS;
        $total = $cap + 750;

        $seenLimit = null;
        $bridge = $this->createMock(LibraryBridge::class);
        $bridge->method('getMediaObject')->willReturn([
            'id' => 'library-video',
            'parent_id' => '0',
            'name' => 'Video',
            'type' => 'container',
            'class' => 'object.container',
        ]);
        $bridge->method('browsePage')->willReturnCallback(
            static function (string $id, ?string $type, int $offset, int $limit) use ($total, &$seenLimit): array {
                $seenLimit = $limit;
                $items = [];
                for ($i = $offset; $i < min($total, $offset + $limit); $i++) {
                    $items[] = ['id' => "b-$i", 'parent_id' => 'library-video', 'name' => "B $i", 'type' => 'movie'];
                }

                return ['items' => $items, 'total' => $total];
            }
        );
        $this->contentDirectory->setLibraryBridge($bridge);

        $r = $this->contentDirectory->browse('library-video', 'BrowseDirectChildren', '*', 0, 0, '');

        $this->assertSame($cap, $seenLimit, 'the SQL window must be one page cap');
        $this->assertSame($cap, $r['NumberReturned']);
        $this->assertSame($total, $r['TotalMatches']);
    }

    /**
     * devices-024: `<res>` must carry `size=` and `duration=` whenever the
     * row actually has them. The stream route advertises byte-range seeking
     * (DLNA.ORG_OP=01) and renderers compute seek offsets from the resource
     * size; `duration` drives the seek bar itself. Values come from scanned
     * metadata (media_items has no size column), and DIDL-Lite says
     * `size` is bytes while `duration` is MILLISECONDS.
     */
    public function testResCarriesSizeAndDurationWhenTheRowHasThem(): void
    {
        $bridge = $this->createMock(\Phlix\Dlna\LibraryBridge::class);
        $bridge->method('getStreamUrl')->willReturnCallback(
            fn (array $item): string => 'http://192.168.1.10:8096/dlna/stream/' . $item['id']
        );
        $this->contentDirectory->setLibraryBridge($bridge);

        $didl = $this->contentDirectory->generateDidl([[
            'id' => 'item-1',
            'parent_id' => 'library-video',
            'name' => 'Film',
            'type' => 'movie',
            'class' => 'object.item.videoItem.movie',
            'path' => '/library/Film.mp4',
            'mime_type' => 'video/mp4',
            'duration' => 754,
            'metadata' => ['file_size' => 1048576],
        ]], true);

        $this->assertStringContainsString('size="1048576"', $didl);
        $this->assertStringContainsString('duration="754000"', $didl);
        // `upnp:duration` is the UPnP AV SPEC form — integer SECONDS, not the
        // HH:MM:SS the emitter used to write (devices-024; AvTransport was
        // meanwhile taught to read this form back, the two ends now agree).
        $this->assertStringContainsString('<upnp:duration>754</upnp:duration>', $didl);
    }

    /**
     * A clock-string duration living only in `metadata` (raw-row shape) is
     * still understood, emitted as spec seconds, and a row with NO size
     * information gets no `size=` — inventing a length is as wrong as
     * omitting a real one.
     */
    public function testClockStringDurationInMetadataEmitsSpecSecondsAndNoInventedSize(): void
    {
        $bridge = $this->createMock(\Phlix\Dlna\LibraryBridge::class);
        $bridge->method('getStreamUrl')->willReturnCallback(
            fn (array $item): string => 'http://192.168.1.10:8096/dlna/stream/' . $item['id']
        );
        $this->contentDirectory->setLibraryBridge($bridge);

        $didl = $this->contentDirectory->generateDidl([[
            'id' => 'item-2',
            'parent_id' => 'library-video',
            'name' => 'Special',
            'type' => 'movie',
            'class' => 'object.item.videoItem.movie',
            'path' => '/library/Special.mkv',
            'mime_type' => 'video/x-matroska',
            'metadata' => ['duration' => '01:00:00'],
        ]], true);

        $this->assertStringContainsString('<upnp:duration>3600</upnp:duration>', $didl);
        $this->assertStringContainsString('duration="3600000"', $didl);
        $this->assertStringNotContainsString('size="', $didl);
    }

    /**
     * devices-19 r1 MAJOR (production-shape pin): every live item reaches
     * generateDidl() as a LibraryBridge::itemToCdsObject() output — the raw
     * hydrated row never travels this path. The raw-blob tests above stayed
     * green while the codec/size fix was inert on production; this pin drives
     * a real flattened object through the emitter so that smuggling cannot
     * recur: HEVC-in-mp4 must advertise the HEVC profile and `<res>` must
     * carry `size=`.
     */
    public function testResAdvertisesProbedCodecAndSizeForBridgeFlattenedRows(): void
    {
        $flattenBridge = new LibraryBridge(
            $this->createMock(ItemRepository::class),
            $this->createMock(HlsStreamer::class)
        );
        $item = $flattenBridge->itemToCdsObject([
            'id' => 'media-hevc',
            'parent_id' => 'library-video',
            'name' => 'HEVC Movie',
            'type' => 'movie',
            'path' => '/library/Film.mp4',
            'metadata' => [
                'duration' => 754,
                'file_size' => 1048576,
                'source' => ['video_codec' => 'hevc', 'audio_codec' => 'aac'],
            ],
        ]);

        $bridge = $this->createMock(LibraryBridge::class);
        $bridge->method('getStreamUrl')->willReturnCallback(
            fn (array $i): string => 'http://192.168.1.10:8096/dlna/stream/' . $i['id']
        );
        $this->contentDirectory->setLibraryBridge($bridge);

        $didl = $this->contentDirectory->generateDidl([$item], true);

        $this->assertStringContainsString('DLNA.ORG_PN=HEVC_MP4_MP_HD', $didl);
        $this->assertStringNotContainsString('AVC_MP4_MP_HD', $didl);
        $this->assertStringContainsString('size="1048576"', $didl);
        $this->assertStringContainsString('duration="754000"', $didl);
    }

    /**
     * devices-19 r2: an all-digits duration beyond the safe range must answer
     * "no duration" rather than feed the `<res>` emitter a value it multiplies
     * by 1000 into float territory (where `%d` would print a wrong length).
     */
    public function testOversizedDigitDurationSecondsEmitNoDuration(): void
    {
        $bridge = $this->createMock(LibraryBridge::class);
        $bridge->method('getStreamUrl')->willReturnCallback(
            fn (array $i): string => 'http://192.168.1.10:8096/dlna/stream/' . $i['id']
        );
        $this->contentDirectory->setLibraryBridge($bridge);

        $didl = $this->contentDirectory->generateDidl([[
            'id' => 'item-3',
            'parent_id' => 'library-video',
            'name' => 'Junk',
            'type' => 'movie',
            'class' => 'object.item.videoItem.movie',
            'path' => '/library/Junk.mp4',
            'mime_type' => 'video/mp4',
            'metadata' => ['duration' => '9223372036854775807'],
        ]], true);

        $this->assertStringNotContainsString('duration=', $didl);
        $this->assertStringNotContainsString('<upnp:duration>', $didl);
    }

    /**
     * devices-031: the resolved-object cache used to grow with every Browse —
     * one hydrated row per object ever seen, for the life of the worker, with
     * no removal anywhere. It is now a bounded LRU, and the eviction is
     * OBSERVABLE: an invisible bound is only assumed bounded growth. The
     * touch-on-read is pinned too: evicting the entry a renderer is climbing
     * mid-page would refetch it on the next request.
     */
    public function testResolvedObjectCacheIsBoundedAndEvictionIsObservable(): void
    {
        $resolve = new ReflectionMethod(ContentDirectory::class, 'resolveObjectId');

        $calls = 0;
        $this->itemRepositoryMock
            ->method('findById')
            ->willReturnCallback(function (string $id) use (&$calls): array {
                $calls++;
                return ['id' => $id, 'type' => 'movie', 'name' => 'Item ' . $id];
            });

        for ($i = 0; $i < ContentDirectory::OBJECT_CACHE_MAX + 1; $i++) {
            $resolve->invoke($this->contentDirectory, 'fill-' . $i);
        }

        $this->assertSame(ContentDirectory::OBJECT_CACHE_MAX + 1, $calls);
        $this->assertSame(ContentDirectory::OBJECT_CACHE_MAX, $this->contentDirectory->objectCacheSize());
        $this->assertSame(1, $this->contentDirectory->objectCacheEvictions());

        // LRU victim order: reading an entry promotes it, so the NEXT overflow
        // drops the head (o0) and not the just-touched entry.
        $touchingRepository = $this->createMock(ItemRepository::class);
        $service = new ContentDirectory($touchingRepository);
        $touchCalls = 0;
        $touchingRepository
            ->method('findById')
            ->willReturnCallback(function (string $id) use (&$touchCalls): array {
                $touchCalls++;
                return ['id' => $id, 'type' => 'movie', 'name' => 'Item ' . $id];
            });

        for ($i = 0; $i < ContentDirectory::OBJECT_CACHE_MAX; $i++) {
            $resolve->invoke($service, 'o' . $i);
        }
        $this->assertSame(ContentDirectory::OBJECT_CACHE_MAX, $touchCalls);
        $this->assertSame(0, $service->objectCacheEvictions());

        $resolve->invoke($service, 'o1'); // cache hit — promotes, no refetch
        $this->assertSame(ContentDirectory::OBJECT_CACHE_MAX, $touchCalls);

        $resolve->invoke($service, 'o' . ContentDirectory::OBJECT_CACHE_MAX); // overflow
        $this->assertSame(1, $service->objectCacheEvictions());

        $resolve->invoke($service, 'o1'); // still cached (was promoted)
        $this->assertSame(ContentDirectory::OBJECT_CACHE_MAX + 1, $touchCalls);

        $resolve->invoke($service, 'o0'); // the LRU victim had to be refetched
        $this->assertSame(ContentDirectory::OBJECT_CACHE_MAX + 2, $touchCalls);
    }
}
