<?php

/**
 * Phlix media server component: Admin.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Admin;

use Phlix\Admin\PasswordResetMailer;
use PHPUnit\Framework\TestCase;

/**
 * S-server-once-33 (finding phlix-server-once-002): the mailer is the reason
 * the admin reset is no longer a lockout trap — its refusal law (never invent
 * a placeholder sender, platform-051) is what lets the endpoint refuse BEFORE
 * latching the account, and its wire is the only plane the plaintext token
 * ever leaves the process on.
 *
 * @package Phlix\Tests\Unit\Admin
 * @since   2026-12-04
 */
final class PasswordResetMailerTest extends TestCase
{
    private const TEMPLATE_DIR = __DIR__ . '/../../../public/templates';

    /**
     * A mailer whose transport records wires instead of calling mail().
     *
     * @param array<int, array<string, string>> $wires
     */
    private function capturingMailer(array &$wires, bool $transportResult = true): PasswordResetMailer
    {
        $templateDir = realpath(__DIR__ . '/../../../public/templates') ?: 'public/templates';
        return new class ($wires, $transportResult, $templateDir) extends PasswordResetMailer {
            /** @var array<int, array<string, string>> */
            public array $capture;

            public bool $ok;

            /** @param array<int, array<string, string>> $wires */
            public function __construct(array &$wires, bool $ok, string $templateDir)
            {
                $this->capture = &$wires;
                $this->ok = $ok;
                parent::__construct(['from_email' => 'phlix@example.test'], $templateDir);
            }

            #[\Override]
            protected function transportMail(array $wire): bool
            {
                $this->capture[] = $wire;
                return $this->ok;
            }
        };
    }

    public function testUnconfiguredSenderRefusesWithTheFixSentenceBeforeAnySend(): void
    {
        $mailer = new PasswordResetMailer([], self::TEMPLATE_DIR);
        $this->assertFalse($mailer->isConfigured());

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($mailer->refusalMessage());
        $mailer->send('alice@example.test', 'alice', 'TOK', time() + 900);
    }

    public function testBlankAndNonStringSendersCountAsUnconfigured(): void
    {
        foreach ([['from_email' => ''], ['from_email' => '   '], ['from_email' => 42], []] as $case) {
            $this->assertFalse(
                (new PasswordResetMailer($case, self::TEMPLATE_DIR))->isConfigured(),
                'sender config ' . json_encode($case) . ' must be treated as unconfigured (no placeholder law)'
            );
        }
    }

    public function testConfiguredSenderIsTheTrimmedAddress(): void
    {
        $this->assertTrue((new PasswordResetMailer(['from_email' => ' phlix@example.test '], self::TEMPLATE_DIR))->isConfigured());
    }

    public function testSendComposesTheMultipartWireCarryingTheToken(): void
    {
        $wires = [];
        $mailer = $this->capturingMailer($wires);
        $mailer->send('alice@example.test', 'alice', 'TOK-PLAINTEXT-999', time() + 900);

        $this->assertCount(1, $wires);
        $wire = $wires[0];

        $this->assertSame('alice@example.test', $wire['envelope_to']);
        $this->assertSame('Reset your Phlix password', $wire['subject']);

        $this->assertStringContainsString('MIME-Version: 1.0', $wire['headers']);
        $this->assertStringContainsString('multipart/alternative; boundary="', $wire['headers']);
        $this->assertStringContainsString('From: "Phlix Media Server" <phlix@example.test>', $wire['headers']);
        $this->assertStringContainsString('To: "alice"', $wire['headers']);
        $this->assertStringContainsString('X-Mailer: Phlix-Media-Server', $wire['headers']);

        // The plaintext part must decode to a body naming the redeem endpoint,
        // the token itself, and the CLI escape hatch — in the account's
        // username context. The wire is the token's only exit from the process.
        $this->assertMatchesRegularExpression('/boundary="([^"]+)"/', $wire['headers'], 'a MIME boundary must be declared');
        $this->assertStringContainsString('Content-Type: text/plain', $wire['body']);
        $sections = explode("\r\n\r\n", $wire['body']);
        $section = (string) ($sections[1] ?? '');
        $cut = strpos($section, "\r\n--");
        if ($cut !== false) {
            $section = substr($section, 0, $cut);
        }
        $plain = (string) base64_decode(str_replace(["\r\n", "\n", ' ', "\t"], '', $section), true);
        $this->assertNotSame('', $plain, 'the plain MIME part must strict-decode');
        $this->assertStringContainsString('TOK-PLAINTEXT-999', $plain);
        $this->assertStringContainsString('/api/v1/auth/reset-password', $plain);
        $this->assertStringContainsString('bin/phlix user:reset-password alice', $plain);
        $this->assertStringContainsString('alice', $plain);

        // HTML part present and distinct.
        $this->assertStringContainsString('Content-Type: text/html', $wire['body']);
    }

