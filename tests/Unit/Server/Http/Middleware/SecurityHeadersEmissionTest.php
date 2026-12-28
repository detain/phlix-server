<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Http\Middleware;

use Phlix\Admin\SettingsRepository;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Server\Http\Middleware\SecurityHeaders;
use Phlix\Server\Http\Middleware\SecurityHeadersPolicy;
use Phlix\Server\Http\Response;
use PHPUnit\Framework\TestCase;

/**
 * W4 — the END-TO-END header emission: policy values → wire-visible headers.
 *
 * SecurityHeadersPolicyTest pins the decision table; this file pins that
 * `decorate()` actually CONSUMES the policy — the pre-W4 class emitted both
 * values from literals, so a policy threaded but ignored would pass every
 * other test estate-wide. Includes the legacy caller-wins guards and the
 * NONE-sentinel omission — and, since S-http-27 (finding
 * phlix-server-http-032), the `PHLIX_PUBLIC_SCHEME` gate arms for the HSTS
 * default: trustworthy `https`, suppressing plain-text `http`, the byte-
 * identical legacy emission for the undeclared knob, and the junk warning.
 */
final class SecurityHeadersEmissionTest extends TestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // The scheme gate reads the env per response — control the knob so
        // no ambient value can leak into (or out of) these pins.
        putenv(SecurityHeaders::ENV_PUBLIC_SCHEME);
    }

    #[\Override]
    protected function tearDown(): void
    {
        putenv(SecurityHeaders::ENV_PUBLIC_SCHEME);

        parent::tearDown();
        // 2026-12-16 (PHPUnit 12, CI-serial Server corpus): this file points the
        // logging factory at temp configs; without this exit pair the next file in
        // the one-process run resolves a deleted path and belts its zero-handler
        // announcement into an innocent test captured output (risky).
        LoggerFactory::reset();
        LoggerFactory::init(dirname(__DIR__, 5) . '/config/logger.php');
    }

    public function test_default_construction_reproduces_the_pre_key_headers_byte_identically(): void
    {
        $headers = $this->decorate(new SecurityHeaders());

        self::assertSame('SAMEORIGIN', $headers['X-Frame-Options']);
        self::assertSame('max-age=31536000; includeSubDomains', $headers['Strict-Transport-Security']);
        self::assertSame('nosniff', $headers['X-Content-Type-Options']);
    }

    public function test_configured_values_reach_the_wire_per_request(): void
    {
        $decorator = new SecurityHeaders($this->policy([
            SecurityHeadersPolicy::SETTING_KEY_HSTS_MAX_AGE => 3600,
            SecurityHeadersPolicy::SETTING_KEY_FRAME_OPTIONS => 'DENY',
        ]));

        // LIVE read law: a second decorate on a FRESH response reflects the
        // same values without rebuilding anything (the decorator instance is
        // memoised per worker by HttpHandler — correctness rests on live reads).
        foreach ([$decorator, $decorator] as $d) {
            $headers = $this->decorate($d);
            self::assertSame('max-age=3600; includeSubDomains', $headers['Strict-Transport-Security']);
            self::assertSame('DENY', $headers['X-Frame-Options']);
        }
    }

    public function test_zero_max_age_emits_the_clear_the_pin_signal(): void
    {
        $headers = $this->decorate($this->decoratorWith([
            SecurityHeadersPolicy::SETTING_KEY_HSTS_MAX_AGE => 0,
        ]));

        self::assertSame('max-age=0; includeSubDomains', $headers['Strict-Transport-Security']);
    }

    public function test_none_sentinel_omits_the_legacy_frame_header_only(): void
    {
        $headers = $this->decorate($this->decoratorWith([
            SecurityHeadersPolicy::SETTING_KEY_FRAME_OPTIONS => 'NONE',
        ]));

        self::assertArrayNotHasKey('X-Frame-Options', $headers, 'NONE must omit the legacy header.');
        self::assertStringContainsString(
            "frame-ancestors 'self'",
            $headers['Content-Security-Policy'],
            'NONE governs ONLY X-Frame-Options; the always-on CSP frame-ancestors must remain.'
        );
    }

    public function test_caller_supplied_headers_still_win_over_configured_values(): void
    {
        // The hasHeader guards predate W4 and must keep beating BOTH the
        // defaults and the configured overrides (case-insensitively).
        $response = (new Response())
            ->header('x-frame-options', 'deny')
            ->header('strict-transport-security', 'max-age=7');

        $decorated = $this->decoratorWith([
            SecurityHeadersPolicy::SETTING_KEY_FRAME_OPTIONS => 'SAMEORIGIN',
            SecurityHeadersPolicy::SETTING_KEY_HSTS_MAX_AGE => 3600,
        ])->decorate($response);

        self::assertSame('deny', $decorated->headers['x-frame-options']);
        self::assertSame('max-age=7', $decorated->headers['strict-transport-security']);
    }

    // ---- the S-http-27 scheme gate ---------------------------------------------

    public function test_https_declaration_emits_the_hsts_default(): void
    {
        putenv(SecurityHeaders::ENV_PUBLIC_SCHEME . '=https');

        $headers = $this->decorate(new SecurityHeaders());

        self::assertSame(
            'max-age=31536000; includeSubDomains',
            $headers['Strict-Transport-Security'],
            'A TLS-front declaration is the trustworthy signal — the header must '
            . 'ride with the byte-identical legacy value.',
        );
    }

    public function test_plain_http_declaration_suppresses_the_hsts_default(): void
    {
        putenv(SecurityHeaders::ENV_PUBLIC_SCHEME . '=http');

        $headers = $this->decorate(new SecurityHeaders());

        self::assertArrayNotHasKey(
            'Strict-Transport-Security',
            $headers,
            'A positive plain-text front declaration must suppress the HSTS '
            . 'default (finding phlix-server-http-032).',
        );
        // Suppression is HSTS-ONLY — every other security default still rides.
        self::assertSame('nosniff', $headers['X-Content-Type-Options']);
        self::assertSame('SAMEORIGIN', $headers['X-Frame-Options']);
        self::assertArrayHasKey('Content-Security-Policy', $headers);

        // The raw-early-exit path shares the SAME single source, so it must
        // answer identically (minors M-SERVER-50's one-definition law).
        self::assertArrayNotHasKey('Strict-Transport-Security', (new SecurityHeaders())->headerValues([]));
    }

    public function test_plain_http_declaration_leaves_a_caller_supplied_hsts_untouched(): void
    {
        putenv(SecurityHeaders::ENV_PUBLIC_SCHEME . '=http');

        // The gate governs the DECORATOR'S DEFAULT only — a caller that
        // deliberately owns the header (caller-wins law) is not silenced.
        $response = (new SecurityHeaders())->decorate(
            (new Response())->header('strict-transport-security', 'max-age=63072000; preload')
        );

        self::assertSame(
            ['strict-transport-security'],
            array_values(array_filter(
                array_keys($response->headers),
                static fn (string $key): bool => strcasecmp($key, 'Strict-Transport-Security') === 0,
            )),
        );
        self::assertSame('max-age=63072000; preload', $response->headers['strict-transport-security']);
    }

    public function test_declaration_is_trimmed_and_case_folded(): void
    {
        putenv(SecurityHeaders::ENV_PUBLIC_SCHEME . '= HTTPS ');

        self::assertArrayHasKey(
            'Strict-Transport-Security',
            $this->decorate(new SecurityHeaders()),
        );
    }

    public function test_junk_declaration_warns_and_keeps_the_legacy_emission(): void
    {
        $headers = null;
        $log = $this->captureErrorLog(function () use (&$headers): void {
            putenv(SecurityHeaders::ENV_PUBLIC_SCHEME . '=ftp');

            try {
                $headers = $this->decorate(new SecurityHeaders());
            } finally {
                putenv(SecurityHeaders::ENV_PUBLIC_SCHEME);
            }
        });

        self::assertSame(
            'max-age=31536000; includeSubDomains',
            $headers['Strict-Transport-Security'],
            'A typo must never silently change security-header behavior — junk '
            . 'answers like the undeclared (legacy-emit) case.',
        );
        self::assertStringContainsString(
            'is neither https nor http',
            $log,
            'The junk value is not swallowed silently (E-04 one-line HTTP-channel '
            . 'warning idiom).',
        );
    }


    public function test_undeclared_knob_keeps_the_legacy_emission(): void
    {
        putenv(SecurityHeaders::ENV_PUBLIC_SCHEME);

        // Explicit sibling of test_default_construction_...: suppression needs
        // a POSITIVE 'http' declaration, so the shipped default stays intact
        // for every un-migrated deployment.
        self::assertArrayHasKey('Strict-Transport-Security', $this->decorate(new SecurityHeaders()));
    }

