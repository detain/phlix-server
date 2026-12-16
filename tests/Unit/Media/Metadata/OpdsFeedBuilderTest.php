<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Metadata;

use PHPUnit\Framework\TestCase;
use Phlix\Media\Library\ItemRepository;
use Phlix\Media\Metadata\OpdsFeedBuilder;
use PHPUnit\Framework\Attributes\Test;

/**
 * Unit tests for OpdsFeedBuilder.
 *
 * @since 0.17.0
 */
class OpdsFeedBuilderTest extends TestCase
{
    private OpdsFeedBuilder $builder;
    private ItemRepository $itemRepo;

    #[\Override]
    protected function setUp(): void
    {
        $db = $this->createMock(\Workerman\MySQL\Connection::class);
        $this->itemRepo = new ItemRepository($db);
        $this->builder = new OpdsFeedBuilder($this->itemRepo, 'http://localhost:8080');
    }

    #[Test]
    public function testBuildRootFeedHasOpdsNamespace(): void
    {
        $xml = $this->builder->buildRootFeed();

        // Should be valid XML
        $this->assertNotEmpty($xml);

        // Should contain OPDS namespace
        $this->assertStringContainsString('xmlns:opds', $xml);
        $this->assertStringContainsString('opds-spec.org', $xml);

        // Should be an Atom feed
        $this->assertStringContainsString('<feed', $xml);
        $this->assertStringContainsString('xmlns', $xml);
    }

    #[Test]
    public function testBuildNavigationFeedContainsLinks(): void
    {
        $libraries = [
            ['id' => 'lib-1', 'name' => 'My Books', 'type' => 'book'],
            ['id' => 'lib-2', 'name' => 'Other Books', 'type' => 'book'],
        ];

        $xml = $this->builder->buildNavigationFeed($libraries);

        // Should be valid XML
        $this->assertNotEmpty($xml);

        // Should contain library links
        $this->assertStringContainsString('My Books', $xml);
        $this->assertStringContainsString('Other Books', $xml);

        // Should be a navigation feed
        $this->assertStringContainsString('kind=navigation', $xml);
    }

    #[Test]
    public function testNavigationFeedEscapesLibraryNameExactlyOnce(): void
    {
        $libraries = [
            ['id' => 'lib-amp', 'name' => 'Tom & Jerry', 'type' => 'book'],
        ];

        $xml = $this->builder->buildNavigationFeed($libraries);

        // Serialized feed carries the ampersand escaped ONCE by the DOM, never double.
        $this->assertStringContainsString('Tom &amp; Jerry', $xml);
        $this->assertStringNotContainsString('&amp;amp;', $xml);

        // DOM reparse round-trips to the exact input value.
        $reparse = new \DOMDocument();
        $this->assertNotFalse($reparse->loadXML($xml));
        $titles = $reparse->getElementsByTagName('title');
        // [0] is the feed title ("Phlix Libraries"); [1] is the library entry title.
        $this->assertSame('Tom & Jerry', $titles->item(1)?->textContent);

        $contents = $reparse->getElementsByTagName('content');
        $this->assertSame('Book library: Tom & Jerry', $contents->item(0)?->textContent);
    }

    #[Test]
    public function testEntryTitleAndSummaryEscapeSpecialCharactersOnce(): void
    {
        $book = [
            'id' => 'book-amp',
            'name' => 'Tom & Jerry',
            'type' => 'book',
            'path' => '/books/tom-and-jerry.epub',
            'metadata' => [
                'title' => 'Tom & Jerry',
                'author' => "Ana O'Brien & Sons",
            ],
        ];

        $dom = new \DOMDocument();
        $entry = $this->builder->buildEntry($book);
        $dom->appendChild($dom->importNode($entry, true));
        $xml = $dom->saveXML();
        $this->assertNotFalse($xml);

        // The DOM owns escaping: each special character is encoded once.
        $this->assertStringContainsString('Tom &amp; Jerry', $xml);
        $this->assertStringNotContainsString('&amp;amp;', $xml);

        // Reparse equals input for every text leg that previously double-escaped.
        // (libxml getElementsByTagName matches LOCAL names: dc:title -> 'title'.)
        $reparse = new \DOMDocument();
        $this->assertNotFalse($reparse->loadXML($xml));

        $dcTitles = $reparse->getElementsByTagName('title');
        $this->assertSame('Tom & Jerry', $dcTitles->item(0)?->textContent);

        $dcCreators = $reparse->getElementsByTagName('creator');
        $this->assertSame("Ana O'Brien & Sons", $dcCreators->item(0)?->textContent);

        $contents = $reparse->getElementsByTagName('content');
        $this->assertSame("Tom & Jerry by Ana O'Brien & Sons", $contents->item(0)?->textContent);
    }

