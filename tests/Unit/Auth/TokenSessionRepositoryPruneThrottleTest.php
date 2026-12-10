<?php

/**
 * Phlix media server component: Auth.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Auth;

use Phlix\Auth\TokenSessionRepository;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

/**
 * S-server-auth-17 (phlix-server-auth-020): the grant-write prune is a
 * janitor, not a gate — every refresh mint used to pay for BOTH bounded
 * sweeps before its own INSERT. Under mint floods (redeploys rotate every
 * session, and each mint is a login ceremony) the DELETE work peaks exactly
 * when the server is busiest, and the rows the sweep removes were never
 * load-bearing for the auth decision (expired grants are refused on crypto
 * grounds BEFORE any grant lookup, and a presentation of an aged row cannot
 * outlive the sweep that deletes it).
 *
 * The fix mirrors the auth-021 precedent in DbLoginRateLimitStore: throttle
 * to one sweep per PRUNE_THROTTLE_NS per instance, first write always
 * sweeps. These pins charge the sweep counts per write so a lost stamp check
 * (sweep on EVERY write again) or a swallowed first sweep both go red.
 */
final class TokenSessionRepositoryPruneThrottleTest extends TestCase
{
    /**
     * Mutation tooth: delete the hrtime stamp check in recordGrant() and the
     * second write below sweeps again — Test B goes red at 4 sweeps.
     * Invert the `=== 0` first-write arm and Test A goes red at 1 query.
     */
    public function test_the_first_write_on_a_fresh_instance_sweeps_before_its_insert(): void
    {
        $sqls = [];
        $store = new TokenSessionRepository($this->recordingConnection($sqls));

        $store->recordGrant('jti-000000000000000000000000000000a1', 'family-1', 4_102_444_800);

        $this->assertCount(3, $sqls, 'first mint: two bounded sweeps then the INSERT');
        $this->assertStringContainsString('DELETE FROM auth_refresh_grants', $sqls[0][0]);
        $this->assertStringContainsString('expires_at <', $sqls[0][0], 'arm 1 prunes stamped expiries');
        $this->assertStringContainsString('DELETE FROM auth_refresh_grants', $sqls[1][0]);
        $this->assertStringContainsString('expires_at IS NULL', $sqls[1][0], 'arm 2 prunes unstamped residue');
        $this->assertStringContainsString('INSERT INTO auth_refresh_grants', $sqls[2][0]);
    }

    public function test_a_second_write_inside_the_window_inserts_without_sweeping(): void
    {
        $sqls = [];
        $store = new TokenSessionRepository($this->recordingConnection($sqls));

        $store->recordGrant('jti-000000000000000000000000000000a1', 'family-1', 4_102_444_800);
        $store->recordGrant('jti-000000000000000000000000000000a2', 'family-2', 4_102_444_800);

        $sweeps = array_values(array_filter($sqls, static fn (array $q): bool => str_contains($q[0], 'DELETE FROM auth_refresh_grants')));
        $inserts = array_values(array_filter($sqls, static fn (array $q): bool => str_contains($q[0], 'INSERT INTO auth_refresh_grants')));

        $this->assertCount(2, $sweeps, 'both sweep arms belong to the FIRST write only — the window throttles the second');
        $this->assertCount(2, $inserts, 'the INSERT itself is never throttled');
    }

    public function test_pruneExpired_called_directly_still_sweeps_both_arms(): void
    {
        $sqls = [];
        $store = new TokenSessionRepository($this->recordingConnection($sqls));

        // The throttle lives in the WRITE PATH, not in the janitor: a direct
        // pruneExpired() (retention tooling, tests) is a full sweep every time.
        $store->pruneExpired();
        $store->pruneExpired();

        $this->assertCount(4, $sqls, 'pruneExpired() itself is never throttled');
    }

    /**
     * @param list<array{0: string, 1: array<array-key, mixed>}> $sqls
     */
    private function recordingConnection(array &$sqls): Connection
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')
            ->willReturnCallback(
                /**
                 * @param string $sql
                 * @param array<array-key, mixed>|null $params
                 *
                 * @return list<array<string, mixed>>
                 */
                static function (string $sql, ?array $params = []) use (&$sqls): array {
                    $sqls[] = [$sql, $params ?? []];

                    return [];
                }
            );

        return $db;
    }
}
