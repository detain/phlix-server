<?php

namespace Phlix\Tests\Unit\LiveTv;

use PHPUnit\Framework\TestCase;
use Phlix\LiveTv\ComskipEdlParser;
use Phlix\Media\Markers\ChapterMarker;

/**
 * @since 0.12.0
 */
class ComskipEdlParserTest extends TestCase
{
    public function testParseReturnsChapterMarkers(): void
    {
        $parser = new ComskipEdlParser(30);
        $edlContent = "0.0\t30.0\t3\n60.0\t90.0\t3\n";

        $chapters = $parser->parseString($edlContent);

        $this->assertCount(2, $chapters);
        $this->assertInstanceOf(ChapterMarker::class, $chapters[0]);
        $this->assertInstanceOf(ChapterMarker::class, $chapters[1]);
        $this->assertEquals(0, $chapters[0]->start_seconds);
        $this->assertEquals(30, $chapters[0]->end_seconds);
        $this->assertEquals(60, $chapters[1]->start_seconds);
        $this->assertEquals(90, $chapters[1]->end_seconds);
    }

    public function testParseIgnoresShortSegments(): void
    {
        $parser = new ComskipEdlParser(30); // min length 30 seconds
        $edlContent = "0.0\t15.0\t3\n"; // Only 15 seconds - should be ignored

        $chapters = $parser->parseString($edlContent);

        $this->assertCount(0, $chapters);
    }

    public function testParseIncludesSegmentsAtExactMinLength(): void
    {
        $parser = new ComskipEdlParser(30); // min length 30 seconds
        $edlContent = "0.0\t30.0\t3\n"; // Exactly 30 seconds - should be included

        $chapters = $parser->parseString($edlContent);

        $this->assertCount(1, $chapters);
    }

    public function testParseStringFromRawContent(): void
    {
        $parser = new ComskipEdlParser(30);
        $edlContent = "0.0\t45.0\t3\n60.0\t120.0\t3\n180.0\t240.0\t0\n";

        $chapters = $parser->parseString($edlContent);

        $this->assertCount(3, $chapters);
        $this->assertEquals(0, $chapters[0]->start_seconds);
        $this->assertEquals(45, $chapters[0]->end_seconds);
        $this->assertEquals(60, $chapters[1]->start_seconds);
        $this->assertEquals(120, $chapters[1]->end_seconds);
        $this->assertEquals(180, $chapters[2]->start_seconds);
        $this->assertEquals(240, $chapters[2]->end_seconds);
    }

    public function testParseIgnoresInvalidRanges(): void
    {
        $parser = new ComskipEdlParser(30);
        $edlContent = "60.0\t30.0\t3\n"; // End before start - should be ignored

        $chapters = $parser->parseString($edlContent);

        $this->assertCount(0, $chapters);
    }

    public function testParseIgnoresEmptyLines(): void
    {
        $parser = new ComskipEdlParser(30);
        $edlContent = "0.0\t45.0\t3\n\n60.0\t90.0\t3\n\n";

        $chapters = $parser->parseString($edlContent);

        $this->assertCount(2, $chapters);
    }

    public function testParseIgnoresMalformedLines(): void
    {
        $parser = new ComskipEdlParser(30);
        $edlContent = "0.0\t45.0\t3\nnot_a_valid_line\n60.0\t90.0\t3\n";

        $chapters = $parser->parseString($edlContent);

        $this->assertCount(2, $chapters);
    }

    public function testParseWithDefaultMinLength(): void
    {
        $parser = new ComskipEdlParser(); // Default 30 seconds
        $edlContent = "0.0\t45.0\t3\n";

        $chapters = $parser->parseString($edlContent);

        $this->assertCount(1, $chapters);
    }

    public function testParseWithDifferentTypes(): void
    {
        $parser = new ComskipEdlParser(30);
        // Type 0 = cut, 1 = mute, 2 = scene change, 3 = commercial
        $edlContent = "0.0\t45.0\t0\n60.0\t90.0\t1\n120.0\t150.0\t2\n180.0\t240.0\t3\n";

        $chapters = $parser->parseString($edlContent);

        $this->assertCount(4, $chapters);
    }

