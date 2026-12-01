<?php

/**
 * Phlix media server component: SyncPlay Protocol.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Server\WebSocket\SyncPlay;

use Phlix\Session\SyncPlay\Messages;

/**
 * SyncPlay Binary Protocol - Frame encoding and decoding.
 *
 * This class handles the binary frame format for SyncPlay WebSocket messages.
 * All multi-byte integers use BigEndian byte order.
 *
 * ## Frame Structure
 *
 * ```
 * [version:1][type:1][session_id:16][payload:N]
 * ```
 *
 * - **version**: 1 byte (uint8) - Protocol version (currently 1)
 * - **type**: 1 byte (uint8) - Message type identifier
 * - **session_id**: 16 bytes (binary) - Session identifier, null-padded
 * - **payload**: N bytes - Message-specific payload
 *
 * ## Message Types
 *
 * | Type | Name | Payload |
 * |------|------|---------|
 * | 0x01 | SYNC_PLAY_GROUP_CREATE | Variable |
 * | 0x02 | SYNC_PLAY_GROUP_JOIN | Variable |
 * | 0x03 | SYNC_PLAY_SYNC | [server_time:8][playback_position:8][playback_rate:4 RESERVED] |
 * | 0x04 | SYNC_PLAY_PAUSE | [server_time:8][playback_position:8] |
 * | 0x05 | SYNC_PLAY_PLAY | [server_time:8][playback_position:8] |
 * | 0x06 | SYNC_PLAY_SEEK | [server_time:8][from_position:8][to_position:8] |
 * | 0x07 | SYNC_PLAY_CHAT | Variable |
 * | 0xFF | SYNC_PLAY_ERROR | [error_code:2][message_length:2][message:N] |
 *
 * ## SYNC_PLAY_SYNC Frame (type 0x03)
 *
 * ```
 * [server_time:8][playback_position:8][playback_rate:4]
 * ```
 *
 * - **server_time**: 8 bytes (uint64) - Server timestamp in milliseconds
 * - **playback_position**: 8 bytes (uint64) - Current playback position in ms
 * - **playback_rate**: 4 bytes (uint32) - RESERVED; always 1000, never anything
 *   else (see the no-rate law note below and {@see self::PLAYBACK_RATE_RESERVED})
 *
 * The playback_rate slot is RESERVED and frozen at 1000 by law, not by
 * convention: no server state or wire payload carries a group playback rate.
 * The live JSON protocol has no rate field at all, and the authoritative
 * position read {@see \Phlix\Session\SyncPlay\GroupState::getAdvancedPlaybackPosition()}
 * fixes the rate multiplier at 1 — "if a rate concept ever lands it enters
 * here and only here." These 4 bytes exist solely so the historical frame
 * shape stays byte-stable: {@see encodeSyncFrame()} has no rate parameter to
 * misuse, and {@see decodeSyncFrame()} rejects any frame carrying a value
 * other than {@see self::PLAYBACK_RATE_RESERVED}.
 *
 * NOTE: currently DEAD CODE in production — no class under `src/` encodes or
 * decodes with this protocol (SyncPlay traffic uses the JSON {@see Messages}
 * path); it is exercised only by tests and kept as the reference binary format.
 *
 * @author Phlix Development Team
 *
 * @see Messages For JSON message type definitions
 * @see \Phlix\Session\SyncPlay\SyncPlayManager For room broadcasting (the live
 *      membership truth — the dormant SyncPlayRoom duplicate was removed LOW-4)
 */
final class Protocol
{
    /**
     * Protocol version byte.
     */
    public const VERSION = 1;

    /**
     * Message type: Group Create.
     */
    public const TYPE_GROUP_CREATE = 0x01;

    /**
     * Message type: Group Join.
     */
    public const TYPE_GROUP_JOIN = 0x02;

    /**
     * Message type: Playback Sync (periodic).
     */
    public const TYPE_SYNC_PLAY_SYNC = 0x03;

    /**
     * Message type: Playback Pause.
     */
    public const TYPE_PAUSE = 0x04;

    /**
     * Message type: Playback Play.
     */
    public const TYPE_PLAY = 0x05;

    /**
     * Message type: Playback Seek.
     */
    public const TYPE_SEEK = 0x06;

    /**
     * Message type: Chat Message.
     */
    public const TYPE_CHAT = 0x07;

