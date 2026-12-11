<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Auth;

use Phlix\Auth\UserRepository;
use Phlix\Common\Http\PageLimit;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

/**
 * Targeted tests for the S1 signup-approval-gate additions to
 * {@see UserRepository}: status-aware create(), setStatus(), listByStatus().
 *
 * Mirrors {@see UserRepositoryAdminTest}: createMock(Connection) and assert on
 * the SQL + bound params passed to query().
 */
final class UserRepositoryStatusTest extends TestCase
{
    // ─────────────────────────────────────────────────────────────────
    // create() — status persistence + coercion
    // ─────────────────────────────────────────────────────────────────

    public function test_create_persists_given_pending_status(): void
    {
        $db = $this->createMock(Connection::class);

        $captured = [];
        $db->method('query')->willReturnCallback(
            function (string $sql, array $params = []) use (&$captured) {
                $captured[] = ['sql' => $sql, 'params' => $params];
                return [];
            }
        );

        $repo = new UserRepository($db);
        $repo->create([
            'username' => 'nina',
            'email' => 'nina@example.com',
            'password' => 'topsecret123',
            'status' => 'pending',
        ]);

        // First query is the users INSERT; status is the 6th bound param.
        $insert = $captured[0];
        $this->assertStringContainsString('INSERT INTO users', $insert['sql']);
        $this->assertStringContainsString('status', $insert['sql']);
        $this->assertSame('pending', $insert['params'][5]);
    }

    public function test_create_defaults_to_active_when_status_absent(): void
    {
        $db = $this->createMock(Connection::class);

        $captured = [];
        $db->method('query')->willReturnCallback(
            function (string $sql, array $params = []) use (&$captured) {
                $captured[] = ['sql' => $sql, 'params' => $params];
                return [];
            }
        );

        $repo = new UserRepository($db);
        $repo->create([
            'username' => 'nina',
            'email' => 'nina@example.com',
            'password' => 'topsecret123',
        ]);

        $this->assertSame('active', $captured[0]['params'][5]);
    }

    public function test_create_coerces_unknown_status_to_active(): void
    {
        $db = $this->createMock(Connection::class);

        $captured = [];
        $db->method('query')->willReturnCallback(
            function (string $sql, array $params = []) use (&$captured) {
                $captured[] = ['sql' => $sql, 'params' => $params];
                return [];
            }
        );

        $repo = new UserRepository($db);
        $repo->create([
            'username' => 'nina',
            'email' => 'nina@example.com',
            'password' => 'topsecret123',
            'status' => 'banana',
        ]);

        $this->assertSame('active', $captured[0]['params'][5]);
    }

    // ─────────────────────────────────────────────────────────────────
    // setStatus() — enum validation
    // ─────────────────────────────────────────────────────────────────

    public function test_set_status_writes_update_for_valid_status(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->stringContains('UPDATE users SET status'),
                ['active', 'user-1'],
            );

