<?php

/**
 * Phlix media server component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\WebPortal;

use Phlix\Auth\AuthManager;
use Phlix\Media\Library\ItemRepository;
use Phlix\Media\Library\LibraryManager;
use Phlix\Media\Markers\MarkerService;
use Phlix\Media\Markers\PlaybackMarkerService;
use Phlix\Server\Http\Request;
use Phlix\Server\WebPortal\WebPortalRouter;
use Phlix\Session\PlaybackController;
use Phlix\Session\SessionManager;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

/**
 * S-server-once-34 — behavior coverage for the two people browse rails
 * (cures the audit-G071 family: S-server-once-34, 34b, 34bb, 34c, 34cb, 34d).
 *
 * The carriers (7625cef6 + the r1 cure ae9e0415 + the scratch-schema cure
 * a984fdcbe) shipped the derived cast index (migration 141), the browse rail
 * GET /api/v1/people and the filmography rail GET /api/v1/people/{id}/items,
 * and the 141 RealDb suite proves the TABLE — but nothing on this repo proved
 * the RAIRS: no test asserted the {people,total,limit,offset} envelope, the
 * pagination defaults/passthrough, the key-grammar 400 that must precede any
 * lookup, or the person-key threading into the filtered query. These are the
 * handler-level behavior tests the audit names as the single cure for the
 * entire family.
 *
 * Auth posture (pinned here as observable shape, registered where it belongs):
 * both rails ride the [$auth] route group (WebPortalRouter.php :342-343, also
 * pinned structurally by WebPortalRouterWirePathGuardTest), so the harness
 * invokes the public handlers with the Request double the authenticated
 * pipeline would hand them. The cast index is GLOBAL (distinctPeople carries
 * no per-user predicate) — the pin below locks that SQL shape in so a future
 * per-user scoping change is a disclosed wire decision, not a silent edit.
 *
 * The router is built with the same seven required constructor mocks the S73
 * photo-rail suite uses, minus the optional seams: with no profile manager
 * wired, the rating gate and the parent-subtree block are strict no-ops
 * (their documented unwired postures), which keeps every pin here on the
 * rails' OWN behavior.
 */
final class WebPortalRouterPeopleRailsTest extends TestCase
{
    private const HEX40 = 'ba7816bf8f01cfea414140de5dae2223b00361a3'; // 40 hex chars

    /**
     * @param array<string, mixed> $query
     */
    private function request(array $query = []): Request
    {
        $request = $this->createMock(Request::class);
        $request->method('queryString')
            ->willReturnCallback(static fn (string $key): ?string => isset($query[$key])
                ? (string) $query[$key]
                : null);

        return $request;
    }

    /**
     * @return ItemRepository&\PHPUnit\Framework\MockObject\MockObject
     */
    private function itemRepository()
    {
        return $this->createMock(ItemRepository::class);
    }

