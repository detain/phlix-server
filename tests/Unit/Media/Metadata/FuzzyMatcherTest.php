<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Metadata;

use PHPUnit\Framework\TestCase;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Media\Metadata\FuzzyMatcher;
use Phlix\Media\Metadata\TmdbProvider;
use Workerman\MySQL\Connection;

/**
 * Unit tests for {@see FuzzyMatcher::findSimilar()} confidence scoring.
 *
 * The Levenshtein leg historically mis-scored inputs longer than 255 bytes:
 * the pre-PHP 8.0 -1 sentinel was read as a genuine distance, pushing the
 * ratio above 1.0 and rounding a degenerate comparison up to a false exact
 * match. The guard now discards the text signal entirely for over-long
 * inputs — they score as fully dissimilar (distance = maxLen) and can never
 * reach confidence 1.0. Normal-range arithmetic is byte-identical to the
 * historic shape and is pinned here so the guard cannot silently widen.
 */
final class FuzzyMatcherTest extends TestCase
{
    /**
     * Build a matcher whose provider search returns exactly $rows.
     *
     * @param array<int|string, array<string, mixed>> $rows
     */
    private function matcherReturning(array $rows): FuzzyMatcher
    {
        $tmdb = $this->createMock(TmdbProvider::class);
        $tmdb->method('search')->willReturn($rows);

        return new FuzzyMatcher(
            $this->createMock(Connection::class),
            $tmdb,
            $this->createMock(StructuredLogger::class)
        );
    }

    /**
     * One TMDB-style result row with the given title and release year.
     *
     * @return array<string, mixed>
     */
    private function row(string $title, int $year): array
    {
        return [
            'title' => $title,
            'id' => 123,
            'release_date' => $year . '-01-01',
            'overview' => '',
            'poster_path' => null,
            'vote_average' => null,
        ];
    }

    public function testEmptyTitleMatchesNothing(): void
    {
        $matcher = $this->matcherReturning([$this->row('Anything', 2001)]);

        $this->assertSame([], $matcher->findSimilar('', 2001));
    }

    public function testIdenticalTitleWithinNormalRangeStillScoresOne(): void
    {
        $matcher = $this->matcherReturning([$this->row('The Reel Thing', 2001)]);
        $results = $matcher->findSimilar('The Reel Thing', 2001);

        $this->assertCount(1, $results);
        $this->assertSame(1.0, $results[0]['confidence']);
    }

    public function testNormalRangeDistanceArithmeticIsUnchanged(): void
    {
        // 'big' vs 'bag': distance 1 of max length 3 -> text similarity 2/3;
        // exact year -> confidence round(0.7 * 2/3 + 0.3, 2) = 0.77.
        $matcher = $this->matcherReturning([$this->row('bag', 2001)]);
        $results = $matcher->findSimilar('big', 2001);

        $this->assertSame(0.77, $results[0]['confidence']);
    }

    public function testBoundaryLength255StillScoresOne(): void
    {
        $title = str_repeat('a', 255);
        $matcher = $this->matcherReturning([$this->row($title, 2001)]);
        $results = $matcher->findSimilar($title, 2001);

        $this->assertSame(1.0, $results[0]['confidence']);
    }

    public function testIdenticalOverlongInputNeverScoresOne(): void
    {
        $title = str_repeat('a', 256);
        $matcher = $this->matcherReturning([$this->row($title, 2001)]);
        $results = $matcher->findSimilar($title, 2001);

        // Text signal discarded: only the exact-year leg (weight 0.3) remains.
        $this->assertSame(0.3, $results[0]['confidence']);
        $this->assertLessThan(1.0, $results[0]['confidence']);
    }

    public function testNearIdenticalOverlongPairNeverScoresOne(): void
    {
        $long = str_repeat('a', 256);
        $nearMiss = str_repeat('a', 255) . 'b';
        $matcher = $this->matcherReturning([$this->row($nearMiss, 2001)]);
        $results = $matcher->findSimilar($long, 2001);

        $this->assertSame(0.3, $results[0]['confidence']);
    }

    public function testShortQueryAgainstOverlongResultDiscardsTextSignal(): void
    {
        $long = str_repeat('a', 300);
        $matcher = $this->matcherReturning([$this->row($long, 2001)]);
        $results = $matcher->findSimilar('a', 2001);

        $this->assertSame(0.3, $results[0]['confidence']);
    }

    public function testOverlongResultWithDeadYearScoresZero(): void
    {
        // Year 10 apart: yearScore saturates at 0.0, so the whole
        // confidence collapses to zero once the text leg is discarded.
        $long = str_repeat('a', 300);
        $matcher = $this->matcherReturning([$this->row($long, 2011)]);
        $results = $matcher->findSimilar('a', 2001);

        $this->assertSame(0.0, $results[0]['confidence']);
    }
}
