<?php

declare(strict_types=1);

namespace Phlix\Tests\Integration\Session;

use Phlix\Common\Uuid;
use Phlix\Session\PlaybackController;
use Phlix\Session\SessionManager;
use Phlix\Tests\Support\Database\RequiresRealDatabase;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

/**
 * Real-DB proof for {@see PlaybackController::getActivePlaybackStates()} — the
 * admin dashboard's re-homed now-playing read (S-server-stream-18).
 *
 * The unit pins in {@see \Phlix\Tests\Unit\Session\PlaybackControllerTest}
 * lock the SQL shape and hydration against a mocked connection; this leg
 * proves the same query actually works against live MySQL: the `INNER JOIN
 * sessions` resolves the owning user, the ENUM status predicate really
 * excludes 'stopped' rows, and `ORDER BY updated_at DESC` really delivers
 * newest-first. A `duration_ticks` NULL row is seeded to prove the hydration
 * coerces it to 0 end-to-end (the admin progress math divides by it).
 *
 * The row freshness boundary is the session lifecycle itself: playback_state
 * cascades on session deletion (migration 090/097 family), so an INNER JOIN
 * against sessions is exactly "a live playback" — the same claim the method's
 * own docblock makes, now executed.
 *
 * CI applies all migrations to the test MySQL service before the suite;
 * locally, with no reachable MySQL, it self-skips — the same guard
 * {@see ContinueWatchingIntegrationTest} uses.
 */
final class ActivePlaybackStatesIntegrationTest extends TestCase
{
    use RequiresRealDatabase;

    private ?Connection $db = null;

    private string $libraryId = '';
    private string $userA = '';
    private string $userB = '';
    private string $sessionA = '';
    private string $sessionB = '';
    private string $mediaLive = '';
    private string $mediaPaused = '';
    private string $mediaStopped = '';
    private string $mediaNoDuration = '';
    private string $rowLive = '';
    private string $rowPaused = '';
    private string $rowStopped = '';
    private string $rowNoDuration = '';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->db = $this->requireRealDatabase('skipping active-playback-states integration test. Runs in CI.');

        $this->assertNotNull($this->db);

        $this->libraryId = Uuid::v4();
        $this->userA = Uuid::v4();
        $this->userB = Uuid::v4();
        $this->sessionA = Uuid::v4();
        $this->sessionB = Uuid::v4();
        $this->mediaLive = Uuid::v4();
        $this->mediaPaused = Uuid::v4();
        $this->mediaStopped = Uuid::v4();
        $this->mediaNoDuration = Uuid::v4();
        $this->rowLive = Uuid::v4();
        $this->rowPaused = Uuid::v4();
        $this->rowStopped = Uuid::v4();
        $this->rowNoDuration = Uuid::v4();