    public function testTransportFailureThrowsTheMailFailureSentence(): void
    {
        $wires = [];
        $mailer = $this->capturingMailer($wires, false);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Failed to send password reset email');
        $mailer->send('alice@example.test', 'alice', 'TOK', time() + 900);
        // unreachable; captured wire proves the attempt itself never silently passes.
    }

    public function testMailFailureMessageShapes(): void
    {
        $this->assertSame(
            'Failed to send password reset email: smtp said no',
            PasswordResetMailer::mailFailureMessage(['message' => 'smtp said no'])
        );
        $this->assertSame(
            'Failed to send password reset email: mail() returned false with no error recorded by PHP',
            PasswordResetMailer::mailFailureMessage(null)
        );
        $this->assertSame(
            'Failed to send password reset email: mail() returned false with no error recorded by PHP',
            PasswordResetMailer::mailFailureMessage(['message' => ''])
        );
    }

    public function testRenderEmailCarriesMinutesPluralisationAndNoPhantomHost(): void
    {
        $mailer = new PasswordResetMailer(['from_email' => 'phlix@example.test'], self::TEMPLATE_DIR);

        $plain15 = $mailer->renderEmail('bob', 'TKN', 15)['plain_text'];
        $this->assertStringContainsString('about 15 minutes', $plain15);
        $this->assertStringContainsString('    TKN', $plain15);

        $plainOne = $mailer->renderEmail('bob', 'TKN', 1)['plain_text'];
        $this->assertStringContainsString('about 1 minute)', $plainOne);
        $this->assertStringNotContainsString('1 minutes', $plainOne);

        // M-SERVER-03 law: with no base_url configured the email must not
        // print a phantom portal host — the path form is used.
        $this->assertStringNotContainsString('http://', $plain15);
        $this->assertStringContainsString('POST /api/v1/auth/reset-password', $plain15);

        $content = $mailer->renderEmail('bob', 'TKN', 15);
        $this->assertSame('Reset your Phlix password', $content['subject']);
        $this->assertStringContainsString('TKN', $content['html_body']);
    }

    public function testBaseUrlHintIsHostScopedNotSchemaBearing(): void
    {
        $mailer = new PasswordResetMailer(
            ['from_email' => 'phlix@example.test', 'base_url' => 'https://phlix.example.test/'],
            self::TEMPLATE_DIR
        );
        $plain = $mailer->renderEmail('bob', 'TKN', 15)['plain_text'];
        // Trailing slash trimmed by the hint law; the plain body cites the
        // host+path form of the redeem endpoint, not a signed URL.
        $this->assertStringContainsString('phlix.example.test/api/v1/auth/reset-password', $plain);
    }
    /**
     * r1 minor (S-server-once-33-r1): the delivered HTML is an injection
     * surface — usernames are charset-unconstrained (AuthManager only bounds
     * length) and base_url is free-form config — yet createSmarty() carries no
     * default_modifiers, so every dynamic var must be escaped AT THE TEMPLATE,
     * matching newsletter.tpl's house idiom. This pin renders hostile-but-valid
     * values and asserts the wire only ever carries escaped forms; it is red
     * against the unescaped template by construction.
     */
    public function testTemplateEscapesHtmlBearingDynamicVars(): void
    {
        $mailer = new PasswordResetMailer(
            ['from_email' => 'phlix@example.test', 'base_url' => 'https://portal.example.test/<x>&y'],
            self::TEMPLATE_DIR
        );

        $html = $mailer->renderEmail('H4x <script>alert(1)</script>', 'TKN', 15)['html_body'];

        $this->assertStringNotContainsString(
            '<script>alert(1)</script>',
            $html,
            'raw username markup must never reach the wire'
        );
        $this->assertStringContainsString('H4x &lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString(
            'https://portal.example.test/<x>&y',
            $html,
            'raw portal_url markup must never reach the wire'
        );
        $this->assertStringContainsString('href="https://portal.example.test/&lt;x&gt;&amp;y/login"', $html);
        $this->assertStringContainsString('>https://portal.example.test/&lt;x&gt;&amp;y/login<', $html);

        $template = (string) file_get_contents(self::TEMPLATE_DIR . '/emails/password_reset.tpl');
        $this->assertStringContainsString('{' . '$username|escape:' . "'html'}", $template);
        $this->assertSame(2, substr_count($template, '{' . '$portal_url|escape:' . "'html'}"));
    }
}
