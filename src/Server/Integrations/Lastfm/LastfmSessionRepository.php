<?php

/**
 * Phlix media server component: Lastfm.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Server\Integrations\Lastfm;

use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Shared\Database\UpsertSyntax;
use Phlix\Shared\Security\TokenCipherInterface;
use Workerman\MySQL\Connection;

/**
 * DB-backed store for per-user Last.fm session keys.
 *
 * Each row in `lastfm_sessions` ties one Phlix `user_id` to one Last.fm
 * `session_key` and the timestamp the user authorised access. Session
 * keys do not expire on the Last.fm side unless the user revokes them
 * from their account settings.
 *
 * At-rest posture (S-server-metadata-25, finding -013): an optional
 * {@see TokenCipherInterface} leg (the phlix-shared v0.60.0 cipher SSOT)
 * encrypts the session key before it lands in the column and decrypts it
 * on read. The shared cipher round-trips legacy untagged plaintext rows
 * unchanged, so enabling a cipher over an existing table is drop-in; a
 * recognised envelope that fails authentication makes the row read as
 * "not connected" (re-authorization needed) rather than handing a raw
 * `v1:` string to Last.fm.
 *
 * @package Phlix\Server\Integrations\Lastfm
 * @since 0.15.0
 */
class LastfmSessionRepository
{
    /**
     * @param Connection   $db     Workerman MySQL connection (positional params).
     * @param TokenCipherInterface|null $cipher Optional at-rest cipher for the session
     *                                 key. Null (the default) stores and reads
     *                                 the key as-is, preserving the legacy
     *                                 wiring for every existing caller.
     */
    public function __construct(
        private readonly Connection $db,
        private readonly ?TokenCipherInterface $cipher = null,
    ) {
    }

    /**
     * Look up the persisted Last.fm session for a Phlix user.
     *
     * @param string $userId Phlix user UUID.
     *
     * @return array{user_id: string, session_key: string, connected_at: string}|null
     *         Session row (session key decrypted when a cipher is configured),
     *         or null when the user has not connected Last.fm or the stored
     *         envelope cannot be authenticated (re-authorization needed).
     */
    public function findByUserId(string $userId): ?array
    {
        $rows = $this->db->query(
            'SELECT user_id, session_key, connected_at FROM lastfm_sessions WHERE user_id = ?',
            [$userId]
        );
        if (!is_array($rows) || count($rows) === 0) {
            return null;
        }
        $row = $rows[0];
        if (!is_array($row)) {
            return null;
        }
        $userIdVal = $row['user_id'] ?? null;
        $sessionKey = $row['session_key'] ?? null;
        $connectedAt = $row['connected_at'] ?? null;
        if (!is_string($userIdVal) || !is_string($sessionKey) || !is_string($connectedAt)) {
            return null;
        }
        if ($this->cipher !== null) {
            $plain = $this->cipher->decrypt($sessionKey);
            if ($plain === null) {
                // Recognised envelope, failed authentication (key rotation or
                // corruption): report the user as not connected so the UI
                // prompts a re-authorization, instead of shipping a raw
                // 'v1:...' string to Last.fm as a session key (finding -043).
                LoggerFactory::get(LogChannels::AUTH)->warning(
                    'lastfm: stored session key failed to decrypt; the row requires re-authorization.',
                );
                return null;
            }
            $sessionKey = $plain;
        }
        return [
            'user_id'      => $userIdVal,
            'session_key'  => $sessionKey,
            'connected_at' => $connectedAt,
        ];
    }

    /**
     * Persist (or refresh) a user's Last.fm session key.
     *
     * Uses an `INSERT ... ON DUPLICATE KEY UPDATE` so reconnecting silently
     * replaces the previous key. When a cipher is configured the key is
     * encrypted before it lands in the column (finding -013).
     *
     * @param string $userId     Phlix user UUID.
     * @param string $sessionKey Session key returned by `auth.getSession`.
     */
    public function save(string $userId, string $sessionKey): void
    {
        $stored = $this->cipher !== null ? $this->cipher->encrypt($sessionKey) : $sessionKey;
        $this->db->query(
            UpsertSyntax::adapt('INSERT INTO lastfm_sessions (user_id, session_key, connected_at)
             VALUES (?, ?, NOW())
              AS new_row
             ON DUPLICATE KEY UPDATE session_key = new_row.session_key,
                                     connected_at = new_row.connected_at'),
            [$userId, $stored]
        );
    }

    /**
     * Remove a user's Last.fm session — used when the user disconnects.
     *
     * @param string $userId Phlix user UUID.
     */
    public function delete(string $userId): void
    {
        $this->db->query('DELETE FROM lastfm_sessions WHERE user_id = ?', [$userId]);
    }
}
