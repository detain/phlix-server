<?php

/**
 * Phlix media server component: Admin.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Admin;

use Phlix\Common\Token;
use Smarty\Smarty;

/**
 * Delivers admin-issued password-reset tokens by email (S-server-once-33).
 *
 * The transport, wiring and failure semantics deliberately mirror
 * {@see NewsletterSender}: the same config/newsletter.php sender identity
 * (from_email/from_name), the same mail() seam split (protected
 * transportMail / private dispatchMail) so unit tests can pin the wire
 * without a mailer, and the same never-placeholder posture — a blank or
 * missing from_email means UNCONFIGURED and the caller must surface the
 * fix instructions instead of sending anything (platform-051 law).
 *
 * There is no phantom web link in the body: the redeem instructions name the
 * API endpoint and the CLI fallback, and an absolute portal link is included
 * only when newsletter.base_url is actually configured (M-SERVER-02/03 law).
 *
 * @package Phlix\Admin
 * @since   2026-12-04
 */
class PasswordResetMailer
{
    /**
     * @param array<string, mixed> $config      newsletter config array (from_email/from_name/base_url keys).
     * @param string               $templateDir Template root containing emails/.
     */
    public function __construct(
        private readonly array $config = [],
        private readonly string $templateDir = 'public/templates',
    ) {
    }

    /**
     * Whether this install can deliver password-reset email at all.
     *
     * A null, blank, or non-string from_email is UNCONFIGURED (no placeholder
     * sender is ever invented — platform-051 refuse law).
     */
    public function isConfigured(): bool
    {
        return $this->configuredFromEmail() !== null;
    }

    /**
     * The operator-facing fix sentence for the unconfigured arm.
     */
    public function refusalMessage(): string
    {
        return 'Password reset email could not be sent: no sender address is configured '
            . '(set newsletter.from_email in the server config). Use the CLI reset instead: '
            . 'bin/phlix user:reset-password <username>.';
    }

    /**
     * Send the reset instructions for one freshly minted token.
     *
     * @param string $recipientEmail Account email address (envelope + header recipient).
     * @param string $username       Account username (token bearer, shown in body).
     * @param string $plainToken     The plaintext one-time token — the ONLY place
     *                               it ever leaves the process.
     * @param int    $expiresAt      Unix seconds when the token lapses.
     *
     * @throws \RuntimeException When unconfigured (before any send is attempted)
     *                           or when the transport reports failure.
     */
    public function send(string $recipientEmail, string $username, string $plainToken, int $expiresAt): void
    {
        $fromEmail = $this->configuredFromEmail();
        if ($fromEmail === null) {
            throw new \RuntimeException($this->refusalMessage());
        }

        $minutes = max(1, (int) floor(($expiresAt - time()) / 60));
        $content = $this->renderEmail($username, $plainToken, $minutes);
        $fromName = is_string($this->config['from_name'] ?? null) && $this->config['from_name'] !== ''
            ? $this->config['from_name']
            : 'Phlix Media Server';

        $wire = self::composeEmail($content, $recipientEmail, $username, $fromName, $fromEmail);
        $this->dispatchMail($wire);
    }

    /**
     * Render the password_reset template into subject/html/plain parts.
     *
     * @return array{subject: string, html_body: string, plain_text: string}
     */
    public function renderEmail(string $username, string $plainToken, int $minutes): array
    {
        $subject = 'Reset your Phlix password';

        $portalHint = null;
        $baseUrl = is_string($this->config['base_url'] ?? null) ? rtrim($this->config['base_url'], '/') : '';
        if ($baseUrl !== '') {
            $portalHint = $baseUrl . '/login';
        }

        $resetHost = $baseUrl !== '' ? (string) parse_url($baseUrl, PHP_URL_HOST) : '';
        $resetEndpoint = $resetHost . '/api/v1/auth/reset-password';

        $plainLines = [
            "A Phlix server administrator has issued a password reset for the account \"" . $username . "\".",
            '',
            'Your one-time reset token (valid for about ' . $minutes . ' minute' . ($minutes === 1 ? '' : 's') . '):',
            '',
            '    ' . $plainToken,
            '',
            'Complete the reset by sending this token to the server:',
            '',
            '    POST ' . $resetEndpoint,
            '',
            '    with a JSON body: {"identifier": "USERNAME", "token": "THE-TOKEN-ABOVE",',
            '    "password": "YOUR-NEW-PASSWORD"}',
            '',
            'After the reset completes you sign in with the new password as usual.',
            'If this was not you, ignore this email — the token expires on its own,',
            'but ask your administrator to reset the password again to clear the hold.',
            '',
            'Server operators can also finish the reset from the CLI:',
            '    bin/phlix user:reset-password ' . $username . ' --password=NEW-PASSWORD',
        ];
        $plainText = implode("\n", $plainLines);

        $smarty = $this->createSmarty();
        $smarty->assign('username', $username);
        $smarty->assign('token', $plainToken);
        $smarty->assign('minutes', $minutes);
        $smarty->assign('portal_url', $portalHint);
        $smarty->assign('subject', $subject);
        $smarty->assign('year', (int) date('Y'));
        $htmlBody = $smarty->fetch('emails/password_reset.tpl');

        return ['subject' => $subject, 'html_body' => $htmlBody, 'plain_text' => $plainText];
    }

