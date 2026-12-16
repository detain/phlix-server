<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Auth;

use Phlix\Auth\UserRepository;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionClassConstant;
use ReflectionProperty;
use Workerman\MySQL\Connection;

/**
 * Cache behavior tests for {@see UserRepository}.
 *
 * Tests cache hit, cache miss, and cache invalidation scenarios.
 *
 * S-server-auth-06 adds the symmetric-invalidation pins (a write through ANY
 * lookup shape must be observed by the NEXT read, findings phlix-server-auth-002)
 * and the bounded-LRU residency pins (phlix-server-auth-045), mirroring the
 * eviction contract AuthManagerStatusCacheTest proves for $userStatusCache.
 */
final class UserRepositoryCacheTest extends TestCase
{
    /** @var Connection&MockObject */
    private Connection $db;
    private UserRepository $repo;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $this->createMock(Connection::class);
        $this->repo = new UserRepository($this->db);
        $this->repo->clearCache();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->repo->clearCache();
        parent::tearDown();
    }

    // ─────────────────────────────────────────────────────────────────
    // findById cache tests
    // ─────────────────────────────────────────────────────────────────

    public function testFindByIdHitsCacheOnSecondCall(): void
    {
        $user = ['id' => 'user-1', 'username' => 'test', 'email' => 'test@example.com'];

        $this->db->expects($this->once())
            ->method('query')
            ->with(
                $this->stringContains('SELECT * FROM users WHERE id = ?'),
                ['user-1']
            )
            ->willReturn([$user]);

        // First call - should hit DB
        /** @var array<string, mixed> $result1 */
        $result1 = $this->repo->findById('user-1');
        $this->assertSame('user-1', $result1['id']);

        // Second call - should hit cache (DB not called again)
        /** @var array<string, mixed> $result2 */
        $result2 = $this->repo->findById('user-1');
        $this->assertSame('user-1', $result2['id']);
    }

    public function testFindByIdCacheStoresCorrectData(): void
    {
        $user = ['id' => 'user-1', 'username' => 'test', 'email' => 'test@example.com'];

        $this->db->expects($this->once())
            ->method('query')
            ->willReturn([$user]);

        // First call hits DB
        /** @var array<string, mixed> $result1 */
        $result1 = $this->repo->findById('user-1');

        // Second call should return identical data from cache
        /** @var array<string, mixed> $result2 */
        $result2 = $this->repo->findById('user-1');

        $this->assertSame($result1['id'], $result2['id']);
        $this->assertSame($result1['username'], $result2['username']);
        $this->assertSame($result1['email'], $result2['email']);
    }

    public function testFindByIdCacheNotUsedForDifferentId(): void
    {
        $user1 = ['id' => 'user-1', 'username' => 'test1', 'email' => 'test1@example.com'];
        $user2 = ['id' => 'user-2', 'username' => 'test2', 'email' => 'test2@example.com'];

        $this->db->expects($this->exactly(2))
            ->method('query')
            ->willReturnOnConsecutiveCalls([$user1], [$user2]);

        $this->repo->findById('user-1');
        $this->repo->findById('user-2');
    }

    public function testFindByIdCacheMissWhenKeyNotCached(): void
    {
        $user = ['id' => 'user-1', 'username' => 'test', 'email' => 'test@example.com'];

        $this->db->expects($this->once())
            ->method('query')
            ->willReturn([$user]);

        // Clear cache to ensure test isolation
        $this->repo->clearCache();

        /** @var array<string, mixed> $result */
        $result = $this->repo->findById('user-1');
        $this->assertSame('user-1', $result['id']);
    }

    // ─────────────────────────────────────────────────────────────────
    // findByUsername cache tests
    // ─────────────────────────────────────────────────────────────────

    public function testFindByUsernameHitsCacheOnSecondCall(): void
    {
        $user = ['id' => 'user-1', 'username' => 'testuser', 'email' => 'test@example.com'];

        $this->db->expects($this->once())
            ->method('query')
            ->with(
                $this->stringContains('SELECT * FROM users WHERE username = ?'),
                ['testuser']
            )
            ->willReturn([$user]);

        // First call - should hit DB
        /** @var array<string, mixed> $result1 */
        $result1 = $this->repo->findByUsername('testuser');
        $this->assertSame('testuser', $result1['username']);

        // Second call - should hit cache
        /** @var array<string, mixed> $result2 */
        $result2 = $this->repo->findByUsername('testuser');
        $this->assertSame('testuser', $result2['username']);
    }

    public function testFindByUsernameCacheNotUsedForDifferentUsername(): void
    {
        $user1 = ['id' => 'user-1', 'username' => 'user1', 'email' => 'user1@example.com'];
        $user2 = ['id' => 'user-2', 'username' => 'user2', 'email' => 'user2@example.com'];

        $this->db->expects($this->exactly(2))
            ->method('query')
            ->willReturnOnConsecutiveCalls([$user1], [$user2]);

        $this->repo->findByUsername('user1');
        $this->repo->findByUsername('user2');
    }

    // ─────────────────────────────────────────────────────────────────
    // findByEmail cache tests
    // ─────────────────────────────────────────────────────────────────

    public function testFindByEmailHitsCacheOnSecondCall(): void
    {
        $user = ['id' => 'user-1', 'username' => 'test', 'email' => 'test@example.com'];

        $this->db->expects($this->once())
            ->method('query')
            ->with(
                $this->stringContains('SELECT * FROM users WHERE email = ?'),
                ['test@example.com']
            )
            ->willReturn([$user]);

        // First call - should hit DB
        /** @var array<string, mixed> $result1 */
        $result1 = $this->repo->findByEmail('test@example.com');
        $this->assertSame('test@example.com', $result1['email']);

        // Second call - should hit cache
        /** @var array<string, mixed> $result2 */
        $result2 = $this->repo->findByEmail('test@example.com');
        $this->assertSame('test@example.com', $result2['email']);
    }

    // ─────────────────────────────────────────────────────────────────
    // status lookups are NOT cached here (M-6, security audit 2026-09-29)
    // ─────────────────────────────────────────────────────────────────

    /**
     * This test used to PIN the inner 60s status cache. That cache was the
     * second layer M-6 removed (it silently extended the documented 5s
     * revocation ceiling to 60s), so the honest contract is now the
     * opposite: EVERY getStatus()/getAuthState() call hits the DB, and the
     * only caching tier on the revocation path lives in AuthManager
     * (pinned by AuthManagerStatusCacheTest::
     * test_revocation_ceiling_is_the_single_five_second_layer).
     */
    public function testGetStatusHitsDbEveryCallNoInnerCache(): void
    {
        $this->db->expects($this->exactly(2))
            ->method('query')
            ->with(
                $this->stringContains('FROM users WHERE id = ?'),
                ['user-1']
            )
            ->willReturn([['status' => 'active', 'tokens_not_valid_after' => null]]);

        $this->assertSame('active', $this->repo->getStatus('user-1'));
        // The repeat pins the no-inner-cache contract: two live DB round-trips per the
        // exactly(2) expectation; the constant fold hides it from phpstan 2.3.1.
        $this->assertSame('active', $this->repo->getStatus('user-1')); // @phpstan-ignore method.alreadyNarrowedType
    }

    public function testGetAuthStateReturnsWatermarkAndNullRowForMissingUser(): void
    {
        $db = $this->createMock(Connection::class);
        $calls = 0;
        $db->method('query')->willReturnCallback(function () use (&$calls): array {
            $calls++;
            return $calls === 1
                ? [['status' => 'active', 'tokens_not_valid_after' => '1750000000']]
                : [];
        });

        $repo = new UserRepository($db);

        $state = $repo->getAuthState('user-1');
        $this->assertIsArray($state);
        $this->assertSame('active', $state['status']);
        $this->assertSame(1750000000, $state['tokensNotValidAfter']);

        // Missing row ⇒ null — the caller must treat it as not-active (H-1),
        // and a NULL watermark column reads as 0 ("never revoked").
        $this->assertNull($repo->getAuthState('ghost'));

        $db2 = $this->createMock(Connection::class);
        $db2->method('query')->willReturn([['status' => 'active', 'tokens_not_valid_after' => null]]);
        $state2 = (new UserRepository($db2))->getAuthState('user-1');
        $this->assertIsArray($state2);
        $this->assertSame(0, $state2['tokensNotValidAfter']);
    }

    // ─────────────────────────────────────────────────────────────────
    // Cache invalidation tests
    // ─────────────────────────────────────────────────────────────────

    public function testDeleteInvalidatesCache(): void
    {
        $user = ['id' => 'user-1', 'username' => 'test', 'email' => 'test@example.com'];

        // Call sequence:
        // 1. findById - SELECT (caches result)
        // 2. delete - UPDATE collections (release ownership) + DELETE (invalidates cache)
        // 3. findById - SELECT (cache miss after delete)
        $callCount = 0;
        $this->db->method('query')->willReturnCallback(
            function (string $sql) use (&$callCount, $user): mixed {
                $callCount++;
                if (
                    str_contains($sql, 'DELETE FROM users')
                    || str_contains($sql, 'UPDATE collections SET created_by')
                ) {
                    return true;
                }
                return [$user];
            }
        );

        $this->repo->findById('user-1');
        $this->assertSame(1, $callCount, 'First findById should hit DB');

        $this->repo->delete('user-1');
        $this->assertSame(3, $callCount, 'Delete should release owned collections, then delete the row');

        $this->repo->findById('user-1');
        $this->assertSame(4, $callCount, 'Second findById should hit DB after cache invalidation');
    }

    public function testSetAdminInvalidatesCache(): void
    {
        $user = ['id' => 'user-1', 'username' => 'test', 'email' => 'test@example.com'];

        $callCount = 0;
        $this->db->method('query')->willReturnCallback(
            function (string $sql) use (&$callCount, $user): mixed {
                $callCount++;
                if (str_contains($sql, 'UPDATE users SET is_admin')) {
                    return true;
                }
                return [$user];
            }
        );

        $this->repo->findById('user-1');
        $this->assertSame(1, $callCount, 'First findById should hit DB');

        $this->repo->setAdmin('user-1', true);
        $this->assertSame(2, $callCount, 'setAdmin should be called');

        $this->repo->findById('user-1');
        $this->assertSame(3, $callCount, 'Second findById should hit DB after cache invalidation');
    }

    public function testSetStatusInvalidatesBothUserAndStatusCache(): void
    {
        $user = ['id' => 'user-1', 'username' => 'test', 'email' => 'test@example.com'];

        $callCount = 0;
        $this->db->method('query')->willReturnCallback(
            function (string $sql) use (&$callCount, $user): mixed {
                $callCount++;
                if (str_contains($sql, 'UPDATE users SET status')) {
                    return true;
                }
                if (str_contains($sql, 'SELECT status')) {
                    return [['status' => 'active']];
                }
                return [$user];
            }
        );

        $this->repo->findById('user-1');
        $this->assertSame(1, $callCount);

        $this->repo->getStatus('user-1');
        $this->assertSame(2, $callCount);

        $this->repo->setStatus('user-1', 'disabled');
        $this->assertSame(3, $callCount, 'setStatus should be called');

        $this->repo->findById('user-1');
        $this->assertSame(4, $callCount, 'findById should hit DB after invalidation');

        $this->repo->getStatus('user-1');
        $this->assertSame(5, $callCount, 'getStatus should hit DB after invalidation');
    }

    public function testClearCacheRemovesAllCachedEntries(): void
    {
        $user1 = ['id' => 'user-1', 'username' => 'test1', 'email' => 'test1@example.com'];
        $user2 = ['id' => 'user-2', 'username' => 'test2', 'email' => 'test2@example.com'];

        $callCount = 0;
        $this->db->method('query')->willReturnCallback(
            function (string $sql) use (&$callCount, $user1): mixed {
                $callCount++;
                if (str_contains($sql, 'SELECT status')) {
                    return [['status' => 'active']];
                }
                return [$user1];
            }
        );

        // Populate caches (3 DB calls)
        $this->repo->findById('user-1');
        $this->repo->findById('user-2');
        $this->repo->getStatus('user-1');
        $this->assertSame(3, $callCount, 'Should have 3 DB calls for cache population');

        // Clear all caches
        $this->repo->clearCache();

        // Next calls should all hit DB again (3 more DB calls)
        $this->repo->findById('user-1');
        $this->repo->findById('user-2');
        $this->repo->getStatus('user-1');
        $this->assertSame(6, $callCount, 'Should have 6 DB calls after cache clear');
    }

    // ─────────────────────────────────────────────────────────────────
    // Cache returns null for non-existent users (no caching null)
    // ─────────────────────────────────────────────────────────────────

    public function testFindByIdDoesNotCacheNullResult(): void
    {
        $this->db->expects($this->exactly(2))
            ->method('query')
            ->willReturn([]);

        // First call returns null
        $result1 = $this->repo->findById('ghost');
        $this->assertNull($result1);

        // Second call should also hit DB (null is not cached)
        $result2 = $this->repo->findById('ghost');
        $this->assertNull($result2);
    }

    public function testFindByUsernameDoesNotCacheNullResult(): void
    {
        $this->db->expects($this->exactly(2))
            ->method('query')
            ->willReturn([]);

        $result1 = $this->repo->findByUsername('ghost');
        $this->assertNull($result1);

        $result2 = $this->repo->findByUsername('ghost');
        $this->assertNull($result2);
    }

    public function testFindByEmailDoesNotCacheNullResult(): void
    {
        $this->db->expects($this->exactly(2))
            ->method('query')
            ->willReturn([]);

        $result1 = $this->repo->findByEmail('ghost@example.com');
        $this->assertNull($result1);

        $result2 = $this->repo->findByEmail('ghost@example.com');
        $this->assertNull($result2);
    }

    // ─────────────────────────────────────────────────────────────────
    // S-server-auth-06: symmetric invalidation (finding phlix-server-auth-002)
    //
    // A write-then-login on the SAME resident instance must observe fresh
    // data through EVERY lookup shape. These pins are red against the old
    // three-full-copies layout, where writes invalidated only the by-id map
    // and a username/email copy kept serving a stale status or hash.
    // ─────────────────────────────────────────────────────────────────

    public function testSetStatusIsObservedByNextUsernameLookup(): void
    {
        $seen = 0;
        $this->db->method('query')
            ->willReturnCallback(
                function (string $sql, array $params = []) use (&$seen): mixed {
                    if (str_contains($sql, 'SELECT * FROM users WHERE username = ?')) {
                        $seen++;
                        $status = $seen === 1 ? 'active' : 'disabled';
                        return [['id' => 'user-1', 'username' => 'testuser', 'status' => $status]];
                    }
                    if (str_contains($sql, 'UPDATE users SET status')) {
                        return true;
                    }
                    return [];
                }
            );

        $first = $this->repo->findByUsername('testuser');
        $this->assertNotNull($first);
        $this->assertSame('active', $first['status'], 'Precondition: fresh active row');

        $this->repo->setStatus('user-1', 'disabled');

        // RED AT PARENT: the username map kept its own full copy, so this
        // second login lookup served the pre-write 'active' status.
        $second = $this->repo->findByUsername('testuser');
        $this->assertNotNull($second);
        $this->assertSame('disabled', $second['status']);
        $this->assertSame(2, $seen, 'Status write must force a username re-read');
    }

    public function testPasswordUpdateIsObservedByNextUsernameLookup(): void
    {
        $seen = 0;
        $this->db->method('query')
            ->willReturnCallback(
                function (string $sql, array $params = []) use (&$seen): mixed {
                    if (str_contains($sql, 'SELECT * FROM users WHERE username = ?')) {
                        $seen++;
                        $hash = $seen === 1 ? 'db-hash-before' : 'db-hash-after';
                        return [['id' => 'user-1', 'username' => 'testuser', 'password_hash' => $hash]];
                    }
                    if (str_contains($sql, 'UPDATE users SET password_hash')) {
                        return true;
                    }
                    return [];
                }
            );

        $before = $this->repo->findByUsername('testuser');
        $this->assertNotNull($before);
        $this->assertSame('db-hash-before', $before['password_hash']);

        // update() is the M-1 revocation choke point; its hash write must die
        // with the row copy under EVERY lookup shape, not just by-id.
        $this->repo->update('user-1', ['password' => 'fresh-secret']);

        // RED AT PARENT: stale username copy served the pre-update hash — the
        // exact write-then-login hazard the finding names.
        $after = $this->repo->findByUsername('testuser');
        $this->assertNotNull($after);
        $this->assertSame('db-hash-after', $after['password_hash']);
    }

    public function testStaleEmailAliasCannotResolveAfterEmailChange(): void
    {
        $oldSeen = 0;
        $this->db->method('query')
            ->willReturnCallback(
                function (string $sql, array $params = []) use (&$oldSeen): mixed {
                    if (str_contains($sql, 'SELECT * FROM users WHERE email = ?')) {
                        if (($params[0] ?? '') === 'old@x.test') {
                            $oldSeen++;
                            return $oldSeen === 1
                                ? [['id' => 'user-1', 'email' => 'old@x.test']]
                                : [];
                        }
                        if (($params[0] ?? '') === 'new@x.test') {
                            return [['id' => 'user-1', 'email' => 'new@x.test']];
                        }
                        return [];
                    }
                    if (str_contains($sql, 'UPDATE users SET email')) {
                        return true;
                    }
                    return [];
                }
            );

        $first = $this->repo->findByEmail('old@x.test');
        $this->assertNotNull($first, 'Precondition: old email resolves before the change');

        $this->repo->update('user-1', ['email' => 'new@x.test']);

        // RED AT PARENT: the email map kept its own 'old@x.test' row copy, so
        // this lookup served the old email after the row had moved on.
        $this->assertNull($this->repo->findByEmail('old@x.test'));

        $changed = $this->repo->findByEmail('new@x.test');
        $this->assertNotNull($changed);
        $this->assertSame('new@x.test', $changed['email']);
    }

    public function testUpdateLastLoginInvalidatesCachedRow(): void
    {
        $seen = 0;
        $this->db->method('query')
            ->willReturnCallback(
                function (string $sql, array $params = []) use (&$seen): mixed {
                    if (str_contains($sql, 'SELECT * FROM users WHERE id = ?')) {
                        $seen++;
                        $copy = $seen === 1 ? 'copy-a' : 'copy-b';
                        return [['id' => 'user-1', 'username' => $copy, 'last_login' => $seen === 1 ? null : 'now']];
                    }
                    if (str_contains($sql, 'UPDATE users SET last_login')) {
                        return true;
                    }
                    return [];
                }
            );

        $first = $this->repo->findById('user-1');
        $this->assertNotNull($first);
        $this->assertSame('copy-a', $first['username']);

        // updateLastLogin is a write to the users row: login stamps it after
        // the auth read already warmed this instance's cache.
        $this->repo->updateLastLogin('user-1');

        // RED AT PARENT: updateLastLogin invalidated nothing and the second
        // findById served the pre-login copy.
        $second = $this->repo->findById('user-1');
        $this->assertNotNull($second);
        $this->assertSame('copy-b', $second['username']);
        $this->assertSame(2, $seen);
    }

    public function testRevokeTokensBeforeNowInvalidatesCachedRow(): void
    {
        $seen = 0;
        $this->db->method('query')
            ->willReturnCallback(
                function (string $sql, array $params = []) use (&$seen): mixed {
                    if (str_contains($sql, 'SELECT * FROM users WHERE id = ?')) {
                        $seen++;
                        $watermark = $seen === 1 ? null : 'revoked';
                        return [['id' => 'user-1', 'username' => 'testuser', 'tokens_not_valid_after' => $watermark]];
                    }
                    if (str_contains($sql, 'UPDATE users SET tokens_not_valid_after')) {
                        return true;
                    }
                    return [];
                }
            );

        $first = $this->repo->findById('user-1');
        $this->assertNotNull($first);
        $this->assertNull($first['tokens_not_valid_after'], 'Precondition: warmed copy carries no watermark');

        // revokeTokensBeforeNow stamps the watermark on the same row the cache
        // stores; UserRow::forWire keeps the column, so a cached copy can serve
        // a revoked user's stale (NULL) watermark until the 60s TTL expires.
        $this->repo->revokeTokensBeforeNow('user-1');

        // RED AT ANCHOR (no docket on this write path): the cached copy
        // survived the revocation and the next read never reached the DB.
        $rows = (new ReflectionProperty(UserRepository::class, 'cacheById'))->getValue($this->repo);
        $this->assertArrayNotHasKey('user-1', $rows, 'The revocation write must forget the cached copy');

        $second = $this->repo->findById('user-1');
        $this->assertNotNull($second);
        $secondWatermark = $second['tokens_not_valid_after'];
        $this->assertSame('revoked', $secondWatermark, 'Post-revocation read must observe the fresh watermark');
        $this->assertSame(2, $seen, 'A fresh SELECT must be issued after revocation');
    }

    public function testUsernamePathReReadsByUsernameSqlNotByIdAfterInvalidation(): void
    {
        $counts = ['update' => 0, 'username' => 0, 'id' => 0];
        $this->db->method('query')
            ->willReturnCallback(
                function (string $sql, array $params = []) use (&$counts): mixed {
                    if (str_contains($sql, 'UPDATE ')) {
                        $counts['update']++;
                        return true;
                    }
                    if (str_contains($sql, 'WHERE username = ?')) {
                        $counts['username']++;
                    } elseif (str_contains($sql, 'WHERE id = ?')) {
                        $counts['id']++;
                    }
                    return [['id' => 'user-1', 'username' => 'testuser', 'email' => 'a@x.test']];
                }
            );

        $this->repo->findByUsername('testuser');
        $this->repo->setStatus('user-1', 'disabled');
        $this->repo->findByUsername('testuser');

        // The recovery read runs on the ORIGINAL key — WHERE username, never a
        // by-id fetch that would resurrect an identity from a dangling pointer.
        $this->assertSame(2, $counts['username'], 'RED AT PARENT: the stale copy short-circuited the re-read');
        $this->assertSame(0, $counts['id'], 'Invalidation re-reads by username SQL, not by id SQL');
        $this->assertSame(1, $counts['update']);
    }

    // ─────────────────────────────────────────────────────────────────
    // S-server-auth-06: bounded residency (finding phlix-server-auth-045)
    //
    // Same insertion-order LRU contract AuthManagerStatusCacheTest proves
    // for AuthManager::$userStatusCache, applied to the row store and each
    // pointer map. RED AT PARENT: the consts do not exist there (reflection
    // throws) and the maps grew unbounded.
    // ─────────────────────────────────────────────────────────────────

    public function testByIdCacheEvictsOldestRowBeyondBound(): void
    {
        $max = (new ReflectionClassConstant(UserRepository::class, 'CACHE_MAX_ROWS'))->getValue();
        $this->assertIsInt($max);
        $this->assertGreaterThan(0, $max);

        $this->db->method('query')
            ->willReturnCallback(
                function (string $sql, array $params = []): array {
                    if (!str_contains($sql, 'SELECT * FROM users WHERE id = ?')) {
                        return [];
                    }
                    $id = (string) ($params[0] ?? '');
                    return [['id' => $id, 'username' => $id, 'email' => $id . '@x.test']];
                }
            );

        for ($i = 0; $i < $max; $i++) {
            $this->repo->findById('user-' . $i);
        }

        $rowsProp = new ReflectionProperty(UserRepository::class, 'cacheById');
        $rows = $rowsProp->getValue($this->repo);
        $this->assertCount($max, $rows, 'Filling exactly to the cap evicts nothing');

        // Touch the oldest entry so it becomes most-recently-used, then push
        // one row past the cap.
        $this->repo->findById('user-0');
        $this->repo->findById('user-' . $max);

        $keys = array_keys($rowsProp->getValue($this->repo));
        $this->assertCount($max, $keys, 'The cap is a hard ceiling, not a hint');
        $this->assertNotContains('user-1', $keys, 'The coldest untouched row is trimmed first');
        $this->assertContains('user-0', $keys, 'A touched row survives the trim');
        $this->assertContains('user-' . $max, $keys, 'The newest row is retained');
    }

    public function testEmailAliasMapIsCappedBeyondBound(): void
    {
        $cap = (new ReflectionClassConstant(UserRepository::class, 'CACHE_MAX_POINTERS'))->getValue();
        $this->assertIsInt($cap);
        $this->assertGreaterThan(0, $cap);

        $this->db->method('query')
            ->willReturnCallback(
                function (string $sql, array $params = []): array {
                    if (!str_contains($sql, 'SELECT * FROM users WHERE email = ?')) {
                        return [];
                    }
                    $email = (string) ($params[0] ?? '');
                    $local = explode('@', $email)[0];
                    return [['id' => 'user-' . $local, 'email' => $email]];
                }
            );

        for ($i = 0; $i < $cap; $i++) {
            $this->repo->findByEmail('u' . $i . '@x.test');
        }

        $aliasProp = new ReflectionProperty(UserRepository::class, 'cacheByEmail');
        $aliases = $aliasProp->getValue($this->repo);
        $this->assertCount($cap, $aliases);

        /** @var array<string, array<string, mixed>> $aliases */
        $entry = $aliases['u0@x.test'];
        $this->assertSame(['id', 'expires_at'], array_keys($entry), 'An alias stores a pointer, not a row copy');

        // Re-resolving u0 re-appends its pointer (the smaller CACHE_MAX_ROWS
        // had already trimmed its row copy), so the next overflow evicts u1.
        $this->repo->findByEmail('u0@x.test');
        $this->repo->findByEmail('u' . $cap . '@x.test');

        $keys = array_keys($aliasProp->getValue($this->repo));
        $this->assertCount($cap, $keys, 'The pointer maps are bounded LRUs too');
        $this->assertNotContains('u1@x.test', $keys);
        $this->assertContains('u0@x.test', $keys, 'A touched pointer survives the trim');
        $this->assertContains('u' . $cap . '@x.test', $keys);
    }

    public function testUsernameAliasIsAPointerIntoThePrimaryStore(): void
    {
        $this->db->method('query')
            ->willReturnCallback(
                function (string $sql, array $params = []): array {
                    if (!str_contains($sql, 'SELECT * FROM users WHERE username = ?')) {
                        return [];
                    }
                    $username = (string) ($params[0] ?? '');
                    return [['id' => 'user-1', 'username' => $username, 'email' => 'a@x.test']];
                }
            );

        $this->repo->findByUsername('testuser');

        $aliasProp = new ReflectionProperty(UserRepository::class, 'cacheByUsername');
        $aliases = $aliasProp->getValue($this->repo);
        $this->assertArrayHasKey('testuser', $aliases);

        // RED AT PARENT: the username map held a full row copy under this key.
        $entry = $aliases['testuser'];
        $this->assertSame(['id', 'expires_at'], array_keys($entry), 'A username alias stores only a pointer');
        $this->assertSame('user-1', $entry['id']);
        $this->assertGreaterThan(time(), $entry['expires_at']);

        $rowsProp = new ReflectionProperty(UserRepository::class, 'cacheById');
        $this->assertArrayHasKey('user-1', $rowsProp->getValue($this->repo), 'The pointer target holds the row');
    }
}