    /**
     * Message type: Error.
     */
    public const TYPE_ERROR = 0xFF;

    /**
     * Fixed session ID length in bytes.
     */
    public const SESSION_ID_LENGTH = 16;

    /**
     * The ONLY value the SYNC frame's 4-byte playback_rate slot may legally
     * carry (uint32, 1000 = 1.0x). The field is RESERVED: the no-rate law at
     * {@see \Phlix\Session\SyncPlay\GroupState::getAdvancedPlaybackPosition()}
     * fixes the group playback-rate multiplier at 1 by server law, so a frame
     * carrying any other value in this slot is outside this protocol and is
     * rejected on decode; the encoder cannot be asked to emit one.
     */
    public const PLAYBACK_RATE_RESERVED = 1000;

    /**
     * Encode a SyncPlay SYNC frame (type 0x03).
     *
     * Frame structure:
     * `[version:1][type:1][session_id:16][server_time:8][playback_position:8][playback_rate:4]`
     *
     * The trailing playback_rate slot is written as
     * {@see self::PLAYBACK_RATE_RESERVED} unconditionally — the signature
     * deliberately has NO rate parameter, because the no-rate law does not
     * allow a group playback rate to be carried anywhere on the wire.
     *
     * @param string $sessionId 16-byte session identifier
     * @param int $serverTime Server timestamp in milliseconds
     * @param int $playbackPosition Current playback position in milliseconds
     * @return string Binary frame
     *
     * @throws \InvalidArgumentException If session ID is not 16 bytes
     *
     * @example
     * ```php
     * $frame = Protocol::encodeSyncFrame('session1234567890', 1700000000000, 5000);
     * ```
     */
    public static function encodeSyncFrame(
        string $sessionId,
        int $serverTime,
        int $playbackPosition
    ): string {
        if (strlen($sessionId) > self::SESSION_ID_LENGTH) {
            throw new \InvalidArgumentException(
                'Session ID must be at most ' . self::SESSION_ID_LENGTH . ' bytes'
            );
        }

        // Pack frame header: version (1) + type (1) + session_id (16)
        $header = pack('C', self::VERSION);
        $header .= pack('C', self::TYPE_SYNC_PLAY_SYNC);
        $header .= str_pad($sessionId, self::SESSION_ID_LENGTH, "\x00");

        // Pack payload: server_time (8) + playback_position (8) + playback_rate (4, RESERVED = 1.0x) = 20 bytes
        $payload = pack('J', $serverTime);                  // uint64, BigEndian
        $payload .= pack('J', $playbackPosition);            // uint64, BigEndian
        $payload .= pack('N', self::PLAYBACK_RATE_RESERVED); // uint32, BigEndian — reserved slot

        return $header . $payload;
    }