    public function testParseFromFile(): void
    {
        $parser = new ComskipEdlParser(30);
        $edlContent = "0.0\t45.0\t3\n60.0\t90.0\t3\n";
        $tempFile = tempnam(sys_get_temp_dir(), 'comskip_test_') . '.edl';
        file_put_contents($tempFile, $edlContent);

        try {
            $chapters = $parser->parse($tempFile);

            $this->assertCount(2, $chapters);
            $this->assertEquals(0, $chapters[0]->start_seconds);
            $this->assertEquals(45, $chapters[0]->end_seconds);
        } finally {
            unlink($tempFile);
        }
    }

    public function testParseThrowsWhenFileNotFound(): void
    {
        $parser = new ComskipEdlParser(30);
        $nonExistentFile = '/tmp/nonexistent_' . uniqid() . '.edl';

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('EDL file not found');
        $parser->parse($nonExistentFile);
    }

    public function testChapterMarkerHasTitle(): void
    {
        $parser = new ComskipEdlParser(30);
        $edlContent = "0.0\t45.0\t3\n";

        $chapters = $parser->parseString($edlContent);

        $this->assertCount(1, $chapters);
        $this->assertNotNull($chapters[0]->title);
        $this->assertStringContainsString('Commercial', $chapters[0]->title);
    }

    /**
     * A negative time is not a clip position. The old numeric path sailed
     * negatives through unclamped and emitted a marker for the row; the
     * clamped parser rejects it and keeps only the legitimate row.
     */
    public function testParseRejectsNegativeSeconds(): void
    {
        $parser = new ComskipEdlParser(30);
        $edlContent = "-45\t0\t3\n60.0\t90.0\t3\n";

        $chapters = $parser->parseString($edlContent);

        $this->assertCount(1, $chapters);
        $this->assertEquals(60, $chapters[0]->start_seconds);
        $this->assertEquals(90, $chapters[0]->end_seconds);
    }

    /**
     * is_numeric() accepts '1e400', which converts to INF; the old int cast
     * of floor(INF) is undefined behavior that wraps to PHP_INT_MIN on
     * x86-64, silently corrupting the row rather than rejecting it. The
     * clamped parser rejects the overflowing bound and keeps the other row.
     */
    public function testParseRejectsOverflowingNumericSeconds(): void
    {
        $parser = new ComskipEdlParser(30);
        $edlContent = "0.0\t1e400\t3\n60.0\t90.0\t3\n";

        $chapters = $parser->parseString($edlContent);

        $this->assertCount(1, $chapters);
        $this->assertEquals(60, $chapters[0]->start_seconds);
        $this->assertEquals(90, $chapters[0]->end_seconds);
    }

    /**
     * The other member of the overflow family: a finite float past the
     * one-year ceiling. Unlike 1e400 above it survives the int cast intact,
     * so the old unclamped path emitted it as a ~387-day 'Segment' marker —
     * start 0 < end 40,000,000 passes the reversed-pair check and the huge
     * length passes the minimum-length check. The clamp must reject it.
     */
    public function testParseRejectsFiniteOversizedNumericSeconds(): void
    {
        $parser = new ComskipEdlParser(30);
        $edlContent = "0.0\t40000000.0\t3\n";

        $chapters = $parser->parseString($edlContent);

        $this->assertCount(0, $chapters);
    }

    /**
     * A HH:MM:SS stamp far past the one-year ceiling must be rejected, not
     * emitted as a marker with a meaningless int value (the old path
     * multiplied unbounded digits into hours*3600 with no range check).
     */
    public function testParseRejectsOversizedHhMmSsSeconds(): void
    {
        $parser = new ComskipEdlParser(30);
        $edlContent = "99999999999:00:00\t99999999999:10:00\t3\n";

        $chapters = $parser->parseString($edlContent);

        $this->assertCount(0, $chapters);
    }

