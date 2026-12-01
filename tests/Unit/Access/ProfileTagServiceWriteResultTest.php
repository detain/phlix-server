<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Access;

use PHPUnit\Framework\TestCase;
use Phlix\Access\ProfileTag;
use Phlix\Access\ProfileTagService;
use Workerman\MySQL\Connection;

/**
 * S131 family (phlix-server-auth-026) — honest write predicates on
 * ProfileTagService::removeTag()/clearTags()/deleteTag().
 *
 * All three used to end `return $result !== false;`. Workerman's query() never
 * returns false (it THROWS on failure) and answers a DELETE with an int
 * rowcount, so the guard was dead code permanently evaluating true: removing a
 * tag that does not exist reported success, exactly the shape this family
 * cured in AccessScheduleService::deleteSchedule() and
 * StreamSessionService::deleteStreamLimit(). The fix pins the real contract:
 *
 *   * DELETE …  → true iff a row was REMOVED (rowcount > 0); 0 rows is a miss.
 *   * A non-int answer (never produced for DELETE today) reads as failure —
 *     the method must not claim a removal it cannot observe.
 */
final class ProfileTagServiceWriteResultTest extends TestCase
{
    private function serviceReturning(mixed $writeResult): ProfileTagService
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn($writeResult);

        return new ProfileTagService($db);
    }

    public function test_remove_tag_returns_true_when_a_row_was_removed(): void
    {
        self::assertTrue(
            $this->serviceReturning(1)->removeTag('prof-1', 'movies', ProfileTag::TYPE_BLOCKED)
        );
    }

    public function test_remove_tag_returns_false_on_zero_row_delete(): void
    {
        // 0 rows: no such tag — the OLD code called this success. Pinned false.
        self::assertFalse(
            $this->serviceReturning(0)->removeTag('prof-1', 'movies', ProfileTag::TYPE_BLOCKED)
        );
    }

    public function test_clear_tags_returns_true_only_when_tags_were_cleared(): void
    {
        self::assertTrue($this->serviceReturning(2)->clearTags('prof-1', ProfileTag::TYPE_ALLOWED));
        // Nothing of this type existed: the docblock's "any tags were cleared"
        // is false here — the old `$result !== false` said otherwise.
        self::assertFalse($this->serviceReturning(0)->clearTags('prof-1', ProfileTag::TYPE_ALLOWED));
    }

    public function test_clear_tag_invalid_type_throws_without_touching_db(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method('query');
        $service = new ProfileTagService($db);

        $this->expectException(\InvalidArgumentException::class);
        $service->clearTags('prof-1', 'unspecified');
    }

    public function test_delete_tag_returns_true_only_when_a_row_was_removed(): void
    {
        self::assertTrue($this->serviceReturning(1)->deleteTag(7));
        // 0 rows: unknown id — the OLD code called this success. Pinned false.
        self::assertFalse($this->serviceReturning(0)->deleteTag(7));
    }

    public function test_zero_row_shape_is_pinned_false_for_every_delete_method(): void
    {
        // One conviction site per method, kept separate from the positive arms
        // above so a regression in any single narrowing reddens this test.
        $service = $this->serviceReturning(0);

        self::assertFalse($service->removeTag('prof-1', 'movies', ProfileTag::TYPE_ALLOWED));
        self::assertFalse($service->clearTags('prof-1', ProfileTag::TYPE_BLOCKED));
        self::assertFalse($service->deleteTag(7));
    }

    public function test_non_int_answer_never_claims_a_removal(): void
    {
        // DELETE's contract today is an int rowcount; the defensive arm must
        // fail closed (no observable removal) rather than report success.
        $service = $this->serviceReturning(null);

        self::assertFalse($service->removeTag('prof-1', 'movies', ProfileTag::TYPE_BLOCKED));
        self::assertFalse($service->clearTags('prof-1', ProfileTag::TYPE_BLOCKED));
        self::assertFalse($service->deleteTag(7));
    }
}