        $this->seedFixtures();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->purgeFixtures();
        parent::tearDown();
    }

    /**
     * Exactly the playing + paused rows survive, newest-first, each carrying
     * the OWNING user's id via the session join; the stopped row (seeded with
     * the NEWEST updated_at so a filter regression would surface it first) is
     * excluded; a NULL duration hydrates to 0.
     */
    public function testActiveStatesExcludeStoppedOrderNewestFirstAndJoinTheOwningUser(): void
    {
        $db = $this->db;
        $this->assertNotNull($db);
        $controller = new PlaybackController($db, $this->createMock(SessionManager::class));

        $rows = $controller->getActivePlaybackStates();

        $ids = array_column($rows, 'id');
        self::assertSame(
            [$this->rowNoDuration, $this->rowLive, $this->rowPaused],
            $ids,
            'playing+paused only, ordered by updated_at DESC — the stopped row is seeded '
                . 'with the newest updated_at so a widened filter would surface it first',
        );

        // Row 1: paused session of user B with a NULL duration_ticks.
        $first = $rows[0];
        self::assertSame($this->mediaNoDuration, $first['media_item_id']);
        self::assertSame($this->userB, $first['user_id'], 'the join must resolve the OWNING user');
        self::assertSame('playing', $first['playback_status']);
        self::assertSame(123, $first['position_ticks']);
        self::assertSame(0, $first['duration_ticks'], 'a NULL duration hydrates to 0');

        // Row 2: playing session of user A.
        $second = $rows[1];
        self::assertSame($this->mediaLive, $second['media_item_id']);
        self::assertSame($this->sessionA, $second['session_id']);
        self::assertSame($this->userA, $second['user_id']);
        self::assertSame('playing', $second['playback_status']);
        self::assertSame(900, $second['position_ticks']);
        self::assertSame(100000, $second['duration_ticks']);

        // Row 3: paused session of user B.
        $third = $rows[2];
        self::assertSame($this->mediaPaused, $third['media_item_id']);
        self::assertSame($this->sessionB, $third['session_id']);
        self::assertSame($this->userB, $third['user_id']);
        self::assertSame('paused', $third['playback_status']);
        self::assertSame(400, $third['position_ticks']);

        // Belt: the stopped row is not merely unordered, it is absent.
        self::assertNotContains($this->rowStopped, $ids, "a 'stopped' row must never be active");
    }

    private function seedFixtures(): void
    {
        $db = $this->db;
        $this->assertNotNull($db);

        $db->query(
            "INSERT INTO libraries (id, name, type, paths) VALUES (?, ?, 'movie', '[]')",
            [$this->libraryId, 'APS IT Library'],
        );
        $this->insertUser($this->userA, 'aps-a');
        $this->insertUser($this->userB, 'aps-b');

        $mediaNames = [
            $this->mediaLive => 'APS live',
            $this->mediaPaused => 'APS paused',
            $this->mediaStopped => 'APS stopped',
            $this->mediaNoDuration => 'APS no-duration',
        ];
        foreach ($mediaNames as $mediaId => $name) {
            $db->query(
                "INSERT INTO media_items (id, library_id, name, type, path, metadata_json)
                 VALUES (?, ?, ?, 'movie', ?, '{}')",
                [$mediaId, $this->libraryId, $name, '/aps-it/' . $mediaId . '.mkv'],
            );
        }

        $db->query(
            'INSERT INTO sessions (id, user_id, device_id) VALUES (?, ?, ?)',
            [$this->sessionA, $this->userA, 'aps-device-a'],
        );
        $db->query(
            'INSERT INTO sessions (id, user_id, device_id) VALUES (?, ?, ?)',
            [$this->sessionB, $this->userB, 'aps-device-b'],
        );

        // Explicit updated_at values give ORDER BY updated_at DESC a real
        // ordering to resolve; the stopped row is seeded NEWEST of all so the
        // status filter's exclusion (not its ordering luck) is what hides it.
        $this->insertPlayback(
            $this->rowLive,
            $this->sessionA,
            $this->mediaLive,
            900,
            100000,
            'playing',
            '2026-01-02 00:00:00',
        );
        $this->insertPlayback(
            $this->rowPaused,
            $this->sessionB,
            $this->mediaPaused,
            400,
            80000,
            'paused',
            '2026-01-01 00:00:00',
        );
        $this->insertPlayback(
            $this->rowStopped,
            $this->sessionA,
            $this->mediaStopped,
            700,
            90000,
            'stopped',
            '2026-02-01 00:00:00',
        );
        $this->insertPlayback(
            $this->rowNoDuration,
            $this->sessionB,
            $this->mediaNoDuration,
            123,
            null,
            'playing',
            '2026-01-03 00:00:00',
        );
    }

    private function insertUser(string $id, string $slug): void
    {
        $db = $this->db;
        $this->assertNotNull($db);
        $db->query(
            'INSERT INTO users (id, username, email, password_hash) VALUES (?, ?, ?, ?)',
            [$id, $slug . '-' . substr($id, 0, 8), $slug . '-' . substr($id, 0, 8) . '@example.test', 'x'],
        );
    }

    private function insertPlayback(
        string $id,
        string $sessionId,
        string $mediaItemId,
        int $position,
        ?int $duration,
        string $status,
        string $updatedAt,
    ): void {
        $db = $this->db;
        $this->assertNotNull($db);
        $db->query(
            'INSERT INTO playback_state
                (id, session_id, media_item_id, position_ticks, duration_ticks, playback_status, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$id, $sessionId, $mediaItemId, $position, $duration, $status, $updatedAt],
        );
    }

    private function purgeFixtures(): void
    {
        $db = $this->db;
        if ($db === null) {
            return;
        }
        // Child-first and id-scoped so a shared test DB is left untouched
        // apart from these rows.
        foreach ([$this->sessionA, $this->sessionB] as $sessionId) {
            if ($sessionId !== '') {
                $db->query('DELETE FROM playback_state WHERE session_id = ?', [$sessionId]);
            }
        }
        foreach ([$this->sessionA, $this->sessionB] as $sessionId) {
            if ($sessionId !== '') {
                $db->query('DELETE FROM sessions WHERE id = ?', [$sessionId]);
            }
        }
        foreach ([$this->mediaLive, $this->mediaPaused, $this->mediaStopped, $this->mediaNoDuration] as $mediaId) {
            if ($mediaId !== '') {
                $db->query('DELETE FROM media_items WHERE id = ?', [$mediaId]);
            }
        }
        foreach ([$this->userA, $this->userB] as $userId) {
            if ($userId !== '') {
                $db->query('DELETE FROM users WHERE id = ?', [$userId]);
            }
        }
        if ($this->libraryId !== '') {
            $db->query('DELETE FROM libraries WHERE id = ?', [$this->libraryId]);
        }
    }
}
