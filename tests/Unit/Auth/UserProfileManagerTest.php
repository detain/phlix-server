<?php

namespace Phlix\Tests\Unit\Auth;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Phlix\Auth\UserProfileManager;
use Workerman\MySQL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

class UserProfileManagerTest extends TestCase
{
    private UserProfileManager $manager;
    /** @var Connection&MockObject */
    private Connection $db;

    #[\Override]
    protected function setUp(): void
    {
        $this->db = $this->createMock(Connection::class);
        $this->manager = new UserProfileManager($this->db);
    }

    public function testFindByIdReturnsNullWhenNotFound(): void
    {
        $this->db->method('query')->willReturn([]);

        $result = $this->manager->findById('non-existent-id');

        $this->assertNull($result);
    }

    public function testFindByIdReturnsProfileWhenFound(): void
    {
        $this->db->method('query')->willReturn([
            [
                'id' => 'profile-1',
                'user_id' => 'user-1',
                'name' => 'Kids Profile',
                'avatar_url' => null,
                'is_active' => true,
                'is_admin' => false,
                'created_at' => '2024-01-01 00:00:00',
                'updated_at' => '2024-01-01 00:00:00',
                'content_rating' => 'G',
            ]
        ]);

        $result = $this->manager->findById('profile-1');

        $this->assertIsArray($result);
        $this->assertEquals('profile-1', $result['id']);
        $this->assertEquals('Kids Profile', $result['name']);
        $this->assertTrue($result['is_active']);
    }

    /**
     * FINDING 2: hydrateProfile() must expose the client-facing `rating` int as
     * the CANONICAL 0-based rank of the profile's content_rating (a KEY lookup
     * into RATING_ORDER, with NO `-1` offset). The old array_search-against-int
     * code always missed and defaulted every profile to 6.
     */
    #[DataProvider('profileRatingRankCases')]
    public function testFindByIdExposesCanonicalRatingRank(string $contentRating, int $expectedRank): void
    {
        $this->db->method('query')->willReturn([
            [
                'id' => 'profile-1',
                'user_id' => 'user-1',
                'name' => 'Profile',
                'avatar_url' => null,
                'is_active' => true,
                'is_admin' => false,
                'created_at' => '2024-01-01 00:00:00',
                'updated_at' => '2024-01-01 00:00:00',
                'content_rating' => $contentRating,
            ]
        ]);

        // findByIdWithSettings() runs the row through hydrateProfile().
        $result = $this->manager->findByIdWithSettings('profile-1');

        $this->assertIsArray($result);
        $this->assertSame($expectedRank, $result['rating']);
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function profileRatingRankCases(): array
    {
        return [
            'G is 0' => ['G', 0],
            'PG is 2' => ['PG', 2],
            'PG-13 is 3' => ['PG-13', 3],
            'TV-14 is 3' => ['TV-14', 3],
            'R is 4' => ['R', 4],
            'TV-MA is 4' => ['TV-MA', 4],
            'NC-17 is 5' => ['NC-17', 5],
            'X is 6' => ['X', 6],
            'UNRATED is 7' => ['UNRATED', 7],
        ];
    }

    public function testFindByIdDefaultsUnknownRatingToUnratedRank(): void
    {
        // An unrecognized content_rating defaults to the most-restrictive
        // UNRATED rank (7), not a lenient value.
        $this->db->method('query')->willReturn([
            [
                'id' => 'profile-1',
                'user_id' => 'user-1',
                'name' => 'Profile',
                'avatar_url' => null,
                'is_active' => true,
                'is_admin' => false,
                'created_at' => '2024-01-01 00:00:00',
                'updated_at' => '2024-01-01 00:00:00',
                'content_rating' => 'BOGUS',
            ]
        ]);

        $result = $this->manager->findByIdWithSettings('profile-1');

        $this->assertIsArray($result);
        $this->assertSame(7, $result['rating']);
    }

    public function testFindByUserIdReturnsAllProfiles(): void
    {
        $this->db->method('query')->willReturn([
            [
                'id' => 'profile-1',
                'user_id' => 'user-1',
                'name' => 'Profile 1',
                'avatar_url' => null,
                'is_active' => true,
                'is_admin' => true,
                'created_at' => '2024-01-01 00:00:00',
                'updated_at' => '2024-01-01 00:00:00',
                'content_rating' => 'R',
            ],
            [
                'id' => 'profile-2',
                'user_id' => 'user-1',
                'name' => 'Profile 2',
                'avatar_url' => null,
                'is_active' => false,
                'is_admin' => false,
                'created_at' => '2024-01-01 00:00:00',
                'updated_at' => '2024-01-01 00:00:00',
                'content_rating' => 'PG',
            ],
        ]);

        $result = $this->manager->findByUserId('user-1');

        $this->assertCount(2, $result);
        $this->assertEquals('profile-1', $result[0]['id']);
        $this->assertEquals('profile-2', $result[1]['id']);
    }

    public function testGetActiveProfileReturnsActiveProfile(): void
    {
        $this->db->method('query')->willReturn([
            [
                'id' => 'profile-1',
                'user_id' => 'user-1',
                'name' => 'Active Profile',
                'avatar_url' => null,
                'is_active' => true,
                'is_admin' => true,
                'created_at' => '2024-01-01 00:00:00',
                'updated_at' => '2024-01-01 00:00:00',
                'content_rating' => 'R',
            ]
        ]);

        $result = $this->manager->getActiveProfile('user-1');

        $this->assertIsArray($result);
        $this->assertTrue($result['is_active']);
        $this->assertEquals('Active Profile', $result['name']);
    }

    public function testGetActiveProfileReturnsNullWhenNoActiveProfile(): void
    {
        $this->db->method('query')->willReturn([]);

        $result = $this->manager->getActiveProfile('user-1');

        $this->assertNull($result);
    }

    public function testCreateProfileSuccessfully(): void
    {
        $this->db->method('query')
            ->willReturnCallback(function ($sql, $params) {
                if (strpos($sql, 'COUNT(*)') !== false) {
                    return [['count' => 0]];
                }
                return [];
            });

        $id = $this->manager->create('user-1', [
            'name' => 'New Profile',
            'content_rating' => 'PG',
        ]);

        $this->assertNotEmpty($id);
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{4}[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}[0-9a-f]{4}[0-9a-f]{4}$/',
            $id
        );
    }

