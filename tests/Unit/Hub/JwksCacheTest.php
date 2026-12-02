<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Hub;

use PHPUnit\Framework\TestCase;
use Phlix\Hub\JwksCache;
use ReflectionProperty;

class JwksCacheTest extends TestCase
{
    /**
     * @param array<string, mixed> $jwk
     */
    private function agedCache(int $ttl, ?int $maxStaleAge, string $kid, array $jwk, int $ageSeconds): JwksCache
    {
        // S-server-devices-16: JwksCache stamps live on an injectable monotonic
        // clock, so aging is exact — advance the seam instead of backdating
        // entry stamps through reflection.
        $now = 1000.0;

        $cache = new JwksCache(
            $ttl,
            $maxStaleAge,
            static function () use (&$now): float {
                return $now;
            }
        );
        $cache->set($kid, $jwk);
        $now += $ageSeconds;

        return $cache;
    }

    /**
     * @return array<string, array{jwk: array<string, mixed>, stored_at: float, expires_at: float}>
     */
    private function entries(JwksCache $cache): array
    {
        $property = new ReflectionProperty(JwksCache::class, 'cache');

        /** @var array<string, array{jwk: array<string, mixed>, stored_at: float, expires_at: float}> $entries */
        $entries = $property->getValue($cache);

        return $entries;
    }

    public function testGetReturnsCachedJwk(): void
    {
        $cache = new JwksCache(900);
        $jwk = ['kty' => 'OKP', 'crv' => 'Ed25519', 'kid' => 'key-1', 'x' => 'dGhpcyBpcyBhIHRlc3QgcHVibGljIGtleQ=='];

        $cache->set('key-1', $jwk);
        $result = $cache->get('key-1');

        $this->assertEquals($jwk, $result);
    }

    public function testGetReturnsNullOnMiss(): void
    {
        $cache = new JwksCache(900);

        $result = $cache->get('nonexistent');

        $this->assertNull($result);
    }

    public function testGetReturnsNullOnExpiredEntry(): void
    {
        $cache = new JwksCache(0);
        $jwk = ['kty' => 'OKP', 'crv' => 'Ed25519', 'kid' => 'key-1', 'x' => 'dGhpcyBpcyBhIHRlc3QgcHVibGljIGtleQ=='];

        $cache->set('key-1', $jwk);

        $result = $cache->get('key-1');

        $this->assertNull($result);
    }

    public function testInvalidateClearsCache(): void
    {
        $cache = new JwksCache(900);
        $jwk = ['kty' => 'OKP', 'crv' => 'Ed25519', 'kid' => 'key-1', 'x' => 'dGhpcyBpcyBhIHRlc3QgcHVibGljIGtleQ=='];

        $cache->set('key-1', $jwk);
        $cache->invalidate();

        $this->assertNull($cache->get('key-1'));
    }

    public function testGetAllReturnsOnlyNonExpiredEntries(): void
    {
        $cache = new JwksCache(0);
        $jwk1 = ['kty' => 'OKP', 'crv' => 'Ed25519', 'kid' => 'key-1', 'x' => 'dGhpcyBpcyBhIHRlc3QgcHVibGljIGtleQ=='];
        $jwk2 = ['kty' => 'OKP', 'crv' => 'Ed25519', 'kid' => 'key-2', 'x' => 'YW5vdGhlciB0ZXN0IHB1YmxpYyBrZXk='];

        $cache->set('key-1', $jwk1);
        $cache->set('key-2', $jwk2);

        $result = $cache->getAll();

        $this->assertEmpty($result);
    }

    public function testGetAllReturnsCachedEntries(): void
    {
        $cache = new JwksCache(900);
        $jwk1 = ['kty' => 'OKP', 'crv' => 'Ed25519', 'kid' => 'key-1', 'x' => 'dGhpcyBpcyBhIHRlc3QgcHVibGljIGtleQ=='];
        $jwk2 = ['kty' => 'OKP', 'crv' => 'Ed25519', 'kid' => 'key-2', 'x' => 'YW5vdGhlciB0ZXN0IHB1YmxpYyBrZXk='];

        $cache->set('key-1', $jwk1);
        $cache->set('key-2', $jwk2);

        $result = $cache->getAll();

        $this->assertCount(2, $result);
        $this->assertEquals($jwk1, $result['key-1']);
        $this->assertEquals($jwk2, $result['key-2']);
    }

    public function testExpiredEntryIsRetainedForStaleReads(): void
    {
        // TTL 0 makes the entry expire instantly; the stale ceiling is set
        // wide explicitly so the retained-stale law under test is observed
        // deterministically instead of depending on a same-second wall-clock
        // tick (default ceiling would be ttl*2 = 0).
        $cache = new JwksCache(0, 900);
        $jwk = ['kty' => 'OKP', 'crv' => 'Ed25519', 'kid' => 'key-1', 'x' => 'dGhpcyBpcyBhIHRlc3QgcHVibGljIGtleQ=='];
        $cache->set('key-1', $jwk);

        // Fresh read hides it, stale read still serves it (M4 cooldown fallback).
        $this->assertNull($cache->get('key-1'));
        $this->assertEquals($jwk, $cache->getStale('key-1'));
    }

