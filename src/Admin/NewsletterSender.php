<?php

/**
 * Phlix media server component: Admin.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Admin;

use Phlix\Common\Util\RowMap;
use DateTimeInterface;
use Phlix\Shared\Database\WriteResult;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Common\Token;
use Phlix\Common\Uuid;
use Workerman\MySQL\Connection;

/**
 * NewsletterSender handles newsletter email queue processing and delivery.
 *
 * This class manages the newsletter delivery queue, processes pending
 * emails in batches, and tracks delivery statistics.
 *
 * @author Phlix Team
 * @version 1.0.0
 * @description Handles newsletter email queue processing and delivery
 */
class NewsletterSender
{
    /** @var Connection Database connection */
    private Connection $db;

    /** @var StructuredLogger|null Optional logger for tracking operations */
    private ?StructuredLogger $logger;

    /** @var array<string, mixed> Configuration options */
    private array $config;

    /**
     * Create a new NewsletterSender instance.
     *
     * @param Connection $db Database connection
     * @param StructuredLogger|null $logger Optional structured logger
     * @param array<string, mixed> $config Configuration options
     */
    public function __construct(
        Connection $db,
        ?StructuredLogger $logger = null,
        array $config = []
    ) {
        $this->db = $db;
        $this->logger = $logger;
        $this->config = array_merge([
            'batch_size' => 50,
            // No placeholder default (platform-051): see configuredFromEmail()
            // — an unset sender refuses the send path instead of silently
            // mailing from an address nobody controls.
            'from_email' => null,
            'from_name' => 'Phlix Media Server',
            'max_attempts' => 3,
        ], $config);
    }

    /**
     * The configured sender address, or null when it is unset/blank.
     *
     * This class's own config read is the trust boundary (platform-051): the
     * old silent fallback to 'phlix@example.com' let enabled-but-unconfigured
     * boxes send campaigns from an address nobody controls (RFC 2606 reserves
     * example.com) — every message bounced while the queue reported 'sent'.
     * A non-string or blank value counts as unset exactly like the null
     * default: there is no placeholder address any more.
     */
    private function configuredFromEmail(): ?string
    {
        $fromEmail = $this->config['from_email'] ?? null;

        return is_string($fromEmail) && $fromEmail !== '' ? $fromEmail : null;
    }

    /**
     * Never-return refusal raised when no sender address is configured.
     *
     * Declared `never` so each guard site narrows {@see
     * configuredFromEmail()}'s null arm for static analysis. The message
     * carries the fix instruction because it lands in the campaign log on
     * every sweep of an enabled-but-misconfigured box — refusing (rows stay
     * 'pending', budget untouched, self-heal once configured) beats silently
     * bouncing or burning the queue on undeliverable mail.
     *
     * @throws \RuntimeException Always.
     */
    private static function refuseUnconfiguredSender(): never
    {
        throw new \RuntimeException(
            'Newsletter sending refused: newsletter.from_email is not configured. '
            . 'Set a real sender address (config/newsletter.php or the newsletter '
            . 'settings in the admin UI) before enabling the newsletter; queued '
            . 'rows stay pending until then.'
        );
    }

