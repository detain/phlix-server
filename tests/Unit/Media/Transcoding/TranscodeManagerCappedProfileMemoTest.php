<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Transcoding;

use Phlix\Media\Transcoding\FfmpegRunner;
use Phlix\Media\Transcoding\TranscodeManager;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

/**
 * S-server-http-18 conviction test (phlix-server-http-036): the parental over-cap
 * re-check runs on EVERY served segment (TranscodeFileServer::transcodeJobOverCap()
 * -> TranscodeManager::getJobMediaItemId()), and before this step each call issued
 * its own uncached `SELECT media_item_id`. The getter now rides the manager's
 * existing memoized job-row LRU (media_item_id joined the narrowed JOB_ROW_COLUMNS
 * select), so the per-segment decision costs zero extra SELECTs once the job row
 * is cached.
 *
 * Red-at-parent: two gate decisions for one job count 2 SELECTs there, tripping
 * the "second decision is a cache hit" assertion below; green-at-tip: 1 total.
 */
class TranscodeManagerCappedProfileMemoTest extends TestCase
{
    private string $segmentDir;

    #[\Override]
    protected function setUp(): void
    {
        $this->segmentDir = sys_get_temp_dir() . '/phlix_tccpm_' . uniqid();
        mkdir($this->segmentDir, 0755, true);
    }

    #[\Override]
    protected function tearDown(): void
    {
        if (is_dir($this->segmentDir)) {
            @rmdir($this->segmentDir);
        }
    }

    /**
     * @param list<array<string, mixed>> $jobRows Rows a job-row SELECT answers with.
     * @param-out int $selects Count of transcode_jobs-by-id SELECTs issued.
     */
    private function manager(array $jobRows, ?int &$selects): TranscodeManager
    {
        $selects = 0;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, ?array $params = null) use (&$selects, $jobRows): array {
                if (str_contains($sql, 'FROM transcode_jobs WHERE id = ?')) {
                    $selects++;
                    return $jobRows;
                }
                return [];
            }
        );

        return new TranscodeManager($db, $this->createMock(FfmpegRunner::class), $this->segmentDir, null, 6);
    }

    public function testSecondOverCapDecisionIsServedFromTheMemoWithZeroExtraSelects(): void
    {
        $manager = $this->manager([['media_item_id' => 'media-42']], $selects);

        $this->assertSame('media-42', $manager->getJobMediaItemId('job-1'));
        $this->assertSame(1, $selects, 'the first decision must fetch the row exactly once');

        $this->assertSame('media-42', $manager->getJobMediaItemId('job-1'));
        $this->assertSame(
            1,
            $selects,
            'the second decision must be a memo hit — zero extra SELECTs per segment '
            . '(pre-memo the count reached 2 here: this assertion is the red-at-parent conviction)'
        );

        // A third segment decision: still nothing fetched (2 -> 0 on memo hits).
        $this->assertSame('media-42', $manager->getJobMediaItemId('job-1'));
        $this->assertSame(1, $selects);
    }

    public function testValueAndEmptinessSemanticsSurviveTheMemo(): void
    {
        // A malformed row (no media_item_id / empty string) resolves null — and the
        // memoized row keeps resolving it the same way on the cache hit.
        $manager = $this->manager([['media_item_id' => '']], $selects);
        $this->assertNull($manager->getJobMediaItemId('job-1'));
        $this->assertNull($manager->getJobMediaItemId('job-1'));
        $this->assertSame(1, $selects, 'even a malformed row is memoized once');

        $noColumn = $this->manager([['id' => 'job-1']], $selectsNoColumn);
        $this->assertNull($noColumn->getJobMediaItemId('job-1'));
        $this->assertNull($noColumn->getJobMediaItemId('job-1'));
        $this->assertSame(1, $selectsNoColumn);
    }

    public function testUnknownJobIsNotNegativelyCachedAndAnEmptyIdNeverQueries(): void
    {
        $manager = $this->manager([], $selects);

        $this->assertNull($manager->getJobMediaItemId('nope'));
        $this->assertNull($manager->getJobMediaItemId('nope'));
        $this->assertSame(
            2,
            $selects,
            'a missing job must NOT poison the LRU with a ghost entry — re-lookups keep '
            . 'the pre-memo per-call behavior for unknown ids (and heal a create race)'
        );

        $empty = $this->manager([['media_item_id' => 'media-42']], $selectsEmpty);
        $this->assertNull($empty->getJobMediaItemId(''));
        $this->assertSame(0, $selectsEmpty, 'an empty job id short-circuits without a query');
    }
}