    /**
     * The clamp boundary itself is inclusive: a row ending exactly at the
     * one-year ceiling still parses (rejection is for overflow, not for
     * long-running content).
     */
    public function testParseAcceptsClampBoundarySeconds(): void
    {
        $parser = new ComskipEdlParser(30);
        $edlContent = "31535940\t31536000\t3\n";

        $chapters = $parser->parseString($edlContent);

        $this->assertCount(1, $chapters);
        $this->assertEquals(31535940, $chapters[0]->start_seconds);
        $this->assertEquals(31536000, $chapters[0]->end_seconds);
    }

    /**
     * An unreadable type field used to fall back to 0 — "Cut" — silently
     * mislabelling the row as a commercial cut. An unknown type now stays
     * unknown and labels generically.
     */
    public function testParseLabelsUnknownTypeAsSegmentNotCut(): void
    {
        $parser = new ComskipEdlParser(30);
        $edlContent = "0.0\t45.0\tx\n";

        $chapters = $parser->parseString($edlContent);

        $this->assertCount(1, $chapters);
        $this->assertStringContainsString('Segment', $chapters[0]->title);
        $this->assertStringNotContainsString('Cut', $chapters[0]->title);
    }

    /**
     * Fractional and negative type fields are equally unreadable under EDL
     * grammar (types are non-negative integers): generic label, not a cast
     * guess at 2 (Scene) or a wrapped value.
     */
    public function testParseLabelsFractionalAndNegativeTypesAsSegment(): void
    {
        $parser = new ComskipEdlParser(30);
        $edlContent = "0.0\t45.0\t2.5\n100.0\t160.0\t-2\n";

        $chapters = $parser->parseString($edlContent);

        $this->assertCount(2, $chapters);
        $this->assertStringContainsString('Segment', $chapters[0]->title);
        $this->assertStringContainsString('Segment', $chapters[1]->title);
    }

    /**
     * Control for the two tests above: type 0 is a real EDL type and must
     * still label as "Cut" — the generic fallback applies only to garbage.
     */
    public function testParseKeepsCutLabelForKnownTypeZero(): void
    {
        $parser = new ComskipEdlParser(30);
        $edlContent = "0.0\t45.0\t0\n";

        $chapters = $parser->parseString($edlContent);

        $this->assertCount(1, $chapters);
        $this->assertStringContainsString('Cut', $chapters[0]->title);
    }

    /**
     * The reader used to slurp any size the file claimed to have. An EDL is
     * a few KB of text; a hostile or corrupt multi-megabyte file on the
     * recording share must fail loudly at the read cap instead of being
     * pulled into memory.
     */
    public function testParseThrowsWhenEdlExceedsReadCap(): void
    {
        $parser = new ComskipEdlParser(30);
        // One real row plus padding past the 1 MiB cap (junk lines carry no
        // tabs and are ignored by the line parser; only the size matters).
        $content = str_pad("0.0\t45.0\t3\n", 1_048_577, "junk\n");
        $tempFile = tempnam(sys_get_temp_dir(), 'comskip_cap_') . '.edl';
        file_put_contents($tempFile, $content);

        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('byte read cap');
            $parser->parse($tempFile);
        } finally {
            unlink($tempFile);
        }
    }

    /**
     * Boundary for the cap above: a file of exactly the cap is still read
     * and parsed — the check rejects overflow, not large-but-legal content.
     */
    public function testParseAcceptsEdlOfExactlyTheReadCap(): void
    {
        $parser = new ComskipEdlParser(30);
        $content = str_pad("0.0\t45.0\t3\n", 1_048_576, "junk\n");
        $this->assertSame(1_048_576, strlen($content));
        $tempFile = tempnam(sys_get_temp_dir(), 'comskip_edge_') . '.edl';
        file_put_contents($tempFile, $content);

        try {
            $chapters = $parser->parse($tempFile);

            $this->assertCount(1, $chapters);
            $this->assertEquals(0, $chapters[0]->start_seconds);
        } finally {
            unlink($tempFile);
        }
    }
}