    /**
     * Queue newsletter emails for all eligible users.
     *
     * Inserts one row per recipient into the newsletter_queue table
     * with status 'pending' for the specified week.
     *
     * Deferred-item #54: `uk_newsletter_user_week` (migration 125) makes
     * (user_id, week_start) UNIQUE — a pre-125 re-fired campaign used to
     * DOUBLE-queue (and thereby double-mail) anyone already holding a row
     * for the week. The INSERT is now IGNORE-shaped, so re-firing an
     * already-queued recipient is a no-op at the storage layer rather than a
     * second email. Workerman's `Connection::query()` returns
     * `lastInsertId()` for an INSERT that changed rows and NULL when
     * rowCount() came back 0 (vendor Connection.php:1859-1863), so
     * `!WriteResult::wroteNothing()` is exactly "this call created a row" —
     * the S342 single-idiom for a consumed INSERT result (the string '0'
     * that lastInsertId returns for this non-auto-increment PK is a REAL
     * write, which is precisely the hand-rolled-falsy-trap the helper
     * exists to end). The return count stays honest under IGNORE (IGNORE can
     * only hide duplicate-key 1062 here: id is a random UUID PK, and every column the loop binds is
     * pre-validated or generated, so no other coercible-violation class
     * reaches the statement).
     *
     * @param array<int, string> $userIds Array of user UUIDs to queue
     * @param DateTimeInterface $weekStart Start date of the week
     *
     * @return int Number of queue entries CREATED by this call (already
     *             queued duplicates are no-ops and are not counted)
     */
    public function queueAll(array $userIds, DateTimeInterface $weekStart): int
    {
        if (empty($userIds)) {
            return 0;
        }

        $count = 0;
        $weekStartStr = $weekStart->format('Y-m-d');

        $this->log('info', 'Queueing newsletters', [
            'user_count' => count($userIds),
            'week_start' => $weekStartStr,
        ]);

        foreach ($userIds as $userId) {
            $id = $this->generateUuid();
            $created = $this->db->query(
                "INSERT IGNORE INTO newsletter_queue
                 (id, user_id, week_start, status, attempts, created_at)
                 VALUES (?, ?, ?, 'pending', 0, NOW())",
                [$id, $userId, $weekStartStr]
            );
            if (!WriteResult::wroteNothing($created)) {
                $count++;
            }
        }

        $this->log('info', 'Newsletter queue entries created', ['count' => $count]);

        return $count;
    }

