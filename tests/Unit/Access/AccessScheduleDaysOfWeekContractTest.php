<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Access;

use Phlix\Access\AccessScheduleService;
use Phlix\Access\ProfileAccessPolicy;
use Phlix\Auth\UserProfileManager;
use Phlix\Auth\UserRepository;
use Phlix\Server\Http\Controllers\AccessScheduleController;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\Response;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

/**
 * S-auth-015 — the days_of_week HTTP contract behind
 * {@see AccessScheduleController::createForProfile()}.
 *
 * The finding's structural observation: the ONLY validation the entire
 * access-schedule day gate has ever had sits in ONE private controller
 * method, validateDaysOfWeek(), and the estate carried ZERO tests that
 * reached it. Every existing schedule test seeded all 7 lowercase days
 * through fromRow(), so the gate was never exercised on a non-match and
 * the validator's accepts/refuses were never pinned at all. This file
 * closes that coverage hole on the wire boundary; the reader-side
 * normalization lives with its fix in AccessScheduleTest.
 *
 * The shape mirrors ParentalControlsCreateContractTest: a stateful mock
 * connection that records the statements the handler issues, so a refusal
 * is pinned on the ABSENCE of the INSERT and an acceptance is pinned on
 * the EXACT stored CSV — status codes alone cannot tell "wrote the right
 * thing" from "answered 201 without writing".
 */
final class AccessScheduleDaysOfWeekContractTest extends TestCase
{
    private const USER_A = 'aaaaaaaa-1111-4111-8111-aaaaaaaaaaaa';

    /** Owned by USER_A. */
    private const PROFILE_A1 = 'a1a1a1a1-1111-4111-8111-a1a1a1a1a1a1';

    /** @var list<array{sql: string, params: array<int|string, mixed>}> Every statement the handler issued. */
    private array $statements = [];

    /** @var list<array<string, mixed>> The in-memory `access_schedules` table. */
    private array $scheduleRows = [];