        $repo = new UserRepository($db);
        $repo->setStatus('user-1', 'active');
    }

    public function test_set_status_is_noop_on_invalid_status(): void
    {
        $db = $this->createMock(Connection::class);
        // An unknown status must never reach the ENUM column.
        $db->expects($this->never())->method('query');

        $repo = new UserRepository($db);
        $repo->setStatus('user-1', 'banana');
    }

    public function test_set_status_accepts_each_valid_enum_value(): void
    {
        foreach (['pending', 'active', 'disabled'] as $status) {
            $db = $this->createMock(Connection::class);
            $db->expects($this->once())
                ->method('query')
                ->with(
                    $this->stringContains('UPDATE users SET status'),
                    [$status, 'user-1'],
                );

            $repo = new UserRepository($db);
            $repo->setStatus('user-1', $status);
        }
    }

    // ─────────────────────────────────────────────────────────────────
    // listByStatus()
    // ─────────────────────────────────────────────────────────────────

    public function test_list_by_status_returns_matching_rows(): void
    {
        $rows = [
            ['id' => 'u-1', 'username' => 'nina', 'status' => 'pending'],
            ['id' => 'u-2', 'username' => 'omar', 'status' => 'pending'],
        ];

        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->stringContains('WHERE status = ?'),
                ['pending'],
            )
            ->willReturn($rows);

        $repo = new UserRepository($db);
        $result = $repo->listByStatus('pending');

        $this->assertCount(2, $result);
        $this->assertSame('nina', $result[0]['username']);
    }

    public function test_list_by_status_returns_empty_for_invalid_status(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->never())->method('query');

        $repo = new UserRepository($db);
        $this->assertSame([], $repo->listByStatus('banana'));
    }

    public function test_list_by_status_returns_empty_when_query_misses(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn(null);

        $repo = new UserRepository($db);
        $this->assertSame([], $repo->listByStatus('disabled'));
    }

    // ─────────────────────────────────────────────────────────────────
    // listPage() / countForList() — S-ui-admin-28 server leg pagination
    // ─────────────────────────────────────────────────────────────────

    public function test_list_page_orders_deterministically_and_binds_window(): void
    {
        $rows = [
            ['id' => 'u-1', 'username' => 'nina', 'status' => 'pending'],
            ['id' => 'u-2', 'username' => 'omar', 'status' => 'active'],
        ];

        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                'SELECT * FROM users ORDER BY username ASC, id ASC LIMIT ? OFFSET ?',
                [20, 40],
            )
            ->willReturn($rows);

        $repo = new UserRepository($db);
        $result = $repo->listPage(null, 20, 40);

        $this->assertCount(2, $result);
        $this->assertSame('nina', $result[0]['username']);
    }

    public function test_list_page_with_status_filter_binds_status_first(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                'SELECT * FROM users WHERE status = ? ORDER BY username ASC, id ASC LIMIT ? OFFSET ?',
                ['pending', 10, 0],
            )
            ->willReturn([]);

        $repo = new UserRepository($db);
        $this->assertSame([], $repo->listPage('pending', 10, 0));
    }

    public function test_list_page_clamps_oversized_limit_and_negative_offset(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->anything(),
                // Defense in depth: the repo re-clamps through PageLimit even
                // if a future caller forgets to pass through queryPageSize().
                [PageLimit::MAX, 0],
            )
            ->willReturn([]);

        $repo = new UserRepository($db);
        $repo->listPage(null, 100_000, -5);
    }

    public function test_list_page_rows_are_credential_free(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([
            [
                'id' => 'u-1',
                'username' => 'nina',
                'status' => 'pending',
                'password_hash' => 'secret-hash',
                'password_reset_token' => 'reset-token',
                'provider_data' => '{"raw":true}',
            ],
        ]);

        $repo = new UserRepository($db);
        $result = $repo->listPage(null, 10, 0);

        $this->assertCount(1, $result);
        // SRV-M12: the forWire hydration cannot be bypassed by the paged seam.
        $this->assertArrayNotHasKey('password_hash', $result[0]);
        $this->assertArrayNotHasKey('password_reset_token', $result[0]);
        $this->assertArrayNotHasKey('provider_data', $result[0]);
    }

    public function test_count_for_list_without_filter_is_literal_sql(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with('SELECT COUNT(*) AS c FROM users')
            ->willReturn([['c' => 7]]);

        $repo = new UserRepository($db);
        $this->assertSame(7, $repo->countForList(null));
    }

    public function test_count_for_list_with_status_is_parameterized(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with('SELECT COUNT(*) AS c FROM users WHERE status = ?', ['pending'])
            ->willReturn([['c' => 3]]);

        $repo = new UserRepository($db);
        $this->assertSame(3, $repo->countForList('pending'));
    }

    public function test_count_for_list_falls_back_to_zero_on_query_miss(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn(null);

        $repo = new UserRepository($db);
        $this->assertSame(0, $repo->countForList('disabled'));
    }

    // ─────────────────────────────────────────────────────────────────
    // getStatus() — lightweight PK lookup for the token hot path (S1 fix)
    // (M-6: getStatus now rides getAuthState — the hot path's single
    // projection of status + token-revocation watermark, and the reason the
    // tested SQL selects TWO columns.)
    // ─────────────────────────────────────────────────────────────────

    public function test_get_status_selects_only_status_by_id(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->logicalAnd(
                    $this->stringContains('SELECT status,'),
                    $this->stringContains('FROM users WHERE id = ?'),
                ),
                ['user-1'],
            )
            ->willReturn([['status' => 'active', 'tokens_not_valid_after' => null]]);

        $repo = new UserRepository($db);
        $this->assertSame('active', $repo->getStatus('user-1'));
    }

    public function test_get_status_returns_disabled_for_disabled_user(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([['status' => 'disabled']]);

        $repo = new UserRepository($db);
        $this->assertSame('disabled', $repo->getStatus('user-1'));
    }

    public function test_get_status_returns_null_for_unknown_user(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);

        $repo = new UserRepository($db);
        $this->assertNull($repo->getStatus('ghost'));
    }
}
