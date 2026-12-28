<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Ldap;

use PHPUnit\Framework\TestCase;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Plugins\Ldap\Controller\LdapAdminController;
use Phlix\Plugins\Ldap\Plugin;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\Response;
use Phlix\Tests\Unit\Plugins\Github\InMemoryPluginSettingsRepository;

/**
 * minors M-SERVER-78 (W-min108) — the LDAP admin save surface must speak its
 * plaintext-bind posture out loud. `ssl=false` means the directory bind rides
 * unencrypted (start_tls in this stack is diagnostic-only — the review's own
 * premise), yet the save answered a bare success with zero operator feedback.
 * The ask's stated minimum — 'or at minimum warn on save' — is exactly what is
 * shipped: a server-side warning on the SUCCESS path. The response envelope
 * stays byte-ident and no connection semantics change (auto-TLS was the ask's
 * ALTERNATIVE and is consumer-visible; deliberately unshipped).
 *
 * phlix-server-auth-038 moved that warning off the bare error_log sink onto
 * the AUTH log channel with structured context, so the capture here is the
 * estate's captured-logger idiom (temp logger.php + LoggerFactory::init/
 * reset — AdminUpdatesRoutesTest lineage) and every warn pin additionally
 * proves the record landed as auth.WARNING.
 *
 * Harness mirrors GithubAdminControllerTest: real controller + real Plugin
 * over the in-memory settings store.
 */
final class LdapAdminControllerPlaintextWarnTest extends TestCase
{
    private const WARNING_NEEDLE = 'UNENCRYPTED bind posture';

    private InMemoryPluginSettingsRepository $store;
    private LdapAdminController $controller;
    private string $tempDir = '';
    private string $logPath = '';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->store = new InMemoryPluginSettingsRepository();
        $this->controller = new LdapAdminController(new Plugin($this->store));

        LoggerFactory::reset();
        $this->tempDir = sys_get_temp_dir() . '/phlix_ldap_s78_' . uniqid('', true);
        mkdir($this->tempDir, 0775, true);
        $this->logPath = $this->tempDir . '/app.log';
        file_put_contents(
            $this->tempDir . '/logger.php',
            "<?php\nreturn [\n"
            . "    'default' => 'file',\n"
            . "    'handlers' => [\n"
            . "        'file' => [\n"
            . "            'type' => 'stream',\n"
            . "            'path' => " . var_export($this->logPath, true) . ",\n"
            . "            'level' => 'debug',\n"
            . "        ],\n"
            . "    ],\n"
            . "];\n",
        );
        LoggerFactory::init($this->tempDir . '/logger.php');
    }

    #[\Override]
    protected function tearDown(): void
    {
        LoggerFactory::reset();
        // Boundary law (tests/bootstrap.php): a file that resets the factory
        // restores the configured state — never leave it bare for the next file.
        LoggerFactory::init(__DIR__ . '/../../../../config/logger.php');
        foreach (glob($this->tempDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tempDir);

        parent::tearDown();
    }

    /** @param array<string, mixed> $body */
    private function post(array $body): Response
    {
        $request = new Request();
        $request->body = $body;

        return $this->controller->saveSettings($request, []);
    }

    /** @return array<string, mixed> */
    private function decoded(Response $response): array
    {
        $decoded = json_decode((string) $response->body, true);
        $this->assertIsArray($decoded);

        return $decoded;
    }

    private function loggedText(): string
    {
        return (string) @file_get_contents($this->logPath);
    }

    /**
     * Empties the capture WITHOUT unlinking: the stream handler holds the file
     * open in append mode, so a truncate keeps subsequent writes observable
     * (unlink+touch would silently deafen the capture).
     */
    private function clearLogged(): void
    {
        $handle = @fopen($this->logPath, 'a');
        if ($handle !== false) {
            ftruncate($handle, 0);
            fclose($handle);
        }
    }

    public function testPlaintextSaveWarnsServerSideAndKeepsTheEnvelopeByteIdentical(): void
    {
        $response = $this->post([
            'host' => 'ldap.example.test',
            'base_dn' => 'dc=corp,dc=example,dc=test',
            'port' => 389,
        ]);

        self::assertSame(200, $response->statusCode);
        self::assertSame('Settings updated', $this->decoded($response)['message'] ?? null);
        $logged = $this->loggedText();
        self::assertStringContainsString('auth.WARNING', $logged);
        self::assertStringContainsString(self::WARNING_NEEDLE, $logged);
        // auth-038: the port rides the structured context, not the message.
        self::assertStringContainsString('"port":389', $logged);
    }

    public function testExplicitlyAbsentSslIsTheSamePlaintextPostureAndAlsoWarns(): void
    {
        // The S117 wholesale-replace merge means an ABSENT ssl key preserves a
        // stored true — but a FRESH install has nothing stored, so absent here
        // must still land on the warning path.
        $response = $this->post([
            'host' => 'ldap.example.test',
            'base_dn' => 'ou=people,dc=example,dc=test',
        ]);

        self::assertSame(200, $response->statusCode);
        $logged = $this->loggedText();
        self::assertStringContainsString('auth.WARNING', $logged);
        self::assertStringContainsString(self::WARNING_NEEDLE, $logged);
    }

    public function testEncryptedSaveIsSilent(): void
    {
        $response = $this->post([
            'host' => 'ldaps.example.test',
            'base_dn' => 'dc=corp,dc=example,dc=test',
            'port' => 636,
            'ssl' => true,
        ]);

        self::assertSame(200, $response->statusCode);
        self::assertStringNotContainsString(self::WARNING_NEEDLE, $this->loggedText());
    }

    public function testPreservedStoredEncryptionDoesNotWarn(): void
    {
        $this->post([
            'host' => 'ldaps.example.test',
            'base_dn' => 'dc=corp,dc=example,dc=test',
            'port' => 636,
            'ssl' => true,
        ]);
        $this->clearLogged();

        // S117: ssl absent from THIS body preserves the stored true — the merge,
        // not the warning, owns that law, and the preserved-encrypted save must
        // stay silent.
        $response = $this->post([
            'host' => 'ldaps2.example.test',
            'base_dn' => 'dc=corp,dc=example,dc=test',
        ]);

        self::assertSame(200, $response->statusCode);
        self::assertStringNotContainsString(self::WARNING_NEEDLE, $this->loggedText());
    }

    public function testRejectedSaveNeitherWarnsNorStores(): void
    {
        $response = $this->post(['host' => '', 'base_dn' => 'dc=example,dc=test']);

        self::assertSame(400, $response->statusCode);
        self::assertSame('missing_host', $this->decoded($response)['error'] ?? null);
        self::assertStringNotContainsString(self::WARNING_NEEDLE, $this->loggedText());
        self::assertSame([], $this->store->rows);
    }
}
