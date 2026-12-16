<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Auth\WebAuthn;

use Phlix\Auth\AuthManager;
use Phlix\Auth\WebAuthn\WebAuthnManager;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Server\Http\Controllers\WebAuthnController;
use Phlix\Server\Http\Request;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * minors M-SERVER-06 (W-min108): the four `catch (\InvalidArgumentException)`
 * arms in WebAuthnController used to render the manager's terse parser/ceremony
 * diagnostics verbatim on the user's wire ('rpId hash mismatch', 'Malformed
 * COSE public key', 'User not found', 'No credentials registered for user').
 * The cure keeps the envelope shape byte-identical (`{"error": "..."}` only —
 * no fields added, no statuses moved) and swaps the VALUE to a phase-shaped
 * generic sentence, with the raw detail routed to the server error log.
 *
 * Side effect pinned here implicitly: the finishAuthentication/startAuthentication
 * arms no longer leak account-existence through 'User not found'/'No credentials
 * registered for user'.
 *
 * Deliberately OUT of scope (disclosed): the RESULT-object failure path
 * `$result->error ?? 'Authentication failed'` is not an exception arm; the
 * missing-field guard copy is pre-existing shaped text.
 */
final class WebAuthnControllerFailureCopyTest extends TestCase
{
    /** A real diagnostic string the manager throws (parser jargon class). */
    private const JARGON = 'rpId hash mismatch';

    /** @var WebAuthnManager&MockObject */
    private WebAuthnManager $webauthnManager;

    /** @var AuthManager&MockObject */
    private AuthManager $authManager;

    private WebAuthnController $controller;

    private ?string $logFile = null;
    private ?string $logDir = null;

    #[\Override]
    protected function setUp(): void
    {
        $this->webauthnManager = $this->createMock(WebAuthnManager::class);
        $this->authManager = $this->createMock(AuthManager::class);
        $this->controller = new WebAuthnController($this->webauthnManager, $this->authManager);
    }