    /**
     * Decode a SyncPlay SYNC frame (type 0x03).
     *
     * The 4-byte playback_rate slot is RESERVED and validated against
     * {@see self::PLAYBACK_RATE_RESERVED}: a frame carrying any other value
     * predates or violates the no-rate law and is refused, never interpreted.
     *
     * @param string $frame Binary frame
     * @return array{session_id: string, server_time: int, playback_position: int,
     *     playback_rate: int} Decoded data; playback_rate is always the reserved 1000
     *
     * @throws \UnexpectedValueException If frame is invalid, wrong type, or carries an off-reserved playback_rate
     *
     * @example
     * ```php
     * $data = Protocol::decodeSyncFrame($frame);
     * echo "Position: " . $data['playback_position'] . "ms";
     * ```
     */
    public static function decodeSyncFrame(string $frame): array
    {
        $minLength = 1 + 1 + self::SESSION_ID_LENGTH + 8 + 8 + 4; // 38 bytes
        if (strlen($frame) < $minLength) {
            throw new \UnexpectedValueException(
                'Frame too short: expected at least ' . $minLength . ' bytes, got ' . strlen($frame)
            );
        }

        // Field reads use explicit substr() slices: unpack's '@N' positional
        // directive silently returns an empty array on this runtime (the
        // historical idiom here decoded nothing — proven by the first tests
        // this class ever had, S-auth-30).
        $offset = 0;

        // Read version
        $version = unpack('Cversion', substr($frame, $offset, 1));
        $offset += 1;
        if (($version['version'] ?? 0) !== self::VERSION) {
            throw new \UnexpectedValueException(
                'Unsupported protocol version: ' . ($version['version'] ?? 'unknown')
            );
        }

        // Read type
        $type = unpack('Ctype', substr($frame, $offset, 1));
        $offset += 1;
        if (($type['type'] ?? 0) !== self::TYPE_SYNC_PLAY_SYNC) {
            throw new \UnexpectedValueException(
                'Expected type 0x03 (SYNC_PLAY_SYNC), got 0x' . sprintf('%02X', $type['type'] ?? 0)
            );
        }

        // Read session_id (16 bytes)
        $sessionId = substr($frame, $offset, self::SESSION_ID_LENGTH);
        $sessionId = rtrim($sessionId, "\x00");
        $offset += self::SESSION_ID_LENGTH;

        // Read server_time (8 bytes, uint64 BigEndian)
        $serverTimeData = unpack('Jserver_time', substr($frame, $offset, 8));
        $offset += 8;

        // Read playback_position (8 bytes, uint64 BigEndian)
        $positionData = unpack('Jplayback_position', substr($frame, $offset, 8));
        $offset += 8;

        // Read playback_rate (4 bytes, uint32 BigEndian) — RESERVED slot: the
        // no-rate law says it carries 1000, or the frame is not this protocol's.
        $rateData = unpack('Nplayback_rate', substr($frame, $offset, 4));
        $playbackRate = (int) ($rateData['playback_rate'] ?? 0);
        if ($playbackRate !== self::PLAYBACK_RATE_RESERVED) {
            throw new \UnexpectedValueException(
                'playback_rate slot is RESERVED and must be ' . self::PLAYBACK_RATE_RESERVED
                    . ', got ' . $playbackRate
            );
        }

        return [
            'session_id' => $sessionId,
            'server_time' => (int) ($serverTimeData['server_time'] ?? 0),
            'playback_position' => (int) ($positionData['playback_position'] ?? 0),
            'playback_rate' => $playbackRate,
        ];
    }

    /**
     * Encode a generic SyncPlay frame.
     *
     * @param int $type Message type constant
     * @param string $sessionId Session identifier (max 16 bytes)
     * @param string $payload Binary payload data
     * @return string Binary frame
     *
     * @throws \InvalidArgumentException If session ID is too long
     *
     * @example
     * ```php
     * $frame = Protocol::encodeFrame(Protocol::TYPE_GROUP_CREATE, $sessionId, $jsonPayload);
     * ```
     */
    public static function encodeFrame(int $type, string $sessionId, string $payload): string
    {
        if (strlen($sessionId) > self::SESSION_ID_LENGTH) {
            throw new \InvalidArgumentException(
                'Session ID must be at most ' . self::SESSION_ID_LENGTH . ' bytes'
            );
        }

        $header = pack('C', self::VERSION);
        $header .= pack('C', $type);
        $header .= str_pad($sessionId, self::SESSION_ID_LENGTH, "\x00");

        return $header . $payload;
    }

    /**
     * Decode a generic SyncPlay frame header (without payload).
     *
     * Returns the version, type, and session_id for inspection without
     * parsing the full payload.
     *
     * @param string $frame Binary frame
     * @return array{version: int, type: int, session_id: string} Decoded header
     *
     * @throws \UnexpectedValueException If frame is too short
     *
     * @example
     * ```php
     * $header = Protocol::decodeFrameHeader($frame);
     * if ($header['type'] === Protocol::TYPE_SYNC_PLAY_SYNC) {
     *     $data = Protocol::decodeSyncFrame($frame);
     * }
     * ```
     */
    public static function decodeFrameHeader(string $frame): array
    {
        $minLength = 1 + 1 + self::SESSION_ID_LENGTH; // 18 bytes
        if (strlen($frame) < $minLength) {
            throw new \UnexpectedValueException(
                'Frame too short: expected at least ' . $minLength . ' bytes, got ' . strlen($frame)
            );
        }

        $offset = 0;

        // Read version (slice reads: see the note in decodeSyncFrame on why
        // unpack's '@N' positional form is not used)
        $version = unpack('Cversion', substr($frame, $offset, 1));
        $offset += 1;

        // Read type
        $type = unpack('Ctype', substr($frame, $offset, 1));
        $offset += 1;

        // Read session_id (16 bytes)
        $sessionId = substr($frame, $offset, self::SESSION_ID_LENGTH);
        $sessionId = rtrim($sessionId, "\x00");

        return [
            'version' => (int) ($version['version'] ?? 0),
            'type' => (int) ($type['type'] ?? 0),
            'session_id' => $sessionId,
        ];
    }

