<?php

/**
 * Phlix media server component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Library;

use Phlix\Common\Logger\StructuredLogger;
use Phlix\Media\Library\ScanJobRepository;
use Phlix\Media\Library\ScanProgressSink;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * S-library-020 (finding phlix-server-library-015): the sink's fail-safe contract.
 *
 * A progress hint write is the LEAST important thing a scan does — it feeds an
 * admin-page percentage — yet before this step any throw out of
 * {@see ScanJobRepository::updateProgress()} (the strict-mode 'Data too long'
 * on a >1024-char path, or any transient DB error) escaped the sink closure
 * and aborted the whole job mid-batch. The sink is the boundary that must
 * swallow: warn once, keep ticking.
 *
 * This file previously had no counterpart — the sink was only observed
 * indirectly through the mocked repository in the LibraryScanWorker tests —
 * which is exactly how the abort-the-job blast radius stayed unpinned.
 */
final class ScanProgressSinkTest extends TestCase
{
    public function testSinkWritesThrottledProgressToTheRepository(): void
    {
        /** @var list<array{0: string, 1: array<string, int|string>, 2: string|null}> $writes */
        $writes = [];
        $jobs = $this->createMock(ScanJobRepository::class);
        $jobs->method('updateProgress')
            ->willReturnCallback(
                static function (string $jobId, array $counts, ?string $path) use (&$writes): void {
                    $writes[] = [$jobId, $counts, $path];
                },
            );

        $sink = ScanProgressSink::for(
            $jobs,
            'job-1',
            2,
            $this->createMock(StructuredLogger::class),
        );

        // every=2, total=10: a write at 2 (2-0 >= 2), none at 3 (3-2 < 2),
        // and the always-on-final write at 10 (processed === total).
        ($sink)(1, 10, '/media/a.mkv');
        ($sink)(2, 10, '/media/b.mkv');
        ($sink)(3, 10, '/media/c.mkv');
        ($sink)(10, 10, '/media/z.mkv');

        $this->assertCount(2, $writes);
        $this->assertSame('job-1', $writes[0][0]);
        $this->assertSame('/media/b.mkv', $writes[0][2]);
        $this->assertSame(['items_found' => 10, 'items_updated' => 2], $writes[0][1]);
        $this->assertSame('/media/z.mkv', $writes[1][2]);
        $this->assertSame(['items_found' => 10, 'items_updated' => 10], $writes[1][1]);
    }

    /**
     * The headline pin: a repository that throws on the progress write must
     * NOT propagate out of the sink — the scan's caller must still be able to
     * run the next tick. The failure is logged once as a warning (the
     * log-once discipline: the throttle already bounds the attempts, and a
     * 61k-file library against a dead DB must not bury the operator in
     * identical lines).
     */
    public function testThrowingRepositoryDoesNotEscapeTheSinkAndWarns(): void
    {
        $jobs = $this->createMock(ScanJobRepository::class);
        $jobs->method('updateProgress')
            ->willThrowException(new RuntimeException(
                "SQLSTATE[HY000]: Data too long for column 'current_path' at row 1",
            ));

        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with(
                $this->stringContains('progress'),
                $this->arrayHasKey('job_id'),
            );

        $sink = ScanProgressSink::for($jobs, 'job-1', 1, $logger);

        ($sink)(1, 3, '/media/long-1.mkv');
        ($sink)(2, 3, '/media/long-2.mkv');
        ($sink)(3, 3, '/media/long-3.mkv');
    }

    /**
     * Swallowing must not disarm the sink: after one failed write the next
     * successful one still lands (a transient blip costs one progress tick,
     * not the rest of the scan's reporting).
     */
    public function testSinkKeepsWritingAfterASwallowedFailure(): void
    {
        $calls = 0;
        /** @var list<string> $writtenPaths */
        $writtenPaths = [];
        $jobs = $this->createMock(ScanJobRepository::class);
        $jobs->method('updateProgress')
            ->willReturnCallback(
                static function (string $jobId, array $counts, ?string $path) use (&$calls, &$writtenPaths): void {
                    $calls++;
                    if ($calls === 1) {
                        throw new RuntimeException('simulated transient write failure');
                    }
                    /** @var string $path */
                    $writtenPaths[] = $path;
                },
            );

        $sink = ScanProgressSink::for(
            $jobs,
            'job-1',
            1,
            $this->createMock(StructuredLogger::class),
        );

        ($sink)(1, 2, '/media/a.mkv');
        ($sink)(2, 2, '/media/b.mkv');

        $this->assertSame(['/media/b.mkv'], $writtenPaths);
    }
}