/**
     * Run $run with the shared LoggerFactory pointed at a scratch stream
     * handler and return what the channel logged (S-server-once-26: the HSTS
     * junk-scheme notice moved from raw stderr to the HTTP channel; same temp
     * logger.php shape as DashControllerTest::captureHttpLog).
     */
    private function captureErrorLog(callable $run): string
    {
        $dir = sys_get_temp_dir() . '/phlix-once26-sh-' . uniqid('', true);
        mkdir($dir, 0775, true);
        $file = $dir . '/channel.log';
        file_put_contents(
            $dir . '/logger.php',
            "<?php\nreturn [\n"
            . "    'default' => 'file',\n"
            . "    'handlers' => [\n"
            . "        'file' => [\n"
            . "            'type' => 'stream',\n"
            . "            'path' => " . var_export($file, true) . ",\n"
            . "            'level' => 'debug',\n"
            . "        ],\n"
            . "    ],\n"
            . "];\n",
        );
        LoggerFactory::reset();
        LoggerFactory::init($dir . '/logger.php');

        try {
            $run();

            return (string) file_get_contents($file);
        } finally {
            LoggerFactory::reset();
            // Boundary law (tests/bootstrap.php): a file that resets the factory
            // restores the configured state — never leave it bare for the next file.
            LoggerFactory::init(__DIR__ . '/../../../../../config/logger.php');
            foreach ([$file, $dir . '/logger.php'] as $scratch) {
                if (is_file($scratch)) {
                    unlink($scratch);
                }
            }
            @rmdir($dir);
        }
    }

    // ---- helpers -------------------------------------------------------------

    /**
     * @param array<string, mixed> $values keyed by settings key
     */
    private function decoratorWith(array $values): SecurityHeaders
    {
        return new SecurityHeaders($this->policy($values));
    }

    /**
     * @param array<string, mixed> $values keyed by settings key
     */
    private function policy(array $values): SecurityHeadersPolicy
    {
        $settings = $this->createMock(SettingsRepository::class);
        $settings
            ->method('getEffective')
            ->willReturnCallback(static fn (string $key): mixed => $values[$key] ?? null);

        return new SecurityHeadersPolicy($settings);
    }

    /**
     * @return array<string, string>
     */
    private function decorate(SecurityHeaders $decorator): array
    {
        return $decorator->decorate(new Response())->headers;
    }
}
