<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Auth\WebAuthn;

use Error;
use PHPUnit\Framework\TestCase;
use Phlix\Auth\WebAuthn\WebAuthnChallengeStore;
use RuntimeException;
use Throwable;
use TypeError;
use Workerman\MySQL\Connection;

/**
 * Unit tests for {@see WebAuthnChallengeStore} (phlix-server-auth-033).
 *
 * consume() runs BEGIN → SELECT ... FOR UPDATE → DELETE → COMMIT. Every
 * early-return miss path already rolled back; what this file pins is the
 * THROW path: any Throwable escaping the locked read or the DELETE — not
 * just RuntimeException — must roll the transaction back and then rethrow
 * the original. A leaked BEGIN under `FOR UPDATE` would hand the next
 * borrower of the pooled connection a dangling transaction holding the
 * challenge row's lock, and a swallowed failure returning false would lie
 * ("invalid challenge") about what was actually a storage fault.
 *
 * The recorder asserts the transaction protocol as an ordered operation
 * list, so "no leaked txn" means every failing sequence ends on exactly
 * one `rollback` with no `commit`, and the happy path ends on `commit`.
 */
final class WebAuthnChallengeStoreTest extends TestCase
{
    private const CHALLENGE = 'test-challenge-value';
    private const PRINCIPAL = 'user-1';

    /** @var list<string> Ordered begin/commit/rollback operations observed. */
    private array $ops = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->ops = [];
    }

    /**
     * Connection double whose transaction calls are recorded in $this->ops.
     *
     * @param callable(string, array<mixed>): mixed $onQuery
     */
    private function recorderConnection(callable $onQuery): Connection
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /** @param array<mixed> $params */
            function (string $sql, array $params = []) use ($onQuery): mixed {
                return $onQuery($sql, $params);
            }
        );
        $db->method('beginTrans')->willReturnCallback(
            function () {
                $this->ops[] = 'begin';
                return true;
            }
        );
        $db->method('commitTrans')->willReturnCallback(
            function () {
                $this->ops[] = 'commit';
                return true;
            }
        );
        $db->method('rollBackTrans')->willReturnCallback(
            function () {
                $this->ops[] = 'rollback';
                return true;
            }
        );

        return $db;
    }

    /**
     * Standing live-row SELECT answer for (SCOPE_REGISTER, PRINCIPAL).
     *
     * @return array<int, array<string, string>>
     */
    private function liveRow(): array
    {
        return [[
            'data' => (string) json_encode([
                'scope' => WebAuthnChallengeStore::SCOPE_REGISTER,
                'principal' => self::PRINCIPAL,
            ]),
        ]];
    }

    /**
     * Run consume() capturing — not suppressing — whatever it throws.
     */
    private function catchConsume(WebAuthnChallengeStore $store): ?Throwable
    {
        try {
            $store->consume(self::CHALLENGE, WebAuthnChallengeStore::SCOPE_REGISTER, self::PRINCIPAL);
            return null;
        } catch (Throwable $e) {
            return $e;
        }
    }

    public function test_successful_consume_commits_and_returns_true(): void
    {
        $db = $this->recorderConnection(
            function (string $sql) {
                if (str_contains($sql, 'SELECT')) {
                    return $this->liveRow();
                }
                return 1;
            }
        );

        $store = new WebAuthnChallengeStore($db);

        self::assertTrue($store->consume(self::CHALLENGE, WebAuthnChallengeStore::SCOPE_REGISTER, self::PRINCIPAL));
        self::assertSame(['begin', 'commit'], $this->ops);
    }

    public function test_missing_row_rolls_back_and_returns_false(): void
    {
        $db = $this->recorderConnection(
            function (string $sql) {
                return str_contains($sql, 'SELECT') ? [] : 1;
            }
        );

        $store = new WebAuthnChallengeStore($db);

        self::assertFalse($store->consume(self::CHALLENGE, WebAuthnChallengeStore::SCOPE_REGISTER, self::PRINCIPAL));
        self::assertSame(['begin', 'rollback'], $this->ops);
    }

    public function test_empty_challenge_short_circuits_without_opening_a_transaction(): void
    {
        $db = $this->recorderConnection(
            function (string $sql) {
                self::fail('query() must never run for the empty-challenge guard: ' . $sql);
            }
        );

        $store = new WebAuthnChallengeStore($db);

        self::assertFalse($store->consume('', WebAuthnChallengeStore::SCOPE_REGISTER, self::PRINCIPAL));
        self::assertSame([], $this->ops);
    }

    public function test_runtime_exception_from_delete_rolls_back_then_rethrows_original(): void
    {
        $injected = new RuntimeException('simulated driver failure on DELETE');
        $db = $this->recorderConnection(
            function (string $sql) use ($injected) {
                if (str_contains($sql, 'SELECT')) {
                    return $this->liveRow();
                }
                throw $injected;
            }
        );

        $store = new WebAuthnChallengeStore($db);
        $thrown = $this->catchConsume($store);

        self::assertSame($injected, $thrown);
        self::assertSame(['begin', 'rollback'], $this->ops);
    }

    /**
     * The hardened arm (phlix-server-auth-033): an Error — which the old
     * RuntimeException-only catch let escape with the BEGIN still open —
     * must unwind the transaction and still surface unchanged.
     */
    public function test_error_from_delete_rolls_back_then_rethrows_original(): void
    {
        $injected = new Error('injected engine failure on DELETE');
        $db = $this->recorderConnection(
            function (string $sql) use ($injected) {
                if (str_contains($sql, 'SELECT')) {
                    return $this->liveRow();
                }
                throw $injected;
            }
        );

        $store = new WebAuthnChallengeStore($db);
        $thrown = $this->catchConsume($store);

        self::assertSame($injected, $thrown);
        self::assertSame(['begin', 'rollback'], $this->ops);
    }

    /**
     * The locked read is inside the same transaction: a TypeError there
     * (any Throwable below the DELETE) must unwind identically.
     */
    public function test_type_error_from_locked_select_rolls_back_then_rethrows(): void
    {
        $injected = new TypeError('injected failure on locked SELECT');
        $db = $this->recorderConnection(
            function (string $sql) use ($injected) {
                if (str_contains($sql, 'SELECT')) {
                    throw $injected;
                }
                return 1;
            }
        );

        $store = new WebAuthnChallengeStore($db);
        $thrown = $this->catchConsume($store);

        self::assertSame($injected, $thrown);
        self::assertSame(['begin', 'rollback'], $this->ops);
    }

    /**
     * A rollback that itself complains must not mask the original failure:
     * the caller receives the injected Error, not the rollback noise.
     */
    public function test_rollback_complaint_cannot_mask_the_original_error(): void
    {
        $injected = new Error('original DELETE failure');
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql) use ($injected): mixed {
                if (str_contains($sql, 'SELECT')) {
                    return $this->liveRow();
                }
                throw $injected;
            }
        );
        $db->method('beginTrans')->willReturnCallback(
            function () {
                $this->ops[] = 'begin';
                return true;
            }
        );
        $db->method('rollBackTrans')->willReturnCallback(
            function () {
                $this->ops[] = 'rollback';
                throw new RuntimeException('rollback noise');
            }
        );

        $store = new WebAuthnChallengeStore($db);
        $thrown = $this->catchConsume($store);

        self::assertSame($injected, $thrown);
        self::assertSame(['begin', 'rollback'], $this->ops);
    }
}