    public function testCreateProfileThrowsExceptionWhenMaxReached(): void
    {
        $this->db->method('query')->willReturn([['count' => UserProfileManager::MAX_PROFILES_PER_USER]]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Maximum number of profiles');

        $this->manager->create('user-1', ['name' => 'Too Many Profiles']);
    }

    public function testCreateProfileThrowsExceptionForInvalidName(): void
    {
        $this->db->method('query')->willReturn([['count' => 0]]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Profile name must be 1-100 characters');

        $this->manager->create('user-1', ['name' => '']);
    }

    public function testUpdateProfile(): void
    {
        $capturedSql = [];
        $this->db->method('query')
            ->willReturnCallback(function ($sql) use (&$capturedSql) {
                $capturedSql[] = $sql;
                if (strpos($sql, 'SELECT') !== false) {
                    return [[
                        'id' => 'profile-1',
                        'user_id' => 'user-1',
                        'name' => 'Old Name',
                        'avatar_url' => null,
                        'is_active' => false,
                        'is_admin' => false,
                        'created_at' => '2024-01-01 00:00:00',
                        'updated_at' => '2024-01-01 00:00:00',
                    ]];
                }
                return [];
            });

        $this->manager->update('profile-1', ['name' => 'New Name']);

        // update() reads the profile to confirm it exists, then issues the UPDATE
        $this->assertGreaterThanOrEqual(2, count($capturedSql));
    }

    public function testUpdateProfileThrowsExceptionWhenNotFound(): void
    {
        $this->db->method('query')->willReturn([]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Profile not found');

        $this->manager->update('non-existent', ['name' => 'New Name']);
    }

    public function testSwitchProfile(): void
    {
        $this->db->method('query')
            ->willReturnCallback(function ($sql) {
                if (strpos($sql, 'SELECT') !== false) {
                    return [[
                        'id' => 'profile-1',
                        'user_id' => 'user-1',
                        'name' => 'Profile 1',
                        'avatar_url' => null,
                        'is_active' => false,
                        'is_admin' => false,
                        'created_at' => '2024-01-01 00:00:00',
                        'updated_at' => '2024-01-01 00:00:00',
                    ]];
                }
                return [];
            });

        $result = $this->manager->switchProfile('user-1', 'profile-1');

        $this->assertTrue($result);
    }

    public function testSwitchProfileReturnsFalseWhenProfileNotOwned(): void
    {
        $this->db->method('query')->willReturn([
            [
                'id' => 'profile-1',
                'user_id' => 'other-user',
                'name' => 'Profile 1',
                'avatar_url' => null,
                'is_active' => false,
                'is_admin' => false,
                'created_at' => '2024-01-01 00:00:00',
                'updated_at' => '2024-01-01 00:00:00',
            ]
        ]);

        $result = $this->manager->switchProfile('user-1', 'profile-1');

        $this->assertFalse($result);
    }

    public function testDeleteProfile(): void
    {
        $capturedSql = [];
        $this->db->method('query')
            ->willReturnCallback(function ($sql) use (&$capturedSql) {
                $capturedSql[] = $sql;
                if (strpos($sql, 'SELECT') !== false) {
                    return [[
                        'id' => 'profile-1',
                        'user_id' => 'user-1',
                        'name' => 'Profile 1',
                        'avatar_url' => null,
                        'is_active' => false,
                        'is_admin' => false,
                        'created_at' => '2024-01-01 00:00:00',
                        'updated_at' => '2024-01-01 00:00:00',
                    ]];
                }
                return [];
            });

        $this->manager->delete('profile-1');

        // delete() reads the profile to confirm it exists, then issues the delete
        $this->assertGreaterThanOrEqual(2, count($capturedSql));
    }

    public function testDeleteProfileThrowsExceptionWhenNotFound(): void
    {
        $this->db->method('query')->willReturn([]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Profile not found');

        $this->manager->delete('non-existent');
    }

    public function testVerifyPinFailsClosedWhenNoPinSet(): void
    {
        // S81: the old contract returned TRUE for a PIN-less profile — a
        // self-service verify endpoint over that is an oracle that answers
        // "true" for every attempt, and a wrong-PIN attempt and a no-PIN
        // profile were indistinguishable. Fail-closed: no PIN set is NOT a
        // pass; hasPin() carries the distinction the endpoint needs.
        $this->db->method('query')->willReturn([['pin_hash' => null]]);

        $result = $this->manager->verifyPin('profile-1', '1234');

        $this->assertFalse($result);
    }

    public function testHasPinFalseWhenNoPinSet(): void
    {
        $this->db->method('query')->willReturn([['pin_hash' => null]]);

        $this->assertFalse($this->manager->hasPin('profile-1'));
    }

    public function testHasPinFalseWhenEmptyPinHash(): void
    {
        $this->db->method('query')->willReturn([['pin_hash' => '']]);

        $this->assertFalse($this->manager->hasPin('profile-1'));
    }

    public function testHasPinTrueWhenPinConfigured(): void
    {
        $this->db->method('query')->willReturn([['pin_hash' => 'not-a-real-hash']]);

        $this->assertTrue($this->manager->hasPin('profile-1'));
    }

    public function testVerifyPinReturnsTrueForCorrectPin(): void
    {
        $pinHash = password_hash('1234', PASSWORD_ARGON2ID);
        $this->db->method('query')->willReturn([['pin_hash' => $pinHash]]);

        $result = $this->manager->verifyPin('profile-1', '1234');

        $this->assertTrue($result);
    }

    public function testVerifyPinReturnsFalseForIncorrectPin(): void
    {
        $pinHash = password_hash('1234', PASSWORD_ARGON2ID);
        $this->db->method('query')->willReturn([['pin_hash' => $pinHash]]);

        $result = $this->manager->verifyPin('profile-1', '5678');

        $this->assertFalse($result);
    }

    public function testSetPin(): void
    {
        $this->db->expects($this->once())
            ->method('query')
            ->with(
                $this->stringContains('UPDATE profile_settings'),
                $this->anything()
            );

        $this->manager->setPin('profile-1', '1234');
    }

    public function testSetPinThrowsExceptionForInvalidLength(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('PIN must be 4 or 6 digits');

        $this->manager->setPin('profile-1', '12345');
    }

    public function testSetPinThrowsExceptionForNonDigits(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('PIN must contain only digits');

        $this->manager->setPin('profile-1', '12ab');
    }

    public function testRemovePin(): void
    {
        $this->db->expects($this->once())
            ->method('query')
            ->with(
                $this->stringContains('UPDATE profile_settings SET pin_hash'),
                ['profile-1']
            );

        $this->manager->removePin('profile-1');
    }

    public function testIsContentRatingAllowed(): void
    {
        $this->db->method('query')->willReturn([
            ['content_rating' => 'PG', 'allow_unrated' => false]
        ]);

        // PG profile should allow G and PG
        $this->assertTrue($this->manager->isContentRatingAllowed('profile-1', 'G'));
        $this->assertTrue($this->manager->isContentRatingAllowed('profile-1', 'PG'));
        // But not R
        $this->assertFalse($this->manager->isContentRatingAllowed('profile-1', 'R'));
    }

    public function testIsContentRatingAllowedWithUnratedEnabled(): void
    {
        $this->db->method('query')->willReturn([
            ['content_rating' => 'PG', 'allow_unrated' => true]
        ]);

        $this->assertTrue($this->manager->isContentRatingAllowed('profile-1', 'UNRATED'));
    }

    public function testIsContentRatingAllowedReturnsTrueWhenNoSettings(): void
    {
        $this->db->method('query')->willReturn([]);

        $result = $this->manager->isContentRatingAllowed('profile-1', 'R');

        $this->assertTrue($result);
    }

    public function testGetAllowedRatings(): void
    {
        $this->db->method('query')->willReturn([
            ['content_rating' => 'PG-13', 'allow_unrated' => true]
        ]);

        $allowed = $this->manager->getAllowedRatings('profile-1');

        $this->assertContains('G', $allowed);
        $this->assertContains('PG', $allowed);
        $this->assertContains('PG-13', $allowed);
        $this->assertNotContains('R', $allowed);
        $this->assertContains('UNRATED', $allowed);
    }

    public function testGetAllowedRatingsReturnsAllWhenNoSettings(): void
    {
        $this->db->method('query')->willReturn([]);

        $allowed = $this->manager->getAllowedRatings('profile-1');

        $this->assertCount(7, $allowed);
    }

    /**
     * Wire the mock DB for getActiveRatingFilter(): the first query
     * (user_profiles JOIN) resolves the active profile, the second
     * (profile_settings) resolves its cap. Either can be forced empty.
     *
     * @param array<string, mixed>|null $profileRow  Active-profile row, or null.
     * @param array<string, mixed>|null $settingsRow profile_settings row, or null.
     */
    private function wireRatingFilterDb(?array $profileRow, ?array $settingsRow): void
    {
        $this->db->method('query')->willReturnCallback(
            function (string $sql) use ($profileRow, $settingsRow) {
                if (str_contains($sql, 'FROM profile_settings')) {
                    return $settingsRow === null ? [] : [$settingsRow];
                }
                // getActiveProfile()'s user_profiles JOIN query.
                return $profileRow === null ? [] : [$profileRow];
            }
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function activeProfileRow(bool $isAdmin = false): array
    {
        return [
            'id' => 'profile-1',
            'user_id' => 'user-1',
            'name' => 'Kid',
            'avatar_url' => null,
            'is_active' => true,
            'is_admin' => $isAdmin,
            'created_at' => '2024-01-01 00:00:00',
            'updated_at' => '2024-01-01 00:00:00',
            'content_rating' => 'PG-13',
        ];
    }

    public function testGetActiveRatingFilterReturnsNullWhenNoActiveProfile(): void
    {
        // No active profile → permissive (owner/no-profile default).
        $this->wireRatingFilterDb(null, null);

        $this->assertNull($this->manager->getActiveRatingFilter('user-1'));
    }

    public function testGetActiveRatingFilterReturnsNullForAdminProfile(): void
    {
        // The account owner / admin profile must never be rating-filtered.
        $this->wireRatingFilterDb($this->activeProfileRow(true), [
            'content_rating' => 'PG-13',
            'allow_unrated' => 0,
        ]);

        $this->assertNull($this->manager->getActiveRatingFilter('user-1'));
    }

    public function testGetActiveRatingFilterReturnsNullWhenNoSettingsRow(): void
    {
        // Active non-admin profile but no parental-controls row → no cap.
        $this->wireRatingFilterDb($this->activeProfileRow(false), null);

        $this->assertNull($this->manager->getActiveRatingFilter('user-1'));
    }

    public function testGetActiveRatingFilterReturnsNullForMostPermissiveCap(): void
    {
        // A cap of UNRATED (max rank) allows everything → treated as no filter.
        $this->wireRatingFilterDb($this->activeProfileRow(false), [
            'content_rating' => 'UNRATED',
            'allow_unrated' => 1,
        ]);

        $this->assertNull($this->manager->getActiveRatingFilter('user-1'));
    }

    public function testGetActiveRatingFilterBuildsPg13AllowListInterleavingTv(): void
    {
        // A PG-13 cap allows TV-14 (same rank) and everything below; excludes
        // R/TV-MA and above, and never lists the UNRATED string.
        $this->wireRatingFilterDb($this->activeProfileRow(false), [
            'content_rating' => 'PG-13',
            'allow_unrated' => 1,
        ]);

        $filter = $this->manager->getActiveRatingFilter('user-1');

        $this->assertIsArray($filter);
        $this->assertTrue($filter['allowUnrated']);
        foreach (['G', 'TV-Y', 'TV-G', 'TV-Y7', 'PG', 'TV-PG', 'PG-13', 'TV-14'] as $rating) {
            $this->assertContains($rating, $filter['allowedRatings']);
        }
        foreach (['R', 'TV-MA', 'NC-17', 'X', 'UNRATED'] as $rating) {
            $this->assertNotContains($rating, $filter['allowedRatings']);
        }
    }

    public function testGetActiveRatingFilterHonorsAllowUnratedFalse(): void
    {
        $this->wireRatingFilterDb($this->activeProfileRow(false), [
            'content_rating' => 'PG',
            'allow_unrated' => 0,
        ]);

        $filter = $this->manager->getActiveRatingFilter('user-1');

        $this->assertIsArray($filter);
        $this->assertFalse($filter['allowUnrated']);
        $this->assertContains('PG', $filter['allowedRatings']);
        $this->assertContains('TV-PG', $filter['allowedRatings']);
        $this->assertNotContains('PG-13', $filter['allowedRatings']);
    }

    /**
     * L-7 (security audit 2026-09-29): owner-predicate defense-in-depth.
     * A supplied $ownerUserId that does not own the row raises the SAME
     * 'Profile not found' error as a missing row (no existence oracle) and
     * must not issue the mutation at all.
     */
    public function testUpdateWithMismatchedOwnerThrowsAndIssuesNoUpdate(): void
    {
        $capturedSql = [];
        $this->wireProfileRowDb('profile-1', 'user-1', $capturedSql);

        try {
            $this->manager->update('profile-1', ['name' => 'Renamed'], 'intruder-9');
            $this->fail('Expected InvalidArgumentException for cross-account update');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('Profile not found', $e->getMessage());
        }

        $this->assertSame(1, count($capturedSql), 'only the existence SELECT may run');
        $this->assertStringNotContainsString('UPDATE', $capturedSql[0]);
    }

    public function testUpdateWithMatchingOwnerScopesSqlWithPredicate(): void
    {
        $capturedSql = [];
        $this->wireProfileRowDb('profile-1', 'user-1', $capturedSql);

        $this->manager->update('profile-1', ['name' => 'Renamed'], 'user-1');

        $mutationSql = array_values(array_filter($capturedSql, fn($s) => str_contains($s, 'UPDATE')));
        $this->assertCount(1, $mutationSql);
        $this->assertStringContainsString('AND user_id = ?', $mutationSql[0]);
    }

    public function testUpdateWithoutOwnerKeepsLegacyUnscopedSql(): void
    {
        // The admin-scoped callers (ProfilesController via canManageProfile)
        // intentionally pass null — that path must stay byte-identical.
        $capturedSql = [];
        $this->wireProfileRowDb('profile-1', 'user-1', $capturedSql);

        $this->manager->update('profile-1', ['name' => 'Renamed']);

        $mutationSql = array_values(array_filter($capturedSql, fn($s) => str_contains($s, 'UPDATE')));
        $this->assertCount(1, $mutationSql);
        $this->assertStringNotContainsString('AND user_id', $mutationSql[0]);
    }

    public function testDeleteWithMismatchedOwnerThrowsAndIssuesNoDelete(): void
    {
        $capturedSql = [];
        $this->wireProfileRowDb('profile-1', 'user-1', $capturedSql);

        try {
            $this->manager->delete('profile-1', 'intruder-9');
            $this->fail('Expected InvalidArgumentException for cross-account delete');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('Profile not found', $e->getMessage());
        }

        $this->assertSame(1, count($capturedSql));
        $this->assertStringNotContainsString('DELETE', $capturedSql[0]);
    }

    public function testDeleteWithMatchingOwnerScopesSqlWithPredicate(): void
    {
        $capturedSql = [];
        $this->wireProfileRowDb('profile-1', 'user-1', $capturedSql);

        $this->manager->delete('profile-1', 'user-1');

        $mutationSql = array_values(array_filter($capturedSql, fn($s) => str_contains($s, 'DELETE')));
        $this->assertCount(1, $mutationSql);
        $this->assertStringContainsString('AND user_id = ?', $mutationSql[0]);
    }

    /**
     * Mock the db so any SELECT by id returns one owned profile row, and
     * capture every issued SQL statement in order into &$capturedSql
     * (by-reference: the callback keeps appending after this returns — an
     * array return would hand back a snapshot copy and see nothing).
     */
    private function wireProfileRowDb(string $profileId, string $ownerUserId, array &$capturedSql): void
    {
        $this->db->method('query')
            ->willReturnCallback(function ($sql) use (&$capturedSql, $profileId, $ownerUserId) {
                $capturedSql[] = $sql;
                if (str_contains($sql, 'SELECT')) {
                    return [[
                        'id' => $profileId,
                        'user_id' => $ownerUserId,
                        'name' => 'Old Name',
                        'avatar_url' => null,
                        'is_active' => false,
                        'is_admin' => false,
                        'created_at' => '2024-01-01 00:00:00',
                        'updated_at' => '2024-01-01 00:00:00',
                    ]];
                }
                return [];
            });
    }

    // ------------------------------------------------------------------
    // M-SERVER-83 — create() transaction + users-row lock protocol.
    // ------------------------------------------------------------------

    public function testCreateRunsTheFullProtocolInsideOneTransactionInOrder(): void
    {
        $trace = [];
        $this->stubTrans($trace);
        $this->db->method('query')->willReturnCallback(
            /** @param mixed $sql */
            function ($sql, $params = []) use (&$trace) {
                $key = $this->createSqlKey((string) $sql);
                $trace[] = $key;
                return $key === 'COUNT' ? [['count' => 0]] : [];
            }
        );

        $id = $this->manager->create('user-1', ['name' => 'Kid']);

        self::assertNotSame('', $id);
        self::assertSame(
            ['BEGIN', 'LOCK', 'COUNT', 'INSERT-PROFILE', 'INSERT-SETTINGS', 'COMMIT'],
            $trace,
            'M-SERVER-83 law: the lock precedes the count, both legs ride one transaction',
        );
    }

    public function testCreateRollsBackAndNeverCommitsWhenTheCapIsReached(): void
    {
        $trace = [];
        $this->stubTrans($trace);
        $this->db->method('query')->willReturnCallback(
            /** @param mixed $sql */
            function ($sql, $params = []) use (&$trace) {
                $key = $this->createSqlKey((string) $sql);
                $trace[] = $key;
                return $key === 'COUNT' ? [['count' => UserProfileManager::MAX_PROFILES_PER_USER]] : [];
            }
        );

        try {
            $this->manager->create('user-1', ['name' => 'One Too Many']);
            self::fail('expected the cap guard to throw');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('Maximum number of profiles', $e->getMessage());
        }

        self::assertSame(['BEGIN', 'LOCK', 'COUNT', 'ROLLBACK'], $trace);
    }

    public function testCreateWithinTransactionTakesTheLockButNeverOwnsTheTransaction(): void
    {
        $trace = [];
        $this->stubTrans($trace);
        $this->db->method('query')->willReturnCallback(
            /** @param mixed $sql */
            function ($sql, $params = []) use (&$trace) {
                $key = $this->createSqlKey((string) $sql);
                $trace[] = $key;
                return $key === 'COUNT' ? [['count' => 0]] : [];
            }
        );

        $id = $this->manager->createWithinTransaction('user-1', ['name' => 'Main']);

        self::assertNotSame('', $id);
        self::assertNotContains('BEGIN', $trace, 'the S81 signup caller owns BEGIN/COMMIT');
        self::assertNotContains('COMMIT', $trace);
        self::assertNotContains('ROLLBACK', $trace);
        self::assertSame(['LOCK', 'COUNT', 'INSERT-PROFILE', 'INSERT-SETTINGS'], $trace);
    }

    public function testFirstProfileAutoActivatesAndLaterOnesDoNot(): void
    {
        foreach ([0 => true, 2 => false] as $count => $expectActive) {
            $captured = null;
            $db = $this->createMock(Connection::class);
            $db->method('query')->willReturnCallback(
                /** @param mixed $params */
                function ($sql, $params = []) use (&$captured, $count) {
                    $sql = (string) $sql;
                    if (str_contains($sql, 'INSERT INTO user_profiles')) {
                        $captured = is_array($params) ? $params : [];
                    }
                    return str_contains($sql, 'COUNT(*)') ? [['count' => $count]] : [];
                }
            );
            $manager = new UserProfileManager($db);

            $manager->create('user-1', ['name' => 'P' . $count]);

            self::assertIsArray($captured, 'the profile INSERT must have been issued');
            // column order: id, user_id, name, avatar_url, is_active, is_admin
            self::assertSame(
                $expectActive,
                (bool) $captured[4],
                $count === 0
                    ? 'the first profile auto-activates (docblock contract)'
                    : 'a later profile must NOT claim is_active implicitly (one-active law)'
            );
        }
    }

    private function stubTrans(array &$trace): void
    {
        $this->db->method('beginTrans')->willReturnCallback(
            function () use (&$trace) {
                $trace[] = 'BEGIN';
            }
        );
        $this->db->method('commitTrans')->willReturnCallback(
            function () use (&$trace) {
                $trace[] = 'COMMIT';
            }
        );
        $this->db->method('rollBackTrans')->willReturnCallback(
            function () use (&$trace) {
                $trace[] = 'ROLLBACK';
            }
        );
    }

    private function createSqlKey(string $sql): string
    {
        if (str_contains($sql, 'FOR UPDATE')) {
            return 'LOCK';
        }
        if (str_contains($sql, 'COUNT(*)')) {
            return 'COUNT';
        }
        if (str_contains($sql, 'INSERT INTO user_profiles')) {
            return 'INSERT-PROFILE';
        }
        if (str_contains($sql, 'INSERT INTO profile_settings')) {
            return 'INSERT-SETTINGS';
        }

        return 'OTHER';
    }

    /**
     * E-09 cohort-5b oracle: the `content_rating` legs of hydrateProfile()
     * across the driver-reachable domain (the RowMap::str fold on the rank leg
     * is byte-identical; the key-presence gates around BOTH legs stay keeps).
     * An int value keeps its legacy shape: UNRATED rank, raw passthrough into
     * settings. Green before AND after the fold — that is the proof.
     */
    public function testHydrateContentRatingColumnGrammar(): void
    {
        $base = [
            'id' => 'p-1',
            'user_id' => 'user-1',
            'name' => 'Profile',
            'avatar_url' => null,
            'is_active' => true,
            'is_admin' => false,
            'created_at' => '2024-01-01 00:00:00',
            'updated_at' => '2024-01-01 00:00:00',
        ];
        $this->db->method('query')->willReturn([
            $base + ['content_rating' => 'G'],
            $base + ['content_rating' => 7],
            $base + ['content_rating' => ''],
            $base,
        ]);

        $profiles = $this->manager->findByUserId('user-1');

        $this->assertSame(UserProfileManager::RATING_ORDER['G'], $profiles[0]['rating']);
        $this->assertSame('G', $profiles[0]['settings']['content_rating']);

        $this->assertSame(7, $profiles[1]['rating']);
        $this->assertSame(7, $profiles[1]['settings']['content_rating']);

        $this->assertSame(7, $profiles[2]['rating']);
        $this->assertSame('', $profiles[2]['settings']['content_rating']);

        $this->assertFalse(array_key_exists('rating', $profiles[3]));
        $this->assertFalse(array_key_exists('settings', $profiles[3]));
    }

    /**
     * E-09 cohort-5b oracle: the `active_theme_id` column grammar of
     * getActiveThemeId() (RowMap::nullableStr fold byte-identical: strings
     * pass, non-strings and explicit NULLs hydrate to null). Green before AND
     * after the fold — that is the proof.
     */
    public function testGetActiveThemeIdColumnGrammar(): void
    {
        $vectors = [
            [['active_theme_id' => 'nocturne'], 'nocturne'],
            [['active_theme_id' => ''], ''],
            [['active_theme_id' => 7], null],
            [['active_theme_id' => null], null],
            [[], null],
        ];

        foreach ($vectors as $i => [$row, $expected]) {
            $db = $this->createMock(Connection::class);
            $db->method('query')->willReturn([$row]);

            $this->assertSame($expected, (new UserProfileManager($db))->getActiveThemeId('user-1'), 'vector ' . $i);
        }
    }
}
