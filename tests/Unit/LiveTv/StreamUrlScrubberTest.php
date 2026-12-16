<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\LiveTv;

use Phlix\LiveTv\StreamUrlScrubber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * phlix-server-stream-037 — provider stream URLs carry access tokens in the
 * query string, and those must not land in the log. The scrub helper is the
 * SSOT for the redaction (M3UParser posture, generalised from
 * SyncPlayAuthMiddleware::redactTokenQuery); these are its pure-input pins.
 *
 * Law pinned here as well as by the consumer tests: the scrub is LOG-ONLY —
 * a secret name becomes `name=[redacted]` while scheme/host/path, non-secret
 * parameters, valueless flags and the fragment stay byte-identical.
 */
final class StreamUrlScrubberTest extends TestCase
{
    public function testTokenValueIsRedacted(): void
    {
        $this->assertSame(
            'http://prov.example/live/1.ts?token=[redacted]',
            StreamUrlScrubber::scrub('http://prov.example/live/1.ts?token=S3CRITBYTES')
        );
    }

    public function testNonSecretParametersStayByteIdentical(): void
    {
        $this->assertSame(
            'http://prov.example/live/1.ts?quality=high&token=[redacted]&v=2',
            StreamUrlScrubber::scrub('http://prov.example/live/1.ts?quality=high&token=S3CRITBYTES&v=2')
        );
    }

    public function testParameterNameMatchingIsCaseInsensitive(): void
    {
        $this->assertSame(
            'http://prov.example/l.ts?TOKEN=[redacted]',
            StreamUrlScrubber::scrub('http://prov.example/l.ts?TOKEN=S3CRITBYTES')
        );
    }

    public function testMultipleSecretsAreAllRedacted(): void
    {
        $this->assertSame(
            'http://prov.example/l.ts?token=[redacted]&api_key=[redacted]&keep=c',
            StreamUrlScrubber::scrub('http://prov.example/l.ts?token=AAA&api_key=BBB&keep=c')
        );
    }

    public function testFragmentIsPreservedAndItsBytesAreNotScanned(): void
    {
        $this->assertSame(
            'http://prov.example/l.ts?token=[redacted]#frag',
            StreamUrlScrubber::scrub('http://prov.example/l.ts?token=S3CRITBYTES#frag')
        );

        $this->assertSame(
            'http://prov.example/l.ts?token=[redacted]#f?y',
            StreamUrlScrubber::scrub('http://prov.example/l.ts?token=AAA#f?y')
        );
    }

    public function testUrlWithoutQueryIsReturnedUnchanged(): void
    {
        $this->assertSame(
            'http://prov.example/live/1.ts',
            StreamUrlScrubber::scrub('http://prov.example/live/1.ts')
        );
    }

    public function testValuelessFlagParameterIsKept(): void
    {
        $this->assertSame(
            'http://prov.example/l.ts?debug&token=[redacted]',
            StreamUrlScrubber::scrub('http://prov.example/l.ts?debug&token=AAA')
        );
    }

    public function testEmptySecretValueIsStillRedacted(): void
    {
        $this->assertSame(
            'http://prov.example/l.ts?token=[redacted]',
            StreamUrlScrubber::scrub('http://prov.example/l.ts?token=')
        );
    }

    public function testPercentEncodedSecretNameIsCaughtButKeptRawInOutput(): void
    {
        $this->assertSame(
            'http://prov.example/l.ts?acc%65ss_token=[redacted]',
            StreamUrlScrubber::scrub('http://prov.example/l.ts?acc%65ss_token=S3CRITBYTES')
        );
    }

    public function testSecretNameIsMatchedExactlyNotAsPrefix(): void
    {
        $this->assertSame(
            'http://prov.example/l.ts?keyring=abc&key=[redacted]',
            StreamUrlScrubber::scrub('http://prov.example/l.ts?keyring=abc&key=XYZ')
        );
    }

    /**
     * Data provider: every closed-list credential name must redact.
     *
     * @return array<array{string}>
     */
    public static function provideSecretNames(): array
    {
        return [
            ['token'],
            ['access_token'],
            ['id_token'],
            ['refresh_token'],
            ['api_key'],
            ['apikey'],
            ['key'],
            ['secret'],
            ['client_secret'],
            ['password'],
            ['passwd'],
            ['pass'],
            ['auth'],
            ['authorization'],
            ['sig'],
            ['signature'],
        ];
    }

    #[DataProvider('provideSecretNames')]
    public function testEveryClosedListNameRedacts(string $name): void
    {
        $this->assertSame(
            'http://prov.example/l.ts?' . $name . '=[redacted]',
            StreamUrlScrubber::scrub('http://prov.example/l.ts?' . $name . '=S3CRITBYTES')
        );
    }

    public function testNonSecretNamesAreNeverTouched(): void
    {
        $this->assertSame(
            'http://prov.example/l.ts?channel=7&quality=high&start=0',
            StreamUrlScrubber::scrub('http://prov.example/l.ts?channel=7&quality=high&start=0')
        );
    }

    public function testScrubIsIdempotent(): void
    {
        $once = StreamUrlScrubber::scrub('http://prov.example/l.ts?token=AAA&keep=c');
        $this->assertSame($once, StreamUrlScrubber::scrub($once));
    }
}