    /**
     * Encode an error frame.
     *
     * Frame structure: `[version:1][type:0xFF][session_id:16][error_code:2][message_length:2][message:N]`
     *
     * @param string $sessionId 16-byte session identifier
     * @param string $errorCode Short error code (max 2 characters)
     * @param string $errorMessage Error message
     * @return string Binary frame
     *
     * @example
     * ```php
     * $frame = Protocol::encodeErrorFrame($sessionId, 'NF', 'Group not found');
     * ```
     */
    public static function encodeErrorFrame(
        string $sessionId,
        string $errorCode,
        string $errorMessage
    ): string {
        if (strlen($sessionId) > self::SESSION_ID_LENGTH) {
            throw new \InvalidArgumentException(
                'Session ID must be at most ' . self::SESSION_ID_LENGTH . ' bytes'
            );
        }

        $header = pack('C', self::VERSION);
        $header .= pack('C', self::TYPE_ERROR);
        $header .= str_pad($sessionId, self::SESSION_ID_LENGTH, "\x00");

        $errorCodePadded = str_pad(substr($errorCode, 0, 2), 2, "\x00");
        $messageLength = strlen($errorMessage);
        $messageLengthPacked = pack('n', $messageLength); // uint16 BigEndian

        return $header . $errorCodePadded . $messageLengthPacked . $errorMessage;
    }

    /**
     * Decode an error frame.
     *
     * @param string $frame Binary frame
     * @return array{session_id: string, error_code: string, error_message: string} Decoded data
     *
     * @throws \UnexpectedValueException If frame is invalid or wrong type
     */
    public static function decodeErrorFrame(string $frame): array
    {
        $header = self::decodeFrameHeader($frame);

        if ($header['type'] !== self::TYPE_ERROR) {
            throw new \UnexpectedValueException(
                'Expected type 0xFF (ERROR), got 0x' . sprintf('%02X', $header['type'])
            );
        }

        if (strlen($frame) < 1 + 1 + self::SESSION_ID_LENGTH + 2 + 2) {
            throw new \UnexpectedValueException(
                'Error frame too short: expected at least 22 bytes, got ' . strlen($frame)
            );
        }

        $offset = 1 + 1 + self::SESSION_ID_LENGTH; // Skip header

        // Read error_code (2 bytes)
        $errorCodeRaw = substr($frame, $offset, 2);
        $errorCode = rtrim($errorCodeRaw, "\x00");
        $offset += 2;

        // Read message_length (2 bytes)
        $messageLengthData = unpack('nlength', substr($frame, $offset, 2));
        $messageLength = (int) ($messageLengthData['length'] ?? 0);
        $offset += 2;

        // Read message
        $errorMessage = substr($frame, $offset, $messageLength);

        return [
            'session_id' => $header['session_id'],
            'error_code' => $errorCode,
            'error_message' => $errorMessage,
        ];
    }

    /**
     * Get the message type name from type byte.
     *
     * @param int $type Message type byte
     * @return string Human-readable type name
     *
     * @example
     * ```php
     * echo Protocol::getTypeName(0x03); // "SYNC_PLAY_SYNC"
     * ```
     */
    public static function getTypeName(int $type): string
    {
        return match ($type) {
            self::TYPE_GROUP_CREATE => 'GROUP_CREATE',
            self::TYPE_GROUP_JOIN => 'GROUP_JOIN',
            self::TYPE_SYNC_PLAY_SYNC => 'SYNC_PLAY_SYNC',
            self::TYPE_PAUSE => 'PAUSE',
            self::TYPE_PLAY => 'PLAY',
            self::TYPE_SEEK => 'SEEK',
            self::TYPE_CHAT => 'CHAT',
            self::TYPE_ERROR => 'ERROR',
            default => 'UNKNOWN(0x' . sprintf('%02X', $type) . ')',
        };
    }

