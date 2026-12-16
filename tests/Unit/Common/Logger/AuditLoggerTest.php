<?php

namespace Phlix\Tests\Unit\Common\Logger;

use PHPUnit\Framework\TestCase;
use Phlix\Common\Logger\AuditLogger;
use Phlix\Common\Logger\StructuredLogger;

class AuditLoggerTest extends TestCase
{
    private string $tempDir;
    private StructuredLogger $logger;
    private AuditLogger $auditLogger;

    #[\Override]
    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/phlix_test_audit_' . uniqid();
        mkdir($this->tempDir, 0755, true);

        $config = [
            'handlers' => [
                'audit' => [
                    'type' => 'stream',
                    'path' => $this->tempDir . '/audit.log',
                    'level' => 'info',
                ],
            ],
            'processors' => ['context' => true, 'request_id' => false, 'user_id' => false],
        ];

        $this->logger = new StructuredLogger('audit', $config);
        $this->auditLogger = new AuditLogger($this->logger);
    }

    #[\Override]
    protected function tearDown(): void
    {
        array_map('unlink', glob($this->tempDir . '/*') ?: []);
        rmdir($this->tempDir);
    }

    public function testCanLogLoginSuccess(): void
    {
        $this->auditLogger->logLogin('user-123', 'device-456', true);
        $this->assertFileExists($this->tempDir . '/audit.log');
    }

    public function testCanLogLoginFailure(): void
    {
        $this->auditLogger->logLogin('user-123', 'device-456', false, 'Invalid password');
        $this->assertFileExists($this->tempDir . '/audit.log');
    }

    public function testCanLogLogout(): void
    {
        $this->auditLogger->logLogout('user-123', 'session-789');
        $this->assertFileExists($this->tempDir . '/audit.log');
    }

    public function testCanLogPermissionDenied(): void
    {
        $this->auditLogger->logPermissionDenied('user-123', '/admin/settings', 'delete');
        $this->assertFileExists($this->tempDir . '/audit.log');
    }

    public function testLogPluginActionWritesStructuredEntry(): void
    {
        $this->auditLogger->logPluginAction(
            'user-42',
            'install',
            'detain/phlix-plugin-example',
            ['source' => 'https://example.test/plugin.zip']
        );

        $this->assertFileExists($this->tempDir . '/audit.log');
        $logContents = (string) file_get_contents($this->tempDir . '/audit.log');
        $this->assertStringContainsString('"event":"plugin_action"', $logContents);
        $this->assertStringContainsString('"action":"install"', $logContents);
        $this->assertStringContainsString('"plugin":"detain/phlix-plugin-example"', $logContents);
        $this->assertStringContainsString('"user_id":"user-42"', $logContents);
        $this->assertStringContainsString('"source":"https://example.test/plugin.zip"', $logContents);
        $this->assertStringContainsString('Plugin lifecycle action', $logContents);
    }

    public function testLogPluginActionNormalisesNullActorToSystem(): void
    {
        $this->auditLogger->logPluginAction(null, 'enable', 'plugin-x');

        $this->assertFileExists($this->tempDir . '/audit.log');
        $logContents = (string) file_get_contents($this->tempDir . '/audit.log');
        $this->assertStringContainsString('"user_id":"system"', $logContents);
        $this->assertStringContainsString('"action":"enable"', $logContents);
        $this->assertStringContainsString('"plugin":"plugin-x"', $logContents);
    }

    public function testLogPluginActionNormalisesEmptyActorToSystem(): void
    {
        $this->auditLogger->logPluginAction('', 'disable', 'plugin-y');

        $this->assertFileExists($this->tempDir . '/audit.log');
        $logContents = (string) file_get_contents($this->tempDir . '/audit.log');
        $this->assertStringContainsString('"user_id":"system"', $logContents);
        $this->assertStringContainsString('"action":"disable"', $logContents);
        $this->assertStringContainsString('"plugin":"plugin-y"', $logContents);
    }

    public function testAuditEventsSurviveTheErrorFloorOnTheirDedicatedSink(): void
    {
        // once-013, behavioural: PHLIX_LOG_LEVEL=error used to floor EVERY
        // handler — including the AUDIT channel's — so an operator shrinking
        // noise during an incident silently killed the failed-auth trail.
        // The dedicated `fixed_level` sink must keep writing while the
        // floor-governed app mirror stays silent.
        $dir = sys_get_temp_dir() . '/phlix_audit_floor_' . bin2hex(random_bytes(4));
        mkdir($dir, 0700);
        putenv('PHLIX_LOG_LEVEL=error');
        try {
            $logger = new StructuredLogger('audit', [
                'handlers' => [
                    // Untagged mirror — governed by the knob (floor → error).
                    'file' => [
                        'type' => 'size_rotating',
                        'path' => $dir . '/app.log',
                        'max_files' => 2,
                        'max_file_size_mb' => 1,
                        'level' => 'info',
                    ],
                    // Dedicated audit sink — pinned by purpose, knob-exempt.
                    'audit' => [
                        'type' => 'size_rotating',
                        'path' => $dir . '/audit.log',
                        'max_files' => 2,
                        'max_file_size_mb' => 1,
                        'level' => 'info',
                        'fixed_level' => 'info',
                        'channels' => ['audit'],
                    ],
                ],
            ]);
            $audit = new AuditLogger($logger);

            $audit->logFailedAuth('bad_password', ['user_id' => 'user-9', 'device_id' => 'device-x']);
            $audit->logLogin('user-9', 'device-x', true);

            $auditText = (string) file_get_contents($dir . '/audit.log');
            $this->assertStringContainsString('WARNING', $auditText, 'failed-auth must reach the audit sink under the error floor');
            $this->assertStringContainsString('auth_failure', $auditText);
            $this->assertStringContainsString('INFO', $auditText);

            $this->assertFileDoesNotExist(
                $dir . '/app.log',
                'the floor-governed app mirror stays silent under PHLIX_LOG_LEVEL=error — proving the knob is live for it while the audit sink is exempt',
            );
        } finally {
            putenv('PHLIX_LOG_LEVEL');
            array_map('unlink', glob($dir . '/*') ?: []);
            @rmdir($dir);
        }
    }
}