    public function testGetStaleReturnsNullForUnknownKid(): void
    {
        $cache = new JwksCache(900);

        $this->assertNull($cache->getStale('nonexistent'));
    }

    public function testGetStaleReturnsFreshEntryToo(): void
    {
        $cache = new JwksCache(900);
        $jwk = ['kty' => 'OKP', 'crv' => 'Ed25519', 'kid' => 'key-1', 'x' => 'dGhpcyBpcyBhIHRlc3QgcHVibGljIGtleQ=='];
        $cache->set('key-1', $jwk);

        $this->assertEquals($jwk, $cache->getStale('key-1'));
    }

    public function testInvalidateClearsStaleEntries(): void
    {
        $cache = new JwksCache(0);
        $jwk = ['kty' => 'OKP', 'crv' => 'Ed25519', 'kid' => 'key-1', 'x' => 'dGhpcyBpcyBhIHRlc3QgcHVibGljIGtleQ=='];
        $cache->set('key-1', $jwk);
        $cache->invalidate();

        $this->assertNull($cache->getStale('key-1'));
    }

    public function testFetchCooldownTracking(): void
    {
        $cache = new JwksCache(900);

        // Never fetched → not cooling down.
        $this->assertFalse($cache->isFetchCoolingDown(30));

        $cache->noteFetchAttempt();

        // Just attempted → cooling for any positive window.
        $this->assertTrue($cache->isFetchCoolingDown(30));
        // A zero/negative window disables rate-limiting by definition.
        $this->assertFalse($cache->isFetchCoolingDown(0));
        $this->assertFalse($cache->isFetchCoolingDown(-5));
    }

    public function testSetOverwritesExistingEntry(): void
    {
        $cache = new JwksCache(900);
        $jwk1 = ['kty' => 'OKP', 'crv' => 'Ed25519', 'kid' => 'key-1', 'x' => 'dGhpcyBpcyBhIHRlc3QgcHVibGljIGtleQ=='];
        $jwk2 = ['kty' => 'OKP', 'crv' => 'Ed25519', 'kid' => 'key-1', 'x' => 'bmV3IHZhbHVlIGZvciB0aGUgc2FtZSBrZXk='];

        $cache->set('key-1', $jwk1);
        $cache->set('key-1', $jwk2);

        $result = $cache->get('key-1');
        $this->assertEquals($jwk2, $result);
    }

    /**
     * phlix-server-devices-011: the stale-read fallback must be a bounded
     * grace window, not forever. An entry older than maxStaleAge never
     * validates again — and it is dropped, not kept.
     */
    public function testStaleEntryBeyondMaxStaleAgeIsNeverServed(): void
    {
        $jwk = ['kty' => 'OKP', 'crv' => 'Ed25519', 'kid' => 'key-1', 'x' => 'dGhpcyBpcyBhIHRlc3QgcHVibGljIGtleQ=='];
        $cache = $this->agedCache(60, 10, 'key-1', $jwk, 11);

        $this->assertNull($cache->get('key-1'));
        $this->assertNull($cache->getStale('key-1'));
        $this->assertArrayNotHasKey('key-1', $this->entries($cache));
    }

    /**
     * Boundary law: exactly maxStaleAge old is still eligible (strict >),
     * one second beyond is gone for good.
     */
    public function testStaleEntryAtMaxStaleAgeBoundaryServesAndJustBeyondDoesNot(): void
    {
        $jwk = ['kty' => 'OKP', 'crv' => 'Ed25519', 'kid' => 'key-1', 'x' => 'dGhpcyBpcyBhIHRlc3QgcHVibGljIGtleQ=='];

        $inside = $this->agedCache(60, 10, 'key-1', $jwk, 10);
        $this->assertEquals($jwk, $inside->getStale('key-1'));

        $outside = $this->agedCache(60, 10, 'key-1', $jwk, 11);
        $this->assertNull($outside->getStale('key-1'));
    }

    /**
     * The documented default ceiling is 2 x TTL (900s key freshness ->
     * 1800s revocation grace): inside still serves, outside never does.
     */
    public function testDefaultMaxStaleAgeIsTwiceTtl(): void
    {
        $jwk = ['kty' => 'OKP', 'crv' => 'Ed25519', 'kid' => 'key-1', 'x' => 'dGhpcyBpcyBhIHRlc3QgcHVibGljIGtleQ=='];

        $inside = $this->agedCache(300, null, 'key-1', $jwk, 595);
        $this->assertEquals($jwk, $inside->getStale('key-1'));

        $outside = $this->agedCache(300, null, 'key-1', $jwk, 605);
        $this->assertNull($outside->getStale('key-1'));
    }