    #[\Override]
    protected function tearDown(): void
    {
        LoggerFactory::reset();
        // PHPUnit 12.5.50 captures error_log per test: leave the factory
        // configured (repo handlers) instead of bare, so a later resolve in
        // this child never fires the once-014 belt notice as test output.
        \Phlix\Common\Logger\LoggerFactory::init(dirname(__DIR__, 4) . '/config/logger.php');
        if ($this->logDir !== null) {
            foreach (glob($this->logDir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->logDir);
        }
        $this->logDir = null;
        $this->logFile = null;
    }

    /**
     * S-http-17 harness: the ceremony-failure disclosure line moved from the
     * bare error_log call to LoggerFactory::get(LogChannels::HTTP), so the
     * capture points the shared factory at a scratch stream handler (same
     * temp logger.php shape as AdminSettingsControllerErrorEnvelopeTest) and
     * returns the log path.
     */
    private function captureHttpLog(): string
    {
        $this->logDir = sys_get_temp_dir() . '/phlix-wa17-log-' . uniqid('', true);
        mkdir($this->logDir, 0775, true);
        $this->logFile = $this->logDir . '/http.log';
        file_put_contents(
            $this->logDir . '/logger.php',
            "<?php\nreturn [\n"
            . "    'default' => 'file',\n"
            . "    'handlers' => [\n"
            . "        'file' => [\n"
            . "            'type' => 'stream',\n"
            . "            'path' => " . var_export($this->logFile, true) . ",\n"
            . "            'level' => 'debug',\n"
            . "        ],\n"
            . "    ],\n"
            . "];\n",
        );
        LoggerFactory::reset();
        LoggerFactory::init($this->logDir . '/logger.php');

        return $this->logFile;
    }

    public function testStartRegistrationFailureRendersGenericCopyNotJargon(): void
    {
        $request = new Request();
        $request->userId = 'user-123';
        $request->body = [];

        $this->authManager->method('getUser')->willReturn(['username' => 'testuser']);
        $this->webauthnManager->method('startRegistration')
            ->willThrowException(new \InvalidArgumentException(self::JARGON));

        $response = $this->controller->startRegistration($request, []);

        self::assertSame(400, $response->statusCode);
        self::assertSame(
            'The security key registration could not be started. Try again, or use another sign-in method.',
            $this->errorOf($response->body),
        );
        self::assertStringNotContainsString(self::JARGON, $response->body);
    }

    public function testFinishRegistrationFailureRendersGenericCopyNotJargon(): void
    {
        $request = new Request();
        $request->userId = 'user-123';
        $request->body = [
            'credential' => [
                'attestationObject' => base64_encode(random_bytes(100)),
                'clientDataJSON' => base64_encode(json_encode(['type' => 'webauthn.create'], JSON_THROW_ON_ERROR)),
            ],
            'challenge' => random_bytes(32),
        ];

        $this->authManager->method('getUser')->willReturn(['username' => 'testuser']);
        $this->webauthnManager->method('finishRegistration')
            ->willThrowException(new \InvalidArgumentException('Malformed COSE public key'));

        $response = $this->controller->finishRegistration($request, []);

        self::assertSame(400, $response->statusCode);
        self::assertSame(
            'The security key registration could not be completed. Try again, or use another sign-in method.',
            $this->errorOf($response->body),
        );
        self::assertStringNotContainsString('Malformed COSE public key', $response->body);
    }

    public function testStartAuthenticationFailureRendersGenericCopyNotJargon(): void
    {
        $request = new Request();
        $request->body = ['username' => 'testuser'];

        $this->webauthnManager->method('startAuthentication')
            ->willThrowException(new \InvalidArgumentException('No credentials registered for user'));

        $response = $this->controller->startAuthentication($request, []);

        self::assertSame(400, $response->statusCode);
        self::assertSame(
            'The security key request could not be started. Try again, or use another sign-in method.',
            $this->errorOf($response->body),
        );
        self::assertStringNotContainsString('No credentials registered for user', $response->body);
    }

    public function testFinishAuthenticationFailureRendersReviewerCopyNotJargon(): void
    {
        $request = new Request();
        $request->body = [
            'username' => 'testuser',
            'credential' => ['id' => 'cred-1'],
            'challenge' => random_bytes(32),
        ];

        $this->webauthnManager->method('finishAuthentication')
            ->willThrowException(new \InvalidArgumentException(self::JARGON));

        $response = $this->controller->finishAuthentication($request, []);

        self::assertSame(401, $response->statusCode);
        self::assertSame(
            'The security key\'s response could not be verified. Try again, or use another key.',
            $this->errorOf($response->body),
        );
        self::assertStringNotContainsString(self::JARGON, $response->body);
    }

    /**
     * The raw diagnostic must still reach the operator: the arms log the
     * manager's message through the structured HTTP channel. Captured by
     * pointing LoggerFactory at a scratch file.
     */
    public function testRawDetailIsSentToTheErrorLog(): void
    {
        $logFile = $this->captureHttpLog();

        $request = new Request();
        $request->userId = 'user-123';
        $request->body = [];

        $this->authManager->method('getUser')->willReturn(['username' => 'testuser']);
        $this->webauthnManager->method('startRegistration')
            ->willThrowException(new \InvalidArgumentException(self::JARGON));

        $this->controller->startRegistration($request, []);

        $log = (string) file_get_contents($logFile);
        self::assertStringContainsString(self::JARGON, $log);
        self::assertStringContainsString('webauthn:', $log);
    }

    /** @return string the decoded error member of the bare {error: ...} envelope */
    private function errorOf(string $body): string
    {
        /** @var array{error?: mixed} $data */
        $data = json_decode($body, true);
        self::assertArrayHasKey('error', $data);

        return (string) $data['error'];
    }
}