    #[Test]
    public function testBuildAcquisitionFeedContainsEntries(): void
    {
        $libraryId = 'test-lib-123';

        // Mock the item repository to return some books
        $db = $this->createMock(\Workerman\MySQL\Connection::class);
        $db->method('query')
            ->willReturnCallback(function ($sql, $params) {
                if (strpos($sql, 'SELECT * FROM media_items WHERE library_id = ?') === 0) {
                    return [
                        [
                            'id' => 'book-1',
                            'library_id' => 'test-lib-123',
                            'name' => 'Test Book 1',
                            'type' => 'book',
                            'path' => '/books/test1.epub',
                            'metadata_json' => '{"title":"Test Book 1","author":"Author 1"}',
                        ],
                        [
                            'id' => 'book-2',
                            'library_id' => 'test-lib-123',
                            'name' => 'Test Book 2',
                            'type' => 'book',
                            'path' => '/books/test2.pdf',
                            'metadata_json' => '{"title":"Test Book 2","author":"Author 2"}',
                        ],
                    ];
                }
                return [];
            });

        $itemRepo = new ItemRepository($db);
        $builder = new OpdsFeedBuilder($itemRepo, 'http://localhost:8080');

        $xml = $builder->buildAcquisitionFeed($libraryId, 50, 0);

        // Should be valid XML
        $this->assertNotEmpty($xml);

        // Should contain entry elements
        $this->assertStringContainsString('<entry', $xml);

        // Should be an acquisition feed
        $this->assertStringContainsString('kind=acquisition', $xml);
    }

    #[Test]
    public function testBuildEntryHasRequiredFields(): void
    {
        $book = [
            'id' => 'book-123',
            'name' => 'Test Book',
            'type' => 'book',
            'path' => '/books/test.epub',
            'metadata' => [
                'title' => 'Test Book',
                'author' => 'Test Author',
                'publisher' => 'Test Publisher',
                'isbn' => '1234567890',
                'language' => 'en',
                'description' => 'A test book description.',
            ],
        ];

        $dom = new \DOMDocument();
        $entry = $this->builder->buildEntry($book);

        // Import the entry into the DOM
        $dom->appendChild($dom->importNode($entry, true));
        $xml = $dom->saveXML();
        $this->assertNotFalse($xml);

        // Should contain Dublin Core fields
        $this->assertStringContainsString('dc:title', $xml);
        $this->assertStringContainsString('dc:creator', $xml);

        // Should contain OPDS link with acquisition relation
        $this->assertStringContainsString('link', $xml);
    }

    #[Test]
    public function testBuildEntryHandlesMissingMetadata(): void
    {
        $book = [
            'id' => 'book-123',
            'name' => 'Test Book',
            'type' => 'book',
            'path' => '/books/test.epub',
            'metadata' => [],
        ];

        $dom = new \DOMDocument();
        $entry = $this->builder->buildEntry($book);

        // Should not throw, should handle gracefully
        $dom->appendChild($dom->importNode($entry, true));
        $xml = $dom->saveXML();
        $this->assertNotFalse($xml);

        // Should still have an entry
        $this->assertStringContainsString('<entry', $xml);

        // Should use name as fallback for title
        $this->assertStringContainsString('Test Book', $xml);
    }
}