    /**
     * Process one batch of pending newsletter queue entries.
     *
     * Processes up to batchSize pending rows whose attempt budget is still
     * eligible (`attempts < max_attempts` — the SAME predicate that bounds
     * {@see getPendingCount()} and {@see reapExhausted()}; the divergence
     * between the two queries was the infinite-drain defect). This method
     * NEVER drains the whole queue: each row's `@mail()` blocks the count=1
     * background-timers worker for seconds, so the caller's sweep re-calls
     * while progress continues under its own per-sweep cap.
     *
     * A row whose send raises is marked 'failed' carrying the transport
     * message; a row the process was killed mid-attempt stays 'pending' with
     * its budget decremented, becomes ineligible once the budget runs out,
     * and is landed in 'failed' by {@see reapExhausted()} — so no exhausted
     * row can hold the pending count above zero forever.
     *
     * @param int $batchSize Maximum number of entries to process
     *
     * @return int Number of entries processed
     *
     * @throws \RuntimeException When no sender address is configured — the
     *         batch is refused BEFORE the first query (platform-051 refuse-
     *         enable): an unconfigured send loop cannot burn attempt budget
     *         on mail that can only bounce, and the raising sweep logs the
     *         misconfiguration loudly until an operator sets the address.
     */
    public function processQueue(int $batchSize = 50): int
    {
        if ($this->configuredFromEmail() === null) {
            self::refuseUnconfiguredSender();
        }

        /** @var array<array<string, mixed>> $rows */
        $rows = $this->db->query(
            "SELECT id, user_id, week_start
             FROM newsletter_queue
             WHERE status = 'pending'
               AND attempts < ?
             ORDER BY created_at ASC
             LIMIT ?",
            [$this->config['max_attempts'] ?? 3, $batchSize]
        );

        if (empty($rows)) {
            return 0;
        }

        $processed = 0;

        foreach ($rows as $row) {
            // E-09 cohort 5a (W5, adjudication A7): the pre-fold id/user_id
            // legs accepted string OR numeric and string-cast it. The workerman
            // PDO handle sets ATTR_STRINGIFY_FETCHES=false +
            // ATTR_EMULATE_PREPARES=false (vendor Connection.php:1723-1724),
            // so BIGINT queue ids arrive as native PHP INTS — RowMap::str()
            // would map them to '' (divergence). stringFromScalar is the
            // value-identical accessor on the reachable SQL domain
            // {string, int, float, NULL, missing}: int 123 -> '123', string
            // passthrough, NULL/missing -> '' exactly like the pre-fold arm.
            // (bool divergence is unreachable: numeric columns decode to
            // int/float/string, never PHP bool.) week_start/status are DATE/
            // VARCHAR legs -> str(); the pre-fold direct access could not warn
            // on a real row (SELECT supplies all three columns), so the fold
            // only removes that never-fires hazard. Byte-identity pinned by
            // tests/Unit/Admin/NewsletterSenderTest.php.
            $queueId = RowMap::stringFromScalar($row, 'id', '');
            $userId = RowMap::stringFromScalar($row, 'user_id', '');
            $weekStartStr = RowMap::str($row, 'week_start', '');

            $this->db->query(
                "UPDATE newsletter_queue
                 SET attempts = attempts + 1,
                     last_attempt_at = NOW()
                 WHERE id = ?",
                [$queueId]
            );

            try {
                $this->sendNewsletter($userId, $weekStartStr);

                $this->db->query(
                    "UPDATE newsletter_queue
                     SET status = 'sent', sent_at = NOW()
                     WHERE id = ?",
                    [$queueId]
                );

                $processed++;

                $this->log('debug', 'Newsletter sent', [
                    'queue_id' => $queueId,
                    'user_id' => $userId,
                ]);
            } catch (\Throwable $e) {
                $this->db->query(
                    "UPDATE newsletter_queue
                     SET status = 'failed', error_message = ?
                     WHERE id = ?",
                    [$e->getMessage(), $queueId]
                );

                $this->log('error', 'Newsletter send failed', [
                    'queue_id' => $queueId,
                    'user_id' => $userId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $this->log('info', 'Newsletter batch processed', [
            'processed' => $processed,
            'attempted' => count($rows),
        ]);

        return $processed;
    }

    /**
     * Get delivery statistics for the newsletter queue.
     *
     * @return array{
     *     pending: int,
     *     sent: int,
     *     failed: int,
     *     total: int
     * }
     */
    public function getDeliveryStats(): array
    {
        /** @var array<array<string, mixed>> $rows */
        $rows = $this->db->query(
            "SELECT status, COUNT(*) AS count
             FROM newsletter_queue
             GROUP BY status"
        );

        $stats = [
            'pending' => 0,
            'sent' => 0,
            'failed' => 0,
            'total' => 0,
        ];

        foreach ($rows as $row) {
            // E-09 cohort 5a (W5): RowMap fold (see processQueue note; COUNT(*)
            // arrives as int — intFromNumeric matches the pre-fold is_numeric
            // arm exactly). Pinned in tests/Unit/Admin/NewsletterSenderTest.php.
            $status = RowMap::str($row, 'status', '');
            $count = RowMap::intFromNumeric($row, 'count', 0);

            // Explicit key match rather than isset($stats[$status]) with a dynamic
            // key: the dynamic write made the inferred shape open-ended, and it
            // also meant a row whose status happened to be the literal 'total'
            // would clobber the running total.
            if ($status === 'pending' || $status === 'sent' || $status === 'failed') {
                $stats[$status] = $count;
            }
            $stats['total'] += $count;
        }

        return $stats;
    }

    /**
     * Count pending entries that are still eligible for a send attempt.
     *
     * The predicate MUST stay identical to {@see processQueue}'s selection
     * (`status = 'pending' AND attempts < max_attempts`): a row that has
     * exhausted its attempt budget is pending in name only — no batch will
     * ever select it — and counting it is what made the timer's
     * `while (getPendingCount() > 0)` drain spin forever on a count=1 worker.
     * {@see \Phlix\Admin\NewsletterSchedule::drainBounded()} additionally keeps a
     * progress-is-zero guard, so a future predicate slip degrades to a
     * stopped sweep, never a wedge.
     *
     * @return int Number of eligible pending newsletter entries
     */
    public function getPendingCount(): int
    {
        /** @var array<array<string, mixed>> $rows */
        $rows = $this->db->query(
            "SELECT COUNT(*) AS count
             FROM newsletter_queue
             WHERE status = 'pending'
               AND attempts < ?",
            [$this->config['max_attempts'] ?? 3]
        );

        $count = 0;
        if (isset($rows[0]['count']) && is_numeric($rows[0]['count'])) {
            $count = (int) $rows[0]['count'];
        }
        return $count;
    }

    /**
     * Land budget-exhausted pending rows in 'failed'.
     *
     * The boot/arm-time analog of MaintenanceQueueWorker::start() reaping
     * `running` rows orphaned by a restart: a row killed mid-attempt stays
     * 'pending' with its budget spent, invisible to processQueue and
     * (post-alignment) to getPendingCount — this method gives it a terminal,
     * operator-visible state with the reason, so the queue's accounting can
     * never hide a permanently unservable row.
     *
     * @return int Number of rows landed in 'failed' by this call
     */
    public function reapExhausted(): int
    {
        $result = $this->db->query(
            "UPDATE newsletter_queue
             SET status = 'failed', error_message = ?
             WHERE status = 'pending'
               AND attempts >= ?",
            [NewsletterSchedule::NOTE_EXHAUSTED_ATTEMPTS, $this->config['max_attempts'] ?? 3]
        );

        $reaped = is_numeric($result) ? (int) $result : 0;
        if ($reaped > 0) {
            $this->log('warning', 'Newsletter queue reaped exhausted-attempt pending rows', [
                'count' => $reaped,
            ]);
        }

        return $reaped;
    }

    /**
     * Send a newsletter email to a specific user.
     *
     * This method should be overridden in production to use an actual
     * email sending service. Currently uses PHP mail() function.
     *
     * @param string $userId User UUID to send to
     * @param string $weekStartStr Week start date string
     *
     * @return bool True on success
     *
     * @throws \RuntimeException If email sending fails
     */
    protected function sendNewsletter(string $userId, string $weekStartStr): bool
    {
        $userEmail = $this->getUserEmail($userId);

        if ($userEmail === null) {
            throw new \RuntimeException("User email not found for user: {$userId}");
        }

        $user = $this->getUser($userId);
        $weekStart = new \DateTime($weekStartStr);

        $configTemplateDir = $this->config['template_dir'] ?? null;
        $templateDir = is_string($configTemplateDir) ? $configTemplateDir : 'public/templates';
        $generator = new \Phlix\Admin\NewsletterGenerator(
            new \Phlix\Stats\StatsCollector($this->db),
            $this->createLibraryManager(),
            $this->db,
            $templateDir,
            $this->config
        );

        $content = $generator->generateForUser($userId, $weekStart);

        $userName = isset($user['username']) && is_string($user['username']) ? $user['username'] : $userEmail;
        $fromName = is_string($this->config['from_name'] ?? null) ? $this->config['from_name'] : 'Phlix Media Server';
        $fromEmail = $this->configuredFromEmail();
        if ($fromEmail === null) {
            // Defense in depth: processQueue() refuses the whole batch first;
            // any direct call of this protected method stays honest too —
            // there is no placeholder address to fall back to (platform-051).
            self::refuseUnconfiguredSender();
        }

        $wire = self::composeEmail(
            $content,
            $userEmail,
            $userName,
            $fromName,
            $fromEmail,
            self::generateMimeBoundary()
        );

        $this->dispatchMail($wire);

        return true;
    }

    /**
     * Hand the composed wire to the PHP mail() transport, refusing loudly
     * WITH the real transport detail on failure (platform-051: the old arm
     * raised the one opaque sentence 'Failed to send email' and discarded
     * whatever mail() had actually reported — operators could not tell a
     * missing MTA from a rejected recipient).
     *
     * error_clear_last() first so the error read after a false return can
     * only be THIS call's: PHP surfaces mail() transport failures as a
     * suppressed warning, and a stale last-error from unrelated code must
     * never masquerade as the cause.
     *
     * @param array{envelope_to: string, subject: string, body: string, headers: string} $wire
     *
     * @throws \RuntimeException Always on failure, carrying the detail.
     */
    protected function dispatchMail(array $wire): void
    {
        error_clear_last();

        if (!$this->transportMail($wire)) {
            $lastError = error_get_last();
            throw new \RuntimeException(self::mailFailureMessage($lastError));
        }
    }

    /**
     * The raw transport call, its own seam so dispatchMail's failure routing
     * is unit-pinnable without an MTA (a real mail() in tests could send
     * real mail or stall on a reachable-but-remote server — either way
     * unhermetic). @mail's warning stays recorded for error_get_last() even
     * under the suppression operator.
     *
     * @param array{envelope_to: string, subject: string, body: string, headers: string} $wire
     */
    protected function transportMail(array $wire): bool
    {
        return @mail(
            $wire['envelope_to'],
            $wire['subject'],
            $wire['body'],
            $wire['headers']
        );
    }

    /**
     * Pure composer for the mail()-failure message: the engine's recorded
     * detail when PHP captured one, an honest no-detail sentence otherwise
     * (the second arm stays specific — mail() returned false and the
     * suppress-at-read window held nothing, which is itself information).
     *
     * Public for the unit pin; the sent-message text lands verbatim in
     * newsletter_queue.error_message (TEXT column), so operators see the
     * real reason per row.
     *
     * @param array<array-key, mixed>|null $lastError error_get_last() snapshot.
     */
    public static function mailFailureMessage(?array $lastError): string
    {
        $detail = is_array($lastError) && isset($lastError['message']) && is_string($lastError['message'])
            ? trim($lastError['message'])
            : '';

        if ($detail !== '') {
            return 'Failed to send newsletter email: ' . $detail;
        }

        return 'Failed to send newsletter email: mail() returned false with no error recorded by PHP';
    }

    /**
     * Generate the per-message MIME boundary (RFC 2046 requires it to appear
     * nowhere else in the message; a fresh 128-bit random hex payload under a
     * fixed prefix cannot collide with generated newsletter content).
     */
    private static function generateMimeBoundary(): string
    {
        return Token::prefixed('phlix-', 16);
    }

    /**
     * Neutralise one display-name slot for an RFC 5322 header.
     *
     * Every ASCII control byte (CR and LF first among them — the SH-011
     * injection class: `users.username` is bounded only by trim + length
     * 3-50 in AuthManager::register, so CRLF reaches here verbatim) is
     * removed, then `"` and `\` are backslash-escaped and the result rides a
     * quoted-string, so commas, semicolons and angle brackets stay cosmetic
     * instead of forging separators or address boundaries.
     */
    private static function headerDisplayName(string $raw): string
    {
        $clean = (string) preg_replace('/[\x00-\x1F\x7F]/', '', $raw);

        // Backslash must be doubled BEFORE the quote is escaped, or the
        // first pass would re-escape the second pass's escapes.
        $escaped = str_replace(['\\', '"'], ['\\\\', '\\"'], $clean);

        return '"' . $escaped . '"';
    }

    /**
     * Neutralise one addr-spec slot inside `<...>`. Control bytes, angle
     * brackets and backslashes cannot appear in an address, so they are
     * removed outright (config-fed today, but the config read is the class's
     * own trust boundary and stays guarded like every other slot).
     */
    private static function headerAddress(string $raw): string
    {
        return (string) preg_replace('/[\x00-\x1F\x7F<>\\\\]/', '', $raw);
    }

    /**
     * Compose the newsletter's exact mail() wire set — the single place
     * header framing and MIME structure are decided (review SH-011/SH-015).
     *
     * The envelope recipient is the DB email, never a header value; the
     * display slots go through the quoted-string guard above; and the body
     * is a real `multipart/alternative` so the generator's `plain_text`
     * copy reaches text-only readers instead of dying unread in $content
     * (its previous wiring declared text/html and passed only the HTML
     * body). Parts ride base64 (RFC 2046 §5.1.4 ordering: plain first).
     *
     * @param array<string, mixed> $content generateForUser() output
     * @param string $userEmail  envelope recipient from the users row
     * @param string $userName   display name for To: (user-controlled data)
     * @param string $fromName   config display name
     * @param string $fromEmail  config address
     * @param string $boundary   MIME boundary from generateMimeBoundary()
     *
     * @return array{envelope_to: string, subject: string, body: string, headers: string}
     */
    private static function composeEmail(
        array $content,
        string $userEmail,
        string $userName,
        string $fromName,
        string $fromEmail,
        string $boundary
    ): array {
        $subject = is_string($content['subject'] ?? null) ? $content['subject'] : '';
        $htmlBody = is_string($content['html_body'] ?? null) ? $content['html_body'] : '';
        $plainText = is_string($content['plain_text'] ?? null) ? $content['plain_text'] : '';

        $headers = [
            'MIME-Version: 1.0',
            'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
            'From: ' . self::headerDisplayName($fromName) . ' <' . self::headerAddress($fromEmail) . '>',
            'To: ' . self::headerDisplayName($userName),
            'X-Mailer: Phlix-Media-Server',
        ];

        $body = "--{$boundary}\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($plainText), 76, "\r\n")
            . "--{$boundary}\r\n"
            . "Content-Type: text/html; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($htmlBody), 76, "\r\n")
            . "--{$boundary}--\r\n";

        return [
            'envelope_to' => $userEmail,
            // PHP mail() puts the subject into the header block itself, so
            // it obeys the same no-control-byte law as every other slot.
            'subject' => (string) preg_replace('/[\x00-\x1F\x7F]/', '', $subject),
            'body' => $body,
            'headers' => implode("\r\n", $headers),
        ];
    }

    /**
     * Get user email address by user ID.
     *
     * @param string $userId User UUID
     *
     * @return string|null Email address or null if not found
     */
    private function getUserEmail(string $userId): ?string
    {
        /** @var array<array<string, mixed>> $rows */
        $rows = $this->db->query(
            "SELECT email FROM users WHERE id = ?",
            [$userId]
        );

        $email = $rows[0]['email'] ?? null;
        return is_string($email) ? $email : null;
    }

    /**
     * Get user data by user ID.
     *
     * @param string $userId User UUID
     *
     * @return array<string, mixed> User data array
     */
    private function getUser(string $userId): array
    {
        /** @var array<array<string, mixed>> $rows */
        $rows = $this->db->query(
            "SELECT id, username, email FROM users WHERE id = ?",
            [$userId]
        );

        return $rows[0] ?? [];
    }

    /**
     * Create a library manager instance for newsletter generation.
     *
     * @return \Phlix\Media\Library\LibraryManager Library manager instance
     */
    private function createLibraryManager(): \Phlix\Media\Library\LibraryManager
    {
        $musicScanner = new \Phlix\Media\Music\MusicLibraryScanner(
            $this->db,
            new \Phlix\Media\Transcoding\FfmpegRunner()
        );
        $musicLibraryService = new \Phlix\Media\Music\MusicLibraryService($this->db, $musicScanner);

        return new \Phlix\Media\Library\LibraryManager(
            $this->db,
            new \Phlix\Media\Library\MediaScanner(
                $this->db,
                new \Phlix\Media\Library\ItemRepository($this->db)
            ),
            new \Phlix\Media\Library\FolderWatcher(),
            $musicLibraryService
        );
    }

    /**
     * Generate a UUID v4 string.
     *
     * @return string Formatted UUID string
     */
    private function generateUuid(): string
    {
        return Uuid::v4();
    }

    /**
     * Log a message if logger is available.
     *
     * @param string $level Log level
     * @param string $message Log message
     * @param array<string, mixed> $context Log context
     *
     * @return void
     */
    private function log(string $level, string $message, array $context = []): void
    {
        if ($this->logger !== null) {
            $this->logger->$level($message, $context);
        }
    }
}
