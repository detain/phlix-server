<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\WebSocket\SyncPlay;

use Phlix\Server\WebSocket\SyncPlay\Protocol;
use Phlix\Session\SyncPlay\Messages;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Unit tests pinning the SYNC frame's playback_rate slot to RESERVED status.
 *
 * The no-rate law (see GroupState::getAdvancedPlaybackPosition()) says no
 * server state or wire payload carries a group playback rate. These tests
 * keep Protocol.php honest with that law: the 4-byte slot exists only for
 * historical byte-stability, the encoder cannot emit anything but 1000, and
 * the decoder refuses any frame carrying another value.
 */
class ProtocolSyncFrameRateTest extends TestCase
{
    private const SESSION_ID = 'abcdefghij012345';

    public function testEncodeSyncFrameWritesReservedRateSlot(): void
    {
        $frame = Protocol::encodeSyncFrame(self::SESSION_ID, 1700000000000, 5000);

        $this->assertSame(38, strlen($frame));
        $this->assertSame(Protocol::VERSION, ord($frame[0]));
        $this->assertSame(Protocol::TYPE_SYNC_PLAY_SYNC, ord($frame[1]));
        $this->assertSame(
            pack('N', Protocol::PLAYBACK_RATE_RESERVED),
            substr($frame, 34, 4),
            'The playback_rate slot must always carry the reserved 1000'
        );

        $data = Protocol::decodeSyncFrame($frame);
        $this->assertSame(self::SESSION_ID, $data['session_id']);
        $this->assertSame(1700000000000, $data['server_time']);
        $this->assertSame(5000, $data['playback_position']);
        $this->assertSame(1000, $data['playback_rate']);
    }

    public function testDecodeSyncFrameRejectsOffReservedRate(): void
    {
        $frame = Protocol::encodeSyncFrame(self::SESSION_ID, 1700000000000, 5000);
        $mutated = substr_replace($frame, pack('N', 2000), 34, 4);

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessageMatches('/playback_rate slot is RESERVED/');

        Protocol::decodeSyncFrame($mutated);
    }

    public function testJsonToBinaryIgnoresPhantomRateKey(): void
    {
        $message = [
            'type' => Messages::TYPE_PLAYBACK_SYNC,
            'payload' => [
                'server_time' => 111,
                'position' => 222,
                'playback_rate' => 2000,
            ],
        ];

        $frame = Protocol::jsonToBinary($message, self::SESSION_ID);

        $this->assertSame(38, strlen($frame));
        $this->assertSame(
            pack('N', Protocol::PLAYBACK_RATE_RESERVED),
            substr($frame, 34, 4),
            'A phantom playback_rate in the JSON payload must not reach the wire'
        );

        $data = Protocol::decodeSyncFrame($frame);
        $this->assertSame(111, $data['server_time']);
        $this->assertSame(222, $data['playback_position']);
        $this->assertSame(1000, $data['playback_rate']);
    }

    public function testEncoderSignatureCarriesNoRateParameter(): void
    {
        $method = new ReflectionMethod(Protocol::class, 'encodeSyncFrame');

        $this->assertSame(3, $method->getNumberOfParameters());
        foreach ($method->getParameters() as $parameter) {
            $this->assertFalse(
                str_contains(strtolower($parameter->getName()), 'rate'),
                'encodeSyncFrame() must not accept a playback rate: the no-rate law forbids it'
            );
        }
    }

    public function testProtocolDocblockDeclaresTheReservedSlot(): void
    {
        $protocolSource = $this->repoFile('src/Server/WebSocket/SyncPlay/Protocol.php');

        $this->assertStringContainsString('RESERVED', $protocolSource);
        $this->assertStringContainsString('getAdvancedPlaybackPosition', $protocolSource);
        $this->assertStringNotContainsString(
            '(e.g., 1000 = 1.0x)',
            $protocolSource,
            'The retired live-rate prose must not return: the slot is reserved, not a rate control'
        );
    }

    public function testNoRateLawRemainsIntactInGroupState(): void
    {
        $groupStateSource = $this->repoFile('src/Session/SyncPlay/GroupState.php');

        // The law is documented across line-wrapped docblock comment lines;
        // compare on wrapped-whitespace-normalized text.
        $normalized = $this->normalizeCommentWrapping($groupStateSource);

        $this->assertStringContainsString(
            'No server state or wire payload carries a group playback rate,'
                . ' so the multiplier is 1 by law; if a rate concept ever lands it enters'
                . ' here and only here.',
            $normalized,
            'GroupState is the authoritative no-rate law; Protocol.php cites it — if this moves, re-audit both'
        );
    }

    private function repoFile(string $relativePath): string
    {
        $path = dirname(__DIR__, 5) . '/' . $relativePath;
        $contents = file_get_contents($path);
        $this->assertIsString($contents, 'Expected to read ' . $relativePath);

        return $contents;
    }

    /**
     * Join docblock continuation lines ("...or\n * wire payload...") and
     * collapse runs of whitespace into single spaces.
     */
    private function normalizeCommentWrapping(string $source): string
    {
        $joined = preg_replace('/\s*\n\s*\*\s*/', ' ', $source) ?? $source;

        return preg_replace('/\s+/', ' ', $joined) ?? $joined;
    }
}