    /** Emulates AUTO_INCREMENT / LAST_INSERT_ID(). */
    private int $lastInsertId = 0;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->statements = [];
        $this->scheduleRows = [];
        $this->lastInsertId = 0;
    }

    /**
     * An unknown token is refused outright. This is the vocabulary arm the
     * finding said the whole feature depended on: 'xyz' can never match a
     * day, and storing it would have armed the fail-open gate silently.
     */
    public function testCreateRefusesAnUnknownDayToken(): void
    {
        $response = $this->create(['days_of_week' => ['xyz']]);

        $this->assertSame(400, $response->statusCode);
        $this->assertStringContainsString('days_of_week', (string) $this->decode($response)['error']);
        $this->assertSame([], $this->statementsMatching('INSERT INTO access_schedules'));
    }

    /**
     * An EMPTY list is refused — and the refusal is load-bearing on the
     * `??` chain the handler uses: `?:` would treat [] as absent and fall
     * through to the camelCase key (rejecting for the wrong reason);
     * accepting [] would store '' and disarm the curfew on every day.
     */
    public function testCreateRefusesAnEmptyDayList(): void
    {
        $response = $this->create(['days_of_week' => []]);

        $this->assertSame(400, $response->statusCode);
        $this->assertSame([], $this->statementsMatching('INSERT INTO access_schedules'));
    }

    /**
     * A missing key is refused (the pre-existing 400, pinned so a future
     * "default to all days" convenience cannot quietly disarm the gate).
     */
    public function testCreateRefusesAMissingDayList(): void
    {
        $response = $this->create([]);

        $this->assertSame(400, $response->statusCode);
        $this->assertSame([], $this->statementsMatching('INSERT INTO access_schedules'));
    }

    /**
     * The vocabulary is a list of day tokens, not a bare string: 'mon'
     * alone would pass a loose check but stores as nothing sensible.
     */
    public function testCreateRefusesANonArrayDayList(): void
    {
        $response = $this->create(['days_of_week' => 'mon']);

        $this->assertSame(400, $response->statusCode);
        $this->assertSame([], $this->statementsMatching('INSERT INTO access_schedules'));
    }

    /**
     * Every entry must be a valid token — one bad element rejects the
     * whole list rather than silently dropping the offender (a partial
     * write would quietly shrink a parent's intended curfew).
     */
    public function testCreateRefusesAListContainingANonStringEntry(): void
    {
        $response = $this->create(['days_of_week' => ['mon', 5]]);

        $this->assertSame(400, $response->statusCode);
        $this->assertSame([], $this->statementsMatching('INSERT INTO access_schedules'));
    }

    /**
     * The accept arm of the contract: mixed-case input is HONOURED and
     * reaches the column lowercased — the finding's 'Mon → stored
     * lowercase' pin, asserted on the recorded INSERT rather than only on
     * the 201 (both controller validation and the service write boundary
     * fold; this pins the wire-level result whichever layer a future
     * refactor moves the folding into).
     */
    public function testCreateAcceptsMixedCaseDaysAndStoresThemLowercased(): void
    {
        $response = $this->create(['days_of_week' => ['Mon', 'TUE', ' Wed ']]);

        $this->assertSame(201, $response->statusCode);

        $inserts = $this->statementsMatching('INSERT INTO access_schedules');
        $this->assertCount(1, $inserts);
        $this->assertSame('mon,tue,wed', $inserts[0]['params'][4]);
    }

    /**
     * The camelCase spelling the mobile/roku clients post (S234 surface)
     * carries the SAME normalization contract — a client-visible token
     * reaching the column verbatim is what armed the gate bug.
     */
    public function testCreateAcceptsCamelCaseDaysAndStoresThemLowercased(): void
    {
        $response = $this->create(['daysOfWeek' => ['Fri']]);

        $this->assertSame(201, $response->statusCode);

        $inserts = $this->statementsMatching('INSERT INTO access_schedules');
        $this->assertCount(1, $inserts);
        $this->assertSame('fri', $inserts[0]['params'][4]);
    }

    // ------------------------------------------------------------------
    // Fixtures (mirrors ParentalControlsCreateContractTest)
    // ------------------------------------------------------------------

    /**
     * Drive createForProfile with the rest of the schedule body constant:
     * the fixture carries the VALID baseline and each test overrides only
     * the days surface under test.
     *
     * @param array<string, mixed> $dayFields Keys merged verbatim into the body ('[]' = neither spelling present)
     */
    private function create(array $dayFields): Response
    {
        $body = array_merge([
            'name' => 'Bedtime',
            'start_time' => '20:00',
            'end_time' => '22:00',
            'is_active' => true,
        ], $dayFields);

        $request = new Request();
        $request->userId = self::USER_A;
        $request->body = $body;

        return $this->schedules()->createForProfile($request, ['profileId' => self::PROFILE_A1]);
    }

    private function schedules(): AccessScheduleController
    {
        $db = $this->connection();

        return new AccessScheduleController(new AccessScheduleService($db), $this->policy($db));
    }

    private function policy(Connection $db): ProfileAccessPolicy
    {
        return new ProfileAccessPolicy(new UserProfileManager($db), new UserRepository($db));
    }

    /**
     * A stateful connection: writes land in an in-memory table and the
     * matching SELECT serves them back.
     */
    private function connection(): Connection
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (mixed $sql = '', mixed $params = null): mixed {
                $sql = is_string($sql) ? $sql : '';
                $params = is_array($params) ? $params : [];
                $this->statements[] = ['sql' => $sql, 'params' => $params];

                return $this->answer($sql, $params);
            },
        );
        $db->method('lastInsertId')->willReturnCallback(fn (): string => (string) $this->lastInsertId);

        return $db;
    }

    /**
     * @param array<int|string, mixed> $params
     */
    private function answer(string $sql, array $params): mixed
    {
        if (str_contains($sql, 'FROM user_profiles')) {
            $id = is_string($params[0] ?? null) ? $params[0] : '';
            if (strcasecmp($id, self::PROFILE_A1) !== 0) {
                return [];
            }

            return [['id' => $id, 'user_id' => self::USER_A, 'name' => 'Kid']];
        }

        if (str_contains($sql, 'FROM users')) {
            // No admins in this fixture — every call is the OWNER branch, so
            // an authorization regression cannot hide behind an admin caller.
            return [];
        }

        if (str_contains($sql, 'INSERT INTO access_schedules')) {
            $this->scheduleRows[] = [
                'id' => (string) ++$this->lastInsertId,
                'profile_id' => is_string($params[0] ?? null) ? $params[0] : '',
                'name' => is_string($params[1] ?? null) ? $params[1] : '',
                'start_time' => is_string($params[2] ?? null) ? $params[2] : '',
                'end_time' => is_string($params[3] ?? null) ? $params[3] : '',
                'days_of_week' => is_string($params[4] ?? null) ? $params[4] : '',
                'is_active' => ($params[5] ?? false) ? 1 : 0,
            ];

            return true;
        }

        if (str_contains($sql, 'FROM access_schedules')) {
            $profileId = is_string($params[0] ?? null) ? $params[0] : '';

            return array_values(array_filter(
                $this->scheduleRows,
                static fn(array $row): bool => ($row['profile_id'] ?? null) === $profileId,
            ));
        }

        return true;
    }

    /**
     * @return list<array{sql: string, params: array<int|string, mixed>}>
     */
    private function statementsMatching(string $needle): array
    {
        return array_values(array_filter(
            $this->statements,
            static fn(array $entry): bool => str_contains($entry['sql'], $needle),
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(Response $response): array
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode((string) $response->body, true) ?? [];

        return $decoded;
    }
}