    private function createSmarty(): Smarty
    {
        $smarty = new Smarty();
        $smarty->setTemplateDir($this->templateDir);
        $compileDir = sys_get_temp_dir() . '/smarty/templates_c';
        $cacheDir = sys_get_temp_dir() . '/smarty/cache';
        if (!is_dir($compileDir)) {
            @mkdir($compileDir, 0755, true);
        }
        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0755, true);
        }
        $smarty->setCompileDir($compileDir);
        $smarty->setCacheDir($cacheDir);
        $smarty->setForceCompile(false);
        return $smarty;
    }

    /**
     * @return string|null The configured sender address, null when unset.
     */
    private function configuredFromEmail(): ?string
    {
        $from = $this->config['from_email'] ?? null;
        if (!is_string($from) || trim($from) === '') {
            return null;
        }
        return trim($from);
    }

    /**
     * Hand the composed wire to the transport; a false return is a failure
     * with the last mail() error attached (same law as NewsletterSender).
     *
     * @param array{envelope_to: string, subject: string, body: string, headers: string} $wire
     */
    protected function dispatchMail(array $wire): void
    {
        error_clear_last();
        if (!$this->transportMail($wire)) {
            throw new \RuntimeException(self::mailFailureMessage(error_get_last()));
        }
    }

    /**
     * The mail() seam — overridden in tests to capture wires.
     *
     * @param array{envelope_to: string, subject: string, body: string, headers: string} $wire
     */
    protected function transportMail(array $wire): bool
    {
        return @mail($wire['envelope_to'], $wire['subject'], $wire['body'], $wire['headers']);
    }

    /**
     * @param array<string, mixed>|null $lastError
     */
    public static function mailFailureMessage(?array $lastError): string
    {
        $detail = is_string($lastError['message'] ?? null) ? $lastError['message'] : '';
        if ($detail !== '') {
            return 'Failed to send password reset email: ' . $detail;
        }
        return 'Failed to send password reset email: mail() returned false with no error recorded by PHP';
    }

    /**
     * @param array{subject: string, html_body: string, plain_text: string} $content
     *
     * @return array{envelope_to: string, subject: string, body: string, headers: string}
     */
    private static function composeEmail(
        array $content,
        string $recipientEmail,
        string $recipientName,
        string $fromName,
        string $fromEmail
    ): array {
        $boundary = self::generateMimeBoundary();

        $plainPart = chunk_split(base64_encode($content['plain_text']), 76, "\r\n");
        $htmlPart = chunk_split(base64_encode($content['html_body']), 76, "\r\n");

        $body = ''
            . "--{$boundary}\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . $plainPart
            . "--{$boundary}\r\n"
            . "Content-Type: text/html; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . $htmlPart
            . "--{$boundary}--\r\n";

        $headers = implode("\r\n", [
            'MIME-Version: 1.0',
            'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
            'From: ' . self::headerDisplayName($fromName) . ' <' . self::headerAddress($fromEmail) . '>',
            'To: ' . self::headerDisplayName($recipientName),
            'X-Mailer: Phlix-Media-Server',
        ]);

        return [
            'envelope_to' => $recipientEmail,
            'subject' => preg_replace('/[\x00-\x1F\x7F]/', ' ', $content['subject']) ?? $content['subject'],
            'body' => $body,
            'headers' => $headers,
        ];
    }

    private static function generateMimeBoundary(): string
    {
        return Token::prefixed('phlix-', 16);
    }

    private static function headerDisplayName(string $name): string
    {
        $clean = preg_replace('/[\x00-\x1F\x7F]/', '', $name) ?? '';
        $escaped = str_replace(['\\', '"'], ['\\\\', '\\"'], $clean);
        return '"' . $escaped . '"';
    }

    private static function headerAddress(string $address): string
    {
        return preg_replace('/[\x00-\x1F\x7F<>\\\\]/', '', $address) ?? '';
    }
}