    /**
     * Memory growth clause: a set() purges beyond-age entries instead of
     * letting dead stale entries accumulate forever.
     */
    public function testSetPurgesBeyondAgeEntries(): void
    {
        $old = ['kty' => 'OKP', 'crv' => 'Ed25519', 'kid' => 'old', 'x' => 'Zm9yIG9sZCB0aW55IGtleQ=='];
        $new = ['kty' => 'OKP', 'crv' => 'Ed25519', 'kid' => 'new', 'x' => 'Zm9yIG5ldyB0aW55IGtleQ=='];

        $cache = $this->agedCache(60, 10, 'old', $old, 11);
        $cache->set('new', $new);

        $entries = $this->entries($cache);
        $this->assertArrayNotHasKey('old', $entries);
        $this->assertArrayHasKey('new', $entries);
    }

    /**
     * getAll() is an access path too: beyond-age entries disappear there as
     * well (they can never serve anything again).
     */
    public function testGetAllDropsBeyondAgeEntries(): void
    {
        $aged = ['kty' => 'OKP', 'crv' => 'Ed25519', 'kid' => 'aged', 'x' => 'YWdlZCBrZXkgbWF0ZXJpYWw='];
        $fresh = ['kty' => 'OKP', 'crv' => 'Ed25519', 'kid' => 'fresh', 'x' => 'ZnJlc2gga2V5IG1hdGVyaWFs'];

        $cache = $this->agedCache(60, 10, 'aged', $aged, 11);
        $cache->set('fresh', $fresh);

        $this->assertArrayNotHasKey('aged', $cache->getAll());
        $this->assertEquals(['fresh' => $fresh], $cache->getAll());
    }

    /**
     * getStale() drops the offending entry as it refuses it — a later
     * re-check cannot resurrect it.
     */
    public function testGetStalePurgesTheEntryItRefuses(): void
    {
        $jwk = ['kty' => 'OKP', 'crv' => 'Ed25519', 'kid' => 'key-1', 'x' => 'dGhpcyBpcyBhIHRlc3QgcHVibGljIGtleQ=='];
        $cache = $this->agedCache(60, 10, 'key-1', $jwk, 11);

        $this->assertNull($cache->getStale('key-1'));
        $this->assertNull($cache->getStale('key-1'));
        $this->assertSame([], $this->entries($cache));
    }

    /**
     * S-server-devices-16: entries are stamped on the monotonic clock, not the
     * wall clock — process-uptime seconds sit far below the epoch, and the TTL
     * still spans exactly the configured interval in that domain.
     */
    public function testStampsLiveOnTheMonotonicClockNotTheWallClock(): void
    {
        $cache = new JwksCache(900);
        $jwk = ['kty' => 'OKP', 'crv' => 'Ed25519', 'kid' => 'key-1', 'x' => 'dGhpcyBpcyBhIHRlc3QgcHVibGljIGtleQ=='];
        $cache->set('key-1', $jwk);

        $entry = $this->entries($cache)['key-1'];

        $this->assertLessThan(time(), $entry['stored_at']);
        $this->assertEqualsWithDelta(900.0, $entry['expires_at'] - $entry['stored_at'], 0.01);
    }

    /**
     * The now-seam alone drives fresh/stale/cooldown boundaries: expiry fires
     * exactly at ttl on the seam, the stale ceiling is enforced there (entry
     * dropped on refusal), and the cooldown window releases on seam movement
     * only — no wall-clock tick can shift any of these branches.
     */
    public function testSeamDrivesExpiryWithoutWallInfluence(): void
    {
        $now = 1000.0;
        $cache = new JwksCache(
            60,
            120,
            static function () use (&$now): float {
                return $now;
            }
        );
        $jwk = ['kty' => 'OKP', 'crv' => 'Ed25519', 'kid' => 'key-1', 'x' => 'dGhpcyBpcyBhIHRlc3QgcHVibGljIGtleQ=='];
        $cache->set('key-1', $jwk);

        $now = 1059.9;
        $this->assertEquals($jwk, $cache->get('key-1'));

        $now = 1060.0;
        $this->assertNull($cache->get('key-1'));
        $this->assertEquals($jwk, $cache->getStale('key-1'));

        $now = 1120.1;
        $cache->noteFetchAttempt();
        $this->assertTrue($cache->isFetchCoolingDown(30));

        // Stale ceiling (stored 1000 + 120) passed: refused and purged.
        $this->assertNull($cache->getStale('key-1'));
        $this->assertArrayNotHasKey('key-1', $this->entries($cache));

        // Cooldown releases purely on seam movement: 30.1s > 30s window.
        $now = 1150.2;
        $this->assertFalse($cache->isFetchCoolingDown(30));
    }
}