    private function router(ItemRepository $items): WebPortalRouter
    {
        return new WebPortalRouter(
            $this->createMock(LibraryManager::class),
            $items,
            $this->createMock(SessionManager::class),
            $this->createMock(PlaybackController::class),
            $this->createMock(AuthManager::class),
            $this->createMock(PlaybackMarkerService::class),
            $this->createMock(MarkerService::class),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function body(object $response): array
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode((string) $response->body, true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }

    public function test_people_rail_envelope_is_people_total_limit_offset_in_order(): void
    {
        $items = $this->itemRepository();
        $items->expects($this->once())
            ->method('distinctPeople')
            ->with(50, 0)
            ->willReturn([
                'items' => [['id' => '77', 'name' => 'Adacast', 'item_count' => 3]],
                'total' => 1,
                'limit' => 50,
                'offset' => 0,
            ]);

        $response = $this->router($items)->getPeople($this->request(), []);

        $body = $this->body($response);
        $this->assertSame(['people', 'total', 'limit', 'offset'], array_keys($body));
        $this->assertSame([['id' => '77', 'name' => 'Adacast', 'item_count' => 3]], $body['people']);
        $this->assertSame(1, $body['total']);
        $this->assertSame(50, $body['limit']);
        $this->assertSame(0, $body['offset']);
    }

    public function test_people_rail_passes_numeric_pagination_to_the_repository(): void
    {
        $items = $this->itemRepository();
        $items->expects($this->once())
            ->method('distinctPeople')
            ->with(5, 10)
            ->willReturn(['items' => [], 'total' => 0, 'limit' => 5, 'offset' => 10]);

        $response = $this->router($items)
            ->getPeople($this->request(['limit' => '5', 'offset' => '10']), []);

        $this->assertSame(200, $response->statusCode);
        $body = $this->body($response);
        $this->assertSame(5, $body['limit']);
        $this->assertSame(10, $body['offset']);
    }

    public function test_people_rail_falls_back_to_default_pagination_on_non_numeric_query(): void
    {
        $items = $this->itemRepository();
        $items->expects($this->once())
            ->method('distinctPeople')
            ->with(50, 0)
            ->willReturn(['items' => [], 'total' => 0, 'limit' => 50, 'offset' => 0]);

        $response = $this->router($items)
            ->getPeople($this->request(['limit' => 'abc', 'offset' => '']), []);

        $this->assertSame(200, $response->statusCode);
    }

    public function test_items_rail_rejects_malformed_person_keys_with_400_before_any_lookup(): void
    {
        $items = $this->itemRepository();
        $items->expects($this->never())->method('query');

        $invalidKeys = [
            'empty' => '',
            'thirteen digits' => '7777777777777',
            'uppercase hex' => strtoupper(self::HEX40),
            'forty-one hex' => self::HEX40 . 'a',
            'word' => 'gnarly',
            'hex with sign' => '-77',
            'decimal point' => '7.7',
        ];

        foreach ($invalidKeys as $label => $key) {
            $response = $this->router($items)->getPersonItems($this->request(), ['id' => $key]);
            $this->assertSame(400, $response->statusCode, $label);
            $this->assertSame(
                ['error' => 'Invalid person ID'],
                $this->body($response),
                $label . ': the 400 body is the half-envelope with no invented code'
            );
        }
    }

    public function test_items_rail_threads_valid_person_keys_into_the_filtered_query(): void
    {
        $validKeys = ['77', self::HEX40];

        foreach ($validKeys as $key) {
            $capturedParams = null;
            $capturedLibrary = null;

            $items = $this->itemRepository();
            $items->expects($this->once())
                ->method('query')
                ->willReturnCallback(
                    /** @param array<string, mixed> $params */
                    function (array $params, ?string $libraryId) use (&$capturedParams, &$capturedLibrary): array {
                        $capturedParams = $params;
                        $capturedLibrary = $libraryId;

                        return ['items' => [], 'total' => 0, 'limit' => 50, 'offset' => 0];
                    }
                );

            $response = $this->router($items)->getPersonItems($this->request(), ['id' => $key]);

            $this->assertSame(200, $response->statusCode);
            $this->assertIsArray($capturedParams);
            $this->assertSame($key, $capturedParams['person'] ?? null, 'the claim threads as `person`');
            $this->assertNull($capturedLibrary, 'no libraryId query means the null library scope');

            $body = $this->body($response);
            $this->assertSame(['items', 'total', 'limit', 'offset'], array_keys($body));
        }
    }

    public function test_items_rail_carries_the_library_scope_query_parameter(): void
    {
        $capturedLibrary = null;

        $items = $this->itemRepository();
        $items->expects($this->once())
            ->method('query')
            ->willReturnCallback(
                /** @param array<string, mixed> $params */
                function (array $params, ?string $libraryId) use (&$capturedLibrary): array {
                    $capturedLibrary = $libraryId;

                    return ['items' => [], 'total' => 0, 'limit' => 50, 'offset' => 0];
                }
            );

        $response = $this->router($items)
            ->getPersonItems($this->request(['libraryId' => '3']), ['id' => '77']);

        $this->assertSame(200, $response->statusCode);
        $this->assertSame('3', $capturedLibrary);
    }

    // ── ItemRepository::distinctPeople — the rail's own SQL contract ──────

    /**
     * The cast index is GLOBAL: the count statement carries no per-user
     * predicate, and the page statement orders deterministically by name then
     * key. A future per-user scoping change must rotate THIS pin deliberately.
     *
     * The $calls ledger is filled by REFERENCE parameter: an `&$calls` entry
     * inside a returned array (the shape this first had) copies at that
     * moment when the caller destructures it, leaving the recorded SQL
     * invisible at assert time.
     *
     * @param list<array<string, mixed>>                    $pageRows
     * @param list<array{sql: string, params: list<mixed>}> $calls
     */
    private function recordingDb(array $pageRows, int $total, array &$calls): Connection
    {
        $calls = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')
            ->willReturnCallback(
                /** @param list<mixed>|null $params */
                static function (string $sql, ?array $params = []) use (&$calls, $pageRows, $total) {
                    $calls[] = ['sql' => $sql, 'params' => $params ?? []];
                    if (str_contains($sql, 'COUNT(DISTINCT person_key)')) {
                        return [['total' => $total]];
                    }

                    return $pageRows;
                }
            );

        return $db;
    }

    public function test_distinct_people_bounds_the_page_and_maps_rows(): void
    {
        /** @var list<array{sql: string, params: list<mixed>}> $calls */
        $calls = [];
        $db = $this->recordingDb(
            [
                ['person_key' => '77', 'name' => 'Ada', 'item_count' => '3'],
                ['person_key' => null, 'name' => 42, 'item_count' => 'nope'],
            ],
            9,
            $calls
        );

        $result = (new ItemRepository($db))->distinctPeople(20000, -5);

        $this->assertSame(10000, $result['limit'], 'the row ceiling clamps an over-large page');
        $this->assertSame(0, $result['offset'], 'a negative offset normalizes to zero');
        $this->assertSame(9, $result['total']);
        $this->assertSame(
            [
                ['id' => '77', 'name' => 'Ada', 'item_count' => 3],
                ['id' => '', 'name' => '', 'item_count' => 0],
            ],
            $result['items'],
            'numeric strings map to ints and non-string names/keys degrade deterministically'
        );

        $this->assertCount(2, $calls, 'exactly two round trips: count then page');
        $this->assertStringContainsString('COUNT(DISTINCT person_key)', $calls[0]['sql']);
        $this->assertSame([], $calls[0]['params'], 'the count is global — no per-user predicate');
        $this->assertStringContainsString('GROUP BY person_key', $calls[1]['sql']);
        $this->assertStringContainsString('ORDER BY name ASC, person_key ASC', $calls[1]['sql']);
        $this->assertSame([10000, 0], $calls[1]['params']);
    }

    public function test_distinct_people_degrades_a_missing_count_to_zero(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static fn (string $sql, ?array $params = []) => []
        );

        $result = (new ItemRepository($db))->distinctPeople(10, 0);

        $this->assertSame(0, $result['total']);
        $this->assertSame([], $result['items']);
        $this->assertSame(10, $result['limit']);
    }
}
