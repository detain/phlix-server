<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Integrations\Lastfm;

use PHPUnit\Framework\TestCase;
use Phlix\Server\Integrations\Lastfm\LastfmSessionRepository;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Shared\Security\SodiumTokenCipher;
use Workerman\MySQL\Connection;

/**
 * Unit tests for {@see LastfmSessionRepository}.
 *
 *
 * @package Phlix\Tests\Unit\Server\Integrations\Lastfm
 * @since 0.15.0
 */
final class LastfmSessionRepositoryTest extends TestCase
{
    /** @var Connection&\PHPUnit\Framework\MockObject\MockObject */
    private Connection $db;

    private LastfmSessionRepository $repo;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $this->createMock(Connection::class);
        $this->repo = new LastfmSessionRepository($this->db);
    }

    public function testFindByUserIdReturnsHydratedRow(): void
    {
        $this->db->expects(self::once())
            ->method('query')
            ->with(self::stringContains('SELECT user_id, session_key'), ['user-1'])
            ->willReturn([
                ['user_id' => 'user-1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00'],
            ]);

        $row = $this->repo->findByUserId('user-1');
        $this->assertNotNull($row);
        $this->assertSame('user-1', $row['user_id']);
        $this->assertSame('SK', $row['session_key']);
        $this->assertSame('2024-01-01 00:00:00', $row['connected_at']);
    }

    public function testFindByUserIdReturnsNullWhenMissing(): void
    {
        $this->db->method('query')->willReturn([]);
        $this->assertNull($this->repo->findByUserId('nope'));
    }

    public function testFindByUserIdReturnsNullWhenColumnsMistyped(): void
    {
        $this->db->method('query')->willReturn([['user_id' => 1, 'session_key' => null, 'connected_at' => null]]);
        $this->assertNull($this->repo->findByUserId('user-1'));
    }

    public function testSaveIssuesUpsert(): void
    {
        $this->db->expects(self::once())
            ->method('query')
            ->with(
                self::stringContains('ON DUPLICATE KEY UPDATE'),
                ['user-1', 'SK'],
            )
            ->willReturn([]);
        $this->repo->save('user-1', 'SK');
    }

    public function testDeleteIssuesDelete(): void
    {
        $this->db->expects(self::once())
            ->method('query')
            ->with('DELETE FROM lastfm_sessions WHERE user_id = ?', ['user-1'])
            ->willReturn([]);
        $this->repo->delete('user-1');
    }

    // -----------------------------------------------------------------
    //  Cipher leg (S-server-metadata-25, findings -013/-043): the session
    //  key must never rest in plaintext when a cipher is wired, and an
    //  un-authenticatable envelope must read as "not connected" instead of
    //  shipping a raw 'v1:...' string to Last.fm as a session key.
    // -----------------------------------------------------------------

    private function cipher(): SodiumTokenCipher
    {
        return new SodiumTokenCipher(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
    }

    public function testSaveWithCipherStoresEncryptedEnvelope(): void
    {
        $cipher = $this->cipher();
        $repo = new LastfmSessionRepository($this->db, $cipher);

        /** @var array<int, mixed>|null $captured */
        $captured = null;
        $this->db->expects(self::once())
            ->method('query')
            ->with(
                self::stringContains('ON DUPLICATE KEY UPDATE'),
                self::callback(static function (array $params) use (&$captured): bool {
                    $captured = $params;

                    return count($params) === 2;
                }),
            )
            ->willReturn([]);

        $repo->save('user-1', 'SK');

        $this->assertIsArray($captured);
        $this->assertSame('user-1', $captured[0]);
        $this->assertIsString($captured[1]);
        $this->assertStringStartsWith('v1:', $captured[1], 'with a cipher wired the stored column value must be an envelope, never the plaintext key (-013)');
        $this->assertSame('SK', $cipher->decrypt($captured[1]), 'the envelope must carry exactly the session key round-trip');
    }

    public function testFindByUserIdWithCipherDecryptsEnvelope(): void
    {
        $cipher = $this->cipher();
        $repo = new LastfmSessionRepository($this->db, $cipher);

        $this->db->method('query')
            ->willReturn([
                ['user_id' => 'user-1', 'session_key' => $cipher->encrypt('SK'), 'connected_at' => '2024-01-01 00:00:00'],
            ]);

        $row = $repo->findByUserId('user-1');

        $this->assertNotNull($row);
        $this->assertSame('SK', $row['session_key'], 'callers must keep seeing the usable session key, not the envelope');
    }

    public function testFindByUserIdWithCipherReturnsNullOnForeignEnvelope(): void
    {
        $writer = $this->cipher();
        $repo = new LastfmSessionRepository($this->db, $this->cipher());

        $this->db->method('query')
            ->willReturn([
                ['user_id' => 'user-1', 'session_key' => $writer->encrypt('SK'), 'connected_at' => '2024-01-01 00:00:00'],
            ]);

        $row = null;
        $log = self::capturedErrorLog(function () use ($repo, &$row): void {
            $row = $repo->findByUserId('user-1');
        });

        $this->assertNull($row, 'a v1: envelope that fails authentication must read as "not connected", never hand back the raw stored key');
        $this->assertStringContainsString('requires re-authorization', $log, 'the degrade must be visible in the log, not silent');
    }

    public function testFindByUserIdWithCipherPassesLegacyPlaintextThrough(): void
    {
        $repo = new LastfmSessionRepository($this->db, $this->cipher());

        $this->db->method('query')
            ->willReturn([
                ['user_id' => 'user-1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00'],
            ]);

        $row = $repo->findByUserId('user-1');

        $this->assertNotNull($row, 'enabling a cipher must not lock users out of pre-existing plaintext rows');
        $this->assertSame('SK', $row['session_key']);
    }

/**
     * Run $read with the shared LoggerFactory pointed at a scratch stream
     * handler and return what the channel logged (S-server-once-26: the decrypt
     * warning moved from raw stderr to the AUTH channel; same temp logger.php
     * shape as DashControllerTest::captureHttpLog).
     */
    private static function capturedErrorLog(callable $read): string
    {
        $dir = sys_get_temp_dir() . '/phlix-once26-lastfm-' . uniqid('', true);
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
            $read();

            return (string) file_get_contents($file);
        } finally {
            LoggerFactory::reset();
            foreach ([$file, $dir . '/logger.php'] as $scratch) {
                if (is_file($scratch)) {
                    unlink($scratch);
                }
            }
            @rmdir($dir);
        }
    }

    #[\Override]
    protected function tearDown(): void
    {
        parent::tearDown();
        // 2026-12-16 (PHPUnit 12, CI-serial Server corpus): this file points the logging
        // factory at a temp config; restore the shipped config at every test exit so the
        // next file in the one-process run never resolves a deleted path and belts its
        // zero-handler announcement into an innocent test.
        LoggerFactory::reset();
        LoggerFactory::init(dirname(__DIR__, 5) . '/config/logger.php');
    }
}