    /**
     * Convert JSON message to binary frame.
     *
     * Convenience method that takes a JSON message array and encodes
     * it into the appropriate binary frame based on message type.
     *
     * @param array<string, mixed> $message JSON message from Messages class
     * @param string $sessionId Session identifier
     * @return string Binary frame
     *
     * @throws \InvalidArgumentException If message type is not supported
     *
     * @example
     * ```php
     * $jsonMsg = Messages::playbackSync('sp_abc', 'host', 5000, true, time());
     * $frame = Protocol::jsonToBinary($jsonMsg, $sessionId);
     * ```
     */
    public static function jsonToBinary(array $message, string $sessionId): string
    {
        $type = is_string($message['type'] ?? null) ? $message['type'] : '';
        /** @var array<string, mixed> $payload */
        $payload = is_array($message['payload'] ?? null) ? $message['payload'] : [];

        $binaryType = match ($type) {
            Messages::TYPE_GROUP_CREATE => self::TYPE_GROUP_CREATE,
            Messages::TYPE_GROUP_JOIN => self::TYPE_GROUP_JOIN,
            Messages::TYPE_PLAYBACK_SYNC => self::TYPE_SYNC_PLAY_SYNC,
            Messages::TYPE_PLAYBACK_PAUSE => self::TYPE_PAUSE,
            Messages::TYPE_PLAYBACK_PLAY => self::TYPE_PLAY,
            Messages::TYPE_PLAYBACK_SEEK => self::TYPE_SEEK,
            Messages::TYPE_CHAT_MESSAGE => self::TYPE_CHAT,
            default => throw new \InvalidArgumentException('Unsupported message type: ' . (string) $type),
        };

        // For types with fixed payloads, encode them (the SYNC path carries no
        // playback rate: the live JSON payload has no rate key to read, and the
        // reserved wire slot is stamped 1000 by encodeSyncPayload itself)
        $binaryPayload = match ($binaryType) {
            self::TYPE_SYNC_PLAY_SYNC => self::encodeSyncPayload(
                self::intFromMixed($payload['server_time'] ?? 0),
                self::intFromMixed($payload['position'] ?? 0)
            ),
            default => json_encode($message, JSON_THROW_ON_ERROR),
        };

        return self::encodeFrame($binaryType, $sessionId, $binaryPayload);
    }

    /**
     * Coerce a mixed value to an int.
     */
    private static function intFromMixed(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_float($value)) {
            return (int) $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }
        return 0;
    }

    /**
     * Encode SYNC_PLAY_SYNC payload only (without header).
     *
     * @param int $serverTime Server timestamp in milliseconds
     * @param int $playbackPosition Current playback position in milliseconds
     * @return string Binary payload (20 bytes; rate slot RESERVED at 1000)
     */
    private static function encodeSyncPayload(
        int $serverTime,
        int $playbackPosition
    ): string {
        $payload = pack('J', $serverTime);
        $payload .= pack('J', $playbackPosition);
        $payload .= pack('N', self::PLAYBACK_RATE_RESERVED);
        return $payload;
    }

    /**
     * Check if a frame type uses variable-length payload.
     *
     * @param int $type Message type byte
     * @return bool True if variable-length payload
     */
    public static function isVariableLengthPayload(int $type): bool
    {
        return in_array($type, [
            self::TYPE_GROUP_CREATE,
            self::TYPE_GROUP_JOIN,
            self::TYPE_CHAT,
        ], true);
    }

    /**
     * Get the minimum frame length for a given type.
     *
     * @param int $type Message type byte
     * @return int Minimum frame length in bytes
     */
    public static function getMinFrameLength(int $type): int
    {
        $headerLength = 1 + 1 + self::SESSION_ID_LENGTH; // 18 bytes

        $payloadLength = match ($type) {
            self::TYPE_SYNC_PLAY_SYNC => 20, // server_time(8) + position(8) + rate(4 RESERVED)
            self::TYPE_PAUSE => 16,           // server_time(8) + position(8)
            self::TYPE_PLAY => 16,            // server_time(8) + position(8)
            self::TYPE_SEEK => 24,            // server_time(8) + from(8) + to(8)
            self::TYPE_ERROR => 4,            // error_code(2) + message_length(2)
            default => 0,                     // Variable length
        };

        return $headerLength + $payloadLength;
    }
}
