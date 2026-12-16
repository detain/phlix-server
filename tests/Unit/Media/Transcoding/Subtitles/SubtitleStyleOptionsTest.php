<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Transcoding\Subtitles;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Phlix\Media\Transcoding\Subtitles\SubtitleStyleOptions;

class SubtitleStyleOptionsTest extends TestCase
{
    public function test_defaults(): void
    {
        $style = new SubtitleStyleOptions();

        $this->assertSame('Arial', $style->font_name);
        $this->assertSame(24, $style->font_size);
        $this->assertSame('&H00FFFFFF', $style->primary_color);
        $this->assertSame('&H00000000', $style->outline_color);
        $this->assertSame(2, $style->outline_thickness);
        $this->assertSame('bottom', $style->position);
        $this->assertSame(10, $style->margin);
    }

    public function test_custom_values(): void
    {
        $style = new SubtitleStyleOptions(
            font_name: 'Verdana',
            font_size: 32,
            primary_color: '&H00FFFF00',
            outline_color: '&H000000FF',
            outline_thickness: 3,
            position: 'top',
            margin: 20
        );

        $this->assertSame('Verdana', $style->font_name);
        $this->assertSame(32, $style->font_size);
        $this->assertSame('&H00FFFF00', $style->primary_color);
        $this->assertSame('&H000000FF', $style->outline_color);
        $this->assertSame(3, $style->outline_thickness);
        $this->assertSame('top', $style->position);
        $this->assertSame(20, $style->margin);
    }

    public function test_to_ass_style(): void
    {
        $style = new SubtitleStyleOptions(
            font_name: 'Arial',
            font_size: 24,
            primary_color: '&H00FFFFFF',
            outline_color: '&H00000000',
            outline_thickness: 2,
            position: 'bottom',
            margin: 10
        );

        $assStyle = $style->toAssStyle();

        $this->assertStringContainsString('FontName=Arial', $assStyle);
        $this->assertStringContainsString('FontSize=24', $assStyle);
        $this->assertStringContainsString('PrimaryColour=&H00FFFFFF', $assStyle);
        $this->assertStringContainsString('OutlineColour=&H00000000', $assStyle);
        $this->assertStringContainsString('Outline=2', $assStyle);
        $this->assertStringContainsString('MarginV=10', $assStyle);
        $this->assertStringContainsString('Alignment=2', $assStyle); // Bottom center
    }

    public function test_to_ass_style_top_position(): void
    {
        $style = new SubtitleStyleOptions(
            font_name: 'Times New Roman',
            font_size: 28,
            primary_color: '&H00FF0000',
            outline_color: '&H0000FF00',
            outline_thickness: 1,
            position: 'top',
            margin: 15
        );

        $assStyle = $style->toAssStyle();

        $this->assertStringContainsString('FontName=Times New Roman', $assStyle);
        $this->assertStringContainsString('Alignment=5', $assStyle); // Top center
    }

    public function test_to_ass_style_absolute_position(): void
    {
        $style = new SubtitleStyleOptions(
            position: 'absolute',
            margin: 5
        );

        $assStyle = $style->toAssStyle();

        // 'absolute' position falls to else branch which defaults to bottom center
        $this->assertStringContainsString('Alignment=2', $assStyle);
    }

    public function test_to_srt_style_returns_empty(): void
    {
        $style = new SubtitleStyleOptions();

        // SRT doesn't support style via FFmpeg
        $this->assertSame('', $style->toSrtStyle());
    }

    public function test_immutability(): void
    {
        $style = new SubtitleStyleOptions(font_name: 'Courier New');

        // Properties are readonly - verify we can still read them
        $this->assertSame('Courier New', $style->font_name);
    }

    /**
     * S-server-stream-13: every token spliced verbatim into the ASS style
     * (`FontName=%s`, `PrimaryColour=%s`, `OutlineColour=%s`) is whitelist-
     * checked at the seam. Anything carrying a filtergraph or shell met —
     * quote, comma, colon, backslash, `$(`, backtick, `;`, newline — is
     * refused outright before a single sprintf can run.
     *
     * @return array<string, array{string}>
     */
    public static function hostileFontNameProvider(): array
    {
        return [
            'quote+comma splice' => ["Arial',FontSize=9"],
            'command substitution' => ['$(touch /tmp/phlix-pwned)'],
            'backtick substitution' => ['Arial`touch /tmp/phlix-pwned`'],
            'graph filter separator' => ['a:b'],
            'graph escape char' => ['a\\b'],
            'comma separator' => ['a,b'],
            'semicolon shell join' => ['a;b'],
            'double quote' => ['Arial x"y'],
            'pipe' => ['a|b'],
            'newline' => ["Arial\nFontName=x"],
            'leading non-alnum' => ['-Arial'],
            'empty' => [''],
        ];
    }

    #[DataProvider('hostileFontNameProvider')]
    public function test_hostile_font_name_rejected_at_the_seam(string $font): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('font_name is outside the ffmpeg filtergraph allowlist');

        new SubtitleStyleOptions(font_name: $font);
    }

    /**
     * S-server-stream-13: colour tokens must stay ARGB-hex-shaped — no
     * trailing payload, no missing `&H`, no non-hex garbage.
     *
     * @return array<string, array{string, string}>
     */
    public static function hostileColorProvider(): array
    {
        return [
            'bare hex' => ['primary_color', 'FFFFFF'],
            'non-hex digits' => ['primary_color', '&HZZZZZZ'],
            'shell append' => ['primary_color', '&H00FFFFFF;rm -rf /'],
            'trailing newline' => ['primary_color', "&H00FFFF00\n"],
            'short hex' => ['outline_color', '&HFFF'],
            'long hex' => ['outline_color', '&H00FFFFFF0'],
            'backtick' => ['outline_color', "&H00FF`id`00"],
        ];
    }

    #[DataProvider('hostileColorProvider')]
    public function test_hostile_color_rejected_at_the_seam(string $slot, string $color): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($slot . ' is outside the ARGB-hex allowlist');

        /** @psalm-suppress InvalidArgument -- single named-arg spread: other ctor params keep defaults */
        new SubtitleStyleOptions(...[$slot => $color]);
    }

    /**
     * The whitelist must accept the honest shapes (letters/digits/space/._-
     * names, 6- and 8-digit ARGB hex) so real catalogs keep rendering.
     */
    public function test_legit_style_tokens_still_construct(): void
    {
        $style = new SubtitleStyleOptions(
            font_name: 'DejaVu Sans-Bold_2',
            primary_color: '&HFFFFFF',
            outline_color: '&H00FFAA33',
        );

        $this->assertStringContainsString('FontName=DejaVu Sans-Bold_2', $style->toAssStyle());
        $this->assertStringContainsString('PrimaryColour=&HFFFFFF', $style->toAssStyle());
    }
}
