<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Oidc;

use Phlix\Plugins\Oidc\DbOidcStateStore;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

final class DbOidcStateStoreTest extends TestCase
{
    public function testPutStoresStateInDatabase(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->stringContains('INSERT INTO oauth_state_store'),
                $this->callback(function ($params): bool {
                    return is_array($params)
                        && count($params) === 5
                        && is_string($params[0])
                        && $params[1] === 'oidc'
                        && $params[2] === 'test-state'
                        && is_string($params[3])
                        && is_int($params[4]);
                })
            )
            ->willReturn(true);

        $store = new DbOidcStateStore($db, 600);
        $store->put('test-state', 'test-verifier', 'test-nonce');
    }

    public function testPutWithCustomTtl(): void
    {
        $capturedParams = null;
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->willReturnCallback(function ($sql, $params) use (&$capturedParams): bool {
                $capturedParams = $params;
                return true;
            });

        $customTtl = 300;
        $store = new DbOidcStateStore($db, $customTtl);
        $store->put('state1', 'verifier1', 'nonce1');

        $this->assertIsArray($capturedParams);
        $expectedExpiry = time() + $customTtl;
        $this->assertGreaterThanOrEqual($expectedExpiry - 2, $capturedParams[4]);
        $this->assertLessThanOrEqual($expectedExpiry + 2, $capturedParams[4]);
    }

    public function testPutThrowsRuntimeExceptionOnInsertFailure(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->willReturn(false);

        $store = new DbOidcStateStore($db, 600);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Failed to persist OIDC state to database');
        $store->put('state', 'verifier', 'nonce');
    }

    public function testConsumeReturnsStoredEntry(): void
    {
        $callCount = 0;
        $db = $this->createMock(Connection::class);

        $db->expects($this->once())->method('beginTrans');
        $db->expects($this->once())->method('commitTrans');

        $db->method('query')
            ->willReturnCallback(function ($sql) use (&$callCount): array|bool {
                $callCount++;
                if ($callCount === 1) {
                    // SELECT query
                    return [[
                        'data' => json_encode([
                            'code_verifier' => 'stored-verifier',
                            'nonce' => 'stored-nonce',
                        ]),
                    ]];
                }
                // DELETE for consume + cleanup (2 calls with DELETE)
                return true;
            });

        $store = new DbOidcStateStore($db, 600);
        $result = $store->consume('test-state');

        $this->assertSame([
            'code_verifier' => 'stored-verifier',
            'nonce' => 'stored-nonce',
        ], $result);
    }

    /**
     * phlix-server-auth-011 — the OIDC store must consume ATOMICALLY, exactly as
     * its OAuth2 sibling was hardened (S48 review r1, Finding 11): the SELECT
     * inside the transaction takes a `FOR UPDATE` row lock, so two concurrent
     * callbacks carrying the same state cannot both read it before either DELETE
     * lands. RED at the parent: the pre-port SELECT was a single non-locking
     * line (this is the shape pin the real-MySQL two-connection test in
     * {@see \Phlix\Tests\Integration\Plugins\Oidc\DbOidcStateStoreRealDbTest}
     * cannot itself supply in a single-threaded harness).
     */
    public function testConsumeLocksTheRowForUpdateInsideTheTransaction(): void
    {
        $sqls = [];
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())->method('beginTrans');
        $db->expects($this->once())->method('commitTrans');
        $db->method('query')->willReturnCallback(
            function (string $sql) use (&$sqls): array|bool {
                $sqls[] = $sql;
                if (str_starts_with($sql, 'SELECT')) {
                    return [['data' => json_encode(['code_verifier' => 'v1', 'nonce' => 'n1'])]];
                }
                return true;
            }
        );

        $store = new DbOidcStateStore($db, 600);
        $entry = $store->consume('state-1');

        $this->assertNotNull($entry);
        $this->assertSame('v1', $entry['code_verifier']);

        $select = $sqls[0] ?? '';
        $this->assertStringStartsWith('SELECT', $select);
        $this->assertStringContainsString(
            'FOR UPDATE',
            $select,
            'the one-shot guarantee needs a row lock, otherwise a state can be consumed twice',
        );
        // The DELETE must follow in the same transaction.
        $this->assertStringContainsString('DELETE FROM oauth_state_store', $sqls[1] ?? '');
    }

    public function testConsumeReturnsNullForUnknownState(): void
    {
        $db = $this->createMock(Connection::class);

        $db->expects($this->once())->method('beginTrans');
        $db->expects($this->once())->method('rollBackTrans');

        // SELECT returns empty, then cleanup
        $db->method('query')->willReturnOnConsecutiveCalls([], true);

        $store = new DbOidcStateStore($db, 600);
        $result = $store->consume('unknown-state');

        $this->assertNull($result);
    }

    public function testConsumeReturnsNullForExpiredEntry(): void
    {
        $db = $this->createMock(Connection::class);

        $db->expects($this->once())->method('beginTrans');
        $db->expects($this->once())->method('rollBackTrans');

        // SELECT with expires_at check returns empty, then cleanup
        $db->method('query')->willReturnOnConsecutiveCalls([], true);

        $store = new DbOidcStateStore($db, 600);
        $result = $store->consume('expired-state');

        $this->assertNull($result);
    }

    public function testConsumeIsOneShotSecondConsumeReturnsNull(): void
    {
        $callCount = 0;
        $db = $this->createMock(Connection::class);

        $db->method('beginTrans');
        $db->method('rollBackTrans');
        $db->method('commitTrans');

        $db->method('query')
            ->willReturnCallback(function ($sql) use (&$callCount): array|bool {
                $callCount++;
                if ($callCount === 1) {
                    // First SELECT - returns entry
                    return [[
                        'data' => json_encode([
                            'code_verifier' => 'verifier',
                            'nonce' => 'nonce',
                        ]),
                    ]];
                }
                if ($callCount === 2) {
                    // DELETE for consume
                    return true;
                }
                if ($callCount === 3) {
                    // Second SELECT - entry already consumed
                    return [];
                }
                // Third DELETE for cleanup
                return true;
            });

        $store = new DbOidcStateStore($db, 600);

        $result1 = $store->consume('state');
        $this->assertNotNull($result1);

        $result2 = $store->consume('state');
        $this->assertNull($result2);
    }

    public function testConsumeCleansUpExpiredEntries(): void
    {
        $callCount = 0;
        $db = $this->createMock(Connection::class);

        $db->expects($this->once())->method('beginTrans');
        $db->expects($this->once())->method('commitTrans');

        $db->method('query')
            ->willReturnCallback(function ($sql) use (&$callCount): array|bool {
                $callCount++;
                if ($callCount === 1) {
                    return [[
                        'data' => json_encode([
                            'code_verifier' => 'verifier',
                            'nonce' => 'nonce',
                        ]),
                    ]];
                }
                return true;
            });

        $store = new DbOidcStateStore($db, 600);
        $store->consume('state');

        // Verify cleanup was called (callCount should be >= 3: SELECT, DELETE, cleanup)
        $this->assertGreaterThanOrEqual(3, $callCount);
    }

    public function testConsumeRollsBackOnException(): void
    {
        $callCount = 0;
        $db = $this->createMock(Connection::class);

        $db->expects($this->once())->method('beginTrans');
        $db->expects($this->once())->method('rollBackTrans');

        // First query (SELECT) throws, subsequent queries (cleanup) succeed
        $db->method('query')
            ->willReturnCallback(function ($sql) use (&$callCount): bool {
                $callCount++;
                if ($callCount === 1) {
                    throw new \PDOException('Database error');
                }
                return true;
            });

        $store = new DbOidcStateStore($db, 600);
        $result = $store->consume('state');

        $this->assertNull($result);
    }

    public function testDefaultTtlIs600Seconds(): void
    {
        $capturedParams = null;
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->willReturnCallback(function ($sql, $params) use (&$capturedParams): bool {
                $capturedParams = $params;
                return true;
            });

        $store = new DbOidcStateStore($db);
        $store->put('state', 'verifier', 'nonce');

        $this->assertIsArray($capturedParams);
        $expectedExpiry = time() + 600;
        $this->assertGreaterThanOrEqual($expectedExpiry - 2, $capturedParams[4]);
        $this->assertLessThanOrEqual($expectedExpiry + 2, $capturedParams[4]);
    }

    public function testNegativeTtlIsIgnored(): void
    {
        $capturedParams = null;
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->willReturnCallback(function ($sql, $params) use (&$capturedParams): bool {
                $capturedParams = $params;
                return true;
            });

        $store = new DbOidcStateStore($db, -100);
        $store->put('state', 'verifier', 'nonce');

        $this->assertIsArray($capturedParams);
        $expectedExpiry = time() + 600;
        $this->assertGreaterThanOrEqual($expectedExpiry - 2, $capturedParams[4]);
        $this->assertLessThanOrEqual($expectedExpiry + 2, $capturedParams[4]);
    }

    public function testConsumeWithEmptyCodeVerifierReturnsNull(): void
    {
        $db = $this->createMock(Connection::class);

        $db->expects($this->once())->method('beginTrans');
        $db->expects($this->once())->method('rollBackTrans');

        // SELECT returns entry with empty code_verifier, then cleanup
        $db->method('query')->willReturnOnConsecutiveCalls(
            [['data' => json_encode(['code_verifier' => '', 'nonce' => 'nonce'])]],
            true,
            true  // cleanup
        );

        $store = new DbOidcStateStore($db, 600);
        $result = $store->consume('state');

        $this->assertNull($result);
    }

    public function testConsumeWithMissingCodeVerifierReturnsNull(): void
    {
        $db = $this->createMock(Connection::class);

        $db->expects($this->once())->method('beginTrans');
        $db->expects($this->once())->method('rollBackTrans');

        // SELECT returns entry without code_verifier, then cleanup
        $db->method('query')->willReturnOnConsecutiveCalls(
            [['data' => json_encode(['nonce' => 'nonce'])]],
            true,
            true  // cleanup
        );

        $store = new DbOidcStateStore($db, 600);
        $result = $store->consume('state');

        $this->assertNull($result);
    }

    public function testImplementsOidcStateStoreInterface(): void
    {
        $db = $this->createMock(Connection::class);
        $store = new DbOidcStateStore($db, 600);

        $this->assertInstanceOf(\Phlix\Plugins\Oidc\OidcStateStore::class, $store);
    }

    /**
     * S131 — the `null` arm, driven through production.
     *
     * `put()` guards its INSERT so an unpersisted state is never handed back to
     * the caller as if it had been stored — if it were, the OAuth callback
     * would later find no row and fail the flow with a misleading error.
     *
     * The guard used to read `$result === false`, a value
     * `Workerman\MySQL\Connection::query()` cannot produce (it THROWS on a
     * real error). `null` is the falsy value it DOES return for a zero-row
     * INSERT, and for any statement whose leading keyword it fails to
     * recognise — a heredoc reformat is enough
     * ({@see \Phlix\Shared\Database\WriteResult} trap 3).
     *
     * Deleting `|| $result === null` from `WriteResult::wroteNothing()` turns
     * this RED.
     *
     * @return void
     */
    public function test_put_throws_when_the_insert_wrote_nothing_null(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn(null);

        $store = new DbOidcStateStore($db, 600);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Failed to persist OIDC state to database');
        $store->put('state', 'verifier', 'nonce');
    }

    /**
     * 🔴 S131 — `'0'` is a SUCCESSFUL insert and must NOT throw.
     *
     * `oauth_state_store.id` is a `CHAR(36)` UUID minted in PHP with no
     * `AUTO_INCREMENT` column, so `PDO::lastInsertId()` answers the string
     * `'0'` — which is FALSY. "Simplifying" this guard to `if (!$result)`
     * would make every single successfully-stored state throw, i.e. every
     * OAuth login would 500 at the authorize step.
     *
     * @return void
     */
    public function test_a_successful_insert_returning_the_falsy_string_zero_does_not_throw(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn('0');

        $store = new DbOidcStateStore($db, 600);

        $store->put('state', 'verifier', 'nonce');

        $this->addToAssertionCount(1); // reaching here without a throw IS the assertion
    }

    /**
     * E-09 cohort-5b oracle: same `data`-column grammar across the
     * driver-reachable domain for the OIDC store (RowMap::nullableStr fold is
     * byte-identical; green before AND after the fold — that is the proof).
     */
    public function test_consume_data_column_grammar_across_input_types(): void
    {
        $vectors = [
            ['data' => json_encode(['code_verifier' => 'v9', 'nonce' => 'n9']), 'expect' => 'v9'],
            ['data' => '{}', 'expect' => null],
            ['data' => 'nope', 'expect' => null],
            ['data' => null, 'expect' => null],
            ['data' => 42, 'expect' => null],
            ['data' => [], 'expect' => null],
            ['absent' => true, 'expect' => null],
        ];

        foreach ($vectors as $i => $vector) {
            $row = ($vector['absent'] ?? false) ? [] : ['data' => $vector['data']];
            $db = $this->createMock(Connection::class);
            $db->method('query')->willReturnCallback(
                static fn (string $sql): array|bool => str_starts_with($sql, 'SELECT') ? [$row] : true
            );

            $entry = (new DbOidcStateStore($db))->consume('state-' . $i);

            if ($vector['expect'] === null) {
                $this->assertNull($entry, 'vector ' . $i);
            } else {
                $this->assertNotNull($entry, 'vector ' . $i);
                $this->assertSame($vector['expect'], $entry['code_verifier'], 'vector ' . $i);
            }
        }
    }
}
